<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * One invoicing service per order (aFina's docs/integration/document-issuer.md): what efaktura.sk answers about an order,
 * the claim before it issues, and the Slovak e-invoice duty from 2027-01-01 (LB-SK-EINV-DUTY).
 */

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Delivery\CurrentDelivery;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Issuers\DocumentIssuer;
use Elcreator\aFina\Documents\Issuers\IssuerAnswer;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFinaEfaktura\Console\PollCommand;
use Elcreator\aFinaEfaktura\Export\ManualInvoice;
use Elcreator\aFinaEfaktura\Issuer\AnswerWatch;
use Elcreator\aFinaEfaktura\Mappings\MappingDomains;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Support\Facades\DB;

/** Another invoicing package on the same shop. */
final class EfakturaOtherIssuer implements DocumentIssuer
{
    /** @var list<string> ids of the orders it has a document of */
    public array $documents = [];

    public function provider(): string
    {
        return 'fakturoid';
    }

    public function label(): string
    {
        return 'Fakturoid';
    }

    public function issuesIn(string $environment): bool
    {
        return true;
    }

    public function accepts(OrderSnapshot $order): IssuerAnswer
    {
        return IssuerAnswer::yes();
    }

    public function holds(OrderIdentity $order): ?IssuerHolding
    {
        return in_array($order->localId, $this->documents, true) ? IssuerHolding::document('f-1') : null;
    }
}

const EFAKTURA_IN_2026 = '2026-12-15T10:00:00Z';
const EFAKTURA_IN_2027 = '2027-01-15T10:00:00Z';

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    $this->setUpAt = function (string $at = EFAKTURA_IN_2027, array $package = [], array $config = []): void {
        efakturaFreeze($this->fake, $at);
        $this->s = efakturaExport($this->fake, $package, $config);
    };
    ($this->setUpAt)();
    // aFina with another service beside, which the rules prefer.
    $this->beside = function (array ...$rules): void {
        $this->s['issuerRegistry']->register($this->other = new EfakturaOtherIssuer());
        $this->s['issuerRules']['rules'] = ['test' => $rules];
    };
    $this->order = fn (array $o = []) => $this->s['orders']->put(efakturaOrder($o));
    $this->deliver = fn (array $o = []) => $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured($o));
    $this->creates = fn () => count($this->fake->calls('POST', 'invoices'));
    $this->assignment = fn (string $id = '1001') => $this->s['issuers']->assignment(new OrderIdentity('test', EFAKTURA_TEST_SOURCE, $id));
    $this->assign = fn (string $provider, bool $againstDuty = false) => $this->s['issuers']->assign(new OrderIdentity('test', EFAKTURA_TEST_SOURCE, '1001'), $provider, 'manager:5', '', againstDuty: $againstDuty);
    $this->foreign = ['billing' => efakturaAddress(['country' => 'CZ'])]; // with the Slovak ids of efakturaCustomer()
    $this->consumer = ['customer' => efakturaPerson()];
    $this->silent = function (\Closure $do): mixed {
        $before = count(efakturaAgentCalls($this->fake));
        $result = $do();
        expect(count(efakturaAgentCalls($this->fake)))->toBe($before);

        return $result;
    };
});

// ---- What efaktura.sk answers ----------------------------------------------------------------------------------

