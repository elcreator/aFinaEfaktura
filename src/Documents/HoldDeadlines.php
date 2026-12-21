<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Documents;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The package's deadline rows (`efaktura_deadlines`) until a kernel card holds them (EKR-8), one per order and kind:
 *
 * - `issue_by` of an invoice not issued yet (a buyer outside Peppol on hold, spec §14.4): once the invoice is issued
 *   its deadline lives in K44 and the row is met. The same row keeps the operator's decision on the hold
 *   (decide()): `send_anyway` or `alternative`, read again before the issue and before the send;
 * - `report_by` (only when `deadlines.report_days` is set) and `status_by` (`peppol.status_alert_hours` after the
 *   issue) of a recorded document, by its K44 id (track()).
 *
 * Deadlines\DeadlineWatcher reads them and raises each stage's review once.
 */
final class HoldDeadlines
{
    public const TABLE = 'efaktura_deadlines';
    public const ISSUE_BY = 'issue_by';
    public const REPORT_BY = 'report_by';
    public const STATUS_BY = 'status_by';

    public const OPEN = 'open';
    public const MET = 'met';
    public const MISSED = 'missed';
    public const REJECTED = 'rejected';
    public const VOID = 'void';

    public const SEND_ANYWAY = 'send_anyway';
    public const ALTERNATIVE = 'alternative';

    public function __construct(private readonly ?string $db = null)
    {
    }

    /**
     * Opens the deadline unless the order has one (its first due date stands); one closed when another service got the
     * order counts again.
     */
    public function open(Connection $connection, OrderSnapshot $order, string $dueOn): void
    {
        $this->insert($connection, $order->source, $order->localId, self::ISSUE_BY, $dueOn);
        $this->query($connection, $order->source, $order->localId, self::ISSUE_BY)->where('status', self::VOID)->update(['status' => self::OPEN, 'updated_at' => Carbon::now()]);
    }

    /**
     * A deadline of a recorded document, unless the order has one of that kind. `$dueAt` is the exact end of an
     * hourly deadline (`status_by`); a day deadline ends when `$dueOn` ends in the connection's time zone.
     */
    public function track(Connection $connection, OrderSnapshot $order, string $kind, string $dueOn, ?\DateTimeInterface $dueAt, string $documentId, string $invoiceId): void
    {
        $this->insert($connection, $order->source, $order->localId, $kind, $dueOn, [
            'due_at' => $dueAt === null ? null : Carbon::instance($dueAt)->utc()->format('Y-m-d H:i:s'),
            'document_id' => $documentId,
            'invoice_id' => mb_strcut($invoiceId, 0, 64, 'UTF-8'),
        ]);
    }

    /** As track(), by the order's source and id (the upgrade backfill has no order snapshot). */
    public function trackFor(Connection $connection, string $source, string $localId, string $kind, string $dueOn, ?\DateTimeInterface $dueAt, string $documentId, string $invoiceId): bool
    {
        $before = $this->findFor($connection, $source, $localId, $kind) !== null;
        $this->insert($connection, $source, $localId, $kind, $dueOn, [
            'due_at' => $dueAt === null ? null : Carbon::instance($dueAt)->utc()->format('Y-m-d H:i:s'),
            'document_id' => $documentId,
            'invoice_id' => mb_strcut($invoiceId, 0, 64, 'UTF-8'),
        ]);

        return !$before;
    }

    /** Moves the due day of the order's open deadline of `$kind` (a changed setting); a closed row keeps its day. */
    public function reschedule(Connection $connection, string $source, string $localId, string $kind, string $dueOn): bool
    {
        return $this->query($connection, $source, $localId, $kind)->where('status', self::OPEN)->where('due_on', '<>', $dueOn)
            ->update(['due_on' => $dueOn, 'updated_at' => Carbon::now()]) > 0;
    }

    public function met(Connection $connection, OrderSnapshot $order): void
    {
        $this->close($connection, $order->source, $order->localId, self::ISSUE_BY, self::MET);
    }

    /** Moves an open row of the order and kind to `$status`; whether it moved. */
    public function close(Connection $connection, string $source, string $localId, string $kind, string $status): bool
    {
        return $this->query($connection, $source, $localId, $kind)->where('status', self::OPEN)->update(['status' => $status, 'updated_at' => Carbon::now()]) > 0;
    }

