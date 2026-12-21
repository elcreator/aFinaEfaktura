<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The invoice body for an order (spec §9, §10.2): rates, price mode, discounts, shipping, rounding, currency, the
 * payload hook. Every built body is created on the fake too, whose total must equal the order total.
 */

use Elcreator\aFina\Commerce\OrderTotals;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Invoice\Amounts;
use Elcreator\aFinaEfaktura\Invoice\InvoiceBuilder;
use Elcreator\aFinaEfaktura\Invoice\InvoiceContext;
use Elcreator\aFinaEfaktura\Invoice\InvoiceDraft;
use Elcreator\aFinaEfaktura\Invoice\InvoicePayloadEvent;
use Elcreator\aFinaEfaktura\Items\LineItems;
use Elcreator\aFinaEfaktura\Mappings\EfakturaMappings;
use Elcreator\aFinaEfaktura\Mappings\MappingDomains;
use Elcreator\aFinaEfaktura\Peppol\Eligibility;
use Elcreator\aFinaEfaktura\Support\Settings;
use Elcreator\aFinaEfaktura\Tax\TaxResolver;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;

/** An EUR (or other) amount in minor units. */
function efakturaMoney(int $minor, string $currency = 'EUR'): Money
{
    return new Money($minor, $currency);
}

/** Order totals; money in minor units. */
function efakturaTotals(array $o = []): OrderTotals
{
    $currency = $o['currency'] ?? 'EUR';
    $money = static fn (string $k) => isset($o[$k]) ? new Money($o[$k], $currency) : null;

    return new OrderTotals(null, null, $money('shippingNet'), $money('shippingGross'), $o['shippingTaxRate'] ?? null, $money('discountGross'), null, null,
        $o['pricesIncludeTax'] ?? null);
}

beforeEach(function () {
    efakturaBoot();
    $this->connection = efakturaBareConnection(FakeEfaktura::ORG, config: ['organization' => ['country' => 'SK']]);
    $this->context = new InvoiceContext(new DateTimeImmutable('2026-12-08T23:30:00Z'), new DateTimeImmutable('2026-12-08T10:00:00Z'));
    $this->builder = function (array $package = [], ?Dispatcher $events = null): InvoiceBuilder {
        $settings = new Settings(efakturaPackage($package));
        $mappings = new EfakturaMappings(new MappingRepository(), $settings);
        $tax = new TaxResolver($mappings, $settings);
        $buyers = new BuyerPayload($settings);

        return new InvoiceBuilder($tax, $mappings, $buyers, new LineItems($mappings, $settings), new Eligibility($settings, $buyers, $tax), $settings, $events);
    };
    $this->build = fn ($order, array $package = [], ?Connection $connection = null, ?InvoiceContext $context = null, ?Dispatcher $events = null): InvoiceDraft
        => ($this->builder)($package, $events)->build($connection ?? $this->connection, $order, $context ?? $this->context);
    $this->refused = function (callable $call, string $code, string $class = OrderRefused::class) {
        $e = efakturaCatch($call);

        expect($e)->toBeInstanceOf($class)->and($e->errorCode)->toBe($code);

        return $e;
    };
    // The same body on the fake: accepted, and totalled as the package predicts.
    $this->onFake = function (InvoiceDraft $draft): array {
        $fake = FakeEfaktura::seeded();
        $preview = efakturaFake($fake, 'POST', 'invoices?dry_run=true', $draft->payload);
        $created = efakturaFake($fake, 'POST', 'invoices', $draft->payload, ['Idempotency-Key' => 'k-' . md5(json_encode($draft->payload))]);

        expect($preview->status)->toBe(200, $preview->body)->and($created->status)->toBe(201, $created->body)
            ->and($created->data()['data']['total'])->toBe(round($draft->total->amount_minor / 100, 2))
            ->and($preview->data()['data']['total'])->toBe($created->data()['data']['total']);

        return $created->data()['data'];
    };
});

/** Every item has a rate, and the items add up to the order total exactly. */
function efakturaBalanced(InvoiceDraft $draft): void
{
    foreach ($draft->payload['items'] as $item) {
        expect($item)->toHaveKey('vat_rate');
    }

    expect(Amounts::total($draft->payload['items'], $draft->payload['currency'], $draft->payload['prices_include_vat']))->toBe($draft->total->amount_minor);
}

it('builds a VAT payer\'s invoice with prices without VAT', function () {
    $draft = ($this->build)(efakturaOrder());

    efakturaBalanced($draft);
    ($this->onFake)($draft);

    expect($draft->payload['items'])->toBe([['description' => 'Water filter', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '100.00', 'vat_rate' => '23']])
        ->and($draft->payload['prices_include_vat'])->toBeFalse()
        ->and($draft->roundingMinor)->toBe(0)
        ->and($draft->treatment->kind)->toBe('standard')
        ->and($draft->exchangeRate)->toBeNull();
});

it('builds prices with VAT from the gross unit price', function () {
    $order = efakturaOrder(['lines' => [efakturaLine(['pricesIncludeTax' => true, 'unit' => 12300, 'quantity' => '2'])], 'total' => 24600]);
    $draft = ($this->build)($order);

    efakturaBalanced($draft);
    ($this->onFake)($draft);

    expect($draft->payload['prices_include_vat'])->toBeTrue()
        ->and($draft->payload['items'][0])->toMatchArray(['unit_price_gross' => '123.00', 'quantity' => '2'])
        ->and($draft->payload['items'][0])->not->toHaveKey('unit_price');
});

