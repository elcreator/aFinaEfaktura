<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Documents\HoldDeadlines;
use Elcreator\aFinaEfaktura\Documents\DocumentRecorder;
use Elcreator\aFinaEfaktura\Exceptions\Conflict;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\InDoubt;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Exceptions\WaitingFor;
use Elcreator\aFinaEfaktura\Export\InvoiceExporter;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Elcreator\aFinaEfaktura\Invoice\InvoiceIssuer;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Items\LineItems;
use Elcreator\aFinaEfaktura\Orders\OrderReader;
use Elcreator\aFinaEfaktura\Peppol\PeppolSender;
use Elcreator\aFinaEfaktura\Peppol\SendWindow;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Keys;
use Elcreator\aFinaEfaktura\Support\Lang;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * `credit.create` (spec §13.1, §18.1): a refund part becomes a credit note (`type=credit_note`,
 * `original_invoice_id`, A.11) on the order's invoice.
 *
 * - The invoice is found by the order's reference, never by reading the order (a refunded order is usually
 *   cancelled). No reference: the refund waits on the order (a create may have landed, or the capture is not
 *   processed yet) unless the order can never be invoiced here (another environment, pinned to another
 *   connection): `skipped: no_invoice`. A wait past `refunds.no_invoice_review_days` is REFUND_NO_INVOICE, after which
 *   the refund gets no credit note by itself (`skipped: reviewed`), even once its invoice appears.
 * - A pending create of the refund is recovered first. For a new credit note the invoice is read fresh: a cancelled
 *   one is skipped, another currency is a review. The refunds of one invoice never add up past its total
 *   (REFUND_EXCEEDS_INVOICE): the amount is reserved before the send.
 * - One line `refunds.line_name` of the refunded gross at the invoice's only VAT rate and treatment, in its price
 *   mode. Several rates or treatments: REFUND_MIXED_RATES, also when the refund names lines (no invoice item carries
 *   the order line it came from, so lines are never guessed: KR-50).
 * - The whole request (the buyer copied from the invoice included) is frozen with the reservation and sent again
 *   unchanged under the same `Idempotency-Key` while efaktura.sk keeps it; after that the credit notes of the invoice
 *   are read.
 * - Recorded in K44 as `credit_note` linked `corrects` to the invoice's document and `refund` to the payment; sent
 *   through Peppol when the invoice was (A.29), else only issued like the invoice; a Peppol invoice whose send is not
 *   settled yet parks the refund (AWAITING_SENT). A new Peppol credit note waits for the send window (SendWindow),
 *   so it is issued and sent on one day.
 */
final class CreditNoteIssuer
{
    public const SCOPE = 'efaktura.credit.write';
    public const SIGN_POSITIVE = 'positive';
    public const SIGN_NEGATIVE = 'negative';
    private const BUYER_KEYS = ['name', 'ico', 'dic', 'ic_dph', 'address', 'email', 'phone', 'made_up_details'];
    private const HEADER_KEYS = ['currency', 'exchange_rate', 'language', 'payment_method', 'exemption_reason', 'order_number'];
    /**
     * The reasons that rule out an invoice here for good. Any other may change (cancelled, outside Peppol, routed
     * elsewhere) or race a worker that read the order before (cancelled, deleted, gone from the shop).
     */
    public const NEVER_INVOICED = ['other_environment', 'other_connection', 'other_issuer'];
    public const REVIEW_DAYS = 30;

    public function __construct(
        private readonly OperationRunner $runner,
        private readonly CreditNotes $notes,
        private readonly OrderReferences $references,
        private readonly InvoiceIssuer $issuer,
        private readonly DocumentRecorder $documents,
        private readonly PeppolSender $sender,
        private readonly OrderReader $orders,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly SendWindow $window,
        private readonly InvoiceExporter $exporter,
        private readonly RefundParks $parks = new RefundParks(),
        private readonly CreditCorrections $corrections = new CreditCorrections(),
        private readonly RefundAllocations $allocations = new RefundAllocations(),
    ) {
    }

    public static function key(Connection $connection, string $refundRef, int $attempt = 1): string
    {
        return Keys::bounded('afinaefaktura/' . $connection->id() . '/credit.create/refund/' . rawurlencode($refundRef) . ($attempt > 1 ? '/attempt-' . $attempt : ''));
    }

    /** One full credit note per invoice of a cancelled order, whatever its orders or payments. */
    public static function cancellationKey(Connection $connection, string $invoiceId, int $attempt = 1): string
    {
        return Keys::bounded('afinaefaktura/' . $connection->id() . '/credit.cancel/' . rawurlencode($invoiceId) . ($attempt > 1 ? '/attempt-' . $attempt : ''));
    }

