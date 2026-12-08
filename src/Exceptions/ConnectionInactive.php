<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * The connection is not in use (paused, disabled, waiting for Connect, needing new credentials or failing its
 * check): nothing was sent. Waits until the owner fixes the connection.
 */
final class ConnectionInactive extends EfakturaException
{
    public const CODE = 'CONNECTION_NOT_ACTIVE';

    public function __construct(public readonly string $status)
    {
        parent::__construct(self::CODE, "The efaktura.sk connection is {$status}; nothing was sent.");
    }

    public function retryable(): bool
    {
        return false;
    }
}
