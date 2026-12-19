<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Tax;

use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\OrderTotals;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFinaEfaktura\Buyers\Buyer;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Mappings\EfakturaMappings;
use Elcreator\aFinaEfaktura\Mappings\MappingDomains;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * VAT of an invoice as the shop stored it and the merchant mapped it (spec §9). The package computes no tax and
 * decides no treatment; where neither gives an answer it refuses with a code. It never falls back to 0 %: a 0 the
 * shop or a mapping names is an explicit value, and the builder itself writes 0 only for a seller without VAT, a
 * zero-rated treatment (reverse charge, exempt) and the rounding line.
 *
 * A line's rate, first found wins:
 * 1. the mapping `code:<tax code>` (before the shop's rate is even read, so a broken stored rate cannot hide it);
 * 2. the mapping `rate:<shop rate>` (translates a shop rate);
 * 3. the shop's rate as stored;
 * 4. the mapping `*`.
 *
 * Shipping: `rate:<shipping rate>`, the shipping rate, the mapping `shipping`, then `*`. Every rate must be one of
 * `tax.allowed_rates`.
 */
final class TaxResolver
{
    public function __construct(private readonly EfakturaMappings $mappings, private readonly Settings $settings)
    {
    }

    /**
     * The mapped treatment for the buyer's billing country (`country:<ISO>`, then `*`); standard without a mapping. For a
     * Slovak buyer whose goods go abroad `delivery:<ISO>` comes first.
     *
     * @throws OrderRefused TAX_TREATMENT_UNKNOWN, TAX_SCENARIO_UNSUPPORTED, REVERSE_CHARGE_NO_VAT_ID, EXEMPTION_REASON_MISSING, MAPPING_INVALID
     */
    public function treatment(Connection $connection, OrderSnapshot $order, Buyer $buyer, SellerFacts $seller): TaxTreatment
    {
        $country = $buyer->country;
        $key = $country === null ? null : "country:{$country}";
        $delivery = $country === 'SK' ? BuyerPayload::deliveryCountry($order, (array) $this->settings->get($connection, 'buyers.country_map', [])) : null;
        $value = null;

        if ($delivery !== null && $delivery !== '' && $delivery !== 'SK') {
            $value = $this->mappings->value($connection, MappingDomains::TAX_TREATMENT, [MappingDomains::DELIVERY . $delivery], $order->source, false);
        }

        if ($value !== null) {
            $key = MappingDomains::DELIVERY . $delivery;
        } elseif ($key !== null) {
            $value = $this->mappings->value($connection, MappingDomains::TAX_TREATMENT, [$key], $order->source, false);
        }

        if ($value === null) {
            $value = $this->mappings->value($connection, MappingDomains::TAX_TREATMENT, [MappingQuery::WILDCARD], $order->source, false);
            $key = MappingQuery::WILDCARD;
        }

        if ($value === null) {
            return new TaxTreatment();
        }

        $token = (string) $value['tax_treatment'];
        $where = MappingDomains::TAX_TREATMENT . ' ' . $key;
        $kind = $this->kinds($connection)[$token] ?? throw new OrderRefused(OrderRefused::TAX_TREATMENT_UNKNOWN,
            "The mapping {$where} names the tax treatment {$token}, which tax.treatments does not classify.");
        $reason = isset($value['exemption_reason']) ? trim((string) $value['exemption_reason']) : null;
        $treatment = new TaxTreatment($kind, $token, $reason === '' ? null : $reason, $key);

        if ($seller->vatPayer === false && in_array($kind, [TaxTreatment::REVERSE_CHARGE, TaxTreatment::OSS], true)) {
            throw new OrderRefused(OrderRefused::TAX_SCENARIO_UNSUPPORTED, "The mapping {$where} asks for {$kind}, but the seller is not a VAT payer.");
        }

        if ($kind === TaxTreatment::OSS && ($country === null || $country === 'SK')) {
            throw new OrderRefused(OrderRefused::TAX_SCENARIO_UNSUPPORTED, "The mapping {$where} asks for OSS, but the buyer's billing country is "
                . ($country === null ? 'not known' : 'Slovakia') . '.');
        }

        if ($kind === TaxTreatment::REVERSE_CHARGE && $buyer->ids->icDph === null) {
            throw new OrderRefused(OrderRefused::REVERSE_CHARGE_NO_VAT_ID, "The mapping {$where} asks for reverse charge, but the buyer has no VAT id on the order.");
        }

        if ($treatment->zeroRated() && $treatment->exemptionReason === null) {
            throw new OrderRefused(OrderRefused::EXEMPTION_REASON_MISSING, "The mapping {$where} asks for {$kind}, which needs an exemption_reason, and gives none.");
        }

        return $treatment;
    }

    /**
     * Whether the order's prices include VAT: each line's flag, else the totals', else `tax.prices_include_tax_default`.
     * One document has one price mode, so lines that disagree are refused.
     *
     * @throws OrderRefused PRICE_MODE_UNKNOWN, PRICE_MODE_MIXED
     */
    public function pricesIncludeTax(Connection $connection, OrderSnapshot $order): bool
    {
        $modes = [];

        foreach ($order->lines as $line) {
            $mode = $this->lineIncludesTax($connection, $order, $line);

            if ($mode === null) {
                throw new OrderRefused(OrderRefused::PRICE_MODE_UNKNOWN, "Line {$line->lineKey} does not say whether its price includes VAT, and tax.prices_include_tax_default is not set.");
            }

            $modes[$mode ? 'gross' : 'net'][] = $line->lineKey;
        }

        if (count($modes) > 1) {
            throw new OrderRefused(OrderRefused::PRICE_MODE_MIXED, 'Some lines have prices with VAT (' . implode(', ', array_slice($modes['gross'], 0, 5))
                . ') and some without (' . implode(', ', array_slice($modes['net'], 0, 5)) . '); one efaktura.sk invoice has one price mode.');
        }

        if ($modes === []) {
            return $this->defaultIncludesTax($connection, $order) ?? throw new OrderRefused(OrderRefused::PRICE_MODE_UNKNOWN, 'The order does not say whether its prices include VAT, and tax.prices_include_tax_default is not set.');
        }

        return array_key_first($modes) === 'gross';
    }

    /** The price mode of one line: its own flag, else the totals', else the setting; null when none says. */
    public function lineIncludesTax(Connection $connection, OrderSnapshot $order, OrderLine $line): ?bool
    {
        return $line->pricesIncludeTax ?? $this->defaultIncludesTax($connection, $order);
    }

    /** @throws OrderRefused MAPPING_INVALID (none found), INVALID_VAT_RATE */
    public function lineRate(Connection $connection, OrderLine $line, string $source): string
    {
        $code = $line->taxCode === null ? '' : trim($line->taxCode);

        return $this->resolve($connection, $source, "line {$line->lineKey}", $line->taxRate, $code === '' ? [] : ["code:{$code}"], []);
    }

    /** Whether any line has a VAT rate above 0 %; a rate nobody can tell counts as none. */
    public function chargesVat(Connection $connection, OrderSnapshot $order): bool
    {
        foreach ($order->lines as $line) {
            try {
                if ((float) $this->lineRate($connection, $line, $order->source) > 0) {
                    return true;
                }
            } catch (OrderRefused) {
                // Refused when the invoice is built.
            }
        }

        return false;
    }

    /** @throws OrderRefused MAPPING_INVALID (none found), INVALID_VAT_RATE */
    public function shippingRate(Connection $connection, ?OrderTotals $totals, string $source): string
    {
        return $this->resolve($connection, $source, 'shipping', $totals?->shippingTaxRate, [], ['shipping']);
    }

    /**
     * The 0 % the builder writes itself (a seller without VAT, a zero-rated treatment, the rounding line), still
     * one of `tax.allowed_rates`.
     *
     * @throws OrderRefused INVALID_VAT_RATE
     */
    public function zeroRate(Connection $connection, string $what): string
    {
        return $this->allowed($connection, '0', $what);
    }

    /** `tax.price_mode`: `order` (as the order stores its prices) or `net` (only prices without VAT). */
    public function netOnly(Connection $connection): bool
    {
        return $this->settings->get($connection, 'tax.price_mode', 'order') === 'net';
    }

    /**
     * @param list<string> $before exact keys tried before the shop's rate (its `rate:` key is added after them)
     * @param list<string> $after exact keys tried after the shop's rate, before `*`
     */
    private function resolve(Connection $connection, string $source, string $what, ?string $shopRate, array $before, array $after): string
    {
        $rate = null;
        $mapped = $this->mappings->value($connection, MappingDomains::VAT_RATE, self::keys($before), $source, false);

        if ($mapped === null && $shopRate !== null && trim($shopRate) !== '') {
            $rate = MappingDomains::rate($shopRate) ?? throw new OrderRefused(OrderRefused::INVALID_VAT_RATE, "The VAT rate of {$what} in the order is not a percentage.");
            $before[] = "rate:{$rate}";
            $mapped = $this->mappings->value($connection, MappingDomains::VAT_RATE, self::keys(["rate:{$rate}"]), $source, false);
        }

        if ($mapped === null && $rate === null) {
            $mapped = $this->mappings->value($connection, MappingDomains::VAT_RATE, self::keys([...$after, MappingQuery::WILDCARD]), $source, false);
        }

        if ($mapped !== null) {
            $rate = MappingDomains::rate($mapped['vat_rate'] ?? null) ?? throw new OrderRefused(OrderRefused::INVALID_VAT_RATE, "The VAT rate mapped for {$what} is not a percentage.");
        }

        if ($rate === null) {
            $keys = implode(', ', array_map(static fn (string $k) => MappingDomains::VAT_RATE . ' ' . $k, self::keys([...$before, ...$after, MappingQuery::WILDCARD])));

            throw new OrderRefused(OrderRefused::MAPPING_INVALID, "No VAT rate for {$what}: the order stores none and no mapping gives one (add one of {$keys}).");
        }

        return $this->allowed($connection, $rate, $what);
    }

    private function allowed(Connection $connection, string $rate, string $what): string
    {
        $allowed = MappingDomains::forConnection($connection, $this->settings)->allowedRates();

        if (!in_array($rate, $allowed, true)) {
            throw new OrderRefused(OrderRefused::INVALID_VAT_RATE, "The VAT rate {$rate} % of {$what} is not one of tax.allowed_rates ("
                . ($allowed === [] ? 'none configured' : implode(', ', $allowed)) . ').');
        }

        return $rate;
    }

    /** @return array<string, string> token => kind, only known kinds */
    private function kinds(Connection $connection): array
    {
        $map = $this->settings->get($connection, 'tax.treatments', []);

        return is_array($map) ? array_filter(array_map(static fn ($k) => is_string($k) ? $k : '', $map), static fn (string $k) => in_array($k, TaxTreatment::KINDS, true)) : [];
    }

    private function defaultIncludesTax(Connection $connection, OrderSnapshot $order): ?bool
    {
        $setting = $this->settings->get($connection, 'tax.prices_include_tax_default');

        return $order->totals?->pricesIncludeTax ?? (is_bool($setting) ? $setting : null);
    }

    /**
     * The keys the domain accepts (a tax code with other characters cannot be mapped), without repeats.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    private static function keys(array $keys): array
    {
        return array_values(array_unique(array_filter($keys, static fn (string $k) => preg_match(MappingDomains::KEYS[MappingDomains::VAT_RATE], $k) === 1)));
    }
}