    /**
     * @return array<string, mixed> the receipt
     * @throws EfakturaException
     */
    public function refund(Connection $connection, RefundPart $part, EfakturaClient $client): array
    {
        $subjectKey = BuyerPayload::subjectKeyFor($part->commerceSource, $part->orderLocalId);
        $orderSubject = ['source' => $part->commerceSource, 'entity_type' => 'order', 'entity_id' => $part->orderLocalId];
        $meta = $this->references->metadataFor($connection, $part->commerceSource, $part->orderLocalId);
        $invoice = IssuedInvoice::fromArray((array) ($meta['invoice'] ?? []));

        if ($invoice->id === '') {
            $unsettled = $this->issuer->unsettledFor($connection, $part->commerceSource, $part->orderLocalId) !== null;
            $never = $unsettled ? null : $this->neverInvoiced($connection, $part);

            if (in_array($never, self::NEVER_INVOICED, true)) {
                return ['skipped' => 'no_invoice', 'order_local_id' => $part->orderLocalId, 'reason' => $never];
            }

            $wait = $this->awaitInvoice($connection, $part, $unsettled ? 'invoice_unsettled' : ($never ?? 'awaiting_invoice'), $orderSubject);

            if (is_array($wait)) {
                return $wait;
            }

            if ($wait instanceof ReviewRequired && $wait->errorCode === ReviewRequired::REFUND_NO_INVOICE) {
                return $this->reviewNoInvoice($connection, $part, $wait);
            }

            throw $wait;
        }

        $row = $this->notes->find($connection, $part->ref);
        // A pending create (it may have landed) is recovered first; the checks below are for a new credit note only.
        $fresh = $row === null || $row->status === CreditNotes::FAILED;

        // After REFUND_NO_INVOICE a person credits or settles the refund: a later invoice never gets a second one.
        if ($fresh && $this->reviewed($connection, $part)) {
            $this->tellInvoiceAppeared($connection, $part, $invoice);

            return ['skipped' => 'reviewed', 'order_local_id' => $part->orderLocalId, 'invoice_id' => $invoice->id];
        }

        // Cancelled with its order (InvoiceVoider), or credited in full (SentInvoiceCredits): there is nothing left to credit.
        $void = $fresh ? $this->references->voidState($connection, $part->commerceSource, $part->orderLocalId) : null;

        if ($void === OrderReferences::VOID_DONE) {
            return ['skipped' => OrderReferences::voidedAs($meta), 'order_local_id' => $part->orderLocalId, 'invoice_id' => $invoice->id];
        }

        if ($void !== null) {
            throw self::voiding($invoice);
        }

        $invoiceDocument = is_string($meta['document_id'] ?? null) && $meta['document_id'] !== '' ? $meta['document_id'] : null;

        if ($invoiceDocument === null) {
            throw new WaitingFor(WaitingFor::AWAITING_INVOICE, "Invoice {$invoice->label()} of order {$part->orderLocalId} is not recorded in aFina yet; its refund is credited once it is.", [$orderSubject]);
        }

        $peppol = $fresh ? $this->channel($connection, $part, $invoice, $meta, $invoiceDocument, $orderSubject) : null;

        if ($peppol === true) {
            $this->window->beforeCreate($connection); // only before a create that cannot have landed
        }

        if ($fresh) {
            $original = (array) $client->get('invoices/' . rawurlencode($invoice->id))->data;
            $this->reviews->paymentsRead($connection->id(), $invoice->id, $original);
            $row = $this->reserve($connection, $part, $invoice, $original, $subjectKey, $client);

            if (!$row instanceof CreditNote) {
                return $row;
            }
        }

        if ($row->creditNote !== null && $row->adoptedBy !== null) {
            return $this->adopted($connection, $part, $row, $row->creditNote, $invoiceDocument);
        }

        if ($row->creditNote === null && $row->status === CreditNotes::BLOCKED) {
            // A code still kept: the worker stopped before the ledger block or the review, done now.
            return $row->blockedCode === null ? ['skipped' => 'blocked', 'order_local_id' => $part->orderLocalId, 'invoice_id' => $invoice->id]
                : $this->tellBlocked($connection, $part, $row, $this->blockedReview($connection, $part, $row));
        }

        try {
            $credit = $row->creditNote ?? $this->create($connection, $part, $row, $client);
        } catch (ReviewRequired $e) {
            return $e->errorCode === ReviewRequired::CREDIT_NOTE_BLOCKED ? $this->tellBlocked($connection, $part, $row, $e) : throw $e;
        }
        $receipt = ['order_local_id' => $part->orderLocalId, 'invoice_id' => $invoice->id, 'credit_note_id' => $credit->id, 'number' => $credit->label()];

        if ($credit->totalMinor === null || abs($credit->totalMinor) !== $part->money->amount_minor) {
            // Issued already: recorded as efaktura.sk answered, and a person looks at the difference.
            $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::REFUND_TOTAL_MISMATCH, $subjectKey,
                ['order_id' => $part->orderLocalId, 'invoice_id' => $credit->id, 'amount_minor' => $part->money->amount_minor]);
            $receipt['total_mismatch'] = true;
        }

        $row = $this->notes->reload($row);
        $peppol ??= $row->documentId !== null ? ($meta['sent'] ?? false) === true
            : $this->channel($connection, $part, $invoice, $meta, $invoiceDocument, $orderSubject);
        $documentId = $row->documentId ?? $this->documents->recordCreditNote($connection, $part->commerceSource, $part->orderLocalId, $credit, $invoiceDocument, $peppol, $part->paymentId);

        if ($row->documentId === null) {
            $this->notes->documented($row, $documentId);
        }

        $receipt['document_id'] = $documentId;
        $receipt += $this->recordCorrection($connection, $part, $row, $documentId, $credit);
        $receipt += $this->settleCorrection($connection, $part, $row, $receipt['correction_id'] ?? null);

        if ($peppol && !$row->sent) {
            $order = $this->orders->readAny($connection, $part->orderLocalId);
            $receipt['sent'] = $this->sender->send($connection, $order, $credit, $documentId, function () use ($documentId, $row): void {
                $this->documents->creditSubmitted($documentId);
                $this->notes->sent($row);
            })['status'];
        }

