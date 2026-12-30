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
    $this->captureRef = fn (string $fact) => 'capture/' . $fact . '/invoice/' . rawurlencode((string) array_values($this->fake->invoices())[0]['id']);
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

    expect((new PaymentOrigins(new PaymentIntents()))->available())->toBeFalse()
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

it('keeps one origin per capture when one Finance payment is captured twice', function () {
    ($this->issue)();

    $first = ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    $second = ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);
    $again = ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);

    expect([$first->kind, $second->kind, $again->kind])->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])
        ->and($first->receipt['payment_id'])->not->toBe($second->receipt['payment_id'])
        ->and(($this->origins)())->toBe([
            ['afina', 'confirmed', 'payment', $this->finance, 'payment', $first->receipt['payment_id'], 6050],
            ['afina', 'confirmed', 'payment', ($this->captureRef)('fact-2'), 'payment', $second->receipt['payment_id'], 6050],
        ]);
});

it('does not let a refusal of one capture close the open export of another of the same Finance payment', function () {
    ($this->issue)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices/*/payments');
    $lost = ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    $this->fake->inject(Fault::error(422, 'VALIDATION_ERROR'), 'POST', 'invoices/*/payments');

    $refused = ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($refused->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->origins)())->toBe([
            ['afina', 'attempt', 'payment', $this->finance, 'payment', '', 6050],
            ['afina', 'failed', 'payment', ($this->captureRef)('fact-2'), 'payment', '', 6050],
        ]);
});

it('confirms the payment the inbound side bound to the intent first as aFina\'s export', function () {
    $receipt = ($this->issue)();
    $invoiceId = $receipt['invoice_id'];
    $byHand = (string) efakturaFake($this->fake, 'POST', "invoices/{$invoiceId}/payments", ['amount' => '121.00', 'payment_date' => '2026-12-08'])->data()['data']['id'];
    $key = \Elcreator\aFinaEfaktura\Support\Keys::bounded('afinaefaktura/' . $this->s['connection']->id() . '/invoice.payment/' . $invoiceId . '/fact-fact-1');
    $this->s['intents']->claim($this->s['connection'], $invoiceId, 12100, null, $this->finance, 'EUR', '2026-12-08', 'fact-1', $key);
    $this->s['intents']->own($this->s['connection']->id(), $invoiceId, $byHand, 12100, 'EUR', '2026-12-08');

    $outcome = ($this->deliver)();

    expect($outcome->receipt['payment_id'])->toBe($byHand)
        ->and(array_map(fn (array $r) => [$r[1], $r[3], $r[5]], ($this->origins)()))->toBe([['confirmed', $this->finance, $byHand]]);
});

it('records a capture without a Finance payment under its capture ref', function () {
    ($this->issue)();

    $outcome = ($this->deliver)(['source' => 'shop', 'entityId' => 'ch_1']);

    expect(array_map(fn (array $r) => [$r[1], $r[3], $r[5]], ($this->origins)()))->toBe([['confirmed', ($this->captureRef)('fact-1'), $outcome->receipt['payment_id']]]);
});

it('records a later capture under the Finance payment uuid when the first intent was voided before it was sent', function () {
    $receipt = ($this->issue)();
    $key = \Elcreator\aFinaEfaktura\Support\Keys::bounded('afinaefaktura/' . $this->s['connection']->id() . '/invoice.payment/' . $receipt['invoice_id'] . '/fact-fact-1');
    $this->s['intents']->void($this->s['intents']->claim($this->s['connection'], $receipt['invoice_id'], 6050, null, $this->finance, 'EUR', '2026-12-08', 'fact-1', $key));

    $second = ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);
    $voided = ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);

    expect($second->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($voided->receipt['payment_id'] ?? null)->toBeNull()
        ->and(($this->origins)())->toBe([['afina', 'confirmed', 'payment', $this->finance, 'payment', $second->receipt['payment_id'], 6050]])
        ->and((new ExternalOrigins())->crossed($this->s['connection']->id(), $this->finance))->toBeTrue();
});

it('keeps the uuid with a capture refused after its POST, which only an aFina before 0.1.96 sees as crossed', function () {
    ($this->issue)();
    $this->fake->inject(Fault::error(422, 'VALIDATION_ERROR'), 'POST', 'invoices/*/payments');
    $refused = ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);

    $second = ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);

    expect($refused->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($second->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->origins)())->toBe([
            ['afina', 'failed', 'payment', $this->finance, 'payment', '', 6050],
            ['afina', 'confirmed', 'payment', ($this->captureRef)('fact-2'), 'payment', $second->receipt['payment_id'], 6050],
        ])
        ->and((new ExternalOrigins())->crossed($this->s['connection']->id(), $this->finance))->toBe(!class_exists(\Elcreator\aFina\Documents\Corrections\MirroredRefunds::class));
});

