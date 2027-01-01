<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Payments;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\InDoubt;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\PolicyRefused;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Export\Capture;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Keys;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * `invoice.payment` (spec §12.1, §18.1, A.36): one efaktura.sk payment per capture and invoice, its date the
 * capture's local date in `timezone`, its amount the capture's allocation to the order (less refunds, see
 * PaymentIntents). Posted only once the invoice is final (DocumentRecorder::gate()); never as `already_paid` on the
 * create.
 *
 * Before it is sent the payment intent is committed (rule 3). efaktura.sk publishes neither the fields of a payment
 * nor whether it honours `Idempotency-Key` there (A.36): the key is sent but not relied on. A lost answer is
 * recovered from the invoice's `payments` only when exactly one payment can be told apart as ours: bound to no
 * intent, the same amount and date, and a `created_at` between 60 s before the operation was recorded and the end of
 * the send window (last send + `http.timeout` + `operations.absent_margin_seconds`). Nothing is decided before the
 * window has passed. After it: one such payment is adopted, none is absent, and several, one without `created_at`,
 * one recorded after the window, or an invoice that lists no payments at all are the review IN_DOUBT_AMBIGUOUS,
 * never a second payment.
 *
 * A refusal because the invoice is paid (`ALREADY_PAID`, code assumed): nothing was written; the one unbound payment
 * of the same amount and date is adopted, several are IN_DOUBT_AMBIGUOUS, none is the review ALREADY_PAID.
 *
 * Each payment is recorded as aFina's export (PaymentOrigins) before the POST, confirmed with its id once known (also
 * when recovered or adopted), and failed when a refusal proved nothing was written; an attempt in doubt stays open, so
 * aFina's ledger holds an equal payment until it is decided. A Finance payment adopted from this connection is not
 * posted (`skipped: adopted_from_connection`); the caller links it to the document of the invoice it paid, when `unlinked`
 * is null (PaymentOrigins::notFor()). When an attempt in doubt landed although its Finance payment is linked
 * to another payment of the invoice by now, the review PAYMENT_LANDED_TWICE names both; the delivery ends as usual.
 */
final class PaymentPoster
{
    public const SCOPE = 'efaktura.payment.write';
    public const ENTITY = 'payment';
    public const LOCAL_TYPE = 'payment_fact';
    public const ROLE = 'payment';

    /** The payment's date field (A.36 publishes none; FakeEfaktura's `payment_date_field`). */
    public const DATE_FIELD = 'payment_date';

    /** The receipt's `payment_skipped` when the Finance payment came from this connection. */
    public const SKIPPED_ADOPTED = 'adopted_from_connection';

    /** Why an adopted payment that was given back in full is not linked; a posted one is not either. */
    public const REFUNDED = 'refunded';

    private readonly PaymentOrigins $origins;

    public function __construct(
        private readonly OperationRunner $runner,
        private readonly PaymentIntents $intents,
        private readonly ExternalReferenceRepository $references,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly OrderReferences $orders,
        ?PaymentOrigins $origins = null,
        private readonly ?ReviewQueue $reviews = null,
    ) {
        $this->origins = $origins ?? new PaymentOrigins($intents);
    }

