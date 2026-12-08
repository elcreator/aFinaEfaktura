<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Peppol;

/** The answer to a preflight (A.14): `ready`, else the repair codes efaktura.sk named. */
final readonly class PreflightResult
{
    /** @param list<string> $repair */
    public function __construct(public bool $ready, public array $repair = [])
    {
    }

    /** @param array<array-key, mixed> $data */
    public static function fromApi(array $data): self
    {
        $repair = [];

        foreach ((array) ($data['repair'] ?? []) as $item) {
            $code = is_array($item) ? ($item['code'] ?? null) : $item;
            $code = is_string($code) ? strtoupper(trim((string) preg_replace('~[^A-Za-z0-9]+~', '_', $code), '_')) : '';

            if (preg_match('~^[A-Z][A-Z0-9_]{2,63}$~', $code) === 1 && count($repair) < 20) {
                $repair[] = $code;
            }
        }

        // A missing send_ready is no permission: only an explicit true without repairs is.
        return new self(($data['send_ready'] ?? null) === true && $repair === [], array_values(array_unique($repair)));
    }
}
