<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Invoice\CreateIntents;
use Elcreator\aFinaEfaktura\Peppol\PeppolStatus;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The invoices the package sent through Peppol (`efaktura_sent_documents`) and when their send status is read next
 * (spec §16.2). aFina has no query of documents by status, so the poller reads this table. The schedule is anchored
 * on the send, never on how many reads were made:
 *
 * - younger than 2 hours: every `poll.minutes`;
 * - younger than 48 hours: every hour;
 * - younger than 14 days: every day;
 * - older: no more reads, the review PEPPOL_STATUS_UNKNOWN once.
 *
 * Every change of a row bumps its `revision`; a change made on a copy read before checks it.
 */
final class SentDocuments
{
    public const TABLE = 'efaktura_sent_documents';
    public const FORMAT = 'Y-m-d H:i:s';
    public const FAST_SECONDS = 2 * 3600;
    public const HOURLY_SECONDS = 48 * 3600;
    public const DAILY_SECONDS = 14 * 86400;
    public const EVIDENCE_SENT = 'sent';
    public const EVIDENCE_DELIVERED = 'delivered';
    // Given up after `evidence.max_wait_hours` without an answer.
    public const EVIDENCE_SENT_NONE = 'sent_none';
    public const EVIDENCE_DELIVERED_NONE = 'delivered_none';

    /** @param EventSchedule|null $events brought forward when an invoice starts waiting for its report */
    public function __construct(private readonly ?string $db = null, private readonly ?EventSchedule $events = null)
    {
    }

    /** When the status is read next for a send made at `$sentAt`, or null once the 14 days are over. */
    public static function nextPoll(\DateTimeImmutable $sentAt, \DateTimeImmutable $now, int $minutes): ?\DateTimeImmutable
    {
        $age = $now->getTimestamp() - $sentAt->getTimestamp();

        return match (true) {
            $age < self::FAST_SECONDS => $now->modify('+' . max(1, $minutes) . ' minutes'),
            $age < self::HOURLY_SECONDS => $now->modify('+1 hour'),
            $age < self::DAILY_SECONDS => $now->modify('+1 day'),
            default => null,
        };
    }

    /**
     * Starts watching a sent invoice; a row that exists already is left as it is (its schedule stays anchored on the
     * first send it saw).
     */
    public function track(Connection $connection, string $invoiceId, string $documentId, string $commerceSource, string $orderLocalId, string $subjectKey,
        \DateTimeImmutable $sentAt, \DateTimeImmutable $firstPoll): void
    {
        $now = self::utc($sentAt);
        $this->connection()->transaction(fn () => $this->table()->insertOrIgnore([
            'connection_id' => $connection->id(),
            'environment' => $connection->environment(),
            'invoice_id' => $invoiceId,
            'document_id' => $documentId,
            'commerce_source' => mb_substr($commerceSource, 0, 64),
            'order_local_id' => mb_substr($orderLocalId, 0, 64),
            'subject_key' => mb_substr($subjectKey, 0, 128),
            'sent_at' => $now,
            'next_poll_at' => self::utc($firstPoll),
            'created_at' => $now,
            'updated_at' => $now,
        ]) > 0 ? $this->events?->awaited($connection) : null);
    }

    public function find(string $connectionId, string $invoiceId): ?object
    {
        return $this->table()->where(['connection_id' => $connectionId, 'invoice_id' => $invoiceId])->first();
    }

    /**
     * Rows whose next read has come, oldest due first (a stable order: due time, then id).
     *
     * @return list<object>
     */
    public function due(string $connectionId, \DateTimeImmutable $now, int $limit): array
    {
        return $this->table()->where('connection_id', $connectionId)->whereNull('settled_at')->whereNotNull('next_poll_at')
            ->where('next_poll_at', '<=', self::utc($now))->orderBy('next_poll_at')->orderBy('id')->limit($limit)->get()->all();
    }

    public function hasDue(string $connectionId, \DateTimeImmutable $now): bool
    {
        return $this->table()->where('connection_id', $connectionId)->whereNull('settled_at')->whereNotNull('next_poll_at')
            ->where('next_poll_at', '<=', self::utc($now))->exists() || $this->evidenceDue($connectionId, $now, 1) !== [];
    }

