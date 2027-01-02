<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Export;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentRecipient;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerAssignment;
use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Documents\RecipientCheck;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFina\References\ReferenceException;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Documents\DocumentRecorder;
use Elcreator\aFinaEfaktura\Documents\HoldDeadlines;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\InDoubt;
use Elcreator\aFinaEfaktura\Exceptions\LookupDeferred;
use Elcreator\aFinaEfaktura\Exceptions\NotTheIssuer;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Exceptions\Unbuildable;
use Elcreator\aFinaEfaktura\Exceptions\WaitingFor;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Elcreator\aFinaEfaktura\Invoice\InvoiceBuilder;
use Elcreator\aFinaEfaktura\Invoice\InvoiceContext;
use Elcreator\aFinaEfaktura\Invoice\CreateIntent;
use Elcreator\aFinaEfaktura\Invoice\CreateIntents;
use Elcreator\aFinaEfaktura\Invoice\InvoiceDraft;
use Elcreator\aFinaEfaktura\Invoice\InvoiceIssuer;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Orders\OrderReader;
use Elcreator\aFinaEfaktura\Payments\PaymentPoster;
use Elcreator\aFinaEfaktura\Peppol\Eligibility;
use Elcreator\aFinaEfaktura\Peppol\FirstTries;
use Elcreator\aFinaEfaktura\Peppol\NoRecipientActions;
use Elcreator\aFinaEfaktura\Peppol\ParticipantId;
use Elcreator\aFinaEfaktura\Peppol\PeppolSender;
use Elcreator\aFinaEfaktura\Peppol\RecipientLookup;
use Elcreator\aFinaEfaktura\Peppol\RecipientResult;
use Elcreator\aFinaEfaktura\Peppol\SendWindow;
use Elcreator\aFinaEfaktura\Refunds\CancellationStart;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Routing\RouteDecision;
use Elcreator\aFinaEfaktura\Routing\Router;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * Issues the invoice of an order, sends it through Peppol and posts its payments (spec §10.3, §12.1), for every
 * trigger:
 *
 * 1. the order goes to its routed connection only; an invoice found here ensures the route pin;
 * 2. a capture issues the invoice only under `on_payment`, when it is no deposit and the captures (less refunds)
 *    cover the order total; otherwise it parks on the order subject and is woken when the invoice is recorded;
 *    then, before anything is sent, aFina says whether efaktura.sk issues for the order (claim(), NotTheIssuer). What is
 *    done for an invoice that exists asks nobody;
 * 3. Peppol eligibility: unknown is a review (parked on the order) while Eligibility::held(); an invoice
 *    without Peppol is issued only under `invoice.scope = all`;
 * 4. Peppol expected: the recipient lookup (its window kept in FirstTries); a buyer not registered is held (the
 *    review PEPPOL_NO_RECIPIENT, parked; nothing issued; the `issue_by` deadline kept) until the operator decides
 *    (Peppol\NoRecipientActions: issue and send anyway, or the alternative path, never sent through Peppol);
 *    after `send.cutoff_local` a new invoice waits until 00:05;
 * 5. the route pin, the buyer findings, the payload, `invoice.create` (InvoiceIssuer) and the order's reference;
 * 6. the K44 document right away (DocumentRecorder), then the Peppol send (PeppolSender);
 * 7. a capture's payment once the invoice is final (DocumentRecorder::gate()), then linked to the document.
 */
final class InvoiceExporter
{
    public const ON_PAYMENT = 'on_payment';
    public const ON_STATUS = 'on_status';
    public const MANUAL = 'manual';
    public const DOCUMENT_TYPE = 'invoice';

    /** IssuerDecision::$rule of an order a person gave to a service. */
    private const CHOSEN = 'operator';

    /** The same of the only service of the shop. */
    private const SOLE = 'only';

    /** Reviews about an invoice not issued yet. */
    private const BEFORE_ISSUE = [ReviewRequired::BUYER_IDS_MISMATCH, ReviewRequired::BUYER_ICO_INVALID, ReviewRequired::TOTAL_MISMATCH, ReviewRequired::PEPPOL_ELIGIBILITY_UNKNOWN,
        ReviewRequired::PEPPOL_LOOKUP_UNAVAILABLE, ReviewRequired::PEPPOL_NO_RECIPIENT, ReviewRequired::CHOSEN_NOT_PEPPOL, ReviewRequired::ISSUE_DEADLINE_NEAR, ReviewRequired::ISSUE_DEADLINE_MISSED];

    /** @param \Closure(OrderSnapshot): ?list<PaymentRecord> $financePayments the order's Finance payments (OrderPayments), none without Finance, null when not all were read */
    public function __construct(
        private readonly Router $router,
        private readonly OrderReferences $references,
        private readonly BuyerPayload $buyers,
        private readonly Eligibility $eligibility,
        private readonly RecipientLookup $lookup,
        private readonly FirstTries $firstTries,
        private readonly SendWindow $window,
        private readonly InvoiceBuilder $builder,
        private readonly InvoiceIssuer $issuer,
        private readonly DocumentRecorder $documents,
        private readonly HoldDeadlines $holds,
        private readonly PeppolSender $sender,
        private readonly PaymentPoster $payments,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly \Closure $financePayments,
        private readonly CancellationStart $cancellationStart,
        private readonly DocumentIssuers $issuers,
        private readonly ReviewQueue $reviews,
    ) {
    }

