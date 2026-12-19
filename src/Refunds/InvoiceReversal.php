<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Events\Money;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Invoice\Amounts;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;

/**
 * The lines of a credit note that takes a whole invoice back: every line of the invoice, discounts, shipping and
 * rounding included, at its own VAT rate and treatment. Only lines the package can repeat exactly are taken, and only
 * when they add up to the invoice's total, tax base and VAT to the minor unit, so anything efaktura.sk shows that the
 * package does not know (a discount of its own, a unit price of more decimals) ends in a review, not in another amount.
 */
final class InvoiceReversal
{
    /**
     * @param array<string, mixed> $original the invoice as efaktura.sk shows it now
     * @param int $sign 1 or -1 (`refunds.amount_sign`): a discount keeps the opposite sign of the goods either way
     * @return list<array<string, mixed>>|null null when the lines cannot be repeated exactly
     */
    public static function items(array $original, IssuedInvoice $current, int $sign): ?array
    {
        $gross = ($original['prices_include_vat'] ?? false) === true;
        $key = $gross ? Amounts::GROSS : Amounts::NET;
        $items = [];

        if (!is_array($original['items'] ?? null) || $original['items'] === [] || ($current->totalMinor ?? 0) <= 0) {
            return null;
        }

        try {
            foreach (array_values($original['items']) as $line) {
                if (!is_array($line) || self::text($line['description'] ?? null) === '' || self::text($line['vat_rate'] ?? null) === '') {
                    return null;
                }

                $items[] = array_filter([
                    'description' => self::text($line['description']),
                    'quantity' => self::text($line['quantity'] ?? null),
                    'unit' => self::text($line['unit'] ?? null),
                    // Through text: a price of more decimals than the currency has is refused, never rounded.
                    $key => self::decimal(Amounts::minor(self::text($line[$key] ?? null), $current->currency), $current->currency),
                    'vat_rate' => self::text($line['vat_rate']),
                    'tax_treatment' => self::text($line['tax_treatment'] ?? null),
                ], static fn (string $v): bool => $v !== '');
            }

            if (!self::adds($items, $current, $gross)) {
                return null;
            }

            return array_map(static fn (array $item): array => array_replace($item,
                [$key => self::decimal($sign * Amounts::minor($item[$key], $current->currency), $current->currency)]), $items);
        } catch (OrderRefused) {
            return null; // a price, quantity or rate that is no exact amount
        }
    }

    /**
     * Whether the lines give the invoice's amounts, with the VAT rounded per line or per rate: which of the two
     * efaktura.sk does is not published (docs/efaktura-api-notes.md, `vat_rounding`); it does the same for both documents.
     *
     * @param list<array<string, mixed>> $items
     */
    private static function adds(array $items, IssuedInvoice $current, bool $gross): bool
    {
        $sum = 0;
        $byLine = 0;
        $byRate = 0;

        foreach (Amounts::byRate($items, $current->currency, $gross) as $rate => $of) {
            $sum += $of['sum'];
            $byLine += $of['split'];
            $byRate += $gross ? Amounts::netOf($of['sum'], (string) $rate) : Amounts::vat($of['sum'], (string) $rate);
        }

        foreach ([$byLine, $byRate] as $split) {
            [$base, $vat] = $gross ? [$split, $sum - $split] : [$sum, $split];

            if ($base + $vat === $current->totalMinor && ($current->baseMinor ?? $base) === $base && ($current->vatMinor ?? $vat) === $vat) {
                return true;
            }
        }

        return false;
    }

    private static function decimal(int $minor, string $currency): string
    {
        return (new Money($minor, $currency))->toDecimalString();
    }

    private static function text(mixed $value): string
    {
        return is_int($value) || is_float($value) || is_string($value) ? trim((string) $value) : '';
    }
}