it('prefers the stored net or gross unit price of the mode', function () {
    $net = efakturaOrder(['lines' => [efakturaLine(['unit' => 12300, 'net' => 10000, 'gross' => 12300, 'pricesIncludeTax' => null])],
        'totals' => efakturaTotals(['pricesIncludeTax' => false])]);
    $gross = efakturaOrder(['lines' => [efakturaLine(['unit' => 10000, 'net' => 10000, 'gross' => 12300, 'pricesIncludeTax' => null])]]);

    expect(($this->build)($net)->payload['items'][0]['unit_price'])->toBe('100.00')
        ->and(($this->build)($gross, ['tax' => ['prices_include_tax_default' => true]])->payload['items'][0]['unit_price_gross'])->toBe('123.00');
});

it('adds line and order discounts, the order discount without VAT when prices are without VAT', function () {
    $order = efakturaOrder([
        'lines' => [efakturaLine(['unit' => 10000, 'discount' => 1000])],
        // 100 − 10 = 90 net, the order discount 12.30 gross = 10.00 net: 80 net + 23 % = 98.40.
        'totals' => efakturaTotals(['discountGross' => 1230]),
        'total' => 9840,
    ]);
    $draft = ($this->build)($order);

    efakturaBalanced($draft);
    ($this->onFake)($draft);

    expect(array_column($draft->payload['items'], 'unit_price'))->toBe(['100.00', '-10.00', '-10.00'])
        ->and(array_column($draft->payload['items'], 'description'))->toBe(['Water filter', 'Discount: Water filter', 'Discount'])
        ->and(array_column($draft->payload['items'], 'vat_rate'))->toBe(['23', '23', '23']);
});

it('takes the order discount as charged when prices include VAT', function () {
    $order = efakturaOrder(['lines' => [efakturaLine(['unit' => 12300, 'pricesIncludeTax' => true])], 'totals' => efakturaTotals(['discountGross' => -1230]), 'total' => 11070]);
    $draft = ($this->build)($order);

    efakturaBalanced($draft);

    expect(array_column($draft->payload['items'], 'unit_price_gross'))->toBe(['123.00', '-12.30']);
});

it('converts a line discount into the price mode of the invoice by the rate VAT was charged at', function () {
    // Gross order, net invoice: 123.00 − 12.30 gross = 100.00 − 10.00 net, + 23 % = 110.70.
    $gross = efakturaLine(['unit' => 12300, 'net' => 10000, 'discount' => 1230, 'pricesIncludeTax' => true]);
    $net = ($this->build)(efakturaOrder(['lines' => [$gross], 'total' => 11070]), ['tax' => ['price_mode' => 'net']]);
    // A seller without VAT bills what the buyer paid: 100.00 − 10.00 net at the shop's 23 % = 123.00 − 12.30.
    $noVat = ($this->build)(efakturaOrder(['lines' => [efakturaLine(['unit' => 10000, 'gross' => 12300, 'discount' => 1000])], 'total' => 11070]),
        connection: efakturaBareConnection(FakeEfaktura::ORG_NEW, config: ['vat_payer' => 'no']));
    // Reverse charge: net prices, the gross discount without the shop's VAT.
    efakturaMapping($this->connection, MappingDomains::TAX_TREATMENT, 'country:CZ', ['tax_treatment' => 'reverse_charge', 'exemption_reason' => 'RC']);
    $reverse = ($this->build)(efakturaOrder(['lines' => [$gross], 'total' => 9000, 'billing' => efakturaAddress(['country' => 'CZ']),
        'customer' => efakturaCustomer(['vatId' => 'CZ12345678', 'taxId' => null])]));

    foreach ([$net, $noVat, $reverse] as $draft) {
        efakturaBalanced($draft);
        ($this->onFake)($draft);
    }

    expect(array_column($net->payload['items'], 'unit_price'))->toBe(['100.00', '-10.00'])
        ->and(array_column($noVat->payload['items'], 'unit_price'))->toBe(['123.00', '-12.30'])
        ->and(array_column($reverse->payload['items'], 'unit_price'))->toBe(['100.00', '-10.00'])
        ->and($net->roundingMinor + $noVat->roundingMinor + $reverse->roundingMinor)->toBe(0);
});

it('decides the conversion of a standard invoice by its resolved rate, not the shop rate', function () {
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, 'rate:0', ['vat_rate' => '23']);
    $line = efakturaLine(['unit' => 12300, 'net' => 10000, 'discount' => 1230, 'pricesIncludeTax' => true, 'taxRate' => '0']);
    $draft = ($this->build)(efakturaOrder(['lines' => [$line], 'total' => 11070]), ['tax' => ['price_mode' => 'net']]);

    efakturaBalanced($draft);
    ($this->onFake)($draft);

    expect(array_column($draft->payload['items'], 'unit_price'))->toBe(['100.00', '-10.00'])
        ->and(array_column($draft->payload['items'], 'vat_rate'))->toBe(['23', '23'])
        ->and($draft->roundingMinor)->toBe(0);

    // Without a net price the gross one is not passed off as net at the mapped 23 %.
    ($this->refused)(fn () => ($this->build)(efakturaOrder(['lines' => [efakturaLine(['unit' => 12300, 'pricesIncludeTax' => true, 'taxRate' => '0'])]]), ['tax' => ['price_mode' => 'net']]), OrderRefused::PRICE_MISSING);
});

