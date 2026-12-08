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
        $this->at,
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
