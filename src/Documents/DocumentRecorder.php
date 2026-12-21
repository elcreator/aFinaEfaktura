<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Documents;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentConflictException;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentFiles;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRecipient;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\RecipientCheck;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\RetryPolicy;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFinaEfaktura\Account\OrganizationSnapshots;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Exceptions\WaitingFor;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Http\Download;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Inbound\InboundQueue;
use Elcreator\aFinaEfaktura\Inbound\ProviderTime;
use Elcreator\aFinaEfaktura\Inbound\SentDocuments;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Orders\OrderReader;
use Elcreator\aFinaEfaktura\Peppol\NoRecipientActions;
use Elcreator\aFinaEfaktura\Peppol\PeppolStatus;
use Elcreator\aFinaEfaktura\Peppol\Transport;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Locks;
use Elcreator\aFinaEfaktura\Support\Settings;
use Elcreator\aFinaEfaktura\Tax\SellerFacts;
use Illuminate\Support\Facades\DB;

/**
 * Records an issued invoice in aFina's legal documents (K44, spec §15) and keeps its original there.
 *
 * - Recorded right after the create, before the Peppol send: an invoice efaktura.sk issued and numbered is never
 *   missing from K44 because its send failed. Content is built from efaktura.sk's answer (number, dates, totals) and
 *   the order's buyer, never from a rebuilt payload; a document recorded before is only amended.
 * - Issuer the seller's DIČ, jurisdiction the organisation's country (SK), series the number prefix, format
 *   `peppol_bis3` when Peppol is expected and `pdf` otherwise, dates in `timezone`, the discovery check, and the
 *   deadlines: `issue_by` (supply + `deadlines.issue_days`, met by the issue) and, for a Peppol
 *   invoice, `report_by` only when `deadlines.report_days` is set.
 * - The legal original: for a Peppol invoice the archived UBL once the send is confirmed (OriginalFetchJob), for an
 *   invoice without Peppol the PDF, read before the document is recorded (recording wakes the order's parked
 *   payments) and committed with it, or else left to the job.
 * - Payments wait for two gates (gate()): the confirmed send (`submission: accepted`) for a Peppol invoice, and the
 *   original kept or given up.
 * - The send's state goes to K44 in one place (applyStatus()), under the invoice's named lock, whoever read it: the
 *   job `efaktura.original` or the inbound job of webhooks and polling (EF06).
 */
final class DocumentRecorder
{
    public const JOB = 'efaktura.original';
    public const JOB_DELAY_SECONDS = 60;
    public const JOB_MAX_DELAY_SECONDS = 1800;
    public const JOB_ATTEMPTS = 100;
    public const SUBJECT_TYPE = 'efaktura_original';

    /** What applyStatus() made of a send state. */
    public const SEND_ACCEPTED = 'accepted';
    public const SEND_FAILED = 'failed';
    public const SEND_NOT_REGISTERED = 'not_registered';
    public const SEND_PENDING = 'pending';
    public const SEND_MISSING = 'missing';

    /** The K44 reason of a Peppol send efaktura.sk refused for a buyer outside Peppol: such a send is never repeated. */
    public const REASON_NOT_REGISTERED = 'recipient_not_registered';

    /** The rule each K44 deadline follows (docs/legal-basis.md). */
    public const BASIS_ISSUE = 'SK 222/2004 § 85o ods. 6 (LB-SK-EINV-ISSUE)';
    public const BASIS_REPORT = 'deadlines.report_days, seller setting (LB-SK-EINV-DEADLINE)';

    public function __construct(
        private readonly DocumentRegistry $registry,
        private readonly DocumentQueries $queries,
        private readonly DocumentFiles $files,
        private readonly TaskQueue $jobs,
        private readonly OrderReferences $references,
        private readonly Transport $transport,
        private readonly HoldDeadlines $holds,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly ?SentDocuments $sent = null,
        private readonly ?InboundQueue $inbound = null,
        private readonly ?ReviewQueue $reviews = null,
    ) {
    }

    /** The named lock every status write of one invoice's document holds (inside a transaction). */
    public static function lock(string $connectionId, string $invoiceId): void
    {
        Locks::hold(DB::connection(), 'document/' . $connectionId . '/' . rawurlencode($invoiceId));
    }

    /** The subject a payment waiting for the send or the original parks on; the job wakes it. */
    public static function originalSubject(string $connectionId, string $invoiceId): array
    {
        return ['source' => aFinaEfakturaServiceProvider::SOURCE, 'entity_type' => self::SUBJECT_TYPE, 'entity_id' => $connectionId . '.' . $invoiceId];
    }

    public static function wakeOriginal(string $connectionId, string $invoiceId): void
    {
        Parking::wakeKey(DB::connection(), Subject::of(self::originalSubject($connectionId, $invoiceId))->key(), Carbon::now());
    }

