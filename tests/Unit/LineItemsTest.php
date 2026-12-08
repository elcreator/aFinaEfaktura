<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The non-money part of an invoice line (spec §8.1): description, quantity and unit.
 */

use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\ValidationFailed;
use Elcreator\aFinaEfaktura\Items\LineItems;
use Elcreator\aFinaEfaktura\Mappings\EfakturaMappings;
use Elcreator\aFinaEfaktura\Mappings\MappingDomains;
use Elcreator\aFinaEfaktura\Support\Settings;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;

beforeEach(function () {
    efakturaBoot();
    $this->connection = efakturaBareConnection(FakeEfaktura::ORG);
    $this->lines = function (array $package = []): LineItems {
        $settings = new Settings(efakturaPackage($package));

        return new LineItems(new EfakturaMappings(new MappingRepository(), $settings), $settings);
    };
});

it('describes a line by its name, a decimal quantity and the default unit', function () {
    expect(($this->lines)()->describe($this->connection, efakturaLine(['quantity' => '2.000']), EFAKTURA_TEST_SOURCE))
        ->toBe(['description' => 'Water filter', 'quantity' => '2', 'unit' => 'ks']);
});

it('normalizes quantities and refuses those that are not positive decimals', function (string $quantity, ?string $sent) {
    $describe = fn () => ($this->lines)()->describe($this->connection, efakturaLine(['quantity' => $quantity]));

    if ($sent === null) {
        $e = efakturaCatch($describe);

        expect($e)->toBeInstanceOf(OrderRefused::class)->and($e->errorCode)->toBe(OrderRefused::LINE_QUANTITY_INVALID);
    } else {
        expect($describe()['quantity'])->toBe($sent);
    }
})->with([
    ['1', '1'], ['0.5', '0.5'], ['00.250', '0.25'], ['10', '10'], ['12.500000', '12.5'],
    ['0', null], ['0.000', null], ['-1', null], ['1e3', null], ['abc', null], ['', null],
]);

it('falls back to the SKU without a name and refuses a line with neither', function () {
    $sku = ($this->lines)()->describe($this->connection, efakturaLine(['name' => ' ', 'variantSku' => 'FLT-100-B']));
    $none = efakturaCatch(fn () => ($this->lines)()->describe($this->connection, efakturaLine(['name' => '', 'sku' => ''])));

    expect($sku['description'])->toBe('FLT-100-B')
        ->and($none)->toBeInstanceOf(OrderRefused::class)
        ->and($none->errorCode)->toBe(OrderRefused::LINE_NAME_MISSING);
});

it('cuts the description to items.description_max', function () {
    $long = efakturaLine(['name' => str_repeat('ž', 300)]);

    expect(mb_strlen(($this->lines)()->describe($this->connection, $long)['description']))->toBe(255)
        ->and(mb_strlen(($this->lines)(['items' => ['description_max' => 40]])->describe($this->connection, $long)['description']))->toBe(40);
});

it('takes the unit from efaktura.unit by the variant SKU, then *, then items.unit', function () {
    efakturaMapping($this->connection, MappingDomains::UNIT, 'sku:FLT-100-B', ['unit' => 'bal']);
    efakturaMapping($this->connection, MappingDomains::UNIT, '*', ['unit' => 'm'], EFAKTURA_TEST_SOURCE);

    $variant = ($this->lines)()->describe($this->connection, efakturaLine(['variantSku' => 'FLT-100-B']), EFAKTURA_TEST_SOURCE);
    $source = ($this->lines)()->describe($this->connection, efakturaLine(), EFAKTURA_TEST_SOURCE);
    $config = ($this->lines)(['items' => ['unit' => 'hod']])->describe($this->connection, efakturaLine(), 'other-shop');

    expect([$variant['unit'], $source['unit'], $config['unit']])->toBe(['bal', 'm', 'hod']);
});

it('sends no EAN even with send_ean on: the snapshot carries none (EKR-35)', function () {
    expect(($this->lines)(['items' => ['send_ean' => true]])->describe($this->connection, efakturaLine()))->not->toHaveKey('ean');
});

it('refuses a broken unit mapping, naming the key', function () {
    efakturaMapping($this->connection, MappingDomains::UNIT, '*', ['unit' => '']);

    $e = efakturaCatch(fn () => ($this->lines)()->describe($this->connection, efakturaLine()));

    expect($e)->toBeInstanceOf(OrderRefused::class)
        ->and($e->errorCode)->toBe(OrderRefused::MAPPING_INVALID)
        ->and($e->getMessage())->toContain('efaktura.unit *');
});

it('has the fake refuse a description over its limit, as efaktura.sk may', function () {
    $fake = FakeEfaktura::seeded();
    $client = efakturaClient($fake)['client'];
    $customer = ['name' => 'Example Buyer s.r.o.'];
    $item = fn (int $length) => ['description' => str_repeat('a', $length), 'quantity' => '1', 'unit' => 'ks', 'unit_price' => 100, 'vat_rate' => 23];

    $fits = $client->post('/v1/agent/invoices', ['customer' => $customer, 'items' => [$item(255)]]);
    $long = efakturaCatch(fn () => $client->post('/v1/agent/invoices', ['customer' => $customer, 'items' => [$item(256)]]));
    $fake->switch('item_description_max', null);
    $unlimited = $client->post('/v1/agent/invoices', ['customer' => $customer, 'items' => [$item(1000)]]);

    expect($fits->status)->toBe(201)
        ->and($long)->toBeInstanceOf(ValidationFailed::class)
        ->and(array_keys($long->fields))->toBe(['items[0].description'])
        ->and($unlimited->status)->toBe(201);
});