it('answers for the duty from 2027 and for its own settings before', function (array $order, array $package, string $before, string $after) {
    $answer = function (string $at) use ($order, $package): IssuerAnswer {
        ($this->setUpAt)($at, $package);
        efakturaMapping($this->s['connection'], MappingDomains::TAX_TREATMENT, 'delivery:HU', ['tax_treatment' => 'standard']);

        return ($this->silent)(fn () => $this->s['documentIssuer']->accepts(efakturaOrder($order)));
    };

    expect([$answer(EFAKTURA_IN_2026)->answer, $answer(EFAKTURA_IN_2027)->answer])->toBe([$before, $after]);
})->with([
    'a Slovak company' => [[], [], 'yes', 'required'],
    'a consumer' => [fn () => ['customer' => efakturaPerson()], [], 'no', 'no'],
    'a consumer, all invoices here' => [fn () => ['customer' => efakturaPerson()], ['invoice' => ['scope' => 'all']], 'yes', 'yes'],
    'a consumer whose country nobody can read' => [fn () => ['customer' => efakturaPerson(), 'billing' => efakturaAddress(['country' => null, 'countryText' => 'Nemecko'])], [], 'no', 'no'],
    'a company whose country nobody can read' => [fn () => ['billing' => efakturaAddress(['country' => null, 'countryText' => 'Nemecko'])], [], 'unclear', 'may_be_required'],
    'a company without a DIČ' => [fn () => ['customer' => efakturaCustomer(['taxId' => null])], [], 'unclear', 'may_be_required'],
    'a company without a DIČ, unknown ones not held' => [fn () => ['customer' => efakturaCustomer(['taxId' => null])], ['peppol' => ['block_on_unknown' => false]], 'no', 'may_be_required'],
    'a company without a DIČ, not held and all here' => [fn () => ['customer' => efakturaCustomer(['taxId' => null])], ['peppol' => ['block_on_unknown' => false], 'invoice' => ['scope' => 'all']], 'yes', 'may_be_required'],
    'ids that disagree' => [fn () => ['customer' => efakturaCustomer(['taxId' => '2099000002'])], [], 'unclear', 'may_be_required'],
    'nobody named, only an address' => [['customer' => null], [], 'no', 'may_be_required'],
    'a foreign VAT id at a Slovak address' => [fn () => ['customer' => efakturaCustomer(['vatId' => 'CZ12345678'])], [], 'yes', 'may_be_required'],
    'no VAT on any line' => [fn () => ['lines' => [efakturaLine(['taxRate' => '0'])]], [], 'yes', 'may_be_required'],
    'nobody named' => [['customer' => null, 'billing' => null], [], 'unclear', 'may_be_required'],
    'billed abroad with Slovak ids' => [fn () => ['billing' => efakturaAddress(['country' => 'CZ'])], [], 'no', 'may_be_required'],
    'billed abroad without' => [fn () => ['billing' => efakturaAddress(['country' => 'DE']), 'customer' => efakturaCustomer(['companyId' => null, 'taxId' => null, 'vatId' => 'DE123456789'])], [], 'no', 'no'],
    'shipped without a delivery country' => [['shipping' => []], [], 'yes', 'may_be_required'],
    'a foreign company, shipped without a delivery country' => [fn () => ['shipping' => [], 'billing' => efakturaAddress(['country' => 'DE']), 'customer' => efakturaCustomer(['companyId' => null, 'taxId' => null, 'vatId' => 'DE123456789'])], [], 'no', 'may_be_required'],
    'nothing to ship' => [fn () => ['shipping' => [], 'deliveryRequired' => false, 'lines' => [efakturaLine(['ships' => false])]], [], 'yes', 'required'],
    'delivered abroad' => [['shipping' => ['country' => 'CZ']], [], 'yes', 'may_be_required'],
    'delivered abroad, mapped as taxed here' => [['shipping' => ['country' => 'HU']], [], 'yes', 'required'],
    'a seller registered only under § 5' => [[], ['peppol' => ['supplier_sk_vat_payer' => false]], 'no', 'no'],
    'a shop left out by the settings' => [[], ['orders' => ['commerce_source' => 'another-shop']], 'no', 'may_be_required'],
    'a consumer of a shop left out' => [fn () => ['customer' => efakturaPerson()], ['orders' => ['commerce_source' => 'another-shop']], 'no', 'no'],
    'broken routing rules' => [[], ['routing' => ['rules' => ['nonsense']]], 'yes', 'required'],
]);