it('refuses a line discount it cannot convert', function () {
    $line = efakturaLine(['unit' => 10000, 'net' => 10000, 'discount' => 1000, 'pricesIncludeTax' => null]);

    ($this->refused)(fn () => ($this->build)(efakturaOrder(['lines' => [$line], 'total' => 11070]), ['tax' => ['price_mode' => 'net']]), OrderRefused::DISCOUNT_UNCONVERTIBLE);
});

it('refuses an order discount over lines of several rates', function () {
    $order = efakturaOrder(['lines' => [efakturaLine(), efakturaLine(['lineKey' => 'l2', 'taxRate' => '5'])], 'totals' => efakturaTotals(['discountGross' => 500])]);

    ($this->refused)(fn () => ($this->build)($order), OrderRefused::DISCOUNT_MIXED_RATES);
});

it('adds shipping as a line at its own rate, or the shipping mapping, named by setting, method or default', function () {
    $order = fn (array $o = []) => efakturaOrder(['totals' => efakturaTotals(['shippingNet' => 500, 'shippingGross' => 615] + $o), 'total' => 12915] + array_intersect_key($o, ['shipping' => 1]));
    $rated = ($this->build)($order(['shippingTaxRate' => '23']));
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, 'shipping', ['vat_rate' => '23']);
    $mapped = ($this->build)($order(['shipping' => ['method' => 'Courier']]));
    $named = ($this->build)($order(['shippingTaxRate' => '23']), ['shipping' => ['line_name' => ['en' => 'Delivery']]]);

    efakturaBalanced($rated);
    ($this->onFake)($rated);

    expect($rated->payload['items'][1])->toBe(['description' => 'Shipping', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '5.00', 'vat_rate' => '23'])
        ->and($mapped->payload['items'][1]['description'])->toBe('Courier')
        ->and($named->payload['items'][1]['description'])->toBe('Delivery');
});

it('leaves shipping out without delivery, without totals or at no cost', function () {
    $totals = efakturaTotals(['shippingNet' => 500, 'shippingTaxRate' => '23']);

    expect(($this->build)(efakturaOrder(['totals' => $totals, 'deliveryRequired' => false]))->payload['items'])->toHaveCount(1)
        ->and(($this->build)(efakturaOrder())->payload['items'])->toHaveCount(1)
        ->and(($this->build)(efakturaOrder(['totals' => efakturaTotals(['shippingNet' => 0, 'shippingTaxRate' => '23'])]))->payload['items'])->toHaveCount(1);
});

it('refuses shipping stored only in the other price mode', function () {
    $order = efakturaOrder(['totals' => efakturaTotals(['shippingGross' => 615, 'shippingTaxRate' => '23']), 'total' => 12915]);

    ($this->refused)(fn () => ($this->build)($order), OrderRefused::PRICE_MISSING);
});

it('puts every line of a seller without VAT at 0 % with the price the buyer paid', function () {
    $connection = efakturaBareConnection(FakeEfaktura::ORG_NEW, config: ['vat_payer' => 'no']);
    $order = efakturaOrder([
        'lines' => [efakturaLine(['unit' => 10000, 'pricesIncludeTax' => true]), efakturaLine(['lineKey' => 'l2', 'unit' => 2000, 'taxRate' => '0', 'pricesIncludeTax' => false]),
            efakturaLine(['lineKey' => 'l3', 'unit' => 1000, 'gross' => 1500])],
        'totals' => efakturaTotals(['shippingGross' => 300, 'shippingNet' => 250, 'shippingTaxRate' => '20']),
        'total' => 13800,
    ]);
    $draft = ($this->build)($order, connection: $connection);

    efakturaBalanced($draft);
    ($this->onFake)($draft);

    expect(array_column($draft->payload['items'], 'vat_rate'))->toBe(['0', '0', '0', '0'])
        ->and(array_column($draft->payload['items'], 'unit_price'))->toBe(['100.00', '20.00', '15.00', '3.00'])
        ->and($draft->payload['prices_include_vat'])->toBeFalse();
});

it('never passes a known net price off as gross for a seller without VAT', function () {
    $connection = efakturaBareConnection(FakeEfaktura::ORG_NEW, config: ['vat_payer' => 'no']);

    ($this->refused)(fn () => ($this->build)(efakturaOrder(), connection: $connection), OrderRefused::PRICE_MISSING);
    ($this->refused)(fn () => ($this->build)(efakturaOrder(['lines' => [efakturaLine(['pricesIncludeTax' => true])], 'totals' => efakturaTotals(['shippingNet' => 500, 'shippingTaxRate' => '23'])]), connection: $connection), OrderRefused::PRICE_MISSING);
});

it('refuses without the seller\'s VAT status', function () {
    $connection = efakturaBareConnection(FakeEfaktura::ORG_NEW, config: ['vat_payer' => null]);

    ($this->refused)(fn () => ($this->build)(efakturaOrder(), connection: $connection), OrderRefused::VAT_STATUS_UNKNOWN);
});

