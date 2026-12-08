<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * The order cannot be handed to efaktura.sk as it is (routing, buyer, lines or a mapping), and sending it again will
 * not help until the operator changes something: a permanent failure with the remedy of its code. Nothing was sent.
 * Messages name fields and mapping keys, never the buyer's data.
 */
final class OrderRefused extends EfakturaException
{
    public const ROUTING_AMBIGUOUS = 'ROUTING_AMBIGUOUS';
    public const BUYER_NAME_MISSING = 'BUYER_NAME_MISSING';
    public const COUNTRY_UNKNOWN = 'COUNTRY_UNKNOWN';
    public const LINE_NAME_MISSING = 'LINE_NAME_MISSING';
    public const LINE_QUANTITY_INVALID = 'LINE_QUANTITY_INVALID';
    public const MAPPING_INVALID = 'MAPPING_INVALID';

    public function retryable(): bool
    {
        return false;
    }
}
