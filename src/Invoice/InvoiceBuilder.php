<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Invoice;

use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Money;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Items\LineItems;
use Elcreator\aFinaEfaktura\Mappings\EfakturaMappings;
use Elcreator\aFinaEfaktura\Mappings\MappingDomains;
use Elcreator\aFinaEfaktura\Peppol\Eligibility;
use Elcreator\aFinaEfaktura\Peppol\ParticipantId;
use Elcreator\aFinaEfaktura\Support\Lang;
use Elcreator\aFinaEfaktura\Support\Settings;
use Elcreator\aFinaEfaktura\Tax\SellerFacts;
use Elcreator\aFinaEfaktura\Tax\TaxResolver;
use Elcreator\aFinaEfaktura\Tax\TaxTreatment;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * The body of `POST /v1/agent/invoices` for an order (spec §8.1, §9, §10.2), built without sending anything: no
 * clock, no request and no write, only settings and mappings read. efaktura.sk issues and numbers an invoice as it
 * is created (A.7), so everything is checked here, before EF05 sends it.
 *
 * - Every item carries `vat_rate`, as efaktura.sk requires. A VAT payer's standard invoice takes the rates of
 *   TaxResolver and one price mode (`prices_include_vat` with `unit_price_gross`, else `unit_price`). A zero-rated
 *   treatment (reverse charge, exempt) and a seller without VAT put every item at 0 % with prices without VAT.
 * - The items add up to the order total exactly: a difference within the tolerance becomes a visible rounding item,
 *   a larger one is the review TOTAL_MISMATCH, never a silent adjustment.
 * - Never `invoice_number` (efaktura.sk numbers), `already_paid` (owner decision 8) or `customer_id`.
 */
final class InvoiceBuilder
{
    /** Gross prices of a VAT payer's standard invoice. */
    private const GROSS = 'gross';

    /** Net prices of a VAT payer's standard invoice, as the order stores them. */
    private const NET = 'net';

    /** Net prices only (zero-rated treatment, `tax.price_mode = net`): a gross price is never used as net. */
    private const NET_STRICT = 'net_strict';

    /** A seller without VAT: the price the buyer paid, never a known net price. */
    private const NO_VAT = 'no_vat';

    public const ORDER_NUMBER_MAX = 100;

    /** Fields the payload hook may not change, add or remove. */
    public const PROTECTED = ['type', 'currency', 'issue_date', 'delivery_date', 'prices_include_vat', 'exemption_reason', 'exchange_rate', 'made_up_details'];

    /**
     * Buyer fields the hook may not change, add or remove: the ids and the billing country decided the tax treatment
     * and Peppol (the buyer's type follows from the ids and the order, not from the body).
     */
    public const PROTECTED_CUSTOMER = ['ico', 'dic', 'ic_dph', 'made_up_details'];
    public const PROTECTED_ADDRESS = ['country'];

    /** Fields the package never sends on an invoice. */
    public const FORBIDDEN = ['invoice_number', 'already_paid', 'customer_id', 'due_date', 'variable_symbol'];

    public function __construct(
        private readonly TaxResolver $tax,
        private readonly EfakturaMappings $mappings,
        private readonly BuyerPayload $buyers,
        private readonly LineItems $items,
        private readonly Eligibility $eligibility,
        private readonly Settings $settings,
        private readonly ?Dispatcher $events = null,
    ) {
    }

