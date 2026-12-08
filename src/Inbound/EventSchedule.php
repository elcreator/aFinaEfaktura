<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Inbound;

use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * When the poller reads efaktura.sk's Peppol event list next (the cursor's `next_at`). The list is read daily while no
 * invoice waits for its report and every `poll.events_minutes` while one does; an invoice that starts waiting (sent,
 * or confirmed SENT) brings a later daily read forward to now + `poll.events_minutes` at once, in its caller's
 * transaction.
 */
final class EventSchedule
{
    public function __construct(private readonly CheckpointRepository $checkpoints, private readonly Settings $settings, private readonly Clock $clock)
    {
    }

    public static function scope(Connection $connection, string $stream = 'events'): CheckpointScope
    {
        return new CheckpointScope(aFinaEfakturaServiceProvider::SOURCE . '/' . $connection->id() . '/poll', $stream, $connection->id(), '', $connection->environment());
    }

    public static function minutes(Settings $settings, Connection $connection): int
    {
        return max(1, (int) $settings->get($connection, 'poll.events_minutes', 60));
    }

    /** `next_at` = min(current, now + poll.events_minutes); a list never read yet is due already. */
    public function awaited(Connection $connection): void
    {
        $scope = self::scope($connection);

        if (!is_string($this->checkpoints->get($scope)?->cursor['next_at'] ?? null)) {
            return;
        }

        $by = $this->clock->now()->modify('+' . self::minutes($this->settings, $connection) . ' minutes');
        $this->checkpoints->locked($scope, static function (Checkpoint $checkpoint) use ($by): ?array {
            $next = SentDocuments::time(is_string($checkpoint->cursor['next_at'] ?? null) ? $checkpoint->cursor['next_at'] : null);

            return $next !== null && $next > $by ? ['next_at' => SentDocuments::utc($by)] + $checkpoint->cursor : null;
        });
    }
}
