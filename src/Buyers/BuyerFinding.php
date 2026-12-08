<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Buyers;

/**
 * Something about the buyer the caller may have to raise as a review. `peppolOnly`: only when the invoice is expected
 * to go through Peppol (EF04's eligibility decides). `fields` names the fields, never their values.
 */
final readonly class BuyerFinding
{
    /** @param list<string> $fields */
    public function __construct(public string $code, public array $fields, public bool $peppolOnly = false)
    {
    }
}
