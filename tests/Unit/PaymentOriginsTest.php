<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\External\ExternalOrigins;
use Elcreator\aFinaEfaktura\Export\Capture;
use Elcreator\aFinaEfaktura\Export\InvoiceExporter;
use Elcreator\aFinaEfaktura\Payments\PaymentIntents;
use Elcreator\aFinaEfaktura\Payments\PaymentOrigins;
use Elcreator\aFinaEfaktura\Payments\PaymentPoster;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = efakturaExport($this->fake, ['invoice' => ['delivery_date' => 'trigger_date']]);
    $this->order = $this->s['orders']->put(efakturaOrder(['total' => 12100, 'lines' => [efakturaLine(['unit' => 9837])]]));
    $this->issue = function () {
        $receipt = $this->s['exporter']->export($this->s['connection'], $this->order, $this->s['client'], InvoiceExporter::MANUAL, null, $this->s['clock']->now());
        efakturaRunOriginalJob($this->s);

        return $receipt;
    };
    $this->finance = '0192a4f0-7c1e-7d3a-9b1e-0000000000a1';
    $this->deliver = fn (array $o = []) => $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured($o + ['amount' => 12100, 'factId' => 'fact-1', 'entityId' => $this->finance]));
    $this->payments = fn () => $this->fake->invoice((string) array_values($this->fake->invoices())[0]['id'])['payments'];
    $this->origins = fn () => DB::table(ExternalOrigins::TABLE)->orderBy('id')->get()
        ->map(fn ($r) => [$r->origin, $r->state, $r->local_kind, $r->local_ref, $r->remote_kind, $r->remote_id, (int) $r->amount_minor])->all();
});

it('records a posted payment as aFina\'s export, confirmed with the efaktura.sk payment id', function () {
    ($this->issue)();

    $outcome = ($this->deliver)();
    $row = DB::table(ExternalOrigins::TABLE)->first();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->origins)())->toBe([['afina', 'confirmed', 'payment', $this->finance, 'payment', $outcome->receipt['payment_id'], 12100]])
        ->and([$row->environment, $row->connection_id, $row->organization, $row->commerce_source, $row->order_local_id, $row->currency])
        ->toBe(['test', $this->s['connection']->id(), FakeEfaktura::ORG, EFAKTURA_TEST_SOURCE, '1001', 'EUR'])
        ->and((new ExternalOrigins())->isOwnExport('test', $this->s['connection']->id(), FakeEfaktura::ORG, 'payment', $outcome->receipt['payment_id']))->toBeTrue();
});

it('keeps the export open while its answer is lost, and confirms the one origin once the payment is recovered', function () {
    ($this->issue)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices/*/payments');

    $lost = ($this->deliver)();
    $open = ($this->origins)();
    $held = (new ExternalOrigins())->openAttempt('test', $this->s['connection']->id(), FakeEfaktura::ORG, 'payment',
        [new \Elcreator\aFina\Documents\Issuers\OrderIdentity('test', EFAKTURA_TEST_SOURCE, '1001')], new Money(12100, 'EUR'));
    efakturaTravel($this->fake, 400);
    $found = ($this->deliver)();
    $payments = ($this->payments)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($open)->toBe([['afina', 'attempt', 'payment', $this->finance, 'payment', '', 12100]])
        ->and($held)->toBeTrue()
        ->and($payments)->toHaveCount(1)
        ->and($found->receipt)->toMatchArray(['payment_id' => $payments[0]['id'], 'payment_adopted' => true])
        ->and(($this->origins)())->toBe([['afina', 'confirmed', 'payment', $this->finance, 'payment', $payments[0]['id'], 12100]]);
});

it('marks the export failed when efaktura.sk refused the payment, and confirms it when a retry lands', function () {
    ($this->issue)();
    $this->fake->inject(Fault::rateLimited(), 'POST', 'invoices/*/payments');

    $refused = ($this->deliver)();
    $failed = ($this->origins)();
    $posted = ($this->deliver)();

    expect($refused->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($failed)->toBe([['afina', 'failed', 'payment', $this->finance, 'payment', '', 12100]])
        ->and($posted->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->origins)())->toBe([['afina', 'confirmed', 'payment', $this->finance, 'payment', $posted->receipt['payment_id'], 12100]]);
});

it('marks the export failed on a refusal that ends in a review, as nothing was written', function () {
    ($this->issue)();
    $this->fake->inject(Fault::error(422, 'VALIDATION_ERROR'), 'POST', 'invoices/*/payments');

    $outcome = ($this->deliver)();

    expect($outcome->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->payments)())->toBe([])
        ->and(($this->origins)())->toBe([['afina', 'failed', 'payment', $this->finance, 'payment', '', 12100]]);
});

it('confirms a payment adopted from an invoice already paid by hand as aFina\'s export', function () {
    ($this->issue)();
    $invoice = array_values($this->fake->invoices())[0];
    $byHand = (string) efakturaFake($this->fake, 'POST', "invoices/{$invoice['id']}/payments", ['amount' => '121.00', 'payment_date' => '2026-12-08'])->data()['data']['id'];

    $outcome = ($this->deliver)();

    expect($outcome->receipt)->toMatchArray(['payment_id' => $byHand, 'payment_adopted' => true])
        ->and(($this->origins)())->toBe([['afina', 'confirmed', 'payment', $this->finance, 'payment', $byHand, 12100]]);
});

