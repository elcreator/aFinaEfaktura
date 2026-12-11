<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Invoice;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentRecipient;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Exceptions\Conflict;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\InDoubt;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Exceptions\Unbuildable;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Elcreator\aFinaEfaktura\Review\ReviewItem;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Keys;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * `invoice.create` (spec §18): one invoice per order and connection, through the OperationRunner. efaktura.sk issues
 * and numbers an invoice as it is created (A.7) and keeps an `Idempotency-Key` with its answer (A.8), so:
 *
 * - the create intent (CreateIntents) is committed before anything is sent: issue date, order revision, payload hash;
 * - an attempt that may have landed is sent again only with the same key and the same body, rebuilt with the
 *   intent's issue date. An order changed meanwhile (revision or payload hash) is never sent while the attempt is
 *   uncertain: it is recovered at once by the intent's stored order number. Found, the invoice is adopted; proven
 *   absent, the changed order is created anew. Whatever path produced the invoice, the hold gate (holdGate, before
 *   every send and payment) compares the order with what the intent stored and holds a difference on
 *   ORDER_CHANGED_AFTER_ISSUE;
 * - an attempt proven not sent (a refusal, a failure before sending, a proven absence) is built anew with today's
 *   date under the next key, as efaktura.sk refuses a key with another body;
 * - an answer lost after sending leaves the operation unknown. Its recovery decides nothing until the last send is
 *   older than `http.timeout` + `operations.absent_margin_seconds`. Then, within `operations.idempotency_trust_hours`
 *   of the attempt, it is absent: the same key and body are sent again and efaktura.sk answers the invoice it kept.
 *   After that the key is not trusted: the invoices of the order number are read whole and matched by order number
 *   and type; exactly one created in the attempt's window is adopted, several (or any without a time, or outside the
 *   window) are IN_DOUBT_AMBIGUOUS, none is absent (spec §18.2 says "never absent"; see the EF05 card), and a read
 *   that is not complete decides nothing;
 * - 409 `CONFLICT` (the same key still in flight) is retried after a pause with the same key.
 *
 * The operation's body is the order and the document type: the payload may change between proven unsent attempts.
 */
final class InvoiceIssuer
{
    public const SCOPE = 'efaktura.invoice.write';

    /** The last error of an operation whose lookup found several invoices. */
    private const SEVERAL = 'IN_DOUBT_AMBIGUOUS: several invoices carry the order number';

    public function __construct(
        private readonly OperationRunner $runner,
        private readonly CreateIntents $intents,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly ReviewQueue $reviews,
    ) {
    }

    /**
     * The recipient of the draft sent, kept with its attempt for the K44 record: the participant only when the attempt
     * was decided for Peppol (the draft's own decision when none was given).
     *
     * @return array<string, ?string>
     */
    private static function recipient(InvoiceDraft $draft, ?bool $peppolExpected): array
    {
        $r = $draft->recipient;

        if ($peppolExpected === null) {
            return $r->toArray();
        }

        $participant = $peppolExpected ? $draft->participant : null;

        return (new DocumentRecipient($r->name, $r->country, $r->companyId, $r->taxId, $r->vatId, $participant?->scheme, $participant?->value))->toArray();
    }

    public static function key(Connection $connection, OrderSnapshot $order): string
    {
        return self::keyFor($connection, $order->source, $order->localId);
    }

    public static function keyFor(Connection $connection, string $source, string $localId): string
    {
        // Each free part is URL-encoded, so `/` separates them unambiguously (`shop-a`/`1` vs `shop`/`a-1`).
        return Keys::bounded('afinaefaktura/' . $connection->id() . '/invoice.create/order/' . rawurlencode($source) . '/' . rawurlencode($localId));
    }