        return $receipt;
    }

    /**
     * The refund's credit note was issued by hand and adopted (CreditNoteAdoptions): the person who issued it sends it,
     * the package never does. Only a settlement the adoption could not make is made here.
     *
     * @return array<string, mixed> the receipt
     */
    private function adopted(Connection $connection, RefundPart $part, CreditNote $row, IssuedInvoice $credit, string $invoiceDocument): array
    {
        return ['skipped' => 'adopted', 'order_local_id' => $part->orderLocalId, 'invoice_id' => $row->invoiceId, 'credit_note_id' => $credit->id, 'document_id' => $row->documentId]
            + $this->settleCorrection($connection, $part, $row, $this->corrections->find($connection, $row, $invoiceDocument)?->id);
    }

    /**
     * A refund without an invoice waits on the order, woken when the invoice is recorded: only a reason in
     * NEVER_INVOICED acks it, as a cancelled order or a Peppol decision may change, and an invoice worker that read the
     * order before it changed may still create one. Parked longer than `refunds.no_invoice_review_days` (before the
     * kernel's park deadline), it ends as REFUND_NO_INVOICE for a person.
     *
     * @param array{source: string, entity_type: string, entity_id: string} $orderSubject
     */
    private function awaitInvoice(Connection $connection, RefundPart $part, string $reason, array $orderSubject): EfakturaException|array
    {
        // A refund of several orders is retried whole while another part waits (a retry clears its park age); a review
        // raised (or resolved) stays final.
        if ($this->reviewed($connection, $part)) {
            return ['skipped' => 'reviewed', 'order_local_id' => $part->orderLocalId, 'reason' => $reason];
        }

        $since = $this->parks->since($connection->id(), $part->eventId);
        $hours = $this->parks->limitHours($connection->id(), max(1, (int) $this->settings->get($connection, 'refunds.no_invoice_review_days', self::REVIEW_DAYS)));

        if ($since !== null && $since->modify("+{$hours} hours") <= $this->clock->now()) {
            $review = self::reviewSubject($part);

            // One review per refund: refunds of an order differ in what is to be redelivered or credited by hand.
            return new ReviewRequired(ReviewRequired::REFUND_NO_INVOICE, "The refund of order {$part->orderLocalId} waited {$hours} hours for an invoice ({$reason}); no credit note was issued.",
                $review, ['order_id' => $part->orderLocalId, 'order_hash' => hash('sha256', BuyerPayload::subjectKeyFor($part->commerceSource, $part->orderLocalId)), 'reason' => $reason, 'amount_minor' => $part->money->amount_minor]);
        }

        return new WaitingFor(WaitingFor::AWAITING_INVOICE, $reason === 'invoice_unsettled'
            ? "The invoice of order {$part->orderLocalId} may be in efaktura.sk already; its refund is credited once it is known."
            : "Order {$part->orderLocalId} has no invoice yet ({$reason}); its refund is credited once the invoice is recorded.", [$orderSubject]);
    }

    /**
     * Raises REFUND_NO_INVOICE (as ReviewQueue::settle() would), then looks for the invoice again: one recorded
     * meanwhile may have scanned the reviews before this one existed (ReviewQueue::invoiceAppeared()).
     *
     * @return array<string, mixed> the receipt
     */
    private function reviewNoInvoice(Connection $connection, RefundPart $part, ReviewRequired $review): array
    {
        $item = $this->reviews->raise($connection->id(), $connection->environment(), $review->errorCode, $review->subjectKey, $review->details);
        $invoice = IssuedInvoice::fromArray((array) ($this->references->metadataFor($connection, $part->commerceSource, $part->orderLocalId)['invoice'] ?? []));

        if ($invoice->id !== '') {
            $this->tellInvoiceAppeared($connection, $part, $invoice);
        }

        return ['order_local_id' => $part->orderLocalId, 'review' => $review->errorCode, 'review_id' => $item->id];
    }

    /** The subject of the refund part's own reviews: REFUND_NO_INVOICE, REFUND_INVOICE_APPEARED, REFUND_MIXED_RATES. */
    public static function reviewSubject(RefundPart $part): string
    {
        return self::refundSubject($part->commerceSource, $part->orderLocalId, $part->ref);
    }

    /** reviewSubject() of a row, whose `refund_ref` is its part's ref: the subject of its CREDIT_NOTE_BLOCKED. */
    public static function rowSubject(CreditNote $row): string
    {
        return self::refundSubject($row->commerceSource, $row->orderLocalId, $row->refundRef);
    }

    private static function refundSubject(string $source, string $localId, string $ref): string
    {
        return ReviewQueue::subject(BuyerPayload::subjectKeyFor($source, $localId) . ':refund:' . rawurlencode($ref));
    }

    /** The invoice of a refund already reviewed as REFUND_NO_INVOICE appeared: the operator sees it once, per refund, even after closing the first review. */
    private function tellInvoiceAppeared(Connection $connection, RefundPart $part, IssuedInvoice $invoice): void
    {
        $subject = self::reviewSubject($part);

        if (!$this->reviews->raised($connection->id(), ReviewRequired::REFUND_INVOICE_APPEARED, $subject)) {
            $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::REFUND_INVOICE_APPEARED, $subject,
                ['order_id' => $part->orderLocalId, 'invoice_id' => $invoice->id, 'amount_minor' => $part->money->amount_minor]);
        }
    }

    private function reviewed(Connection $connection, RefundPart $part): bool
    {
        return $this->reviews->raised($connection->id(), ReviewRequired::REFUND_NO_INVOICE, self::reviewSubject($part));
    }

    /** Why the order of a refund has no invoice here: a reason in NEVER_INVOICED, one that may change, or null. */
    private function neverInvoiced(Connection $connection, RefundPart $part): ?string
    {
        try {
            $order = $this->orders->snapshot($part->orderLocalId);
        } catch (OrderRefused $e) {
            return $e->errorCode === OrderRefused::ORDER_NOT_FOUND ? 'order_not_found' : null;
        }

        if ($order->environment !== $connection->environment()) {
            return 'other_environment';
        }

        $state = $this->orders->state($connection, $order);

        return $state !== [] ? 'order_' . $state[0] : $this->exporter->neverInvoiced($connection, $order);
    }

    /**
     * Whether the credit note goes through Peppol: as the invoice did (A.29), decided only once the invoice's own
     * delivery is settled. A Peppol invoice not sent yet (held, retrying or in doubt) parks the refund until it is
     * sent, refused for a buyer outside Peppol, or handed over on the alternative path.
     *
     * @param array<string, mixed> $meta
     * @param array{source: string, entity_type: string, entity_id: string} $orderSubject
     * @throws WaitingFor AWAITING_SENT
     */
    private function channel(Connection $connection, RefundPart $part, IssuedInvoice $invoice, array $meta, string $invoiceDocument, array $orderSubject): bool
    {
        if (($meta['sent'] ?? false) === true) {
            return true;
        }

        if (($meta['peppol']['expected'] ?? false) !== true || ($meta['delivery_path'] ?? null) === HoldDeadlines::ALTERNATIVE
            || $this->documents->sendRefused($connection, $invoiceDocument)) {
            return false;
        }

        throw new WaitingFor(WaitingFor::AWAITING_SENT, "The Peppol send of invoice {$invoice->label()} is not settled yet; the refund of order {$part->orderLocalId} is credited once it is.",
            [$orderSubject, DocumentRecorder::originalSubject($connection->id(), $invoice->id)]);
    }

    /**
     * @param array<string, mixed> $original the invoice as efaktura.sk shows it now
     * @return CreditNote|array<string, mixed> the reserved row, or the receipt of a part that is skipped
     * @throws ReviewRequired
     */
    private function reserve(Connection $connection, RefundPart $part, IssuedInvoice $invoice, array $original, string $subjectKey, EfakturaClient $client): CreditNote|array
    {
        $current = IssuedInvoice::fromApi($original, $invoice->currency);
        $details = ['order_id' => $part->orderLocalId, 'invoice_id' => $invoice->id, 'amount_minor' => $part->money->amount_minor];

        if ($current->status === 'cancelled') {
            $live = $this->notes->find($connection, $part->ref);

            if ($live !== null && $live->status !== CreditNotes::FAILED) {
                return $live; // reserved by another worker meanwhile: it may have landed, so it is recovered
            }

            return ['skipped' => 'invoice_cancelled', 'order_local_id' => $part->orderLocalId, 'invoice_id' => $invoice->id];
        }

        if ($current->currency !== $part->money->currency || $current->totalMinor === null) {
            throw new ReviewRequired(ReviewRequired::REFUND_CURRENCY_MISMATCH, "The refund of order {$part->orderLocalId} is in {$part->money->currency} and invoice {$invoice->label()} in {$current->currency}; no credit note was issued.",
                $subjectKey, $details);
        }

        // A refund once on its allocation review keeps that path when the invoice becomes single-rate: only the operator's lines are credited.
        $allocation = count($this->taxes($connection, $original, $part->money->currency)) === 1 && $this->allocations->find($connection->id(), $part->ref) === null
            && !$this->reviews->raised($connection->id(), ReviewRequired::REFUND_MIXED_RATES, self::reviewSubject($part)) ? null
            : $this->allocation($connection, $part, $invoice, $original, $client, $details);

        if (is_array($allocation)) {
            return $allocation;
        }

        try {
            [$row, $refunded] = $this->notes->reserve($connection, $part, $invoice->id, abs($current->totalMinor), fn (): array => $allocation === null
                ? $this->draft($connection, $part, $original, $subjectKey, $details) : $this->allocatedDraft($connection, $part, $original, $allocation));
        } catch (AllocationStale $e) {
            throw $this->allocationReview($connection, $part, $invoice, $original, $allocation->credits, $e->reason, $details);
        }

        if ($row === null) {
            throw new ReviewRequired(ReviewRequired::REFUND_EXCEEDS_INVOICE, "The refunds of order {$part->orderLocalId} would credit more than invoice {$invoice->label()} ("
                . "{$refunded} credited, {$part->money->amount_minor} more, total {$current->totalMinor} minor units); no credit note was issued.", $subjectKey, $details + ['count' => $refunded]);
        }

        return $row;
    }

    /**
     * The frozen request, buyer included: a retry under the same key never rebuilds it from the invoice as it is then.
     *
     * @param array<string, mixed> $original
     * @param array<string, mixed> $details
     * @return array<string, mixed>
     * @throws ReviewRequired REFUND_MIXED_RATES
     */
    private function draft(Connection $connection, RefundPart $part, array $original, string $subjectKey, array $details): array
    {
        $gross = ($original['prices_include_vat'] ?? false) === true;
        $taxes = $this->taxes($connection, $original, $part->money->currency, $unit);

        if (count($taxes) !== 1) {
            throw new ReviewRequired(ReviewRequired::REFUND_MIXED_RATES, "Invoice {$details['invoice_id']} has " . count($taxes) . ' VAT rates or treatments, and the refund of order '
                . "{$part->orderLocalId} does not say which lines it returns; no credit note was issued.", $subjectKey, $details + ['reason' => $part->lines === [] ? 'no_lines' : 'lines_unmatched']);
        }

        $tax = reset($taxes);
        $amount = $gross ? $part->money->amount_minor : self::net($part->money->amount_minor, (string) $tax['vat_rate']);
        $item = [
            'description' => $this->lineName($connection, is_string($original['language'] ?? null) ? $original['language'] : null),
            'quantity' => '1',
            'unit' => $unit ?? 'ks',
            ($gross ? 'unit_price_gross' : 'unit_price') => (new Money($this->sign($connection) * $amount, $part->money->currency))->toDecimalString(),
        ] + $tax;

        return $this->request($connection, $original, [$item], $part->refundedAt->setTimezone($this->settings->timeZone($connection))->format('Y-m-d'));
    }

    /**
     * The VAT rates and treatments of the invoice's goods, keyed by their JSON; the package's own rounding line
     * (spec §9.4) is no rate of the goods, and only one is left out.
     *
     * @param array<string, mixed> $original
     * @param string|null $unit set to the unit of the first line of goods that names one
     * @return array<string, array{vat_rate: string, tax_treatment?: string}>
     */
    private function taxes(Connection $connection, array $original, string $currency, ?string &$unit = null): array
    {
        $taxes = [];
        $skipped = false;

        foreach (is_array($original['items'] ?? null) ? $original['items'] : [] as $item) {
            if (!is_array($item)) {
                continue;
            }

            if (!$skipped && $this->isRoundingLine($connection, $item, $currency)) {
                $skipped = true;

                continue;
            }

            $tax = ['vat_rate' => (string) ($item['vat_rate'] ?? '')] + (isset($item['tax_treatment']) ? ['tax_treatment' => (string) $item['tax_treatment']] : []);
            $taxes[json_encode($tax)] = $tax;
            $unit ??= is_string($item['unit'] ?? null) && $item['unit'] !== '' ? $item['unit'] : null;
        }

        return $taxes;
    }

    /**
     * The refund's confirmed allocation to the lines of an invoice of several VAT rates or treatments (ACC-13), or why
     * it waits: none confirmed yet opens REFUND_MIXED_RATES on the refund and parks it until a person confirms one
     * (a review closed without it ends the refund: `skipped: reviewed`); a credit note in efaktura.sk that the package
     * did not issue and the person did not see when confirming opens it again, as what it took is not known.
     *
     * @param array<string, mixed> $original
     * @param array<string, mixed> $details
     * @return object|array<string, mixed> the confirmed allocation, or the receipt of a refund a person ended
     * @throws ReviewRequired
     */
    private function allocation(Connection $connection, RefundPart $part, IssuedInvoice $invoice, array $original, EfakturaClient $client, array $details): object|array
    {
        $row = $this->allocations->find($connection->id(), $part->ref);
        $subject = self::reviewSubject($part);

        if ($row?->status !== RefundAllocations::CONFIRMED) {
            if ($this->reviews->raised($connection->id(), ReviewRequired::REFUND_MIXED_RATES, $subject)
                && $this->reviews->findOpen($connection->id(), ReviewRequired::REFUND_MIXED_RATES, $subject) === null) {
                return ['skipped' => 'reviewed', 'order_local_id' => $part->orderLocalId, 'invoice_id' => $invoice->id];
            }

            throw $this->allocationReview($connection, $part, $invoice, $original, $this->foreignCredits($connection, $invoice, $client) ?? [],
                $part->lines === [] ? 'no_lines' : 'lines_unmatched', $details);
        }

        $credits = $this->foreignCredits($connection, $invoice, $client);

        if ($credits === null || array_diff($credits, $row->credits) !== []) {
            throw $this->allocationReview($connection, $part, $invoice, $original, $credits ?? $row->credits, $credits === null ? 'credit_notes_unread' : 'external_credit', $details);
        }

        return $row;
    }

    /**
     * Opens (or opens again) the refund's allocation and its review, which parks the refund until it is closed.
     *
     * @param array<string, mixed> $original
     * @param list<string> $credits
     * @param array<string, mixed> $details
     */
    private function allocationReview(Connection $connection, RefundPart $part, IssuedInvoice $invoice, array $original, array $credits, string $reason, array $details): ReviewRequired
    {
        $lines = LineAllocation::lines($original, $part->money->currency);
        $subject = self::reviewSubject($part);

        if ($lines !== null) {
            $this->allocations->open($connection, $part, $part->refundedAt->setTimezone($this->settings->timeZone($connection))->format('Y-m-d'), $invoice->id,
                ($original['prices_include_vat'] ?? false) === true, $lines, $credits, $reason, $subject);
        } else {
            $this->allocations->unreadable($connection->id(), $part->ref, $invoice->id, $credits, 'lines_unknown');
        }

        return new ReviewRequired(ReviewRequired::REFUND_MIXED_RATES, "Invoice {$invoice->label()} has several VAT rates or treatments; the refund of order {$part->orderLocalId} waits until a person "
            . 'allocates it to the invoice\'s lines and confirms the credit note.', $subject,
            $details + ['reason' => $lines === null ? 'lines_unknown' : $reason] + ($credits === [] ? [] : ['invoice_ids' => array_slice($credits, 0, 20)]), true);
    }

    /**
     * The credit notes of the invoice in efaktura.sk that the package did not issue, cancelled ones left out; null when
     * they cannot all be read. Read whole, as one made by hand need not carry the order number.
     *
     * @return list<string>|null
     */
    private function foreignCredits(Connection $connection, IssuedInvoice $invoice, EfakturaClient $client): ?array
    {
        try {
            $rows = $client->paginate('invoices', ['type' => 'credit_note']);
        } catch (EfakturaException) {
            return null;
        }

        $held = $this->notes->creditNoteIds($connection, $invoice->id);
        $number = $invoice->orderNumber ?? '';
        $ids = [];

        foreach ($rows as $row) {
            if (!is_array($row) || ($row['type'] ?? null) !== 'credit_note' || ($row['status'] ?? null) === 'cancelled' || in_array((string) ($row['id'] ?? ''), $held, true)) {
                continue;
            }

            $of = $row['original_invoice_id'] ?? null;

            if ($of === $invoice->id || (!is_string($of) && $number !== '' && (string) ($row['order_number'] ?? '') === $number)) {
                $ids[] = (string) ($row['id'] ?? '');
            }
        }

        sort($ids);

        return $ids;
    }

    /**
     * The request of a confirmed allocation, built again from the invoice as efaktura.sk shows it now, under the
     * invoice's credit-note lock: it must give exactly the lines the person confirmed, within what the package's other
     * allocations leave of each line (through the mappings confirmed after an edit of the invoice), and no credit note of
     * the package may have taken an unknown part of the invoice.
     *
     * @param array<string, mixed> $original
     * @return array<string, mixed>
     * @throws AllocationStale
     */
    private function allocatedDraft(Connection $connection, RefundPart $part, array $original, object $allocation): array
    {
        $lines = LineAllocation::lines($original, $part->money->currency);

        if ($lines === null || array_column($lines, 'fingerprint') !== array_column($allocation->lines, 'fingerprint')) {
            throw new AllocationStale('lines_changed');
        }

        if ($this->allocations->creditedOtherwise($connection->id(), $allocation->invoice_id, $part->ref)) {
            throw new AllocationStale('credited_otherwise');
        }

        if ($this->allocations->allocatedToOtherLines($connection->id(), $allocation->invoice_id, $part->ref, $lines)) {
            throw new AllocationStale('lines_edited');
        }

        try {
            $proposal = LineAllocation::propose($lines, ($original['prices_include_vat'] ?? false) === true, (array) $allocation->allocation,
                $this->allocations->consumed($connection->id(), $allocation->invoice_id, $part->ref, $lines), $part->money->amount_minor, $part->money->currency, $this->sign($connection));
        } catch (\InvalidArgumentException) {
            throw new AllocationStale('exceeds_line');
        }

        if ($proposal['proposal'] !== $allocation->proposal) {
            throw new AllocationStale('proposal_stale');
        }

        return $this->request($connection, $original, $proposal['items'], $part->refundedAt->setTimezone($this->settings->timeZone($connection))->format('Y-m-d'));
    }

    /** The sign of a credit note's prices (`refunds.amount_sign`): 1 or -1. */
    public function sign(Connection $connection): int
    {
        return $this->settings->get($connection, 'refunds.amount_sign', self::SIGN_POSITIVE) === self::SIGN_NEGATIVE ? -1 : 1;
    }

    /**
     * The credit note's request: `$items` under the header and buyer of the invoice it corrects, issued today.
     *
     * @param array<string, mixed> $original the invoice as efaktura.sk shows it now
     * @param list<array<string, mixed>> $items
     * @param string $deliveryDate taken only when the invoice shows none
     * @return array<string, mixed>
     */
    public function request(Connection $connection, array $original, array $items, string $deliveryDate): array
    {
        $header = array_intersect_key($original, array_flip(self::HEADER_KEYS));
        $buyer = isset($original['customer']['name']) && is_array($original['customer'])
            ? ['customer' => array_intersect_key($original['customer'], array_flip(self::BUYER_KEYS))]
            : ['customer_id' => $original['customer']['id'] ?? $original['customer_id'] ?? null];

        return array_filter($header + [
            // As every sandbox invoice (A.21): the copied buyer is checked against the register otherwise.
            'made_up_details' => $connection->environment() === 'test' ? true : null,
        ], static fn ($v) => $v !== null && $v !== '') + [
            'type' => 'credit_note',
            'original_invoice_id' => (string) $original['id'],
            'prices_include_vat' => ($original['prices_include_vat'] ?? false) === true,
            'issue_date' => $this->window->today($connection),
            // A corrective invoice keeps the supply date of the invoice it changes (LB-SK-VAT-74-3C).
            'delivery_date' => is_string($original['delivery_date'] ?? null) && $original['delivery_date'] !== ''
                ? substr($original['delivery_date'], 0, 10) : $deliveryDate,
            'items' => $items,
        ] + $buyer;
    }

    private static function voiding(IssuedInvoice $invoice): Transient
    {
        return new Transient(Transient::UNKNOWN, "Invoice {$invoice->label()} is being cancelled with its order; the refund is looked at again once that is known.", null, false);
    }

    /**
     * Sends the reserved row's request, or finds out what became of it.
     *
     * @param (\Closure(OperationContext): ?EfakturaException)|null $guard asked right before the send: why it is not to be
     *        sent, only when it cannot have landed earlier; by default a refund's, which stops for a storno
     * @throws EfakturaException
     */
    public function create(Connection $connection, RefundPart $part, CreditNote $row, EfakturaClient $client, ?\Closure $guard = null): IssuedInvoice
    {
        $key = $part->cancellation ? self::cancellationKey($connection, $row->invoiceId, $row->attempt) : self::key($connection, $part->ref, $row->attempt);
        $what = $part->cancellation ? "the cancelled order {$part->orderLocalId}" : "the refund of order {$part->orderLocalId}";
        $body = $row->draft;
        // The row is committed by now, so a storno that starts after this look finds it and stops. A request sent before
        // may have landed: it is never given up for the claim, which stops for it.
        $guard ??= fn (OperationContext $context): ?EfakturaException => $context->attempt > 1 || $this->references->voidState($connection, $part->commerceSource, $part->orderLocalId) === null ? null
            : new Transient(Transient::UNKNOWN, 'The invoice is being cancelled with its order; the credit note was not sent.', null, false);
        $request = new OperationRequest(
            idempotencyKey: $key,
            class: OperationClass::FINANCIAL_WRITE,
            body: [$part->cancellation ? 'cancellation' : 'refund' => $part->ref, 'type' => 'credit_note'],
            scope: self::SCOPE,
            connectionId: $connection->id(),
            environment: $connection->environment(),
            accountKey: $connection->accountKey(),
            target: 'invoice:' . $row->invoiceId,
            recovery: RecoveryStrategy::QUERY,
        );
        $refused = null;
        $doubt = null;
        $abandon = 'not_sent';
        $originalId = $this->originalDocument($connection, $part);

        $result = $this->runner->run(
            $request,
            function (OperationContext $context) use ($connection, $client, $body, $key, $row, $part, $guard, $originalId, &$refused, &$abandon): array {
                $refused = $guard($context);

                if ($refused !== null) {
                    $this->notes->failed($row);

                    throw new OperationNotSentException($refused->getMessage());
                }

                // A later attempt may have landed: it was reserved before, unless the first one stopped short of its
                // reservation (nothing sent then), or the row predates the ledger (sent without one; recorded once issued).
                if ($originalId !== null && ($context->attempt === 1 || ($row->ledger && $this->corrections->find($connection, $row, $originalId) === null))) {
                    try {
                        $this->corrections->reserve($connection, $row, $originalId, self::reasonCode($part));
                    } catch (CorrectionException $e) {
                        $this->notes->failed($row);
                        $refused = $this->correctionRefused($part, $row, $e);

                        throw new OperationNotSentException($refused->getMessage());
                    }
                }

                try {
                    $credit = IssuedInvoice::fromApi($client->post('invoices', $body, [], $key)->data, $part->money->currency);
                } catch (InDoubt $e) {
                    throw $e;
                } catch (Conflict $e) {
                    $refused = $e; // the same key still in flight: sent again, with the same body, after a pause

                    throw new OperationNotSentException($e->getMessage());
                } catch (Transient $e) {
                    if ($e->sent) {
                        throw $e;
                    }

                    // Proven unsent: the next try builds a new draft (today's date, the send window) under a new key.
                    $this->notes->failed($row);
                    $refused = $e;

                    throw new OperationNotSentException($e->getMessage());
                } catch (EfakturaException $e) {
                    $code = $this->blockedCode($connection, $e);

                    // Only kept here: the ledger block and the review follow the run (blockedReview()).
                    if ($code !== null && $this->notes->blocked($row, $code)) {
                        throw new OperationNotSentException($e->getMessage());
                    }

                    $this->notes->failed($row);
                    $refused = $e;
                    $abandon = 'refused';

                    throw new OperationNotSentException($e->getMessage());
                }

                if ($credit->id === '') {
                    throw new Transient(Transient::INVALID_RESPONSE, 'efaktura.sk answered the credit note without an id.', 200);
                }

                $this->notes->created($row, $credit);

                return $credit->toArray();
            },
            function (OperationContext $context) use ($connection, $client, $row, $part, &$doubt): Recovery {
                return $this->recover($connection, $client, $row, $part, $context, $doubt);
            },
        );

        $now = $this->notes->reload($row);

        if ($originalId !== null && $now->status === CreditNotes::FAILED) {
            $this->corrections->abandon($connection, $row, $originalId, $abandon); // what it held is free for the next attempt
        }

        if ($now->status === CreditNotes::BLOCKED && $now->creditNote === null && $now->blockedCode !== null) {
            throw $this->blockedReview($connection, $part, $now);
        }

        if ($result->succeeded() && (string) ($result->result['id'] ?? '') !== '') {
            $credit = IssuedInvoice::fromArray((array) $result->result);

            if ($this->notes->reload($row)->creditNote === null) {
                $this->notes->created($row, $credit); // found by recovery
            }

            return $credit;
        }

        if ($doubt !== null) {
            throw new ReviewRequired(ReviewRequired::IN_DOUBT_AMBIGUOUS, "The credit note of {$what} may be any of {$doubt['candidates']} efaktura.sk credit notes"
                . " of this amount on invoice {$row->invoiceId}, with {$doubt['refunds']} requests of this amount in doubt; none was adopted and none created.",
                BuyerPayload::subjectKeyFor($part->commerceSource, $part->orderLocalId),
                ['order_id' => $part->orderLocalId, 'invoice_id' => $row->invoiceId, 'amount_minor' => $part->money->amount_minor, 'invoice_ids' => $doubt['ids']]);
        }

        if ($refused !== null && $result->state === OperationState::PENDING) {
            throw $refused;
        }

        if ($result->state === OperationState::RUNNING || $result->state === OperationState::PENDING) {
            throw new Transient(Transient::UNKNOWN, 'Another worker is issuing this credit note right now.', null, false);
        }

        throw new InDoubt('Whether efaktura.sk issued the credit note is not known yet; it is recovered before anything is sent again.');
    }

    /**
     * Tells aFina's correction ledger that the row's credit note is issued and recorded as `$documentId`.
     *
     * @return array<string, string> receipt fields (CreditCorrections::record())
     */
    public function recordCorrection(Connection $connection, RefundPart $part, CreditNote $row, string $documentId, IssuedInvoice $credit): array
    {
        $originalId = $this->originalDocument($connection, $part);

        return $originalId === null ? [] : $this->corrections->record($connection, $row, $originalId, $documentId, $credit, self::reasonCode($part));
    }

    /**
     * Names the refund that returned the money as what settled the row's issued correction, every time the refund is
     * delivered (aFina keeps one per refund). Nothing for a cancelled order's credit note or a refund aFina does not name.
     * SettlementBackfill does the same for the credit notes recorded before.
     *
     * @return array<string, string> receipt fields (CreditCorrections::settle())
     */
    public function settleCorrection(Connection $connection, RefundPart $part, CreditNote $row, ?string $correctionId): array
    {
        if ($correctionId === null || $part->cancellation || $part->refundId === null) {
            return [];
        }

        // The order's share of the refund: one refund of several orders settles each order's credit note with its own.
        return $this->corrections->settle($correctionId, $part->refundId, min($row->amountMinor, $part->money->amount_minor), $row->currency, $this->refundedOn($connection, $part));
    }

    private function refundedOn(Connection $connection, RefundPart $part): string
    {
        return $part->refundedAt->setTimezone($this->settings->timeZone($connection))->format('Y-m-d');
    }

    /** The K44 document of the order's invoice: the original every credit note of the package corrects. */
    private function originalDocument(Connection $connection, RefundPart $part): ?string
    {
        $id = $this->references->metadataFor($connection, $part->commerceSource, $part->orderLocalId)['document_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    private static function reasonCode(RefundPart $part): string
    {
        return $part->cancellation ? 'order_cancelled' : 'refund';
    }

    /** aFina refused to reserve the correction: nothing was sent, a person looks. */
    private function correctionRefused(RefundPart $part, CreditNote $row, CorrectionException $e): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::REFUND_CORRECTION_REFUSED, "aFina refused the credit note of invoice {$row->invoiceId} for order {$part->orderLocalId} ({$e->reason}); nothing was sent.",
            BuyerPayload::subjectKeyFor($part->commerceSource, $part->orderLocalId),
            ['order_id' => $part->orderLocalId, 'invoice_id' => $row->invoiceId, 'amount_minor' => $row->amountMinor, 'correction_reason' => $e->reason]);
    }

    /** The code of a refusal that `refunds.blocked_codes` names, as configured; else null. */
    private function blockedCode(Connection $connection, EfakturaException $e): ?string
    {
        $codes = $this->settings->get($connection, 'refunds.blocked_codes', []);
        $codes = is_array($codes) ? array_filter($codes, 'is_string') : [];

        return array_values(array_intersect(array_filter([$e->apiCode, $e->errorCode], 'is_string'), $codes))[0] ?? null;
    }

    /** A blocked code as aFina keeps it on the reservation. */
    private static function ledgerCode(string $code): string
    {
        $code = trim(strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', $code)), '_');

        return substr(preg_match('/^[a-z]/', $code) === 1 ? $code : 'code_' . $code, 0, 64);
    }

    /**
     * efaktura.sk takes no more credit notes of the invoice through its API (the row is blocked with the code): the
     * reservation stays with the code, and a person issues the credit note in efaktura.sk and records it in aFina by the
     * external route under the same key. Safe to run again: a redelivery does it while the row keeps its code.
     * One review per refund (ACC-13b2); those raised on the order before are split by BlockedReviews.
     */
    public function blockedReview(Connection $connection, RefundPart $part, CreditNote $row): ReviewRequired
    {
        $code = (string) $row->blockedCode;
        $originalId = $this->originalDocument($connection, $part);
        $correctionId = $originalId === null ? null : $this->corrections->block($connection, $row, $originalId, self::ledgerCode($code));

        return new ReviewRequired(ReviewRequired::CREDIT_NOTE_BLOCKED, "efaktura.sk took no credit note of invoice {$row->invoiceId} for order {$part->orderLocalId} through its API ({$code}).",
            self::rowSubject($row), $this->blockedDetails($connection, $row, $code, $correctionId, $part));
    }

    /**
     * What the review of a blocked row names.
     *
     * @param RefundPart|null $part the row's refund, null when its event is not found
     * @param bool $dayKnown false: `refundedAt` is not the refund's day, so the refund, which would settle on it, is not named
     * @return array<string, int|string>
     */
    public function blockedDetails(Connection $connection, CreditNote $row, ?string $code, ?string $correctionId, ?RefundPart $part, bool $dayKnown = true): array
    {
        // The refund that settles the correction once a person records it by the external route (RefundReviewActions).
        $settles = $part?->refundId !== null && $dayKnown;

        return array_filter(['order_id' => $row->orderLocalId, 'order_hash' => hash('sha256', BuyerPayload::subjectKeyFor($row->commerceSource, $row->orderLocalId)),
            'invoice_id' => $row->invoiceId, 'amount_minor' => $row->amountMinor, 'code' => $code, 'correction_id' => $correctionId,
            'payment_id' => $part?->paymentId, 'refund_id' => $settles ? $part->refundId : null, 'refunded_on' => $settles ? $this->refundedOn($connection, $part) : null],
            static fn ($v) => $v !== null);
    }

    /**
     * Raises the blocked row's review here rather than through the delivery, so the row's code is cleared only once it
     * exists; the receipt is the one the delivery gives a review.
     *
     * @return array{order_local_id: string, review: string, review_id: int}
     */
    private function tellBlocked(Connection $connection, RefundPart $part, CreditNote $row, ReviewRequired $review): array
    {
        $item = $this->reviews->raise($connection->id(), $connection->environment(), $review->errorCode, $review->subjectKey, $review->details);
        $this->notes->told($row);

        return ['order_local_id' => $part->orderLocalId, 'review' => $review->errorCode, 'review_id' => $item->id];
    }

    /**
     * Within `operations.idempotency_trust_hours` the same key and body are sent again (efaktura.sk answers the
     * credit note it kept); after that the invoice's credit notes are read, and exactly one of this amount that no
     * other refund holds is adopted, unless another unsettled refund of the invoice could own it too. None proves
     * nothing (as for invoices, never absent after the trust window); several candidates or owners are a review.
     *
     * @param array{candidates: int, refunds: int, ids: list<string>}|null $doubt set when the find is ambiguous
     */
    private function recover(Connection $connection, EfakturaClient $client, CreditNote $row, RefundPart $part, OperationContext $context, ?array &$doubt): Recovery
    {
        $now = $this->clock->now()->getTimestamp();
        $sent = $context->lastDispatchedAt ?? $context->createdAt;
        $window = (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);

        if ($sent !== null && $now - $sent->getTimestamp() <= $window) {
            return Recovery::inconclusive('the credit note may still be in flight');
        }

        $trust = max(0, (int) $this->settings->get($connection, 'operations.idempotency_trust_hours', 24)) * 3600;
        $first = $context->createdAt ?? $sent;

        if ($first !== null && $now - $first->getTimestamp() < $trust) {
            return Recovery::absent();
        }

        try {
            $rows = $client->paginate('invoices', array_filter(['order_number' => $row->draft['order_number'] ?? null, 'type' => 'credit_note'], static fn ($v) => $v !== null));
        } catch (EfakturaException $e) {
            return Recovery::inconclusive($e->errorCode);
        }

        $held = $this->notes->creditNoteIds($connection, $row->invoiceId);
        $found = array_values(array_filter($rows, static fn ($r) => is_array($r) && (string) ($r['type'] ?? '') === 'credit_note'
            && (string) ($r['original_invoice_id'] ?? '') === $row->invoiceId && !in_array((string) ($r['id'] ?? ''), $held, true)
            && abs((int) IssuedInvoice::minor($r['total'] ?? null, $part->money->currency)) === $part->money->amount_minor));

        if ($found === []) {
            // A cancelled order holds its invoice until this is known, so a person is asked instead of waiting on.
            $doubt = $part->cancellation ? ['candidates' => 0, 'refunds' => 1, 'ids' => []] : null;

            return Recovery::inconclusive('credit notes found: 0');
        }

        $rivals = $this->notes->rivals($connection, $row);

        if (count($found) === 1 && $rivals === 0) {
            return Recovery::found(IssuedInvoice::fromApi($found[0], $part->money->currency, true)->toArray());
        }

        $doubt = ['candidates' => count($found), 'refunds' => $rivals + 1, 'ids' => array_map(static fn (array $r) => (string) ($r['id'] ?? ''), array_slice($found, 0, 20))];

        return Recovery::inconclusive('IN_DOUBT_AMBIGUOUS: credit notes found: ' . count($found) . ', refunds of this amount in doubt: ' . ($rivals + 1));
    }

    /**
     * Whether an invoice item is the rounding line InvoiceBuilder writes: one of its names (any language), quantity 1,
     * 0 % and within the rounding tolerance. Anything else counts as goods (fails closed to REFUND_MIXED_RATES).
     *
     * @param array<array-key, mixed> $item
     */
    private function isRoundingLine(Connection $connection, array $item, string $currency): bool
    {
        $price = IssuedInvoice::minor($item['unit_price_gross'] ?? $item['unit_price'] ?? null, $currency);
        $rate = $item['vat_rate'] ?? null;

        if ($price === null || abs($price) > max(0, (int) $this->settings->get($connection, 'rounding.tolerance_max_minor', 5))
            || !is_numeric($item['quantity'] ?? null) || (float) $item['quantity'] !== 1.0
            || !is_numeric($rate) || (float) $rate !== 0.0) {
            return false;
        }

        $max = $this->settings->get($connection, 'items.description_max', LineItems::DEFAULT_DESCRIPTION_MAX);
        $max = is_int($max) && $max > 0 ? $max : LineItems::DEFAULT_DESCRIPTION_MAX;
        $names = $this->settings->get($connection, 'rounding.line_name', []);
        $names = array_merge(is_array($names) ? array_filter($names, 'is_string') : [], [Lang::get('line_rounding')]);
        $names = array_map(static fn (string $n): string => mb_substr(trim($n), 0, $max), $names);

        return in_array(trim((string) ($item['description'] ?? '')), $names, true);
    }

    private function lineName(Connection $connection, ?string $lang): string
    {
        $texts = $this->settings->get($connection, 'refunds.line_name', []);
        $texts = is_array($texts) ? array_filter($texts, static fn ($t) => is_string($t) && trim($t) !== '') : [];
        $lang = strtolower(trim((string) $lang));

        return (string) ($texts[$lang] ?? $texts[substr($lang, 0, 2)] ?? $texts['en'] ?? ($texts === [] ? Lang::get('line_refund') : reset($texts)));
    }

    /**
     * The net price whose VAT at `$rate` (rounded half away from zero, as efaktura.sk is assumed to round) gives
     * exactly `$gross`; the nearest when none does (then the total check raises a review).
     */
    public static function net(int $gross, string $rate): int
    {
        $percent = (float) $rate;
        $estimate = (int) round($gross * 100 / (100 + $percent));

        foreach ([0, -1, 1, -2, 2] as $step) {
            $net = $estimate + $step;

            if ($net + (int) round($net * $percent / 100) === $gross) {
                return $net;
            }
        }

        return $estimate;
    }
}
