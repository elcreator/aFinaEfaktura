<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The buyer of an invoice (spec §7): the whole `customer` from the snapshot, the three Slovak company ids kept apart,
 * the DIČ checked against the IČ DPH and never derived by default, and no personal data in errors.
 */

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Buyers\BuyerIds;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Exceptions\ValidationFailed;
use Elcreator\aFinaEfaktura\Http\OutcomeMapper;
use Elcreator\aFinaEfaktura\Support\Settings;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;

beforeEach(function () {
    efakturaBoot();
    $this->connection = efakturaBareConnection(FakeEfaktura::ORG);
    $this->build = fn (OrderSnapshot $order, array $package = [], ?Connection $connection = null) => (new BuyerPayload(new Settings(efakturaPackage($package))))
        ->build($connection ?? $this->connection, $order);
});

it('sends a company with its name, the three ids apart, the billing address and its contacts', function () {
    $buyer = ($this->build)(efakturaOrder());

    expect($buyer->customer)->toBe([
        'name' => 'Example Buyer s.r.o.',
        'ico' => EFAKTURA_BUYER_ICO,
        'dic' => EFAKTURA_BUYER_DIC,
        'ic_dph' => EFAKTURA_BUYER_VAT,
        'address' => ['street' => 'Testová 1', 'city' => 'Bratislava', 'postalCode' => '81101', 'country' => 'SK'],
        'email' => 'buyer@example.test',
        'phone' => '+421900000001',
    ])
        ->and($buyer->isCompany)->toBeTrue()
        ->and($buyer->country)->toBe('SK')
        ->and($buyer->findings)->toBe([])
        ->and(array_keys($buyer->customer))->each->toBeIn(BuyerPayload::FIELDS);
});

it('sends a private person without contacts by default, with them when send_contact.person is on', function () {
    $order = efakturaOrder(['customer' => efakturaPerson()]);

    $default = ($this->build)($order);
    $contact = ($this->build)($order, ['buyers' => ['send_contact' => ['person' => true]]]);
    $companyOff = ($this->build)(efakturaOrder(), ['buyers' => ['send_contact' => ['company' => false]]]);

    expect($default->customer)->toBe(['name' => 'Jana Example', 'address' => ['street' => 'Testová 1', 'city' => 'Bratislava', 'postalCode' => '81101', 'country' => 'SK']])
        ->and($default->isCompany)->toBeFalse()
        ->and($contact->customer)->toHaveKeys(['email', 'phone'])
        ->and($companyOff->customer)->not->toHaveKeys(['email', 'phone']);
});

it('takes the names from the billing address when the customer has none, and refuses an order naming no buyer', function () {
    $fromAddress = ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['company' => null]), 'billing' => efakturaAddress(['company' => 'Address Company s.r.o.'])]));
    $person = ($this->build)(efakturaOrder(['customer' => null, 'billing' => efakturaAddress(['name' => 'Peter Example'])]));
    $nobody = efakturaCatch(fn () => ($this->build)(efakturaOrder(['customer' => efakturaPerson(['name' => ' ']), 'billing' => efakturaAddress()])));

    expect($fromAddress->customer['name'])->toBe('Address Company s.r.o.')
        ->and($person->customer['name'])->toBe('Peter Example')
        ->and($person->customer)->not->toHaveKeys(['ico', 'dic', 'ic_dph'])
        ->and($nobody)->toBeInstanceOf(OrderRefused::class)
        ->and($nobody->errorCode)->toBe(OrderRefused::BUYER_NAME_MISSING);
});

it('never puts the IČO into the DIČ, and leaves out an IČO that is not 8 digits with a Peppol-only finding', function () {
    $noDic = ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['taxId' => null, 'vatId' => null])]));
    $badIco = ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['companyId' => '1234 567'])]));

    expect($noDic->customer)->toHaveKey('ico', EFAKTURA_BUYER_ICO)
        ->and($noDic->customer)->not->toHaveKeys(['dic', 'ic_dph'])
        ->and($badIco->customer)->not->toHaveKey('ico')
        ->and($badIco->findingCodes())->toBe([ReviewRequired::BUYER_ICO_INVALID])
        ->and($badIco->findings[0]->peppolOnly)->toBeTrue()
        ->and($badIco->findings[0]->fields)->toBe(['ico']);
});

