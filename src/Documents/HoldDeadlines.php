<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Documents;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The `issue_by` deadline of an invoice not issued yet (a buyer outside Peppol on hold, spec §11.3), in
 * `efaktura_deadlines`: once the invoice is issued its deadline lives in K44 and the row is met. Watching and alerts
 * are EF07's.
 */
final class HoldDeadlines
{
    public const TABLE = 'efaktura_deadlines';
    public const ISSUE_BY = 'issue_by';

    public function __construct(private readonly ?string $db = null)
    {
    }

    /** Opens the deadline unless the order has one (its first due date stands). */
    public function open(Connection $connection, OrderSnapshot $order, string $dueOn): void
    {
        $now = Carbon::now();
        $this->db()->table(self::TABLE)->insertOrIgnore([
            'connection_id' => $connection->id(),
            'environment' => $connection->environment(),
            'order_local_id' => mb_strcut($order->localId, 0, 64, 'UTF-8'),
            'commerce_source' => mb_strcut($order->source, 0, 64, 'UTF-8'),
            'kind' => self::ISSUE_BY,
            'due_on' => $dueOn,
            'status' => 'open',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function met(Connection $connection, OrderSnapshot $order): void
    {
        $this->query($connection, $order)->where('status', 'open')->update(['status' => 'met', 'updated_at' => Carbon::now()]);
    }

    public function find(Connection $connection, OrderSnapshot $order): ?object
    {
        return $this->query($connection, $order)->first();
    }

    private function query(Connection $connection, OrderSnapshot $order): \Illuminate\Database\Query\Builder
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('environment', $connection->environment())
            ->where('commerce_source', mb_strcut($order->source, 0, 64, 'UTF-8'))->where('order_local_id', mb_strcut($order->localId, 0, 64, 'UTF-8'))->where('kind', self::ISSUE_BY);
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
