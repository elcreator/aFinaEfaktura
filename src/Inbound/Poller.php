<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Inbound;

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
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * One poll of a connection (spec §16.2), queued by the scheduler tick as the job `efaktura.poll`:
 *
 * - discovery (discover()): an invoice sent before the watch existed (an upgrade) gets its watch row, from the
 *   package's own create intents and the K44 document of each (found by its id, never by a status scan): a Peppol
 *   document whose submission is still pending is watched from the time K44 recorded it pending (the send), else
 *   from now; idempotent, by a cursor;
 * - the sent invoices whose next status read has come (SentDocuments: by the send's age) get the job
 *   `efaktura.inbound` of the invoice, the same job and key webhooks queue, so an overlap is one read; past 14 days
 *   the review PEPPOL_STATUS_UNKNOWN is raised once and the invoice is read no more;
 * - from `poll.events_from` on (LB-SK-EINV-START), the Peppol event list (`GET peppol/events`, A.17) insures against a lost report
 *   webhook: every `poll.events_minutes` while a sent invoice younger than 30 days waits for a final report state,
 *   else once a day. The cursor is the last event processed (time, id): after a complete page the window starts 15
 *   minutes earlier (replays are harmless), after a truncated one exactly there (events()); it is saved
 *   (`afinaefaktura/<conn>/poll`, `events`) only while its revision is the one read, and no database lock is held
 *   during the call. An event of one of the package's invoices becomes a
 *   `reporting` fact and that invoice's job; one that names no invoice is only counted.
 */
final class Poller
{
    public const BATCH = 50;
    public const OVERLAP_SECONDS = 900;
    public const FAILURE_MINUTES = 15;
    public const DAILY_MINUTES = 1440;
    public const EVENT_LIMIT = 1000;
    public const EVIDENCE_LEASE_MINUTES = 60;

    public function __construct(
        private readonly EfakturaClients $clients,
        private readonly CheckpointRepository $checkpoints,
        private readonly DocumentQueries $documents,
        private readonly SentDocuments $sent,
        private readonly InboundFacts $facts,
        private readonly InboundQueue $queue,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly ?Webhooks $webhooks = null,
    ) {
    }

    /** Whether the connection has a status read, an event list read or a webhook cleanup due. */
    public function due(Connection $connection): bool
    {
        $now = $this->clock->now();

        return $this->sent->hasDue($connection->id(), $now) || $this->eventsDue($connection, $now) || $this->discoveryDue($connection)
            || ($this->webhooks?->cleanupDue($connection) ?? false);
    }

    /** @return array<string, mixed> the receipt */
    public function run(Connection $connection, bool $force = false): array
    {
        if (!$connection->pollsLocally()) {
            return ['skipped' => 'not_polled_here'];
        }

        $now = $this->clock->now();
        $minutes = (int) $this->settings->get($connection, 'poll.minutes', 5);
        $receipt = ['queued' => [], 'status_unknown' => []] + $this->discover($connection, $now);

        if ($this->webhooks?->cleanupDue($connection) ?? false) {
            try {
                $receipt['webhook_cleanup'] = $this->webhooks->cleanup($connection);
            } catch (\LogicException|EfakturaException) {
                // Another webhook run holds the connection, or efaktura.sk failed: the next poll tries again.
                $receipt['webhook_cleanup'] = 'pending';
            }
        }

        foreach ($this->sent->due($connection->id(), $now, self::BATCH) as $row) {
            $next = SentDocuments::nextPoll(SentDocuments::time((string) $row->sent_at) ?? $now, $now, $minutes);

            if ($next === null) {
                // The mark and its review commit together: a failed review leaves the row to be read again.
                $raised = $row->status_unknown_at === null && DB::connection()->transaction(function () use ($row, $now, $connection): bool {
                    if (!$this->sent->update($row, ['next_poll_at' => null, 'status_unknown_at' => SentDocuments::utc($now)])) {
                        return false;
                    }

                    $this->reviews->settle(new ReviewRequired(ReviewRequired::PEPPOL_STATUS_UNKNOWN, "efaktura.sk has not confirmed or refused the Peppol send of invoice {$row->invoice_id} within 14 days;"
                        . ' its status is read no more. Check it in efaktura.sk.', (string) ($row->subject_key ?: ReviewQueue::subject('document:' . $row->document_id)),
                        ['invoice_id' => (string) $row->invoice_id, 'document_id' => (string) $row->document_id]), $connection);

                    return true;
                });

                if ($raised) {
                    $receipt['status_unknown'][] = (string) $row->invoice_id;
                }

                continue;
            }

            // Moved first, so a run that overlaps this one does not queue the same read again; moved and queued in one
            // transaction (the kernel's queue writes to the same database), so a failed enqueue leaves the row due.
            if ($this->scheduled($row, ['next_poll_at' => SentDocuments::utc($next), 'polls' => (int) $row->polls + 1], fn () => $this->queue->document($connection, (string) $row->invoice_id))) {
                $receipt['queued'][] = (string) $row->invoice_id;
            }
        }

        foreach ($this->sent->evidenceDue($connection->id(), $now, self::BATCH) as $row) {
            // A lease: if the read is lost on the way, it is queued again after it; the job sets the real next time.
            if ($this->scheduled($row, ['evidence_next_at' => SentDocuments::utc($now->modify('+' . self::EVIDENCE_LEASE_MINUTES . ' minutes'))],
                fn () => $this->queue->document($connection, (string) $row->invoice_id, true))) {
                $receipt['evidence'][] = (string) $row->invoice_id;
            }
        }

        return $receipt + $this->events($connection, $now, $force);
    }

    /**
     * Moves a watch row's schedule and queues its read in one transaction: a failed enqueue throws and rolls the move
     * back, so the row stays due for the next poll (the poll job is retried by the kernel).
     *
     * @param array<string, mixed> $values
     * @param \Closure(): mixed $enqueue
     */
    private function scheduled(object $row, array $values, \Closure $enqueue): bool
    {
        return DB::connection()->transaction(function () use ($row, $values, $enqueue): bool {
            if (!$this->sent->update($row, $values)) {
                return false;
            }

            $enqueue();

            return true;
        });
    }

    private function scope(Connection $connection, string $stream = 'events'): CheckpointScope
    {
        return EventSchedule::scope($connection, $stream);
    }

    private function discoveryDue(Connection $connection): bool
    {
        $after = (int) ($this->checkpoints->get($this->scope($connection, 'discovery'))?->cursor['after'] ?? 0);

        // Only an intent no row watches: a send made since the upgrade is watched already.
        return $this->sent->unwatched($connection->id(), $connection->environment(), $after, 1) !== [];
    }

    /**
     * Watches the sends made before the watch existed: one batch of the create intents after the cursor that no row
     * watches. Each invoice's K44 document is read by its id; a Peppol document whose submission is still pending
     * is watched from the time of that pending state, the send (the status read schedule and the 14 days run from
     * then), or from now when K44 holds no such time. The cursor moves
     * past every intent read, watched or not; a send made after the upgrade is watched when it is made.
     *
     * @return array{discovered?: list<string>}
     */
    private function discover(Connection $connection, \DateTimeImmutable $now): array
    {
        $scope = $this->scope($connection, 'discovery');
        $checkpoint = $this->checkpoints->get($scope);
        $after = (int) ($checkpoint?->cursor['after'] ?? 0);
        $rows = $this->sent->unwatched($connection->id(), $connection->environment(), $after, self::BATCH);
        // A short batch read everything unwatched: the cursor goes to the newest intent.
        $last = count($rows) < self::BATCH ? $this->sent->lastIntent($connection->id(), $connection->environment()) : (int) end($rows)->id;

        if ($last <= $after) {
            return [];
        }

        $found = [];

        foreach ($rows as $row) {
            $document = $this->documents->findByExternal(aFinaEfakturaServiceProvider::PROVIDER, $connection->id(), $connection->environment(), (string) $row->invoice_id);

            if ($document === null || $document->format !== LegalDocument::PEPPOL_BIS3 || $document->status(DocumentStatus::SUBMISSION) !== DocumentStatus::PENDING) {
                continue;
            }

            $source = (string) $row->commerce_source;
            $localId = (string) $row->order_local_id;
            // The send's own time: K44's `submission: pending`, recorded when efaktura.sk took the send
            // (DocumentRecorder::submitted()). Never the intent's time, which may be days before the send; without
            // it the watch starts now, with a fresh 14-day window.
            $pendingAt = Timestamp::parse((string) ($document->statusTimes[DocumentStatus::SUBMISSION] ?? ''));
            $sentAt = $pendingAt !== null && $pendingAt <= $now ? \DateTimeImmutable::createFromInterface($pendingAt)->setTimezone(new \DateTimeZone('UTC')) : $now;
            $this->sent->track($connection, (string) $row->invoice_id, $document->id, $source, $localId,
                $localId !== '' ? BuyerPayload::subjectKeyFor($source, $localId) : ReviewQueue::subject('document:' . $document->id), $sentAt, $now);
            $found[] = (string) $row->invoice_id;
        }

        // Only while its revision is the one read: another run's cursor wins, and its watches are the same rows.
        $this->save($scope, $checkpoint?->revision ?? 0, ['after' => $last]);

        return $found === [] ? [] : ['discovered' => $found];
    }

    private function eventsDue(Connection $connection, \DateTimeImmutable $now): bool
    {
        if ($this->today($connection, $now) < (string) $this->settings->get($connection, 'poll.events_from', '2027-01-01')) {
            return false;
        }

        $next = SentDocuments::time(is_string($at = ($this->checkpoints->get($this->scope($connection))?->cursor['next_at'] ?? null)) ? $at : null);

        return $next === null || $next <= $now;
    }

    /**
     * One page of the event list. The cursor is the composite `(since, after_id)` of the last event processed:
     *
     * - after a complete page the next window starts `OVERLAP_SECONDS` before `since` (replays are harmless);
     * - after a truncated page it starts exactly at `since`, without the overlap, and with `poll.events_continuation`
     *   (U: a parameter efaktura.sk may offer) that parameter names `after_id`, so the page goes on inside one second;
     * - without it, events of the second `since` come again on the next page and are applied idempotently. A
     *   truncated page whose events all sit in the second it started at cannot move on: the review
     *   PEPPOL_EVENTS_STUCK is raised once and the cursor stays (webhooks keep working).
     *
     * @return array<string, mixed>
     */
    private function events(Connection $connection, \DateTimeImmutable $now, bool $force): array
    {
        if ($this->today($connection, $now) < (string) $this->settings->get($connection, 'poll.events_from', '2027-01-01')) {
            return ['events' => 'not_yet'];
        }

        $scope = $this->scope($connection);
        $checkpoint = $this->checkpoints->get($scope);
        $cursor = $checkpoint?->cursor ?? [];
        $revision = $checkpoint?->revision ?? 0;
        $next = SentDocuments::time(is_string($cursor['next_at'] ?? null) ? $cursor['next_at'] : null);

        if (!$force && $next !== null && $next > $now) {
            return ['events' => 'not_due'];
        }

        $since = SentDocuments::time(is_string($cursor['since'] ?? null) ? $cursor['since'] : null);

        if ($since === null) {
            // A first read looks a day back from its first attempt: that start is saved before the request, so a read
            // that fails, or never returns, is retried from it and never from a later now.
            $since = $now->modify('-1 day');
            $cursor = ['since' => SentDocuments::utc($since)] + $cursor;

            if (!$this->save($scope, $revision, $cursor)) {
                return ['events' => 'not_due', 'events_saved' => false];
            }

            $revision++;
        }

        $afterId = is_string($cursor['after_id'] ?? null) && $cursor['after_id'] !== '' ? $cursor['after_id'] : null;
        $continued = ($cursor['truncated'] ?? false) === true;
        $from = $continued ? $since : $since->modify('-' . self::OVERLAP_SECONDS . ' seconds');
        $continuation = $this->settings->get($connection, 'poll.events_continuation');
        $continuation = is_string($continuation) && preg_match('~^[a-z][a-z0-9_]{0,31}$~', $continuation) === 1 ? $continuation : null;
        $interval = $this->sent->awaitingReport($connection->id(), $now) ? EventSchedule::minutes($this->settings, $connection) : self::DAILY_MINUTES;
        $query = ['from' => $from->format('Y-m-d\TH:i:s\Z'), 'to' => $now->format('Y-m-d\TH:i:s\Z'), 'direction' => 'sent', 'format' => 'json', 'limit' => self::EVENT_LIMIT];

        if ($continued && $continuation !== null && $afterId !== null) {
            $query[$continuation] = $afterId;
        }

        try {
            $response = $this->clients->forConnection($connection)->get('peppol/events', $query);
        } catch (EfakturaException $e) {
            $this->save($scope, $revision, ['next_at' => SentDocuments::utc($now->modify('+' . self::FAILURE_MINUTES . ' minutes'))] + $cursor);

            return ['events' => 'failed', 'events_error' => $e->errorCode];
        }

        $rows = array_is_list($response->data) ? $response->data : (is_array($response->data['events'] ?? null) ? $response->data['events'] : []);
        $truncated = in_array(strtolower(trim((string) ($response->headers['x-events-truncated'] ?? ''))), ['1', 'true', 'yes'], true);
        $result = ['events' => count($rows), 'reports' => 0, 'unmatched' => 0];
        $events = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $at = ProviderTime::parse($row['occurred_at'] ?? ($row['timestamp'] ?? ($row['created_at'] ?? null)));
                $events[] = [$at, is_scalar($row['id'] ?? null) ? (string) $row['id'] : '', $row];
            }
        }

        // By time, the list's own order kept within a second (a stable sort): its last event is where a truncated page
        // goes on, whatever order of ids efaktura.sk uses.
        usort($events, static fn (array $a, array $b) => ($a[0]?->getTimestamp() ?? 0) <=> ($b[0]?->getTimestamp() ?? 0));
        $last = null;

        foreach ($events as [$at, $id, $row]) {
            if ($at !== null) {
                $last = [$at, $id];
            }

            $this->event($connection, $at, $id, $row, $result);
        }

        if (!$truncated) {
            $cursor = ['since' => SentDocuments::utc($now), 'after_id' => null, 'truncated' => false, 'next_at' => SentDocuments::utc($now->modify("+{$interval} minutes"))];
        } elseif ($last !== null && ($last[0]->getTimestamp() > $from->getTimestamp() || ($continuation !== null && $last[1] !== '' && $last[1] !== $afterId))) {
            // Never past what was read: the next page starts at the last event processed. Progress is in whole
            // seconds, as the cursor and the query keep them: a later fraction of the same second is none.
            $cursor = ['since' => SentDocuments::utc($last[0]), 'after_id' => $last[1] !== '' ? $last[1] : null, 'truncated' => true, 'next_at' => SentDocuments::utc($now)];
        } else {
            // A full page inside one second, and no way to page within it.
            $result['events_stuck'] = true;

            if (($cursor['stuck_since'] ?? null) !== SentDocuments::utc($from)) {
                $this->reviews->settle(new ReviewRequired(ReviewRequired::PEPPOL_EVENTS_STUCK, "efaktura.sk's Peppol event list holds more than " . self::EVENT_LIMIT
                    . " events at {$from->format('Y-m-d H:i:s')} UTC and offers no way to page within that second; the report events after it are not read.",
                    ReviewQueue::subject('events:' . $connection->id()), ['connection_id' => $connection->id(), 'count' => count($rows)]), $connection);
                $result['events_review'] = ReviewRequired::PEPPOL_EVENTS_STUCK;
            }

            // It stays at that second: the next read starts there again.
            $cursor = ['since' => SentDocuments::utc($from), 'after_id' => $afterId, 'truncated' => true, 'stuck_since' => SentDocuments::utc($from),
                'next_at' => SentDocuments::utc($now->modify("+{$interval} minutes"))];
        }

        $result['events_saved'] = $this->save($scope, $revision, $cursor);

        return $result;
    }

    /**
     * One event of the list: a report event of one of the package's invoices becomes a `reporting` fact and that
     * invoice's job (idempotent: the fact is unique by its time and state); one that names no such invoice is counted.
     *
     * @param array<array-key, mixed> $row
     * @param array<string, mixed> $result
     */
    private function event(Connection $connection, ?\DateTimeImmutable $at, string $id, array $row, array &$result): void
    {
        $type = is_string($row['type'] ?? null) ? $row['type'] : (is_string($row['event'] ?? null) ? $row['event'] : '');

        if (!isset(WebhookEvents::REPORTS[$type])) {
            return;
        }

        $invoiceId = is_string($row['invoice_id'] ?? null) ? $row['invoice_id'] : (is_string($row['invoiceId'] ?? null) ? $row['invoiceId'] : null);

        // An event that names no invoice of the package changes no document (spec V-2).
        if ($at === null || $invoiceId === null || preg_match('~^[A-Za-z0-9][A-Za-z0-9_.:\-]{0,63}$~D', $invoiceId) !== 1
            || $this->documents->findByExternal(aFinaEfakturaServiceProvider::PROVIDER, $connection->id(), $connection->environment(), $invoiceId) === null) {
            $result['unmatched']++;

            return;
        }

        $this->facts->record($connection, $invoiceId, InboundFacts::REPORTING, WebhookEvents::REPORTS[$type], $at, InboundFacts::SOURCE_EVENTS, $id !== '' ? $id : null);
        $this->queue->document($connection, $invoiceId);
        $result['reports']++;
    }

    /** @param array<string, mixed> $cursor */
    private function save(CheckpointScope $scope, int $revision, array $cursor): bool
    {
        $saved = false;
        $this->checkpoints->locked($scope, static function (Checkpoint $current) use ($revision, $cursor, &$saved): ?array {
            // Another run moved the cursor since it was read: its window wins.
            if ($current->revision !== $revision) {
                return null;
            }

            $saved = true;

            return $cursor;
        });

        return $saved;
    }

    private function today(Connection $connection, \DateTimeImmutable $now): string
    {
        return $now->setTimezone($this->settings->timeZone($connection))->format('Y-m-d');
    }
}