it('normalizes whitespace in the ids as the kernel does', function () {
    $buyer = ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['companyId' => '99 000 001', 'taxId' => '2099 000 001', 'vatId' => 'sk 2099000001'])]));

    expect([$buyer->customer['ico'], $buyer->customer['dic'], $buyer->customer['ic_dph']])->toBe([EFAKTURA_BUYER_ICO, EFAKTURA_BUYER_DIC, EFAKTURA_BUYER_VAT]);
});

it('does not derive the DIČ from the IČ DPH by default, and does only when derive_dic_from_vat is on', function () {
    $order = efakturaOrder(['customer' => efakturaCustomer(['taxId' => null])]);

    $default = ($this->build)($order);
    $derived = ($this->build)($order, ['buyers' => ['derive_dic_from_vat' => true]]);
    $foreign = ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['taxId' => null, 'vatId' => 'CZ12345678'])]), ['buyers' => ['derive_dic_from_vat' => true]]);

    expect($default->customer)->not->toHaveKey('dic')
        ->and($default->ids->dicDerived)->toBeFalse()
        ->and($derived->customer['dic'])->toBe(EFAKTURA_BUYER_DIC)
        ->and($derived->ids->dicDerived)->toBeTrue()
        ->and($foreign->customer)->not->toHaveKey('dic');
});

it('reads an IČ DPH typed into the DIČ field as the IČ DPH, never as the DIČ, and stops when it is another one', function () {
    $alone = ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['taxId' => EFAKTURA_BUYER_VAT, 'vatId' => null])]));
    $same = ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['taxId' => EFAKTURA_BUYER_VAT])]));
    $other = efakturaCatch(fn () => ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['taxId' => 'SK2099000999'])])));

    expect($alone->customer)->not->toHaveKey('dic')
        ->and($alone->customer['ic_dph'])->toBe(EFAKTURA_BUYER_VAT)
        ->and($same->customer)->not->toHaveKey('dic')
        ->and($same->customer['ic_dph'])->toBe(EFAKTURA_BUYER_VAT)
        ->and($other)->toBeInstanceOf(ReviewRequired::class)
        ->and($other->errorCode)->toBe(ReviewRequired::BUYER_IDS_MISMATCH);
});

it('stops for review when the DIČ differs from the digits of a Slovak IČ DPH, naming fields without values', function () {
    $e = efakturaCatch(fn () => ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['taxId' => '2099000002'])])));
    $foreign = ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['vatId' => 'CZ2099000002'])]));

    expect($e)->toBeInstanceOf(ReviewRequired::class)
        ->and($e->errorCode)->toBe(ReviewRequired::BUYER_IDS_MISMATCH)
        ->and($e->subjectKey)->toBe('order:' . EFAKTURA_TEST_SOURCE . ':1001')
        ->and($e->details)->toBe(['fields' => ['dic', 'ic_dph']])
        ->and($e->getMessage())->not->toContain('2099000002')->not->toContain(EFAKTURA_BUYER_VAT)
        ->and($foreign->customer['dic'])->toBe(EFAKTURA_BUYER_DIC);
});

it('maps a stored country name by buyers.country_map and refuses one it does not know', function () {
    $order = efakturaOrder(['billing' => efakturaAddress(['country' => null, 'countryText' => 'Slovensko'])]);

    $mapped = ($this->build)($order, ['buyers' => ['country_map' => ['slovensko' => 'sk']]]);
    $unknown = efakturaCatch(fn () => ($this->build)($order));

    expect($mapped->customer['address']['country'])->toBe('SK')
        ->and($mapped->country)->toBe('SK')
        ->and($unknown)->toBeInstanceOf(OrderRefused::class)
        ->and($unknown->errorCode)->toBe(OrderRefused::COUNTRY_UNKNOWN)
        ->and($unknown->getMessage())->not->toContain('Slovensko');
});