it('does not post a Finance payment adopted from this connection, and says why', function () {
    ($this->issue)();
    DB::table(ExternalOrigins::TABLE)->insert(['environment' => 'test', 'connection_id' => $this->s['connection']->id(), 'organization' => FakeEfaktura::ORG,
        'origin' => 'external', 'state' => 'confirmed', 'local_kind' => 'payment', 'local_ref' => $this->finance, 'remote_kind' => 'payment', 'remote_id' => 'pay-1',
        'commerce_source' => EFAKTURA_TEST_SOURCE, 'order_local_type' => 'order', 'order_local_id' => '1001', 'currency' => 'EUR', 'amount_minor' => 12100,
        'created_at' => now(), 'updated_at' => now()]);

    $outcome = ($this->deliver)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['payment_skipped'] ?? null)->toBe(PaymentPoster::SKIPPED_ADOPTED)
        ->and(($this->payments)())->toBe([])
        ->and(DB::table(PaymentIntents::TABLE)->count())->toBe(0)
        ->and(DB::table(ExternalOrigins::TABLE)->where('origin', 'afina')->count())->toBe(0);
});

it('posts a payment adopted from another connection', function () {
    ($this->issue)();
    DB::table(ExternalOrigins::TABLE)->insert(['environment' => 'test', 'connection_id' => 'other-connection', 'organization' => '',
        'origin' => 'external', 'state' => 'confirmed', 'local_kind' => 'payment', 'local_ref' => $this->finance, 'remote_kind' => 'payment', 'remote_id' => 'pay-1',
        'commerce_source' => EFAKTURA_TEST_SOURCE, 'order_local_type' => 'order', 'order_local_id' => '1001', 'currency' => 'EUR', 'amount_minor' => 12100,
        'created_at' => now(), 'updated_at' => now()]);

    $outcome = ($this->deliver)();

    expect($outcome->receipt)->toHaveKey('payment_id')
        ->and(($this->payments)())->toHaveCount(1);
});

it('posts as before with an aFina that has no ledger tables', function () {
    ($this->issue)();
    Schema::drop(ExternalOrigins::TABLE);

    $outcome = ($this->deliver)();

    expect((new PaymentOrigins())->available())->toBeFalse()
        ->and($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['payment_id'] ?? null)->toBe(($this->payments)()[0]['id']);
});

it('records the new amount of an attempt lowered by a refund before it was sent', function () {
    $receipt = ($this->issue)();
    $key = \Elcreator\aFinaEfaktura\Support\Keys::bounded('afinaefaktura/' . $this->s['connection']->id() . '/invoice.payment/' . $receipt['invoice_id'] . '/fact-fact-1');
    $this->s['intents']->claim($this->s['connection'], $receipt['invoice_id'], 5000, 5000, $this->finance, 'EUR', '2026-12-08', 'fact-1', $key);
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(5000, $this->finance, refunded: 3000)];

    $outcome = ($this->deliver)(['amount' => 5000]);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->origins)())->toBe([['afina', 'confirmed', 'payment', $this->finance, 'payment', $outcome->receipt['payment_id'], 2000]]);
});

it('keeps one origin per capture when a Finance payment pays several orders', function () {
    $capture = fn (string $order, bool $split) => new Capture(EFAKTURA_TEST_SOURCE, $order, new Money(5000, 'EUR'), 'final', 'card', 'card', new \DateTimeImmutable('2026-12-08'),
        Capture::ref('fact-9:' . $order), $this->finance, 'event-1', $this->finance, $split);
    $origins = new PaymentOrigins();
    $connection = $this->s['connection'];

    foreach (['1001' => 'pay-a', '1002' => 'pay-b'] as $order => $paymentId) {
        $origins->exporting($connection, efakturaOrder(['id' => $order]), $capture($order, true), new Money(5000, 'EUR'));
        $origins->exported($connection, $capture($order, true), $paymentId);
    }

    expect(PaymentOrigins::localRef($capture('1001', false)))->toBe($this->finance)
        ->and(array_map(fn (array $r) => [$r[1], $r[3], $r[5]], ($this->origins)()))->toBe([
            ['confirmed', 'capture/fact-9:1001', 'pay-a'],
            ['confirmed', 'capture/fact-9:1002', 'pay-b'],
        ]);
});

it('splits the captures of a payment of several orders and marks each as such', function () {
    $captures = Capture::fromEvent(efakturaCaptured(['amount' => 10000, 'allocations' => [[EFAKTURA_TEST_SOURCE, '1001', 6000], [EFAKTURA_TEST_SOURCE, '1002', 4000]]]));
    $single = Capture::fromEvent(efakturaCaptured(['amount' => 10000]));

    expect(array_map(fn (Capture $c) => $c->split, $captures))->toBe([true, true])
        ->and($single[0]->split)->toBeFalse();
});
