<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * Since when each status is in `orders.cancelled_statuses`, per connection and order source. The setting lives in config
 * files that tell nobody, so efaktura:poll compares it every minute with what it saw last (notice()) and keeps the moment
 * it saw a status first. The statuses that were there when the package first looked keep the start of the package
 * (CancellationStart::at()). One taken out is forgotten, so added again it starts anew.
 *
 * Only notice() records a change: a queue worker may still run with the settings of before. What it has not seen yet has no start.
 */
final class CancelledStatusStarts
{
    /** The source key of a plain list, which holds for every order source. */
    private const ANY = '*';

    /** Stored for a status that has the start of the package. */
    private const FIRST = '';

    public function __construct(private readonly CheckpointRepository $checkpoints, private readonly Settings $settings, private readonly Clock $clock)
    {
    }

    /** Compares the setting with what was seen last. */
    public function notice(Connection $connection): void
    {
        $seen = $this->seen($connection);

        if ($seen === null || $this->next($connection, $seen) != $seen) {
            $this->store($connection, true);
        }
    }

    /** When the status was first seen as a cancelled one of the source, at least `$package`; null when it was not yet. */
    public function of(Connection $connection, string $source, int $status, \DateTimeImmutable $package): ?\DateTimeImmutable
    {
        $seen = $this->known($connection);
        $at = $seen[$source][$status] ?? $seen[self::ANY][$status] ?? null;

        return is_string($at) ? self::later($package, $at) : null;
    }

    /** The latest start of any status of the source. */
    public function latest(Connection $connection, string $source, \DateTimeImmutable $package): \DateTimeImmutable
    {
        $seen = $this->known($connection);

        return array_reduce([...array_values($seen[$source] ?? []), ...array_values($seen[self::ANY] ?? [])], self::later(...), $package);
    }

    private static function later(\DateTimeImmutable $start, string $at): \DateTimeImmutable
    {
        return $at === self::FIRST ? $start : max($start, new \DateTimeImmutable($at));
    }

    /** @return array<array-key, array<array-key, string>> what was seen last; the setting as it is when nothing was yet */
    private function known(Connection $connection): array
    {
        return $this->seen($connection) ?? $this->store($connection, false);
    }

    /** @return array<array-key, array<array-key, string>>|null by source and status */
    private function seen(Connection $connection): ?array
    {
        return $this->checkpoints->get(self::scope($connection))?->cursor['sources'] ?? null;
    }

    /** @return array<array-key, array<array-key, string>> */
    private function store(Connection $connection, bool $changes): array
    {
        // Another worker may have stored it since: decided again under the lock.
        return $this->checkpoints->locked(self::scope($connection), function ($current) use ($connection, $changes): ?array {
            $seen = $current->cursor['sources'] ?? null;

            return $seen !== null && !$changes ? null : ['sources' => $this->next($connection, $seen)];
        })->cursor['sources'];
    }

    /**
     * @param array<array-key, array<array-key, string>>|null $seen
     * @return array<array-key, array<array-key, string>>
     */
    private function next(Connection $connection, ?array $seen): array
    {
        $setting = (array) $this->settings->get($connection, 'orders.cancelled_statuses', []);
        $list = array_is_list($setting);
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $next = [];

        // A source seen on its own keeps its starts when the setting becomes one list for all.
        foreach ($list ? array_unique([self::ANY, ...array_map('strval', array_keys($seen ?? []))]) : array_keys($setting) as $source) {
            foreach ((array) ($list ? $setting : $setting[$source]) as $status) {
                $status = is_scalar($status) ? trim((string) $status) : '';

                if ($status !== '') {
                    $next[$source][$status] = $seen === null ? self::FIRST : ($seen[$source][$status] ?? $seen[self::ANY][$status] ?? $now);
                }
            }
        }

        return $next;
    }

    private static function scope(Connection $connection): CheckpointScope
    {
        return new CheckpointScope(aFinaEfakturaServiceProvider::SOURCE . '/refunds', 'cancelled_statuses', $connection->id(), '', $connection->environment());
    }
}
