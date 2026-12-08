<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * The Peppol recipient could not be looked up (efaktura.sk said `lookup_unavailable`, or failed): the delivery waits
 * and asks again, within `peppol.lookup_retry_minutes` of the first failure (spec §11.2). A deferred wait of the
 * kernel, which costs no attempt. Nothing is issued meanwhile.
 */
final class LookupDeferred extends EfakturaException
{
    public const CODE = 'PEPPOL_LOOKUP_UNAVAILABLE';

    public const RETRY_SECONDS = 300;

    /** @param \DateTimeImmutable $firstTriedAt the start of this delivery's window, for the caller to keep and pass again */
    public function __construct(string $message, public readonly \DateTimeImmutable $firstTriedAt, public readonly int $retryAfterSeconds = self::RETRY_SECONDS)
    {
        parent::__construct(self::CODE, $message);
    }

    public function retryable(): bool
    {
        return true;
    }
}