    /**
     * @throws OrderRefused a permanent refusal with a remedy
     * @throws ReviewRequired BUYER_IDS_MISMATCH, TOTAL_MISMATCH
     */
    public function build(Connection $connection, OrderSnapshot $order, InvoiceContext $context): InvoiceDraft
    {
        $seller = SellerFacts::of($connection);
        $vatPayer = $seller->requireVatPayer();
        $buyer = $this->buyers->build($connection, $order);
        $treatment = $this->tax->treatment($connection, $order, $buyer, $seller);
        $currency = $order->currency;

        if ($order->total->currency !== $currency) {
            throw new OrderRefused(OrderRefused::LINE_AMOUNT_INVALID, "The order total is in {$order->total->currency}, not in the order currency {$currency}.");
        }

        $pricing = match (true) {
            !$vatPayer => self::NO_VAT,
            $treatment->zeroRated(), $this->tax->netOnly($connection) => self::NET_STRICT,
            default => $this->tax->pricesIncludeTax($connection, $order) ? self::GROSS : self::NET,
        };
        $zero = $pricing === self::NO_VAT || $treatment->zeroRated();
        $gross = $pricing === self::GROSS;

        $header = $this->header($connection, $order, $context, $treatment, $gross);
        $exchange = $this->exchangeRate($connection, $currency, (string) $header['delivery_date']);
        $items = $this->lines($connection, $order, $treatment, $pricing, $zero);
        $rates = array_values(array_unique(array_map(static fn (array $i) => (string) $i['vat_rate'], $items)));
        // Last: every refusal of the order or its settings comes before a review of its total.
        [$items, $rounding] = $this->reconcile($connection, $order, $items, $treatment, $zero, $gross);

        $payload = array_filter($header + ['exchange_rate' => $exchange['rate'] ?? null, 'customer' => $buyer->customer, 'items' => $items],
            static fn ($v) => $v !== null && $v !== '');
        $payload = $this->hook($connection, $order, $payload, $gross, $rates, $treatment->token);

        $peppol = $this->eligibility->decide($connection, $seller, $buyer, $treatment, (string) $header['type'], $context->now,
            $this->eligibility->deliveryCountry($connection, $order), $this->eligibility->doubts($connection, $order, $buyer, $treatment, $context->now));
        $participant = ParticipantId::forBuyer($buyer->ids->dic, $connection->environment());

        return new InvoiceDraft($payload, $order->total, $rounding, $exchange, $treatment, $peppol, $participant,
            ParticipantId::recipient($buyer, $peppol->expected() ? $participant : null), Eligibility::findings($buyer, $peppol));
    }

    /**
     * Goods, line discounts, the order discount and shipping, in that order.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(Connection $connection, OrderSnapshot $order, TaxTreatment $treatment, string $pricing, bool $zero): array
    {
        $items = [];
        $rates = [];
        $key = $pricing === self::GROSS ? Amounts::GROSS : Amounts::NET;
        $unit = (string) $this->settings->get($connection, 'items.unit', 'ks');
        $discount = (string) $this->label($connection, 'items.discount_line_name', $order->lang, 'line_discount');

        foreach ($order->lines as $line) {
            $rate = $zero ? $this->tax->zeroRate($connection, "line {$line->lineKey}") : $this->tax->lineRate($connection, $line, $order->source);
            $rates[$rate] = true;
            $described = $this->items->describe($connection, $line, $order->source);

            $charged = self::chargedRate($zero, $rate, $line->taxRate);
            $items[] = $described + [$key => $this->unitPrice($connection, $order, $line, $pricing, $charged)->toDecimalString()] + self::tax($rate, $treatment->token);

            if ($line->discountAmount !== null && $line->discountAmount->amount_minor !== 0) {
                $price = $this->lineDiscount($connection, $order, $line, $pricing, $charged);
                $items[] = $this->item($connection, $discount . ': ' . $described['description'], $unit, $key, $price, $rate, $treatment->token);
            }
        }

        $orderDiscount = $order->totals?->discountGross;

        if ($orderDiscount !== null && $orderDiscount->amount_minor !== 0) {
            $amount = abs(self::money($orderDiscount, $order->currency, 'the order discount')->amount_minor);
            $rate = self::singleRate($rates);
            // Only a standard invoice priced without VAT takes the net part; otherwise the discount is taken as charged.
            $amount = !$zero && $pricing !== self::GROSS ? Amounts::netOf($amount, $rate) : $amount;
            $items[] = $this->item($connection, $discount, $unit, $key, new Money(-$amount, $order->currency), $rate, $treatment->token);
        }

        $shipping = $this->shippingLine($connection, $order, $treatment, $pricing, $zero, $key, $unit);

        return $shipping === null ? $items : [...$items, $shipping];
    }

    /**
     * A line discount (negative) in the invoice's price mode. It is stored in the line's own mode, like the unit
     * price; where the invoice needs the other mode (net only, or a seller without VAT) it is converted with the rate
     * the VAT was charged at (chargedRate()). A discount whose mode or rate is unknown is refused, never guessed;
     * reconciliation checks the rounding.
     *
     * @throws OrderRefused DISCOUNT_UNCONVERTIBLE
     */
    private function lineDiscount(Connection $connection, OrderSnapshot $order, OrderLine $line, string $pricing, ?string $by): Money
    {
        $amount = abs(self::money($line->discountAmount, $order->currency, "the discount of line {$line->lineKey}")->amount_minor);

        // A standard invoice in the order's own mode: every line is in that mode already.
        if ($pricing === self::GROSS || $pricing === self::NET) {
            return new Money(-$amount, $order->currency);
        }

        $wantGross = $pricing === self::NO_VAT;
        $mode = $this->tax->lineIncludesTax($connection, $order, $line);

        if ($mode === $wantGross || $by === '0') {
            return new Money(-$amount, $order->currency);
        }

        if ($mode === null || $by === null) {
            throw new OrderRefused(OrderRefused::DISCOUNT_UNCONVERTIBLE, "The invoice needs line discounts " . ($wantGross ? 'with' : 'without')
                . " VAT, but the discount of line {$line->lineKey} has " . ($mode === null ? 'no known price mode' : 'no VAT rate') . ' to convert it by.');
        }

        return new Money(-($wantGross ? $amount + Amounts::vat($amount, $by) : Amounts::netOf($amount, $by)), $order->currency);
    }

