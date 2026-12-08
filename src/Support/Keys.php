<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Support;

/** Operation keys, references and lock names that fit 191 bytes (spec §18.1). */
final class Keys
{
    public const MAX = 191;

    /** Unchanged up to MAX bytes; a longer key keeps its readable start and a SHA-256 of the whole, never cut. */
    public static function bounded(string $key): string
    {
        return strlen($key) <= self::MAX ? $key : substr($key, 0, self::MAX - 35) . '/h-' . substr(hash('sha256', $key), 0, 32);
    }
}