    /**
     * @param \Closure(\DateTimeImmutable): InvoiceDraft $build the draft issued at the given moment
     * @param (\Closure(): void)|null $beforeNewAttempt runs before a create that cannot have landed (no intent, or a
     *        proven unsent one), never before recovering one that may have; it throws to hold the attempt back
     * @return array{0: IssuedInvoice, 1: ?InvoiceDraft} the invoice and, when this call created it, the draft sent
     * @throws EfakturaException ReviewRequired, InDoubt, Transient or efaktura.sk's refusal
     */
    public function issue(Connection $connection, OrderSnapshot $order, \Closure $build, EfakturaClient $client, string $documentType = 'invoice', ?\Closure $beforeNewAttempt = null,
        ?bool $peppolExpected = null, array $context = []): array
    {
        $key = self::key($connection, $order);
        $intent = $this->intents->find($connection, $key);

        if ($intent === null) {
            $beforeNewAttempt?->__invoke();
            $draft = $build($this->clock->now());
            $intent = $this->intents->open($connection, $key, $order, $documentType, (string) $draft->payload['issue_date'], self::hash($draft), $this->clock->now(),
                self::orderNumber($draft), $peppolExpected, $context, self::recipient($draft, $peppolExpected));
        }

        $request = self::request($connection, $key, $order->source, $order->localId, $documentType);

        $refused = null;
        $sent = null;
        $doubt = null;
        try {
            $current = $build($this->dated($connection, $intent->issueDate));
        } catch (EfakturaException $e) {
            // While an attempt may have landed, the current order's failure must not block its lookup.
            throw $intent->status === CreateIntents::FAILED ? $e : new Unbuildable($e->errorCode, $e);
        }
        // Recovery reads by the number the attempt was sent with; an intent from before it was stored falls back.
        $orderNumber = $intent->orderNumber ?? self::orderNumber($current) ?? '';
        $changed = array_keys(array_filter([
            'order_number' => $intent->orderNumber !== null && $intent->orderNumber !== self::orderNumber($current),
            'order_revision' => $intent->orderRevision !== null && $intent->orderRevision !== (string) $order->revision,
            'payload' => $intent->payloadHash !== self::hash($current),
        ]));
        $result = $this->runner->run(
            $request,
            function () use ($connection, $order, $build, $client, $intent, $beforeNewAttempt, $peppolExpected, $context, &$refused, &$sent): array {
                $intent = $this->intents->reload($intent);

                if ($intent->status === CreateIntents::FAILED) {
                    try {
                        $beforeNewAttempt?->__invoke();
                    } catch (EfakturaException $e) {
                        $refused = $e;

                        throw new OperationNotSentException($e->getMessage());
                    }

                    $draft = $build($this->clock->now());
                    $intent = $this->intents->redate($intent, $order, (string) $draft->payload['issue_date'], self::hash($draft), $this->clock->now(), self::orderNumber($draft),
                        $peppolExpected, $context, self::recipient($draft, $peppolExpected));
                } else {
                    $draft = $build($this->dated($connection, $intent->issueDate));

                    if (self::hash($draft) !== $intent->payloadHash || (string) $order->revision !== $intent->orderRevision) {
                        $refused = new ReviewRequired(ReviewRequired::IN_DOUBT_PAYLOAD_CHANGED, "Order {$order->localId} changed since its invoice was sent to efaktura.sk, and whether that invoice was issued is not known; nothing was sent again.",
                            BuyerPayload::subjectKey($order), ['order_id' => $order->localId, 'attempts' => $intent->attempt]);

                        throw new OperationNotSentException('IN_DOUBT_PAYLOAD_CHANGED: the order changed since the attempt that may have landed.');
                    }
                }

                try {
                    // Only while the attempt's create was never sent: a retry of one that may have landed skips it, so its
                    // failure cannot mark that create unsent.
                    if ($intent->createSentAt === null && (bool) $this->settings->get($connection, 'invoice.dry_run_first', false)) {
                        // Validation only: no number, no record. A refusal is the create's refusal; nothing is issued.
                        try {
                            $client->post('invoices', $draft->payload, ['dry_run' => 'true']);
                        } catch (InDoubt) {
                            throw new Transient(Transient::UNKNOWN, 'The dry run of the invoice was not answered; nothing was issued.', null, false);
                        } catch (Conflict $e) {
                            throw new Transient(Transient::UNKNOWN, $e->getMessage(), 409, false); // not the create's key: nothing was issued
                        } catch (Transient $e) {
                            throw $e->sent ? new Transient($e->kind, $e->getMessage(), $e->httpStatus, false) : $e; // nothing was issued
                        }
                    }

                    $this->intents->sending($intent, $this->clock->now());
                    $invoice = IssuedInvoice::fromApi($client->post('invoices', $draft->payload, [], $intent->idempotencyKey())->data, $order->currency);
                } catch (InDoubt $e) {
                    throw $e;
                } catch (Conflict $e) {
                    $refused = $e; // the same key still in flight: sent again, with the same body, after a pause

                    throw new OperationNotSentException($e->getMessage());
                } catch (Transient $e) {
                    if ($e->sent) {
                        throw $e; // a 5xx or an unreadable answer to the write: it may have been applied
                    }

                    $this->intents->unsent($intent);
                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                } catch (EfakturaException $e) {
                    $this->intents->unsent($intent);
                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                }

                if ($invoice->id === '') {
                    throw new Transient(Transient::INVALID_RESPONSE, 'efaktura.sk answered the create without an invoice id.', 200);
                }

                $this->intents->created($intent, $invoice->id);
                $sent = $draft;

                return $invoice->toArray();
            },
            function (OperationContext $context) use ($connection, $client, $intent, $orderNumber, $documentType, $changed, &$doubt): Recovery {
                return $this->recover($connection, $client, $intent, $orderNumber, $documentType, $context, $changed, $doubt);
            },
        );

        if ($result->succeeded() && (string) ($result->result['id'] ?? '') !== '') {
            return [IssuedInvoice::fromArray((array) $result->result), $sent];
        }

        if ($refused !== null && $result->state === OperationState::PENDING) {
            throw $refused;
        }

        if ($doubt !== null) {
            throw self::ambiguous($order, $doubt);
        }

        if ($result->state === OperationState::RUNNING || $result->state === OperationState::PENDING) {
            throw new Transient(Transient::UNKNOWN, 'Another worker is issuing the invoice of this order right now.', null, false);
        }

        throw new InDoubt('Whether efaktura.sk issued the invoice is not known yet; it is recovered before anything is sent again.');
    }

