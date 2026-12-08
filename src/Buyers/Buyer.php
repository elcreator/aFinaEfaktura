<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Buyers;

/**
 * The buyer of an order as efaktura.sk's invoice takes it: the whole `customer` object (spec §7.1, A.6), plus what the
 * tax and Peppol steps need to know about it. `customer` is personal data: it goes into the request and nowhere else.
 */
final readonly class Buyer
{
    /**
     * @param array<string, mixed> $customer
     * @param list<BuyerFinding> $findings
     */
    public function __construct(
        public array $customer,
        public bool $isCompany,
        public ?string $country,
        public BuyerIds $ids,
        public array $findings = [],
    ) {
    }

    /** @return list<string> the codes of the findings */
    public function findingCodes(): array
    {
        return array_map(static fn (BuyerFinding $f) => $f->code, $this->findings);
    }
}