    /**
     * Every review raised here blocks the issue, the send or the payment of this delivery, so it parks the delivery:
     * woken by the order and by the review's close (a review raised as informational elsewhere is parked here too).
     *
     * @param list<string> $orderState why an order whose create is recovered may no longer be invoiced (`cancelled`,
     *        `deleted`): an invoice recovered for it is recorded and held, never sent
     * @param string $actor who issues it by hand, such as `manager:5`; empty for a delivery
     * @return array<string, mixed> the delivery receipt: `skipped`, or the invoice, its K44 document, the send and the payment
     * @throws EfakturaException
     */
    public function export(Connection $connection, OrderSnapshot $order, EfakturaClient $client, string $trigger, ?Capture $capture = null, ?\DateTimeImmutable $triggerAt = null,
        array $orderState = [], string $actor = ''): array
    {
        try {
            return $this->exportOrder($connection, $order, $client, $trigger, $capture, $triggerAt, $orderState, $actor);
        } catch (ReviewRequired $e) {
            throw $e->parks ? $e : self::parked($e, [self::orderSubject($order)]);
        }
    }

    /**
     * @param list<string> $orderState
     * @return array<string, mixed>
     */
    private function exportOrder(Connection $connection, OrderSnapshot $order, EfakturaClient $client, string $trigger, ?Capture $capture, ?\DateTimeImmutable $triggerAt,
        array $orderState, string $actor): array
    {
        $invoice = $this->references->invoice($connection, $order);
        $receipt = [];
        $check = null;
        $void = $invoice === null ? null : $this->references->voidState($connection, $order->source, $order->localId);

        // Cancelled (or credited in full) with its order: never sent, paid or issued a second time, also when the order is active again.
        if ($void === OrderReferences::VOID_DONE) {
            return ['skipped' => OrderReferences::voidedAs($this->references->metadata($connection, $order)), 'order_local_id' => $order->localId, 'invoice_id' => $invoice->id];
        }

        if ($void !== null) {
            throw new Transient(Transient::UNKNOWN, "Invoice {$invoice->label()} is being cancelled or credited with its order; nothing is sent or paid until that is known.", null, false);
        }

        $earlier = $invoice === null ? $this->issuer->unsettled($connection, $order) : null;
        $earlier = $earlier === null ? null : $this->claimAttempt($connection, $order, $client, $earlier, $actor);
        $issuedNow = false;

        if ($earlier !== null) {
            // An attempt that may have landed is recovered first: the gates below hold back only a new create.
            [$invoice, $drift] = $this->recover($connection, $order, $client, $trigger, $capture, $triggerAt, $earlier);
            $receipt += array_filter(['drift_minor' => $drift], static fn ($v) => $v !== null && $v !== 0);
        } else {
            try {
                $route = $this->router->route($order);
            } catch (EfakturaException $e) {
                if ($invoice === null && ($capture === null || $this->covers($connection, $order, $capture))) {
                    $this->claim($connection, $order, $actor, ''); // another service's order needs no route of ours
                }

                throw $e;
            }

            if ($invoice !== null) {
                $this->ensurePinned($connection, $order, $route);
            } elseif (!$route->isFor($connection)) {
                return ['skipped' => 'other_connection', 'connection_id' => $route->connectionId];
            }
        }

        if ($invoice === null) {
            if ($capture !== null) {
                $this->mayIssue($connection, $order, $capture);
            }

            $issued = $this->issue($connection, $order, $client, $route, $trigger, $capture, $triggerAt, $this->claim($connection, $order, $actor));

            if ($issued === null) {
                return ['skipped' => 'not_peppol', 'order_local_id' => $order->localId];
            }

            [$invoice, $drift, $check] = $issued;
            $issuedNow = true;
            $receipt += array_filter(['drift_minor' => $drift], static fn ($v) => $v !== null && $v !== 0);
        }

        $invoice = $this->dated($connection, $order, $client, $invoice);
        $meta = $this->references->metadata($connection, $order);
        $peppol = ($meta['peppol']['expected'] ?? false) === true;
        $documentId = $this->references->documentId($connection, $order) ?? $this->recordIssued($connection, $order, $invoice, $peppol, $check);
        $this->issuer->recorded($connection, $order);
        // An order older than the package may be cancelled with its very next event.
        $this->cancellationStart->seenOpen($connection, $order);
        $receipt = ['invoice_id' => $invoice->id, 'number' => $invoice->label(), 'document_id' => $documentId, 'peppol' => $peppol ? 'expected' : 'not_expected']
            + $receipt + array_filter(['adopted' => $invoice->adopted ?: null, 'delivery_country_assumed' => $meta['delivery_country_assumed'] ?? null]);
        // The operator's alternative path for a buyer outside Peppol, read on every path that reaches here (a recovered
        // create skips issue()): never sent through Peppol.
        $decision = $peppol && ($meta['sent'] ?? false) !== true ? $this->holds->decision($connection, $order) : null;
        $setAside = ($meta['delivery_path'] ?? null) !== HoldDeadlines::ALTERNATIVE && $this->alternativeEnded($connection, $decision);
        $decision = $setAside ? null : $decision;
        $alternative = ($meta['delivery_path'] ?? null) === HoldDeadlines::ALTERNATIVE || ($decision['action'] ?? null) === HoldDeadlines::ALTERNATIVE;
        // A send refused for a buyer outside Peppol is never repeated (A.19), also once the buyer registers.
        $sending = $peppol && !$alternative && ($meta['sent'] ?? false) !== true && !$this->documents->sendRefused($connection, $documentId);

        if ($alternative) {
            $receipt['delivery_path'] = HoldDeadlines::ALTERNATIVE;
        }

        // Recorded in K44 as issued; a send or a payment needs its K44 document. Every delivery of the invoiced
        // order passes the hold gate, whatever path issued the invoice.
        if ($sending || $capture !== null) {
            $this->documents->requireDocument($connection, $order, $invoice, $documentId);
        }

        $this->gate($connection, $order, $invoice, $orderState);

        if ($alternative && ($meta['delivery_path'] ?? null) !== HoldDeadlines::ALTERNATIVE && $decision !== null) {
            $this->documents->requireDocument($connection, $order, $invoice, $documentId);
            $this->documents->alternativeDelivery($connection, $order->source, $order->localId, $invoice, $documentId, $decision, BuyerPayload::subjectKey($order));
        } elseif ($alternative) {
            $this->documents->ensureAlternativeOriginal($connection, $order, $invoice, $documentId);
        }

        if ($sending && $setAside && !$issuedNow) {
            // Issued under the set-aside decision, so issue() never looked the buyer up for this send.
            $this->recipientForSend($connection, $order, $invoice, $documentId);
        }

        if ($sending) {
            $receipt['sent'] = $this->sender->send($connection, $order, $invoice, $documentId)['status'];
        }

        if ($capture !== null) {
            $this->documents->gate($connection, $order, $invoice, $documentId, $peppol);

            // An intent from an earlier attempt goes through the poster whatever is left now: it may have landed.
            $posted = $this->payments->post($connection, $order, $invoice, $capture, $client, $this->remaining($order, $capture));

            $adopted = ($posted['skipped'] ?? null) === PaymentPoster::SKIPPED_ADOPTED;
            $unlinked = $adopted ? $posted['unlinked'] ?? null : null;

            if (isset($posted['skipped']) && (!$adopted || $unlinked !== null)) {
                return $receipt + ['payment_skipped' => $posted['skipped']] + ($adopted ? ['payment_not_linked' => $unlinked] : []);
            }

            $this->documents->linkPayment($documentId, $capture->paymentId);

            if ($adopted) {
                return $receipt + ['payment_skipped' => $posted['skipped'], 'payment_linked' => true];
            }

            $receipt['payment_id'] = $posted['payment_id'];

            if ($posted['adopted']) {
                $receipt['payment_adopted'] = true;
            }
        }

        return $receipt;
    }