it('builds reverse charge at 0 % with the treatment, the reason and the actual discount', function () {
    efakturaMapping($this->connection, MappingDomains::TAX_TREATMENT, 'country:CZ', ['tax_treatment' => 'reverse_charge', 'exemption_reason' => 'Prenesenie daňovej povinnosti']);
    $order = efakturaOrder([
        'billing' => efakturaAddress(['country' => 'CZ']),
        'customer' => efakturaCustomer(['vatId' => 'CZ12345678', 'taxId' => null]),
        'lines' => [efakturaLine(['unit' => 12300, 'net' => 10000, 'pricesIncludeTax' => true])],
        'totals' => efakturaTotals(['discountGross' => 1000, 'shippingNet' => 500, 'shippingGross' => 615, 'shippingTaxRate' => '23']),
        'total' => 9500,
    ]);
    $draft = ($this->build)($order);

    efakturaBalanced($draft);
    $record = ($this->onFake)($draft);

    expect(array_column($draft->payload['items'], 'unit_price'))->toBe(['100.00', '-10.00', '5.00'])
        ->and(array_unique(array_column($draft->payload['items'], 'vat_rate')))->toBe(['0'])
        ->and(array_unique(array_column($draft->payload['items'], 'tax_treatment')))->toBe(['reverse_charge'])
        ->and($draft->payload['exemption_reason'])->toBe('Prenesenie daňovej povinnosti')
        ->and($draft->payload['prices_include_vat'])->toBeFalse()
        ->and($record['exemption_reason'])->toBe('Prenesenie daňovej povinnosti')
        ->and($draft->peppol->expected)->toBeFalse();
});

it('builds an exempt supply and refuses reverse charge without a net price', function () {
    efakturaMapping($this->connection, MappingDomains::TAX_TREATMENT, '*', ['tax_treatment' => 'exempt', 'exemption_reason' => '§ 38 zákona o DPH']);
    $draft = ($this->build)(efakturaOrder(['total' => 10000]));

    efakturaBalanced($draft);
    ($this->onFake)($draft);

    expect($draft->payload['items'][0])->toMatchArray(['vat_rate' => '0', 'tax_treatment' => 'exempt', 'unit_price' => '100.00'])
        ->and($draft->peppol->expected)->toBeTrue();

    ($this->refused)(fn () => ($this->build)(efakturaOrder(['lines' => [efakturaLine(['pricesIncludeTax' => true])]])), OrderRefused::PRICE_MISSING);
});

it('refuses treatments that do not fit', function (array $mapping, array $order, array $config, string $code) {
    $connection = $config === [] ? $this->connection : efakturaBareConnection(FakeEfaktura::ORG_NEW, config: $config);
    efakturaMapping($connection, MappingDomains::TAX_TREATMENT, $mapping[0], $mapping[1]);

    ($this->refused)(fn () => ($this->build)(efakturaOrder($order), connection: $connection), $code);
})->with([
    'reverse charge without a VAT id' => [['*', ['tax_treatment' => 'reverse_charge', 'exemption_reason' => 'RC']], ['customer' => efakturaCustomer(['vatId' => null])], [], OrderRefused::REVERSE_CHARGE_NO_VAT_ID],
    'exempt without a reason' => [['*', ['tax_treatment' => 'exempt']], [], [], OrderRefused::EXEMPTION_REASON_MISSING],
    'reverse charge from a seller without VAT' => [['*', ['tax_treatment' => 'reverse_charge', 'exemption_reason' => 'RC']], [], ['vat_payer' => 'no', 'organization' => ['country' => 'SK']], OrderRefused::TAX_SCENARIO_UNSUPPORTED],
    'OSS from a seller without VAT' => [['*', ['tax_treatment' => 'oss']], ['billing' => efakturaAddress(['country' => 'CZ'])], ['vat_payer' => 'no', 'organization' => ['country' => 'SK']], OrderRefused::TAX_SCENARIO_UNSUPPORTED],
    'OSS for a Slovak buyer' => [['country:SK', ['tax_treatment' => 'oss']], [], [], OrderRefused::TAX_SCENARIO_UNSUPPORTED],
    'a token tax.treatments does not know' => [['*', ['tax_treatment' => 'margin_scheme']], [], [], OrderRefused::TAX_TREATMENT_UNKNOWN],
]);

it('resolves a rate by code, then the shop rate mapping, then the shop rate, then the wildcard', function () {
    $rate = fn (array $line) => ($this->build)(efakturaOrder(['lines' => [efakturaLine($line)]]), ['rounding' => ['tolerance_max_minor' => 100000, 'tolerance_minor' => 100000]])->payload['items'][0]['vat_rate'];
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, '*', ['vat_rate' => '5']);
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, 'rate:20', ['vat_rate' => '23']);
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, 'code:REDUCED', ['vat_rate' => '19']);
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, 'rate:8.875', ['vat_rate' => '5']);

    expect($rate(['taxRate' => '20', 'taxCode' => 'REDUCED']))->toBe('19')
        ->and($rate(['taxRate' => 'broken', 'taxCode' => 'REDUCED']))->toBe('19')
        ->and($rate(['taxRate' => '20.00']))->toBe('23')
        ->and($rate(['taxRate' => '8.8750']))->toBe('5')
        ->and($rate(['taxRate' => '23']))->toBe('23')
        ->and($rate(['taxRate' => null]))->toBe('5');
});

