<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * 429 `API_LIMIT_EXCEEDED`: the organisation's monthly calls are used up until the next month (Europe/Bratislava).
 * `retryAfterSeconds` runs to the 1st of the next month, 00:05 local time.
 */
final class QuotaExhausted extends EfakturaException
{
    public const CODE = 'QUOTA_EXHAUSTED';

    public function __construct(public readonly int $retryAfterSeconds, string $message)
    {
        parent::__construct(self::CODE, $message, 429);
    }

    public function retryable(): bool
    {
        return true;
    }
}
