<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Whether the Slovak eFaktúra mandate covers a document (spec §14.1) and the buyer's Peppol participant (§14.2).
 */

use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFinaEfaktura\Buyers\Buyer;
use Elcreator\aFinaEfaktura\Buyers\BuyerFinding;
use Elcreator\aFinaEfaktura\Buyers\BuyerIds;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Mappings\EfakturaMappings;
use Elcreator\aFinaEfaktura\Mappings\MappingDomains;
use Elcreator\aFinaEfaktura\Peppol\Eligibility;
use Elcreator\aFinaEfaktura\Peppol\ParticipantId;
use Elcreator\aFinaEfaktura\Peppol\PeppolDecision;
use Elcreator\aFinaEfaktura\Support\Settings;
use Elcreator\aFinaEfaktura\Tax\SellerFacts;
use Elcreator\aFinaEfaktura\Tax\TaxResolver;
use Elcreator\aFinaEfaktura\Tax\TaxTreatment;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;

/** A buyer: a Slovak company with all three ids unless overridden. */
function efakturaBuyer(array $o = []): Buyer
{
    $o += ['company' => true, 'country' => 'SK', 'ico' => EFAKTURA_BUYER_ICO, 'dic' => EFAKTURA_BUYER_DIC, 'icDph' => EFAKTURA_BUYER_VAT, 'findings' => []];

    return new Buyer(['name' => 'Example Buyer s.r.o.'], $o['company'], $o['country'], new BuyerIds($o['ico'], $o['dic'], $o['icDph']), $o['findings']);
}

beforeEach(function () {
    efakturaBoot();
    $this->connection = efakturaBareConnection(FakeEfaktura::ORG, config: ['organization' => ['country' => 'SK']]);
    $this->at = new DateTimeImmutable('2026-12-08T10:00:00.250Z');
    $this->eligibility = function (array $package = []): Eligibility {
        $settings = new Settings(efakturaPackage($package));
        $mappings = new EfakturaMappings(new MappingRepository(), $settings);

        return new Eligibility($settings, new BuyerPayload($settings), new TaxResolver($mappings, $settings));
    };
    $this->decide = fn (array $o = [], array $package = []): PeppolDecision => ($this->eligibility)($package)->decide(
        $this->connection,
        $o['seller'] ?? new SellerFacts(true, 'SK', EFAKTURA_DIC, 'test'),
        $o['buyer'] ?? efakturaBuyer(),
        $o['treatment'] ?? new TaxTreatment(),
        $o['type'] ?? 'invoice',
        $o['at'] ?? $this->at,
        $o['delivery'] ?? null,
    );
});

it('expects Peppol for a domestic B2B invoice of a Slovak VAT payer', function () {
    $decision = ($this->decide)();

    expect($decision->expected)->toBeTrue()
        ->and($decision->toArray())->toBe(['expected' => true, 'reasons' => ['domestic_b2b'], 'decided_at' => '2026-12-08T10:00:00.250Z', 'rules_version' => Eligibility::RULES_VERSION]);
});

