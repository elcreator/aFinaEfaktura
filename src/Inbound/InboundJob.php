<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\DocumentConflictException;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentFiles;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\MergesPendingPayload;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Documents\DocumentRecorder;
use Elcreator\aFinaEfaktura\Exceptions\ConnectionInactive;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\RateLimited;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Http\Download;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Peppol\PeppolStatus;
use Elcreator\aFinaEfaktura\Peppol\Transport;
use Elcreator\aFinaEfaktura\Quota\ConnectionFlags;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * The job `efaktura.inbound` (spec §16): what webhooks and the poller found out, brought into K44. Queued with ids
 * only; it decides from efaktura.sk now and from the facts recorded, so a repeat, a late or a reordered event is
 * harmless, and an event that comes while it runs makes the kernel run it once more afterwards.
 *
 * Kind `doc` (one invoice, deduplicated as `doc:<invoice id>`):
 * - reads the Peppol send state while K44 holds no final one (DocumentRecorder::applyStatus(): `SENT` →
 *   `submission: accepted`, `ERROR` → failed or a buyer outside Peppol), with the archived UBL as the original when
 *   the send is confirmed and none is kept (also when `efaktura.original` gave up before a late `SENT`; while
 *   efaktura.sk still serves a preview then, that job is queued again);
 * - applies the recorded facts in the order of the provider's times: `delivered` (the buyer's access point received
 *   it; the only source is the webhook) with the Peppol message and transaction ids, a failed delivery, and the
 *   tax authority's report state (`REPORT_REJECTED` on a rejection). A fact older than the state its dimension holds
 *   changes nothing (no identifiers, no recipient check, no review) and is marked applied as `stale`;
 * - keeps the delivery evidence (A.16) after `SENT` and after the delivery ended, as K44 holds them once the facts
 *   were applied (a stale or conflicting delivery ends nothing). A stage counts as done only once
 *   its file is stored; a 404, an empty answer or a failure sets `evidence_next_at` with backoff
 *   (EVIDENCE_FIRST_SECONDS doubling up to EVIDENCE_MAX_SECONDS), where the poller queues the read again (payload
 *   `evidence`), until `evidence.max_wait_hours` after the first try; then the stage is recorded as given up
 *   (`sent_none`, `delivered_none`);
 * - all K44 writes, the facts marked applied and the reviews they raise commit together under the invoice's named
 *   lock (a failed review leaves the facts to be applied again), no call to efaktura.sk inside the transaction.
 *
 * Kind `org`: the latest participant fact sets the connection's participant flags, then the connection is checked
 * again (its organisation snapshot and health).
 */
final class InboundJob implements JobHandlerInterface, MergesPendingPayload
{
    public const TYPE = 'efaktura.inbound';
    public const KIND_DOCUMENT = 'doc';
    public const KIND_ORGANIZATION = 'org';
    public const ATTEMPTS = 8;
    public const EVIDENCE_FIRST_SECONDS = 300;
    public const EVIDENCE_MAX_SECONDS = 21600;