    /**
     * Whether efaktura.sk issues for the order, as aFina decides for all its services (aFina's
     * docs/integration/document-issuer.md): before the first request and again at every attempt.
     *
     * @param string|null $connectionId the connection that will issue, '' when none is routed
     * @throws NotTheIssuer
     */
    private function claim(Connection $connection, OrderSnapshot $order, string $actor, ?string $connectionId = null): IssuerDecision
    {
        $decision = $this->issuers->claim($order, aFinaEfakturaServiceProvider::PROVIDER, $connectionId ?? $connection->id(), $actor);

        if ($decision->isMine()) {
            return $decision;
        }

        if ($decision->status === IssuerDecision::OTHER) {
            $this->release($connection, $order, $decision->owner);
        }

        throw new NotTheIssuer($decision);
    }

    /**
     * The claim before a create that may have landed is sent again. While the order is not ours (a conflict) the create is
     * only looked up, so aFina learns what became of it: found, it is our own document; proven absent, the order is
     * decided again without it.
     *
     * @return CreateIntent|null null: there is no such create any more and the order is ours
     * @throws EfakturaException
     */
    private function claimAttempt(Connection $connection, OrderSnapshot $order, EfakturaClient $client, CreateIntent $earlier, string $actor): ?CreateIntent
    {
        if ($earlier->status !== CreateIntents::PENDING) {
            return $earlier;
        }

        try {
            $this->claim($connection, $order, $actor);

            return $earlier;
        } catch (NotTheIssuer $e) {
            $this->issuer->recoverStored($connection, $earlier, $client);
            $left = $this->issuer->unsettled($connection, $order);

            if ($left?->status === CreateIntents::PENDING) {
                // Ended for good now, nobody would ever learn whether the invoice exists: looked up again instead.
                throw $e->other() && $left->orderNumber !== null
                    ? new InDoubt("Whether efaktura.sk issued the invoice of order {$order->localId} before {$e->decision->owner} got the order is not known yet; nothing is sent again.") : $e;
            }

            if ($left === null) {
                $this->claim($connection, $order, $actor);
            }

            return $left;
        }
    }

    /** Nothing was issued here and another service issues: what waited here for a person has no object any more. */
    private function release(Connection $connection, OrderSnapshot $order, string $owner): void
    {
        $this->holds->close($connection, $order->source, $order->localId, HoldDeadlines::ISSUE_BY, HoldDeadlines::VOID);

        foreach ($this->reviews->openFor($connection->id(), BuyerPayload::subjectKey($order)) as $item) {
            if (!in_array($item->code, self::BEFORE_ISSUE, true) || isset($item->details['invoice_id'])) {
                continue;
            }

            try {
                $this->reviews->resolve($item->id, aFinaEfakturaServiceProvider::SOURCE, "The documents of the order are not issued by efaktura.sk ({$owner}).", ['action' => 'other_issuer']);
            } catch (\PDOException $e) {
                throw $e;
            } catch (\RuntimeException) {
                // Closed by a person meanwhile.
            }
        }
    }

