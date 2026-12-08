<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Buyers;

use Elcreator\aFina\Commerce\OrderCustomer;

/**
 * The buyer's company ids as efaktura.sk's `customer` takes them (A.6), each from its own field of the snapshot (K44,
 * EKR-3):
 *
 * - `ico` is the IČO (`companyId`), sent only as 8 digits;
 * - `dic` is the DIČ (`taxId`) without a letter prefix. A tax id with a two-letter prefix is a VAT id typed into the
 *   DIČ field: it is no DIČ, and it goes as `ic_dph` when the order has no VAT id; two different Slovak VAT ids
 *   on one buyer are a mismatch;
 * - `ic_dph` is the VAT id (`vatId`).
 *
 * The IČO never stands in for the DIČ (Peppol routes by DIČ, A.20). The DIČ is taken from an `SK<10 digits>` IČ DPH
 * only when `buyers.derive_dic_from_vat` is on (owner decision 5: never by default), and then marked as derived.
 */
final readonly class BuyerIds
{
    public const FIELDS = ['ico', 'dic', 'ic_dph'];

    /** A Slovak IČ DPH, with the DIČ as its digits. */
    public const SK_VAT_ID = '~^SK(\d{10})$~';

    public function __construct(
        public ?string $ico = null,
        public ?string $dic = null,
        public ?string $icDph = null,
        public bool $dicDerived = false,
        public bool $icoInvalid = false,
        public ?string $taxIdAsVatId = null,
    ) {
    }

    public static function of(?OrderCustomer $customer, bool $deriveDic = false): self
    {
        if ($customer === null) {
            return new self();
        }

        $companyId = OrderCustomer::identifier($customer->companyId);
        $taxId = OrderCustomer::identifier($customer->taxId);
        $vatId = OrderCustomer::vatIdentifier($customer->vatId);

        $ico = $companyId !== null && preg_match('~^\d{8}$~', $companyId) === 1 ? $companyId : null;
        $prefixed = $taxId !== null && preg_match('~^[A-Za-z]{2}~', $taxId) === 1;
        $dic = $prefixed ? null : $taxId;
        $icDph = $vatId ?? ($prefixed ? OrderCustomer::vatIdentifier($taxId) : null);
        $derived = false;

        if ($deriveDic && $dic === null && $icDph !== null && preg_match(self::SK_VAT_ID, $icDph, $m) === 1) {
            $dic = $m[1];
            $derived = true;
        }

        return new self($ico, $dic, $icDph, $derived, $companyId !== null && $ico === null, $prefixed ? OrderCustomer::vatIdentifier($taxId) : null);
    }

    /**
     * Whether the ids disagree: the tax id field holds another VAT id than the VAT id field (any country, compared
     * without spaces, dashes and dots and case-blind), or the DIČ differs from the digits of a Slovak IČ DPH. Only a
     * Slovak IČ DPH carries the DIČ.
     */
    public function mismatched(): bool
    {
        if ($this->taxIdAsVatId !== null && $this->icDph !== null && self::comparable($this->taxIdAsVatId) !== self::comparable($this->icDph)) {
            return true;
        }

        return $this->dic !== null && $this->icDph !== null && preg_match(self::SK_VAT_ID, $this->icDph, $m) === 1 && $m[1] !== $this->dic;
    }

    private static function comparable(string $vatId): string
    {
        return strtoupper((string) preg_replace('~[\s.\-]+~u', '', $vatId));
    }

    /** @return array<string, string> the fields to send */
    public function toPayload(): array
    {
        return array_filter(array_combine(self::FIELDS, [$this->ico, $this->dic, $this->icDph]), static fn ($v) => $v !== null);
    }
}