    /**
     * The rate VAT was charged at, which decides whether a price or discount of the other mode can be used as it is
     * (at 0 % net and gross are the same): the invoice's resolved rate on a standard invoice; the shop's stored rate
     * where the invoice is at 0 % by treatment or for a seller without VAT. Null when the shop stored none.
     */
    private static function chargedRate(bool $zero, string $rate, ?string $shopRate): ?string
    {
        return $zero ? MappingDomains::rate($shopRate) : $rate;
    }

    /** The unit price of a goods line for the document's pricing (spec §9.2). */
    private function unitPrice(Connection $connection, OrderSnapshot $order, OrderLine $line, string $pricing, ?string $charged): Money
    {
        $what = "the unit price of line {$line->lineKey}";
        $mode = $this->tax->lineIncludesTax($connection, $order, $line);
        $atZero = $charged === '0';

        return match ($pricing) {
            self::GROSS => self::money($line->unitPriceGross ?? $line->unitPrice, $order->currency, $what),
            self::NET => self::money($line->unitPriceNet ?? $line->unitPrice, $order->currency, $what),
            self::NET_STRICT => self::money($line->unitPriceNet ?? ($mode === false || $atZero ? $line->unitPrice
                : throw new OrderRefused(OrderRefused::PRICE_MISSING, "The invoice needs prices without VAT, but line {$line->lineKey} has no net unit price and its price is not known to be without VAT.")), $order->currency, $what),
            // No VAT charged: the buyer paid the gross price. A net price is never passed off as gross.
            default => self::money($line->unitPriceGross ?? ($mode === true || $atZero ? $line->unitPrice
                : throw new OrderRefused(OrderRefused::PRICE_MISSING, "The seller charges no VAT, so the invoice needs the price the buyer paid, but line {$line->lineKey} has no gross unit price and its price is not known to include VAT.")), $order->currency, $what),
        };
    }

    /** @return array<string, mixed>|null none without delivery or at no cost */
    private function shippingLine(Connection $connection, OrderSnapshot $order, TaxTreatment $treatment, string $pricing, bool $zero, string $key, string $unit): ?array
    {
        $totals = $order->totals;

        if ($order->deliveryRequired === false || $totals === null) {
            return null;
        }

        $net = $totals->shippingNet;
        $gross = $totals->shippingGross;

        if (($net === null || $net->amount_minor === 0) && ($gross === null || $gross->amount_minor === 0)) {
            return null;
        }

        $rate = $zero ? $this->tax->zeroRate($connection, 'shipping') : $this->tax->shippingRate($connection, $totals, $order->source);
        $atZero = self::chargedRate($zero, $rate, $totals->shippingTaxRate) === '0';
        $price = match ($pricing) {
            self::GROSS => $gross ?? throw new OrderRefused(OrderRefused::PRICE_MISSING, 'The invoice has prices with VAT, but the order stores the shipping cost only without VAT.'),
            self::NET => $net ?? throw new OrderRefused(OrderRefused::PRICE_MISSING, 'The invoice has prices without VAT, but the order stores the shipping cost only with VAT.'),
            self::NET_STRICT => $net ?? ($atZero ? $gross : throw new OrderRefused(OrderRefused::PRICE_MISSING, 'The invoice needs prices without VAT, but the order stores the shipping cost only with VAT.')),
            default => $gross ?? ($atZero ? $net : throw new OrderRefused(OrderRefused::PRICE_MISSING, 'The seller charges no VAT, so the invoice needs the shipping cost the buyer paid, but the order stores it only without VAT.')),
        };

        $method = is_string($order->shipping['method'] ?? null) ? BuyerPayload::text($order->shipping['method']) : null;
        $name = $this->label($connection, 'shipping.line_name', $order->lang, null) ?? $method ?? Lang::get('line_shipping');

        return $this->item($connection, $name, $unit, $key, self::money($price, $order->currency, 'the shipping cost'), $rate, $treatment->token);
    }

