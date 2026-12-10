<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Support;

/**
 * Who did an operator action (spec §23): `manager:<id>`, `mcp:<id>` or `console:<id>`, at most 64 bytes, never an
 * e-mail address or a name with spaces.
 */
final class Actor
{
    public const PATTERN = '~^(manager|mcp|console):[A-Za-z0-9_.\-]{1,48}$~';

    /** The actor, trimmed; refused when it is not of the form above. */
    public static function check(string $actor): string
    {
        $actor = trim($actor);

        if (preg_match(self::PATTERN, $actor) !== 1) {
            throw new \InvalidArgumentException(Lang::get('operator_actor_invalid'));
        }

        return $actor;
    }
}
