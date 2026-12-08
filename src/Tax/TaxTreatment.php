<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Tax;

/**
 * The treatment of a whole invoice (spec §9.3): the `efaktura.tax_treatment` mapping for the buyer's country, with
 * the meaning `tax.treatments` gives its token. `token` goes on every line as `tax_treatment`, `exemptionReason` on
 * the document as `exemption_reason`; without a mapping there is neither and the kind is standard.
 */
final readonly class TaxTreatment
{
    public const STANDARD = 'standard';
    public const REVERSE_CHARGE = 'reverse_charge';
    public const EXEMPT = 'exempt';
    public const OSS = 'oss';

    public const KINDS = [self::STANDARD, self::REVERSE_CHARGE, self::EXEMPT, self::OSS];

    /** @param string|null $mappedBy the mapping key it came from (`country:DE`, `*`) */
    public function __construct(
        public string $kind = self::STANDARD,
        public ?string $token = null,
        public ?string $exemptionReason = null,
        public ?string $mappedBy = null,
    ) {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('A tax treatment is one of ' . implode(', ', self::KINDS) . '.');
        }
    }

    /** Every line at 0 %, priced without VAT: reverse charge and exempt supplies. */
    public function zeroRated(): bool
    {
        return $this->kind === self::REVERSE_CHARGE || $this->kind === self::EXEMPT;
    }
}