    /**
     * @param int|null $remaining the capture's Finance payment, captured less refunded; null without Finance
     * @param bool $repriced internal: the attempt was just lowered to what is left, and is sent once more under its new key
     * @return array{payment_id: ?string, adopted: bool, skipped?: string, unlinked?: ?string} `skipped: refunded` when nothing is left to post,
     *     `adopted_from_connection` when aFina adopted the Finance payment from this connection
     * @throws EfakturaException
     */
    public function post(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, Capture $capture, EfakturaClient $client, ?int $remaining = null, bool $repriced = false): array
    {
        $currency = $invoice->currency !== '' ? $invoice->currency : $order->currency;

        if ($capture->money->currency !== $currency) {
            throw new OrderRefused(OrderRefused::CURRENCY_MISMATCH, "The capture is in {$capture->money->currency} and efaktura.sk invoice {$invoice->label()} in {$currency}.");
        }

        $stored = $this->references->find($this->query($connection, $capture->factRef));

        if ($stored !== null) {
            return ['payment_id' => $stored->externalId, 'adopted' => false];
        }

        $paidOn = $capture->paidAt->setTimezone($this->settings->timeZone($connection))->format('Y-m-d');
        $key = Keys::bounded('afinaefaktura/' . $connection->id() . '/invoice.payment/' . rawurlencode($invoice->id) . '/fact-' . $capture->factRef);
        $existing = $this->intents->find($connection->id(), $key);

        // Sending money back to where aFina adopted it from would count it twice there. An attempt that may have landed
        // is recovered first; the send itself looks again.
        if (($existing === null || ($existing->status === PaymentIntents::FAILED && $existing->paymentId === null)) && !$this->origins->mayExport($connection, $capture)) {
            return $this->skippedAdopted($connection, $order, $capture, $remaining);
        }

        $intent = $this->intents->claim($connection, $invoice->id, $capture->money->amount_minor, $remaining, $capture->financePaymentId, $currency, $paidOn, $capture->factRef, $key);

        if ($intent === null || $intent->status === PaymentIntents::VOID) {
            return ['payment_id' => null, 'adopted' => false, 'skipped' => 'refunded'];
        }

        // An attempt that may have landed keeps its amount: recovery looks for what was sent.
        $amount = $intent->amountMinor;
        $lowered = null;

        // The inbound side met the payment first and bound it to this intent.
        if ($intent->paymentId !== null) {
            return $this->finish($connection, $capture, $intent, $intent->paymentId, true);
        }

        $body = ['amount' => (new Money($amount, $currency))->toDecimalString(), self::DATE_FIELD => $paidOn];
        // The amount is in the key: an attempt retried at another amount is another request.
        $operationKey = Keys::bounded($key . '/amount-' . $amount);
        $request = new OperationRequest(
            idempotencyKey: $operationKey,
            class: OperationClass::FINANCIAL_WRITE,
            body: ['invoice_id' => $invoice->id, 'fact_ref' => $capture->factRef, 'amount_minor' => $amount, 'currency' => $currency, 'paid_on' => $paidOn],
            scope: self::SCOPE,
            connectionId: $connection->id(),
            environment: $connection->environment(),
            accountKey: $connection->accountKey(),
            target: 'invoice:' . $invoice->id,
            recovery: RecoveryStrategy::QUERY,
        );

        $refused = null;
        $doubt = null;
        // Set once this run reached the POST: only then does a refusal prove the export made nothing.
        $posted = false;
        $adopted = false;
        $result = $this->runner->run(
            $request,
            function () use ($client, $connection, $invoice, $body, $amount, $paidOn, $order, $intent, $remaining, $capture, $operationKey, $currency, &$refused, &$lowered, &$posted, &$adopted): array {
                if ($remaining !== null && $capture->financePaymentId !== null) {
                    $left = $this->intents->reprice($intent, $remaining, $capture->financePaymentId);

                    if ($left !== $amount) {
                        $lowered = $left;

                        throw new OperationNotSentException('The capture was refunded in part or in full before its payment was sent.');
                    }
                }

                // The intent is committed by now, so a storno that starts after this look finds it and stops.
                if ($this->orders->voidState($connection, $order->source, $order->localId) !== null) {
                    $refused = new Transient(Transient::UNKNOWN, "Invoice {$invoice->label()} is being cancelled with its order; the payment was not sent.", null, false);

                    throw new OperationNotSentException($refused->getMessage());
                }

                if (!$this->origins->mayExport($connection, $capture)) {
                    $adopted = true;

                    throw new OperationNotSentException('aFina adopted the Finance payment from this connection; the payment was not sent.');
                }

                $this->origins->exporting($connection, $order, $capture, $intent, new Money($amount, $currency));
                $posted = true;

                try {
                    $id = $client->post('invoices/' . rawurlencode($invoice->id) . '/payments', $body, [], $operationKey)->data['id'] ?? null;

                    if (!is_scalar($id) || (string) $id === '') {
                        throw new Transient(Transient::INVALID_RESPONSE, 'efaktura.sk answered the payment without an id.', 201);
                    }

                    return ['id' => (string) $id, 'adopted' => false];
                } catch (PolicyRefused $e) {
                    if ($e->errorCode !== ReviewRequired::ALREADY_PAID) {
                        $refused = $e;

                        throw new OperationNotSentException($e->getMessage());
                    }

                    // A payment recorded before this operation counts too (a person paired it by hand).
                    [$candidates] = $this->candidates($connection, $client, $invoice->id, $amount, $paidOn);

                    if (count($candidates) === 1) {
                        return ['id' => (string) $candidates[0]['id'], 'adopted' => true];
                    }

                    $refused = count($candidates) > 1 ? self::ambiguous($order, $invoice, $candidates) : new ReviewRequired(ReviewRequired::ALREADY_PAID, "efaktura.sk refused the payment: invoice {$invoice->label()} is already paid, and no payment of the same amount and date is on it.",
                        BuyerPayload::subjectKey($order), ['invoice_id' => $invoice->id, 'amount_minor' => $amount, 'paid_on' => $paidOn]);

                    throw new OperationNotSentException($e->getMessage());
                } catch (InDoubt $e) {
                    throw $e;
                } catch (Transient $e) {
                    if ($e->sent) {
                        throw $e;
                    }

                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                } catch (EfakturaException $e) {
                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                }
            },
            function (OperationContext $context) use ($connection, $client, $invoice, $capture, $amount, $paidOn, &$doubt): Recovery {
                return $this->recover($connection, $client, $invoice->id, $capture, $amount, $paidOn, $context, $doubt);
            },
        );

        if ($result->succeeded() && (string) ($result->result['id'] ?? '') !== '') {
            $id = (string) $result->result['id'];

            if (!$this->intents->bind($intent, $id)) {
                throw new ReviewRequired(ReviewRequired::IN_DOUBT_AMBIGUOUS, "efaktura.sk payment {$id} on invoice {$invoice->label()} is bound to another capture already; this capture's payment is not known.",
                    BuyerPayload::subjectKey($order), ['invoice_id' => $invoice->id, 'payment_ids' => [$id]]);
            }

            // Before the reference: once it exists, a redelivery returns early and would never tell.
            if (is_string($result->result['linked'] ?? null)) {
                $this->landedTwice($connection, $order, $intent, $id, $result->result['linked']);
            }

            return $this->finish($connection, $capture, $intent, $id, (bool) ($result->result['adopted'] ?? false));
        }

        // Adopted while an earlier attempt was in doubt, and that attempt proved absent: nothing is sent any more.
        if ($adopted) {
            $this->origins->failed($connection, $capture, $intent);
            $this->intents->fail($intent);

            return $this->skippedAdopted($connection, $order, $capture, $remaining);
        }

        // The send ran, so an earlier attempt at the old amount is known to be absent; the next records the new one.
        if ($lowered !== null) {
            $this->origins->failed($connection, $capture, $intent);
        }

        if ($lowered === 0) {
            return ['payment_id' => null, 'adopted' => false, 'skipped' => 'refunded'];
        }

        // Lowered: another amount is another request, under its own key; the old one keeps its history.
        if ($lowered !== null && !$repriced) {
            return $this->post($connection, $order, $invoice, $capture, $client, $remaining, true);
        }

        if ($refused !== null && $result->state === OperationState::PENDING) {
            if ($posted) {
                $this->origins->failed($connection, $capture, $intent);
            }

            if (!$refused->retryable()) {
                $this->intents->fail($intent);
            }

            throw $refused;
        }

        if ($result->state === OperationState::RUNNING || $result->state === OperationState::PENDING) {
            throw new Transient(Transient::UNKNOWN, 'Another worker is posting this payment right now.', null, false);
        }

        // The window has passed and the payment still cannot be told apart from another: a person decides.
        if ($doubt !== null) {
            throw self::ambiguous($order, $invoice, $doubt);
        }

        throw new InDoubt('Whether efaktura.sk recorded the payment is not known yet; it is looked up on the invoice before anything is sent again.');
    }