it('decides the matrix: a definite no, a missing fact, or yes', function (array $o, array $package, bool|string $expected, array $reasons) {
    $decision = ($this->decide)($o, $package);

    expect($decision->toArray()['expected'])->toBe($expected)->and($decision->reasons)->toBe($reasons);
})->with([
    'seller without VAT' => [['seller' => new SellerFacts(false, 'SK')], [], false, ['seller_not_vat_payer']],
    'seller VAT status unknown' => [['seller' => new SellerFacts(null, 'SK')], [], 'unknown', ['seller_vat_status_unknown']],
    'override says a VAT payer' => [['seller' => new SellerFacts(null, null)], ['peppol' => ['supplier_sk_vat_payer' => true]], true, ['domestic_b2b']],
    'override says not a VAT payer' => [['seller' => new SellerFacts(true, 'SK')], ['peppol' => ['supplier_sk_vat_payer' => false]], false, ['seller_not_vat_payer']],
    'seller outside Slovakia' => [['seller' => new SellerFacts(true, 'CZ')], [], false, ['seller_not_sk']],
    'seller country unknown' => [['seller' => new SellerFacts(true, null)], [], 'unknown', ['seller_country_unknown']],
    'seller outside Slovakia, VAT status unknown' => [['seller' => new SellerFacts(null, 'CZ')], [], false, ['seller_not_sk']],
    'seller without VAT, country unknown' => [['seller' => new SellerFacts(false, null)], [], false, ['seller_not_vat_payer']],
    'a person' => [['buyer' => efakturaBuyer(['company' => false, 'ico' => null, 'dic' => null, 'icDph' => null])], [], false, ['buyer_person']],
    'a person with a DIČ' => [['buyer' => efakturaBuyer(['company' => false, 'ico' => null, 'icDph' => null])], [], 'unknown', ['buyer_type_unclear']],
    'a foreign company' => [['buyer' => efakturaBuyer(['country' => 'CZ', 'dic' => null])], [], false, ['buyer_foreign']],
    'a company without a country' => [['buyer' => efakturaBuyer(['country' => null])], [], 'unknown', ['buyer_country_unknown']],
    'a company without a DIČ' => [['buyer' => efakturaBuyer(['dic' => null])], [], 'unknown', ['buyer_dic_missing']],
    'a DIČ of 9 digits' => [['buyer' => efakturaBuyer(['dic' => '209900000'])], [], 'unknown', ['buyer_dic_invalid']],
    'reverse charge' => [['treatment' => new TaxTreatment(TaxTreatment::REVERSE_CHARGE, 'reverse_charge', 'RC')], [], false, ['reverse_charge']],
    'OSS' => [['treatment' => new TaxTreatment(TaxTreatment::OSS, 'oss')], [], false, ['oss']],
    'excluded by kind' => [['treatment' => new TaxTreatment(TaxTreatment::EXEMPT, 'exempt', '§ 38')], ['peppol' => ['excluded_scenarios' => ['exempt']]], false, ['excluded_scenario']],
    'excluded by token' => [['treatment' => new TaxTreatment(TaxTreatment::STANDARD, 'used_goods')], ['peppol' => ['excluded_scenarios' => ['used_goods']]], false, ['excluded_scenario']],
    'exempt' => [['treatment' => new TaxTreatment(TaxTreatment::EXEMPT, 'exempt', '§ 38')], [], true, ['domestic_b2b']],
    'credit note' => [['type' => 'credit_note'], [], true, ['domestic_b2b']],
    'proforma' => [['type' => 'proforma'], [], false, ['proforma']],
    'unknown document type' => [['type' => 'self_invoice'], [], 'unknown', ['document_type_unknown']],
    'a no beats a missing fact' => [['seller' => new SellerFacts(null, 'SK'), 'buyer' => efakturaBuyer(['company' => false, 'ico' => null, 'dic' => null, 'icDph' => null])], [], false, ['buyer_person']],
]);

it('never lets the IČO decide', function () {
    expect(($this->decide)(['buyer' => efakturaBuyer(['ico' => null])])->expected)->toBeTrue()
        ->and(($this->decide)(['buyer' => efakturaBuyer(['ico' => '123'])])->expected)->toBeTrue()
        ->and(($this->decide)(['buyer' => efakturaBuyer(['ico' => EFAKTURA_BUYER_ICO, 'dic' => null])])->expected)->toBeNull();
});

it('decides from an order, with the mapped treatment and the connection\'s seller facts', function () {
    $eligibility = ($this->eligibility)();
    $person = $eligibility->forOrder($this->connection, efakturaOrder(['customer' => efakturaPerson()]), $this->at);
    $noCountry = $eligibility->forOrder(efakturaBareConnection(FakeEfaktura::ORG_NEW), efakturaOrder(), $this->at);
    $plain = $eligibility->forOrder($this->connection, efakturaOrder(), $this->at);
    efakturaMapping($this->connection, MappingDomains::TAX_TREATMENT, 'country:SK', ['tax_treatment' => 'reverse_charge', 'exemption_reason' => 'RC']);
    efakturaMapping($this->connection, MappingDomains::TAX_TREATMENT, 'country:CZ', ['tax_treatment' => 'reverse_charge', 'exemption_reason' => 'RC']);
    $reverse = $eligibility->forOrder($this->connection, efakturaOrder(), $this->at);
    // The treatment would refuse a person without a VAT id; the definite "no" is returned instead.
    $foreignPerson = $eligibility->forOrder($this->connection, efakturaOrder(['customer' => efakturaPerson(), 'billing' => efakturaAddress(['country' => 'CZ'])]), $this->at);

    expect($plain->expected)->toBeTrue()
        ->and($person->reasons)->toBe(['buyer_person'])
        ->and($reverse->reasons)->toBe(['reverse_charge'])
        ->and([$foreignPerson->expected, $foreignPerson->reasons])->toBe([false, ['buyer_foreign', 'buyer_person']])
        ->and($noCountry->reasons)->toBe(['seller_country_unknown']);
});

it('holds an unknown decision for a person unless block_on_unknown is off', function () {
    $unknown = ($this->decide)(['buyer' => efakturaBuyer(['dic' => null])]);
    $review = efakturaCatch(fn () => ($this->eligibility)()->guard($unknown, $this->connection, 'demo-shop:1001'));

    expect($review)->toBeInstanceOf(ReviewRequired::class)
        ->and($review->errorCode)->toBe(ReviewRequired::PEPPOL_ELIGIBILITY_UNKNOWN)
        ->and($review->details['reasons'])->toBe(['buyer_dic_missing']);

    ($this->eligibility)(['peppol' => ['block_on_unknown' => false]])->guard($unknown, $this->connection, 'demo-shop:1001');
    ($this->eligibility)()->guard(($this->decide)(), $this->connection, 'demo-shop:1001');
});