it('does not claim a duty for an exempt supply, and asks a person when the treatment is broken', function () {
    efakturaMapping($this->s['connection'], MappingDomains::TAX_TREATMENT, 'country:SK', ['tax_treatment' => 'exempt', 'exemption_reason' => '§ 38']);
    $exempt = $this->s['documentIssuer']->accepts(efakturaOrder());
    efakturaMapping($this->s['connection'], MappingDomains::TAX_TREATMENT, 'country:SK', ['tax_treatment' => 'no_such_token']);
    $broken = $this->s['documentIssuer']->accepts(efakturaOrder());

    expect($exempt->answer)->toBe('yes')->and($broken->answer)->toBe('may_be_required')->and($broken->reason)->toContain('tax_treatment_unknown');
});

it('asks a person which organisation sells when routing cannot tell and only one has the duty', function () {
    $second = efakturaBareConnection(FakeEfaktura::ORG_NEW, config: ['vat_payer' => 'no', 'organization' => ['country' => 'SK']]);
    $mixed = $this->s['documentIssuer']->accepts(efakturaOrder());
    $this->s['repo']->transitionStatus($second->id(), 'disabled');

    expect($mixed->answer)->toBe('may_be_required')
        ->and($mixed->reason)->toContain('routing.rules')
        ->and($this->s['documentIssuer']->accepts(efakturaOrder())->answer)->toBe('required');
});

it('names the duty and what to complete, without buyer data', function () {
    $answer = $this->s['documentIssuer']->accepts(efakturaOrder(['customer' => efakturaCustomer(['taxId' => null])]));

    expect($answer->reason)->toContain('§ 85o', 'DIČ')->not->toContain('Example Buyer')->not->toContain(EFAKTURA_BUYER_ICO)
        ->and(strlen($answer->reason))->toBeLessThan(500);
});

it('issues where a connection is not disabled, whatever its state', function () {
    $issuer = $this->s['documentIssuer'];
    $id = $this->s['connection']->id();
    $active = [$issuer->issuesIn('test'), $issuer->issuesIn('live')];
    $this->s['repo']->transitionStatus($id, 'degraded');
    $failing = $issuer->issuesIn('test');
    $this->s['repo']->transitionStatus($id, 'disabled');

    expect($active)->toBe([true, false])->and($failing)->toBeTrue()->and($issuer->issuesIn('test'))->toBeFalse();
});

// ---- The claim --------------------------------------------------------------------------------------------------

it('issues every order as before when it is the only service without rules', function () {
    ($this->order)();

    expect(($this->deliver)()->code)->toBe('AWAITING_SENT')
        ->and(($this->creates)())->toBe(1)
        ->and(($this->assignment)())->toMatchObject(['provider' => 'efaktura', 'rule' => 'required', 'connectionId' => $this->s['connection']->id()]);

    ($this->order)(['localId' => '1002'] + $this->consumer);
    expect(($this->deliver)(['orderId' => '1002'])->receipt)->toBe(['skipped' => 'not_peppol', 'order_local_id' => '1002']);
});

it('takes a Slovak company against the rules of the shop', function () {
    ($this->beside)(['provider' => 'fakturoid']);
    ($this->order)();

    expect(($this->deliver)()->code)->toBe('AWAITING_SENT')->and(($this->assignment)()->rule)->toBe('required');
});

it('sends nothing to efaktura.sk for an order of another service and ends the delivery', function (string $at, string $order) {
    ($this->setUpAt)($at);
    ($this->beside)(['provider' => 'fakturoid']);
    ($this->order)($order === 'consumer' ? $this->consumer : []);

    $outcome = ($this->silent)(fn () => ($this->deliver)());

    expect($outcome)->toMatchObject(['kind' => DeliveryOutcome::SUCCEEDED, 'receipt' => ['skipped' => 'other_issuer', 'issuer' => 'fakturoid']])
        ->and(DB::table('efaktura_reviews')->count())->toBe(0);
})->with([[EFAKTURA_IN_2027, 'consumer'], [EFAKTURA_IN_2026, 'company']]);

