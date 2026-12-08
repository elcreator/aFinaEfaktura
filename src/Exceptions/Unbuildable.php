<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * The current order no longer builds the invoice (lines, mappings, tax, buyer) while an earlier create may have
 * landed: the exporter recovers that create from its intent alone. Carries the build error's code, never its values.
 */
final class Unbuildable extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, EfakturaException $previous)
    {
        parent::__construct("The order no longer builds an invoice ({$errorCode}).", 0, $previous);
    }
}
