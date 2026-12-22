<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Invoice\Amounts;
use Elcreator\aFinaEfaktura\Support\Lang;

/**
 * A refund of an invoice of several VAT rates or treatments, allocated by a person to the invoice's lines (ACC-13):
 * goods, shipping, discounts and rounding alike, each by its position on the invoice as efaktura.sk shows it.
 *
 * Amounts are what the buyer got back, with VAT, signed like the line (a discount given back is below zero). Each
 * allocated line becomes one credit note line at the original line's VAT rate and treatment, in the invoice's price
 * mode: as a number of whole units when the amount is exactly that, else one unit of the amount. A line never gives
 * back more than is left of it after the package's other allocations, and the credit note's lines must give the
 * refund's amount whether efaktura.sk rounds the VAT per line or per rate; anything else is refused, never rounded.
 */
final class LineAllocation
{
    /** The longest line description shown to the operator; the credit note carries it whole. */
    public const DESCRIPTION_MAX = 60;
    /** A longer description shows its start and end around '…' (owner, 2026-12-22): lines alike differ at either. */
    public const DESCRIPTION_HEAD = 40;
    public const DESCRIPTION_TAIL = 19;
    public const MAX_PAIRS = 50;

    /** The description as the review shows it: whole up to DESCRIPTION_MAX, else its start, '…' and its end. */
    public static function shortName(string $description): string
    {
        return mb_strlen($description) <= self::DESCRIPTION_MAX ? $description
            : mb_substr($description, 0, self::DESCRIPTION_HEAD) . '…' . mb_substr($description, -self::DESCRIPTION_TAIL);
    }