    /**
     * The items and the rounding amount, so that the total efaktura.sk computes equals the order total exactly.
     *
     * @param list<array<string, mixed>> $items
     * @return array{0: list<array<string, mixed>>, 1: int}
     * @throws ReviewRequired TOTAL_MISMATCH beyond the tolerance
     */
    private function reconcile(Connection $connection, OrderSnapshot $order, array $items, TaxTreatment $treatment, bool $zero, bool $gross): array
    {
        $computed = Amounts::total($items, $order->currency, $gross);
        $expected = $order->total->amount_minor;
        $difference = $expected - $computed;

        if ($difference === 0) {
            return [$items, 0];
        }

        $perLine = max(0, (int) $this->settings->get($connection, 'rounding.tolerance_minor', 1));
        $max = max(0, (int) $this->settings->get($connection, 'rounding.tolerance_max_minor', 5));
        $tolerance = min($perLine * count($items), $max);

        if (abs($difference) > $tolerance) {
            $money = static fn (int $minor) => (new Money($minor, $order->currency))->toDecimalString();

            throw new ReviewRequired(ReviewRequired::TOTAL_MISMATCH, "The invoice items add up to {$money($computed)} {$order->currency}, the order total is {$money($expected)} {$order->currency}; the difference is beyond the rounding tolerance of {$tolerance} minor units.",
                BuyerPayload::subjectKey($order), [
                    'expected_minor' => $expected,
                    'computed_minor' => $computed,
                    'difference_minor' => $difference,
                    'tolerance_minor' => $tolerance,
                    'currency' => $order->currency,
                ]);
        }

        // Non-taxable rounding (spec §9.4) at 0 %; it carries the treatment only on a zero-rated invoice.
        $name = (string) $this->label($connection, 'rounding.line_name', $order->lang, 'line_rounding');
        $items[] = $this->item($connection, $name, (string) $this->settings->get($connection, 'items.unit', 'ks'), $gross ? Amounts::GROSS : Amounts::NET,
            new Money($difference, $order->currency), $this->tax->zeroRate($connection, 'the rounding line'), $zero ? $treatment->token : null);

        return [$items, $difference];
    }

    /**
     * The exchange rate of an invoice in another currency than the euro (A.6), dated by the delivery date.
     *
     * @return array{rate: string, source: string, date: string}|null
     * @throws OrderRefused EXCHANGE_RATE_REQUIRED
     */
    private function exchangeRate(Connection $connection, string $currency, string $date): ?array
    {
        if ($currency === 'EUR') {
            return null;
        }

        $source = (string) $this->settings->get($connection, 'currency.rate_source', 'none');
        $fixed = $this->settings->get($connection, 'currency.fixed', []);
        $rate = is_array($fixed) ? ($fixed[$currency] ?? null) : null;
        $rate = is_int($rate) ? (string) $rate : (is_string($rate) ? trim($rate) : null);

        if ($source !== 'fixed' || $rate === null || preg_match('~^\d{1,6}(?:\.\d{1,8})?$~', $rate) !== 1 || preg_match('~[1-9]~', $rate) !== 1) {
            throw new OrderRefused(OrderRefused::EXCHANGE_RATE_REQUIRED, "The invoice is in {$currency}, but no exchange rate to the euro is configured (currency.rate_source is {$source}).");
        }

        return ['rate' => $rate, 'source' => 'fixed', 'date' => $date];
    }

    /** @return array<string, mixed> */
    private function header(Connection $connection, OrderSnapshot $order, InvoiceContext $context, TaxTreatment $treatment, bool $gross): array
    {
        $zone = $this->settings->timeZone($connection);
        $trigger = $context->trigger ?? (string) $this->settings->get($connection, 'invoice.trigger', 'on_payment');
        $reference = BuyerPayload::text($order->reference) ?? $order->localId;
        $note = $this->label($connection, 'invoice.note', $order->lang, null);

        return [
            'type' => $context->documentType,
            'order_number' => mb_substr($reference, 0, self::ORDER_NUMBER_MAX),
            'issue_date' => $context->now->setTimezone($zone)->format('Y-m-d'),
            'delivery_date' => $this->deliveryDate($connection, $order, $context)->setTimezone($zone)->format('Y-m-d'),
            'due_days' => $trigger === 'on_payment' ? 0 : max(0, (int) $this->settings->get($connection, 'invoice.due_days', 14)),
            'currency' => $order->currency,
            'language' => $this->mappings->language($connection, $order->lang, $order->source),
            'payment_method' => $this->mappings->paymentMethod($connection, $order, $context->paymentMethodCode),
            'prices_include_vat' => $gross,
            'exemption_reason' => $treatment->exemptionReason,
            'note' => $note === null ? null : str_replace('{reference}', $reference, $note),
            // The sandbox takes only invented buyer ids, flagged so (A.21, A.68).
            'made_up_details' => $connection->environment() === 'test' ? true : null,
        ];
    }

