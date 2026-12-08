<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Tax;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Account\OrganizationSnapshots;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;

/**
 * What the tax step and the Peppol decision know about the seller: whether it is a VAT payer (the connection's
 * `vat_payer`), its country (the organisation snapshot, EF02), its DIČ and the environment.
 */
final readonly class SellerFacts
{
    public function __construct(
        public ?bool $vatPayer,
        public ?string $country,
        public ?string $dic = null,
        public string $environment = 'live',
    ) {
    }

    public static function of(Connection $connection): self
    {
        $config = $connection->config();
        $vatPayer = match ($config['vat_payer'] ?? null) {
            'yes' => true,
            'no' => false,
            default => null,
        };
        $country = OrganizationSnapshots::stored($connection)['country'] ?? null;
        $country = is_string($country) && preg_match('~^[A-Za-z]{2}$~', trim($country)) === 1 ? strtoupper(trim($country)) : null;
        $dic = is_string($config['seller_dic'] ?? null) ? (string) preg_replace('~\s+~', '', $config['seller_dic']) : null;

        return new self($vatPayer, $country, $dic === '' ? null : $dic, $connection->environment());
    }

    /** @throws OrderRefused VAT_STATUS_UNKNOWN when the connection does not say */
    public function requireVatPayer(): bool
    {
        return $this->vatPayer ?? throw new OrderRefused(OrderRefused::VAT_STATUS_UNKNOWN, 'The connection does not say whether the seller is a VAT payer (setting vat_payer).');
    }
}
