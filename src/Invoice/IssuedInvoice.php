<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Invoice;

use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;

/**
 * An invoice as efaktura.sk issued it (A.7: issued and numbered as it is created), from its answer to the create or
 * a lookup. Kept in the operation result and the order's reference, so it holds no buyer data: ids, number, dates
 * and totals only. `adopted`: found by recovery rather than answered to the create.
 */
final readonly class IssuedInvoice
{
    public function __construct(
        public string $id,
        public string $number,
        public string $prefix,
        public string $status,
        public string $type,
        public string $currency,
        public ?int $totalMinor,
        public ?int $baseMinor,
        public ?int $vatMinor,
        public ?string $issueDate,
        public ?string $deliveryDate,
        public ?string $dueDate,
        public ?string $variableSymbol,
        public ?string $orderNumber,
        public ?string $createdAt,
        public ?string $exchangeRate = null,
        public bool $adopted = false,
    ) {
    }

    /** @param array<array-key, mixed> $row an invoice of the API */
    public static function fromApi(array $row, string $fallbackCurrency, bool $adopted = false): self
    {
        $currency = is_string($row['currency'] ?? null) && $row['currency'] !== '' ? strtoupper($row['currency']) : $fallbackCurrency;
        $text = static fn (string $k): ?string => is_scalar($row[$k] ?? null) && (string) $row[$k] !== '' ? (string) $row[$k] : null;
        $date = static fn (string $k): ?string => is_string($row[$k] ?? null) && preg_match('~^\d{4}-\d{2}-\d{2}~', $row[$k]) === 1 ? substr($row[$k], 0, 10) : null;

        return new self(
            (string) ($row['id'] ?? ''),
            (string) ($text('number') ?? ''),
            (string) ($text('number_prefix') ?? ''),
            (string) ($text('status') ?? ''),
            (string) ($text('type') ?? 'invoice'),
            $currency,
            self::minor($row['total'] ?? null, $currency),
            self::minor($row['total_without_vat'] ?? null, $currency),
            self::minor($row['vat_total'] ?? null, $currency),
            $date('issue_date'),
            $date('delivery_date'),
            $date('due_date'),
            $text('variable_symbol'),
            $text('order_number'),
            $text('created_at'),
            $text('exchange_rate'),
            $adopted,
        );
    }

    /** @param array<array-key, mixed> $data toArray() */
    public static function fromArray(array $data): self
    {
        $int = static fn (string $k): ?int => is_int($data[$k] ?? null) ? $data[$k] : null;
        $str = static fn (string $k): ?string => is_string($data[$k] ?? null) ? $data[$k] : null;

        return new self((string) ($data['id'] ?? ''), (string) ($data['number'] ?? ''), (string) ($data['prefix'] ?? ''), (string) ($data['status'] ?? ''),
            (string) ($data['type'] ?? 'invoice'), (string) ($data['currency'] ?? ''), $int('total_minor'), $int('base_minor'), $int('vat_minor'),
            $str('issue_date'), $str('delivery_date'), $str('due_date'), $str('variable_symbol'), $str('order_number'), $str('created_at'),
            $str('exchange_rate'), (bool) ($data['adopted'] ?? false));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'prefix' => $this->prefix,
            'status' => $this->status,
            'type' => $this->type,
            'currency' => $this->currency,
            'total_minor' => $this->totalMinor,
            'base_minor' => $this->baseMinor,
            'vat_minor' => $this->vatMinor,
            'issue_date' => $this->issueDate,
            'delivery_date' => $this->deliveryDate,
            'due_date' => $this->dueDate,
            'variable_symbol' => $this->variableSymbol,
            'order_number' => $this->orderNumber,
            'created_at' => $this->createdAt,
            'exchange_rate' => $this->exchangeRate,
            'adopted' => $this->adopted,
        ];
    }

    /**
     * What differs from the invoice as it was issued. A field efaktura.sk does not show counts as unchanged, only the
     * total must be there. Lines and the buyer are not kept here, so a change of them at the same totals is not seen.
     *
     * @return list<string>
     */
    public function changedSince(self $now): array
    {
        $was = $this->toArray();
        $is = $now->toArray();
        $fields = $is['total_minor'] === null || $is['total_minor'] !== $was['total_minor'] ? ['total'] : [];

        foreach (['number', 'prefix', 'type', 'currency', 'base_minor', 'vat_minor', 'issue_date', 'delivery_date', 'due_date', 'variable_symbol', 'order_number'] as $field) {
            if (!in_array($was[$field], [null, ''], true) && !in_array($is[$field], [null, ''], true) && $was[$field] !== $is[$field]) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /** The number as printed: the series prefix and the number (`FA20260001`). */
    public function label(): string
    {
        return $this->prefix . $this->number;
    }

    /**
     * An amount of the API in minor units: a decimal string, an integer or a float rounded to the currency's minor
     * unit (efaktura.sk answers totals as JSON numbers, A.7). Null when it is not an amount.
     */
    public static function minor(mixed $amount, string $currency): ?int
    {
        $exp = CurrencyTable::exponent($currency);

        if ($exp === null || !(is_int($amount) || is_float($amount) || (is_string($amount) && is_numeric(trim($amount))))) {
            return null;
        }

        $decimal = is_float($amount) ? number_format($amount, $exp, '.', '') : trim((string) $amount);

        try {
            return Money::fromDecimalString($decimal, $currency)->amount_minor;
        } catch (MoneyException) {
            return null;
        }
    }
}