    /** The order's create intent while an attempt may have landed (pending) or was answered (created); null otherwise. */
    public function unsettled(Connection $connection, OrderSnapshot $order): ?CreateIntent
    {
        return $this->unsettledFor($connection, $order->source, $order->localId);
    }

    public function unsettledFor(Connection $connection, string $source, string $localId): ?CreateIntent
    {
        $intent = $this->intents->find($connection, self::keyFor($connection, $source, $localId));

        return $intent !== null && $intent->status !== CreateIntents::FAILED ? $intent : null;
    }

    /**
     * The order id's invoice create intents, pending or created, across connections and sources (for efaktura:invoice,
     * which knows only the id).
     *
     * @return list<CreateIntent>
     */
    public function unsettledForLocalId(string $localId): array
    {
        return array_values(array_filter($this->intents->unsettledForLocalId($localId), static fn (CreateIntent $i) => $i->orderLocalId === $localId));
    }

    /** K44 holds the order's issued invoice: its attempt keeps the buyer no longer. */
    public function recorded(Connection $connection, OrderSnapshot $order): void
    {
        $this->intents->forgetRecipient($connection, self::key($connection, $order));
    }

    /** The order's create intent in any state, null when none was recorded. */
    public function intent(Connection $connection, OrderSnapshot $order): ?CreateIntent
    {
        return $this->intents->find($connection, self::key($connection, $order));
    }

