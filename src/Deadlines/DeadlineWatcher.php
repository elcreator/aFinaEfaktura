<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Deadlines;

use Carbon\Carbon;
use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Documents\HoldDeadlines;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Inbound\SentDocuments;
use Elcreator\aFinaEfaktura\Invoice\CreateIntents;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * The package's deadline rules (spec §14.3, owner decision 6) over its own rows (HoldDeadlines) until a kernel card
 * holds the deadlines (EKR-8). `efaktura:deadlines` runs it hourly. Each stage of a row raises its review once (a
 * conditional move of the row and the review commit together), so an item the operator closed is not opened again.
 * It never issues, sends or dates anything.
 *
 * - `issue_by` of an invoice on hold (LB-SK-EINV-ISSUE): issued meanwhile → met; from `deadlines.alert_days_before`
 *   days before its day → ISSUE_DEADLINE_NEAR; once its day has ended in `timezone` → ISSUE_DEADLINE_MISSED.
 * - `report_by`, only when the seller set `deadlines.report_days` (LB-SK-EINV-DEADLINE): K44 `reporting: reported` →
 *   met; `rejected` → no second review (InboundJob raised REPORT_REJECTED); an invoice without Peppol or on the
 *   alternative path, which is not reported (LB-SK-EINV-REPORT) → void; its day ended without any → REPORT_STATUS_UNKNOWN.
 * - `status_by`, `peppol.status_alert_hours` after a Peppol send was accepted (package policy): sent, failed, not
 *   deliverable, cancelled or on the alternative path → met (those have their own reviews); past it →
 *   PEPPOL_STATUS_UNKNOWN.
 * - A row whose K44 document is gone → void.
 *
 * Once per connection, on its first run after the upgrade, it writes the watches of invoices already in flight
 * (backfill()): the package's settings and the kernel's documents are read through their APIs, which a migration
 * could not do per connection, and the pass is idempotent (one row per order and kind) and marked done only at its
 * end, so an interrupted one runs again. Held orders need none: their `issue_by` row came with the hold (EF05).
 */
final class DeadlineWatcher
{
    /** Most rows one run reads per connection. */
    public const BATCH = 500;

    public function __construct(
        private readonly HoldDeadlines $holds,
        private readonly DocumentQueries $queries,
        private readonly OrderReferences $references,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly CheckpointRepository $checkpoints = new CheckpointRepository(),
    ) {
    }

    /** @return array<string, int> rows moved, by what they became */
    public function run(Connection $connection, int $limit = self::BATCH): array
    {
        $report = ['backfilled' => $this->backfill($connection), 'met' => 0, 'void' => 0, 'rejected' => 0, ReviewRequired::ISSUE_DEADLINE_NEAR => 0,
            ReviewRequired::ISSUE_DEADLINE_MISSED => 0, ReviewRequired::REPORT_STATUS_UNKNOWN => 0, ReviewRequired::PEPPOL_STATUS_UNKNOWN => 0];
        $now = $this->clock->now();
        $today = $now->setTimezone($this->settings->timeZone($connection))->format('Y-m-d');

        // Every open row in one run, a page at a time by id: rows that stay open must not hide the later ones.
        $afterId = 0;

        do {
            $rows = $this->holds->openRows($connection, $limit, $afterId);

            foreach ($rows as $row) {
                $afterId = (int) $row->id;
                $moved = match ((string) $row->kind) {
                    HoldDeadlines::ISSUE_BY => $this->issueBy($connection, $row, $today),
                    HoldDeadlines::REPORT_BY => $this->reportBy($connection, $row, $today),
                    HoldDeadlines::STATUS_BY => $this->statusBy($connection, $row, $now),
                    default => null,
                };

                if ($moved !== null) {
                    $report[$moved]++;
                }
            }
        } while (count($rows) >= max(1, $limit));

        return $report;
    }

