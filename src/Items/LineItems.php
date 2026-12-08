<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Items;

use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Mappings\EfakturaMappings;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * The part of an invoice line that is not about money (spec §8.1): `description`, `quantity` and `unit`. Prices, the
 * price mode and `vat_rate` are the tax step's (EF04). efaktura.sk's product catalogue is not used.
 *
 * `ean` would go only with `items.send_ean` and an EAN in the snapshot, but aFina's OrderLine carries none
 * (EKR-35), so it is never sent; it is not guessed from the SKU.
 */
final class LineItems
{
    public const DEFAULT_DESCRIPTION_MAX = 255;

    public function __construct(private readonly EfakturaMappings $mappings, private readonly Settings $settings)
    {
    }

    /**
     * @return array{description: string, quantity: string, unit: string}
     * @throws OrderRefused LINE_NAME_MISSING, LINE_QUANTITY_INVALID, MAPPING_INVALID
     */
    public function describe(Connection $connection, OrderLine $line, string $source = ''): array
    {
        $sku = self::sku($line);
        $description = trim($line->name) !== '' ? trim($line->name) : $sku;

        if ($description === null) {
            throw new OrderRefused(OrderRefused::LINE_NAME_MISSING, "Line {$line->lineKey} of the order has neither a name nor a SKU.");
        }

        $quantity = self::quantity($line->quantity);

        if ($quantity === null) {
            throw new OrderRefused(OrderRefused::LINE_QUANTITY_INVALID, "Line {$line->lineKey} of the order has no positive decimal quantity.");
        }

        $max = $this->settings->get($connection, 'items.description_max', self::DEFAULT_DESCRIPTION_MAX);
        $unit = $this->mappings->unit($connection, $sku, $source) ?? (string) $this->settings->get($connection, 'items.unit', 'ks');

        return [
            'description' => mb_substr($description, 0, is_int($max) && $max > 0 ? $max : self::DEFAULT_DESCRIPTION_MAX),
            'quantity' => $quantity,
            'unit' => $unit,
        ];
    }

    /** The effective SKU: the variant's when it differs, else the line's; null when there is none. */
    public static function sku(OrderLine $line): ?string
    {
        foreach ([$line->variantSku, $line->sku] as $sku) {
            if ($sku !== null && trim($sku) !== '') {
                return trim($sku);
            }
        }

        return null;
    }

    /** A positive decimal string without trailing zeros (`"2.000"` → `"2"`), or null. */
    public static function quantity(string $quantity): ?string
    {
        $quantity = trim($quantity);

        if (preg_match('~^\d{1,12}(?:\.\d{1,6})?$~', $quantity) !== 1) {
            return null;
        }

        $quantity = ltrim($quantity, '0');
        $quantity = str_contains($quantity, '.') ? rtrim(rtrim($quantity, '0'), '.') : $quantity;
        $quantity = $quantity === '' || $quantity[0] === '.' ? '0' . $quantity : $quantity;

        return preg_match('~[1-9]~', $quantity) === 1 ? $quantity : null;
    }
}