    /**
     * @param IssuerDecision $claimed aFina's decision that the order is ours
     * @return array{0: IssuedInvoice, 1: ?int, 2: ?RecipientCheck}|null the invoice, the drift
     *         of efaktura.sk's total from the draft (created only) and the discovery check; null: no invoice under
     *         `invoice.scope = peppol_only`
     * @throws EfakturaException
     */
    private function issue(Connection $connection, OrderSnapshot $order, EfakturaClient $client, RouteDecision $route, string $trigger, ?Capture $capture, ?\DateTimeImmutable $triggerAt,
        IssuerDecision $claimed): ?array
    {
        $subjectKey = BuyerPayload::subjectKey($order);
        $wakeOn = [self::orderSubject($order)];
        $decision = $this->eligibility->forOrder($connection, $order, $this->clock->now(), self::DOCUMENT_TYPE);
        $chosen = $claimed->rule === self::CHOSEN;
        $decision = $chosen ? Eligibility::byOperator($decision) : $decision;

        try {
            $this->eligibility->guard($decision, $connection, $subjectKey);
        } catch (ReviewRequired $e) {
            throw self::parked($e, $wakeOn);
        }

        if (!$decision->expected() && (string) $this->settings->get($connection, 'invoice.scope', 'peppol_only') !== 'all') {
            // Given to efaktura.sk by a person, or before the order changed: no other service issues, so never in silence.
            if ($chosen || ($claimed->rule !== self::SOLE && count($this->issuers->issuing($connection->environment())) > 1)) {
                throw new ReviewRequired(ReviewRequired::CHOSEN_NOT_PEPPOL, "Order {$order->localId} was given to efaktura.sk, which issues only invoices that go through Peppol ("
                    . implode(', ', $decision->reasons) . '); nothing is issued.', $subjectKey, ['reasons' => $decision->reasons, 'order_id' => $order->localId], true, $wakeOn);
            }

            return null;
        }

        $buyer = $this->buyers->build($connection, $order);

        foreach (Eligibility::findings($buyer, $decision) as $finding) {
            throw new ReviewRequired($finding->code, "The buyer of order {$order->localId} needs a look (" . implode(', ', $finding->fields) . '); nothing is issued until a person decides.',
                $subjectKey, ['fields' => $finding->fields, 'order_id' => $order->localId], true, $wakeOn);
        }

        $check = null;

        if ($decision->expected()) {
            $participant = ParticipantId::forBuyer($buyer->ids->dic, $connection->environment())
                ?? throw self::parked(new ReviewRequired(ReviewRequired::PEPPOL_ELIGIBILITY_UNKNOWN, "The buyer of order {$order->localId} has no DIČ for Peppol.", $subjectKey, ['fields' => ['dic']]), $wakeOn);
            $decided = $this->holds->decision($connection, $order);
            $decided = $this->alternativeEnded($connection, $decided) ? null : $decided;

            if ($decided !== null) {
                // The operator decided on the hold (EF07): issue whatever the lookup says now; it only adds the check.
                try {
                    $result = $this->lookup->lookup($connection, $participant);
                    $check = $result->unknown() ? null : $result->toRecipientCheck();
                } catch (EfakturaException) {
                    $check = null;
                }
            } else {
                $result = $this->lookupRecipient($connection, $participant, $subjectKey, $wakeOn);

                if ($result->notRegistered()) {
                    throw $this->hold($connection, $order, $participant, $capture, $triggerAt, $wakeOn);
                }

                $check = $result->toRecipientCheck();
            }
        }

        // Pinned before the create: a route that changed meanwhile cannot let two connections issue.
        $this->ensurePinned($connection, $order, $route);
        // The send cut-off holds back every new create attempt; one that may have landed is still recovered.
        $beforeNewAttempt = $decision->expected() ? fn () => $this->window->beforeCreate($connection) : null;

        $assumed = array_filter(['delivery_country_assumed' => $this->eligibility->assumedDelivery($connection, $order)]);
        // Kept with the attempt too: the setting may be another when a lost answer is recovered.
        $context = self::context($trigger, $capture, $triggerAt) + $assumed;
        [$invoice, $draft] = $this->issuer->issue($connection, $order, $this->draft($connection, $order, $context), $client, self::DOCUMENT_TYPE,
            $beforeNewAttempt, $decision->expected(), $context);

        $this->references->attach($connection, $order, $invoice, ['peppol' => $decision->toArray()] + $assumed);
        $drift = $draft !== null && $invoice->totalMinor !== null ? $invoice->totalMinor - $draft->total->amount_minor : null;

        return [$invoice, $drift, $check];
    }

    /**
     * The recovery of a create that may have landed (pending) or was answered (created), before eligibility, the
     * payments' coverage or the recipient are looked at again: an invoice that exists is adopted and recorded whatever
     * the order became, and changeHold() holds it when the order changed. Proven absent, the next run starts a new
     * create through every gate. Peppol is expected as the attempt was decided. A step that needs the current order
     * (its route and pin, the build: lines, mappings, tax, buyer) cannot block the lookup: when it fails, the create
     * is recovered from its intent alone (recoverFromIntent, `unbuildable`).
     *
     * @return array{0: IssuedInvoice, 1: ?int} the invoice and the drift of its total from the draft (sent again only)
     * @throws EfakturaException
     */
    private function recover(Connection $connection, OrderSnapshot $order, EfakturaClient $client, string $trigger, ?Capture $capture,
        ?\DateTimeImmutable $triggerAt, CreateIntent $earlier): array
    {
        $absent = static fn () => throw new Transient(Transient::UNKNOWN, "The earlier create of order {$order->localId} was proven not issued; the next run checks the order before a new one.", null, false);

        try {
            $this->ensurePinned($connection, $order, $this->router->route($order));
        } catch (EfakturaException $e) {
            $this->recoverFromIntent($connection, $earlier, $client, 'unbuildable', $e->errorCode);
            $absent();
        }

        try {
            // Rebuilt with the attempt's own context, so an unchanged order gives the body that was sent.
            $context = $earlier->buildContext !== [] ? $earlier->buildContext : self::context($trigger, $capture, $triggerAt);
            [$invoice, $draft] = $this->issuer->issue($connection, $order, $this->draft($connection, $order, $context), $client, self::DOCUMENT_TYPE, $absent);
        } catch (Unbuildable $e) {
            $this->recoverFromIntent($connection, $earlier, $client, 'unbuildable', $e->errorCode);
            $absent();
        }

        $this->references->attach($connection, $order, $invoice, ['peppol' => ['expected' => $earlier->peppolExpected === true, 'reasons' => ['recovered_attempt']]]
            + array_intersect_key($earlier->buildContext, ['delivery_country_assumed' => 0]));

        return [$invoice, $draft !== null && $invoice->totalMinor !== null ? $invoice->totalMinor - $draft->total->amount_minor : null];
    }