    /**
     * Rows whose evidence read after a missing answer has come (InboundJob), oldest first.
     *
     * @return list<object>
     */
    public function evidenceDue(string $connectionId, \DateTimeImmutable $now, int $limit): array
    {
        return $this->table()->where('connection_id', $connectionId)->whereNotNull('evidence_want')->whereNotNull('evidence_next_at')
            ->where('evidence_next_at', '<=', self::utc($now))->orderBy('evidence_next_at')->orderBy('id')->limit($limit)->get()->all();
    }

    /**
     * Invoices the package created (EF05 create intents) after intent `$afterId` that no row watches yet, oldest
     * first: the candidates of the discovery of sends made before the watch existed (Poller::discover()).
     *
     * @return list<object> intent rows: id, invoice_id, commerce_source, order_local_id, attempt_at, updated_at
     */
    public function unwatched(string $connectionId, string $environment, int $afterId, int $limit): array
    {
        return $this->connection()->table(CreateIntents::TABLE . ' as i')
            ->where('i.connection_id', $connectionId)->where('i.environment', $environment)->where('i.id', '>', $afterId)
            ->where('i.status', CreateIntents::CREATED)->whereNotNull('i.invoice_id')
            ->where(static fn ($q) => $q->where('i.peppol_expected', true)->orWhereNull('i.peppol_expected'))
            ->whereNotExists(fn ($q) => $q->from(self::TABLE . ' as w')->whereColumn('w.connection_id', 'i.connection_id')->whereColumn('w.invoice_id', 'i.invoice_id'))
            ->orderBy('i.id')->limit($limit)
            ->get(['i.id', 'i.invoice_id', 'i.commerce_source', 'i.order_local_id', 'i.attempt_at', 'i.updated_at'])->all();
    }

    /** The newest create intent id of a connection: where the discovery has nothing left to read. */
    public function lastIntent(string $connectionId, string $environment): int
    {
        return (int) $this->connection()->table(CreateIntents::TABLE)->where('connection_id', $connectionId)->where('environment', $environment)->max('id');
    }

    /** Whether a sent invoice younger than `$days` still waits for a final report state. */
    public function awaitingReport(string $connectionId, \DateTimeImmutable $now, int $days = 30): bool
    {
        return $this->table()->where('connection_id', $connectionId)->where('sent_at', '>=', self::utc($now->modify("-{$days} days")))
            ->where(static fn ($q) => $q->whereNull('reporting')->orWhere('reporting', 'pending'))->exists();
    }

    /**
     * Changes the row only while it still has the revision read (another writer went first otherwise).
     *
     * @param array<string, mixed> $values
     */
    public function update(object $row, array $values): bool
    {
        return $this->table()->where('id', $row->id)->where('revision', $row->revision)
            ->update($values + ['revision' => (int) $row->revision + 1, 'updated_at' => gmdate(self::FORMAT)]) === 1;
    }

    /**
     * The send state read (DocumentRecorder::applyStatus(), under the invoice's lock); a final one ends the polling.
     * The revision moves, so a poller that read the row before writes nothing over it.
     */
    public function noteState(Connection $connection, string $invoiceId, string $state, bool $final, \DateTimeImmutable $now): void
    {
        $values = ['state' => mb_substr($state, 0, 16), 'revision' => $this->connection()->raw('revision + 1'), 'updated_at' => gmdate(self::FORMAT)];

        if ($final) {
            $values['next_poll_at'] = null;
            $values['settled_at'] = $this->connection()->raw('COALESCE(settled_at, ' . $this->connection()->getPdo()->quote((string) self::utc($now)) . ')');
        }

        $this->connection()->transaction(function () use ($connection, $invoiceId, $state, $values): void {
            $noted = $this->table()->where(['connection_id' => $connection->id(), 'invoice_id' => $invoiceId])->update($values);

            // Confirmed SENT: its report is awaited from now on.
            if ($noted > 0 && $state === PeppolStatus::SENT) {
                $this->events?->awaited($connection);
            }
        });
    }

    public static function time(?string $value): ?\DateTimeImmutable
    {
        return $value === null || $value === '' ? null : new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    public static function utc(?\DateTimeInterface $at): ?string
    {
        return $at === null ? null : \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
    }

    private function table(): \Illuminate\Database\Query\Builder
    {
        return $this->connection()->table(self::TABLE);
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