it('claims only when the trigger has fired', function () {
    ($this->order)(['total' => 24600, 'lines' => [efakturaLine(['unit' => 20000])]]);

    expect(($this->deliver)()->code)->toBe('AWAITING_FULL_PAYMENT')->and(($this->assignment)())->toBeNull();
});

it('ends the delivery of another service\'s order also when no connection of ours is routed for it', function () {
    ($this->setUpAt)(EFAKTURA_IN_2027, ['routing' => ['rules' => [['match' => ['country' => 'SK'], 'connection' => FakeEfaktura::ORG]]]]);
    $czech = ['billing' => efakturaAddress(['country' => 'CZ']), 'customer' => efakturaCustomer(['companyId' => null, 'taxId' => null, 'vatId' => 'CZ12345678'])];
    ($this->order)($czech);
    $alone = ($this->deliver)();

    ($this->beside)(['provider' => 'fakturoid']);
    ($this->order)(['localId' => '1002'] + $czech);

    expect($alone->code)->toBe('ROUTING_NO_CONNECTION')
        ->and(($this->deliver)(['orderId' => '1002'])->receipt)->toBe(['skipped' => 'other_issuer', 'issuer' => 'fakturoid']);
});

it('parks an order the duty may apply to with aFina\'s own outcome, also as the only service, and issues once it is complete', function () {
    ($this->order)(['customer' => efakturaCustomer(['taxId' => null])]);

    $parked = ($this->silent)(fn () => ($this->deliver)());
    $direct = $this->s['issuers']->claim(efakturaOrder(['customer' => efakturaCustomer(['taxId' => null])]), 'efaktura')->outcome();
    ($this->order)();
    $issued = ($this->deliver)();

    expect($parked)->toEqual($direct)
        ->and([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'ISSUER_MAY_BE_REQUIRED'])
        ->and(DB::table('efaktura_reviews')->count())->toBe(0)
        ->and($issued->code)->toBe('AWAITING_SENT');
});

it('issues through Peppol what a person gave to efaktura.sk after looking at it', function () {
    ($this->order)($this->foreign);
    $parked = ($this->deliver)();
    ($this->assign)('efaktura');
    $issued = ($this->deliver)();
    $meta = $this->s['orderRefs']->metadata($this->s['connection'], efakturaOrder());

    expect($parked->code)->toBe('ISSUER_MAY_BE_REQUIRED')
        ->and($issued->code)->toBe('AWAITING_SENT')
        ->and($meta['peppol']['expected'])->toBeTrue()
        ->and($meta['peppol']['reasons'])->toBe(['operator', 'buyer_foreign_sk_signs'])
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1);
});

it('asks a person about an order given to efaktura.sk that it would not issue', function (array $package, string $code, string $order) {
    ($this->setUpAt)(EFAKTURA_IN_2027, $package);
    ($this->beside)(['provider' => 'fakturoid']);
    ($this->order)($order === 'consumer' ? $this->consumer : ['customer' => efakturaCustomer(['taxId' => null])]);
    ($this->assign)('efaktura');

    $outcome = ($this->deliver)();

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, $code])->and(($this->creates)())->toBe(0);
})->with([
    'a consumer' => [[], 'CHOSEN_NOT_PEPPOL', 'consumer'],
    'no DIČ' => [[], 'PEPPOL_ELIGIBILITY_UNKNOWN', 'incomplete'],
    'no DIČ, unknown ones not held' => [['peppol' => ['block_on_unknown' => false]], 'PEPPOL_ELIGIBILITY_UNKNOWN', 'incomplete'],
]);

it('asks a person when an order it got beside another service changed into one it does not issue', function () {
    ($this->beside)(['provider' => 'fakturoid']);
    $this->s['issuers']->claim(efakturaOrder(), 'efaktura');
    ($this->order)($this->consumer);

    expect(($this->deliver)()->code)->toBe('CHOSEN_NOT_PEPPOL')->and(($this->creates)())->toBe(0);
});