    /**
     * Whether the order has an invoice in the connection, or a create that may have landed: its reference, or a create
     * intent pending or created. Such an order goes around every filter of the order (cancelled, deleted, status) to
     * export(), whose hold gate holds what may no longer be sent or paid; only an order without one keeps the filters.
     */
    public function invoiced(Connection $connection, string $source, string $localId): bool
    {
        return $this->earlierCreate($connection, $source, $localId) !== null || $this->references->existsFor($connection, $source, $localId);
    }

    /**
     * Why this connection would not invoice an order without an invoice or a pending create, as far as is known now
     * without a request: given to another service, or to none, by aFina (`other_issuer`, for good unless an operator
     * changes it), pinned to another connection (`other_connection`, for good), routed to another by the
     * current rules (`routed_elsewhere`) or outside Peppol under `invoice.scope = peppol_only` (`not_peppol`); null
     * when it may be invoiced, also when routing or the Peppol decision cannot tell yet. Only the pin is durable: the
     * rules, the buyer and the settings may still change.
     */
    public function neverInvoiced(Connection $connection, OrderSnapshot $order): ?string
    {
        $owner = $this->issuers->assignment(OrderIdentity::of($order));

        if ($owner?->state === IssuerAssignment::ASSIGNED && $owner->provider !== aFinaEfakturaServiceProvider::PROVIDER) {
            // Asked with claim(), so that aFina runs this delivery again when an operator gives the order to efaktura.sk.
            return $this->issuers->claim($order, aFinaEfakturaServiceProvider::PROVIDER)->status === IssuerDecision::OTHER ? 'other_issuer' : null;
        }

        try {
            $route = $this->router->route($order);

            if (!$route->isFor($connection)) {
                return $route->pinned ? 'other_connection' : 'routed_elsewhere';
            }

            $decision = $this->eligibility->forOrder($connection, $order, $this->clock->now(), self::DOCUMENT_TYPE);
        } catch (EfakturaException) {
            return null;
        }

        // As issue(): what a person still has to decide is not "never".
        $held = $this->eligibility->held($decision, $connection) || $owner?->rule === self::CHOSEN;

        return !$decision->expected() && !$held && (string) $this->settings->get($connection, 'invoice.scope', 'peppol_only') !== 'all' ? 'not_peppol' : null;
    }

    /**
     * Exports an order that invoiced() names, around the order's filters: read whatever its state, and the hold gate
     * holds a cancelled or deleted order before any send or payment. An order that cannot be read is recovered from
     * its create intent alone. Deliveries and efaktura:invoice both come this way.
     *
     * @return array<string, mixed>
     * @throws OrderRefused the order's own refusal, when there is no invoice to keep
     */
    public function exportInvoiced(Connection $connection, OrderReader $orders, string $source, string $localId, EfakturaClient $client, string $trigger,
        ?Capture $capture = null, ?\DateTimeImmutable $triggerAt = null, string $actor = ''): array
    {
        $earlier = $this->earlierCreate($connection, $source, $localId);

        // Any refusal of the order (unknown, no source, another environment) is recovered from the intent alone.
        try {
            $order = $orders->readAny($connection, $localId);
        } catch (OrderRefused $e) {
            if ($earlier !== null) {
                $this->recoverFromIntent($connection, $earlier, $client, 'unreadable', $e->errorCode); // returns only when proven absent
            }

            throw $e;
        }

        if ($order->source !== $source) {
            if ($earlier !== null) {
                $this->recoverFromIntent($connection, $earlier, $client, 'unreadable', OrderRefused::ORDER_NOT_FOUND);
            }

            return ['skipped' => 'other_source', 'order_local_id' => $localId];
        }

        return $this->export($connection, $order, $client, $trigger, $capture, $triggerAt, $orders->state($connection, $order), $actor);
    }

    /**
     * @return list<CreateIntent> the order id's create intents, pending or created, in any connection and source
     */
    public function earlierCreatesFor(string $localId): array
    {
        return $this->issuer->unsettledForLocalId($localId);
    }

    /** The order's create intent, pending (may have landed) or created; null when there is none or it failed. */
    public function earlierCreate(Connection $connection, string $source, string $localId): ?CreateIntent
    {
        return $this->issuer->unsettledFor($connection, $source, $localId);
    }

    /**
     * The recovery of a create whose order cannot be read (`unreadable`) or no longer builds an invoice
     * (`unbuildable`), from its intent alone (InvoiceIssuer::recoverStored): an invoice found is held on
     * ORDER_CHANGED_AFTER_ISSUE with that field and the failure's code (never its values) until the order can be used
     * again and the review is closed; it is recorded in K44 then, as its record needs the order.
     *
     * Returns only when the attempt is proven absent: there is no invoice to keep.
     *
     * @throws EfakturaException ReviewRequired (the hold), InDoubt while it is not known
     */
    public function recoverFromIntent(Connection $connection, CreateIntent $earlier, EfakturaClient $client, string $reason, ?string $code = null): void
    {
        $invoice = $this->issuer->recoverStored($connection, $earlier, $client);

        if ($invoice !== null) {
            throw $this->issuer->holdGate($connection, $earlier, [$reason], $reason . ':' . $code, $invoice->id, $code)
                ?? new Transient(Transient::UNKNOWN, "Order {$earlier->orderLocalId} cannot be used now; its invoice {$invoice->label()} is recorded and sent once it can.", null, false);
        }

        if ($this->issuer->unsettledFor($connection, $earlier->commerceSource, $earlier->orderLocalId) === null) {
            return;
        }

        throw new InDoubt("Whether efaktura.sk issued the invoice of order {$earlier->orderLocalId} is not known yet; it is recovered before anything else.");
    }