it('joins the address lines, leaves out empty fields and the region, and sends no address without one', function () {
    $joined = ($this->build)(efakturaOrder(['billing' => efakturaAddress(['line2' => 'Budova B', 'city' => null, 'region' => 'BA'])]));
    $none = ($this->build)(efakturaOrder(['billing' => null]));

    expect($joined->customer['address'])->toBe(['street' => 'Testová 1, Budova B', 'postalCode' => '81101', 'country' => 'SK'])
        ->and($none->customer)->not->toHaveKey('address')
        ->and($none->country)->toBeNull();
});

it('sends only valid contacts: an E.164 phone, 00 read as +, and a valid email', function (?string $phone, ?string $sent) {
    $buyer = ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['phone' => $phone, 'email' => 'not an email'])]));

    expect($buyer->customer['phone'] ?? null)->toBe($sent)
        ->and($buyer->customer)->not->toHaveKey('email');
})->with([
    'spaces' => ['+421 900 000 001', '+421900000001'],
    '00 prefix' => ['00421 (900) 000-001', '+421900000001'],
    'national' => ['0900 000 001', null],
    'too short' => ['+42190', null],
    'none' => [null, null],
]);

it('cuts long texts to 255 characters', function () {
    $buyer = ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['company' => str_repeat('Á', 300)])]));

    expect(mb_strlen($buyer->customer['name']))->toBe(255);
});

it('builds a customer the fake accepts, and the fake refuses unknown address keys while strict', function () {
    $fake = FakeEfaktura::seeded();
    $client = efakturaClient($fake)['client'];
    $item = ['description' => 'Water filter', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => 100, 'vat_rate' => 23];
    $customer = ($this->build)(efakturaOrder())->customer;

    $created = $client->post('/v1/agent/invoices', ['customer' => $customer, 'items' => [$item], 'made_up_details' => true]);
    $bad = efakturaCatch(fn () => $client->post('/v1/agent/invoices', ['customer' => ['address' => ['zip' => '81101'] + $customer['address']] + $customer,
        'items' => [$item], 'made_up_details' => true]));
    $fake->switch('customer_address_strict', false);
    $loose = $client->post('/v1/agent/invoices', ['customer' => ['address' => ['zip' => '81101'] + $customer['address']] + $customer, 'items' => [$item], 'made_up_details' => true]);

    expect($created->status)->toBe(201)
        ->and($bad)->toBeInstanceOf(ValidationFailed::class)
        ->and(array_keys($bad->fields))->toBe(['customer.address.zip'])
        ->and($loose->status)->toBe(201);
});

it('keeps buyer data out of every refusal and its kernel outcome', function () {
    $orders = [
        efakturaOrder(['customer' => efakturaPerson(['name' => null, 'email' => 'secret.buyer@example.test']), 'billing' => efakturaAddress(['line1' => 'Tajná 7'])]),
        efakturaOrder(['billing' => efakturaAddress(['country' => null, 'countryText' => 'Tajná krajina'])]),
        efakturaOrder(['customer' => efakturaCustomer(['taxId' => '2099000777'])]),
    ];
    $mapper = new OutcomeMapper();

    foreach ($orders as $order) {
        $e = efakturaCatch(fn () => ($this->build)($order));
        $outcome = $mapper->map($e);

        foreach ([$e->getMessage(), json_encode($outcome), json_encode($e instanceof ReviewRequired ? $e->details : [])] as $text) {
            expect($text)->not->toContain('secret.buyer')->not->toContain('Tajná')->not->toContain('2099000777')
                ->not->toContain('Example Buyer')->not->toContain(EFAKTURA_BUYER_ICO);
        }
    }
});