it('claims again after a lost answer and recovers the same invoice', function () {
    ($this->order)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    $first = DB::table('afina_document_issuers')->value('claimed_at');
    efakturaTravel($this->fake, 600);

    expect(($this->deliver)()->code)->toBe('AWAITING_SENT')
        ->and($this->fake->invoices())->toHaveCount(1)
        ->and(DB::table('afina_document_issuers')->value('claimed_at'))->toBeGreaterThan($first);
});

it('only looks up a lost create while another service has a document of the order too', function (bool $landed) {
    ($this->order)();
    $this->fake->inject($landed ? Fault::timeoutAfterWrite() : Fault::serverError(), 'POST', 'invoices');
    ($this->deliver)();
    $sent = ($this->creates)();
    // The order lost its owner, as when both services issued before they knew of each other.
    DB::table('afina_document_issuers')->delete();
    ($this->beside)(['provider' => 'fakturoid']);
    $this->other->documents = ['1001'];

    $early = ($this->deliver)();
    efakturaTravel($this->fake, 600);
    $late = ($this->deliver)();

    expect([$early->kind, $early->code])->toBe([DeliveryOutcome::PARKED, 'ISSUER_CONFLICT'])
        ->and(($this->creates)())->toBe($sent)
        ->and($landed ? $late->code : $late->receipt)->toBe($landed ? 'AWAITING_SENT' : ['skipped' => 'other_issuer', 'issuer' => 'fakturoid']);
})->with(['issued' => [true], 'never arrived' => [false]]);

it('finishes the lookup of a lost create after a person chose the other service', function () {
    ($this->order)();
    $this->fake->inject(Fault::serverError(), 'POST', 'invoices');
    ($this->deliver)();
    $sent = ($this->creates)();
    DB::table('afina_document_issuers')->delete();
    ($this->beside)(['provider' => 'fakturoid']);
    $this->other->documents = ['1001'];
    ($this->deliver)();
    ($this->assign)('fakturoid');

    $early = ($this->deliver)();
    efakturaTravel($this->fake, 600);

    expect([$early->kind, str_starts_with($early->error, 'IN_DOUBT')])->toBe([DeliveryOutcome::RETRY, true])
        ->and(($this->deliver)()->receipt)->toBe(['skipped' => 'other_issuer', 'issuer' => 'fakturoid'])
        ->and(($this->creates)())->toBe($sent)
        ->and($this->s['documentIssuer']->holds(new OrderIdentity('test', EFAKTURA_TEST_SOURCE, '1001')))->toBeNull();
});