    /**
     * The hold gate before the send and the payments: the order rebuilt with the context and on the issue date the
     * intent stored, compared with its payload hash and order number, plus a state that bars the invoice (`cancelled`,
     * `deleted`) and a build that fails (`unbuildable`). InvoiceIssuer::holdGate holds what no closed review accepted.
     *
     * @param list<string> $orderState
     * @throws ReviewRequired ORDER_CHANGED_AFTER_ISSUE
     */
    private function gate(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, array $orderState): void
    {
        $intent = $this->issuer->intent($connection, $order);

        if ($intent === null) {
            return; // nothing stored to compare with
        }

        $fields = [];
        $code = null;

        try {
            $current = $intent->buildContext === [] ? null : ($this->draft($connection, $order, $intent->buildContext))($this->issuer->dated($connection, $intent->issueDate));
            $hash = $current === null ? $intent->payloadHash : InvoiceIssuer::hash($current);
            $number = $current === null ? null : (string) ($current->payload['order_number'] ?? '');

            if ($intent->orderNumber !== null && $number !== null && $number !== $intent->orderNumber) {
                $fields[] = 'order_number';
            }

            if ($hash !== $intent->payloadHash) {
                $fields[] = 'payload';
            }

            $identity = $hash;
        } catch (EfakturaException $e) {
            $fields[] = 'unbuildable';
            $code = $e->errorCode;
            $identity = 'unbuildable:' . $e->errorCode;
        }

        $hold = $this->issuer->holdGate($connection, $intent, [...$fields, ...$orderState], $identity . '|' . implode(',', $orderState), $invoice->id, $code);

        if ($hold !== null) {
            throw $hold;
        }
    }

    /** @return array{paid_at: ?string, trigger_at: ?string, trigger: string, method: ?string} what the build takes besides the order */
    private static function context(string $trigger, ?Capture $capture, ?\DateTimeImmutable $triggerAt): array
    {
        $at = $triggerAt ?? $capture?->paidAt;

        return [
            'paid_at' => $capture?->paidAt->format(\DateTimeInterface::ATOM),
            'trigger_at' => $at?->format(\DateTimeInterface::ATOM),
            'trigger' => $trigger,
            'method' => $capture?->methodCode === null ? null : mb_substr($capture->methodCode, 0, 64),
        ];
    }

    /**
     * @param array{paid_at?: ?string, trigger_at?: ?string, trigger?: string, method?: ?string} $context
     * @return \Closure(\DateTimeImmutable): InvoiceDraft
     */
    private function draft(Connection $connection, OrderSnapshot $order, array $context): \Closure
    {
        $paidAt = isset($context['paid_at']) ? new \DateTimeImmutable($context['paid_at']) : null;
        $triggerAt = isset($context['trigger_at']) ? new \DateTimeImmutable($context['trigger_at']) : null;

        return fn (\DateTimeImmutable $now) => $this->builder->build($connection, $order, new InvoiceContext(
            now: $now,
            paymentDate: $paidAt,
            triggerDate: $triggerAt,
            trigger: (string) ($context['trigger'] ?? self::ON_PAYMENT),
            paymentMethodCode: $context['method'] ?? null,
            documentType: self::DOCUMENT_TYPE,
        ));
    }

    /**
     * An invoice issued under an alternative decision that was set aside before it was carried out: sent through
     * Peppol only to a buyer the lookup finds registered; one not registered, or an unknown answer, holds it
     * (PEPPOL_NO_RECIPIENT, the actions of an issued invoice) with nothing sent.
     *
     * @throws ReviewRequired PEPPOL_NO_RECIPIENT
     */
    private function recipientForSend(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, string $documentId): void
    {
        $participant = ParticipantId::parse((string) $this->documents->participant($documentId));

        try {
            $found = $participant !== null && $this->lookup->lookup($connection, $participant, true)->found();
        } catch (EfakturaException) {
            $found = false;
        }

        if ($found) {
            return;
        }

        throw new ReviewRequired(ReviewRequired::PEPPOL_NO_RECIPIENT, "The buyer of order {$order->localId} is not found registered in Peppol" . ($participant !== null ? " ({$participant})" : '')
            . "; invoice {$invoice->label()} stays issued and was not sent: its alternative path ended before it was carried out. Re-check the buyer (efaktura:hold).",
            BuyerPayload::subjectKey($order), array_filter(['invoice_id' => $invoice->id, 'document_id' => $documentId, 'peppol_id' => $participant !== null ? (string) $participant : null,
                'order_id' => $order->localId, 'reason' => 'alternative_ended', 'actions' => NoRecipientActions::AFTER_ISSUE], static fn ($v) => $v !== null), true, [self::orderSubject($order)]);
    }

    /** @param list<array<string, string>> $wakeOn */
    private function lookupRecipient(Connection $connection, ParticipantId $participant, string $subjectKey, array $wakeOn): RecipientResult
    {
        try {
            $result = $this->lookup->decide($connection, $participant, $subjectKey, $this->firstTries->get($connection, $subjectKey) ?? $this->clock->now());
        } catch (LookupDeferred $e) {
            $this->firstTries->remember($connection, $subjectKey, $e->firstTriedAt);

            throw $e;
        } catch (ReviewRequired $e) {
            $this->firstTries->forget($connection, $subjectKey);

            throw self::parked($e, $wakeOn);
        }

        $this->firstTries->forget($connection, $subjectKey);

        return $result;
    }