it('treats the company type, a company name or an IČO as a company buyer', function () {
    expect(BuyerPayload::isCompany(efakturaOrder(['customer' => efakturaPerson(['type' => 'company'])])))->toBeTrue()
        ->and(BuyerPayload::isCompany(efakturaOrder(['customer' => efakturaPerson(['companyId' => EFAKTURA_BUYER_ICO])])))->toBeTrue()
        ->and(BuyerPayload::isCompany(efakturaOrder(['customer' => efakturaPerson(), 'billing' => efakturaAddress(['company' => 'X s.r.o.'])])))->toBeTrue()
        ->and(BuyerPayload::isCompany(efakturaOrder(['customer' => efakturaPerson()])))->toBeFalse();
});

it('compares only a Slovak IČ DPH with the DIČ, and two supplied VAT ids of any country with each other', function () {
    expect((new BuyerIds(null, '2099000001', 'SK2099000001'))->mismatched())->toBeFalse()
        ->and((new BuyerIds(null, '2099000001', 'SK2099000002'))->mismatched())->toBeTrue()
        ->and((new BuyerIds(null, '2099000001', 'CZ2099000002'))->mismatched())->toBeFalse()
        ->and((new BuyerIds(null, null, 'SK2099000002'))->mismatched())->toBeFalse()
        ->and((new BuyerIds(null, null, 'SK2099000002', taxIdAsVatId: 'SK2099000003'))->mismatched())->toBeTrue()
        ->and((new BuyerIds(null, null, 'SK2099000002', taxIdAsVatId: 'CZ2099000003'))->mismatched())->toBeTrue()
        ->and((new BuyerIds(null, null, 'CZ12345678', taxIdAsVatId: 'SK2099000001'))->mismatched())->toBeTrue()
        ->and((new BuyerIds(null, null, 'CZ12345678', taxIdAsVatId: 'cz-1234.5678'))->mismatched())->toBeFalse();
});

it('checks and sends the IČ DPH without separators, so a dash or dot cannot hide a DIČ that differs', function () {
    $dashed = efakturaCatch(fn () => ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['taxId' => '2099000999', 'vatId' => 'SK2099-000001'])])));
    $dotted = ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['taxId' => '2099-000-001', 'vatId' => 'sk 2099.000.001'])]));

    expect($dashed)->toBeInstanceOf(ReviewRequired::class)
        ->and($dashed->errorCode)->toBe(ReviewRequired::BUYER_IDS_MISMATCH)
        ->and($dotted->customer['ic_dph'])->toBe(EFAKTURA_BUYER_VAT)
        ->and($dotted->customer['dic'])->toBe(EFAKTURA_BUYER_DIC)
        ->and(BuyerIds::normalized(" sk\u{00A0}2099-000.001 "))->toBe(EFAKTURA_BUYER_VAT)
        ->and(BuyerIds::normalized(' - '))->toBeNull();
});

it('gives orders whose source or id hold a colon different review subjects', function () {
    $a = BuyerPayload::subjectKey(efakturaOrder(['source' => 'shop:a', 'localId' => '1']));
    $b = BuyerPayload::subjectKey(efakturaOrder(['source' => 'shop', 'localId' => 'a:1']));

    expect($a)->not->toBe($b)
        ->and($a)->toBe('order:shop%3Aa:1')
        ->and(BuyerPayload::subjectKey(efakturaOrder()))->toBe('order:' . EFAKTURA_TEST_SOURCE . ':1001');
});

it('stops an order whose tax id field holds another VAT id than the VAT id field, of any country, but not the same one written otherwise', function () {
    $other = efakturaCatch(fn () => ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['taxId' => EFAKTURA_BUYER_VAT, 'vatId' => 'CZ12345678'])])));
    $same = ($this->build)(efakturaOrder(['customer' => efakturaCustomer(['taxId' => 'sk 2099 000 001', 'vatId' => 'SK2099000001'])]));

    expect($other)->toBeInstanceOf(ReviewRequired::class)
        ->and($other->errorCode)->toBe(ReviewRequired::BUYER_IDS_MISMATCH)
        ->and($same->customer['ic_dph'])->toBe(EFAKTURA_BUYER_VAT)
        ->and($same->customer)->not->toHaveKey('dic');
});
