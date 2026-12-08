<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Support;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;

/**
 * A named lock held until the caller's transaction ends. aFina has no keyed lock (EKR-44), so the package keeps a row
 * per name in `efaktura_locks`: inserted once (a duplicate is ignored), then locked for update.
 */
final class Locks
{
    public const TABLE = 'efaktura_locks';

    public static function hold(ConnectionInterface $db, string $name): void
    {
        if ($db->transactionLevel() === 0) {
            throw new \LogicException('A named lock is held inside a transaction only.');
        }

        $name = Keys::bounded($name);
        $db->table(self::TABLE)->insertOrIgnore(['name' => $name, 'created_at' => Carbon::now()]);
        $db->table(self::TABLE)->where('name', $name)->lockForUpdate()->value('name');
    }
}