    /**
     * The watches of invoices in flight before this watch existed, once per connection, as the live path writes them
     * (DocumentRecorder), over every invoice the package created: `status_by` for a Peppol send efaktura.sk took
     * (K44 `submission: pending`) and has not settled, counted from that pending state, so also for a send the
     * poller's discovery has not reached yet; `report_by`, when the seller set `deadlines.report_days`, for a
     * Peppol document not on the alternative path and not reported yet, from its issue date. Rows already there stay as they are, except an open `report_by`
     * written under another `deadlines.report_days`: its due day moves to the new one. Unset, report_days leaves the
     * open `report_by` rows as they are. How many rows it wrote or moved.
     */
    public function backfill(Connection $connection): int
    {
        $scope = self::backfillScope($connection);

        $cursor = $this->checkpoints->get($scope)?->cursor ?? [];
        $statusDone = is_string($cursor['done_at'] ?? null);
        $reportDays = $this->settings->get($connection, 'deadlines.report_days');
        $reporting = is_numeric($reportDays) && (int) $reportDays >= 0;

        // The reporting pass is tracked on its own: enabling report_days later (or changing it) runs it again.
        if ($statusDone && (!$reporting || ($cursor['report_days'] ?? null) === (int) $reportDays)) {
            return 0;
        }

        $hours = max(0, (int) $this->settings->get($connection, 'peppol.status_alert_hours', 4));
        $zone = $this->settings->timeZone($connection);
        $now = $this->clock->now();
        $written = 0;

        foreach ($this->pages(CreateIntents::TABLE, $connection, static fn ($q) => $q->where('status', CreateIntents::CREATED)) as $row) {
            $source = (string) $row->commerce_source;
            $localId = (string) $row->order_local_id;
            $meta = $this->references->metadataFor($connection, $source, $localId);
            $documentId = $meta['document_id'] ?? null;
            $document = is_string($documentId) && $documentId !== '' ? $this->queries->find($documentId) : null;

            if ($document === null || $document->status(DocumentStatus::LIFECYCLE) === DocumentStatus::CANCELLED) {
                continue;
            }

            $invoice = IssuedInvoice::fromArray((array) ($meta['invoice'] ?? []));
            $invoiceId = $invoice->id !== '' ? $invoice->id : (string) $row->invoice_id;
            $pendingAt = $document->status(DocumentStatus::SUBMISSION) === DocumentStatus::PENDING
                ? Timestamp::parse((string) ($document->statusTimes[DocumentStatus::SUBMISSION] ?? '')) : null;

            if (!$statusDone && $document->format === LegalDocument::PEPPOL_BIS3 && $pendingAt !== null && !self::settled($document)) {
                $due = \DateTimeImmutable::createFromInterface(min($pendingAt, $now))->modify('+' . $hours . ' hours');
                $written += (int) $this->holds->trackFor($connection, $source, $localId, HoldDeadlines::STATUS_BY, $due->setTimezone($zone)->format('Y-m-d'), $due,
                    $document->id, $invoiceId);
            }

            if ($reporting && self::reportable($document, $meta) && !in_array($document->status(DocumentStatus::REPORTING), [DocumentStatus::REPORTED, DocumentStatus::REJECTED], true)) {
                $issued = substr((string) ($invoice->issueDate ?? $row->issue_date), 0, 10);
                $dueOn = (new \DateTimeImmutable($issued))->modify('+' . (int) $reportDays . ' days')->format('Y-m-d');
                // A watch written under another report_days moves to the new day while open.
                $written += $this->holds->trackFor($connection, $source, $localId, HoldDeadlines::REPORT_BY, $dueOn, null, $document->id, $invoiceId)
                    || $this->holds->reschedule($connection, $source, $localId, HoldDeadlines::REPORT_BY, $dueOn) ? 1 : 0;
            }
        }

        $at = SentDocuments::utc($now);
        $this->checkpoints->locked($scope, static fn (Checkpoint $checkpoint): array => ['done_at' => $checkpoint->cursor['done_at'] ?? $at, 'written' => $written,
            'report_days' => $reporting ? (int) $reportDays : null] + $checkpoint->cursor);

        return $written;
    }

    /** @return \Generator<object> the connection's rows of `$table`, page by page by id */
    private function pages(string $table, Connection $connection, \Closure $filter): \Generator
    {
        $afterId = 0;

        do {
            $rows = $filter(DB::connection()->table($table)->where('connection_id', $connection->id())->where('environment', $connection->environment()))
                ->where('id', '>', $afterId)->orderBy('id')->limit(self::BATCH)->get()->all();

            foreach ($rows as $row) {
                $afterId = (int) $row->id;

                yield $row;
            }
        } while (count($rows) >= self::BATCH);
    }

    public static function backfillScope(Connection $connection): CheckpointScope
    {
        return new CheckpointScope(aFinaEfakturaServiceProvider::SOURCE . '/' . $connection->id() . '/deadlines', 'backfill', $connection->id(), '', $connection->environment());
    }

    private function issueBy(Connection $connection, object $row, string $today): ?string
    {
        if ($this->references->existsFor($connection, (string) $row->commerce_source, (string) $row->order_local_id)) {
            return $this->holds->move($row, ['status' => HoldDeadlines::MET]) ? 'met' : null;
        }

        $due = substr((string) $row->due_on, 0, 10);
        $details = ['order_id' => (string) $row->order_local_id, 'due_on' => $due];

        if ($today > $due) {
            return $this->alert($connection, $row, ['status' => HoldDeadlines::MISSED, 'alerted_at' => $this->utc()], false, ReviewRequired::ISSUE_DEADLINE_MISSED,
                "The invoice of order {$row->order_local_id} was due to be issued by {$due} and is still held (buyer outside Peppol); decide on the hold now.", $details);
        }

        $days = max(0, (int) $this->settings->get($connection, 'deadlines.alert_days_before', 3));
        $warnFrom = (new \DateTimeImmutable($due))->modify('-' . $days . ' days')->format('Y-m-d');

        if ($row->warned_at === null && $today >= $warnFrom) {
            return $this->alert($connection, $row, ['warned_at' => $this->utc()], true, ReviewRequired::ISSUE_DEADLINE_NEAR,
                "The invoice of order {$row->order_local_id} must be issued by {$due} and is still held (buyer outside Peppol); decide on the hold.", $details);
        }

        return null;
    }