it('raises Peppol-only buyer findings only when Peppol is expected', function () {
    $buyer = efakturaBuyer(['findings' => [new BuyerFinding(ReviewRequired::BUYER_ICO_INVALID, ['ico'], true), new BuyerFinding('OTHER', ['name'])]]);
    $codes = static fn (array $findings) => array_map(static fn (BuyerFinding $f) => $f->code, $findings);

    expect($codes(Eligibility::findings($buyer, ($this->decide)(['buyer' => $buyer]))))->toBe([ReviewRequired::BUYER_ICO_INVALID, 'OTHER'])
        ->and($codes(Eligibility::findings($buyer, ($this->decide)(['buyer' => $buyer, 'type' => 'proforma']))))->toBe(['OTHER']);
});

it('names the participant by the DIČ under 0245 on live and 9915 on test', function () {
    expect((string) ParticipantId::forBuyer(EFAKTURA_BUYER_DIC, 'live'))->toBe('0245:' . EFAKTURA_BUYER_DIC)
        ->and((string) ParticipantId::forBuyer(' ' . EFAKTURA_BUYER_DIC . ' ', 'test'))->toBe('9915:' . EFAKTURA_BUYER_DIC)
        ->and(ParticipantId::forBuyer(EFAKTURA_BUYER_VAT, 'live'))->toBeNull()
        ->and(ParticipantId::forBuyer(EFAKTURA_BUYER_ICO, 'live'))->toBeNull()
        ->and(ParticipantId::forBuyer(null, 'live'))->toBeNull()
        ->and(ParticipantId::parse('0245:2099000001')?->value)->toBe('2099000001')
        ->and(ParticipantId::parse('9915:2099000001')?->scheme)->toBe('9915')
        ->and(ParticipantId::parse('0088:2099000001'))->toBeNull()
        ->and(ParticipantId::parse('0245:SK2099000001'))->toBeNull();
});

it('gives the K44 recipient each id apart, with the participant only when given', function () {
    $buyer = efakturaBuyer();
    $with = ParticipantId::recipient($buyer, ParticipantId::forBuyer(EFAKTURA_BUYER_DIC, 'live'));
    $without = ParticipantId::recipient($buyer);

    expect([$with->name, $with->country, $with->companyId, $with->taxId, $with->vatId, $with->peppolScheme, $with->peppolId])
        ->toBe(['Example Buyer s.r.o.', 'SK', EFAKTURA_BUYER_ICO, EFAKTURA_BUYER_DIC, EFAKTURA_BUYER_VAT, '0245', EFAKTURA_BUYER_DIC])
        ->and([$without->peppolScheme, $without->peppolId])->toBe([null, null]);
});

// ---- The legal duty from 2027-01-01 (LB-SK-EINV-DUTY) -------------------------------------------------------------

/** A company billed in `$country` with these ids only. */
function efakturaForeignBuyer(string $country, array $ids = []): Buyer
{
    $ids += ['ico' => null, 'dic' => null, 'icDph' => null, 'taxIdAsVatId' => null];

    return new Buyer(['name' => 'Example Buyer'], true, $country, new BuyerIds($ids['ico'], $ids['dic'], $ids['icDph'], taxIdAsVatId: $ids['taxIdAsVatId']));
}