it('maps the rate 100 and refuses rates outside tax.allowed_rates, unreadable rates and missing ones', function () {
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, 'rate:100', ['vat_rate' => '23']);
    $order = fn (?string $rate) => efakturaOrder(['lines' => [efakturaLine(['taxRate' => $rate])]]);

    expect(($this->build)($order('100'))->payload['items'][0]['vat_rate'])->toBe('23');

    ($this->refused)(fn () => ($this->build)($order('20')), OrderRefused::INVALID_VAT_RATE);
    ($this->refused)(fn () => ($this->build)($order('abc')), OrderRefused::INVALID_VAT_RATE);
    $missing = ($this->refused)(fn () => ($this->build)($order(null)), OrderRefused::MAPPING_INVALID);

    expect($missing->getMessage())->toContain('vat_rate *');
});

it('canonicalises mapped rates and allowed rates', function () {
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, 'rate:20', ['vat_rate' => '23.0']);
    efakturaMapping($this->connection, MappingDomains::VAT_RATE, '*', ['vat_rate' => '05']);
    $package = ['tax' => ['allowed_rates' => ['0', '5.00', '19', '23.0']], 'rounding' => ['tolerance_minor' => 100000, 'tolerance_max_minor' => 100000]];
    $rate = fn (?string $shop) => ($this->build)(efakturaOrder(['lines' => [efakturaLine(['taxRate' => $shop])]]), $package)->payload['items'][0]['vat_rate'];

    expect($rate('20'))->toBe('23')->and($rate(null))->toBe('5')->and($rate('23.000'))->toBe('23');
});

it('checks the 0 % it writes itself against tax.allowed_rates', function () {
    efakturaMapping($this->connection, MappingDomains::TAX_TREATMENT, '*', ['tax_treatment' => 'exempt', 'exemption_reason' => '§ 38']);

    ($this->refused)(fn () => ($this->build)(efakturaOrder(['total' => 10000]), ['tax' => ['allowed_rates' => ['5', '19', '23']]]), OrderRefused::INVALID_VAT_RATE);
});

it('refuses an unknown or mixed price mode', function () {
    ($this->refused)(fn () => ($this->build)(efakturaOrder(['lines' => [efakturaLine(['pricesIncludeTax' => null])]])), OrderRefused::PRICE_MODE_UNKNOWN);
    ($this->refused)(fn () => ($this->build)(efakturaOrder(['lines' => [efakturaLine(), efakturaLine(['lineKey' => 'l2', 'pricesIncludeTax' => true])]])), OrderRefused::PRICE_MODE_MIXED);
});

it('sends only prices without VAT with tax.price_mode net', function () {
    $draft = ($this->build)(efakturaOrder(['lines' => [efakturaLine(['unit' => 12300, 'net' => 10000, 'pricesIncludeTax' => true])]]), ['tax' => ['price_mode' => 'net']]);

    efakturaBalanced($draft);

    expect($draft->payload['prices_include_vat'])->toBeFalse()->and($draft->payload['items'][0]['unit_price'])->toBe('100.00');

    ($this->refused)(fn () => ($this->build)(efakturaOrder(['lines' => [efakturaLine(['unit' => 12300, 'pricesIncludeTax' => true])]]), ['tax' => ['price_mode' => 'net']]), OrderRefused::PRICE_MISSING);
});

it('adds a rounding line within the tolerance and reviews a larger difference', function () {
    // 3 × 33.33 = 99.99 + 23 % = 122.99 (VAT rounded per line); the shop says 123.00.
    $order = fn (int $total) => efakturaOrder(['lines' => [efakturaLine(['unit' => 3333, 'quantity' => '3'])], 'total' => $total]);
    $draft = ($this->build)($order(12300));

    efakturaBalanced($draft);
    ($this->onFake)($draft);

    expect($draft->roundingMinor)->toBe(1)
        ->and(array_slice($draft->payload['items'], -1)[0])->toBe(['description' => 'Rounding', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '0.01', 'vat_rate' => '0']);

    $review = ($this->refused)(fn () => ($this->build)($order(12302)), ReviewRequired::TOTAL_MISMATCH, ReviewRequired::class);

    expect($review->details)->toBe(['expected_minor' => 12302, 'computed_minor' => 12299, 'difference_minor' => 3, 'tolerance_minor' => 1, 'currency' => 'EUR']);
});

it('caps the rounding tolerance at rounding.tolerance_max_minor', function () {
    $lines = array_map(static fn (int $i) => efakturaLine(['lineKey' => "l{$i}", 'unit' => 3333, 'quantity' => '3']), range(1, 8));
    $package = ['rounding' => ['tolerance_minor' => 1, 'tolerance_max_minor' => 5]];

    // 8 × 122.99 = 983.92; +5 passes, +6 does not though there are 8 lines.
    expect(($this->build)(efakturaOrder(['lines' => $lines, 'total' => 98397]), $package)->roundingMinor)->toBe(5);

    ($this->refused)(fn () => ($this->build)(efakturaOrder(['lines' => $lines, 'total' => 98398]), $package), ReviewRequired::TOTAL_MISMATCH, ReviewRequired::class);
});

it('carries the treatment on the rounding line only on a zero-rated invoice', function () {
    efakturaMapping($this->connection, MappingDomains::TAX_TREATMENT, '*', ['tax_treatment' => 'exempt', 'exemption_reason' => '§ 38']);
    $draft = ($this->build)(efakturaOrder(['total' => 10001]));

    efakturaBalanced($draft);
    ($this->onFake)($draft);

    expect(array_slice($draft->payload['items'], -1)[0])->toMatchArray(['unit_price' => '0.01', 'vat_rate' => '0', 'tax_treatment' => 'exempt']);
});