    public function find(Connection $connection, OrderSnapshot $order, string $kind = self::ISSUE_BY): ?object
    {
        return $this->findFor($connection, $order->source, $order->localId, $kind);
    }

    public function findFor(Connection $connection, string $source, string $localId, string $kind = self::ISSUE_BY): ?object
    {
        return $this->query($connection, $source, $localId, $kind)->first();
    }

    /**
     * The `issue_by` rows of a connection with an order id, from any shop source.
     *
     * @return list<object>
     */
    public function forOrderId(Connection $connection, string $localId): array
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('environment', $connection->environment())
            ->where('order_local_id', mb_strcut($localId, 0, 64, 'UTF-8'))->where('kind', self::ISSUE_BY)->orderBy('id')->get()->all();
    }

    /**
     * Keeps the operator's decision on the order's hold; false when the order has no hold row.
     *
     * @param array{channel?: string, basis?: string, consent_on?: string} $details tokens and a date only
     */
    public function decide(Connection $connection, string $source, string $localId, string $decision, int $reviewId, string $actor, array $details, \DateTimeInterface $at): bool
    {
        if (!in_array($decision, [self::SEND_ANYWAY, self::ALTERNATIVE], true)) {
            throw new \InvalidArgumentException('A hold decision is send_anyway or alternative.');
        }

        return $this->query($connection, $source, $localId, self::ISSUE_BY)->update([
            'decision' => $decision,
            'decision_review_id' => $reviewId,
            'decided_by' => mb_strcut($actor, 0, 64, 'UTF-8'),
            'decided_at' => Carbon::instance($at)->utc()->format('Y-m-d H:i:s'),
            'decision_details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'updated_at' => Carbon::now(),
        ]) > 0;
    }

    /**
     * The operator's decision on the order's hold, if any.
     *
     * @return array{action: string, review_id: ?int, actor: string, at: string, channel?: string, basis?: string, consent_on?: string}|null
     */
    public function decision(Connection $connection, OrderSnapshot $order): ?array
    {
        $row = $this->find($connection, $order);

        if ($row === null || !in_array($row->decision, [self::SEND_ANYWAY, self::ALTERNATIVE], true)) {
            return null;
        }

        $details = is_string($row->decision_details) ? json_decode($row->decision_details, true) : null;

        return ['action' => (string) $row->decision, 'review_id' => $row->decision_review_id === null ? null : (int) $row->decision_review_id,
            'actor' => (string) $row->decided_by, 'at' => (string) $row->decided_at] + (is_array($details) ? $details : []);
    }

    /**
     * Open rows of a connection, oldest first, one page after `$afterId`.
     *
     * @return list<object>
     */
    public function openRows(Connection $connection, int $limit, int $afterId = 0): array
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('environment', $connection->environment())
            ->where('status', self::OPEN)->where('id', '>', $afterId)->orderBy('id')->limit(max(1, $limit))->get()->all();
    }

    /**
     * A conditional update of one row from the state it was read in (status, and `warned_at` when given as null);
     * whether this call changed it.
     *
     * @param array<string, mixed> $changes
     */
    public function move(object $row, array $changes, bool $unwarned = false): bool
    {
        return $this->db()->table(self::TABLE)->where('id', $row->id)->where('status', $row->status)
            ->when($unwarned, static fn ($q) => $q->whereNull('warned_at'))
            ->update($changes + ['updated_at' => Carbon::now()]) === 1;
    }

    /** @param array<string, mixed> $extra */
    private function insert(Connection $connection, string $source, string $localId, string $kind, string $dueOn, array $extra = []): void
    {
        $now = Carbon::now();
        $this->db()->table(self::TABLE)->insertOrIgnore([
            'connection_id' => $connection->id(),
            'environment' => $connection->environment(),
            'order_local_id' => mb_strcut($localId, 0, 64, 'UTF-8'),
            'commerce_source' => mb_strcut($source, 0, 64, 'UTF-8'),
            'kind' => $kind,
            'due_on' => $dueOn,
            'status' => self::OPEN,
            'created_at' => $now,
            'updated_at' => $now,
        ] + $extra);
    }

    private function query(Connection $connection, string $source, string $localId, string $kind): \Illuminate\Database\Query\Builder
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('environment', $connection->environment())
            ->where('commerce_source', mb_strcut($source, 0, 64, 'UTF-8'))->where('order_local_id', mb_strcut($localId, 0, 64, 'UTF-8'))->where('kind', $kind);
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
