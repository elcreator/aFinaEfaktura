<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * The organisation cannot work: 403 `ORG_READ_ONLY` (the plan expired) or a 402 other than missing credit
 * (`SEAT_PAYMENT_FAILED`). Waits until the owner fixes it in efaktura.sk.
 */
final class AccountBlocked extends EfakturaException
{
    public const ORG_READ_ONLY = 'ORG_READ_ONLY';
    public const ACCOUNT_BLOCKED = 'ACCOUNT_BLOCKED';

    public function __construct(string $errorCode, string $message, int $httpStatus, array $secrets = [])
    {
        parent::__construct($errorCode, $message, $httpStatus, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }
}
