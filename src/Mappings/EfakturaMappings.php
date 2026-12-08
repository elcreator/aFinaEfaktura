<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Mappings;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * Mapping values of a connection as deliveries use them: key by key, most specific first and `*` last, each for the
 * order source first, then connection-wide. A source's `*` does not hide a connection-wide mapping of a more specific
 * key. Each value is checked on use, since the kernel stores values unchecked (EKR-14): a broken one is a permanent
 * MAPPING_INVALID that names the domain and key, so saving a fixed value can requeue it.
 */
final class EfakturaMappings
{
    public function __construct(private readonly MappingRepository $mappings, private readonly Settings $settings)
    {
    }

    /**
     * @param list<string> $keys most specific first; `*` is tried after them unless `$wildcard` is false
     * @return array<string, mixed>|null the checked (normalized) value, null when nothing is mapped
     * @throws OrderRefused MAPPING_INVALID
     */
    public function value(Connection $connection, string $domain, array $keys, string $source = '', bool $wildcard = true): ?array
    {
        foreach ($wildcard ? [...$keys, MappingQuery::WILDCARD] : $keys as $key) {
            $found = $this->find($connection, $domain, $key, $source);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** The VAT rate of a line without one: `code:<tax code>`, then `rate:<rate>`, then `*`. */
    public function vatRate(Connection $connection, ?string $taxCode, ?string $rate, string $source = ''): ?string
    {
        $keys = [];

        if ($taxCode !== null && preg_match('~^[A-Za-z0-9_.\-]{1,64}$~', $taxCode) === 1) {
            $keys[] = 'code:' . $taxCode;
        }

        if (($rate = MappingDomains::rate($rate)) !== null) {
            $keys[] = 'rate:' . $rate;
        }

        return $this->value($connection, MappingDomains::VAT_RATE, $keys, $source)['vat_rate'] ?? null;
    }

    /** The VAT rate of the shipping line (`shipping`, then `*`). */
    public function shippingRate(Connection $connection, string $source = ''): ?string
    {
        return $this->value($connection, MappingDomains::VAT_RATE, ['shipping'], $source)['vat_rate'] ?? null;
    }

    /** @return array{tax_treatment: string, exemption_reason?: string}|null by the buyer's country, then `*` */
    public function taxTreatment(Connection $connection, ?string $country, string $source = ''): ?array
    {
        $country = $country === null ? '' : strtoupper(trim($country));

        return $this->value($connection, MappingDomains::TAX_TREATMENT, preg_match('~^[A-Z]{2}$~', $country) === 1 ? ['country:' . $country] : [], $source);
    }

    /**
     * efaktura.sk's payment method of an order (K45): the capture's method code when given, then the order's method
     * code, then `kind:<kind>`, then `*`. Null when nothing is mapped: efaktura.sk's values are not published, so
     * there is no default by kind and the organisation's default applies.
     *
     * @param string|null $methodCode the `method_code` of the capture that paid the order
     */
    public function paymentMethod(Connection $connection, OrderSnapshot $order, ?string $methodCode = null): ?string
    {
        $method = $order->paymentMethod;
        $keys = $method === null ? [] : array_values(array_filter([$method->code, $method->kind === null ? null : 'kind:' . $method->kind]));
        $methodCode = $methodCode === null ? '' : trim($methodCode);

        if ($methodCode !== '' && !str_starts_with($methodCode, 'kind:') && $methodCode !== MappingQuery::WILDCARD) {
            $keys = array_values(array_unique([$methodCode, ...$keys]));
        }

        $keys = array_values(array_filter($keys, static fn (string $k) => preg_match(MappingDomains::KEYS[MappingDomains::PAYMENT_METHOD], $k) === 1));

        return $this->value($connection, MappingDomains::PAYMENT_METHOD, $keys, $order->source)['payment_method'] ?? null;
    }

    /**
     * efaktura.sk's document language for the order's language (`en_US` looks up `en-us`, then `en`, then `*`), or
     * null for the organisation's default.
     */
    public function language(Connection $connection, ?string $lang, string $source = ''): ?string
    {
        $lang = MappingDomains::languageKey((string) $lang);
        $keys = array_values(array_unique(array_filter([$lang, substr($lang, 0, 2)],
            static fn (string $k) => $k !== '*' && preg_match(MappingDomains::KEYS[MappingDomains::LANGUAGE], $k) === 1)));

        return $this->value($connection, MappingDomains::LANGUAGE, $keys, $source)['language'] ?? null;
    }

    /** The unit of a SKU (`sku:<sku>`, then `*`), or null for `items.unit`. */
    public function unit(Connection $connection, ?string $sku, string $source = ''): ?string
    {
        $sku = $sku === null ? '' : trim($sku);
        $keys = $sku !== '' && preg_match(MappingDomains::KEYS[MappingDomains::UNIT], 'sku:' . $sku) === 1 ? ['sku:' . $sku] : [];

        return $this->value($connection, MappingDomains::UNIT, $keys, $source)['unit'] ?? null;
    }

    /** @return array<string, mixed>|null */
    private function find(Connection $connection, string $domain, string $key, string $source): ?array
    {
        foreach (array_unique([$source, '']) as $scope) {
            $found = $this->mappings->getExact(new MappingQuery($domain, $key, $connection->id(), $connection->environment(), $scope));

            if ($found === null || $found->tombstone) {
                continue;
            }

            $check = MappingDomains::forConnection($connection, $this->settings)->check($domain, $key, $found->value);

            if (!$check->ok) {
                $where = $scope === '' ? '' : " (source {$scope})";

                throw new OrderRefused(OrderRefused::MAPPING_INVALID, "The mapping {$domain} {$key}{$where} is not valid: {$check->message}");
            }

            return MappingDomains::accepted($check, $found->value);
        }

        return null;
    }
}
