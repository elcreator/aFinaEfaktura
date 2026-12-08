<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/** HTTP 409 `CONFLICT`: an `Idempotency-Key` reused with another body or still in flight, or a taken number.
 * The caller decides (spec §18.2): the package never sends its own number, so a create retries after a pause and
 * then recovers. */
final class Conflict extends EfakturaException
{
    public const CODE = 'CONFLICT';

    public function __construct(string $message, array $secrets = [])
    {
        parent::__construct(self::CODE, $message, 409, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }
}