it('decides as before until the end of 2026 and takes nothing uncertain for a definite answer from 2027', function (array $o, array $package, array $before, array $after) {
    $was = ($this->decide)(['at' => new DateTimeImmutable('2026-12-31T22:59:59Z')] + $o, $package);
    $is = ($this->decide)(['at' => new DateTimeImmutable('2026-12-31T23:00:00Z')] + $o, $package); // midnight in Bratislava

    expect([$was->expected, $was->reasons])->toBe($before)->and([$is->expected, $is->reasons])->toBe($after);
})->with([
    'domestic B2B' => [[], [], [true, ['domestic_b2b']], [true, ['domestic_b2b']]],
    'a foreign company without Slovak signs' => [fn () => ['buyer' => efakturaForeignBuyer('DE', ['icDph' => 'DE123456789'])], [], [false, ['buyer_foreign']], [false, ['buyer_foreign']]],
    'billed abroad with an IČ DPH' => [fn () => ['buyer' => efakturaForeignBuyer('CZ', ['dic' => EFAKTURA_BUYER_DIC, 'icDph' => EFAKTURA_BUYER_VAT])], [], [false, ['buyer_foreign']], [null, ['buyer_foreign_sk_signs']]],
    'billed abroad with an IČ DPH in the DIČ field' => [fn () => ['buyer' => efakturaForeignBuyer('CZ', ['icDph' => 'CZ12345678', 'taxIdAsVatId' => EFAKTURA_BUYER_VAT])], [],
        [false, ['buyer_foreign']], [null, ['buyer_foreign_sk_signs', 'buyer_dic_missing']]],
    'billed abroad with a DIČ' => [fn () => ['buyer' => efakturaForeignBuyer('AT', ['dic' => EFAKTURA_BUYER_DIC])], [], [false, ['buyer_foreign']], [null, ['buyer_foreign_sk_signs']]],
    'a Polish NIP beside the same VAT id is no DIČ' => [fn () => ['buyer' => efakturaForeignBuyer('PL', ['dic' => '5260001246', 'icDph' => 'PL5260001246'])], [], [false, ['buyer_foreign']], [false, ['buyer_foreign']]],
    'billed abroad with an IČO only' => [fn () => ['buyer' => efakturaForeignBuyer('AT', ['ico' => EFAKTURA_BUYER_ICO])], [], [false, ['buyer_foreign']], [null, ['buyer_foreign_sk_signs', 'buyer_dic_missing']]],
    'an IČO beside a foreign VAT id' => [fn () => ['buyer' => efakturaForeignBuyer('AT', ['ico' => EFAKTURA_BUYER_ICO, 'icDph' => 'ATU12345678'])], [], [false, ['buyer_foreign']], [false, ['buyer_foreign']]],
    'a Czech company with its IČO' => [fn () => ['buyer' => efakturaForeignBuyer('CZ', ['ico' => EFAKTURA_BUYER_ICO])], [], [false, ['buyer_foreign']], [false, ['buyer_foreign']]],
    'a foreign company that receives goods in Slovakia' => [fn () => ['buyer' => efakturaForeignBuyer('CZ', ['icDph' => 'CZ12345678']), 'delivery' => 'SK'], [],
        [false, ['buyer_foreign']], [null, ['buyer_foreign_sk_signs', 'buyer_dic_missing']]],
    'a treatment mapped by country settles nothing about Slovak signs' => [fn () => ['buyer' => efakturaForeignBuyer('CZ', ['dic' => EFAKTURA_BUYER_DIC]), 'treatment' => new TaxTreatment(TaxTreatment::REVERSE_CHARGE, 'reverse_charge', 'RC')], [],
        [false, ['buyer_foreign', 'reverse_charge']], [null, ['buyer_foreign_sk_signs']]],
    'a foreign consumer who receives goods in Slovakia' => [fn () => ['buyer' => efakturaBuyer(['company' => false, 'country' => 'CZ', 'ico' => null, 'dic' => null, 'icDph' => null]), 'delivery' => 'SK'], [],
        [false, ['buyer_foreign', 'buyer_person']], [false, ['buyer_person']] ],
    'a person with an IČ DPH' => [fn () => ['buyer' => efakturaBuyer(['company' => false, 'ico' => null, 'dic' => null])], [], [false, ['buyer_person']], [null, ['buyer_type_unclear']]],
    'goods delivered in Slovakia' => [['delivery' => 'SK'], [], [true, ['domestic_b2b']], [true, ['domestic_b2b']]],
    'goods delivered abroad' => [['delivery' => 'CZ'], [], [true, ['domestic_b2b']], [null, ['delivery_foreign']]],
    'goods delivered abroad, only the billing country mapped' => [['delivery' => 'CZ', 'treatment' => new TaxTreatment(TaxTreatment::STANDARD, 'standard', null, 'country:SK')], [], [true, ['domestic_b2b']], [null, ['delivery_foreign']]],
    'goods delivered abroad, taxed in Slovakia by the mapping' => [['delivery' => 'CZ', 'treatment' => new TaxTreatment(TaxTreatment::STANDARD, 'standard', null, 'delivery:CZ')], [], [true, ['domestic_b2b']], [true, ['domestic_b2b']]],
    'goods delivered abroad, excluded by the billing country' => [['delivery' => 'CZ', 'treatment' => new TaxTreatment(TaxTreatment::STANDARD, 'used_goods', null, 'country:SK')],
        ['peppol' => ['excluded_scenarios' => ['used_goods']]], [false, ['excluded_scenario']], [null, ['delivery_foreign']]],
    'goods delivered abroad, excluded by that delivery' => [['delivery' => 'CZ', 'treatment' => new TaxTreatment(TaxTreatment::STANDARD, 'used_goods', null, 'delivery:CZ')],
        ['peppol' => ['excluded_scenarios' => ['used_goods']]], [false, ['excluded_scenario']], [false, ['excluded_scenario']]],
    'goods delivered abroad, exempt by the billing country' => [['delivery' => 'CZ', 'treatment' => new TaxTreatment(TaxTreatment::EXEMPT, 'exempt', '§ 38', 'country:SK')], [], [true, ['domestic_b2b']], [null, ['delivery_foreign']]],
    'goods delivered abroad, OSS for every buyer' => [['delivery' => 'CZ', 'treatment' => new TaxTreatment(TaxTreatment::OSS, 'oss', null, '*')], [], [false, ['oss']], [null, ['delivery_foreign']]],
    'goods delivered abroad, reverse charge by the billing country' => [['delivery' => 'CZ', 'treatment' => new TaxTreatment(TaxTreatment::REVERSE_CHARGE, 'reverse_charge', 'RC', 'country:SK')], [],
        [false, ['reverse_charge']], [null, ['delivery_foreign']]],
    'an export by the mapping' => [['delivery' => 'GB', 'treatment' => new TaxTreatment(TaxTreatment::EXEMPT, 'exempt', '§ 47', 'delivery:GB')], [], [true, ['domestic_b2b']], [true, ['domestic_b2b_exempt']]],
    'a delivery country nobody can read' => [['delivery' => ''], [], [true, ['domestic_b2b']], [null, ['delivery_country_unknown']]],
    'goods shipped nobody knows where, whatever is mapped by the billing country' => [['delivery' => '', 'treatment' => new TaxTreatment(TaxTreatment::STANDARD, 'used_goods', null, 'country:SK')],
        ['peppol' => ['excluded_scenarios' => ['used_goods']]], [false, ['excluded_scenario']], [null, ['delivery_country_unknown']]],
    'an exempt supply shipped nobody knows where' => [['delivery' => '', 'treatment' => new TaxTreatment(TaxTreatment::EXEMPT, 'exempt', '§ 38', 'country:SK')], [],
        [true, ['domestic_b2b']], [null, ['delivery_country_unknown']]],
    'a foreign company\'s goods shipped nobody knows where' => [fn () => ['buyer' => efakturaForeignBuyer('DE', ['icDph' => 'DE123456789']), 'delivery' => ''], [],
        [false, ['buyer_foreign']], [null, ['buyer_dic_missing', 'delivery_country_unknown']]],
    'a foreign consumer\'s goods shipped nobody knows where' => [fn () => ['buyer' => efakturaBuyer(['company' => false, 'country' => 'CZ', 'ico' => null, 'dic' => null, 'icDph' => null]), 'delivery' => ''], [],
        [false, ['buyer_foreign', 'buyer_person']], [false, ['buyer_person']]],
    'an exempt supply' => [['treatment' => new TaxTreatment(TaxTreatment::EXEMPT, 'exempt', '§ 38')], [], [true, ['domestic_b2b']], [true, ['domestic_b2b_exempt']]],
    'domestic reverse charge' => [['treatment' => new TaxTreatment(TaxTreatment::REVERSE_CHARGE, 'reverse_charge', 'RC')], [], [false, ['reverse_charge']], [null, ['reverse_charge_domestic']]],
    'domestic reverse charge the seller excludes' => [['treatment' => new TaxTreatment(TaxTreatment::REVERSE_CHARGE, 'reverse_charge', 'RC')], ['peppol' => ['excluded_scenarios' => ['reverse_charge']]],
        [false, ['reverse_charge', 'excluded_scenario']], [false, ['excluded_scenario']]],
    'a seller whose VAT status is not known' => [['seller' => new SellerFacts(null, 'SK')], [], [null, ['seller_vat_status_unknown']], [null, ['seller_vat_status_unknown']]],
    'a seller abroad whose VAT status is not known' => [['seller' => new SellerFacts(null, 'CZ')], [], [false, ['seller_not_sk']], [null, ['seller_registration_unknown', 'seller_vat_status_unknown']]],
    'a seller whose country is not known' => [['seller' => new SellerFacts(true, null)], [], [null, ['seller_country_unknown']], [null, ['seller_country_unknown']]],
    'a VAT payer by the settings that the connection says is none' => [['seller' => new SellerFacts(false, 'SK')], ['peppol' => ['supplier_sk_vat_payer' => true]], [true, ['domestic_b2b']], [null, ['seller_vat_status_unclear']]],
    'a VAT payer with its seat abroad' => [['seller' => new SellerFacts(true, 'CZ')], [], [false, ['seller_not_sk']], [null, ['seller_registration_unknown']]],
    'a seller abroad registered only under § 5' => [['seller' => new SellerFacts(true, 'CZ')], ['peppol' => ['supplier_sk_vat_payer' => false]], [false, ['seller_not_vat_payer']], [false, ['seller_not_vat_payer']]],
    'a seller abroad registered under § 4' => [['seller' => new SellerFacts(true, 'CZ')], ['peppol' => ['supplier_sk_vat_payer' => true]], [true, ['domestic_b2b']], [true, ['domestic_b2b']]],
    'a seller abroad that is no VAT payer' => [['seller' => new SellerFacts(false, 'CZ')], [], [false, ['seller_not_vat_payer', 'seller_not_sk']], [false, ['seller_not_vat_payer', 'seller_not_sk']]],
]);

