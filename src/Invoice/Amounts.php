<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Invoice;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Mappings\MappingDomains;

/**
 * Exact integer arithmetic on minor units for invoice lines: quantities and rates are decimal strings, so no float
 * and no bcmath (not required by the package). Rounding is half away from zero.
 *
 * total() predicts the invoice total efaktura.sk computes from the items: each item is round(quantity × price); with
 * prices without VAT (`unit_price`) plus round(item × rate / 100) per item, with prices with VAT
 * (`unit_price_gross`) nothing more. Whether efaktura.sk rounds per item or per rate summary is unverified (fake
 * switch `vat_rounding`, docs/efaktura-api-notes.md); EF05 compares efaktura.sk's total after creation.
 */
final class Amounts
{
    public const QUANTITY_PATTERN = '~^\d{1,12}(?:\.\d{1,6})?$~';

    public const NET = 'unit_price';
    public const GROSS = 'unit_price_gross';

    private const RATE_SCALE = 10000;

    /** round(quantity × unit price) in minor units. */
    public static function times(int $unitMinor, string $quantity): int
    {
        $quantity = trim($quantity);

        if (preg_match(self::QUANTITY_PATTERN, $quantity) !== 1) {
            throw new OrderRefused(OrderRefused::LINE_AMOUNT_INVALID, 'An item quantity is not a decimal number with at most 6 places.');
        }

        [$whole, $fraction] = array_pad(explode('.', $quantity), 2, '');
        $fraction = rtrim($fraction, '0');

        return self::divRound(self::multiply($unitMinor, (int) ($whole . $fraction)), 10 ** strlen($fraction));
    }

    /** round(amount × rate / 100), the VAT of a net amount. */
    public static function vat(int $netMinor, string $rate): int
    {
        return self::divRound(self::multiply($netMinor, self::scaledRate($rate)), 100 * self::RATE_SCALE);
    }

    /** round(gross / (1 + rate / 100)), the net part of a gross amount. */
    public static function netOf(int $grossMinor, string $rate): int
    {
        return self::divRound(self::multiply($grossMinor, 100 * self::RATE_SCALE), 100 * self::RATE_SCALE + self::scaledRate($rate));
    }

    /**
     * The total efaktura.sk computes from the items, in minor units of `$currency`. Each item must carry the price
     * key of the document's mode and only that one.
     *
     * @param list<mixed> $items payload items (`quantity`, `unit_price` or `unit_price_gross`, `vat_rate`)
     * @param bool $gross the document's `prices_include_vat`
     */
    public static function total(array $items, string $currency, bool $gross): int
    {
        $total = 0;
        $key = $gross ? self::GROSS : self::NET;
        $other = $gross ? self::NET : self::GROSS;

        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new OrderRefused(OrderRefused::LINE_AMOUNT_INVALID, 'An invoice item is not an object.');
            }

            if (!array_key_exists($key, $item) || array_key_exists($other, $item)) {
                throw new OrderRefused(OrderRefused::LINE_AMOUNT_INVALID, "An invoice item does not carry its price as {$key} alone, as the document's price mode needs.");
            }

            $amount = self::times(self::minor($item[$key], $currency), (string) ($item['quantity'] ?? ''));
            $total = self::add($total, $gross ? $amount : self::add($amount, self::vat($amount, (string) ($item['vat_rate'] ?? ''))));
        }

        return $total;
    }

    /**
     * Per canonical `vat_rate` (integer-like rates become int keys), sorted by rate: what efaktura.sk derives its tax
     * from. `sum` is the items' amounts (net with prices without VAT, gross with prices with VAT); `split` is the
     * VAT rounded per item (net prices) or the tax base taken out per item (gross prices). Rounding per rate summary
     * (fake switch `vat_rounding = document`) depends only on `sum`, so equal `sum` and `split` mean an equal tax
     * either way.
     *
     * @param list<mixed> $items
     * @return array<array-key, array{sum: int, split: int}>
     */
    public static function byRate(array $items, string $currency, bool $gross): array
    {
        $rates = [];
        $key = $gross ? self::GROSS : self::NET;

        foreach ($items as $item) {
            self::total([$item], $currency, $gross);
            $rate = MappingDomains::rate($item['vat_rate'] ?? null) ?? throw new OrderRefused(OrderRefused::INVALID_VAT_RATE, 'An item VAT rate is not a percentage.');
            $amount = self::times(self::minor($item[$key], $currency), (string) ($item['quantity'] ?? ''));
            $split = $gross ? self::netOf($amount, $rate) : self::vat($amount, $rate);
            $rates[$rate] = ['sum' => self::add($rates[$rate]['sum'] ?? 0, $amount), 'split' => self::add($rates[$rate]['split'] ?? 0, $split)];
        }

        ksort($rates, SORT_STRING);

        return $rates;
    }

    /** A decimal amount of the payload in minor units, exactly. */
    public static function minor(mixed $amount, string $currency): int
    {
        try {
            return Money::fromDecimalString(is_int($amount) ? (string) $amount : (is_string($amount) ? trim($amount) : ''), $currency)->amount_minor;
        } catch (MoneyException) {
            throw new OrderRefused(OrderRefused::LINE_AMOUNT_INVALID, "An item price is not an exact {$currency} amount.");
        }
    }

    private static function scaledRate(string $rate): int
    {
        $normalized = MappingDomains::rate($rate) ?? throw new OrderRefused(OrderRefused::INVALID_VAT_RATE, 'An item VAT rate is not a percentage.');
        [$whole, $fraction] = array_pad(explode('.', $normalized), 2, '');

        return (int) $whole * self::RATE_SCALE + (int) str_pad($fraction, 4, '0');
    }

    /** $numerator / $denominator (> 0), rounded half away from zero. */
    private static function divRound(int $numerator, int $denominator): int
    {
        $quotient = intdiv($numerator, $denominator);
        $remainder = $numerator % $denominator;

        if (2 * abs($remainder) >= $denominator) {
            $quotient += $numerator < 0 ? -1 : 1;
        }

        return $quotient;
    }

    private static function multiply(int $a, int $b): int
    {
        return self::exact($a * $b);
    }

    private static function add(int $a, int $b): int
    {
        return self::exact($a + $b);
    }

    /** An int operation that overflowed gives a float. */
    private static function exact(int|float $value): int
    {
        if (!is_int($value)) {
            throw new OrderRefused(OrderRefused::LINE_AMOUNT_INVALID, 'An invoice amount is out of range.');
        }

        return $value;
    }
}
