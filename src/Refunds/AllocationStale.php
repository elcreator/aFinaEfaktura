<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

/** A confirmed allocation no longer fits the invoice as it is now: thrown inside the reservation, which then stores nothing. */
final class AllocationStale extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("The confirmed allocation no longer fits the invoice ({$reason}).");
    }
}