    /**
     * The hold gate, before every send and every payment post whatever path produced the invoice (a fresh create, a
     * recovery, a cached success): `$fields` is how the order now differs from what the intent stored at issue time
     * (none: no difference), `$identity` that difference exactly. A difference no closed review accepted is kept on the
     * intent (changed fields, fingerprint, review) and answered as the parking review ORDER_CHANGED_AFTER_ISSUE; a
     * review closed on that same difference accepts it, and a later other difference raises a new review. A hold
     * whose review is still open stays, even when the difference went away.
     *
     * @param list<string> $fields
     */
    public function holdGate(Connection $connection, CreateIntent $intent, array $fields, string $identity, string $invoiceId, ?string $code = null): ?ReviewRequired
    {
        $intent = $this->intents->reload($intent);
        $review = $intent->holdReviewId === null ? null : $this->reviews->find($intent->holdReviewId);
        $open = $review !== null && $review->status === ReviewItem::OPEN;

        $fingerprint = $fields === [] ? null : hash('sha256', $identity);

        // No difference, or one accepted earlier: an open review of a later difference still holds.
        if ($fingerprint === null || $fingerprint === $intent->acceptedFingerprint) {
            return $open && $intent->held() ? $this->hold($intent, $review->details) : null;
        }

        if ($review !== null && !$open && $fingerprint === $intent->heldFingerprint) {
            $this->intents->accept($intent, $fingerprint);

            return null;
        }

        $details = array_filter(['order_id' => $intent->orderLocalId, 'invoice_id' => $invoiceId, 'fields' => $fields, 'code' => $code, 'attempts' => $intent->attempt],
            static fn ($v) => $v !== null);
        $item = $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::ORDER_CHANGED_AFTER_ISSUE,
            BuyerPayload::subjectKeyFor($intent->commerceSource, $intent->orderLocalId), $details);
        $this->intents->hold($intent, $fields, $fingerprint, $item->id);

