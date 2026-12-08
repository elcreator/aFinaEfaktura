<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Peppol;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Exceptions\SendDeferred;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * When a Peppol invoice may be created and sent (spec §10.3 step 5, A.26):
 *
 * - no new Peppol invoice after `send.cutoff_local` (23:30 in Bratislava) or before 00:05: it waits until 00:05, so
 *   the invoice is issued and sent on one day;
 * - from 2027-01-01 efaktura.sk sends only an invoice issued today (in Bratislava): an unsent invoice of another day
 *   is SEND_DAY_MISSED before anything is sent (never cancelled or issued again automatically).
 */
final class SendWindow
{
    /** The first day of the same-day rule (A.26). */
    public const SAME_DAY_FROM = '2027-01-01';
    public const RESUME_TIME = '00:05';

    public function __construct(private readonly Settings $settings, private readonly Clock $clock)
    {
    }

    /** @throws SendDeferred after the cut-off, or before 00:05 */
    public function beforeCreate(Connection $connection): void
    {
        $zone = $this->settings->timeZone($connection);
        $now = $this->clock->now()->setTimezone($zone);
        $cutoff = (string) $this->settings->get($connection, 'send.cutoff_local', '23:30');
        $time = $now->format('H:i');

        if (preg_match('~^([01]\d|2[0-3]):([0-5]\d)$~', $cutoff) !== 1 || ($time >= self::RESUME_TIME && $time < $cutoff)) {
            return;
        }

        $resume = ($time < self::RESUME_TIME ? $now : $now->modify('+1 day'))->setTime(0, 5);

        throw new SendDeferred("It is {$time} in {$zone->getName()}, outside " . self::RESUME_TIME . "–{$cutoff}: the Peppol invoice is issued at " . self::RESUME_TIME
            . ' so it is sent on the day of its issue.', max(1, $resume->getTimestamp() - $now->getTimestamp()));
    }

    /** Whether an unsent invoice of `$issueDate` may no longer be sent (from 2027-01-01: issued on another day). */
    public function dayMissed(Connection $connection, string $issueDate): bool
    {
        $today = $this->today($connection);

        return $today >= self::SAME_DAY_FROM && $issueDate !== $today;
    }

    public function today(Connection $connection): string
    {
        return $this->clock->now()->setTimezone($this->settings->timeZone($connection))->format('Y-m-d');
    }
}