    private function reportBy(Connection $connection, object $row, string $today): ?string
    {
        $document = $this->document($row);

        // A cancelled invoice is reported to nobody.
        if ($document === null || $document->status(DocumentStatus::LIFECYCLE) === DocumentStatus::CANCELLED) {
            return $this->holds->move($row, ['status' => HoldDeadlines::VOID]) ? 'void' : null;
        }

        $reporting = $document->status(DocumentStatus::REPORTING);

        if ($reporting === DocumentStatus::REPORTED) {
            return $this->holds->move($row, ['status' => HoldDeadlines::MET]) ? 'met' : null;
        }

        if ($reporting === DocumentStatus::REJECTED) {
            return $this->holds->move($row, ['status' => HoldDeadlines::REJECTED]) ? 'rejected' : null;
        }

        if (!self::reportable($document, $this->references->metadataFor($connection, (string) $row->commerce_source, (string) $row->order_local_id))) {
            return $this->holds->move($row, ['status' => HoldDeadlines::VOID]) ? 'void' : null;
        }

        $due = substr((string) $row->due_on, 0, 10);

        if ($today <= $due) {
            return null;
        }

        return $this->alert($connection, $row, ['status' => HoldDeadlines::MISSED, 'alerted_at' => $this->utc()], false, ReviewRequired::REPORT_STATUS_UNKNOWN,
            "efaktura.sk has not told that the tax authority accepted the report of invoice {$row->invoice_id} by {$due} (deadlines.report_days).",
            ['order_id' => (string) $row->order_local_id, 'invoice_id' => (string) $row->invoice_id, 'document_id' => (string) $row->document_id, 'due_on' => $due]);
    }

    /**
     * Whether a report may come at all: only an e-invoice sent through the delivery service is reported (§ 85o ods. 9,
     * LB-SK-EINV-REPORT).
     *
     * @param array<string, mixed> $meta the order's reference
     */
    private static function reportable(LegalDocument $document, array $meta): bool
    {
        return $document->format === LegalDocument::PEPPOL_BIS3 && ($meta['delivery_path'] ?? null) !== HoldDeadlines::ALTERNATIVE;
    }

    /** Whether a Peppol send's state is settled for the status watch: sent, failed, not deliverable or cancelled. */
    private static function settled(LegalDocument $document): bool
    {
        return in_array($document->status(DocumentStatus::SUBMISSION), [DocumentStatus::ACCEPTED, DocumentStatus::FAILED, DocumentStatus::REJECTED], true)
            || in_array($document->status(DocumentStatus::DELIVERY), [DocumentStatus::FAILED, DocumentStatus::SENT, DocumentStatus::DELIVERED], true)
            || $document->status(DocumentStatus::LIFECYCLE) === DocumentStatus::CANCELLED;
    }

    private function statusBy(Connection $connection, object $row, \DateTimeImmutable $now): ?string
    {
        $document = $this->document($row);

        if ($document === null) {
            return $this->holds->move($row, ['status' => HoldDeadlines::VOID]) ? 'void' : null;
        }

        if (self::settled($document)) {
            return $this->holds->move($row, ['status' => HoldDeadlines::MET]) ? 'met' : null;
        }

        $dueAt = $row->due_at === null ? null : Carbon::parse((string) $row->due_at, 'UTC');

        if ($dueAt === null || $now < $dueAt) {
            return null;
        }

        $hours = max(0, (int) $this->settings->get($connection, 'peppol.status_alert_hours', 4));

        return $this->alert($connection, $row, ['status' => HoldDeadlines::MISSED, 'alerted_at' => $this->utc()], false, ReviewRequired::PEPPOL_STATUS_UNKNOWN,
            "efaktura.sk has not confirmed the Peppol send of invoice {$row->invoice_id} within {$hours} hours of the send; its status is still read.",
            ['order_id' => (string) $row->order_local_id, 'invoice_id' => (string) $row->invoice_id, 'document_id' => (string) $row->document_id]);
    }

    /**
     * Moves the row from the state it was read in and raises the review, together; nothing when another run moved it.
     *
     * @param array<string, mixed> $changes
     * @param array<string, mixed> $details
     */
    private function alert(Connection $connection, object $row, array $changes, bool $unwarned, string $code, string $message, array $details): ?string
    {
        return DB::connection()->transaction(function () use ($connection, $row, $changes, $unwarned, $code, $message, $details): ?string {
            if (!$this->holds->move($row, $changes, $unwarned)) {
                return null;
            }

            $error = new ReviewRequired($code, $message, BuyerPayload::subjectKeyFor((string) $row->commerce_source, (string) $row->order_local_id), $details);
            $this->reviews->raise($connection->id(), $connection->environment(), $error->errorCode, $error->subjectKey, $error->details);

            return $code;
        });
    }

    private function document(object $row): ?LegalDocument
    {
        return is_string($row->document_id) && $row->document_id !== '' ? $this->queries->find($row->document_id) : null;
    }

    private function utc(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
