<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Documents\DocumentRecorder;
use Elcreator\aFinaEfaktura\Exceptions\ClientError;
use Elcreator\aFinaEfaktura\Exceptions\Conflict;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\InDoubt;
use Elcreator\aFinaEfaktura\Exceptions\NotFound;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\PolicyRefused;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Exceptions\ValidationFailed;
use Elcreator\aFinaEfaktura\Export\InvoiceExporter;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Elcreator\aFinaEfaktura\Invoice\InvoiceIssuer;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Orders\OrderReader;
use Elcreator\aFinaEfaktura\Payments\PaymentIntents;
use Elcreator\aFinaEfaktura\Peppol\PeppolStatus;
use Elcreator\aFinaEfaktura\Peppol\Transport;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Keys;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * `invoice.cancel` (A.10, owner decision 2026-12-19): the storno of a cancelled order's invoice, one operation per
 * invoice. Only an invoice that is plainly unpaid, unchanged and never handed to Peppol is cancelled; anything else is
 * a review with its `reason` (docs/invoicing.md) and nothing is written.
 *
 * - Against a send or a payment at the same moment: the order's reference holds the claim `void` before anything is
 *   read. A send takes its own claim there in the same locked write right before it is sent, so only one of the two
 *   goes; a payment and a credit note store their row first and look for `void` after, this class the other way
 *   round, so at least one of them sees the other and stops.
 * - The order, its payments and the invoice are read again right before the write.
 * - An order that may have been cancelled before the package did this itself is a person's (CancellationStart).
 * - "Unpaid" is not efaktura.sk's status alone: a payment is posted there only after a confirmed send, so an invoice
 *   of money already taken reads `issued` too. Finance, the shop and the create attempt are asked as well.
 * - A lost answer leaves the operation unknown and the claim in place: nothing is sent or paid until the invoice was
 *   read again. `cancelled` there is the storno; after the send window anything else means it was not applied, and
 *   every check runs again before a second try.
 */
final class InvoiceVoider
{
    public const SCOPE = 'efaktura.invoice.cancel';
    public const ACTOR = 'afinaefaktura';

    /** The one status efaktura.sk documents for an issued invoice nothing was paid on. */
    private const UNPAID = 'issued';

    /** Reviews about sending or keeping the invoice: without an object once it is cancelled. */
    private const SETTLED_REVIEWS = [
        ReviewRequired::CANCEL_UNSENT_INVOICE, ReviewRequired::PEPPOL_NO_RECIPIENT, ReviewRequired::PEPPOL_PREFLIGHT_FAILED, ReviewRequired::PEPPOL_NO_CREDIT,
        ReviewRequired::SEND_DAY_MISSED, ReviewRequired::ISSUE_DATE_TOO_OLD, ReviewRequired::ORDER_CHANGED_AFTER_ISSUE,
    ];

    /** @param \Closure(OrderSnapshot): ?list<PaymentRecord> $financePayments as the exporter's */
    public function __construct(
        private readonly OperationRunner $runner,
        private readonly OrderReferences $references,
        private readonly OrderReader $orders,
        private readonly InvoiceIssuer $issuer,
        private readonly DocumentRecorder $documents,
        private readonly Transport $transport,
        private readonly PaymentIntents $intents,
        private readonly CreditNotes $notes,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly \Closure $financePayments,
        private readonly CancellationStart $start,
    ) {
    }

    public static function key(Connection $connection, string $invoiceId): string
    {
        return Keys::bounded('afinaefaktura/' . $connection->id() . '/invoice.cancel/' . rawurlencode($invoiceId));
    }