    /**
     * A buyer outside Peppol before the invoice is issued (spec §11.3: always held, never a silent PDF): nothing is
     * issued, the `issue_by` deadline is kept, and a person decides (EF07's actions); the delivery parks on the order
     * and the review.
     *
     * @param list<array<string, string>> $wakeOn
     */
    private function hold(Connection $connection, OrderSnapshot $order, ParticipantId $participant, ?Capture $capture, ?\DateTimeImmutable $triggerAt, array $wakeOn): ReviewRequired
    {
        $zone = $this->settings->timeZone($connection);
        $supply = ($capture?->paidAt ?? $triggerAt ?? $this->clock->now())->setTimezone($zone);
        // § 85o ods. 6: 15 days from the supply (LB-SK-EINV-ISSUE); the first due date of the order stands.
        $this->holds->open($connection, $order, $supply->modify('+' . max(0, (int) $this->settings->get($connection, 'deadlines.issue_days', 15)) . ' days')->format('Y-m-d'));
        $due = $this->holds->find($connection, $order)?->due_on;
        $dueOn = is_string($due) ? substr($due, 0, 10) : null;

        return new ReviewRequired(ReviewRequired::PEPPOL_NO_RECIPIENT, "The buyer of order {$order->localId} is not registered in Peppol ({$participant}); the invoice is held and nothing was issued"
            . ($dueOn !== null ? "; it must be issued by {$dueOn}" : '') . ". Re-check the buyer, issue and send it anyway, or deliver it on an alternative path with the buyer's consent (efaktura:hold).",
            BuyerPayload::subjectKey($order), array_filter(['peppol_id' => (string) $participant, 'order_id' => $order->localId, 'due_on' => $dueOn,
                'actions' => NoRecipientActions::BEFORE_ISSUE], static fn ($v) => $v !== null), true, $wakeOn);
    }

    /** The recipient as K44 names it: the order's buyer, with the participant when Peppol is expected. */
    /**
     * The invoice with its legal dates from efaktura.sk: one without its issue or delivery date is read again once,
     * and without them still it is held (INVOICE_DATE_UNKNOWN), never recorded, sent or paid on a guessed date.
     *
     * @throws ReviewRequired INVOICE_DATE_UNKNOWN (parked on the order)
     */
    private function dated(Connection $connection, OrderSnapshot $order, EfakturaClient $client, IssuedInvoice $invoice): IssuedInvoice
    {
        if ($invoice->issueDate !== null && $invoice->deliveryDate !== null) {
            return $invoice;
        }

        $data = $client->get('invoices/' . rawurlencode($invoice->id))->data;
        $this->reviews->paymentsRead($connection->id(), $invoice->id, $data);
        $read = IssuedInvoice::fromApi($data, $invoice->currency, $invoice->adopted);
        $missing = array_keys(array_filter(['issue_date' => $read->issueDate === null, 'delivery_date' => $read->deliveryDate === null]));

        if ($read->id !== $invoice->id || $missing !== []) {
            throw ReviewRequired::invoiceDateUnknown(BuyerPayload::subjectKey($order), self::orderSubject($order), $invoice->id, $invoice->label(),
                $missing !== [] ? $missing : ['issue_date']);
        }

        $this->references->attach($connection, $order, $read);

        return $read;
    }

    /**
     * Records the issued invoice in K44 as it was issued, never as the order is now: the recipient and the payment
     * date its create attempt stored; number, totals, currency and dates come from efaktura.sk's invoice.
     */
    private function recordIssued(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, bool $peppol, ?RecipientCheck $check): string
    {
        $intent = $this->issuer->intent($connection, $order);
        $context = $intent?->buildContext ?? [];
        $paidAt = ($context['trigger'] ?? null) === self::ON_PAYMENT && is_string($context['paid_at'] ?? null) ? new \DateTimeImmutable($context['paid_at']) : null;

        return $this->documents->record($connection, $order, $invoice, $peppol, $intent?->recipient === null ? null : DocumentRecipient::fromArray($intent->recipient), $check, $paidAt);
    }

    /**
     * The order is pinned to this connection before its invoice is created, and an invoice found here ensures the pin.
     * A pin to another connection is a review, never moved, and nothing is issued.
     *
     * @throws ReviewRequired ROUTE_PIN_CONFLICT
     */
    private function ensurePinned(Connection $connection, OrderSnapshot $order, RouteDecision $route): void
    {
        if (!$route->pinned) {
            try {
                $route = $this->router->pin($order, new RouteDecision($connection->id(), $route->isFor($connection) ? $route->rule : 'invoice'));
            } catch (ReferenceException) {
                // Another connection pinned the order since it was routed.
                $route = $this->router->route($order);
            }
        }

        if (!$route->isFor($connection)) {
            throw new ReviewRequired(ReviewRequired::ROUTE_PIN_CONFLICT, "Order {$order->localId} is pinned to efaktura.sk connection {$route->connectionId}, not this one; nothing was issued here and the pin was not moved.",
                BuyerPayload::subjectKey($order), ['order_id' => $order->localId, 'connection_id' => $route->connectionId]);
        }
    }

    /** Whether the capture issues an invoice, as mayIssue() says why not. */
    private function covers(Connection $connection, OrderSnapshot $order, Capture $capture): bool
    {
        try {
            $this->mayIssue($connection, $order, $capture);

            return true;
        } catch (WaitingFor | OrderRefused) {
            return false;
        }
    }

