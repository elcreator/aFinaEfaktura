<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Inbound;

use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * One poll of a connection (spec §16.2), queued by the scheduler tick as the job `efaktura.poll`:
 *
 * - the sent invoices whose next status read has come (SentDocuments: by the send's age) get the job
 *   `efaktura.inbound` of the invoice, the same job and key webhooks queue, so an overlap is one read; past 14 days
 *   the review PEPPOL_STATUS_UNKNOWN is raised once and the invoice is read no more;
 * - from `poll.events_from` on, the Peppol event list (`GET peppol/events`, A.17) insures against a lost report
 *   webhook: every `poll.events_minutes` while a sent invoice younger than 30 days waits for a final report state,
 *   else once a day. The window starts 15 minutes before the last one ended (replays are harmless) and never moves
 *   past a truncated page; the cursor (`afinaefaktura/<conn>/poll`, `events`) is saved only while its revision is the
 *   one read, and no database lock is held during the call. An event of one of the package's invoices becomes a
 *   `reporting` fact and that invoice's job; one that names no invoice is only counted.
 */
final class Poller
{
    public const BATCH = 50;
    public const OVERLAP_SECONDS = 900;
    public const FAILURE_MINUTES = 15;
    public const DAILY_MINUTES = 1440;
    public const EVENT_LIMIT = 1000;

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
    ) {
    }

    /** Whether the connection has a status read or an event list read due. */
    public function due(Connection $connection): bool
    {
        $now = $this->clock->now();

        return $this->sent->hasDue($connection->id(), $now) || $this->eventsDue($connection, $now);
    }

    /** @return array<string, mixed> the receipt */
    public function run(Connection $connection, bool $force = false): array
    {
        if (!$connection->pollsLocally()) {
            return ['skipped' => 'not_polled_here'];
        }

        $now = $this->clock->now();
        $minutes = (int) $this->settings->get($connection, 'poll.minutes', 5);
        $receipt = ['queued' => [], 'status_unknown' => []];

        foreach ($this->sent->due($connection->id(), $now, self::BATCH) as $row) {
            $next = SentDocuments::nextPoll(SentDocuments::time((string) $row->sent_at) ?? $now, $now, $minutes);

            if ($next === null) {
                if ($row->status_unknown_at === null && $this->sent->update($row, ['next_poll_at' => null, 'status_unknown_at' => SentDocuments::utc($now)])) {
                    $this->reviews->settle(new ReviewRequired(ReviewRequired::PEPPOL_STATUS_UNKNOWN, "efaktura.sk has not confirmed or refused the Peppol send of invoice {$row->invoice_id} within 14 days;"
                        . ' its status is read no more. Check it in efaktura.sk.', (string) ($row->subject_key ?: ReviewQueue::subject('document:' . $row->document_id)),
                        ['invoice_id' => (string) $row->invoice_id, 'document_id' => (string) $row->document_id]), $connection);
                    $receipt['status_unknown'][] = (string) $row->invoice_id;
                }

                continue;
            }

            // Moved first: a run that overlaps this one does not queue the same read again.
            if ($this->sent->update($row, ['next_poll_at' => SentDocuments::utc($next), 'polls' => (int) $row->polls + 1])) {
                $this->queue->document($connection, (string) $row->invoice_id);
                $receipt['queued'][] = (string) $row->invoice_id;
            }
        }

        return $receipt + $this->events($connection, $now, $force);
    }

    private function scope(Connection $connection): CheckpointScope
    {
        return new CheckpointScope(aFinaEfakturaServiceProvider::SOURCE . '/' . $connection->id() . '/poll', 'events', $connection->id(), '', $connection->environment());
    }

    private function eventsDue(Connection $connection, \DateTimeImmutable $now): bool
    {
        if ($this->today($connection, $now) < (string) $this->settings->get($connection, 'poll.events_from', '2027-01-01')) {
            return false;
        }

        $next = SentDocuments::time(is_string($at = ($this->checkpoints->get($this->scope($connection))?->cursor['next_at'] ?? null)) ? $at : null);

        return $next === null || $next <= $now;
    }

    /** @return array<string, mixed> */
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

        // A first read looks a day back.
        $since = SentDocuments::time(is_string($cursor['since'] ?? null) ? $cursor['since'] : null) ?? $now->modify('-1 day');
        $from = $since->modify('-' . self::OVERLAP_SECONDS . ' seconds');
        $interval = $this->sent->awaitingReport($connection->id(), $now) ? max(1, (int) $this->settings->get($connection, 'poll.events_minutes', 60)) : self::DAILY_MINUTES;

        try {
            $response = $this->clients->forConnection($connection)->get('peppol/events', [
                'from' => $from->format('Y-m-d\TH:i:s\Z'), 'to' => $now->format('Y-m-d\TH:i:s\Z'), 'direction' => 'sent', 'format' => 'json', 'limit' => self::EVENT_LIMIT,
            ]);
        } catch (EfakturaException $e) {
            $this->save($connection, $scope, $revision, ['since' => SentDocuments::utc($since), 'next_at' => SentDocuments::utc($now->modify('+' . self::FAILURE_MINUTES . ' minutes'))]);

            return ['events' => 'failed', 'events_error' => $e->errorCode];
        }

        $rows = array_is_list($response->data) ? $response->data : (is_array($response->data['events'] ?? null) ? $response->data['events'] : []);
        $truncated = in_array(strtolower(trim((string) ($response->headers['x-events-truncated'] ?? ''))), ['1', 'true', 'yes'], true);
        $latest = null;
        $result = ['events' => count($rows), 'reports' => 0, 'unmatched' => 0];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $at = ProviderTime::parse($row['occurred_at'] ?? ($row['timestamp'] ?? ($row['created_at'] ?? null)));
            $latest = $at !== null && ($latest === null || $at > $latest) ? $at : $latest;
            $type = is_string($row['type'] ?? null) ? $row['type'] : (is_string($row['event'] ?? null) ? $row['event'] : '');

            if (!isset(WebhookEvents::REPORTS[$type])) {
                continue;
            }

            $invoiceId = is_string($row['invoice_id'] ?? null) ? $row['invoice_id'] : (is_string($row['invoiceId'] ?? null) ? $row['invoiceId'] : null);

            // An event that names no invoice of the package changes no document (spec V-2).
            if ($at === null || $invoiceId === null || preg_match('~^[A-Za-z0-9][A-Za-z0-9_.:\-]{0,63}$~D', $invoiceId) !== 1
                || $this->documents->findByExternal(aFinaEfakturaServiceProvider::PROVIDER, $connection->id(), $connection->environment(), $invoiceId) === null) {
                $result['unmatched']++;

                continue;
            }

            $this->facts->record($connection, $invoiceId, InboundFacts::REPORTING, WebhookEvents::REPORTS[$type], $at, InboundFacts::SOURCE_EVENTS,
                is_scalar($row['id'] ?? null) ? (string) $row['id'] : null);
            $this->queue->document($connection, $invoiceId);
            $result['reports']++;
        }

        if ($truncated) {
            // Never past what was read: the next read starts at the latest event seen (and replays its neighbours).
            if ($latest === null || $latest <= $from) {
                $result['events_stuck'] = true;
                $cursor = ['since' => SentDocuments::utc($since), 'next_at' => SentDocuments::utc($now->modify('+' . self::FAILURE_MINUTES . ' minutes'))];
            } else {
                $cursor = ['since' => SentDocuments::utc($latest), 'next_at' => SentDocuments::utc($now)];
            }
        } else {
            $cursor = ['since' => SentDocuments::utc($now), 'next_at' => SentDocuments::utc($now->modify("+{$interval} minutes"))];
        }

        $result['events_saved'] = $connection->pollsLocally() && $this->save($connection, $scope, $revision, $cursor);

        return $result;
    }

    /** @param array<string, ?string> $cursor */
    private function save(Connection $connection, CheckpointScope $scope, int $revision, array $cursor): bool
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