    /**
     * @return array<string, mixed> `cancelled: true`, or `skipped`: `paid` (the refund flow decides), `invoice_cancelled`
     *         (cancelled in efaktura.sk by someone else)
     * @throws ReviewRequired CANCEL_UNSENT_INVOICE, CANCEL_SENT_INVOICE: nothing was written, a person decides
     * @throws EfakturaException Transient, InDoubt and the like: run again later
     */
    public function void(Connection $connection, string $source, string $localId, IssuedInvoice $invoice, EfakturaClient $client): array
    {
        $request = new OperationRequest(
            idempotencyKey: self::key($connection, $invoice->id),
            class: OperationClass::FINANCIAL_WRITE,
            body: ['invoice_id' => $invoice->id, 'status' => 'cancelled'],
            scope: self::SCOPE,
            connectionId: $connection->id(),
            environment: $connection->environment(),
            accountKey: $connection->accountKey(),
            target: 'invoice:' . $invoice->id,
            recovery: RecoveryStrategy::QUERY,
        );
        $path = 'invoices/' . rawurlencode($invoice->id);
        $refused = null;
        $paid = false;
        // Only the run that holds the operation releases its claim, so it is released before the operation ends.
        $stop = function (?EfakturaException $e) use ($connection, $source, $localId, &$refused): never {
            $this->references->releaseVoid($connection, $source, $localId);
            $refused = $e;

            throw new OperationNotSentException($e?->getMessage() ?? 'The invoice is paid.');
        };

        $result = $this->runner->run(
            $request,
            function () use ($connection, $source, $localId, $invoice, $client, $path, $stop, &$paid): array {
                try {
                    $unclaimed = null;

                    try {
                        $this->claim($connection, $source, $localId, $invoice);
                    } catch (ReviewRequired $e) {
                        $unclaimed = $e; // unless the invoice is paid or cancelled already
                    }

                    $current = (array) $client->get($path)->data;
                    $status = (string) ($current['status'] ?? '');

                    if ($status === 'cancelled') {
                        return ['by' => 'other'] + self::cancelled($current);
                    }

                    $paid = $status === 'paid';

                    if (!$paid) {
                        $unclaimed === null || throw $unclaimed;
                        $this->assertOpen($connection, $source, $localId, $invoice, $current);
                        $this->assertUnpaidOrder($connection, $source, $localId, $invoice);
                    }
                } catch (EfakturaException $e) {
                    $stop($this->refusal($e, $source, $localId, $invoice));
                }

                if ($paid) {
                    $stop(null);
                }

                try {
                    $answer = (array) $client->patch($path . '/status', ['status' => 'cancelled'])->data;
                } catch (InDoubt $e) {
                    throw $e;
                } catch (Transient $e) {
                    if ($e->sent) {
                        throw $e;
                    }

                    $stop($e);
                } catch (EfakturaException $e) {
                    $stop($this->refusal($e, $source, $localId, $invoice));
                }

                if (($answer['status'] ?? null) !== 'cancelled') {
                    throw new Transient(Transient::INVALID_RESPONSE, 'efaktura.sk answered the storno without the status cancelled.', 200);
                }

                return self::cancelled($answer);
            },
            fn (OperationContext $context): Recovery => $this->recover($connection, $client, $path, $context),
        );

        if ($result->succeeded()) {
            $this->finish($connection, $source, $localId, $invoice, is_string($result->result['at'] ?? null) ? $result->result['at'] : null);

            return ($result->result['by'] ?? null) === 'other' ? ['skipped' => 'invoice_cancelled'] : ['cancelled' => true];
        }

        if ($result->state === OperationState::PENDING && ($paid || $refused !== null)) {
            return $refused === null ? ['skipped' => 'paid'] : throw $refused;
        }

        if ($result->state === OperationState::RUNNING || $result->state === OperationState::PENDING) {
            throw new Transient(Transient::UNKNOWN, 'Another worker is cancelling this invoice right now.', null, false);
        }

        throw new InDoubt("Whether efaktura.sk cancelled invoice {$invoice->label()} is not known yet; it is read again before anything else.");
    }

    /**
     * Takes the claim `void` on the order's reference, or says why the invoice is not the package's to cancel.
     *
     * @throws EfakturaException
     */
    private function claim(Connection $connection, string $source, string $localId, IssuedInvoice $invoice): void
    {
        $meta = $this->references->metadataFor($connection, $source, $localId);
        $documentId = is_string($meta['document_id'] ?? null) ? $meta['document_id'] : '';

        if ($documentId === '' || !$this->documents->has($documentId)) {
            throw $this->review($source, $localId, $invoice, 'not_recorded');
        }

        $since = is_string($meta['sending'] ?? null) ? strtotime($meta['sending']) : false;

        if (($meta['sent'] ?? false) !== true && $since !== false && $this->clock->now()->getTimestamp() - $since > $this->window($connection)) {
            // A send whose outcome nobody learned: shown as sent it needs a credit note, else a person looks.
            throw $this->transport->status($connection, $invoice->id)->dispatched() ? $this->sent($source, $localId, $invoice)
                : $this->review($source, $localId, $invoice, 'send_unclear');
        }

        if ($this->documents->sendRefused($connection, $documentId)) {
            throw $this->review($source, $localId, $invoice, 'send_refused');
        }

        $this->references->claimVoid($connection, $source, $localId, $this->clock->now(), function (array $now) use ($source, $localId, $invoice): void {
            if (($now['sent'] ?? false) === true) {
                throw $this->sent($source, $localId, $invoice);
            }

            if (isset($now['sending'])) {
                throw new Transient(Transient::UNKNOWN, "Invoice {$invoice->label()} is being sent through Peppol right now; it is cancelled or reviewed once that is known.", null, false);
            }

            if (isset($now['delivery_path'])) {
                throw $this->review($source, $localId, $invoice, 'handed_over');
            }
        });
    }