it('reads where the goods go, and the treatment mapped for a Slovak buyer\'s delivery abroad', function () {
    $at = new DateTimeImmutable('2027-01-15T10:00:00Z');
    $decide = fn (array $order, array $package = []) => ($this->eligibility)($package)->forOrder($this->connection, efakturaOrder($order), $at)->reasons;
    $abroad = ['shipping' => ['country' => 'CZ']];

    expect($decide(['shipping' => ['country' => ' sk ']]))->toBe(['domestic_b2b'])
        ->and($decide(['shipping' => []]))->toBe(['delivery_country_unknown'])
        ->and($decide(['shipping' => ['country' => ' ', 'city' => 'Praha']]))->toBe(['delivery_country_unknown'])
        ->and($decide($abroad))->toBe(['delivery_foreign'])
        ->and($decide($abroad + ['deliveryRequired' => false]))->toBe(['delivery_foreign']) // a line is shipped all the same
        ->and($decide(['shipping' => ['country' => 'Slovensko']]))->toBe(['delivery_country_unknown'])
        ->and($decide(['shipping' => ['country' => 'Slovensko'], 'billing' => efakturaAddress(['countryText' => 'slovensko'])]))->toBe(['domestic_b2b'])
        ->and($decide(['shipping' => ['country' => 'Česko']], ['buyers' => ['country_map' => ['česko' => 'CZ']]]))->toBe(['delivery_foreign']);

    efakturaMapping($this->connection, MappingDomains::TAX_TREATMENT, 'country:SK', ['tax_treatment' => 'standard']);
    $byCountry = $decide($abroad);
    efakturaMapping($this->connection, MappingDomains::TAX_TREATMENT, 'delivery:CZ', ['tax_treatment' => 'standard']);
    efakturaMapping($this->connection, MappingDomains::TAX_TREATMENT, 'delivery:GB', ['tax_treatment' => 'exempt', 'exemption_reason' => '§ 47']);

    expect($byCountry)->toBe(['delivery_foreign'])
        ->and($decide($abroad))->toBe(['domestic_b2b'])
        ->and($decide(['shipping' => ['country' => 'GB']]))->toBe(['domestic_b2b_exempt'])
        ->and($decide(['shipping' => ['country' => 'PL']]))->toBe(['delivery_foreign']);
});

