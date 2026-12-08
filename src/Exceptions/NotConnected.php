<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/** An OAuth connection without an authorization yet (or one of a client registered since): Connect it first. */
final class NotConnected extends EfakturaException
{
    public const CODE = 'NOT_CONNECTED';

    public function __construct(string $message = 'The efaktura.sk connection is not connected yet: press Connect on its card in aFina > Connections.')
    {
        parent::__construct(self::CODE, $message);
    }

    public function retryable(): bool
    {
        return false;
    }
}
