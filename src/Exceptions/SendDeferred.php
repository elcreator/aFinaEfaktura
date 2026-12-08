<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * A Peppol invoice is not created after `send.cutoff_local` (spec §10.3 step 5): it could not be sent the same day,
 * and from 2027 the send day must be the issue day (A.26). A deferred wait of the kernel until 00:05 in Bratislava,
 * which costs no attempt (a park's `until` is its expiry, not a wake time).
 */
final class SendDeferred extends EfakturaException
{
    public const CODE = 'SEND_CUTOFF';

    public function __construct(string $message, public readonly int $retryAfterSeconds)
    {
        parent::__construct(self::CODE, $message);
    }

    public function retryable(): bool
    {
        return true;
    }
}