    /** The reference of a capture's efaktura.sk payment (`efaktura/payment/payment_fact/<fact ref>`). */
    public function query(Connection $connection, string $factRef): ReferenceQuery
    {
        return new ReferenceQuery(aFinaEfakturaServiceProvider::PROVIDER, self::ENTITY, self::LOCAL_TYPE, Capture::ref($factRef), $connection->id(), $connection->environment(), '', self::ROLE);
    }

    /** @return array{payment_id: null, adopted: bool, skipped: string, unlinked: ?string} */
    private function skippedAdopted(Connection $connection, OrderSnapshot $order, Capture $capture, ?int $remaining): array
    {
        return ['payment_id' => null, 'adopted' => false, 'skipped' => self::SKIPPED_ADOPTED,
            'unlinked' => $remaining === 0 ? self::REFUNDED : $this->origins->notFor($connection, $order, $capture)];
    }

    /** @return array{payment_id: string, adopted: bool} */
    private function finish(Connection $connection, Capture $capture, PaymentIntent $intent, string $paymentId, bool $adopted): array
    {
        // Before the reference: once it exists, a redelivery returns early and would leave the origin open.
        $this->origins->exported($connection, $capture, $intent, $paymentId);
        $this->references->attach(new ReferenceBinding($this->query($connection, $capture->factRef), $paymentId, ['event_id' => $capture->eventId]));

        return ['payment_id' => $paymentId, 'adopted' => $adopted];
    }

