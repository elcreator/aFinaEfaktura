<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Mappings;

use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connectors\MappingCheck;
use Elcreator\aFinaEfaktura\Support\Lang;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * The package's mapping domains in the kernel's MappingRepository (spec §8.2) and the check of their keys and values.
 * efaktura.sk has no lists to check values against (no number series, accounts or catalogue in the MVP), so every
 * check is local: shape, the VAT rates of `tax.allowed_rates`, and tokens for the values efaktura.sk does not publish
 * (`tax_treatment`, `payment_method`, `language`, `unit`: docs/efaktura-api-notes.md).
 *
 * A value is a JSON object with exactly the keys of its domain; a valid value may be normalized (`23` → `"23"`).
 */
final class MappingDomains
{
    public const VAT_RATE = 'efaktura.vat_rate';
    public const TAX_TREATMENT = 'efaktura.tax_treatment';
    public const PAYMENT_METHOD = 'efaktura.payment_method';
    public const LANGUAGE = 'efaktura.language';
    public const UNIT = 'efaktura.unit';

    public const ALL = [self::VAT_RATE, self::TAX_TREATMENT, self::PAYMENT_METHOD, self::LANGUAGE, self::UNIT];

    /** Key prefix of a treatment for orders of Slovak buyers whose goods go to another country. */
    public const DELIVERY = 'delivery:';

    /** Source keys by domain. */
    public const KEYS = [
        self::VAT_RATE => '~^(?:rate:\d{1,3}(?:\.\d{1,4})?|code:[A-Za-z0-9_.\-]{1,64}|shipping|\*)$~',
        self::TAX_TREATMENT => '~^(?:(?:country|delivery):[A-Z]{2}|\*)$~',
        self::PAYMENT_METHOD => '~^(?:kind:[a-z_]{2,32}|\*|[A-Za-z0-9_.:\-]{1,64})$~',
        // Canonical only (`sk`, `en-us`): lookups lower-case the order's language and write `_` as `-`.
        self::LANGUAGE => '~^(?:[a-z]{2}(?:-[a-z]{2})?|\*)$~',
        self::UNIT => '~^(?:sku:\S(?:.{0,185}\S)?|\*)$~u',
    ];

    /** A value efaktura.sk names but does not list (tax_treatment, payment_method). */
    public const TOKEN = '~^[a-z][a-z0-9_]{1,63}$~';

    public const EXEMPTION_MAX = 500;
    public const UNIT_MAX = 20;

    /** @param list<string> $allowedRates `tax.allowed_rates` */
    public function __construct(private readonly array $allowedRates = ['0', '5', '19', '23'])
    {
    }

    /** The rules of a connection: its `tax.allowed_rates`, with its overrides. */
    public static function forConnection(?Connection $connection, Settings $settings): self
    {
        return new self(array_values(array_map('strval', (array) $settings->get($connection, 'tax.allowed_rates', []))));
    }

    /** The canonical form of a language key or order language (`en_US` → `en-us`). */
    public static function languageKey(string $lang): string
    {
        return strtr(strtolower(trim($lang)), '_', '-');
    }

    public static function known(string $domain): bool
    {
        return isset(self::KEYS[$domain]);
    }

    public function check(string $domain, string $key, mixed $value): MappingCheck
    {
        if (!self::known($domain)) {
            return self::invalid('mapping_domain_unknown', ['domain' => $domain]);
        }

        if ($domain === self::LANGUAGE && $key !== self::languageKey($key) && preg_match(self::KEYS[$domain], self::languageKey($key)) === 1) {
            return self::invalid('mapping_key_canonical', ['domain' => $domain, 'key' => $key, 'canonical' => self::languageKey($key)]);
        }

        if (preg_match(self::KEYS[$domain], $key) !== 1 || ($domain === self::PAYMENT_METHOD && str_starts_with($key, 'kind:') && !in_array(substr($key, 5), PaymentMethod::KINDS, true))
            // Lookups use the canonical rate (`rate:20`), so `rate:20.0` would never apply.
            || ($domain === self::VAT_RATE && str_starts_with($key, 'rate:') && self::rate(substr($key, 5)) !== substr($key, 5))) {
            return self::invalid('mapping_key_invalid', ['domain' => $domain, 'key' => $key]);
        }

        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return self::invalid('mapping_value_object', ['domain' => $domain]);
        }

