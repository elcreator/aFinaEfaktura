<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Buyers;

use Elcreator\aFina\Commerce\OrderCustomer;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * Builds the `customer` of an invoice from the order snapshot alone (spec §7): efaktura.sk has no contact book the
 * package uses (A.37), so nothing is looked up, merged or updated and no request is made.
 *
 * - `name`: the company (customer, else billing address), else the person (customer, else billing address);
 * - `ico`, `dic`, `ic_dph`: BuyerIds, each from its own field; a DIČ that differs from a Slovak IČ DPH stops the
 *   order for review (BUYER_IDS_MISMATCH), as Peppol routes by the DIČ;
 * - `address`: `{street, city, postalCode, country}` of the billing address (keys assumed, docs/efaktura-api-notes.md);
 * - `email`, `phone`: only when `buyers.send_contact` allows it for a company or a person, only valid ones.
 *
 * Nothing else goes in. Strings are cut to 255 characters (no limit is published).
 */
final class BuyerPayload
{
    public const MAX = 255;

    /** The keys of `customer` (A.6) and of its address (assumed, docs/efaktura-api-notes.md). */
    public const FIELDS = ['name', 'ico', 'dic', 'ic_dph', 'address', 'email', 'phone'];
    public const ADDRESS_FIELDS = ['street', 'city', 'postalCode', 'country'];

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * @throws OrderRefused BUYER_NAME_MISSING, COUNTRY_UNKNOWN
     * @throws ReviewRequired BUYER_IDS_MISMATCH
     */
    public function build(Connection $connection, OrderSnapshot $order): Buyer
    {
        $name = self::companyName($order) ?? self::personName($order);

        if ($name === null) {
            throw new OrderRefused(OrderRefused::BUYER_NAME_MISSING, 'The order names neither a company nor a person as the buyer.');
        }

        $ids = BuyerIds::of($order->customer, (bool) $this->settings->get($connection, 'buyers.derive_dic_from_vat', false));

        if ($ids->mismatched()) {
            throw new ReviewRequired(ReviewRequired::BUYER_IDS_MISMATCH, "The buyer's DIČ field does not match the IČ DPH; the order waits for review.",
                self::subjectKey($order), ['fields' => ['dic', 'ic_dph']]);
        }

        $country = self::country($order, (array) $this->settings->get($connection, 'buyers.country_map', []));
        $isCompany = self::isCompany($order);
        $customer = ['name' => self::cut($name)] + $ids->toPayload();
        $address = self::address($order, $country);

        if ($address !== []) {
            $customer['address'] = $address;
        }

        if ((bool) $this->settings->get($connection, 'buyers.send_contact.' . ($isCompany ? 'company' : 'person'), $isCompany)) {
            $customer += array_filter(['email' => self::email($order->customer?->email), 'phone' => self::phone($order->customer?->phone)], static fn ($v) => $v !== null);
        }

        $findings = $ids->icoInvalid ? [new BuyerFinding(ReviewRequired::BUYER_ICO_INVALID, ['ico'], true)] : [];

        return new Buyer($customer, $isCompany, $country, $ids, $findings);
    }

    /**
     * The review subject of an order, bounded to the queue's limit. Each part is URL-encoded, so a colon inside the
     * source or the order id cannot make two orders share a subject.
     */
    public static function subjectKey(OrderSnapshot $order): string
    {
        return self::subjectKeyFor($order->source, $order->localId);
    }

    public static function subjectKeyFor(string $source, string $localId): string
    {
        return ReviewQueue::subject('order:' . rawurlencode($source) . ':' . rawurlencode($localId));
    }

    /** The company name the buyer goes under: the customer's, else the billing address's. */
    public static function companyName(OrderSnapshot $order): ?string
    {
        return self::text($order->customer?->company) ?? self::text($order->billingAddress?->company);
    }

    /** The person's name: the customer's, else the billing address's. */
    public static function personName(OrderSnapshot $order): ?string
    {
        return self::text($order->customer?->name) ?? self::text($order->billingAddress?->name);
    }

    /** A company buyer by type, company name or company id; a hint only, never proof of a business purchase. */
    public static function isCompany(OrderSnapshot $order): bool
    {
        $customer = $order->customer;

        return self::companyName($order) !== null
            || ($customer !== null && ($customer->type === OrderCustomer::COMPANY || OrderCustomer::identifier($customer->companyId) !== null));
    }

    /**
     * The billing country as ISO-2: as stored, or the stored text mapped by `buyers.country_map`; null without a
     * billing address or country.
     *
     * @param array<array-key, mixed> $countryMap
     * @throws OrderRefused COUNTRY_UNKNOWN for text the map does not know
     */
    public static function country(OrderSnapshot $order, array $countryMap): ?string
    {
        $address = $order->billingAddress;

        if ($address === null || $address->country !== null) {
            return $address?->country;
        }

        if (trim((string) $address->countryText) === '') {
            return null;
        }

        return self::mapped((string) $address->countryText, $countryMap)
            ?? throw new OrderRefused(OrderRefused::COUNTRY_UNKNOWN, 'The billing country of the order is not an ISO code and buyers.country_map does not map it.');
    }