it('confirms an export in doubt under the ref it was opened with after another capture of the payment posted', function () {
    ($this->issue)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices/*/payments');
    $lost = ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);
    $first = ($this->deliver)(['factId' => 'fact-1', 'amount' => 6050]);
    efakturaTravel($this->fake, 400);

    $found = ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);

    expect([$lost->kind, $first->kind, $found->kind])->toBe([DeliveryOutcome::RETRY, DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])
        ->and(($this->origins)())->toBe([
            ['afina', 'confirmed', 'payment', $this->finance, 'payment', $found->receipt['payment_id'], 6050],
            ['afina', 'confirmed', 'payment', ($this->captureRef)('fact-1'), 'payment', $first->receipt['payment_id'], 6050],
        ]);
});

it('reserves an intent\'s origin ref once and answers nothing for an intent that never exported', function () {
    $receipt = ($this->issue)();
    $claim = fn (string $fact) => $this->s['intents']->claim($this->s['connection'], $receipt['invoice_id'], 6050, null, $this->finance, 'EUR', '2026-12-08', $fact,
        \Elcreator\aFinaEfaktura\Support\Keys::bounded('afinaefaktura/' . $this->s['connection']->id() . '/invoice.payment/' . $receipt['invoice_id'] . '/fact-' . $fact));
    [$a, $b] = [$claim('fact-1'), $claim('fact-2')];

    $none = $this->s['intents']->originRef($b, 'capture/fact-2', false);
    $first = $this->s['intents']->originRef($b, 'capture/fact-2', true);
    $other = $this->s['intents']->originRef($a, 'capture/fact-1', true);

    expect([$none, $first, $other, $this->s['intents']->originRef($b, 'capture/fact-2', true), $this->s['intents']->originRef($a, 'capture/fact-1', false)])
        ->toBe([null, $this->finance, 'capture/fact-1', $this->finance, 'capture/fact-1']);
});

it('keeps the uuid with a capture in doubt when an earlier intent of the payment is voided meanwhile', function () {
    $receipt = ($this->issue)();
    $key = \Elcreator\aFinaEfaktura\Support\Keys::bounded('afinaefaktura/' . $this->s['connection']->id() . '/invoice.payment/' . $receipt['invoice_id'] . '/fact-fact-1');
    $early = $this->s['intents']->claim($this->s['connection'], $receipt['invoice_id'], 6050, null, $this->finance, 'EUR', '2026-12-08', 'fact-1', $key);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices/*/payments');
    $lost = ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);
    $this->s['intents']->void($early);
    efakturaTravel($this->fake, 400);

    $found = ($this->deliver)(['factId' => 'fact-2', 'amount' => 6050]);

    expect([$lost->kind, $found->kind])->toBe([DeliveryOutcome::RETRY, DeliveryOutcome::SUCCEEDED])
        ->and(($this->origins)())->toBe([['afina', 'confirmed', 'payment', $this->finance, 'payment', $found->receipt['payment_id'], 6050]])
        ->and((new ExternalOrigins())->crossed($this->s['connection']->id(), $this->finance))->toBeTrue();
});

it('gives each intent of one capture its own origin ref when the capture reaches two invoices', function (bool $finance) {
    $receipt = ($this->issue)();
    $capture = Capture::fromEvent(efakturaCaptured($finance ? ['factId' => 'fact-2', 'amount' => 6050, 'entityId' => $this->finance]
        : ['factId' => 'fact-2', 'amount' => 6050, 'source' => 'shop', 'entityId' => 'ch_1']))[0];
    $claim = fn (string $invoiceId, string $fact) => $this->s['intents']->claim($this->s['connection'], $invoiceId, 6050, null, $capture->financePaymentId, 'EUR', '2026-12-08', $fact,
        \Elcreator\aFinaEfaktura\Support\Keys::bounded('afinaefaktura/' . $this->s['connection']->id() . '/invoice.payment/' . $invoiceId . '/fact-' . $fact));
    $exports = new PaymentOrigins($this->s['intents']);

    // With a Finance payment an earlier capture holds its uuid, so both intents below fall back to the capture's ref.
    if ($finance) {
        $exports->exported($this->s['connection'], $capture, $claim($receipt['invoice_id'], 'fact-1'), 'pay-0');
    }

    $exports->exported($this->s['connection'], $capture, $claim($receipt['invoice_id'], 'fact-2'), 'pay-1');
    $exports->exported($this->s['connection'], $capture, $claim('inv-2', 'fact-2'), 'pay-2');
    $confirmed = array_map(fn (array $r) => [$r[3], $r[5]], array_slice(($this->origins)(), $finance ? 1 : 0));

    expect($confirmed)->toBe([[($this->captureRef)('fact-2'), 'pay-1'], ['capture/fact-2/invoice/inv-2', 'pay-2']]);
})->with(['with a Finance payment' => true, 'without one' => false]);

