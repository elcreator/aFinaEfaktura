<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Inbound;

/**
 * A time efaktura.sk gives (a webhook's `timestamp`, an event's time): RFC 3339 with a zone (`Z` or an offset) and
 * an optional fraction, a real calendar date. Anything else is no time at all: nothing stands in for it.
 */
final class ProviderTime
{
    private const PATTERN = '~^(\d{4})-(\d{2})-(\d{2})[Tt ](\d{2}):(\d{2}):(\d{2})(?:\.\d{1,9})?(Z|z|[+\-]\d{2}:\d{2})$~D';

    public static function parse(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || preg_match(self::PATTERN, trim($value), $m) !== 1) {
            return null;
        }

        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) {
            return null;
        }

        try {
            return (new \DateTimeImmutable(trim($value)))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }
}