it('sends a fixed exchange rate dated by the delivery date and refuses without one', function () {
    $order = efakturaOrder(['currency' => 'CZK', 'lines' => [efakturaLine(['currency' => 'CZK', 'unit' => 250000])], 'total' => 307500]);
    $draft = ($this->build)($order, ['currency' => ['rate_source' => 'fixed', 'fixed' => ['CZK' => '0.0397']]]);

    efakturaBalanced($draft);
    $record = ($this->onFake)($draft);

    expect($draft->payload)->toMatchArray(['currency' => 'CZK', 'exchange_rate' => '0.0397'])
        ->and($draft->exchangeRate)->toBe(['rate' => '0.0397', 'source' => 'fixed', 'date' => '2026-12-08'])
        ->and($record['exchange_rate'])->toBe('0.0397');

    ($this->refused)(fn () => ($this->build)($order), OrderRefused::EXCHANGE_RATE_REQUIRED);
    ($this->refused)(fn () => ($this->build)($order, ['currency' => ['rate_source' => 'fixed', 'fixed' => ['CZK' => '0']]]), OrderRefused::EXCHANGE_RATE_REQUIRED);
});

it('refuses amounts in another currency than the order', function () {
    ($this->refused)(fn () => ($this->build)(efakturaOrder(['lines' => [efakturaLine(['currency' => 'CZK'])]])), OrderRefused::LINE_AMOUNT_INVALID);
});

it('fills the header: Bratislava dates, due days, delivery date, payment method, language, note and the sandbox flag', function () {
    efakturaMapping($this->connection, MappingDomains::PAYMENT_METHOD, 'card', ['payment_method' => 'card']);
    efakturaMapping($this->connection, MappingDomains::LANGUAGE, 'sk', ['language' => 'sk']);
    $context = new InvoiceContext(new DateTimeImmutable('2026-12-08T23:30:00Z'), new DateTimeImmutable('2026-12-07T10:00:00Z'), paymentMethodCode: 'card');
    $draft = ($this->build)(efakturaOrder(['lang' => 'sk']), ['invoice' => ['note' => ['sk' => 'Objednávka {reference}']]], context: $context);

    expect($draft->payload)->toMatchArray([
        'type' => 'invoice',
        'order_number' => 'DEMO-1001',
        'issue_date' => '2026-12-09',
        'delivery_date' => '2026-12-07',
        'due_days' => 0,
        'currency' => 'EUR',
        'language' => 'sk',
        'payment_method' => 'card',
        'note' => 'Objednávka DEMO-1001',
        'made_up_details' => true,
    ])->and(array_intersect_key($draft->payload, array_flip(InvoiceBuilder::FORBIDDEN)))->toBe([]);
});

it('takes due days on other triggers, the order date or trigger date, and leaves the sandbox flag out on live', function () {
    $live = efakturaBareConnection(FakeEfaktura::ORG_LIVE, 'live', config: ['organization' => ['country' => 'SK']]);
    $context = new InvoiceContext(new DateTimeImmutable('2026-12-10T08:00:00Z'), triggerDate: new DateTimeImmutable('2026-12-09T08:00:00Z'), trigger: 'on_status');
    $order = efakturaOrder(['createdAt' => '2026-12-01T23:30:00Z', 'reference' => null]);

    $byOrder = ($this->build)($order, ['invoice' => ['delivery_date' => 'order_date']], $live, $context);
    $byTrigger = ($this->build)($order, ['invoice' => ['delivery_date' => 'trigger_date']], $live, $context);

    expect($byOrder->payload)->toMatchArray(['due_days' => 14, 'delivery_date' => '2026-12-02', 'order_number' => '1001'])
        ->and($byOrder->payload)->not->toHaveKey('made_up_details')
        ->and($byTrigger->payload['delivery_date'])->toBe('2026-12-09');

    ($this->refused)(fn () => ($this->build)($order, connection: $live, context: $context), OrderRefused::DELIVERY_DATE_UNKNOWN);
    ($this->refused)(fn () => ($this->build)($order, ['invoice' => ['delivery_date' => 'someday']], $live, $context), OrderRefused::DELIVERY_DATE_UNKNOWN);
    ($this->refused)(fn () => ($this->build)(efakturaOrder(['createdAt' => ' ', 'reference' => null]), ['invoice' => ['delivery_date' => 'order_date']], $live, $context), OrderRefused::DELIVERY_DATE_UNKNOWN);
});

it('builds without any call or write, the same body twice', function () {
    $fake = FakeEfaktura::seeded();
    $builder = ($this->builder)();
    $first = $builder->build($this->connection, efakturaOrder(), $this->context);
    $second = $builder->build($this->connection, efakturaOrder(), $this->context);

    expect($fake->calls())->toBe([])->and($second->payload)->toBe($first->payload);
});