    /**
     * Wakes what is parked on the order (a payment waiting for its invoice) once the invoice is recorded and referenced.
     * The kernel already wakes a document's linked orders when it records the link; this keeps the wake explicit, also
     * for an existing document, and wakes nothing when nothing is parked.
     */
    private static function wakeOrder(OrderSnapshot $order): void
    {
        Parking::wakeKey(DB::connection(), Subject::of(['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId])->key(), Carbon::now());
    }

    /** A refund of the order reviewed as REFUND_NO_INVOICE gets no credit note now: the operator is told the invoice appeared. */
    private function refundsReviewed(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice): void
    {
        $this->reviews?->invoiceAppeared($connection->id(), $connection->environment(), BuyerPayload::subjectKey($order), $order->localId, $invoice->id);
    }

    /**
     * @param \DateTimeImmutable|null $paidAt the capture that issued the invoice (`dates.payment`)
     * @param DocumentRecipient|null $recipient the buyer as issued; null (not known) records nothing new
     * @return string the K44 document id
     * @throws ReviewRequired DOCUMENT_CHANGED_AFTER_ISSUE, ISSUED_RECIPIENT_UNKNOWN (parked)
     */
    public function record(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, bool $peppol, ?DocumentRecipient $recipient,
        ?RecipientCheck $check = null, ?\DateTimeImmutable $paidAt = null): string
    {
        $existing = $this->queries->findByExternal(aFinaEfakturaServiceProvider::PROVIDER, $connection->id(), $connection->environment(), $invoice->id);

        if ($existing !== null) {
            $this->references->attach($connection, $order, $invoice, ['document_id' => $existing->id]);
            self::wakeOrder($order);
            $this->refundsReviewed($connection, $order, $invoice);
                        $this->trackReport($connection, $order, $invoice, $existing->id, $peppol); // idempotent: a document recovered after the backfill

            if (!$peppol && !self::hasOriginal($existing)) {
                $this->enqueue($connection, $order, $invoice, $existing->id, false);
            }

            return $existing->id;
        }

        // The recipient comes only from the issue time; the order as it is now never stands in for it.
        if ($recipient === null) {
            throw new ReviewRequired(ReviewRequired::ISSUED_RECIPIENT_UNKNOWN, "The buyer efaktura.sk invoice {$invoice->label()} was issued to is not known here, so it is not recorded in"
                . ' aFina; nothing is sent and no payment is posted.', BuyerPayload::subjectKey($order), ['order_id' => $order->localId, 'invoice_id' => $invoice->id], true,
                [['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId]]);
        }

        $pdf = null;

        if (!$peppol) {
            try {
                $pdf = $this->transport->pdf($connection, $invoice->id);
            } catch (EfakturaException) {
                $pdf = null; // the job fetches it
            }
        }

        $documentId = DB::connection()->transaction(function () use ($connection, $order, $invoice, $peppol, $recipient, $check, $paidAt, $pdf): string {
            try {
                $document = $this->registry->record($this->change($connection, $order, $invoice, $peppol, $recipient, $check, $paidAt))->document;
            } catch (DocumentConflictException $e) {
                throw self::changed($order, $invoice, $e);
            }

            if ($pdf instanceof Download) {
                $this->store($document->id, $pdf, DocumentFile::ORIGINAL, $invoice, BuyerPayload::subjectKey($order));
            } elseif (!$peppol) {
                $this->enqueue($connection, $order, $invoice, $document->id, false);
            }

            $this->references->attach($connection, $order, $invoice, ['document_id' => $document->id]);
            $this->holds->met($connection, $order);
            $this->trackReport($connection, $order, $invoice, $document->id, $peppol);
            self::wakeOrder($order);

            return $document->id;
        });
        // After the commit: a refund review inserted later then finds the invoice (CreditNoteIssuer::reviewNoInvoice()).
        $this->refundsReviewed($connection, $order, $invoice);

        return $documentId;
    }

    /**
     * Records a credit note (spec §15.1): `credit_note` in the format of the invoice it corrects, linked to the order,
     * `corrects` the invoice's document and `refund` the payment, to the buyer the invoice was issued to. No deadline
     * is stamped: the credit note is issued when the refund arrives (LB-SK-VAT-73-1E, LB-SK-VAT-85O-6C). The order's
     * invoice reference is never touched. Idempotent by efaktura.sk's id.
     *
     * @throws ReviewRequired DOCUMENT_CHANGED_AFTER_ISSUE, INVOICE_DATE_UNKNOWN, ISSUED_RECIPIENT_UNKNOWN
     */
    public function recordCreditNote(Connection $connection, string $source, string $localId, IssuedInvoice $credit, string $invoiceDocumentId, bool $peppol, ?string $paymentId): string
    {
        $existing = $this->queries->findByExternal(aFinaEfakturaServiceProvider::PROVIDER, $connection->id(), $connection->environment(), $credit->id);

        if ($existing !== null) {
            return $existing->id;
        }

        $subjectKey = BuyerPayload::subjectKeyFor($source, $localId);
        $orderSubject = ['source' => $source, 'entity_type' => 'order', 'entity_id' => $localId];
        $invoice = $this->queries->find($invoiceDocumentId);

        if ($invoice?->recipient === null) {
            throw new ReviewRequired(ReviewRequired::ISSUED_RECIPIENT_UNKNOWN, "The buyer of the invoice credit note {$credit->label()} corrects is not known here, so it is not recorded in aFina.",
                $subjectKey, ['order_id' => $localId, 'invoice_id' => $credit->id, 'document_id' => $invoiceDocumentId]);
        }

        if ($credit->issueDate === null || $credit->deliveryDate === null) {
            throw ReviewRequired::invoiceDateUnknown($subjectKey, $orderSubject, $credit->id, $credit->label(),
                array_keys(array_filter(['issue_date' => $credit->issueDate === null, 'delivery_date' => $credit->deliveryDate === null])));
        }

        $zone = $this->settings->timeZone($connection);
        $absolute = new IssuedInvoice($credit->id, $credit->number, $credit->prefix, $credit->status, $credit->type, $credit->currency,
            $credit->totalMinor === null ? null : abs($credit->totalMinor), $credit->baseMinor === null ? null : abs($credit->baseMinor),
            $credit->vatMinor === null ? null : abs($credit->vatMinor), $credit->issueDate, $credit->deliveryDate, $credit->dueDate, $credit->variableSymbol,
            $credit->orderNumber, $credit->createdAt, $credit->exchangeRate);
        $links = [DocumentLink::order($source, $localId, OrderReader::TYPE), DocumentLink::document($invoiceDocumentId, 'corrects')];

        if ($paymentId !== null && $paymentId !== '') {
            $links[] = DocumentLink::payment($paymentId, 'refund');
        }

        $change = new DocumentChange(
            provider: aFinaEfakturaServiceProvider::PROVIDER,
            environment: $connection->environment(),
            kind: LegalDocument::CREDIT_NOTE,
            externalId: $credit->id,
            connectionId: $connection->id(),
            issuerId: self::issuer($connection),
            jurisdiction: SellerFacts::of($connection)->country ?? 'SK',
            series: mb_substr($credit->prefix, 0, 64),
            number: $credit->number !== '' ? $credit->number : null,
            format: $invoice->format ?? ($peppol ? LegalDocument::PEPPOL_BIS3 : LegalDocument::PDF),
            dates: new DocumentDates($zone->getName(), $credit->issueDate, $credit->deliveryDate),
            totals: $this->totals($absolute, $credit->issueDate),
            recipient: $invoice->recipient,
            links: $links,
            identifiers: $credit->variableSymbol !== null ? ['payment_reference' => mb_substr($credit->variableSymbol, 0, 191)] : [],
            lifecycle: DocumentStatus::ISSUED,
            issuedAt: $credit->createdAt !== null && strtotime($credit->createdAt) !== false ? Timestamp::format(new \DateTimeImmutable($credit->createdAt)) : null,
        );

        try {
            return $this->registry->record($change)->document->id;
        } catch (DocumentConflictException $e) {
            throw new ReviewRequired(ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE, "K44 already holds efaktura.sk credit note {$credit->label()} with other content; nothing was changed.",
                $subjectKey, ['invoice_id' => $credit->id]);
        }
    }

    /** After efaktura.sk accepted a credit note's Peppol send: `submission: pending` (watching it is EF08b). */
    public function creditSubmitted(string $documentId): void
    {
        $document = $this->queries->find($documentId);

        if ($document !== null && $document->status(DocumentStatus::SUBMISSION) === null) {
            $this->registry->transition($documentId, new StatusReport(DocumentStatus::SUBMISSION, DocumentStatus::PENDING, $this->clock->now(), null, aFinaEfakturaServiceProvider::PROVIDER));
        }
    }

    /**
     * The package's watched deadlines of a newly recorded document (Deadlines\DeadlineWatcher): `status_by` for a
     * Peppol invoice (`peppol.status_alert_hours` after it was recorded, package policy) and `report_by` only when
     * the seller set `deadlines.report_days` (LB-SK-EINV-DEADLINE), for a Peppol invoice too: no other is reported.
     */
    private function trackReport(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, string $documentId, bool $peppol): void
    {
        if (!$peppol) {
            return;
        }

        $reportDays = $this->settings->get($connection, 'deadlines.report_days');

        if (is_numeric($reportDays) && (int) $reportDays >= 0 && $invoice->issueDate !== null) {
            $this->holds->track($connection, $order, HoldDeadlines::REPORT_BY, self::plusDays((string) $invoice->issueDate, (int) $reportDays), null, $documentId, $invoice->id);
        }
    }

    /**
     * The alternative path an operator chose for a buyer outside Peppol (spec §14.4, LB-SK-EINV-CONSENT): the same
     * document, never sent through Peppol, K44 `delivery: sent` by the operator (`source: operator`, the actor, dated
     * when this runs), the decision on the order's reference (who, when, the channel, how and when the buyer
     * consented; never the correspondence), the hourly status alert closed, and the job `efaktura.original` in its
     * alternative mode (the UBL efaktura.sk serves, PDF as the rendering). Run again, it changes nothing.
     *
     * @param array{actor: string, at: string, channel?: string, basis?: string, consent_on?: string} $decision
     */
    public function alternativeDelivery(Connection $connection, string $source, string $localId, IssuedInvoice $invoice, string $documentId, array $decision, string $subjectKey): void
    {
        // `sent` records the operator's decision to hand the invoice over (dated now; the decision keeps its own time),
        // not a receipt: a later manual `delivered` records that. § 85o deems no delivery (LB-SK-EINV-CONSENT).
        $at = $this->clock->now();
        $decidedAt = Timestamp::parse((string) ($decision['at'] ?? '')) ?? (strtotime((string) ($decision['at'] ?? '')) !== false
            ? new \DateTimeImmutable((string) $decision['at'], new \DateTimeZone('UTC')) : $at);

        DB::connection()->transaction(function () use ($connection, $source, $localId, $invoice, $documentId, $decision, $at, $decidedAt, $subjectKey): void {
            self::lock($connection->id(), $invoice->id);

            // Recorded before (a retry after the review's resolution failed): the decision, its job and any later
            // delivery state stay as they are.
            if (($this->references->metadataFor($connection, $source, $localId)['delivery_path'] ?? null) === HoldDeadlines::ALTERNATIVE) {
                return;
            }

            $document = $this->queries->find($documentId);

            if ($document !== null && $document->status(DocumentStatus::DELIVERY) !== DocumentStatus::SENT) {
                $this->registry->transition($documentId, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::SENT, $at, 'alternative_channel', 'operator',
                    mb_substr((string) $decision['actor'], 0, 64)));
            }

            $this->references->updateUnlessVoided($connection, $source, $localId, ['delivery_path' => HoldDeadlines::ALTERNATIVE, 'alternative' => array_filter([
                'actor' => (string) $decision['actor'],
                'at' => Timestamp::format($decidedAt),
                'channel' => $decision['channel'] ?? null,
                'basis' => $decision['basis'] ?? null,
                'consent_on' => $decision['consent_on'] ?? null,
            ], static fn ($v) => $v !== null)]);
            $this->holds->close($connection, $source, $localId, HoldDeadlines::STATUS_BY, HoldDeadlines::MET);
            // § 85o ods. 9 has only an e-invoice sent through the delivery service reported (LB-SK-EINV-REPORT).
            $this->holds->close($connection, $source, $localId, HoldDeadlines::REPORT_BY, HoldDeadlines::VOID);
            // The original job commits with the decision (the task queue is in the database): never one without the other.
            $this->enqueueAlternative($connection, $source, $localId, $invoice, $documentId, $subjectKey);
        });

        self::wakeOriginal($connection->id(), $invoice->id);
    }

    /**
     * On a later export of an order on the alternative path: queues its original job when no original is kept and
     * no job was queued for it (a decision written before the job joined its transaction). Whether it queued one.
     */
    public function ensureAlternativeOriginal(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, string $documentId): bool
    {
        $queued = DB::connection()->transaction(function () use ($connection, $order, $invoice, $documentId): bool {
            self::lock($connection->id(), $invoice->id);
            $meta = $this->references->metadata($connection, $order);
            $document = $this->queries->find($documentId);

            if (($meta['delivery_path'] ?? null) !== HoldDeadlines::ALTERNATIVE || isset($meta['alternative_original']) || $document === null || self::hasOriginal($document)) {
                return false;
            }

            $this->enqueueAlternative($connection, $order->source, $order->localId, $invoice, $documentId, BuyerPayload::subjectKey($order));

            return true;
        });

        if ($queued) {
            self::wakeOriginal($connection->id(), $invoice->id);
        }

        return $queued;
    }

    /** The alternative-mode original job and its marker on the reference; inside the caller's transaction. */
    private function enqueueAlternative(Connection $connection, string $source, string $localId, IssuedInvoice $invoice, string $documentId, string $subjectKey): void
    {
        $this->enqueueRound($connection, ['connection_id' => $connection->id(), 'document_id' => $documentId, 'invoice' => $invoice->toArray(), 'peppol' => true, 'alternative' => true,
            'subject_key' => $subjectKey, 'commerce_source' => $source, 'order_id' => $localId, 'queued_at' => Timestamp::format($this->clock->now())], 0, 1);
        $this->references->update($connection, $source, $localId, ['alternative_original' => 'queued']);
    }

    /**
     * efaktura.sk cancelled the invoice with its order (storno, A.10): K44 `lifecycle: cancelled` at efaktura.sk's
     * time, the watched deadlines closed as void and the reference's claim `void` settled, in one commit. Run again, it
     * changes nothing.
     */
    public function cancelled(Connection $connection, string $source, string $localId, string $invoiceId, ?string $at): void
    {
        DB::connection()->transaction(function () use ($connection, $source, $localId, $invoiceId, $at): void {
            self::lock($connection->id(), $invoiceId);
            $document = $this->queries->findByExternal(aFinaEfakturaServiceProvider::PROVIDER, $connection->id(), $connection->environment(), $invoiceId);
            $time = ProviderTime::parse($at) ?? $this->clock->now();

            if ($document !== null && $document->status(DocumentStatus::LIFECYCLE) !== DocumentStatus::CANCELLED) {
                $this->registry->transition($document->id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, $time, 'order_cancelled', aFinaEfakturaServiceProvider::PROVIDER));
            }

            foreach ([HoldDeadlines::STATUS_BY, HoldDeadlines::REPORT_BY] as $kind) {
                $this->holds->close($connection, $source, $localId, $kind, HoldDeadlines::VOID);
            }

            $this->references->update($connection, $source, $localId, ['void' => ['state' => OrderReferences::VOID_DONE, 'at' => $time->format(DATE_ATOM)]]);
        });
    }

    /** Whether K44 holds the document. */
    public function has(string $documentId): bool
    {
        return $this->queries->find($documentId) !== null;
    }

    /** After efaktura.sk accepted the send: `submission: pending` and the job that confirms it and fetches the UBL. */
    public function submitted(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, string $documentId): void
    {
        DB::connection()->transaction(function () use ($connection, $order, $invoice, $documentId): void {
            $document = $this->queries->find($documentId);

            if ($document !== null && $document->status(DocumentStatus::SUBMISSION) === null) {
                $this->registry->transition($documentId, new StatusReport(DocumentStatus::SUBMISSION, DocumentStatus::PENDING, $this->clock->now(), null, aFinaEfakturaServiceProvider::PROVIDER));
            }

            $this->references->attach($connection, $order, $invoice, ['sent' => true, 'sending' => null]);
            $this->enqueue($connection, $order, $invoice, $documentId, true);

            // The status alert counts from the send, not the issue: an invoice held before its send has its own review.
            $hours = max(0, (int) $this->settings->get($connection, 'peppol.status_alert_hours', 4));
            $due = $this->clock->now()->modify('+' . $hours . ' hours');
            $this->holds->track($connection, $order, HoldDeadlines::STATUS_BY, $due->setTimezone($this->settings->timeZone($connection))->format('Y-m-d'), $due, $documentId,
                $invoice->id);

            // Watched from now on: webhooks and the poller read the send's state (EF06).
            $now = $this->clock->now();
            $this->sent?->track($connection, $invoice->id, $documentId, $order->source, $order->localId, BuyerPayload::subjectKey($order), $now,
                SentDocuments::nextPoll($now, $now, (int) $this->settings->get($connection, 'poll.minutes', 5)) ?? $now);
        });

        // A refund parked on the unsettled send (CreditNoteIssuer::channel) decides its credit note's channel now.
        self::wakeOriginal($connection->id(), $invoice->id);
    }

    /**
     * Applies a Peppol send state read from efaktura.sk to the invoice's K44 document, under the invoice's lock:
     *
     * - `SENT` (the AS4 receipt): `submission: accepted` at the state's time, and `$ubl` (the archived UBL, read
     *   before) as the original when the document has none: both commit together;
     * - `ERROR` for a buyer outside Peppol: the same document, `delivery: failed` and the discovery check
     *   (notRegistered());
     * - another `ERROR`: `submission: failed` and the review PEPPOL_SEND_FAILED;
     * - anything else changes nothing. A send K44 holds as accepted is never failed afterwards.
     *
     * The original subject is woken after any change, so payments waiting for the send move on. A final state read by
     * another job than `efaktura.inbound` (the original job) queues that job for the invoice in the same transaction:
     * the facts waiting for the send (a failed delivery) and the evidence are not left behind once the watch ends.
     *
     * @param bool $byInbound the caller is `efaktura.inbound` itself
     *
     * @return array{state: string, review: ?ReviewRequired, changed: bool}
     * @throws ReviewRequired DOCUMENT_CHANGED_AFTER_ISSUE when `$ubl` differs from the original already kept
     */
    public function applyStatus(Connection $connection, string $documentId, IssuedInvoice $invoice, string $subjectKey, PeppolStatus $status, ?Download $ubl = null,
        bool $byInbound = false): array
    {
        $result = DB::connection()->transaction(function () use ($connection, $documentId, $invoice, $subjectKey, $status, $ubl, $byInbound): array {
            self::lock($connection->id(), $invoice->id);
            $result = $this->applyLocked($connection, $documentId, $invoice, $subjectKey, $status, $ubl);

            if ($result['state'] !== self::SEND_MISSING) {
                $final = $result['state'] !== self::SEND_PENDING;
                $this->sent?->noteState($connection, $invoice->id, $status->state, $final, $this->clock->now());

                if ($final && !$byInbound && $this->sent?->find($connection->id(), $invoice->id) !== null) {
                    $this->inbound?->document($connection, $invoice->id);
                }
            }

            return $result;
        });

        if ($result['changed']) {
            self::wakeOriginal($connection->id(), $invoice->id);
        }

        return $result;
    }

    /** @return array{state: string, review: ?ReviewRequired, changed: bool} */
    private function applyLocked(Connection $connection, string $documentId, IssuedInvoice $invoice, string $subjectKey, PeppolStatus $status, ?Download $ubl): array
    {
        $document = $this->queries->find($documentId);

        if ($document === null) {
            return ['state' => self::SEND_MISSING, 'review' => null, 'changed' => false];
        }

        $submission = $document->status(DocumentStatus::SUBMISSION);

        if ($status->sent() || $submission === DocumentStatus::ACCEPTED) {
            $changed = false;

            if ($status->sent() && $submission !== DocumentStatus::ACCEPTED) {
                $this->registry->transition($documentId, new StatusReport(DocumentStatus::SUBMISSION, DocumentStatus::ACCEPTED, $this->statusTime($status, $document), null, aFinaEfakturaServiceProvider::PROVIDER));
                $changed = true;
            }

            if ($ubl !== null && !self::hasOriginal($document)) {
                $this->store($documentId, $ubl, DocumentFile::ORIGINAL, $invoice, $subjectKey, OriginalFetchJob::profile($ubl->bytes));
                $changed = true;
            }

            return ['state' => self::SEND_ACCEPTED, 'review' => null, 'changed' => $changed];
        }

        if ($status->notRegistered()) {
            return ['state' => self::SEND_NOT_REGISTERED, 'review' => $this->notRegistered($connection, $documentId, $invoice, $subjectKey, [], $this->statusTime($status, $document)),
                'changed' => true];
        }

        if ($status->failed()) {
            $this->registry->transition($documentId, new StatusReport(DocumentStatus::SUBMISSION, DocumentStatus::FAILED, $this->statusTime($status, $document), 'peppol_error', aFinaEfakturaServiceProvider::PROVIDER));

            return ['state' => self::SEND_FAILED, 'changed' => $submission !== DocumentStatus::FAILED, 'review' => new ReviewRequired(ReviewRequired::PEPPOL_SEND_FAILED,
                "efaktura.sk could not send invoice {$invoice->label()} through Peppol; nothing was sent again.", $subjectKey,
                ['invoice_id' => $invoice->id, 'document_id' => $documentId])];
        }

        return ['state' => self::SEND_PENDING, 'review' => null, 'changed' => false];
    }

    /** The archived UBL, or null while efaktura.sk serves only a preview (or, when $quiet, cannot serve it). */
    public function archive(Connection $connection, IssuedInvoice $invoice, bool $quiet = false): ?Download
    {
        try {
            $ubl = $this->transport->ubl($connection, $invoice->id);
        } catch (EfakturaException $e) {
            if ($quiet) {
                return null;
            }

            throw $e;
        }

        return $ubl->isArchive() ? $ubl : null;
    }

    /** The PDF as the visual rendering, once; it gates nothing, so a failure is left alone. */
    public function keepVisual(Connection $connection, string $documentId, IssuedInvoice $invoice, string $subjectKey): void
    {
        $document = $this->queries->find($documentId);

        if ($document === null || array_filter($document->files, static fn (DocumentFile $f) => $f->role === DocumentFile::VISUAL) !== []) {
            return;
        }

        try {
            $this->store($documentId, $this->transport->pdf($connection, $invoice->id), DocumentFile::VISUAL, $invoice, $subjectKey);
        } catch (EfakturaException) {
            // The rendering is a convenience; the original is kept.
        }
    }

    /**
     * The state's own time, never before the submission state K44 holds (that one was reported by this site's clock:
     * a skewed provider clock must not make the confirmation a late report). A state without a time is reported now
     * (a status time, never a legal date).
     */
    /**
     * Whether the document holds a state of `$dimension` reported at a later provider time than `$at`: a report of
     * `$at` would be older news, and changes nothing.
     */
    public static function stale(LegalDocument $document, string $dimension, \DateTimeInterface|string $at): bool
    {
        $held = $document->status($dimension) === null ? null : Timestamp::parse((string) ($document->statusTimes[$dimension] ?? ''));
        $at = is_string($at) ? (ProviderTime::parse($at) ?? Timestamp::parse($at)) : \DateTimeImmutable::createFromInterface($at);

        return $held !== null && $at !== null && $held > $at;
    }

    public function statusTime(PeppolStatus $status, ?LegalDocument $document = null): \DateTimeImmutable
    {
        $at = $status->at === null ? null : ProviderTime::parse($status->at);
        $at ??= $this->clock->now();
        $held = Timestamp::parse((string) ($document?->statusTimes[DocumentStatus::SUBMISSION] ?? ''));

        return $held !== null && $held > $at ? $held : $at;
    }

    /**
     * The buyer is not on Peppol after all (A.19): the same document stays, `delivery: failed`, the discovery check
     * `not_registered`; no second invoice, no second send. Both are recorded at `$at`, the provider's time (now only
     * for efaktura.sk's own answer to the send), and neither when the document holds a newer delivery state (stale()).
     * Answers the review to raise.
     *
     * @param list<array<string, string>> $wakeOn more subjects the parked delivery wakes on
     */
    public function notRegistered(Connection $connection, string $documentId, IssuedInvoice $invoice, string $subjectKey, array $wakeOn = [], ?\DateTimeImmutable $at = null): ReviewRequired
    {
        $participant = $this->participant($documentId);
        $at ??= $this->clock->now();

        DB::connection()->transaction(function () use ($connection, $documentId, $participant, $at): void {
            $document = $this->queries->find($documentId);

            if ($document === null) {
                return;
            }

            // The refusal itself, whatever K44 holds (a failure recorded by hand, a later state): never sent again.
            $order = self::orderLink($document);

            if ($order !== null && ($this->references->metadataFor($connection, $order->source, $order->id)['send_refused']['document_id'] ?? null) !== $documentId) {
                $this->references->update($connection, $order->source, $order->id, ['send_refused' => ['document_id' => $documentId, 'at' => Timestamp::format($at),
                    'reason' => self::REASON_NOT_REGISTERED]]);
            }

            if (self::stale($document, DocumentStatus::DELIVERY, $at)) {
                return;
            }

            if ($document->status(DocumentStatus::DELIVERY) !== DocumentStatus::FAILED) {
                $this->registry->transition($documentId, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::FAILED, $at, self::REASON_NOT_REGISTERED, aFinaEfakturaServiceProvider::PROVIDER));
            }

            if ($participant !== null) {
                $this->registry->amend($documentId, checks: [RecipientCheck::discovery('not_registered', aFinaEfakturaServiceProvider::PROVIDER, $at, $participant)]);
            }
        });
        self::wakeOriginal($connection->id(), $invoice->id);

        return $this->noRecipient($connection, $documentId, $invoice, $subjectKey, $participant, $wakeOn);
    }

    /** The order a K44 document was recorded for. */
    private static function orderLink(LegalDocument $document): ?DocumentLink
    {
        foreach ($document->links as $link) {
            if ($link instanceof DocumentLink && $link->type === DocumentLink::ORDER) {
                return $link;
            }
        }

        return null;
    }

    /** The Peppol participant the K44 document names as its recipient, or null. */
    public function participant(string $documentId): ?string
    {
        $recipient = $this->queries->find($documentId)?->recipient;

        return $recipient?->peppolScheme !== null && $recipient->peppolId !== null ? $recipient->peppolScheme . ':' . $recipient->peppolId : null;
    }

    /** The review of an issued invoice whose buyer is not in Peppol, parked on the original and `$wakeOn`; no side effect. */
    private function noRecipient(Connection $connection, string $documentId, IssuedInvoice $invoice, string $subjectKey, ?string $participant, array $wakeOn = []): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::PEPPOL_NO_RECIPIENT, "efaktura.sk could not deliver invoice {$invoice->label()} through Peppol: the buyer is not registered. The invoice stays issued; nothing was issued or sent again.",
            $subjectKey, ['invoice_id' => $invoice->id, 'document_id' => $documentId, 'peppol_id' => $participant, 'actions' => NoRecipientActions::AFTER_ISSUE], true,
            [...$wakeOn, self::originalSubject($connection->id(), $invoice->id)]);
    }

    /**
     * Whether efaktura.sk refused the document's Peppol send for a buyer outside Peppol: the order reference's
     * `send_refused` marker written by notRegistered(), or (refusals recorded before the marker) the K44 failure with
     * that reason from efaktura.sk. That send is not tried again. A `delivery: failed` recorded by hand does not count.
     */
    public function sendRefused(Connection $connection, string $documentId): bool
    {
        $document = $this->queries->find($documentId);
        $order = $document === null ? null : self::orderLink($document);

        if ($order !== null && ($this->references->metadataFor($connection, $order->source, $order->id)['send_refused']['document_id'] ?? null) === $documentId) {
            return true;
        }

        foreach ($this->queries->history($documentId, DocumentStatus::DELIVERY) as $report) {
            if ($report->status === DocumentStatus::FAILED && $report->reason === self::REASON_NOT_REGISTERED && $report->source === aFinaEfakturaServiceProvider::PROVIDER) {
                return true;
            }
        }

        return false;
    }

    /**
     * The invoice's K44 document must exist before its send or a payment: a stored reference to a document that is
     * gone fails closed with the parking review LEGAL_DOCUMENT_MISSING, woken by the order or the original.
     *
     * @throws ReviewRequired LEGAL_DOCUMENT_MISSING
     */
    public function requireDocument(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, string $documentId): void
    {
        if ($this->queries->find($documentId) === null) {
            throw self::missing($connection, $order, $invoice, $documentId);
        }
    }

    private static function missing(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, string $documentId): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::LEGAL_DOCUMENT_MISSING, "aFina no longer finds the legal document {$documentId} of efaktura.sk invoice {$invoice->label()};"
            . ' nothing is sent and no payment is posted until it is back.', BuyerPayload::subjectKey($order),
            ['order_id' => $order->localId, 'invoice_id' => $invoice->id, 'document_id' => $documentId], true,
            [['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId], self::originalSubject($connection->id(), $invoice->id)]);
    }

    /**
     * Payments wait until the invoice is final (spec §12.1, decision 8): for a Peppol invoice the send confirmed
     * (`submission: accepted`), then the legal original kept or given up; for an invoice without Peppol its original
     * kept or given up. A Peppol send that failed, or one the job gave up on unconfirmed, never lets a payment through.
     *
     * @throws WaitingFor AWAITING_SENT, AWAITING_ORIGINAL
     * @throws ReviewRequired ORIGINAL_MISSING, PEPPOL_SEND_FAILED (parked: a later confirmation wakes it)
     */
    public function gate(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, string $documentId, bool $peppol): void
    {
        $document = $this->queries->find($documentId);
        $givenUp = ($this->references->metadata($connection, $order)['original'] ?? null) === OrderReferences::GIVEN_UP;
        $wakeOn = [self::originalSubject($connection->id(), $invoice->id)];
        $subjectKey = BuyerPayload::subjectKey($order);

        if ($document === null) {
            throw self::missing($connection, $order, $invoice, $documentId); // never a pass
        }

        // Delivered on the alternative path: never confirmed SENT, so never posted (owner decision 8).
        if (($this->references->metadata($connection, $order)['delivery_path'] ?? null) === HoldDeadlines::ALTERNATIVE) {
            throw new ReviewRequired(ReviewRequired::PAYMENT_WITHOUT_SENT, "Invoice {$invoice->label()} was delivered on the alternative path, so efaktura.sk never confirms a Peppol send;"
                . " the payment of order {$order->localId} is not posted automatically.", $subjectKey, ['invoice_id' => $invoice->id, 'document_id' => $documentId, 'order_id' => $order->localId]);
        }

        if ($peppol && $document->status(DocumentStatus::SUBMISSION) !== DocumentStatus::ACCEPTED) {
            if ($document->status(DocumentStatus::DELIVERY) === DocumentStatus::FAILED) {
                $recipient = $document->recipient;

                // Recorded by the send or the job already; the gate only reports it.
                throw $this->noRecipient($connection, $documentId, $invoice, $subjectKey,
                    $recipient?->peppolScheme !== null && $recipient->peppolId !== null ? $recipient->peppolScheme . ':' . $recipient->peppolId : null);
            }

            if ($document->status(DocumentStatus::SUBMISSION) === DocumentStatus::FAILED) {
                throw new ReviewRequired(ReviewRequired::PEPPOL_SEND_FAILED, "The Peppol send of invoice {$invoice->label()} failed; the payment of order {$order->localId} is not posted until it is sent.",
                    $subjectKey, ['invoice_id' => $invoice->id, 'document_id' => $documentId], true, $wakeOn);
            }

            if ($givenUp) {
                throw new ReviewRequired(ReviewRequired::ORIGINAL_MISSING, "efaktura.sk never confirmed the Peppol send of invoice {$invoice->label()}; the payment of order {$order->localId} is not posted.",
                    $subjectKey, ['invoice_id' => $invoice->id, 'document_id' => $documentId, 'code' => 'AWAITING_SENT'], true, $wakeOn);
            }

            throw new WaitingFor(WaitingFor::AWAITING_SENT, "The Peppol send of invoice {$invoice->label()} is not confirmed yet; the payment of order {$order->localId} is posted once it is.", $wakeOn);
        }

        if (!self::hasOriginal($document) && !$givenUp) {
            throw new WaitingFor(WaitingFor::AWAITING_ORIGINAL, "The legal original of invoice {$invoice->label()} is not kept yet; the payment of order {$order->localId} is posted once it is.", $wakeOn);
        }
    }

    /** Links a payment (the Finance payment uuid or the provider's reference) to the document. */
    public function linkPayment(string $documentId, string $paymentId): void
    {
        $this->registry->amend($documentId, links: [DocumentLink::payment($paymentId)]);
    }

    /** Leaves the confirmation and the original to the job `efaktura.original`, once per connection and invoice. */
    public function enqueue(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, string $documentId, bool $peppol): void
    {
        $this->enqueueRound($connection, ['connection_id' => $connection->id(), 'document_id' => $documentId, 'invoice' => $invoice->toArray(), 'peppol' => $peppol,
            'subject_key' => BuyerPayload::subjectKey($order), 'commerce_source' => $order->source, 'order_id' => $order->localId,
            'queued_at' => Timestamp::format($this->clock->now())], 0, self::JOB_DELAY_SECONDS);
    }

    /**
     * The job's next round once the kernel's attempts (at most 100) are used up inside `original.max_wait_hours`: the
     * same payload and `queued_at`, so the window is unchanged and only time ends it.
     *
     * @param array<string, mixed> $payload
     */
    public function enqueueRound(Connection $connection, array $payload, int $round, int $delaySeconds): void
    {
        $invoiceId = (string) ($payload['invoice']['id'] ?? '');
        $this->jobs->enqueue(new JobRequest(
            self::JOB,
            1,
            $round === 0 ? $payload : ['round' => $round] + $payload,
            new ExecutionContext(aFinaEfakturaServiceProvider::SOURCE, $connection->id(), $connection->environment()),
            // The alternative mode has its own key: a queued or finished Peppol-mode job must not swallow it.
            'original:' . $connection->id() . ':' . rawurlencode($invoiceId) . (($payload['alternative'] ?? false) === true ? ':alternative' : '') . ($round === 0 ? '' : ':r' . $round),
            Carbon::instance($this->clock->now())->addSeconds(max(1, $delaySeconds))->toIso8601String(),
            new RetryPolicy(self::JOB_ATTEMPTS, self::JOB_DELAY_SECONDS, self::JOB_MAX_DELAY_SECONDS),
        ));
    }

    /**
     * Stores the bytes and attaches them; a document that holds another original raises a review instead.
     *
     * @param string|null $profile the UBL's CustomizationID
     */
    public function store(string $documentId, Download $file, string $role, IssuedInvoice $invoice, string $subjectKey, ?string $profile = null): void
    {
        $xml = str_contains($file->contentType, 'xml');
        $name = preg_replace('~[^A-Za-z0-9._-]+~', '-', $invoice->label() !== '' ? $invoice->label() : $invoice->id) . ($xml ? '.xml' : '.pdf');
        $stored = $this->files->put($file->bytes, $role, $xml ? 'application/xml' : 'application/pdf', $name, $profile);

        try {
            $this->registry->attach($documentId, $stored);
        } catch (DocumentConflictException) {
            throw new ReviewRequired(ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE, "The original of efaktura.sk invoice {$invoice->label()} differs from the one already kept; nothing was replaced.",
                $subjectKey, ['invoice_id' => $invoice->id, 'document_id' => $documentId]);
        }
    }

    public static function hasOriginal(LegalDocument $document): bool
    {
        foreach ($document->files as $file) {
            if ($file->role === DocumentFile::ORIGINAL) {
                return true;
            }
        }

        return false;
    }

    private function change(Connection $connection, OrderSnapshot $order, IssuedInvoice $invoice, bool $peppol, DocumentRecipient $recipient, ?RecipientCheck $check, ?\DateTimeImmutable $paidAt): DocumentChange
    {
        $zone = $this->settings->timeZone($connection);
        // Legal dates come from efaktura.sk only, never today's date or one for the other.
        $missing = array_keys(array_filter(['issue_date' => $invoice->issueDate === null, 'delivery_date' => $invoice->deliveryDate === null]));

        if ($missing !== []) {
            throw ReviewRequired::invoiceDateUnknown(BuyerPayload::subjectKey($order), ['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId],
                $invoice->id, $invoice->label(), $missing);
        }

        $issue = (string) $invoice->issueDate;
        $supply = (string) $invoice->deliveryDate;
        $deadlines = [new DocumentDeadline(DocumentDeadline::ISSUE_BY, self::plusDays($supply, max(0, (int) $this->settings->get($connection, 'deadlines.issue_days', 15))),
            $zone->getName(), self::BASIS_ISSUE, [DocumentStatus::LIFECYCLE => [DocumentStatus::ISSUED]])];
        $reportDays = $this->settings->get($connection, 'deadlines.report_days');

        if ($peppol && is_numeric($reportDays) && (int) $reportDays >= 0) {
            $deadlines[] = new DocumentDeadline(DocumentDeadline::REPORT_BY, self::plusDays($issue, (int) $reportDays), $zone->getName(), self::BASIS_REPORT,
                [DocumentStatus::REPORTING => [DocumentStatus::REPORTED]]);
        }

        $issuedAt = $invoice->createdAt !== null && strtotime($invoice->createdAt) !== false ? Timestamp::format(new \DateTimeImmutable($invoice->createdAt)) : null;

        return new DocumentChange(
            provider: aFinaEfakturaServiceProvider::PROVIDER,
            environment: $connection->environment(),
            kind: LegalDocument::INVOICE,
            externalId: $invoice->id,
            connectionId: $connection->id(),
            issuerId: self::issuer($connection),
            jurisdiction: SellerFacts::of($connection)->country ?? 'SK',
            series: mb_substr($invoice->prefix, 0, 64),
            number: $invoice->number !== '' ? $invoice->number : null,
            format: $peppol ? LegalDocument::PEPPOL_BIS3 : LegalDocument::PDF,
            dates: new DocumentDates($zone->getName(), $issue, $supply, null, $paidAt?->setTimezone($zone)->format('Y-m-d')),
            totals: $this->totals($invoice, $issue),
            recipient: $recipient,
            links: [DocumentLink::order($order->source, $order->localId, OrderReader::TYPE)],
            identifiers: $invoice->variableSymbol !== null ? ['payment_reference' => mb_substr($invoice->variableSymbol, 0, 191)] : [],
            deadlines: $deadlines,
            checks: $check === null ? [] : [$check],
            lifecycle: DocumentStatus::ISSUED,
            issuedAt: $issuedAt,
        );
    }

    /** The seller's DIČ (setting `seller_dic`, else the organisation's), else the organisation id. */
    public static function issuer(Connection $connection): string
    {
        $dic = SellerFacts::of($connection)->dic ?? OrganizationSnapshots::dic(OrganizationSnapshots::stored($connection));
        $issuer = $dic ?? 'efaktura:' . (string) ($connection->config()['organization_id'] ?? $connection->accountKey());

        return strlen($issuer) <= 64 ? $issuer : 'efaktura:h-' . substr(hash('sha256', $issuer), 0, 32);
    }

    private function totals(IssuedInvoice $invoice, string $issue): ?DocumentTotals
    {
        if ($invoice->totalMinor === null || $invoice->totalMinor < 0) {
            return null;
        }

        $parts = $invoice->baseMinor !== null && $invoice->vatMinor !== null && $invoice->baseMinor + $invoice->vatMinor === $invoice->totalMinor;
        $rate = $invoice->currency !== 'EUR' && $invoice->exchangeRate !== null && is_numeric($invoice->exchangeRate)
            ? ['rate' => $invoice->exchangeRate, 'source' => 'efaktura_invoice', 'date' => $issue] : null;

        return new DocumentTotals(
            new Money($invoice->totalMinor, $invoice->currency),
            $parts ? new Money((int) $invoice->baseMinor, $invoice->currency) : null,
            $parts ? new Money((int) $invoice->vatMinor, $invoice->currency) : null,
            exchangeRate: $rate,
        );
    }

    private static function plusDays(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date))->modify('+' . $days . ' days')->format('Y-m-d');
    }

    private static function changed(OrderSnapshot $order, IssuedInvoice $invoice, DocumentConflictException $e): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE, "K44 already holds efaktura.sk invoice {$invoice->label()} with other content; nothing was changed.",
            BuyerPayload::subjectKey($order), ['invoice_id' => $invoice->id, 'fields' => array_values(array_filter(array_map('strval', $e->fields ?? []), static fn ($f) => preg_match('~^[a-z][A-Za-z0-9_.]{0,63}$~', $f) === 1))]);
    }
}