it('counts an order that names no delivery country as delivered in Slovakia only with the setting, and only then', function (array $order, array $off, array $on, bool $assumed, array $map = []) {
    $at = new DateTimeImmutable('2027-01-15T10:00:00Z');
    $order = efakturaOrder($order);
    $decide = function (bool $assume) use ($order, $at, $map): array {
        $eligibility = ($this->eligibility)(['buyers' => ['assume_delivery_slovakia' => $assume, 'country_map' => $map]]);

        return [$eligibility->forOrder($this->connection, $order, $at)->reasons, $eligibility->assumedDelivery($this->connection, $order)];
    };

    expect($decide(false))->toBe([$off, null])->and($decide(true))->toBe([$on, $assumed ? 'SK' : null]);
})->with([
    'none' => [['shipping' => []], ['delivery_country_unknown'], ['domestic_b2b'], true],
    'an address without a country' => [['shipping' => ['country' => ' ', 'country_code' => null, 'city' => 'Košice']], ['delivery_country_unknown'], ['domestic_b2b'], true],
    'the billing country only by its name' => [fn () => ['shipping' => [], 'billing' => efakturaAddress(['country' => null, 'countryText' => 'Slovensko'])], ['delivery_country_unknown'], ['domestic_b2b'], true, ['slovensko' => 'SK']],
    'text the map does not know' => [['shipping' => ['country' => 'Slovensko']], ['delivery_country_unknown'], ['delivery_country_unknown'], false],
    'another country under another key' => [['shipping' => ['country' => '', 'country_name' => 'Česko']], ['delivery_country_unknown'], ['delivery_country_unknown'], false],
    'another country' => [['shipping' => ['country' => 'CZ']], ['delivery_foreign'], ['delivery_foreign'], false],
    'Slovakia' => [['shipping' => ['country' => 'SK']], ['domestic_b2b'], ['domestic_b2b'], false],
    'nothing shipped' => [fn () => ['shipping' => [], 'deliveryRequired' => false, 'lines' => [efakturaLine(['ships' => false])]], ['domestic_b2b'], ['domestic_b2b'], false],
    'no billing country' => [fn () => ['shipping' => [], 'billing' => efakturaAddress(['country' => null])], ['buyer_country_unknown', 'delivery_country_unknown'], ['buyer_country_unknown', 'delivery_country_unknown'], false],
    'a billing code and name that differ' => [fn () => ['shipping' => [], 'billing' => efakturaAddress(['countryText' => 'Nemecko'])], ['delivery_country_unknown', 'buyer_country_unclear'], ['delivery_country_unknown', 'buyer_country_unclear'], false, ['nemecko' => 'DE']],
    'a company billed abroad' => [fn () => ['shipping' => [], 'billing' => efakturaAddress(['country' => 'DE']), 'customer' => efakturaCustomer(['companyId' => null, 'taxId' => null, 'vatId' => 'DE123456789'])],
        ['buyer_dic_missing', 'delivery_country_unknown'], ['buyer_foreign_sk_signs', 'buyer_dic_missing'], true],
]);