it('goes on with its own invoice while the order is a conflict', function () {
    ($this->order)();
    ($this->deliver)();
    DB::table('afina_document_issuers')->delete();
    ($this->beside)(['provider' => 'fakturoid']);
    $this->other->documents = ['1001'];
    efakturaRunOriginalJob($this->s);

    $paid = ($this->deliver)();
    $refunded = $this->s['delivery']->refund($this->s['connection']->id(), efakturaRefunded());

    expect($this->s['issuers']->claim(efakturaOrder(), 'fakturoid')->code)->toBe('ISSUER_CONFLICT')
        ->and($paid->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($this->fake->invoice($paid->receipt['invoice_id'])['payments'])->toHaveCount(1)
        ->and($refunded->receipt)->toHaveKey('credit_note_id');
});

it('takes each order of one payment on its own', function () {
    ($this->beside)(['provider' => 'fakturoid']);
    ($this->order)();
    ($this->order)(['localId' => '1002'] + $this->consumer);
    ($this->order)(['localId' => '1003', 'customer' => efakturaCustomer(['taxId' => null])]);
    $two = ['amount' => 24600, 'allocations' => [[EFAKTURA_TEST_SOURCE, '1001', 12300], [EFAKTURA_TEST_SOURCE, '1002', 12300]]];
    ($this->deliver)($two);
    efakturaRunOriginalJob($this->s);
    $done = ($this->deliver)($two);
    $undecided = ($this->deliver)(['eventId' => '0192a4f0-0000-7000-8000-000000000033', 'amount' => 24600,
        'allocations' => [[EFAKTURA_TEST_SOURCE, '1002', 12300], [EFAKTURA_TEST_SOURCE, '1003', 12300]]]);
    $subjects = array_map(static fn ($w) => $w->toArray()['entity_type'], $undecided->wakeOn);

    expect($done->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($done->receipt['orders'][1])->toBe(['order_local_id' => '1002', 'skipped' => 'other_issuer', 'issuer' => 'fakturoid'])
        ->and([$undecided->kind, $undecided->code, $undecided->remedy])->toBe([DeliveryOutcome::PARKED, 'ISSUER_MAY_BE_REQUIRED', 'aFina::global.remedy_issuer_may_be_required'])
        ->and($subjects)->toContain('order', 'document_issuer', 'document_issuer_rules');
});

it('refuses an issue by hand of another service\'s order and claims its own in the name of the person', function () {
    ($this->setUpAt)(EFAKTURA_IN_2027, ['invoice' => ['trigger' => 'manual', 'delivery_date' => 'trigger_date']]);
    ($this->beside)(['provider' => 'fakturoid']);
    $manual = new ManualInvoice($this->s['reader'], $this->s['router'], $this->s['repo'], $this->s['clients'], $this->s['exporter'], $this->s['reviews'], $this->s['clock']);
    ($this->order)($this->consumer);
    ($this->order)(['localId' => '1002']);

    $refused = ($this->silent)(fn () => $manual->issue('1001', 'manager:5', null));
    $issued = $manual->issue('1002', 'manager:5', null);

    expect($refused)->toBe(['status' => 'failed', 'message' => 'fakturoid issues the documents of this order.', 'remedy' => null])
        ->and($issued['status'])->toBe('issued')
        ->and(DB::table('afina_document_issuers')->where('local_id', '1002')->value('assigned_by'))->toBe('manager:5');
});

it('ends a refund of another service\'s order instead of waiting for an invoice', function () {
    ($this->beside)(['provider' => 'fakturoid']);
    ($this->order)($this->consumer);
    ($this->deliver)();

    expect($this->s['delivery']->refund($this->s['connection']->id(), efakturaRefunded())->receipt)
        ->toBe(['skipped' => 'no_invoice', 'order_local_id' => '1001', 'reason' => 'other_issuer']);
});

it('has a refund of another service\'s order run again when the order is given to efaktura.sk', function () {
    ($this->beside)(['provider' => 'fakturoid']);
    ($this->order)($this->consumer);
    ($this->deliver)();
    DB::table('afina_document_issuer_skips')->delete();

    CurrentDelivery::during('refund-delivery', fn () => $this->s['delivery']->refund($this->s['connection']->id(), efakturaRefunded()));
    expect(DB::table('afina_document_issuer_skips')->pluck('delivery_id')->all())->toBe(['refund-delivery']);

    efakturaTravel($this->fake, 3600);
    ($this->assign)('efaktura');

    expect($this->s['delivery']->refund($this->s['connection']->id(), efakturaRefunded())->kind)->toBe(DeliveryOutcome::PARKED);
});

it('closes what waited here for a person once another service issues, and opens the deadline again if the order comes back', function () {
    $this->fake->unregisterParticipant('9915:2099000001', '0245:2099000001');
    ($this->beside)(['provider' => 'fakturoid']);
    ($this->order)();
    $held = ($this->deliver)();
    $row = fn () => $this->s['holds']->find($this->s['connection'], efakturaOrder())->status;
    efakturaTravel($this->fake, 3600);
    ($this->assign)('fakturoid', againstDuty: true);
    $other = ($this->deliver)();
    $closed = [$row(), DB::table('efaktura_reviews')->where('status', 'open')->count()];
    ($this->assign)('efaktura');
    ($this->deliver)();

    expect($held->code)->toBe('PEPPOL_NO_RECIPIENT')
        ->and($other->receipt['skipped'])->toBe('other_issuer')
        ->and($closed)->toBe(['void', 0])
        ->and($row())->toBe('open');
});

// ---- What efaktura.sk already has ---------------------------------------------------------------------------------

it('reports its invoice, also of a disabled connection, and nothing after the storno', function () {
    $id = new OrderIdentity('test', EFAKTURA_TEST_SOURCE, '1001');
    $connection = $this->s['connection'];
    $holds = fn (OrderIdentity $order) => ($this->silent)(fn () => $this->s['documentIssuer']->holds($order));
    $none = $holds($id);
    ($this->order)();
    ($this->deliver)();
    $this->s['repo']->transitionStatus($connection->id(), 'disabled');
    $document = $holds($id);
    $documentId = $this->s['orderRefs']->documentId($connection, efakturaOrder());
    $this->s['orderRefs']->update($connection, EFAKTURA_TEST_SOURCE, '1001', ['document_id' => null]); // from before K44 kept it
    $unrecorded = $holds($id);

    expect($none)->toBeNull()
        ->and([$document->unfinished, $document->connectionId])->toBe([false, $connection->id()])
        ->and($unrecorded)->toEqual($document)
        ->and($holds(new OrderIdentity('live', EFAKTURA_TEST_SOURCE, '1001')))->toBeNull()
        ->and($holds(new OrderIdentity('test', 'another-shop', '1001')))->toBeNull()
        ->and($holds(new OrderIdentity('test', EFAKTURA_TEST_SOURCE, '1001', 'subscription')))->toBeNull();

    $void = fn (array $void) => $this->s['orderRefs']->update($connection, EFAKTURA_TEST_SOURCE, '1001', ['void' => $void]);
    $void(['state' => 'pending']);
    $pending = $holds($id);
    $void(['state' => 'done', 'by' => 'credit_note']);
    $credited = $holds($id);
    $void(['state' => 'done']);
    $cancelled = $holds($id);
    // Cancelled in efaktura.sk itself: only K44 knows.
    $this->s['orderRefs']->update($connection, EFAKTURA_TEST_SOURCE, '1001', ['void' => null, 'document_id' => $documentId]);
    $this->s['registry']->transition($documentId, new \Elcreator\aFina\Documents\StatusReport('lifecycle', 'cancelled', $this->s['clock']->now(), 'x', 'efaktura'));

    expect($pending)->toEqual($document)->and($credited)->toEqual($document)->and($cancelled)->toBeNull()->and($holds($id))->toBeNull();
});

it('reports a create without an answer as unfinished, and none that was refused', function () {
    $id = new OrderIdentity('test', EFAKTURA_TEST_SOURCE, '1001');
    ($this->order)();
    $this->fake->inject(Fault::error(422, 'VALIDATION_ERROR', 'x'), 'POST', 'invoices');
    ($this->deliver)();
    $refused = $this->s['documentIssuer']->holds($id);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    $lost = $this->s['documentIssuer']->holds($id);

    expect($refused)->toBeNull()->and([$lost->unfinished, $lost->connectionId])->toBe([true, $this->s['connection']->id()]);
});

// ---- A change of the answers ----------------------------------------------------------------------------------------

it('tells aFina once when what it answers from changed, and when the duty starts', function () {
    $settings = new ArrayObject(['package' => efakturaPackage()]);
    efakturaFreeze($this->fake, '2026-12-31T22:30:00Z');
    $watch = function () use ($settings): array {
        $live = new \Elcreator\aFinaEfaktura\Support\Settings(static fn () => $settings['package']);
        $mappings = new \Elcreator\aFina\Mappings\MappingRepository();

        return (new AnswerWatch($this->s['issuers'], $this->s['connections'], new \Elcreator\aFinaEfaktura\Peppol\Eligibility($live), $mappings,
            new \Elcreator\aFina\Checkpoints\CheckpointRepository(), $live, $this->s['clock']))->refresh();
    };
    $twice = fn () => [$watch(), $watch()];
    $first = $twice();
    $settings['package'] = efakturaPackage(['invoice' => ['scope' => 'all']]);
    $scope = $twice();
    efakturaMapping($this->s['connection'], MappingDomains::TAX_TREATMENT, 'delivery:CZ', ['tax_treatment' => 'standard']);
    $mapping = $twice();
    efakturaMapping($this->s['connection'], MappingDomains::VAT_RATE, '*', ['vat_rate' => '23']);
    $rate = $twice();
    $settings['package'] = efakturaPackage(['invoice' => ['scope' => 'all', 'due_days' => 30]]);
    $unrelated = $watch();
    $settings['package'] = efakturaPackage(['invoice' => ['scope' => 'all'], 'buyers' => ['assume_delivery_slovakia' => true]]);
    $assume = $twice();
    efakturaTravel($this->fake, 3600); // past midnight in Bratislava
    $duty = $twice();

    expect([$first, $scope, $mapping, $rate, $assume, $duty])->each->toBe([['test'], []])->and($unrelated)->toBe([]);
});

it('sees a change of a mapping beyond the first page', function () {
    $connection = $this->s['connection'];
    efakturaMapping($connection, MappingDomains::TAX_TREATMENT, 'country:AA', ['tax_treatment' => 'standard']);
    $row = (array) DB::table('afina_mappings')->where('source_key', 'country:AA')->first();
    $keys = [];

    foreach (['country', 'delivery'] as $kind) {
        foreach (range('A', 'Z') as $a) {
            foreach (range('A', 'Z') as $b) {
                $keys[] = "{$kind}:{$a}{$b}";
            }
        }
    }

    foreach (array_chunk(array_slice($keys, 1), 50) as $chunk) {
        DB::table('afina_mappings')->insert(array_map(static fn (string $key) => ['id' => "id-{$key}", 'source_key' => $key] + $row, $chunk));
    }

    $watch = new AnswerWatch($this->s['issuers'], $this->s['connections'], $this->s['eligibility'], new \Elcreator\aFina\Mappings\MappingRepository(),
        new \Elcreator\aFina\Checkpoints\CheckpointRepository(), new \Elcreator\aFinaEfaktura\Support\Settings(efakturaPackage()), $this->s['clock']);
    $seen = [$watch->refresh(), $watch->refresh()];
    efakturaMapping($connection, MappingDomains::TAX_TREATMENT, 'delivery:ZZ', ['tax_treatment' => 'oss']);

    expect(count($keys))->toBeGreaterThan(\Elcreator\aFina\Mappings\MappingRepository::MAX_PAGE)
        ->and($seen)->toBe([['test'], []])
        ->and([$watch->refresh(), $watch->refresh()])->toBe([['test'], []]);
});

it('compares the answers on the minute tick', function () {
    $command = new PollCommand();
    $command->setLaravel(\Illuminate\Container\Container::getInstance());
    $s = efakturaInbound($this->fake);
    $watch = new AnswerWatch($this->s['issuers'], $s['connections'], $this->s['eligibility'], new \Elcreator\aFina\Mappings\MappingRepository(),
        new \Elcreator\aFina\Checkpoints\CheckpointRepository(), $s['settings'], $s['clock']);
    $run = fn () => efakturaRun($command, [], $s['connections'], $s['poller'], $s['inboundQueue'], $s['settings'], $watch);
    $state = fn () => DB::table('afina_checkpoints')->where('consumer_id', 'like', '%/issuer')->value('cursor');
    $run();
    $before = $state();
    $run();
    $same = $state();
    efakturaMapping($s['connection'], MappingDomains::TAX_TREATMENT, 'delivery:CZ', ['tax_treatment' => 'standard']);
    $run();

    expect($before)->not->toBeNull()->and($same)->toBe($before)->and($state())->not->toBe($before);
});