    /**
     * The invoice as efaktura.sk has it now: unpaid, never given to Peppol and as it was issued.
     *
     * @param array<string, mixed> $current
     * @throws EfakturaException
     */
    private function assertOpen(Connection $connection, string $source, string $localId, IssuedInvoice $invoice, array $current): void
    {
        $status = (string) ($current['status'] ?? '');

        if ($status === 'partially_paid' || (is_array($current['payments'] ?? null) && $current['payments'] !== [])) {
            throw $this->review($source, $localId, $invoice, 'payment');
        }

        $peppol = is_string($current['peppol_status'] ?? null) ? PeppolStatus::fromApi(['status' => $current['peppol_status']]) : null;

        if ($peppol?->dispatched() === true) {
            throw $this->sent($source, $localId, $invoice, $peppol);
        }

        $expected = ($this->references->metadataFor($connection, $source, $localId)['peppol']['expected'] ?? false) === true;

        // The invoice's own field is enough only for one that was never meant for Peppol.
        if ($expected || $peppol?->state !== PeppolStatus::NOT_SENT) {
            $peppol = $this->transport->status($connection, $invoice->id);

            if ($peppol->dispatched()) {
                throw $this->sent($source, $localId, $invoice, $peppol);
            }

            if ($peppol->state !== PeppolStatus::NOT_SENT) {
                throw $this->review($source, $localId, $invoice, 'send_unclear');
            }
        }

        if ($status !== self::UNPAID) {
            throw $this->review($source, $localId, $invoice, 'status_unknown');
        }

        $changed = self::changed($invoice, IssuedInvoice::fromApi($current, ''));

        if ($changed !== []) {
            throw $this->review($source, $localId, $invoice, 'changed', ['fields' => $changed]);
        }
    }

    /**
     * The order as the shop has it now: still cancelled, and nobody paid or is paying for it.
     *
     * @throws EfakturaException
     */
    private function assertUnpaidOrder(Connection $connection, string $source, string $localId, IssuedInvoice $invoice): void
    {
        try {
            $order = $this->orders->readAny($connection, $localId);
        } catch (OrderRefused $e) {
            throw $e->errorCode === OrderRefused::ORDER_NOT_FOUND ? $this->review($source, $localId, $invoice, 'order_gone') : $e;
        }

        $state = $order->source === $source ? $this->orders->state($connection, $order) : ['deleted'];

        if ($state !== ['cancelled']) {
            $state === [] && $this->start->seenOpen($connection, $order);

            throw $this->review($source, $localId, $invoice, $state === [] ? 'order_restored' : 'order_gone');
        }

        $context = $this->issuer->intent($connection, $order)?->buildContext ?? [];
        // Issued by a capture: the money is there whatever Finance still knows of it.
        $captured = ($context['trigger'] ?? null) === InvoiceExporter::ON_PAYMENT && is_string($context['paid_at'] ?? null);

        if ($captured || $this->intents->live($connection->id(), $invoice->id) || $this->notes->live($connection, $invoice->id)
            || $this->orders->paid($connection, $order)) {
            throw $this->review($source, $localId, $invoice, 'payment');
        }

        $payments = ($this->financePayments)($order);

        if ($payments === null) {
            throw $this->review($source, $localId, $invoice, 'payments_unread');
        }

        foreach ($payments as $payment) {
            if ($payment->capturedMinor > 0 || $payment->status !== PaymentStatus::FAILED) {
                throw $this->review($source, $localId, $invoice, $payment->capturedMinor > 0 ? 'payment' : 'payment_pending');
            }
        }

        // Last, so a person is told the more telling reasons first.
        if (!$this->start->isNew($connection, $order)) {
            throw $this->review($source, $localId, $invoice, CancellationStart::REASON);
        }
    }