    /** Raised once per pair, also after it was closed; nothing is deleted in efaktura.sk. */
    private function landedTwice(Connection $connection, OrderSnapshot $order, PaymentIntent $intent, string $paymentId, string $linked): void
    {
        $ids = [$paymentId, $linked];
        sort($ids, SORT_STRING);
        $subject = ReviewQueue::subject(BuyerPayload::subjectKey($order) . ':payments:' . implode('+', $ids));

        if ($this->reviews !== null && !$this->reviews->raised($connection->id(), ReviewRequired::PAYMENT_LANDED_TWICE, $subject)) {
            $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::PAYMENT_LANDED_TWICE, $subject, ['order_id' => $order->localId,
                'invoice_id' => $intent->invoiceId, 'payment_ids' => $ids, 'amount_minor' => $intent->amountMinor, 'paid_on' => $intent->paidOn]);
        }
    }

    /** @param list<array<string, mixed>>|null $doubt set to the candidates when they cannot be told apart after the window */
    private function recover(Connection $connection, EfakturaClient $client, string $invoiceId, Capture $capture, int $amount, string $paidOn, OperationContext $context, ?array &$doubt): Recovery
    {
        $sent = $context->lastDispatchedAt ?? $context->createdAt;
        $margin = (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);

        // Our write may still land until the window ends: a lone equal payment before then may be someone else's.
        if ($sent !== null && $this->clock->now()->getTimestamp() - $sent->getTimestamp() <= $margin) {
            return Recovery::inconclusive('the payment may still be in flight');
        }

        try {
            [$candidates, $listed, $payments] = $this->candidates($connection, $client, $invoiceId, $amount, $paidOn);
        } catch (EfakturaException $e) {
            return Recovery::inconclusive($e->errorCode);
        }

        // The invoice lists no payments at all: nothing can be told apart, and absence is not proven.
        if (!$listed) {
            $doubt = [];

            return Recovery::inconclusive('IN_DOUBT_AMBIGUOUS: efaktura.sk does not list the payments of the invoice');
        }

        $since = $context->createdAt === null ? null : $context->createdAt->getTimestamp() - 60;
        $created = static fn (array $p): ?int => is_string($p['created_at'] ?? null) && strtotime($p['created_at']) !== false ? strtotime($p['created_at']) : null;
        $until = $sent === null ? null : $sent->getTimestamp() + $margin;
        $inWindow = array_values(array_filter($candidates, static fn (array $p) => $created($p) !== null
            && ($since === null || $created($p) >= $since) && ($until === null || $created($p) <= $until)));
        // Without created_at, or recorded after our write could have landed: not ours for sure, so never absent either.
        $unknown = array_values(array_filter($candidates, static fn (array $p) => $created($p) === null || ($until !== null && $created($p) > $until)));

        if (count($inWindow) === 1 && $unknown === []) {
            $id = (string) $inWindow[0]['id'];
            // Kept in the operation's result, so a worker that stops before the review is raised still raises it.
            $linked = $this->origins->linkedTo($connection, $capture, $id, $payments);

            return Recovery::found(['id' => $id, 'adopted' => true] + ($linked === null ? [] : ['linked' => $linked]));
        }

        if ($inWindow === [] && $unknown === []) {
            return Recovery::absent();
        }

        $doubt = [...$inWindow, ...$unknown];

        return Recovery::inconclusive('IN_DOUBT_AMBIGUOUS: the payment cannot be told apart from another of the same amount and date');
    }

    /**
     * Payments on the invoice of the amount and date that no intent holds, by id, and whether the invoice lists its
     * payments at all; then all it lists.
     *
     * @return array{0: list<array<string, mixed>>, 1: bool, 2: array<array-key, mixed>}
     */
    private function candidates(Connection $connection, EfakturaClient $client, string $invoiceId, int $amount, string $paidOn): array
    {
        $invoice = $client->get('invoices/' . rawurlencode($invoiceId))->data;
        $this->reviews?->paymentsRead($connection->id(), $invoiceId, $invoice);

        if (!is_array($invoice['payments'] ?? null)) {
            return [[], false, []];
        }

        $currency = is_string($invoice['currency'] ?? null) ? strtoupper($invoice['currency']) : '';
        $bound = $this->intents->boundPayments($connection->id(), $invoiceId);
        $payments = array_values(array_filter($invoice['payments'], static fn ($p) => is_array($p)
            && is_scalar($p['id'] ?? null) && (string) $p['id'] !== '' && !in_array((string) $p['id'], $bound, true)
            && substr((string) ($p[self::DATE_FIELD] ?? $p['paid_on'] ?? $p['date'] ?? ''), 0, 10) === $paidOn
            && IssuedInvoice::minor($p['amount'] ?? null, $currency) === $amount));
        usort($payments, static fn (array $a, array $b) => strcmp((string) $a['id'], (string) $b['id']));

        return [$payments, true, $invoice['payments']];
    }

    /** @param list<array<string, mixed>> $candidates */
    private static function ambiguous(OrderSnapshot $order, IssuedInvoice $invoice, array $candidates): ReviewRequired
    {
        $ids = array_map(static fn (array $p) => (string) $p['id'], array_slice($candidates, 0, 20));
        $message = $candidates === []
            ? "efaktura.sk does not list the payments of invoice {$invoice->label()}, so whether this capture's payment landed cannot be told; nothing was sent again."
            : count($candidates) . " payments of the same amount and date on efaktura.sk invoice {$invoice->label()} cannot be told apart from this capture's; none was adopted.";

        return new ReviewRequired(ReviewRequired::IN_DOUBT_AMBIGUOUS, $message, BuyerPayload::subjectKey($order), array_filter(['invoice_id' => $invoice->id, 'payment_ids' => $ids ?: null]));
    }
}
