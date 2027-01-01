<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\Finance\External\ExternalOrigins;
use Elcreator\aFinaEfaktura\Export\InvoiceExporter;
use Elcreator\aFinaEfaktura\Payments\PaymentPoster;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// A Finance payment aFina adopted from this connection is not posted there, but the invoice's document names it.
beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = efakturaExport($this->fake, ['invoice' => ['delivery_date' => 'trigger_date']]);
    $this->finance = '0192a4f0-7c1e-7d3a-9b1e-0000000000a1';
    $this->issue = function (string $order = '1001'): string {
        $snapshot = $this->s['orders']->put(efakturaOrder(['localId' => $order, 'number' => $order, 'total' => 12100, 'lines' => [efakturaLine(['unit' => 9837])]]));
        $receipt = $this->s['exporter']->export($this->s['connection'], $snapshot, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
        efakturaRunOriginalJob($this->s);
        DB::table('afina_jobs')->delete(); // the helper runs the latest one only

        return $receipt['document_id'];
    };
    $this->adopt = function (string $order = '1001', string $state = ExternalMoneyLedger::ADOPTED, ?string $code = null, bool $ledger = true): void {
        $common = ['environment' => 'test', 'connection_id' => $this->s['connection']->id(), 'organization' => FakeEfaktura::ORG, 'remote_id' => 'pay-1', 'commerce_source' => EFAKTURA_TEST_SOURCE,
            'order_local_type' => 'order', 'order_local_id' => $order, 'currency' => 'EUR', 'amount_minor' => 12100, 'created_at' => now(), 'updated_at' => now()];
        $ledger && DB::table(ExternalMoneyLedger::TABLE)->insert($common + ['uuid' => (string) Str::uuid(), 'source' => 'efaktura', 'kind' => 'payment', 'basis' => 'evidence', 'ledger_kind' => 'final',
            'identity_key' => ExternalMovement::keyOf('test', $this->s['connection']->id(), FakeEfaktura::ORG, 'payment', 'pay-1'), 'state' => $state, 'code' => $code, 'payment_uuid' => $this->finance]);
        DB::table(ExternalOrigins::TABLE)->insert($common + ['origin' => 'external', 'state' => 'confirmed', 'local_kind' => 'payment', 'local_ref' => $this->finance, 'remote_kind' => 'payment']);
    };
    $this->deliver = fn (array $o = []) => $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured($o + ['amount' => 12100, 'factId' => 'fact-1', 'entityId' => $this->finance]));
    $this->links = fn (string $document) => array_map(static fn (DocumentLink $l) => [$l->id, $l->relation], $this->s['queries']->find($document)->linksOf(DocumentLink::PAYMENT));
    $this->told = static fn (DeliveryOutcome $o) => array_intersect_key($o->receipt, ['payment_skipped' => 0, 'payment_linked' => 0, 'payment_not_linked' => 0]);
    $this->posts = fn () => $this->fake->calls('POST', 'invoices/*/payments');
    $this->tells = method_exists(ExternalOrigins::class, 'remotesOf');
});

it('links the document to the payment once, however often it is delivered, and posts nothing', function () {
    $document = ($this->issue)();
    ($this->adopt)();

    $told = [($this->told)(($this->deliver)()), ($this->told)(($this->deliver)())];

    // As a posted payment is linked: DocumentLink::payment() of the Finance payment.
    $link = DocumentLink::payment($this->finance);
    expect($told[1])->toBe($told[0])
        ->and($told[0])->toEqual(['payment_skipped' => PaymentPoster::SKIPPED_ADOPTED] + ($this->tells ? ['payment_linked' => true] : ['payment_not_linked' => 'order_not_proven']))
        ->and(($this->links)($document))->toBe($this->tells ? [[$link->id, $link->relation]] : [])
        ->and(($this->posts)())->toBe([]);
});

it('links nothing and says why when the payment is not proven to have paid this invoice', function (array $adopted, string $why) {
    $document = ($this->issue)();
    ($this->adopt)(...$adopted);

    $outcome = ($this->deliver)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->told)($outcome))->toBe(['payment_skipped' => PaymentPoster::SKIPPED_ADOPTED, 'payment_not_linked' => $this->tells ? $why : 'order_not_proven'])
        ->and(($this->links)($document))->toBe([])
        ->and(($this->posts)())->toBe([]);
})->with([
    'another order' => [['1002'], 'not_for_this_order'],
    'withdrawn before' => [['1001', ExternalMoneyLedger::REVERSED], 'not_for_this_order'],
    'its invoice was unlinked from the order' => [['1001', ExternalMoneyLedger::ADOPTED, 'EXTERNAL_MONEY_UNBOUND'], 'not_for_this_order'],
    'no entry in the ledger' => [['1001', ExternalMoneyLedger::ADOPTED, null, false], 'order_not_proven'],
]);

it('links only the invoice the adopted payment counts for when it pays two orders', function () {
    $documents = [($this->issue)('1001'), ($this->issue)('1002')];
    ($this->adopt)('1002');

    $outcome = ($this->deliver)(['amount' => 24200, 'allocations' => [[EFAKTURA_TEST_SOURCE, '1001', 12100], [EFAKTURA_TEST_SOURCE, '1002', 12100]]]);

    expect(array_map(fn (array $r) => $r['payment_not_linked'] ?? 'linked', $outcome->receipt['orders']))->toBe($this->tells ? ['not_for_this_order', 'linked'] : ['order_not_proven', 'order_not_proven'])
        ->and(array_map('count', array_map($this->links, $documents)))->toBe($this->tells ? [0, 1] : [0, 0])
        ->and(($this->posts)())->toBe([]);
});

it('keeps the link when the payment is refunded or withdrawn later, and links none refunded before, as for a posted one', function (bool $later) {
    $document = ($this->issue)();
    ($this->adopt)();
    $later && ($this->deliver)();
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(12100, $this->finance, refunded: 12100)];
    $later && DB::table(ExternalMoneyLedger::TABLE)->update(['state' => ExternalMoneyLedger::REVERSED]);

    $outcome = ($this->deliver)();

    expect($outcome->receipt['payment_not_linked'])->toBe('refunded')
        ->and(($this->links)($document))->toHaveCount($later && $this->tells ? 1 : 0);
})->with(['later' => true, 'before' => false]);

it('links when the delivery runs again after the link could not be stored', function () {
    $document = ($this->issue)();
    ($this->adopt)();
    $fail = true;
    DB::listen(function ($query) use (&$fail): void {
        if ($fail && str_starts_with($query->sql, 'insert') && str_contains($query->sql, 'afina_document_links')) {
            throw new RuntimeException('no space left');
        }
    });

    $broken = ($this->deliver)();
    $none = ($this->links)($document);
    $fail = false;
    ($this->deliver)();

    expect($broken->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($none)->toBe([])
        ->and(($this->links)($document))->toHaveCount(1)
        ->and(($this->posts)())->toBe([]);
})->skip(!method_exists(ExternalOrigins::class, 'remotesOf'), 'This aFina cannot tell what a payment was adopted for.');