it('reads the delivery country by the one setting in every place', function () {
    $readers = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(efakturaPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        if (preg_match('~deliveryCountry\(\$order|shipping\[.country.\]~', (string) file_get_contents($file->getPathname())) === 1) {
            $readers[] = $file->getFilename();
        }
    }

    expect($readers)->toBe(['BuyerPayload.php']);
});

it('tells an order that ships nothing from one whose destination is not known', function (?bool $required, array $ships, array $shipping, array $reasons) {
    $order = efakturaOrder(['deliveryRequired' => $required, 'shipping' => $shipping,
        'lines' => array_map(static fn (int $i) => efakturaLine(['lineKey' => "l{$i}", 'ships' => $ships[$i]]), array_keys($ships))]);

    expect(($this->eligibility)()->forOrder($this->connection, $order, new DateTimeImmutable('2027-01-15T10:00:00Z'))->reasons)->toBe($reasons);
})->with([
    'digital' => [false, [false], [], ['domestic_b2b']],
    'digital, with a foreign address left over' => [false, [false, false], ['country' => 'CZ'], ['domestic_b2b']],
    'mixed, stored as without a delivery' => [false, [false, true], [], ['delivery_country_unknown']],
    'mixed, to another country' => [false, [false, true], ['country' => 'CZ'], ['delivery_foreign']],
    'mixed, in Slovakia' => [true, [false, true], ['country' => 'SK'], ['domestic_b2b']],
    'the shop cannot tell' => [null, [false], [], ['delivery_country_unknown']],
    'a delivery without a shipped line' => [true, [false], [], ['delivery_country_unknown']],
]);