    /**
     * @param (\Closure(Connection): void)|null $check runs the connection's check and records it (ConnectionManager::test)
     */
    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly DocumentQueries $queries,
        private readonly DocumentRegistry $registry,
        private readonly DocumentFiles $files,
        private readonly DocumentRecorder $recorder,
        private readonly OrderReferences $references,
        private readonly Transport $transport,
        private readonly SentDocuments $sent,
        private readonly InboundFacts $facts,
        private readonly ReviewQueue $reviews,
        private readonly ConnectionFlags $flags,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly ?\Closure $check = null,
    ) {
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $p = $request->payload;

        if (!(bool) $this->settings->get(null, 'enabled', true)) {
            return JobOutcome::succeeded(['skipped' => 'disabled']);
        }

        try {
            $connection = $this->connections->get((string) ($p['connection_id'] ?? $request->context->connectionId));
        } catch (ConnectionException) {
            return JobOutcome::permanent('The efaktura.sk connection is gone.');
        }

        if (!in_array($connection->status(), ['active', 'degraded'], true)) {
            return JobOutcome::retry("The efaktura.sk connection is {$connection->status()}; what came in is applied once it is usable.", 3600);
        }

        if (($p['kind'] ?? self::KIND_DOCUMENT) === self::KIND_ORGANIZATION) {
            return JobOutcome::succeeded($this->organization($connection));
        }

        $invoiceId = (string) ($p['invoice_id'] ?? '');
        $document = $invoiceId === '' ? null : $this->queries->findByExternal(aFinaEfakturaServiceProvider::PROVIDER, $connection->id(), $connection->environment(), $invoiceId);

        if ($document === null) {
            return JobOutcome::succeeded(['invoice_id' => $invoiceId, 'skipped' => 'unknown_document']);
        }

        try {
            return JobOutcome::succeeded($this->document($connection, $document, $invoiceId, ($p['evidence'] ?? false) === true));
        } catch (RateLimited $e) {
            return JobOutcome::retry($e->getMessage(), max(1, $e->retryAfterSeconds));
        } catch (ConnectionInactive $e) {
            return JobOutcome::retry($e->getMessage(), 3600);
        } catch (ReviewRequired $e) {
            $this->reviews->settle($e, $connection);

            return JobOutcome::succeeded(['invoice_id' => $invoiceId, 'review' => $e->errorCode]);
        } catch (EfakturaException $e) {
            return $e->retryable() ? JobOutcome::retry($e->getMessage()) : JobOutcome::permanent($e->getMessage(), (string) $e->remedy());
        }
    }

    /** @return array<string, mixed> the receipt */
    private function document(Connection $connection, LegalDocument $document, string $invoiceId, bool $evidenceDue): array
    {
        $order = $document->linksOf(DocumentLink::ORDER)[0] ?? null;
        $source = $order?->source ?? '';
        $localId = $order?->id ?? '';
        $subjectKey = $localId !== '' ? BuyerPayload::subjectKeyFor($source, $localId) : ReviewQueue::subject('document:' . $document->id);
        $metadata = $localId !== '' ? $this->references->metadataFor($connection, $source, $localId) : [];
        $invoice = IssuedInvoice::fromArray((array) ($metadata['invoice'] ?? []));

        if ($invoice->id !== $invoiceId) {
            $invoice = IssuedInvoice::fromArray(['id' => $invoiceId, 'number' => (string) $document->number, 'prefix' => $document->series,
                'currency' => $document->totals?->total->currency ?? '']);
        }

        $peppol = $document->format === LegalDocument::PEPPOL_BIS3;
        $row = $this->sent->find($connection->id(), $invoiceId);
        $now = $this->clock->now();

        if ($row === null && $peppol) {
            // Sent before this version watched sends: from now on it is.
            $this->sent->track($connection, $invoiceId, $document->id, $source, $localId, $subjectKey, $now, $now);
            $row = $this->sent->find($connection->id(), $invoiceId);
        }

        // Reads first, outside any transaction.
        $submission = $document->status(DocumentStatus::SUBMISSION);
        $settled = in_array($submission, [DocumentStatus::ACCEPTED, DocumentStatus::FAILED], true) || $document->status(DocumentStatus::DELIVERY) === DocumentStatus::FAILED;
        $status = $peppol && !$settled ? $this->transport->status($connection, $invoiceId) : null;
        $accepted = $submission === DocumentStatus::ACCEPTED || ($status?->sent() ?? false);
        $ubl = $accepted && $peppol && !DocumentRecorder::hasOriginal($document) ? $this->recorder->archive($connection, $invoice, true) : null;
        $receipt = ['invoice_id' => $invoiceId];
        $reviews = [];

        DB::connection()->transaction(function () use ($connection, $document, $invoice, $invoiceId, $subjectKey, $status, $ubl, $row, &$receipt, &$reviews): void {
            DocumentRecorder::lock($connection->id(), $invoiceId);

            if ($status !== null) {
                $applied = $this->recorder->applyStatus($connection, $document->id, $invoice, $subjectKey, $status, $ubl, true);
                $receipt['send'] = $applied['state'];

                if ($applied['review'] !== null) {
                    $reviews[] = $applied['review'];
                }
            } elseif ($ubl !== null) {
                $this->recorder->applyStatus($connection, $document->id, $invoice, $subjectKey, new PeppolStatus(PeppolStatus::SENT), $ubl, true);
            }

            $applied = [];

            $stale = [];

            foreach ($this->facts->pending($connection->id(), $invoiceId) as $fact) {
                $current = $this->queries->find($document->id);

                // Older news than the state held: applied as stale, without effect (the kernel would keep it late).
                if ($current !== null && self::dimension($fact) !== null && DocumentRecorder::stale($current, (string) self::dimension($fact), (string) $fact->occurred_at)) {
                    $stale[] = (int) $fact->id;
                    $receipt['facts'][] = $fact->kind . ':' . $fact->status . ':stale';

                    continue;
                }

                [$review, $done] = $this->apply($connection, $document->id, $invoice, $subjectKey, $fact);

                if (!$done) {
                    continue;
                }

                $applied[] = (int) $fact->id;
                $receipt['facts'][] = $fact->kind . ':' . $fact->status;

                if ($review !== null) {
                    $reviews[] = $review;
                }
            }

            $this->facts->applied($applied);
            $this->facts->applied($stale, InboundFacts::OUTCOME_STALE);

            if ($row !== null) {
                $this->remember($connection->id(), $invoiceId, $this->queries->find($document->id) ?? $document, $status, []);
            }

            // In the same transaction: a review that cannot be stored undoes the facts' application, and the retry
            // raises it again.
            foreach ($reviews as $review) {
                $this->reviews->settle($review, $connection);
                $receipt['reviews'][] = $review->errorCode;
            }
        });

        $current = $this->queries->find($document->id) ?? $document;

        // The evidence stage follows what K44 holds now, after the facts were applied: a stale or conflicting delivery
        // ends no delivery, so it asks for no delivered-stage evidence. Read outside any transaction.
        $sentOk = $peppol && $current->status(DocumentStatus::SUBMISSION) === DocumentStatus::ACCEPTED;
        $deliveryEnded = in_array($current->status(DocumentStatus::DELIVERY), [DocumentStatus::DELIVERED, DocumentStatus::FAILED], true);
        [$want, $evidence, $evidenceRow] = $this->evidence($connection, $invoiceId, $this->sent->find($connection->id(), $invoiceId), $sentOk, $deliveryEnded, $evidenceDue, $now);

        if ($evidenceRow !== []) {
            DB::connection()->transaction(function () use ($connection, $document, $invoice, $invoiceId, $want, $evidence, $evidenceRow): void {
                DocumentRecorder::lock($connection->id(), $invoiceId);

                if ($want !== null && $evidence !== null) {
                    $this->keepEvidence($document->id, $invoice, $evidence);
                }

                $this->rememberEvidence($connection->id(), $invoiceId, $evidenceRow);
            });
            $receipt['evidence'] = $evidenceRow['evidence'] ?? 'retry';
        }

        if ($sentOk) {
            $receipt['submission'] = DocumentStatus::ACCEPTED;

            if (DocumentRecorder::hasOriginal($current)) {
                $this->recorder->keepVisual($connection, $document->id, $invoice, $subjectKey);
            } elseif (($metadata['original'] ?? null) === OrderReferences::GIVEN_UP && $localId !== '') {
                // A late confirmation after the original job stopped: it asks for the archive again, in a new window.
                $this->recorder->enqueueRound($connection, ['connection_id' => $connection->id(), 'document_id' => $document->id, 'invoice' => $invoice->toArray(),
                    'peppol' => true, 'subject_key' => $subjectKey, 'commerce_source' => $source, 'order_id' => $localId,
                    'queued_at' => Timestamp::format($this->clock->now())], 0, DocumentRecorder::JOB_DELAY_SECONDS);
                $receipt['original'] = 'queued';
            }
        }

        DocumentRecorder::wakeOriginal($connection->id(), $invoiceId);

        return $receipt;
    }

    /**
     * Writes what the run saw to the invoice's watch row: a settled send is read no more. The poller moves
     * `next_poll_at` without the invoice's lock, so a change it made between is read again (revision check).
     */
    /** @param array<string, mixed> $evidence the evidence columns to write */
    private function remember(string $connectionId, string $invoiceId, LegalDocument $current, ?PeppolStatus $status, array $evidence): void
    {
        $final = in_array($current->status(DocumentStatus::SUBMISSION), [DocumentStatus::ACCEPTED, DocumentStatus::FAILED], true)
            || $current->status(DocumentStatus::DELIVERY) === DocumentStatus::FAILED;

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $row = $this->sent->find($connectionId, $invoiceId);

            if ($row === null || $this->sent->update($row, [
                'state' => $status?->state ?? $row->state,
                'settled_at' => $final ? ($row->settled_at ?? SentDocuments::utc($this->clock->now())) : null,
                'next_poll_at' => $final ? null : $row->next_poll_at,
                'reporting' => $current->status(DocumentStatus::REPORTING) ?? $row->reporting,
            ] + $evidence)) {
                return;
            }
        }
    }

    /**
     * Writes the evidence columns to the invoice's watch row; the file they describe commits with them.
     *
     * @param array<string, mixed> $columns
     */
    private function rememberEvidence(string $connectionId, string $invoiceId, array $columns): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $row = $this->sent->find($connectionId, $invoiceId);

            if ($row === null || $this->sent->update($row, $columns)) {
                return;
            }
        }
    }

    /**
     * The evidence stage this run wants and its read (outside any transaction): after `SENT` the stage `sent`, after
     * the delivery ended `delivered`. After a missing answer it is read again only once its time has come or the
     * poller queued the read (`$due`).
     *
     * @return array{0: ?string, 1: ?array<array-key, mixed>, 2: array<string, mixed>} the stage stored, its evidence,
     *         and the row's evidence columns to write
     */
    private function evidence(Connection $connection, string $invoiceId, ?object $row, bool $sent, bool $deliveryEnded, bool $due, \DateTimeImmutable $now): array
    {
        $stage = $row?->evidence;
        $want = match (true) {
            $row === null || !$sent || !(bool) $this->settings->get($connection, 'evidence.fetch', true) => null,
            $deliveryEnded && !in_array($stage, [SentDocuments::EVIDENCE_DELIVERED, SentDocuments::EVIDENCE_DELIVERED_NONE], true) => SentDocuments::EVIDENCE_DELIVERED,
            $stage === null => SentDocuments::EVIDENCE_SENT,
            default => null,
        };

        if ($want === null) {
            // A retry left over (evidence.fetch switched off, the stage done another way) is dropped.
            return [null, null, $row !== null && $row->evidence_want !== null
                ? ['evidence_want' => null, 'evidence_since' => null, 'evidence_tries' => 0, 'evidence_next_at' => null] : []];
        }

        $same = $row->evidence_want === $want;
        $next = $same ? SentDocuments::time($row->evidence_next_at) : null;

        if (!$due && $next !== null && $next > $now) {
            return [null, null, []];
        }

        try {
            $evidence = $this->transport->evidence($connection, $invoiceId);
        } catch (EfakturaException) {
            $evidence = null;
        }

        if (is_array($evidence) && $evidence !== []) {
            return [$want, $evidence, ['evidence' => $want, 'evidence_want' => null, 'evidence_since' => null, 'evidence_tries' => 0, 'evidence_next_at' => null]];
        }

        $since = ($same ? SentDocuments::time($row->evidence_since) : null) ?? $now;
        $tries = ($same ? (int) $row->evidence_tries : 0) + 1;

        if ($now->getTimestamp() - $since->getTimestamp() >= max(1, (int) $this->settings->get($connection, 'evidence.max_wait_hours', 24)) * 3600) {
            // Given up, and recorded: the stage is not read again.
            return [null, null, ['evidence' => $want === SentDocuments::EVIDENCE_SENT ? SentDocuments::EVIDENCE_SENT_NONE : SentDocuments::EVIDENCE_DELIVERED_NONE,
                'evidence_want' => null, 'evidence_since' => null, 'evidence_tries' => $tries, 'evidence_next_at' => null]];
        }

        $next = $now->modify('+' . min(self::EVIDENCE_MAX_SECONDS, self::EVIDENCE_FIRST_SECONDS * 2 ** min(16, $tries - 1)) . ' seconds');

        return [null, null, ['evidence_want' => $want, 'evidence_since' => SentDocuments::utc($since), 'evidence_tries' => $tries, 'evidence_next_at' => SentDocuments::utc($next)]];
    }

    /** A webhook's hint that joins a queued evidence read keeps the read. */
    public function mergePending(array $older, array $newer): array
    {
        return array_replace($older, $newer) + (($older['evidence'] ?? false) === true ? ['evidence' => true] : []);
    }

    /**
     * Applies one recorded fact to the document.
     *
     * @return array{0: ?ReviewRequired, 1: bool} the review it calls for, and whether it is done with (a failed
     *                                            delivery of a send not confirmed yet waits for the send state)
     */
    private function apply(Connection $connection, string $documentId, IssuedInvoice $invoice, string $subjectKey, object $fact): array
    {
        return match ($fact->kind) {
            InboundFacts::DELIVERY_FAILED => $this->deliveryFailed($connection, $documentId, $invoice, $subjectKey, $fact),
            default => [$this->applyFact($connection, $documentId, $invoice, $subjectKey, $fact), true],
        };
    }

    /**
     * A failed delivery counts on its own only after `submission: accepted`. A send K44 holds as failed, or a delivery
     * already failed, is the same failure the send state recorded (one review, not two).
     *
     * @return array{0: ?ReviewRequired, 1: bool}
     */
    private function deliveryFailed(Connection $connection, string $documentId, IssuedInvoice $invoice, string $subjectKey, object $fact): array
    {
        $document = $this->queries->find($documentId);
        $submission = $document?->status(DocumentStatus::SUBMISSION);

        if ($document === null || $submission === DocumentStatus::FAILED || $document->status(DocumentStatus::DELIVERY) === DocumentStatus::FAILED) {
            return [null, true];
        }

        if ($submission !== DocumentStatus::ACCEPTED) {
            return [null, false];
        }

        if ($fact->status === 'not_registered') {
            return [$this->recorder->notRegistered($connection, $documentId, $invoice, $subjectKey, [], new \DateTimeImmutable((string) $fact->occurred_at)), true];
        }

        $code = $fact->code !== null && preg_match('~^[A-Z][A-Z0-9_]{2,63}$~', (string) $fact->code) === 1 ? (string) $fact->code : null;
        $source = $fact->source === InboundFacts::SOURCE_EVENTS ? 'efaktura_events' : 'efaktura_webhook';
        $this->registry->transition($documentId, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::FAILED, (string) $fact->occurred_at,
            $code !== null ? strtolower($code) : 'peppol_delivery_failed', $source));

        return [new ReviewRequired(ReviewRequired::PEPPOL_DELIVERY_FAILED, "efaktura.sk reports that the Peppol delivery of invoice {$invoice->label()} failed; nothing was sent again.",
            $subjectKey, ['invoice_id' => $invoice->id, 'document_id' => $documentId] + array_filter(['code' => $code])), true];
    }

    /** The K44 dimension a fact reports on. */
    private static function dimension(object $fact): ?string
    {
        return match ($fact->kind) {
            InboundFacts::DELIVERED, InboundFacts::DELIVERY_FAILED => DocumentStatus::DELIVERY,
            InboundFacts::REPORTING => DocumentStatus::REPORTING,
            default => null,
        };
    }

    private function applyFact(Connection $connection, string $documentId, IssuedInvoice $invoice, string $subjectKey, object $fact): ?ReviewRequired
    {
        $at = (string) $fact->occurred_at;
        $source = $fact->source === InboundFacts::SOURCE_EVENTS ? 'efaktura_events' : 'efaktura_webhook';
        $details = ['invoice_id' => $invoice->id, 'document_id' => $documentId];

        if ($fact->kind === InboundFacts::DELIVERED) {
            $ids = array_filter(['peppol_message_id' => $fact->message_id, 'peppol_transaction_id' => $fact->transaction_id], static fn ($v) => is_string($v) && $v !== '');

            try {
                $this->registry->amend($documentId, identifiers: $ids);
            } catch (DocumentConflictException $e) {
                // Another message id for the same invoice: nothing is taken as delivered on its word.
                return new ReviewRequired(ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE, "efaktura.sk reported a delivery of invoice {$invoice->label()} under another Peppol message"
                    . ' than the one kept; the delivery was not recorded.', $subjectKey, $details + ['fields' => array_values($e->fields ?? ['identifiers'])]);
            }

            $this->registry->transition($documentId, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::DELIVERED, $at, null, $source, null, (string) $fact->message_id));

            return null;
        }

        if ($fact->kind === InboundFacts::REPORTING && DocumentStatus::valid(DocumentStatus::REPORTING, $fact->status)) {
            $this->registry->transition($documentId, new StatusReport(DocumentStatus::REPORTING, (string) $fact->status, $at, null, $source));

            if ($fact->status === DocumentStatus::REJECTED && $this->queries->find($documentId)?->status(DocumentStatus::REPORTING) === DocumentStatus::REJECTED) {
                return new ReviewRequired(ReviewRequired::REPORT_REJECTED, "The tax authority rejected the report of invoice {$invoice->label()} (efaktura.sk); check it in efaktura.sk with your accountant.",
                    $subjectKey, $details);
            }
        }

        return null;
    }

    /** @param array<array-key, mixed> $evidence */
    private function keepEvidence(string $documentId, IssuedInvoice $invoice, array $evidence): void
    {
        $json = (string) json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $name = preg_replace('~[^A-Za-z0-9._-]+~', '-', $invoice->label() !== '' ? $invoice->label() : $invoice->id) . '-evidence.json';
        $this->registry->attach($documentId, $this->files->put($json, DocumentFile::DELIVERY_EVIDENCE, 'application/json', $name));
    }

    /** @return array<string, mixed> the receipt */
    private function organization(Connection $connection): array
    {
        $latest = $this->facts->latest($connection->id(), InboundFacts::ORGANIZATION, InboundFacts::PARTICIPANT);
        $receipt = ['participant' => $latest?->status];

        if ($latest !== null) {
            $flag = match ($latest->status) {
                WebhookEvents::PARTICIPANT_STATE_FAILED => ConnectionFlags::PARTICIPANT_FAILED,
                // `moved` does not say where reception went (U): the flags are cleared and the snapshot the check
                // reads tells (`peppol_send_only` when another provider holds it).
                WebhookEvents::HELD => ConnectionFlags::PARTICIPANT_SEND_ONLY,
                WebhookEvents::DEACTIVATED => ConnectionFlags::PARTICIPANT_DEACTIVATED,
                default => null,
            };

            foreach (ConnectionFlags::PARTICIPANT as $name) {
                $name === $flag ? $this->flags->set($connection->id(), $name) : $this->flags->clear($connection->id(), $name);
            }

            $pending = array_values(array_filter($this->facts->pending($connection->id(), InboundFacts::ORGANIZATION), static fn (object $f) => $f->kind === InboundFacts::PARTICIPANT));
            $this->facts->applied(array_map(static fn (object $f) => (int) $f->id, $pending));
        }

        if ($this->check !== null) {
            try {
                ($this->check)($connection);
                $receipt['checked'] = true;
            } catch (\Throwable $e) {
                $receipt['checked'] = false;
                $receipt['check_error'] = $e::class;
            }
        }

        return $receipt;
    }
}
