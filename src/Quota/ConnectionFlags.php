<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Quota;

use Elcreator\aFinaEfaktura\Support\Clock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Run-time facts about a connection (`efaktura_connection_flags`): which happened and when (UTC). Each write is one
 * statement, so processes never lose one.
 */
final class ConnectionFlags
{
    public const TABLE = 'efaktura_connection_flags';

    /** 402 INSUFFICIENT_CREDIT on a Peppol send. */
    public const INSUFFICIENT_CREDIT = 'insufficient_credit';

    /** 403 ORG_READ_ONLY: the organisation's plan expired. */
    public const ORG_READ_ONLY = 'org_read_only';

    /** "Peppol účet nie je aktívny" on a send. */
    public const PEPPOL_INACTIVE = 'peppol_inactive';

    /** The organisation snapshot was read. */
    public const ORGANIZATION_SYNCED = 'organization_synced';

    /** 429 API_LIMIT_EXCEEDED: efaktura.sk says the month's calls are used up, whatever the local count says. */
    public const QUOTA_REFUSED = 'quota_refused';

    /** The "monthly calls used up" warning was logged (once a day). */
    public const QUOTA_WARNED = 'quota_warned';

    /**
     * The organisation's Peppol participant as its latest webhook told (EF06): activation failed, reception held by
     * another provider (send only), deactivated. Kept until a later event or an active Peppol state clears them.
     */
    public const PARTICIPANT_FAILED = 'participant_failed';
    public const PARTICIPANT_SEND_ONLY = 'participant_send_only';
    public const PARTICIPANT_DEACTIVATED = 'participant_deactivated';
    public const PARTICIPANT = [self::PARTICIPANT_FAILED, self::PARTICIPANT_SEND_ONLY, self::PARTICIPANT_DEACTIVATED];

    /** A run-time refusal counts in the check for this long, then the next check clears it. */
    public const RECENT_SECONDS = 86400;

    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly Clock $clock = new Clock(), private readonly ?string $db = null)
    {
    }

    public function set(string $connectionId, string $flag): void
    {
        $now = $this->clock->now()->format(self::FORMAT);
        $this->table()->upsert([['connection_id' => $connectionId, 'flag' => $flag, 'set_at' => $now]], ['connection_id', 'flag'], ['set_at']);
    }

    public function clear(string $connectionId, string $flag): void
    {
        $this->table()->where(['connection_id' => $connectionId, 'flag' => $flag])->delete();
    }

    public function at(string $connectionId, string $flag): ?\DateTimeImmutable
    {
        $value = $this->table()->where(['connection_id' => $connectionId, 'flag' => $flag])->value('set_at');

        return $value === null ? null : new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }

    /** Whether the flag was set within `$seconds`. */
    public function recent(string $connectionId, string $flag, int $seconds = self::RECENT_SECONDS): bool
    {
        $at = $this->at($connectionId, $flag);

        return $at !== null && $this->clock->now()->getTimestamp() - $at->getTimestamp() < $seconds;
    }

    /**
     * Takes the flag for this process when it was not set within `$seconds` (a once-a-day warning); false when
     * another process took it.
     */
    public function claim(string $connectionId, string $flag, int $seconds): bool
    {
        $now = $this->clock->now();
        $this->table()->insertOrIgnore(['connection_id' => $connectionId, 'flag' => $flag, 'set_at' => '1970-01-01 00:00:00']);

        return $this->table()->where(['connection_id' => $connectionId, 'flag' => $flag])
            ->where('set_at', '<=', $now->modify('-' . $seconds . ' seconds')->format(self::FORMAT))
            ->update(['set_at' => $now->format(self::FORMAT)]) === 1;
    }

    public function clock(): Clock
    {
        return $this->clock;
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