it('recovers an attempt in doubt before skipping a Finance payment adopted from this connection meanwhile', function () {
    ($this->issue)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices/*/payments');
    $lost = ($this->deliver)();
    efakturaAdoptedFrom($this->s['connection']->id(), $this->finance);
    efakturaTravel($this->fake, 400);

    $found = ($this->deliver)();
    $payments = ($this->payments)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($payments)->toHaveCount(1)
        ->and($found->receipt)->toMatchArray(['payment_id' => $payments[0]['id']])
        ->and($found->receipt)->not->toHaveKey('payment_skipped')
        ->and(array_values(array_filter(($this->origins)(), fn (array $r) => $r[0] === 'afina')))
        ->toBe([['afina', 'confirmed', 'payment', $this->finance, 'payment', $payments[0]['id'], 12100]]);
});

it('sends nothing for a pending attempt once its Finance payment is adopted from this connection, and stops counting it', function () {
    $receipt = ($this->issue)();
    $this->fake->inject(Fault::rateLimited(), 'POST', 'invoices/*/payments');
    $refused = ($this->deliver)();
    efakturaAdoptedFrom($this->s['connection']->id(), $this->finance);

    $skipped = ($this->deliver)();
    $again = ($this->deliver)();

    expect($refused->kind)->toBe(DeliveryOutcome::RETRY)
        ->and([$skipped->receipt['payment_skipped'] ?? null, $again->receipt['payment_skipped'] ?? null])->toBe([PaymentPoster::SKIPPED_ADOPTED, PaymentPoster::SKIPPED_ADOPTED])
        ->and(($this->payments)())->toBe([])
        ->and($this->s['intents']->live($this->s['connection']->id(), $receipt['invoice_id']))->toBeFalse()
        ->and(array_values(array_filter(($this->origins)(), fn (array $r) => $r[0] === 'afina')))
        ->toBe([['afina', 'failed', 'payment', $this->finance, 'payment', '', 12100]]);
});

it('does not send again an attempt in doubt that proved absent after its Finance payment was adopted from this connection', function () {
    $receipt = ($this->issue)();
    $this->fake->inject(Fault::timeout(), 'POST', 'invoices/*/payments');
    $lost = ($this->deliver)();
    efakturaAdoptedFrom($this->s['connection']->id(), $this->finance);
    efakturaTravel($this->fake, 400);

    $skipped = ($this->deliver)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($skipped->receipt['payment_skipped'] ?? null)->toBe(PaymentPoster::SKIPPED_ADOPTED)
        ->and(($this->payments)())->toBe([])
        ->and($this->s['intents']->live($this->s['connection']->id(), $receipt['invoice_id']))->toBeFalse()
        ->and(array_values(array_filter(($this->origins)(), fn (array $r) => $r[0] === 'afina')))
        ->toBe([['afina', 'failed', 'payment', $this->finance, 'payment', '', 12100]]);
});

function efakturaAdoptedFrom(string $connectionId, string $paymentId): void
{
    DB::table(ExternalOrigins::TABLE)->insert(['environment' => 'test', 'connection_id' => $connectionId, 'organization' => FakeEfaktura::ORG,
        'origin' => 'external', 'state' => 'confirmed', 'local_kind' => 'payment', 'local_ref' => $paymentId, 'remote_kind' => 'payment', 'remote_id' => 'pay-1',
        'commerce_source' => EFAKTURA_TEST_SOURCE, 'order_local_type' => 'order', 'order_local_id' => '1001', 'currency' => 'EUR', 'amount_minor' => 12100,
        'created_at' => now(), 'updated_at' => now()]);
}