    private function recover(Connection $connection, EfakturaClient $client, string $path, OperationContext $context): Recovery
    {
        try {
            $current = (array) $client->get($path)->data;
        } catch (EfakturaException $e) {
            return Recovery::inconclusive($e->errorCode);
        }

        if (($current['status'] ?? null) === 'cancelled') {
            return Recovery::found(self::cancelled($current));
        }

        $sent = $context->lastDispatchedAt ?? $context->createdAt;

        return $sent !== null && $this->clock->now()->getTimestamp() - $sent->getTimestamp() <= $this->window($connection)
            ? Recovery::inconclusive('the storno may still be in flight') : Recovery::absent();
    }

    /** The K44 document and the claim first, in one commit; then the reviews that have no object any more. */
    private function finish(Connection $connection, string $source, string $localId, IssuedInvoice $invoice, ?string $at): void
    {
        $this->documents->cancelled($connection, $source, $localId, $invoice->id, $at);

        foreach ($this->reviews->openFor($connection->id(), BuyerPayload::subjectKeyFor($source, $localId)) as $item) {
            if (!in_array($item->code, self::SETTLED_REVIEWS, true) || ($item->details['invoice_id'] ?? null) !== $invoice->id) {
                continue;
            }

            try {
                $this->reviews->resolve($item->id, self::ACTOR, 'The invoice was cancelled with its order.', ['action' => 'invoice_cancelled', 'invoice_id' => $invoice->id]);
            } catch (\PDOException $e) {
                throw $e;
            } catch (\RuntimeException) {
                // Closed by a person meanwhile.
            }
        }
    }

    /** A refusal by efaktura.sk is a person's to decide; what may pass (limits, outages, credentials) stays as it is. */
    private function refusal(EfakturaException $e, string $source, string $localId, IssuedInvoice $invoice): EfakturaException
    {
        if (!$e instanceof ValidationFailed && !$e instanceof PolicyRefused && !$e instanceof NotFound && !$e instanceof ClientError && !$e instanceof Conflict) {
            return $e;
        }

        $code = $e->apiCode ?? $e->errorCode;

        return match ($code) {
            'ALREADY_SENT' => $this->sent($source, $localId, $invoice),
            'INVOICE_PAID', 'ALREADY_PAID' => $this->review($source, $localId, $invoice, 'payment', ['code' => $code]),
            default => $this->review($source, $localId, $invoice, 'refused', ['code' => $code]),
        };
    }

    private function sent(string $source, string $localId, IssuedInvoice $invoice, ?PeppolStatus $status = null): ReviewRequired
    {
        $settled = $status === null || $status->sent() || $status->failed();

        return new ReviewRequired(ReviewRequired::CANCEL_SENT_INVOICE, "Order {$localId} is cancelled, and its invoice {$invoice->label()} was handed to Peppol already; it was not cancelled.",
            BuyerPayload::subjectKeyFor($source, $localId), ['order_id' => $localId, 'invoice_id' => $invoice->id] + ($settled ? [] : ['reason' => 'send_pending']));
    }

    /** @param array<string, mixed> $details */
    private function review(string $source, string $localId, IssuedInvoice $invoice, string $reason, array $details = []): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::CANCEL_UNSENT_INVOICE, "Invoice {$invoice->label()} of the cancelled order {$localId} was not cancelled automatically ({$reason}).",
            BuyerPayload::subjectKeyFor($source, $localId), ['order_id' => $localId, 'invoice_id' => $invoice->id, 'reason' => $reason] + $details);
    }

    /**
     * What differs from the invoice as it was issued. A field efaktura.sk does not show counts as unchanged, only the
     * total must be there. Lines and the buyer are not kept here, so a change of them at the same totals is not seen.
     *
     * @return list<string>
     */
    private static function changed(IssuedInvoice $issued, IssuedInvoice $now): array
    {
        $was = $issued->toArray();
        $is = $now->toArray();
        $fields = $is['total_minor'] === null || $is['total_minor'] !== $was['total_minor'] ? ['total'] : [];

        foreach (['number', 'prefix', 'type', 'currency', 'base_minor', 'vat_minor', 'issue_date', 'delivery_date', 'due_date', 'variable_symbol', 'order_number'] as $field) {
            if (!in_array($was[$field], [null, ''], true) && !in_array($is[$field], [null, ''], true) && $was[$field] !== $is[$field]) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $invoice
     * @return array{status: string, at: ?string}
     */
    private static function cancelled(array $invoice): array
    {
        return ['status' => 'cancelled', 'at' => is_string($invoice['cancelled_at'] ?? null) ? $invoice['cancelled_at'] : null];
    }

    /** Seconds after which a write that got no answer can no longer land. */
    private function window(Connection $connection): int
    {
        return (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);
    }
}