    /** The date of supply named by `invoice.delivery_date` (spec §10.1). */
    private function deliveryDate(Connection $connection, OrderSnapshot $order, InvoiceContext $context): \DateTimeImmutable
    {
        $setting = (string) $this->settings->get($connection, 'invoice.delivery_date', 'payment_date');

        try {
            $date = match ($setting) {
                'payment_date' => $context->paymentDate,
                'trigger_date' => $context->triggerDate,
                // An empty string would parse as now.
                'order_date' => trim($order->createdAt) === '' ? null : new \DateTimeImmutable($order->createdAt),
                default => null,
            };
        } catch (\Exception) {
            $date = null;
        }

        return $date ?? throw new OrderRefused(OrderRefused::DELIVERY_DATE_UNKNOWN, "invoice.delivery_date is {$setting}, but that date is not known for this invoice.");
    }

    /**
     * Runs the payload hook and checks its result again.
     *
     * @param array<string, mixed> $payload
     * @param list<string> $rates the rates of the order's own items (not the rounding item's 0 %)
     * @return array<string, mixed>
     */
    private function hook(Connection $connection, OrderSnapshot $order, array $payload, bool $gross, array $rates, ?string $token): array
    {
        if ($this->events === null) {
            return $payload;
        }

        $event = new InvoicePayloadEvent($payload, $order, $connection);

        try {
            $this->events->dispatch(InvoicePayloadEvent::NAME, [$event]);
        } catch (\Throwable $e) {
            // Only the class: the message of a listener may carry personal data.
            throw new OrderRefused(OrderRefused::PAYLOAD_HOOK_INVALID, 'A listener of ' . InvoicePayloadEvent::NAME . ' failed (' . $e::class . ').');
        }

        $after = $event->payload;
        $fail = static fn (string $why) => new OrderRefused(OrderRefused::PAYLOAD_HOOK_INVALID, 'A listener of ' . InvoicePayloadEvent::NAME . " {$why}.");

        foreach (self::PROTECTED as $field) {
            if (array_key_exists($field, $after) !== array_key_exists($field, $payload) || ($after[$field] ?? null) !== ($payload[$field] ?? null)) {
                throw $fail("changed {$field}");
            }
        }

        foreach (self::FORBIDDEN as $field) {
            if (array_key_exists($field, $after)) {
                throw $fail("set {$field}, which the package never sends");
            }
        }

        $customer = $after['customer'] ?? null;

        if (!is_array($customer)) {
            throw $fail('removed the customer');
        }

        foreach (self::PROTECTED_CUSTOMER as $field) {
            if (array_key_exists($field, $customer) !== array_key_exists($field, $payload['customer']) || ($customer[$field] ?? null) !== ($payload['customer'][$field] ?? null)) {
                throw $fail("changed customer.{$field}");
            }
        }

        $address = is_array($customer['address'] ?? null) ? $customer['address'] : [];
        $original = is_array($payload['customer']['address'] ?? null) ? $payload['customer']['address'] : [];

        foreach (self::PROTECTED_ADDRESS as $field) {
            if (array_key_exists($field, $address) !== array_key_exists($field, $original) || ($address[$field] ?? null) !== ($original[$field] ?? null)) {
                throw $fail("changed customer.address.{$field}");
            }
        }

        $items = $after['items'] ?? null;

        if (!is_array($items) || $items === [] || !array_is_list($items)) {
            throw $fail('left no items');
        }

        $before = $payload['items'];

        if (count($items) < count($before)) {
            throw $fail('removed items');
        }

        $key = $gross ? Amounts::GROSS : Amounts::NET;

        foreach ($items as $i => $item) {
            if (!is_array($item)) {
                throw $fail('left an item that is not an object');
            }

            if (isset($before[$i])) {
                foreach (['vat_rate', 'tax_treatment', Amounts::NET, Amounts::GROSS] as $field) {
                    // The price itself may change (the total is checked below), not which key carries it.
                    $same = in_array($field, [Amounts::NET, Amounts::GROSS], true)
                        ? array_key_exists($field, $item) === array_key_exists($field, $before[$i])
                        : array_key_exists($field, $item) === array_key_exists($field, $before[$i]) && ($item[$field] ?? null) === ($before[$i][$field] ?? null);

                    if (!$same) {
                        throw $fail($field === 'vat_rate' ? 'changed the VAT rate of an item' : ($field === 'tax_treatment' ? 'changed the tax treatment of an item' : 'changed the price key of an item'));
                    }
                }

                continue;
            }

            if (!in_array($item['vat_rate'] ?? null, $rates, true)) {
                throw $fail('added an item without a VAT rate of the invoice');
            }

            if (($item['tax_treatment'] ?? null) !== $token) {
                throw $fail('added an item without the tax treatment of the invoice');
            }

            if (!array_key_exists($key, $item)) {
                throw $fail('added an item without the price key of the invoice');
            }
        }

        try {
            $total = Amounts::total($items, $order->currency, $gross);
            $byRate = Amounts::byRate($items, $order->currency, $gross);
        } catch (OrderRefused $e) {
            throw $fail('left an item with an invalid amount: ' . $e->getMessage());
        }

        if ($total !== $order->total->amount_minor) {
            throw $fail('changed the items so they no longer add up to the order total');
        }

        // Moving an amount between rates, or between items of one rate, can keep the total but change the tax.
        if ($byRate !== Amounts::byRate($before, $order->currency, $gross)) {
            throw $fail('changed the tax base or VAT of a rate');
        }

        return $after;
    }