    /**
     * The invoice's lines as an operator allocates to them.
     *
     * @param array<string, mixed> $original the invoice as efaktura.sk shows it now
     * @return list<array{line: int, description: string, quantity: string, unit: string, price_minor: int, rate: string, treatment: ?string, gross_minor: int, fingerprint: string}>|null
     *         null when a line is no exact amount (nothing can be allocated then)
     */
    public static function lines(array $original, string $currency): ?array
    {
        $gross = ($original['prices_include_vat'] ?? false) === true;
        $key = $gross ? Amounts::GROSS : Amounts::NET;
        $lines = [];

        if (!is_array($original['items'] ?? null) || $original['items'] === []) {
            return null;
        }

        try {
            foreach (array_values($original['items']) as $i => $item) {
                if (!is_array($item) || !array_key_exists($key, $item)) {
                    return null;
                }

                $quantity = self::text($item['quantity'] ?? null);
                $rate = self::text($item['vat_rate'] ?? null);
                $price = Amounts::minor(self::text($item[$key]), $currency);
                $amount = Amounts::times($price, $quantity);
                $treatment = self::text($item['tax_treatment'] ?? null);
                $description = self::text($item['description'] ?? null);
                $unit = self::text($item['unit'] ?? null);
                $lines[] = [
                    'line' => $i + 1,
                    'description' => $description,
                    'quantity' => $quantity,
                    'unit' => $unit,
                    'price_minor' => $price,
                    'rate' => $rate,
                    'treatment' => $treatment === '' ? null : $treatment,
                    'gross_minor' => $gross ? $amount : $amount + Amounts::vat($amount, $rate),
                    // What the line is, its whole name included: a line that changes in any of these is another line.
                    'fingerprint' => substr(hash('sha256', json_encode([$i + 1, $key, $price, $quantity, $rate, $treatment, $description, $unit], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 0, 16),
                ];
            }
        } catch (OrderRefused) {
            return null;
        }

        return $lines;
    }

    /**
     * What a line is without its place on the invoice (ACC-13ef-remap): the facts of its fingerprint but the position,
     * read from a line as lines() gives it or as an allocation stored it, so rows stored before give the same.
     *
     * @param array<string, mixed> $line
     */
    public static function content(array $line, bool $gross): string
    {
        return substr(hash('sha256', json_encode([$gross ? Amounts::GROSS : Amounts::NET, (int) ($line['price_minor'] ?? 0), (string) ($line['quantity'] ?? ''),
            (string) ($line['rate'] ?? ''), (string) ($line['treatment'] ?? ''), (string) ($line['description'] ?? ''), (string) ($line['unit'] ?? '')],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /**
     * The operator's allocation: `line=amount` pairs separated by `;`, `,` or a new line, such as `1=40.00; 3=-4.00`.
     *
     * @return array<int, int> amount in minor units by line, in the order given
     * @throws \InvalidArgumentException a message for the operator, which never repeats the input
     */
    public static function parse(string $input, string $currency): array
    {
        $pairs = array_values(array_filter(array_map('trim', preg_split('/[;,\n]+/', $input) ?: []), static fn (string $p) => $p !== ''));
        $allocation = [];

        if ($pairs === [] || count($pairs) > self::MAX_PAIRS) {
            throw new \InvalidArgumentException(Lang::get('allocation_input_invalid', ['max' => self::MAX_PAIRS]));
        }

        foreach ($pairs as $pair) {
            if (preg_match('/^(\d{1,3})\s*=\s*(-?\d{1,12}(?:\.\d{1,6})?)$/D', $pair, $m) !== 1 || (int) $m[1] < 1) {
                throw new \InvalidArgumentException(Lang::get('allocation_input_invalid', ['max' => self::MAX_PAIRS]));
            }

            $line = (int) $m[1];

            if (isset($allocation[$line])) {
                throw new \InvalidArgumentException(Lang::get('allocation_line_twice', ['line' => $line]));
            }

            try {
                $allocation[$line] = Money::fromDecimalString($m[2], $currency)->amount_minor;
            } catch (MoneyException) {
                throw new \InvalidArgumentException(Lang::get('allocation_amount_invalid', ['line' => $line, 'currency' => $currency]));
            }
        }

        return $allocation;
    }

    /**
     * The credit note's lines for an allocation, checked against what is left of each line and the refund's amount.
     *
     * @param list<array<string, mixed>> $lines as lines() gives them
     * @param array<int, int> $allocation amount by line, as parse() gives it
     * @param array<int, int> $consumed what the package's other allocations of the invoice take of each line
     * @param int $sign 1 or -1 (`refunds.amount_sign`)
     * @return array{items: list<array<string, mixed>>, allocation: array<int, int>, proposal: string}
     * @throws \InvalidArgumentException a message for the operator
     */
    public static function propose(array $lines, bool $gross, array $allocation, array $consumed, int $amountMinor, string $currency, int $sign): array
    {
        $byLine = array_column($lines, null, 'line');
        $items = [];
        $sum = 0;
        ksort($allocation);

        foreach ($allocation as $n => $amount) {
            $line = $byLine[$n] ?? throw new \InvalidArgumentException(Lang::get('allocation_line_unknown', ['line' => $n, 'count' => count($lines)]));
            $left = $line['gross_minor'] - ($consumed[$n] ?? 0);

            if ($amount === 0 || ($amount < 0) !== ($line['gross_minor'] < 0) || abs($amount) > abs($left)) {
                throw new \InvalidArgumentException(Lang::get('allocation_exceeds_line', ['line' => $n, 'left' => self::decimal($left, $currency)]));
            }

            $items[] = self::item($line, $gross, $amount, $currency, $sign);
            $sum += $amount;
        }

        if ($sum !== $amountMinor) {
            throw new \InvalidArgumentException(Lang::get('allocation_sum_differs', ['sum' => self::decimal($sum, $currency), 'amount' => self::decimal($amountMinor, $currency)]));
        }

        if (!self::adds($items, $gross, $currency, $sign * $amountMinor)) {
            throw new \InvalidArgumentException(Lang::get('allocation_rounding'));
        }

        return ['items' => $items, 'allocation' => $allocation, 'proposal' => self::code($items)];
    }

    /** What each line takes, from an allocation of the package's. @param array<int|string, int> $allocation */
    public static function add(array $consumed, array $allocation): array
    {
        foreach ($allocation as $line => $amount) {
            $consumed[(int) $line] = ($consumed[(int) $line] ?? 0) + (int) $amount;
        }

        return $consumed;
    }

    /** The short code a person confirms the proposal by: it changes with any of its lines. @param list<array<string, mixed>> $items */
    public static function code(array $items): string
    {
        return strtoupper(substr(hash('sha256', json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 10));
    }

    /**
     * One credit note line: whole units of the original line when the amount is exactly that many, else one unit.
     *
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private static function item(array $line, bool $gross, int $amount, string $currency, int $sign): array
    {
        $price = (int) $line['price_minor'];
        $rate = (string) $line['rate'];
        [$quantity, $unit] = ['1', null];

        if ($price !== 0 && ($amount < 0) === ($price < 0)) {
            $units = intdiv($amount, $gross ? $price : $price + Amounts::vat($price, $rate));

            // In net prices the VAT of the whole line is rounded once, so only a count whose line gives the amount is taken.
            if ($units >= 1 && ($gross ? $units * $price === $amount : $units * $price + Amounts::vat($units * $price, $rate) === $amount)) {
                [$quantity, $unit] = [(string) $units, $price];
            }
        }

        $unit ??= $gross ? $amount : self::net($amount, $rate);

        if ($unit === null) {
            throw new \InvalidArgumentException(Lang::get('allocation_no_net', ['line' => $line['line'], 'rate' => $rate]));
        }

        return array_filter([
            'description' => (string) $line['description'] !== '' ? (string) $line['description'] : null,
            'quantity' => $quantity,
            'unit' => (string) $line['unit'] !== '' ? (string) $line['unit'] : null,
            ($gross ? Amounts::GROSS : Amounts::NET) => self::decimal($sign * $unit, $currency),
            'vat_rate' => $rate,
            'tax_treatment' => $line['treatment'],
        ], static fn ($v) => $v !== null);
    }

    /** The net amount whose VAT at `$rate`, rounded half away from zero, gives exactly `$gross`; null when none does. */
    public static function net(int $gross, string $rate): ?int
    {
        $estimate = Amounts::netOf($gross, $rate);

        foreach ([0, -1, 1, -2, 2] as $step) {
            if ($estimate + $step + Amounts::vat($estimate + $step, $rate) === $gross) {
                return $estimate + $step;
            }
        }

        return null;
    }

    /**
     * Whether the lines give `$total` with the VAT rounded per line and per rate: which of the two efaktura.sk does is
     * not published (docs/efaktura-api-notes.md, `vat_rounding`).
     *
     * @param list<array<string, mixed>> $items
     */
    private static function adds(array $items, bool $gross, string $currency, int $total): bool
    {
        try {
            $byLine = 0;
            $byRate = 0;

            foreach (Amounts::byRate($items, $currency, $gross) as $rate => $of) {
                $byLine += $gross ? $of['sum'] : $of['sum'] + $of['split'];
                $byRate += $gross ? $of['sum'] : $of['sum'] + Amounts::vat($of['sum'], (string) $rate);
            }
        } catch (OrderRefused) {
            return false;
        }

        return $byLine === $total && $byRate === $total;
    }

    public static function decimal(int $minor, string $currency): string
    {
        return (new Money($minor, $currency))->toDecimalString();
    }

    private static function text(mixed $value): string
    {
        return is_int($value) || is_float($value) || is_string($value) ? trim((string) $value) : '';
    }
}