        return match ($domain) {
            self::VAT_RATE => $this->vatRate($value),
            self::TAX_TREATMENT => self::taxTreatment($value),
            self::PAYMENT_METHOD => self::token($value, 'payment_method'),
            self::LANGUAGE => self::language($value),
            self::UNIT => self::unit($value),
        };
    }

    /** The value a check accepted: the normalized one, or the value as given. */
    public static function accepted(MappingCheck $check, mixed $value): mixed
    {
        return $check->normalized ? $check->value : $value;
    }

    /** @return list<string> the rates a VAT rate mapping may name */
    public function allowedRates(): array
    {
        return array_values(array_unique(array_map(static fn (string $r) => self::rate($r) ?? $r, $this->allowedRates)));
    }

    /** A rate as a decimal string without trailing zeros (`"23"`, `"8.5"`), or null when it is no rate. */
    public static function rate(mixed $rate): ?string
    {
        if (is_int($rate) || is_float($rate)) {
            $rate = (string) $rate;
        }

        if (!is_string($rate) || preg_match('~^\d{1,3}(?:\.\d{1,4})?$~', trim($rate)) !== 1 || (float) $rate > 100) {
            return null;
        }

        $rate = trim($rate);

        [$whole, $fraction] = array_pad(explode('.', $rate, 2), 2, '');
        $fraction = rtrim($fraction, '0');

        return (string) (int) $whole . ($fraction !== '' ? '.' . $fraction : '');
    }

    /** @param array<string, scalar> $replace */
    public static function invalid(string $name, array $replace): MappingCheck
    {
        return MappingCheck::invalid(Lang::get($name, $replace), Lang::key($name), $replace);
    }

    private function vatRate(array $value): MappingCheck
    {
        if (($extra = self::extra($value, ['vat_rate'])) !== null) {
            return $extra;
        }

        $rate = self::rate($value['vat_rate'] ?? null);

        if ($rate === null) {
            return self::invalid('mapping_vat_rate_number', []);
        }

        $allowed = $this->allowedRates();

        if (!in_array($rate, $allowed, true)) {
            return self::invalid('mapping_vat_rate_not_allowed', ['rate' => $rate, 'rates' => $allowed === [] ? '-' : implode(', ', $allowed)]);
        }

        return $value['vat_rate'] === $rate ? MappingCheck::valid() : MappingCheck::normalized(['vat_rate' => $rate]);
    }

    private static function taxTreatment(array $value): MappingCheck
    {
        if (($extra = self::extra($value, ['tax_treatment', 'exemption_reason'])) !== null) {
            return $extra;
        }

        $token = self::token(['tax_treatment' => $value['tax_treatment'] ?? null], 'tax_treatment');

        if (!$token->ok) {
            return $token;
        }

        $reason = $value['exemption_reason'] ?? null;

        if ($reason !== null && (!is_string($reason) || trim($reason) === '' || mb_strlen($reason) > self::EXEMPTION_MAX)) {
            return self::invalid('mapping_exemption_reason', ['max' => self::EXEMPTION_MAX]);
        }

        return MappingCheck::valid();
    }

    private static function token(array $value, string $field): MappingCheck
    {
        if (($extra = self::extra($value, [$field])) !== null) {
            return $extra;
        }

        return is_string($value[$field] ?? null) && preg_match(self::TOKEN, $value[$field]) === 1
            ? MappingCheck::valid()
            : self::invalid('mapping_token', ['field' => $field]);
    }

    private static function language(array $value): MappingCheck
    {
        if (($extra = self::extra($value, ['language'])) !== null) {
            return $extra;
        }

        return is_string($value['language'] ?? null) && preg_match('~^[a-z]{2}$~', $value['language']) === 1
            ? MappingCheck::valid()
            : self::invalid('mapping_language', []);
    }

    private static function unit(array $value): MappingCheck
    {
        if (($extra = self::extra($value, ['unit'])) !== null) {
            return $extra;
        }

        $unit = $value['unit'] ?? null;

        return is_string($unit) && trim($unit) === $unit && $unit !== '' && mb_strlen($unit) <= self::UNIT_MAX && preg_match('~\p{Cc}~u', $unit) !== 1
            ? MappingCheck::valid()
            : self::invalid('mapping_unit', ['max' => self::UNIT_MAX]);
    }

    /** @param list<string> $allowed */
    private static function extra(array $value, array $allowed): ?MappingCheck
    {
        $extra = array_diff(array_map('strval', array_keys($value)), $allowed);

        return $extra === [] ? null : self::invalid('mapping_value_keys', ['keys' => implode(', ', $extra), 'allowed' => implode(', ', $allowed)]);
    }
}