it('lets a listener add fields and an item at a rate of the invoice', function () {
    $events = new Dispatcher(Container::getInstance());
    $events->listen(InvoicePayloadEvent::NAME, function (InvoicePayloadEvent $event) {
        $event->payload['note'] = 'Contract 2026/15';
        $event->payload['customer']['address']['street'] = 'Testová 2';
        $event->payload['customer']['name'] = 'Example Buyer, s.r.o.';
        $event->payload['items'][0]['unit_price'] = '90.00';
        $event->payload['items'][] = ['description' => 'Service', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '10.00', 'vat_rate' => '23'];
    });
    $draft = ($this->build)(efakturaOrder(), events: $events);

    efakturaBalanced($draft);

    expect($draft->payload['note'])->toBe('Contract 2026/15')->and($draft->payload['items'])->toHaveCount(2)
        ->and($draft->payload['customer']['address'])->toMatchArray(['street' => 'Testová 2', 'country' => 'SK']);
});

it('refuses a listener that changes what it may not', function (Closure $change) {
    $events = new Dispatcher(Container::getInstance());
    $events->listen(InvoicePayloadEvent::NAME, function (InvoicePayloadEvent $event) use ($change) {
        $change($event);
    });
    efakturaMapping($this->connection, MappingDomains::TAX_TREATMENT, '*', ['tax_treatment' => 'standard']);

    $e = ($this->refused)(fn () => ($this->build)(efakturaOrder(['totals' => efakturaTotals(['shippingNet' => 0])]), events: $events), OrderRefused::PAYLOAD_HOOK_INVALID);

    expect($e->getMessage())->not->toContain('secret buyer note');
})->with([
    'type' => [fn ($e) => $e->payload['type'] = 'proforma'],
    'currency' => [fn ($e) => $e->payload['currency'] = 'CZK'],
    'issue date' => [fn ($e) => $e->payload['issue_date'] = '2026-12-01'],
    'delivery date' => [fn ($e) => $e->payload['delivery_date'] = '2026-12-01'],
    'delivery date removed' => [function ($e) { unset($e->payload['delivery_date']); }],
    'buyer DIČ' => [fn ($e) => $e->payload['customer']['dic'] = '2099000002'],
    'buyer IČ DPH removed' => [function ($e) { unset($e->payload['customer']['ic_dph']); }],
    'buyer country' => [fn ($e) => $e->payload['customer']['address']['country'] = 'CZ'],
    'buyer address removed' => [function ($e) { unset($e->payload['customer']['address']); }],
    'price mode' => [fn ($e) => $e->payload['prices_include_vat'] = true],
    'exemption reason added' => [fn ($e) => $e->payload['exemption_reason'] = 'x'],
    'sandbox flag removed' => [function ($e) { unset($e->payload['made_up_details']); }],
    'sandbox flag added to the buyer' => [fn ($e) => $e->payload['customer']['made_up_details'] = true],
    'exchange rate added' => [fn ($e) => $e->payload['exchange_rate'] = '1'],
    'already paid' => [fn ($e) => $e->payload['already_paid'] = true],
    'invoice number' => [fn ($e) => $e->payload['invoice_number'] = 'FA1'],
    'due date' => [fn ($e) => $e->payload['due_date'] = '2026-12-31'],
    'item rate' => [fn ($e) => $e->payload['items'][0]['vat_rate'] = '19'],
    'item treatment' => [fn ($e) => $e->payload['items'][0]['tax_treatment'] = 'exempt'],
    'item price key' => [function ($e) { $e->payload['items'][0]['unit_price_gross'] = $e->payload['items'][0]['unit_price']; unset($e->payload['items'][0]['unit_price']); }],
    'item removed' => [function ($e) { $e->payload['items'] = []; }],
    'item added at another rate' => [fn ($e) => $e->payload['items'][] = ['description' => 'x', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '0.00', 'vat_rate' => '19', 'tax_treatment' => 'standard']],
    'item added at the rounding 0 %' => [fn ($e) => $e->payload['items'][] = ['description' => 'x', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '0.00', 'vat_rate' => '0', 'tax_treatment' => 'standard']],
    'item added without the treatment' => [fn ($e) => $e->payload['items'][] = ['description' => 'x', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '0.00', 'vat_rate' => '23']],
    'total broken' => [fn ($e) => $e->payload['items'][0]['unit_price'] = '99.00'],
    'throws' => [fn ($e) => throw new RuntimeException('secret buyer note')],
]);

it('refuses a listener that changes the price key of a gross invoice at the same total', function () {
    $events = new Dispatcher(Container::getInstance());
    $events->listen(InvoicePayloadEvent::NAME, function (InvoicePayloadEvent $event) {
        $event->payload['items'][0]['unit_price'] = '100.00';
    });

    ($this->refused)(fn () => ($this->build)(efakturaOrder(['lines' => [efakturaLine(['unit' => 12300, 'pricesIncludeTax' => true])]]), events: $events), OrderRefused::PAYLOAD_HOOK_INVALID);
});

it('refuses a listener that moves an amount between rates at the same total', function (bool $gross) {
    $events = new Dispatcher(Container::getInstance());
    $events->listen(InvoicePayloadEvent::NAME, function (InvoicePayloadEvent $event) use ($gross) {
        $key = $gross ? 'unit_price_gross' : 'unit_price';
        // Gross: 1.00 moves from 23 % to 5 %. Net: 1.00 at 23 % (1.23) for 1.17 at 5 % (1.2285 → 1.23).
        $event->payload['items'][0][$key] = $gross ? '122.00' : '99.00';
        $event->payload['items'][1][$key] = $gross ? '106.00' : '101.17';
    });
    $lines = [efakturaLine(['unit' => $gross ? 12300 : 10000, 'pricesIncludeTax' => $gross]), efakturaLine(['lineKey' => 'l2', 'taxRate' => '5', 'unit' => $gross ? 10500 : 10000, 'pricesIncludeTax' => $gross])];

    ($this->refused)(fn () => ($this->build)(efakturaOrder(['lines' => $lines, 'total' => 22800]), events: $events), OrderRefused::PAYLOAD_HOOK_INVALID);
})->with(['gross' => [true], 'net' => [false]]);