    /** @return array<string, mixed> */
    private function item(Connection $connection, string $description, string $unit, string $key, Money $price, string $rate, ?string $token): array
    {
        $max = $this->settings->get($connection, 'items.description_max', LineItems::DEFAULT_DESCRIPTION_MAX);
        $description = trim($description) === '' ? '-' : trim($description);

        return [
            'description' => mb_substr($description, 0, is_int($max) && $max > 0 ? $max : LineItems::DEFAULT_DESCRIPTION_MAX),
            'quantity' => '1',
            'unit' => $unit,
            $key => $price->toDecimalString(),
        ] + self::tax($rate, $token);
    }

    /** @return array{vat_rate: string, tax_treatment?: string} */
    private static function tax(string $rate, ?string $token): array
    {
        return $token === null ? ['vat_rate' => $rate] : ['vat_rate' => $rate, 'tax_treatment' => $token];
    }

    /**
     * @param array<string, true> $rates the goods lines' rates as keys
     * @throws OrderRefused DISCOUNT_MIXED_RATES
     */
    private static function singleRate(array $rates): string
    {
        if (count($rates) !== 1) {
            throw new OrderRefused(OrderRefused::DISCOUNT_MIXED_RATES, 'The order has a discount on the whole order, but its lines have ' . count($rates) . ' VAT rates (' . implode(', ', array_keys($rates)) . '), so the discount has no single rate.');
        }

        return (string) array_key_first($rates);
    }

    /** A money amount of the order in its currency; `$negate` gives the negative of its size (discounts). */
    private static function money(Money $money, string $currency, string $what, bool $negate = false): Money
    {
        if ($money->currency !== $currency) {
            throw new OrderRefused(OrderRefused::LINE_AMOUNT_INVALID, "{$what} is in {$money->currency}, not in the order currency {$currency}.");
        }

        return $negate ? new Money(-abs($money->amount_minor), $currency) : $money;
    }

    /**
     * A localized setting (`['en' => '…', 'sk' => '…']`): the order's language, then English, then the first text;
     * else the package's English string `$fallback`, or null without one.
     */
    private function label(Connection $connection, string $key, ?string $lang, ?string $fallback): ?string
    {
        $texts = $this->settings->get($connection, $key, []);
        $texts = is_array($texts) ? array_filter($texts, static fn ($t) => is_string($t) && trim($t) !== '') : [];
        $lang = $lang === null ? '' : strtolower(trim($lang));
        $text = $texts[$lang] ?? $texts[substr($lang, 0, 2)] ?? $texts['en'] ?? ($texts === [] ? null : reset($texts));

        return $text ?? ($fallback === null ? null : Lang::get($fallback));
    }
}
