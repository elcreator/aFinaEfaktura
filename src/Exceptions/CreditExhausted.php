<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/** HTTP 402 `INSUFFICIENT_CREDIT` on a Peppol send: the plan's sends and the bought credits are used up. */
final class CreditExhausted extends EfakturaException
{
    public const CODE = 'PEPPOL_NO_CREDIT';

    public function __construct(string $message, array $secrets = [])
    {
        parent::__construct(self::CODE, $message, 402, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }
}