it('refuses a listener that moves an amount between items of one rate, and lets one rename an item', function () {
    // Two items of 0.02 at 23 % have no VAT each (0.0046 rounds to 0); 0.03 + 0.00 keeps the total 0.04 but gains 0.01 VAT.
    $lines = [efakturaLine(['unit' => 2]), efakturaLine(['lineKey' => 'l2', 'unit' => 2])];
    $order = efakturaOrder(['lines' => $lines, 'total' => 4]);
    $hook = function (Closure $change) {
        $events = new Dispatcher(Container::getInstance());
        $events->listen(InvoicePayloadEvent::NAME, fn (InvoicePayloadEvent $e) => $change($e));

        return $events;
    };
    $shift = $hook(function (InvoicePayloadEvent $e) {
        $e->payload['items'][0]['unit_price'] = '0.03';
        $e->payload['items'][1]['unit_price'] = '0.00';
    });
    $rename = $hook(fn (InvoicePayloadEvent $e) => $e->payload['items'][1]['description'] = 'Water filter, spare');

    expect(Amounts::total([['quantity' => '1', 'unit_price' => '0.03', 'vat_rate' => '23'], ['quantity' => '1', 'unit_price' => '0.00', 'vat_rate' => '23']], 'EUR', false))->toBe(4)
        ->and(($this->build)($order, events: $rename)->payload['items'][1]['description'])->toBe('Water filter, spare');

    ($this->refused)(fn () => ($this->build)($order, events: $shift), OrderRefused::PAYLOAD_HOOK_INVALID);
});

it('refuses a listener that adds, changes or removes the exchange rate', function (Closure $change) {
    $events = new Dispatcher(Container::getInstance());
    $events->listen(InvoicePayloadEvent::NAME, fn (InvoicePayloadEvent $e) => $change($e));
    $order = efakturaOrder(['currency' => 'CZK', 'lines' => [efakturaLine(['currency' => 'CZK', 'unit' => 250000])], 'total' => 307500]);

    ($this->refused)(fn () => ($this->build)($order, ['currency' => ['rate_source' => 'fixed', 'fixed' => ['CZK' => '0.0397']]], events: $events), OrderRefused::PAYLOAD_HOOK_INVALID);
})->with([
    'changed' => [fn ($e) => $e->payload['exchange_rate'] = '0.04'],
    'removed' => [function ($e) { unset($e->payload['exchange_rate']); }],
]);

it('returns the Peppol decision, the participant and the recipient with each id apart', function () {
    $draft = ($this->build)(efakturaOrder());

    expect($draft->peppol->expected)->toBeTrue()
        ->and((string) $draft->participant)->toBe('9915:' . EFAKTURA_BUYER_DIC)
        ->and([$draft->recipient->companyId, $draft->recipient->taxId, $draft->recipient->vatId, $draft->recipient->peppolScheme, $draft->recipient->peppolId])
        ->toBe([EFAKTURA_BUYER_ICO, EFAKTURA_BUYER_DIC, EFAKTURA_BUYER_VAT, '9915', EFAKTURA_BUYER_DIC]);
});

it('computes exact amounts and refuses bad ones', function () {
    expect(Amounts::times(3333, '3'))->toBe(9999)
        ->and(Amounts::times(1999, '0.5'))->toBe(1000)
        ->and(Amounts::times(-1999, '0.5'))->toBe(-1000)
        ->and(Amounts::vat(9999, '23'))->toBe(2300)
        ->and(Amounts::vat(10000, '8.875'))->toBe(888)
        ->and(Amounts::netOf(1230, '23'))->toBe(1000)
        ->and(Amounts::minor('12.3', 'EUR'))->toBe(1230);

    foreach ([fn () => Amounts::times(100, '1e3'), fn () => Amounts::minor('1.001', 'EUR'), fn () => Amounts::times(PHP_INT_MAX, '2'),
        fn () => Amounts::total([['quantity' => '1', 'unit_price' => '1', 'unit_price_gross' => '1', 'vat_rate' => '0']], 'EUR', false),
        fn () => Amounts::total([['quantity' => '1', 'unit_price_gross' => '1', 'vat_rate' => '0']], 'EUR', false)] as $bad) {
        expect(efakturaCatch($bad)->errorCode)->toBe(OrderRefused::LINE_AMOUNT_INVALID);
    }
});

it('decides about Peppol from the same facts of the order as the answer to aFina', function () {
    $context = new InvoiceContext(new DateTimeImmutable('2027-01-15T10:00:00Z'), new DateTimeImmutable('2027-01-15T10:00:00Z'));
    $reasons = fn (array $order) => ($this->build)(efakturaOrder($order), context: $context)->peppol->reasons;

    expect($reasons([]))->toBe(['domestic_b2b'])
        ->and($reasons(['shipping' => []]))->toBe(['delivery_country_unknown'])
        ->and($reasons(['lines' => [efakturaLine(['taxRate' => '0'])], 'total' => 10000]))->toBe(['supply_vat_unknown']);
});