    /**
     * The country the order's goods go to as ISO-2: as stored, the billing country when both name it alike, or mapped by
     * `buyers.country_map`. Null when the order ships nothing; '' when it is not known: the order names none, or text
     * nothing explains.
     *
     * @param array<array-key, mixed> $countryMap
     */
    public static function deliveryCountry(OrderSnapshot $order, array $countryMap): ?string
    {
        $text = $order->shipping['country'] ?? null;
        $text = is_string($text) ? trim($text) : '';

        // As aFina's issuer rules: an order without a delivery may still carry an address, and one stored as such a shipped line.
        if ($order->deliveryRequired === false && array_filter($order->lines, static fn (OrderLine $line) => $line->requiresShipping) === []) {
            return null;
        }

        if ($text === '') {
            return '';
        }

        if (preg_match('~^[A-Za-z]{2}$~', $text) === 1) {
            return strtoupper($text);
        }

        $billing = $order->billingAddress;

        return self::mapped($text, $countryMap)
            ?? ($billing?->country !== null && mb_strtolower(trim((string) $billing->countryText)) === mb_strtolower($text) ? $billing->country : '');
    }

    /** deliveryCountry() by the connection's settings, the one reading every decision uses: SK where deliveryAssumed() says so. */
    public static function deliveryFor(Settings $settings, Connection $connection, OrderSnapshot $order): ?string
    {
        return self::deliveryAssumed($settings, $connection, $order) ? 'SK' : self::deliveryCountry($order, (array) $settings->get($connection, 'buyers.country_map', []));
    }

    /**
     * Whether the goods count as delivered in Slovakia only because the seller says so (`buyers.assume_delivery_slovakia`):
     * the order names no delivery country at all, under no key of the delivery, and its billing country is known and
     * not contradicted by its name.
     */
    public static function deliveryAssumed(Settings $settings, Connection $connection, OrderSnapshot $order): bool
    {
        $map = (array) $settings->get($connection, 'buyers.country_map', []);

        if ($settings->get($connection, 'buyers.assume_delivery_slovakia', false) !== true || self::deliveryCountry($order, $map) !== '') {
            return false;
        }

        foreach ($order->shipping as $key => $value) {
            if (str_contains(strtolower((string) $key), 'country') && (!is_scalar($value) ? $value !== null : trim((string) $value) !== '')) {
                return false;
            }
        }

        $named = self::named((string) $order->billingAddress?->countryText, $map);
        $billing = $order->billingAddress?->country ?? $named;

        return $billing !== null && ($named === null || $named === $billing);
    }

    /**
     * Whether the billing address has a code of one country and the name of another, one of them Slovakia.
     *
     * @param array<array-key, mixed> $countryMap
     */
    public static function countryDisputed(OrderSnapshot $order, array $countryMap): bool
    {
        $code = $order->billingAddress?->country;
        $named = self::named((string) $order->billingAddress?->countryText, $countryMap);

        return $code !== null && $named !== null && $code !== $named && in_array('SK', [$code, $named], true);
    }

    /** @param array<array-key, mixed> $countryMap */
    private static function named(string $text, array $countryMap): ?string
    {
        $text = trim($text);

        return self::mapped($text, $countryMap) ?? (preg_match('~^[A-Za-z]{2}$~', $text) === 1 ? strtoupper($text) : null);
    }

    /** @param array<array-key, mixed> $countryMap */
    private static function mapped(string $text, array $countryMap): ?string
    {
        foreach ($countryMap as $from => $iso) {
            if (mb_strtolower(trim((string) $from)) === mb_strtolower(trim($text)) && is_string($iso) && preg_match('~^[A-Za-z]{2}$~', $iso) === 1) {
                return strtoupper($iso);
            }
        }

        return null;
    }

    /** The phone in E.164 (`+` and 7 to 15 digits) after removing separators, `00` read as `+`; else null. */
    public static function phone(?string $phone): ?string
    {
        $phone = preg_replace('~[\s\-./()]+~', '', (string) $phone) ?? '';

        if (str_starts_with($phone, '00')) {
            $phone = '+' . substr($phone, 2);
        }

        return preg_match('~^\+[1-9]\d{6,14}$~', $phone) === 1 ? $phone : null;
    }

    public static function email(?string $email): ?string
    {
        $email = self::text($email);

        return $email !== null && strlen($email) <= self::MAX && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    public static function text(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }

    /** @return array<string, string> */
    private static function address(OrderSnapshot $order, ?string $country): array
    {
        $address = $order->billingAddress;

        if ($address === null) {
            return [];
        }

        $street = self::text(implode(', ', array_filter([self::text($address->line1), self::text($address->line2)])));

        return array_map(self::cut(...), array_filter([
            'street' => $street,
            'city' => self::text($address->city),
            'postalCode' => self::text($address->postcode),
            'country' => $country,
        ], static fn ($v) => $v !== null));
    }

    private static function cut(string $value): string
    {
        return mb_substr($value, 0, self::MAX);
    }
}