        return $this->hold($intent, $details);
    }

    /** @param array<string, mixed> $details */
    private function hold(CreateIntent $intent, array $details): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::ORDER_CHANGED_AFTER_ISSUE,
            "Order {$intent->orderLocalId} differs from the one its invoice was issued from (" . implode(', ', (array) ($details['fields'] ?? [])) . '); the invoice is not sent'
            . ' and no payment is posted until the review is closed.',
            BuyerPayload::subjectKeyFor($intent->commerceSource, $intent->orderLocalId), $details, true,
            [['source' => $intent->commerceSource, 'entity_type' => 'order', 'entity_id' => $intent->orderLocalId]]);
    }

    /**
     * The recovery of an attempt whose order cannot be read or built: from the intent alone, by its stored order
     * number, never sending anything. Found, the invoice is adopted (the caller holds it through holdGate); null when
     * it is not known (yet) or proven absent (the intent is then failed).
     *
     * @throws ReviewRequired IN_DOUBT_AMBIGUOUS
     */
    public function recoverStored(Connection $connection, CreateIntent $intent, EfakturaClient $client): ?IssuedInvoice
    {
        if ($intent->orderNumber === null) {
            return null; // nothing to look it up by
        }

        $doubt = null;
        $result = $this->runner->run(
            self::request($connection, $intent->operationKey, $intent->commerceSource, $intent->orderLocalId, $intent->documentType),
            static fn (): array => throw new OperationNotSentException('The order cannot be read; nothing is sent.'),
            function (OperationContext $context) use ($connection, $client, $intent, &$doubt): Recovery {
                return $this->recover($connection, $client, $intent, (string) $intent->orderNumber, $intent->documentType, $context, ['unreadable'], $doubt);
            },
        );

        if ($doubt !== null) {
            $ids = array_map(static fn (array $i) => (string) $i['id'], array_slice($doubt, 0, 20));

            throw new ReviewRequired(ReviewRequired::IN_DOUBT_AMBIGUOUS, count($doubt) . ' efaktura.sk invoices carry the order number of order ' . $intent->orderLocalId
                . ' and none can be told apart as the one this delivery sent; none was adopted and none created.',
                BuyerPayload::subjectKeyFor($intent->commerceSource, $intent->orderLocalId), ['order_id' => $intent->orderLocalId, 'invoice_ids' => $ids]);
        }

        return $result->succeeded() && (string) ($result->result['id'] ?? '') !== '' ? IssuedInvoice::fromArray((array) $result->result) : null;
    }

    private static function request(Connection $connection, string $key, string $source, string $localId, string $documentType): OperationRequest
    {
        return new OperationRequest(
            idempotencyKey: $key,
            class: OperationClass::NORMAL_WRITE,
            body: ['order' => $source . ':' . $localId, 'type' => $documentType],
            scope: self::SCOPE,
            connectionId: $connection->id(),
            environment: $connection->environment(),
            accountKey: $connection->accountKey(),
            target: 'order:' . substr(hash('sha256', rawurlencode($source) . ':' . rawurlencode($localId)), 0, 32),
            recovery: RecoveryStrategy::QUERY,
        );
    }

    private static function orderNumber(InvoiceDraft $draft): ?string
    {
        $number = (string) ($draft->payload['order_number'] ?? '');

        return $number === '' ? null : $number;
    }

    /** The payload's SHA-256, independent of key order. */
    public static function hash(InvoiceDraft $draft): string
    {
        return hash('sha256', (string) json_encode(self::canonical($draft->payload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** A moment of the intent's issue date in the connection's time zone, so a rebuilt draft has the same date. */
    public function dated(Connection $connection, string $issueDate): \DateTimeImmutable
    {
        return new \DateTimeImmutable($issueDate . ' 12:00:00', $this->settings->timeZone($connection));
    }

    /**
     * @param list<string> $changed what differs in the order from the attempt: its body cannot be sent again, so the
     *        key is not tried
     * @param list<array<string, mixed>>|null $doubt set to the candidates when they cannot be told apart
     */
    private function recover(Connection $connection, EfakturaClient $client, CreateIntent $intent, string $orderNumber, string $type, OperationContext $context,
        array $changed, ?array &$doubt): Recovery
    {
        $now = $this->clock->now()->getTimestamp();
        $sent = $context->lastDispatchedAt ?? $context->createdAt;
        $window = (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);

        // Another send may still land until the window ends.
        if ($sent !== null && $now - $sent->getTimestamp() <= $window) {
            return Recovery::inconclusive('the create may still be in flight');
        }

        $intent = $this->intents->reload($intent);
        $trust = max(0, (int) $this->settings->get($connection, 'operations.idempotency_trust_hours', 24)) * 3600;

        // efaktura.sk still keeps the key: the same key and body answer the invoice if it was issued.
        if ($changed === [] && $intent->attemptAt !== null && $now - $intent->attemptAt->getTimestamp() < $trust) {
            return Recovery::absent();
        }

        try {
            $rows = $client->paginate('invoices', array_filter(['order_number' => $orderNumber, 'type' => $type], static fn ($v) => $v !== ''));
        } catch (EfakturaException $e) {
            return Recovery::inconclusive($e->errorCode); // an incomplete read proves nothing
        }

        // The filter is not known to work (A.42): the match is made here.
        $found = array_values(array_filter($rows, static fn ($r) => is_array($r) && is_string($r['id'] ?? null) && $r['id'] !== ''
            && (string) ($r['order_number'] ?? '') === $orderNumber && (string) ($r['type'] ?? 'invoice') === $type));
        $created = static fn (array $r): ?int => is_string($r['created_at'] ?? null) && strtotime($r['created_at']) !== false ? strtotime($r['created_at']) : null;
        $since = $intent->attemptAt === null ? null : $intent->attemptAt->getTimestamp() - 60;
        $until = $sent === null ? null : $sent->getTimestamp() + $window;
        $inWindow = array_values(array_filter($found, static fn (array $r) => $created($r) !== null && ($since === null || $created($r) >= $since) && ($until === null || $created($r) <= $until)));
        $others = array_values(array_filter($found, static fn (array $r) => !in_array($r, $inWindow, true)));

        if (count($inWindow) === 1 && $others === []) {
            $this->intents->created($intent, (string) $inWindow[0]['id']);

            return Recovery::found(IssuedInvoice::fromApi($inWindow[0], (string) ($inWindow[0]['currency'] ?? ''), true)->toArray());
        }

        if ($found === []) {
            $this->intents->unsent($intent);

            return Recovery::absent();
        }

        $doubt = $found;

        return Recovery::inconclusive(self::SEVERAL);
    }

    /** @param list<array<string, mixed>> $found */
    private static function ambiguous(OrderSnapshot $order, array $found): ReviewRequired
    {
        $ids = array_map(static fn (array $i) => (string) $i['id'], array_slice($found, 0, 20));

        return new ReviewRequired(ReviewRequired::IN_DOUBT_AMBIGUOUS, count($found) . ' efaktura.sk invoices carry the order number of order ' . $order->localId
            . ' and none can be told apart as the one this delivery sent; none was adopted and none created.', BuyerPayload::subjectKey($order), ['order_id' => $order->localId, 'invoice_ids' => $ids]);
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
