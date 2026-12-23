<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\Finance\External\ExternalOrigins;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Export\Capture;
use Elcreator\aFinaEfaktura\Export\InvoiceExporter;
use Elcreator\aFinaEfaktura\Payments\PaymentOrigins;
use Elcreator\aFinaEfaktura\Review\EfakturaReviewSource;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// An attempt whose answer was lost lands, while aFina links its Finance payment to a payment recorded there by hand.
beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = efakturaExport($this->fake, ['invoice' => ['delivery_date' => 'trigger_date'],
        'orders' => ['cancelled_statuses' => ['5'], 'cancel_mode' => 'review']]);
    $this->order = $this->s['orders']->put(efakturaOrder(['total' => 12100, 'lines' => [efakturaLine(['unit' => 9837])]]));
    $this->invoiceId = $this->s['exporter']->export($this->s['connection'], $this->order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now())['invoice_id'];
    efakturaRunOriginalJob($this->s);
    $this->finance = '0192a4f0-7c1e-7d3a-9b1e-0000000000a1';
    $this->finance2 = '0192a4f0-7c1e-7d3a-9b1e-0000000000a2';
    $this->deliver = fn (array $o = []) => $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured($o + ['amount' => 5000, 'factId' => 'fact-1', 'entityId' => $this->finance]));
    $this->byHand = fn (string $day = '2026-12-07') => (string) efakturaFake($this->fake, 'POST', "invoices/{$this->invoiceId}/payments", ['amount' => '50.00', 'payment_date' => $day])->data()['data']['id'];
    $this->link = function (string $remoteId, string $payment, string $state = ExternalMoneyLedger::ADOPTED): void {
        $common = ['environment' => 'test', 'connection_id' => $this->s['connection']->id(), 'organization' => FakeEfaktura::ORG, 'remote_id' => $remoteId, 'commerce_source' => EFAKTURA_TEST_SOURCE,
            'order_local_type' => 'order', 'order_local_id' => '1001', 'currency' => 'EUR', 'amount_minor' => 5000, 'created_at' => now(), 'updated_at' => now()];
        DB::table(ExternalMoneyLedger::TABLE)->insert($common + ['uuid' => (string) Str::uuid(), 'source' => 'efaktura', 'kind' => 'payment', 'basis' => 'evidence', 'ledger_kind' => 'final',
            'identity_key' => ExternalMovement::keyOf('test', $this->s['connection']->id(), FakeEfaktura::ORG, 'payment', $remoteId), 'state' => $state, 'payment_uuid' => $payment]);
        DB::table(ExternalOrigins::TABLE)->insert($common + ['origin' => 'external', 'state' => 'confirmed', 'local_kind' => 'payment', 'local_ref' => $payment, 'remote_kind' => 'payment']);
    };
    $this->lose = function (array $o = []): void {
        $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices/*/payments');
        expect(($this->deliver)($o)->kind)->toBe(DeliveryOutcome::RETRY);
    };
    // The payment is posted twice: ours, then found again after its answer was lost.
    $this->twice = function (): array {
        $hand = ($this->byHand)();
        ($this->lose)();
        ($this->link)($hand, $this->finance);
        efakturaTravel($this->fake, 400);

        return [$hand, ($this->deliver)()];
    };
    $this->delete = function (string ...$ids): void {
        $stored = &$this->fake->state()->organizations[FakeEfaktura::ORG]['invoices'][$this->invoiceId];
        $stored['payments'] = array_values(array_filter($stored['payments'], static fn (array $p) => !in_array($p['id'], $ids, true)));
    };
    $this->reviews = fn () => DB::table('efaktura_reviews')->where('code', ReviewRequired::PAYMENT_LANDED_TWICE)->orderBy('id')->get();
    $this->read = fn () => $this->s['reviews']->paymentsRead($this->s['connection']->id(), $this->invoiceId, $this->fake->invoice($this->invoiceId));
});

it('opens one review naming both payments when an attempt in doubt landed beside the payment aFina linked, and the delivery ends as before', function () {
    [$hand, $found] = ($this->twice)();
    $payments = array_column($this->fake->invoice($this->invoiceId)['payments'], 'id');
    $own = (string) array_values(array_diff($payments, [$hand]))[0];
    $review = ($this->reviews)()->sole();
    $ids = [$own, $hand];
    sort($ids, SORT_STRING);
    $item = (new EfakturaReviewSource($this->s['reviews']))->find((string) $review->id);

    expect($found->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($found->receipt)->toMatchArray(['payment_id' => $own, 'payment_adopted' => true])
        ->and($found->receipt)->not->toHaveKey('review')
        ->and(json_decode($review->details, true))->toEqual(['order_id' => '1001', 'invoice_id' => $this->invoiceId, 'payment_ids' => $ids, 'amount_minor' => 5000, 'paid_on' => '2026-12-08'])
        ->and($review->status)->toBe('open')
        ->and($item->title)->toContain('5000')->toContain('1001')
        ->and($item->remedy)->not->toBe('')
        // Nothing is deleted there.
        ->and($payments)->toHaveCount(2)
        ->and($this->fake->calls('DELETE'))->toBe([]);
});

it('does not open the pair again: on a redelivery, on a repeat before the reference was kept, or after a person closed it', function () {
    ($this->twice)();
    ($this->deliver)();
    // As if the worker had stopped before the reference: the operation's stored result still names the other payment.
    $forget = fn () => DB::table('afina_external_refs')->where('local_type', 'payment_fact')->delete();
    $unbind = fn () => DB::table('efaktura_payment_intents')->update(['payment_id' => null, 'status' => 'pending']);
    $forget();
    $unbind();
    $repeat = ($this->deliver)();
    $open = ($this->reviews)()->sole();
    (new EfakturaReviewSource($this->s['reviews']))->dismiss((string) $open->id, 'manager:1', 'Both are real.');
    $forget();
    $unbind();
    ($this->deliver)();
    $closed = ($this->reviews)()->sole();

    expect($repeat->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([(int) $open->count, $open->status])->toBe([1, 'open'])
        ->and([(int) $closed->count, $closed->status, $closed->resolved_by])->toBe([1, 'dismissed', 'manager:1']);
});

it('raises the review on the repeat when the worker stopped right after the payment was confirmed', function () {
    ($this->twice)();
    DB::table('efaktura_reviews')->delete();
    DB::table('afina_external_refs')->where('local_type', 'payment_fact')->delete();
    DB::table('efaktura_payment_intents')->update(['payment_id' => null, 'status' => 'pending']);

    ($this->deliver)();

    expect(($this->reviews)())->toHaveCount(1);
});

it('closes the review by itself once a later reading lists only one of the two', function (string $gone, string $reading) {
    [$hand, $found] = ($this->twice)();
    ($this->delete)($gone === 'hand' ? $hand : $found->receipt['payment_id']);

    match ($reading) {
        'another payment in doubt' => (function () {
            ($this->lose)(['factId' => 'fact-2', 'entityId' => $this->finance2, 'amount' => 1000]);
            efakturaTravel($this->fake, 400);
            ($this->deliver)(['factId' => 'fact-2', 'entityId' => $this->finance2, 'amount' => 1000]);
        })(),
        'a refund' => $this->s['delivery']->refund($this->s['connection']->id(), efakturaRefunded(['amount' => 1000])),
        'a cancelled order' => (function () {
            $this->s['orders']->put(efakturaOrder(['total' => 12100, 'lines' => [efakturaLine(['unit' => 9837])], 'status' => 5]));
            $this->s['delivery']->order($this->s['connection']->id(), new IntegrationEvent((string) Str::uuid(), 'OrderUpdated', 1, EFAKTURA_TEST_SOURCE, 'order', '1001', null,
                '2026-12-08T10:00:00.000Z', '2026-12-08T10:00:00.000Z', (string) Str::uuid(), null, ['status' => 5, 'environment' => 'test']));
        })(),
    };
    $review = ($this->reviews)()->sole();

    expect([$review->status, $review->resolved_by])->toBe(['resolved', 'afinaefaktura'])
        ->and(json_decode($review->resolution, true))->toBe(['action' => 'payment_removed', 'invoice_id' => $this->invoiceId]);
})->with(['hand', 'own'])->with(['another payment in doubt', 'a refund', 'a cancelled order']);

it('keeps the review open while a reading proves nothing', function (Closure $change) {
    [$hand, $found] = ($this->twice)();
    $change->call($this, $hand, $found->receipt['payment_id']);

    expect(($this->reviews)()->sole()->status)->toBe('open');
})->with([
    'both listed' => [function () { ($this->read)(); }],
    'neither listed' => [function (string $a, string $b) { ($this->delete)($a, $b); ($this->read)(); }],
    'payments not listed' => [function () { $this->s['reviews']->paymentsRead($this->s['connection']->id(), $this->invoiceId, ['id' => $this->invoiceId]); }],
    'another invoice' => [function (string $a) { $this->s['reviews']->paymentsRead($this->s['connection']->id(), 'inv-2', ['payments' => [['id' => $a]]]); }],
    'another connection' => [function (string $a) { $this->s['reviews']->paymentsRead('other', $this->invoiceId, ['payments' => [['id' => $a]]]); }],
]);

it('opens nothing for two real payments of the same amount with a Finance payment each', function () {
    $hand = ($this->byHand)();
    ($this->link)($hand, $this->finance2);
    ($this->lose)();
    efakturaTravel($this->fake, 400);

    expect(($this->deliver)()->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->reviews)())->toHaveCount(0);
});

it('opens nothing when two captures of one Finance payment land as two payments', function () {
    expect(($this->deliver)(['factId' => 'fact-2'])->kind)->toBe(DeliveryOutcome::SUCCEEDED);
    efakturaTravel($this->fake, 86400);
    $later = ['factId' => 'fact-1', 'capturedAt' => '2026-12-09T09:00:00.000Z'];
    ($this->lose)($later);
    efakturaTravel($this->fake, 400);

    expect(($this->deliver)($later)->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->reviews)())->toHaveCount(0);
});

it('opens nothing when the linked payment is the attempt itself, was withdrawn, or is not on the invoice', function (string $case) {
    $hand = ($this->byHand)();
    ($this->lose)();
    $own = (string) array_values(array_diff(array_column($this->fake->invoice($this->invoiceId)['payments'], 'id'), [$hand]))[0];
    match ($case) {
        'itself' => ($this->link)($own, $this->finance),
        'withdrawn' => ($this->link)($hand, $this->finance, ExternalMoneyLedger::REVERSED),
        'elsewhere' => ($this->link)('pay-elsewhere', $this->finance),
    };
    efakturaTravel($this->fake, 400);

    expect(($this->deliver)()->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->reviews)())->toHaveCount(0);
})->with(['itself', 'withdrawn', 'elsewhere']);

it('names no other payment with an aFina whose ledger cannot be asked', function (?Closure $ledger) {
    $hand = ($this->byHand)();
    ($this->link)($hand, $this->finance);
    $capture = Capture::fromEvent(efakturaCaptured(['amount' => 5000, 'entityId' => $this->finance]))[0];

    expect((new PaymentOrigins($this->s['intents'], $ledger))->linkedTo($this->s['connection'], $capture, 'own', [['id' => $hand]]))->toBeNull();
})->with(['not wired' => [null], 'no ledger' => [fn () => fn () => null]]);
