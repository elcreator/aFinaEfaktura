<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * The order cannot be handed to efaktura.sk as it is (routing, buyer, lines, tax or a mapping), and sending it again will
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

    // Tax and the invoice (EF04, spec §9, §10.2).
    public const VAT_STATUS_UNKNOWN = 'VAT_STATUS_UNKNOWN';
    public const INVALID_VAT_RATE = 'INVALID_VAT_RATE';
    public const PRICE_MODE_UNKNOWN = 'PRICE_MODE_UNKNOWN';
    public const PRICE_MODE_MIXED = 'PRICE_MODE_MIXED';
    public const PRICE_MISSING = 'PRICE_MISSING';
    public const DISCOUNT_MIXED_RATES = 'DISCOUNT_MIXED_RATES';
    public const DISCOUNT_UNCONVERTIBLE = 'DISCOUNT_UNCONVERTIBLE';
    public const EXCHANGE_RATE_REQUIRED = 'EXCHANGE_RATE_REQUIRED';
    public const REVERSE_CHARGE_NO_VAT_ID = 'REVERSE_CHARGE_NO_VAT_ID';
    public const EXEMPTION_REASON_MISSING = 'EXEMPTION_REASON_MISSING';
    public const TAX_SCENARIO_UNSUPPORTED = 'TAX_SCENARIO_UNSUPPORTED';
    public const TAX_TREATMENT_UNKNOWN = 'TAX_TREATMENT_UNKNOWN';
    public const DELIVERY_DATE_UNKNOWN = 'DELIVERY_DATE_UNKNOWN';
    public const LINE_AMOUNT_INVALID = 'LINE_AMOUNT_INVALID';
    public const PAYLOAD_HOOK_INVALID = 'PAYLOAD_HOOK_INVALID';

    // The order and the payment of a delivery (EF05, spec §10.3, §12.1).
    public const ORDER_SOURCE_MISSING = 'ORDER_SOURCE_MISSING';
    public const ORDER_NOT_FOUND = 'ORDER_NOT_FOUND';
    public const ORDER_DELETED = 'ORDER_DELETED';
    public const ORDER_CANCELLED = 'ORDER_CANCELLED';
    public const ORDER_ENVIRONMENT_MISMATCH = 'ORDER_ENVIRONMENT_MISMATCH';
    public const MINIMISATION_POLICY_MISSING = 'MINIMISATION_POLICY_MISSING';
    public const PAYMENT_ALLOCATION_UNKNOWN = 'PAYMENT_ALLOCATION_UNKNOWN';
    public const CURRENCY_MISMATCH = 'CURRENCY_MISMATCH';

    public function retryable(): bool
    {
        return false;
    }
}