it('takes no missing or contradictory fact of an order for a definite answer once the duty started', function (array $order, array $package, array $before, array $after, array $mapped = []) {
    foreach ($mapped as [$domain, $key, $value]) {
        efakturaMapping($this->connection, $domain, $key, $value);
    }

    $decide = function (string $at) use ($order, $package): array {
        $decision = ($this->eligibility)($package)->forOrder($this->connection, efakturaOrder($order), new DateTimeImmutable($at));

        return [$decision->expected, $decision->reasons];
    };

    expect($decide('2026-12-15T10:00:00Z'))->toBe($before)->and($decide('2027-01-15T10:00:00Z'))->toBe($after);
})->with([
    'billing code and name agree' => [fn () => ['billing' => efakturaAddress(['countryText' => 'Slovensko'])], ['buyers' => ['country_map' => ['slovensko' => 'SK']]], [true, ['domestic_b2b']], [true, ['domestic_b2b']]],
    'billing code SK, another name' => [fn () => ['billing' => efakturaAddress(['countryText' => 'Nemecko'])], ['buyers' => ['country_map' => ['nemecko' => 'DE']]], [true, ['domestic_b2b']], [null, ['buyer_country_unclear']]],
    'billing code abroad, the name is Slovakia' => [fn () => ['billing' => efakturaAddress(['country' => 'DE', 'countryText' => 'sk']), 'customer' => efakturaCustomer(['companyId' => null, 'taxId' => null, 'vatId' => 'DE123456789'])], [],
        [false, ['buyer_foreign']], [null, ['buyer_dic_missing', 'buyer_country_unclear']]],
    'no billing country, an excluded treatment for all' => [fn () => ['billing' => efakturaAddress(['country' => null])], ['peppol' => ['excluded_scenarios' => ['exempt']]],
        [false, ['excluded_scenario']], [null, ['buyer_country_unknown']], [[MappingDomains::TAX_TREATMENT, '*', ['tax_treatment' => 'exempt', 'exemption_reason' => '§ 38']]]],
    'no customer, only a name in the address' => [fn () => ['customer' => null, 'billing' => efakturaAddress(['name' => 'Jana Example'])], [], [false, ['buyer_person']], [null, ['buyer_type_unclear']]],
    'a consumer' => [fn () => ['customer' => efakturaPerson()], [], [false, ['buyer_person']], [false, ['buyer_person']]],
    'a person abroad with a DIČ' => [fn () => ['customer' => efakturaPerson(['taxId' => EFAKTURA_BUYER_DIC]), 'billing' => efakturaAddress(['country' => 'AT'])], [], [false, ['buyer_foreign']], [null, ['buyer_foreign_sk_signs', 'buyer_type_unclear']]],
    'no IČO' => [fn () => ['customer' => efakturaCustomer(['companyId' => null])], [], [true, ['domestic_b2b']], [true, ['domestic_b2b']]],
    'only an IČO' => [fn () => ['customer' => efakturaCustomer(['company' => null, 'taxId' => null, 'vatId' => null])], [], [null, ['buyer_dic_missing']], [null, ['buyer_dic_missing']]],
    'no IČ DPH' => [fn () => ['customer' => efakturaCustomer(['vatId' => null])], [], [true, ['domestic_b2b']], [true, ['domestic_b2b']]],
    'a Slovak address with a foreign VAT id' => [fn () => ['customer' => efakturaCustomer(['vatId' => 'CZ12345678'])], [], [true, ['domestic_b2b']], [null, ['buyer_vat_id_unclear']]],
    'a Slovak address with a Polish NIP' => [fn () => ['customer' => efakturaCustomer(['companyId' => null, 'taxId' => '5260001246', 'vatId' => 'PL5260001246'])], [], [true, ['domestic_b2b']], [null, ['buyer_vat_id_unclear']]],
    'the IČ DPH without SK' => [fn () => ['customer' => efakturaCustomer(['vatId' => EFAKTURA_BUYER_DIC])], [], [true, ['domestic_b2b']], [true, ['domestic_b2b']]],
    'the IČ DPH without SK, another DIČ' => [fn () => ['customer' => efakturaCustomer(['vatId' => '2099000002'])], [], [true, ['domestic_b2b']], [null, ['buyer_vat_id_unclear']]],
    'billed abroad with an IČ DPH without SK' => [fn () => ['billing' => efakturaAddress(['country' => 'AT']), 'customer' => efakturaCustomer(['companyId' => null, 'taxId' => null, 'vatId' => EFAKTURA_BUYER_DIC])], [],
        [false, ['buyer_foreign']], [null, ['buyer_foreign_sk_signs', 'buyer_dic_missing']]],
    'every line at 0 %' => [fn () => ['lines' => [efakturaLine(['taxRate' => '0.00']), efakturaLine(['lineKey' => 'l2', 'taxRate' => '0'])]], [], [true, ['domestic_b2b']], [null, ['supply_vat_unknown']]],
    'no line with a rate' => [fn () => ['lines' => [efakturaLine(['taxRate' => null])]], [], [true, ['domestic_b2b']], [null, ['supply_vat_unknown']]],
    'a rate that is none' => [fn () => ['lines' => [efakturaLine(['taxRate' => 'VAT'])]], [], [true, ['domestic_b2b']], [null, ['supply_vat_unknown']]],
    'a line without a rate, mapped' => [fn () => ['lines' => [efakturaLine(['taxRate' => null])]], [], [true, ['domestic_b2b']], [true, ['domestic_b2b']], [[MappingDomains::VAT_RATE, '*', ['vat_rate' => '23']]]],
    'one line taxed, one at 0 %, one without a rate' => [fn () => ['lines' => [efakturaLine(['taxRate' => '0']), efakturaLine(['lineKey' => 'l2', 'taxRate' => null]), efakturaLine(['lineKey' => 'l3'])]], [],
        [true, ['domestic_b2b']], [true, ['domestic_b2b']]],
    'no lines' => [['lines' => []], [], [true, ['domestic_b2b']], [null, ['supply_vat_unknown']]],
    'every line at 0 %, mapped as exempt' => [fn () => ['lines' => [efakturaLine(['taxRate' => '0'])]], [], [true, ['domestic_b2b']], [true, ['domestic_b2b_exempt']],
        [[MappingDomains::TAX_TREATMENT, 'country:SK', ['tax_treatment' => 'exempt', 'exemption_reason' => '§ 38']]]],
]);

it('starts the duty at midnight in the time zone of the settings, Bratislava when that is none', function (string $zone, string $last, string $first) {
    $active = fn (string $at) => ($this->eligibility)(['timezone' => $zone])->dutyActive($this->connection, new DateTimeImmutable($at));

    expect([$active($last), $active($first)])->toBe([false, true]);
})->with([
    ['UTC', '2026-12-31T23:59:59Z', '2027-01-01T00:00:00Z'],
    ['no/zone', '2026-12-31T22:59:59Z', '2026-12-31T23:00:00Z'],
]);

it('lets a person settle what is a judgement, never missing data', function () {
    $at = new DateTimeImmutable('2027-01-15T10:00:00Z');
    $abroad = Eligibility::byOperator(($this->decide)(['at' => $at, 'delivery' => 'CZ']));
    $incomplete = Eligibility::byOperator(($this->decide)(['at' => $at, 'delivery' => 'CZ', 'buyer' => efakturaBuyer(['dic' => null])]));

    expect([$abroad->expected, $abroad->reasons])->toBe([true, ['operator', 'delivery_foreign']])
        ->and([$incomplete->expected, $incomplete->reasons])->toBe([null, ['buyer_dic_missing', 'delivery_foreign']]);
});
