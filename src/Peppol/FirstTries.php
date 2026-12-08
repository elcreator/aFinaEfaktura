<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Peppol;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The start of a delivery's recipient lookup window (RecipientLookup::decide), per connection and order subject, in
 * `efaktura_first_tries`: aFina hands a consumer no time of its first wait (EKR-41), and the window must survive
 * redeliveries and runs without the delivery worker (the console). Forgotten once the lookup answers.
 */
final class FirstTries
{
    public const TABLE = 'efaktura_first_tries';

    public function __construct(private readonly ?string $db = null)
    {
    }

    public function get(Connection $connection, string $subjectKey): ?\DateTimeImmutable
    {
        $at = $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('subject_key', $subjectKey)->value('first_tried_at');

        return $at === null ? null : new \DateTimeImmutable((string) $at, new \DateTimeZone('UTC'));
    }

    /** Keeps the first time only: a later one never moves the window. */
    public function remember(Connection $connection, string $subjectKey, \DateTimeImmutable $at): void
    {
        $this->db()->table(self::TABLE)->insertOrIgnore([
            'connection_id' => $connection->id(),
            'subject_key' => $subjectKey,
            'first_tried_at' => Carbon::instance($at)->utc()->format('Y-m-d H:i:s'),
        ]);
    }

    public function forget(Connection $connection, string $subjectKey): void
    {
        $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('subject_key', $subjectKey)->delete();
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
