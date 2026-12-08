<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Named leases (`efaktura_leases`) for work that calls efaktura.sk and must not run twice at once. A database
 * transaction cannot be held across HTTP calls, so a run claims a row with an owner and an expiry instead: a second
 * run is refused while the lease holds, and may take it over once it has expired (its holder died). The holder
 * confirms the lease, which extends it, before each write; a holder whose lease was taken over never writes again.
 */
final class Leases
{
    public const TABLE = 'efaktura_leases';
    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly Clock $clock, private readonly ?string $db = null)
    {
    }

    /** @return string|null the owner token, or null while another run holds the lease */
    public function acquire(string $name, int $seconds): ?string
    {
        $owner = bin2hex(random_bytes(16));
        $now = $this->clock->now();
        $until = $now->modify("+{$seconds} seconds")->format(self::FORMAT);

        if ($this->table()->insertOrIgnore(['name' => $name, 'owner' => $owner, 'expires_at' => $until]) > 0) {
            return $owner;
        }

        // An expired lease is taken over.
        $taken = $this->table()->where('name', $name)->where('expires_at', '<=', $now->format(self::FORMAT))->update(['owner' => $owner, 'expires_at' => $until]);

        return $taken > 0 ? $owner : null;
    }

    /** Whether `$owner` still holds the lease; if so, it is extended by `$seconds`. */
    public function confirm(string $name, string $owner, int $seconds): bool
    {
        $now = $this->clock->now();
        $held = fn () => $this->table()->where(['name' => $name, 'owner' => $owner])->where('expires_at', '>', $now->format(self::FORMAT));

        // A driver that counts changed rows only answers 0 for an extension within the same second: checked again.
        return $held()->update(['expires_at' => $now->modify("+{$seconds} seconds")->format(self::FORMAT)]) > 0 || $held()->exists();
    }

    /** Whether any run holds the lease now. */
    public function held(string $name): bool
    {
        return $this->table()->where('name', $name)->where('expires_at', '>', $this->clock->now()->format(self::FORMAT))->exists();
    }

    public function release(string $name, string $owner): void
    {
        $this->table()->where(['name' => $name, 'owner' => $owner])->delete();
    }

    private function table(): Builder
    {
        return DB::connection($this->db)->table(self::TABLE);
    }
}
