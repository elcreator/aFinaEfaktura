<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Documents;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Peppol\Transport;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * The job `efaktura.original` (spec §15.3): confirms a Peppol send and keeps the invoice's legal original.
 *
 * - Peppol: reads `peppol/status`. `SENT` (the AS4 receipt): the archived UBL is read first, then `submission:
 *   accepted` and the UBL as the `original` (its CustomizationID as the profile) are committed together, and the
 *   payments parked on the invoice are woken. A UBL still served as `preview` is never the original: the job asks
 *   again. `ERROR`: `submission: failed` and the review PEPPOL_SEND_FAILED, or for a buyer outside Peppol
 *   `delivery: failed` and PEPPOL_NO_RECIPIENT. The PDF is kept as the `visual` rendering once the original is.
 * - Without Peppol: the PDF is the `original`.
 * - The alternative path (EF07): the UBL efaktura.sk serves is the `original`, whatever its source; see alternative().
 * - It gives up `original.max_wait_hours` after it was queued (by time, never by attempts: when the kernel's attempts
 *   run out first, it goes on as its next round, `queued_at` kept): the review
 *   ORIGINAL_MISSING, the mark `original: given_up` on the order's reference (it outlives the review), and the parked
 *   payments are woken: with a confirmed send they are posted; without one they stop at a review (never posted).
 */