    /**
     * @throws WaitingFor when the capture must not issue the invoice
     * @throws OrderRefused CURRENCY_MISMATCH
     */
    private function mayIssue(Connection $connection, OrderSnapshot $order, Capture $capture): void
    {
        $wakeOn = [self::orderSubject($order)];
        $trigger = (string) $this->settings->get($connection, 'invoice.trigger', self::ON_PAYMENT);

        if ($trigger !== self::ON_PAYMENT) {
            throw new WaitingFor(WaitingFor::AWAITING_INVOICE, "Invoices of this connection are issued {$trigger}; the payment of order {$order->localId} is posted once its invoice exists.", $wakeOn);
        }

        if ($capture->money->currency !== $order->currency) {
            throw new OrderRefused(OrderRefused::CURRENCY_MISMATCH, "The capture is in {$capture->money->currency} and order {$order->localId} in {$order->currency}.");
        }

        if ($capture->ledgerKind === Capture::DEPOSIT) {
            throw new WaitingFor(WaitingFor::AWAITING_FULL_PAYMENT, "A deposit never issues the invoice; the deposit on order {$order->localId} is posted once the final payment issues it.", $wakeOn);
        }

        // `final` is no proof of the amount: without Finance only this capture counts.
        $covered = $this->covered($order, $capture);

        if ($covered === null) {
            throw $this->unknownSum($order);
        }

        if ($covered < $order->total->amount_minor) {
            throw new WaitingFor(WaitingFor::AWAITING_FULL_PAYMENT, "The captures of order {$order->localId} cover {$covered} of {$order->total->amount_minor} minor units; the invoice waits for the full payment.", $wakeOn);
        }
    }

    /**
     * The capture's Finance payment, captured less refunded (what all its captures may post together); null when
     * Finance has no record of it. A refund after posting is a later card's (credit notes).
     */
    private function remaining(OrderSnapshot $order, Capture $capture): ?int
    {
        if ($capture->financePaymentId === null) {
            return null;
        }

        $all = ($this->financePayments)($order);

        // Too many records to read: what is left of the payment is not known, and posting it whole could be wrong.
        if ($all === null) {
            throw $this->unknownSum($order);
        }

        foreach ($all as $p) {
            if ($p->id === $capture->financePaymentId && $p->currency === $capture->money->currency) {
                return max(0, $p->capturedMinor - $p->refundedMinor);
            }
        }

        return null;
    }

    private function unknownSum(OrderSnapshot $order): WaitingFor
    {
        return new WaitingFor(WaitingFor::AWAITING_FULL_PAYMENT, "Order {$order->localId} has more payment records in aFina Finance than are read (" . (OrderPayments::PAGE * OrderPayments::MAX_PAGES)
            . '); their sum is not known, so nothing is issued or posted automatically. Issue the invoice with efaktura:invoice and record the payment in efaktura.sk by hand.',
            [self::orderSubject($order)]);
    }

    /**
     * The captured sum of the order less refunds, by other providers than efaktura.sk, in its currency; null: not known.
     * Never more than can be proven: a capture that is one of the Finance records counts once, as that record; one that
     * matches none may still be among the records of its provider (refunded, perhaps), so that provider counts Finance's
     * net alone and the delivery waits for Finance; only a capture of a provider Finance has no record of counts in full.
     */
    private function covered(OrderSnapshot $order, Capture $capture): ?int
    {
        $all = ($this->financePayments)($order);

        if ($all === null) {
            return null;
        }

        // A Finance record names exactly one order (aFina 0.1.7): only this order's records count (source, type and id), each in full.
        $records = array_values(array_filter($all, static fn (PaymentRecord $p) => $p->provider !== 'efaktura' && $p->currency === $order->currency
            && $p->commerceSource === $order->source && $p->orderLocalType === OrderReader::TYPE && $p->orderLocalId === $order->localId));
        $net = static fn (PaymentRecord $p): int => max(0, $p->capturedMinor - $p->refundedMinor);
        $sum = array_sum(array_map($net, $records));

        if ($capture->money->currency !== $order->currency) {
            return $sum;
        }

        // Finance records carry no provider reference: the Finance uuid the event names is the only exact match.
        $keys = array_values(array_filter([$capture->financePaymentId, $capture->paymentId], static fn (?string $k) => $k !== null && $k !== ''));

        foreach ($records as $p) {
            if (in_array($p->id, $keys, true)) {
                return $sum;
            }
        }

        foreach ($records as $p) {
            if ($p->provider === $capture->provider) {
                return $sum;
            }
        }

        return $sum + $capture->money->amount_minor;
    }

    /** @return array{source: string, entity_type: string, entity_id: string} */
    public static function orderSubject(OrderSnapshot $order): array
    {
        return ['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId];
    }

    /**
     * A stored alternative decision not carried out before the transitional regime ended (LB-SK-EINV-CONSENT): it is
     * set aside and the delivery takes the Peppol path (a buyer still outside Peppol is held again, PEPPOL_NO_RECIPIENT);
     * the decision stays on the hold row and in its review's resolution.
     *
     * @param array<string, mixed>|null $decision
     */
    private function alternativeEnded(Connection $connection, ?array $decision): bool
    {
        return ($decision['action'] ?? null) === HoldDeadlines::ALTERNATIVE
            && NoRecipientActions::alternativeEnded($this->settings, $connection, $this->clock->now()) !== null;
    }

    /** @param list<array<string, string>> $wakeOn */
    private static function parked(ReviewRequired $e, array $wakeOn): ReviewRequired
    {
        return new ReviewRequired($e->errorCode, $e->getMessage(), $e->subjectKey, $e->details, true, [...$e->wakeOn, ...$wakeOn]);
    }
}
