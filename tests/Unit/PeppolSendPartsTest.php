<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFinaEfaktura\Exceptions\PolicyRefused;
use Elcreator\aFinaEfaktura\Exceptions\SendDeferred;
use Elcreator\aFinaEfaktura\Http\OutcomeMapper;
use Elcreator\aFinaEfaktura\Invoice\CreateIntent;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Peppol\PeppolStatus;
use Elcreator\aFinaEfaktura\Peppol\PreflightResult;
use Elcreator\aFinaEfaktura\Peppol\SendWindow;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Keys;
use Elcreator\aFinaEfaktura\Support\Locks;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Support\Facades\DB;

it('maps the refusals the send and the payment answer to PolicyRefused with their own code', function (int $status, string $code) {
    $http = new \Illuminate\Http\Client\Factory();
    $http->fake(fn () => \Illuminate\Http\Client\Factory::response(json_encode(['error' => ['code' => $code, 'message' => 'x']]), $status, ['Content-Type' => 'application/json']));
    $client = efakturaClient(FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z'), $http)['client'];

    $error = efakturaCatch(fn () => $client->send('POST', 'peppol/send/x', [], ['x' => 1]));

    expect($error)->toBeInstanceOf(PolicyRefused::class)
        ->and($error->errorCode)->toBe($code)
        ->and((new OutcomeMapper())->map($error)->kind)->toBe(DeliveryOutcome::PERMANENT);
})->with([[422, 'RECEIVER_NOT_REGISTERED'], [409, 'ALREADY_SENT'], [422, 'ALREADY_PAID']]);

it('maps the send cut-off to a deferred wait that spends no attempt', function () {
    $outcome = (new OutcomeMapper())->map(new SendDeferred('after the cut-off', 1500));

    expect($outcome->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($outcome->waits)->toBeTrue()
        ->and($outcome->retryAfterSeconds)->toBe(1500)
        ->and($outcome->error)->toStartWith('SEND_CUTOFF: ');
});

it('defers after the cut-off until 00:05 the next day in Bratislava, and finds a missed send day only from 2027', function () {
    efakturaBoot();
    $fake = FakeEfaktura::seeded();
    efakturaFreeze($fake, '2026-12-08T22:40:00Z');
    $s = efakturaServices($fake);
    $connection = efakturaKeyConnection($s);
    $window = new SendWindow($s['settings'], $s['quota']->clock());

    $deferred = efakturaCatch(fn () => $window->beforeCreate($connection));
    $old = $window->dayMissed($connection, '2026-12-07');
    efakturaFreeze($fake, '2027-01-05T10:00:00Z');

    expect($deferred)->toBeInstanceOf(SendDeferred::class)
        ->and($deferred->retryAfterSeconds)->toBe(25 * 60)
        ->and($old)->toBeFalse()
        ->and($window->dayMissed($connection, '2027-01-04'))->toBeTrue()
        ->and($window->dayMissed($connection, '2027-01-05'))->toBeFalse()
        ->and(fn () => $window->beforeCreate($connection))->not->toThrow(SendDeferred::class);
});

it('defers a new Peppol invoice between 00:00 and 00:05 in Bratislava to 00:05, and lets it through at 00:06', function () {
    efakturaBoot();
    $fake = FakeEfaktura::seeded();
    efakturaFreeze($fake, '2026-12-08T23:02:00Z'); // 00:02 on 9 December in Bratislava
    $s = efakturaServices($fake);
    $connection = efakturaKeyConnection($s);
    $window = new SendWindow($s['settings'], $s['quota']->clock());

    $early = efakturaCatch(fn () => $window->beforeCreate($connection));
    efakturaFreeze($fake, '2026-12-08T23:06:00Z');

    expect($early)->toBeInstanceOf(SendDeferred::class)
        ->and($early->retryAfterSeconds)->toBe(3 * 60)
        ->and(fn () => $window->beforeCreate($connection))->not->toThrow(SendDeferred::class);
});

it('reads a Peppol status in any case, and finds a recipient outside Peppol only in an ERROR', function () {
    $queued = PeppolStatus::fromApi(['status' => 'queued']);
    $error = PeppolStatus::fromApi(['status' => 'ERROR', 'error_message' => 'Príjemca nie je registrovaný v sieti Peppol.']);
    $other = PeppolStatus::fromApi(['status' => 'ERROR', 'error_message' => 'AS4 timeout']);

    expect([$queued->state, $queued->dispatched(), $queued->sent()])->toBe(['QUEUED', true, false])
        ->and([PeppolStatus::fromApi(['status' => 'not_sent'])->dispatched(), PeppolStatus::fromApi([])->state])->toBe([false, 'unknown'])
        ->and([$error->failed(), $error->notRegistered()])->toBe([true, true])
        ->and($other->notRegistered())->toBeFalse()
        ->and(PeppolStatus::fromApi(['status' => 'QUEUED', 'error_message' => 'nie je registrovaný'])->notRegistered())->toBeFalse();
});

it('takes a preflight as ready only for an explicit send_ready without repairs', function () {
    expect(PreflightResult::fromApi(['send_ready' => true])->ready)->toBeTrue()
        ->and(PreflightResult::fromApi([])->ready)->toBeFalse()
        ->and(PreflightResult::fromApi(['send_ready' => 'true'])->ready)->toBeFalse()
        ->and(PreflightResult::fromApi(['send_ready' => true, 'repair' => [['code' => 'missing buyer-address'], 'x', '<b>']])->repair)->toBe(['MISSING_BUYER_ADDRESS'])
        ->and(PreflightResult::fromApi(['send_ready' => true, 'repair' => ['MISSING_IBAN']])->ready)->toBeFalse();
});

it('bounds a long key by a hash of the whole, and leaves keys up to 191 bytes alone', function () {
    $short = str_repeat('a', 191);
    $long = str_repeat('a', 300);

    expect(Keys::bounded($short))->toBe($short)
        ->and(strlen(Keys::bounded($long)))->toBeLessThanOrEqual(191)
        ->and(Keys::bounded($long))->not->toBe(Keys::bounded($long . 'b'))
        ->and(Keys::bounded($long))->toStartWith(str_repeat('a', 156) . '/h-');
});

it('takes a named lock only inside a transaction, and holds one row per name', function () {
    efakturaBoot();
    $db = DB::connection();

    $outside = efakturaCatch(fn () => Locks::hold($db, 'afinaefaktura:finance-payment:x'));
    $db->transaction(function () use ($db) {
        Locks::hold($db, 'afinaefaktura:finance-payment:x');
        Locks::hold($db, 'afinaefaktura:finance-payment:x');
    });

    expect($outside)->toBeInstanceOf(\LogicException::class)
        ->and(DB::table('efaktura_locks')->count())->toBe(1);
});

it('reads efaktura.sk amounts as decimal strings or numbers exactly, and keeps no buyer data in the stored invoice', function () {
    $invoice = IssuedInvoice::fromApi(['id' => 'i1', 'number' => '20260001', 'number_prefix' => 'FA', 'total' => '123.45', 'total_without_vat' => 100.37, 'vat_total' => 23.08,
        'currency' => 'EUR', 'customer' => ['name' => 'Example Buyer s.r.o.', 'email' => 'buyer@example.test']], 'EUR');

    expect([$invoice->totalMinor, $invoice->baseMinor, $invoice->vatMinor, $invoice->label()])->toBe([12345, 10037, 2308, 'FA20260001'])
        ->and(IssuedInvoice::minor(0.1 + 0.2, 'EUR'))->toBe(30)
        ->and(IssuedInvoice::minor('abc', 'EUR'))->toBeNull()
        ->and(json_encode($invoice->toArray()))->not->toContain('example.test')
        ->and(IssuedInvoice::fromArray($invoice->toArray()))->toEqual($invoice);
});

it('keys the create of an order by its URL-encoded source and id, so no two orders share a key', function () {
    efakturaBoot();
    $s = efakturaServices(FakeEfaktura::seeded());
    $connection = efakturaKeyConnection($s);
    $key = fn (string $source, string $id) => \Elcreator\aFinaEfaktura\Invoice\InvoiceIssuer::key($connection, efakturaOrder(['source' => $source, 'localId' => $id]));

    expect($key('shop-a', '123'))->not->toBe($key('shop', 'a-123'))
        ->and($key('shop', 'a/123'))->not->toBe($key('shop/a', '123'))
        ->and($key('shop', '123'))->toEndWith('/invoice.create/order/shop/123')
        ->and(strlen($key('shop', str_repeat('9', 300))))->toBeLessThanOrEqual(191);
});

it('sends the first create attempt under the operation key and later ones under the key and the attempt', function () {
    $row = (object) ['id' => 1, 'operation_key' => 'afinaefaktura/c/invoice.create/order-shop-1', 'issue_date' => '2027-01-05', 'order_revision' => '1',
        'payload_hash' => str_repeat('a', 64), 'status' => 'pending', 'attempt' => 1, 'attempt_at' => '2027-01-05 10:00:00', 'invoice_id' => null];

    expect(CreateIntent::fromRow($row)->idempotencyKey())->toBe('afinaefaktura/c/invoice.create/order-shop-1')
        ->and(CreateIntent::fromRow((object) (['attempt' => 2] + (array) $row))->idempotencyKey())->toBe('afinaefaktura/c/invoice.create/order-shop-1/a2');
});

it('keeps the EF05 review details by kind and drops what does not fit', function () {
    efakturaBoot();
    $queue = new ReviewQueue();

    $item = $queue->raise('0192a4f0-7c1e-7d3a-9b1e-000000000001', 'test', 'IN_DOUBT_AMBIGUOUS', 'order:demo-shop:1001', [
        'invoice_ids' => ['5e1c0d2a-0000-4000-b000-000000000006', '5e1c0d2a-0000-4000-b000-000000000007'],
        // A list is kept whole or not at all.
        'payment_ids' => ['9a7b0c1d-0000-4000-a000-000000000013', 'bad id with spaces'],
        'amount_minor' => 12300,
        'paid_on' => '2026-12-08',
        'reasons' => ['buyer_not_company', 'scenario_excluded'],
        'scheme' => '9915',
        'reason' => 'not_registered',
        'buyer_name' => 'Example Buyer s.r.o.',
    ]);

    expect($item->details)->toMatchArray([
        'invoice_ids' => ['5e1c0d2a-0000-4000-b000-000000000006', '5e1c0d2a-0000-4000-b000-000000000007'],
        'amount_minor' => 12300,
        'paid_on' => '2026-12-08',
        'reasons' => ['buyer_not_company', 'scenario_excluded'],
        'scheme' => '9915',
        'reason' => 'not_registered',
    ])
        ->and($item->details)->not->toHaveKey('buyer_name')
        ->and($item->details)->not->toHaveKey('payment_ids');
});