final class OriginalFetchJob implements JobHandlerInterface
{
    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly DocumentQueries $queries,
        private readonly DocumentRegistry $registry,
        private readonly DocumentRecorder $recorder,
        private readonly OrderReferences $references,
        private readonly Transport $transport,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly Clock $clock,
    ) {
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $p = $request->payload;

        try {
            $connection = $this->connections->get((string) ($p['connection_id'] ?? ''));
        } catch (ConnectionException) {
            $connection = null;
        }

        $document = $this->queries->find((string) ($p['document_id'] ?? ''));
        $invoice = IssuedInvoice::fromArray((array) ($p['invoice'] ?? []));

        if ($connection === null || $document === null || $invoice->id === '') {
            return JobOutcome::permanent('The connection or the K44 document of the invoice is gone.');
        }

        $peppol = ($p['peppol'] ?? false) === true;
        $subjectKey = (string) ($p['subject_key'] ?? '');

        if (($p['alternative'] ?? false) === true) {
            return $this->alternative($connection, $document, $invoice, $p, $request, $runtime);
        }

        // Superseded by the alternative path: its own job keeps the original, this one never replaces it.
        if (($this->references->metadataFor($connection, (string) ($p['commerce_source'] ?? ''), (string) ($p['order_id'] ?? ''))['delivery_path'] ?? null) === HoldDeadlines::ALTERNATIVE) {
            return JobOutcome::succeeded(['original' => 'superseded', 'path' => 'alternative']);
        }

        try {
            if ($peppol && $document->status(DocumentStatus::SUBMISSION) !== DocumentStatus::ACCEPTED) {
                return $this->confirm($connection, $document, $invoice, $p, $request, $runtime);
            }

            if (!DocumentRecorder::hasOriginal($document)) {
                $file = $peppol ? $this->recorder->archive($connection, $invoice) : $this->transport->pdf($connection, $invoice->id);

                if ($file === null) {
                    return $this->later($connection, $document, $invoice, $p, $request, $runtime, 'PREVIEW', 'efaktura.sk still serves the UBL as a preview.');
                }

                $this->recorder->store($document->id, $file, DocumentFile::ORIGINAL, $invoice, $subjectKey, $peppol ? self::profile($file->bytes) : null);
                DocumentRecorder::wakeOriginal($connection->id(), $invoice->id);
            }

            if ($peppol) {
                $this->recorder->keepVisual($connection, $document->id, $invoice, $subjectKey);
            }

            return JobOutcome::succeeded(['original' => 'stored']);
        } catch (ReviewRequired $e) {
            $this->reviews->settle($e, $connection);
            DocumentRecorder::wakeOriginal($connection->id(), $invoice->id);

            return JobOutcome::permanent($e->getMessage());
        } catch (EfakturaException $e) {
            $reason = !$peppol ? 'NO_FILE' : ($document->status(DocumentStatus::SUBMISSION) === DocumentStatus::ACCEPTED ? 'PREVIEW' : 'NOT_SENT');

            return $this->later($connection, $document, $invoice, $p, $request, $runtime, $reason, $e->getMessage());
        }
    }

    /**
     * The alternative path (spec §14.4): no Peppol send will ever be confirmed, so the original is the UBL efaktura.sk
     * serves for the invoice, archived or not (which one is kept on the reference as `original_source`), and the PDF
     * is the rendering. Without a UBL within `original.max_wait_hours`: ORIGINAL_MISSING.
     *
     * @param array<string, mixed> $p
     */
    private function alternative(Connection $connection, LegalDocument $document, IssuedInvoice $invoice, array $p, JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $subjectKey = (string) ($p['subject_key'] ?? '');

        try {
            if (!DocumentRecorder::hasOriginal($document)) {
                $ubl = $this->transport->ubl($connection, $invoice->id);
                $this->recorder->store($document->id, $ubl, DocumentFile::ORIGINAL, $invoice, $subjectKey, self::profile($ubl->bytes));
                $this->references->update($connection, (string) ($p['commerce_source'] ?? ''), (string) ($p['order_id'] ?? ''), ['original_source' => $ubl->isArchive() ? 'archive' : 'preview']);
                DocumentRecorder::wakeOriginal($connection->id(), $invoice->id);
            }

            $this->recorder->keepVisual($connection, $document->id, $invoice, $subjectKey);

            return JobOutcome::succeeded(['original' => 'stored', 'path' => 'alternative']);
        } catch (ReviewRequired $e) {
            $this->reviews->settle($e, $connection);

            return JobOutcome::permanent($e->getMessage());
        } catch (EfakturaException $e) {
            return $this->later($connection, $document, $invoice, $p, $request, $runtime, 'NO_FILE', $e->getMessage());
        }
    }

    /** The pause before the next try: doubling from JOB_DELAY_SECONDS up to half an hour, never past the window's end. */
    public static function delay(int $attempt, int $remaining): int
    {
        $backoff = min(DocumentRecorder::JOB_MAX_DELAY_SECONDS, DocumentRecorder::JOB_DELAY_SECONDS * 2 ** min(10, max(0, $attempt - 1)));

        return max(1, min($remaining, $backoff));
    }

    /** @param array<string, mixed> $p */
    private function confirm(Connection $connection, LegalDocument $document, IssuedInvoice $invoice, array $p, JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $status = $this->transport->status($connection, $invoice->id);
        $subjectKey = (string) ($p['subject_key'] ?? '');
        // Read before the commit: the confirmation and the original become visible together.
        $ubl = $status->sent() ? $this->recorder->archive($connection, $invoice, true) : null;
        $applied = $this->recorder->applyStatus($connection, $document->id, $invoice, $subjectKey, $status, $ubl);

        if ($applied['review'] !== null) {
            $this->reviews->settle($applied['review'], $connection);
            DocumentRecorder::wakeOriginal($connection->id(), $invoice->id);

            return JobOutcome::permanent($applied['state'] === DocumentRecorder::SEND_NOT_REGISTERED ? 'The buyer is not registered in Peppol.' : 'The Peppol send failed.');
        }

        if ($applied['state'] === DocumentRecorder::SEND_MISSING) {
            return JobOutcome::permanent('The K44 document of the invoice is gone.');
        }

        if ($applied['state'] !== DocumentRecorder::SEND_ACCEPTED) {
            return $this->later($connection, $document, $invoice, $p, $request, $runtime, 'NOT_SENT', "The Peppol send is {$status->state}.");
        }

        if ($ubl === null && !DocumentRecorder::hasOriginal($this->queries->find($document->id) ?? $document)) {
            return $this->later($connection, $document, $invoice, $p, $request, $runtime, 'PREVIEW', 'efaktura.sk still serves the UBL as a preview.');
        }

        $this->recorder->keepVisual($connection, $document->id, $invoice, $subjectKey);

        return JobOutcome::succeeded(['submission' => 'accepted', 'original' => 'stored']);
    }

    /**
     * Asks again later, or gives up once `original.max_wait_hours` have passed since the job was queued.
     *
     * @param array<string, mixed> $p
     */
    private function later(Connection $connection, LegalDocument $document, IssuedInvoice $invoice, array $p, JobRequest $request, JobRuntime $runtime, string $reason, string $message): JobOutcome
    {
        // Cancelled with its order meanwhile: nobody needs the original, and no payment waits for it.
        if ($document->status(DocumentStatus::LIFECYCLE) === DocumentStatus::CANCELLED) {
            return JobOutcome::succeeded(['original' => 'invoice_cancelled']);
        }

        $queued = Timestamp::parse((string) ($p['queued_at'] ?? ''));
        $wait = max(0, (int) $this->settings->get($connection, 'original.max_wait_hours', 24)) * 3600;
        $elapsed = $queued === null ? $wait : $this->clock->now()->getTimestamp() - $queued->getTimestamp();

        if ($elapsed < $wait) {
            $delay = self::delay($runtime->attempt(), $wait - $elapsed);

            if ($runtime->attempt() < $request->retryPolicy->maxAttempts) {
                return JobOutcome::retry($message, $delay);
            }

            // Attempts used up inside the window: the next round asks again, never an early give-up.
            $round = max(0, (int) ($p['round'] ?? 0)) + 1;
            $this->recorder->enqueueRound($connection, $p, $round, $delay);

            return JobOutcome::succeeded(['rescheduled' => $round, 'reason' => $reason]);
        }

        $this->references->update($connection, (string) ($p['commerce_source'] ?? ''), (string) ($p['order_id'] ?? ''), ['original' => OrderReferences::GIVEN_UP]);
        $this->reviews->settle(new ReviewRequired(ReviewRequired::ORIGINAL_MISSING, "efaktura.sk has not served the legal original of invoice {$invoice->label()} within "
            . intdiv($wait, 3600) . " hours ({$message}); the K44 document has no original.", (string) ($p['subject_key'] ?? ''),
            ['invoice_id' => $invoice->id, 'document_id' => $document->id, 'code' => $reason, 'attempts' => $runtime->attempt()]), $connection);
        DocumentRecorder::wakeOriginal($connection->id(), $invoice->id);

        return JobOutcome::permanent($message);
    }

    /** The UBL's CustomizationID (the Peppol BIS profile), at most 191 characters. */
    public static function profile(string $xml): ?string
    {
        if (preg_match('~<(?:\w+:)?CustomizationID[^>]*>\s*([^<]{1,191}?)\s*</(?:\w+:)?CustomizationID>~', $xml, $m) !== 1) {
            return null;
        }

        return html_entity_decode($m[1], ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
