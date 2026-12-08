<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * efaktura.sk's per-minute limit (429 `RATE_LIMITED`), or the client's own gate when the window is nearly spent and
 * resets later than it may wait. Nothing was applied; the request may be sent again after `retryAfterSeconds`.
 */
final class RateLimited extends EfakturaException
{
    public const CODE = 'RATE_LIMITED';

    public function __construct(public readonly int $retryAfterSeconds, string $message, ?int $httpStatus = 429)
    {
        parent::__construct(self::CODE, $message, $httpStatus);
    }

    public function retryable(): bool
    {
        return true;
    }
}
