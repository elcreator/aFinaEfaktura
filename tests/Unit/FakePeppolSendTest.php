<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\FakeHttpServer;

beforeEach(function () {
    $this->fake = FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z');
    $this->create = fn (array $override = []) => efakturaFake($this->fake, 'POST', 'invoices', efakturaInvoiceBody($override))->data()['data']['id'];
});

it('preflights an invoice: ready, or the repair codes set through the fake', function () {
    $id = ($this->create)();

    $ready = efakturaFake($this->fake, 'POST', "invoices/{$id}/preflight")->data();
    $this->fake->preflightRepair($id, ['MISSING_BUYER_ADDRESS']);
    $repair = efakturaFake($this->fake, 'POST', "invoices/{$id}/preflight")->data();

    expect($ready['data'] ?? $ready)->toMatchArray(['send_ready' => true, 'repair' => []])
        ->and($repair['data'] ?? $repair)->toMatchArray(['send_ready' => false, 'repair' => ['MISSING_BUYER_ADDRESS']]);
});

it('queues a send, settles it to SENT after peppol_settle_seconds, and refuses a second send', function () {
    $this->fake->switch('peppol_settle_seconds', 60);
    $id = ($this->create)();

    $sent = efakturaFake($this->fake, 'POST', "peppol/send/{$id}");
    $queued = efakturaFake($this->fake, 'GET', "peppol/status/{$id}")->data();
    $this->fake->advance(61);
    $settled = efakturaFake($this->fake, 'GET', "peppol/status/{$id}")->data();
    $again = efakturaFake($this->fake, 'POST', "peppol/send/{$id}");

    expect($sent->status)->toBe(202)
        ->and(($queued['data'] ?? $queued)['status'])->toBe('QUEUED')
        ->and(($settled['data'] ?? $settled)['status'])->toBe('SENT')
        ->and([$again->status, $again->data()['error']['code']])->toBe([409, 'ALREADY_SENT'])
        ->and(efakturaFake($this->fake, 'GET', "invoices/{$id}")->data())->not->toHaveKey('peppol_sent_at');
});

it('settles a queued send with an error message to ERROR', function () {
    $id = ($this->create)();
    efakturaFake($this->fake, 'POST', "peppol/send/{$id}");
    $this->fake->peppolError($id, 'AS4 delivery failed.');

    // A send settles once; set before it settles, the error is reported.
    $this->fake->state()->organizations[FakeEfaktura::ORG]['invoices'][$id]['peppol_status'] = 'QUEUED';
    $status = efakturaFake($this->fake, 'GET', "peppol/status/{$id}")->data();

    expect(($status['data'] ?? $status))->toMatchArray(['status' => 'ERROR', 'error_message' => 'AS4 delivery failed.']);
});

it('refuses a send without credits with a flat 402, and decrements credits per send', function () {
    $first = ($this->create)();
    $second = ($this->create)();
    $this->fake->credits(FakeEfaktura::ORG, 1);

    $ok = efakturaFake($this->fake, 'POST', "peppol/send/{$first}");
    $refused = efakturaFake($this->fake, 'POST', "peppol/send/{$second}");

    expect($ok->status)->toBe(202)
        ->and($refused->status)->toBe(402)
        ->and($refused->data())->toMatchArray(['code' => 'INSUFFICIENT_CREDIT'])
        ->and($this->fake->organization(FakeEfaktura::ORG)['credits'])->toBe(0);
});

it('refuses a send for a buyer outside Peppol at once, or reports it in the status, by receiver_not_registered_on', function () {
    $this->fake->unregisterParticipant('9915:2099000001', '0245:2099000001');
    $id = ($this->create)();

    $refused = efakturaFake($this->fake, 'POST', "peppol/send/{$id}");
    $this->fake->switch('receiver_not_registered_on', 'status');
    $queued = efakturaFake($this->fake, 'POST', "peppol/send/{$id}");
    $status = efakturaFake($this->fake, 'GET', "peppol/status/{$id}")->data();

    expect([$refused->status, $refused->data()['error']['code']])->toBe([422, 'RECEIVER_NOT_REGISTERED'])
        ->and($queued->status)->toBe(202)
        ->and(($status['data'] ?? $status)['status'])->toBe('ERROR')
        ->and(($status['data'] ?? $status)['error_message'])->toContain('RECEIVER_NOT_REGISTERED');
});

it('refuses a send of an organisation whose Peppol account is not active, with the status the switch names', function (int $status) {
    $this->fake->switch('peppol_inactive_status', $status);
    $id = ($this->create)();
    $this->fake->peppolStatus(FakeEfaktura::ORG, 'pending');

    $refused = efakturaFake($this->fake, 'POST', "peppol/send/{$id}");

    expect($refused->status)->toBe($status)
        ->and($refused->data()['error']['message'])->toBe('Peppol účet nie je aktívny.');
})->with([422, 403]);

it('records a payment under the date field the switch names, answers ALREADY_PAID when paid in full, and lists payments by switch', function () {
    $id = ($this->create)();

    $part = efakturaFake($this->fake, 'POST', "invoices/{$id}/payments", ['amount' => '100.00', 'payment_date' => '2026-12-08']);
    $partial = efakturaFake($this->fake, 'GET', "invoices/{$id}")->data();
    efakturaFake($this->fake, 'POST', "invoices/{$id}/payments", ['amount' => '23.00', 'payment_date' => '2026-12-08']);
    $over = efakturaFake($this->fake, 'POST', "invoices/{$id}/payments", ['amount' => '1.00', 'payment_date' => '2026-12-08']);
    $this->fake->switch('invoice_payments_listed', false);
    $hidden = efakturaFake($this->fake, 'GET', "invoices/{$id}")->data();
    $this->fake->switch('payment_date_field', 'paid_on');
    $other = ($this->create)();
    $wrongField = efakturaFake($this->fake, 'POST', "invoices/{$other}/payments", ['amount' => '1.00', 'payment_date' => '2026-12-08']);

    expect($part->status)->toBe(201)
        ->and(($partial['data'] ?? $partial)['status'])->toBe('partially_paid')
        ->and(($partial['data'] ?? $partial)['payments'][0])->toHaveKeys(['id', 'amount', 'payment_date', 'created_at'])
        ->and(($partial['data'] ?? $partial)['payments'][0])->not->toHaveKey('amount_minor')
        ->and([$over->status, $over->data()['error']['code']])->toBe([422, 'ALREADY_PAID'])
        ->and($hidden['data'] ?? $hidden)->not->toHaveKey('payments')
        ->and([$wrongField->status, $wrongField->data()['error']['code']])->toBe([422, 'VALIDATION_ERROR']);
});

it('replays a payment by Idempotency-Key only when payment_idempotency is on', function (bool $on, int $payments) {
    $this->fake->switch('payment_idempotency', $on);
    $id = ($this->create)();
    $body = ['amount' => '10.00', 'payment_date' => '2026-12-08'];

    $first = efakturaFake($this->fake, 'POST', "invoices/{$id}/payments", $body, ['Idempotency-Key' => 'k-1']);
    $second = efakturaFake($this->fake, 'POST', "invoices/{$id}/payments", $body, ['Idempotency-Key' => 'k-1']);

    expect(count($this->fake->invoice($id)['payments']))->toBe($payments)
        ->and($second->data()['data']['id'] === $first->data()['data']['id'])->toBe($on);
})->with([[true, 1], [false, 2]]);

it('drives credits, preflight repairs and Peppol errors through /__fake', function () {
    $stateFile = EFAKTURA_TEST_ROOT . '/fake-efaktura-' . bin2hex(random_bytes(4)) . '.json';
    $server = new FakeHttpServer($stateFile);
    $server->respond('POST', '/__fake/clock', [], json_encode(['freeze' => '2026-12-08T09:00:00Z']));
    $id = json_decode($server->respond('POST', '/v1/agent/invoices', efakturaFakeHeaders(), (string) json_encode(efakturaInvoiceBody()))->body, true)['data']['id'];

    $credits = $server->respond('POST', '/__fake/credits', [], json_encode(['organization' => FakeEfaktura::ORG, 'credits' => 0]));
    $preflight = $server->respond('POST', '/__fake/preflight', [], json_encode(['invoice' => $id, 'repair' => ['MISSING_IBAN']]));
    $error = $server->respond('POST', '/__fake/peppol-error', [], json_encode(['invoice' => $id, 'message' => 'AS4 delivery failed.']));
    $unknown = $server->respond('POST', '/__fake/preflight', [], json_encode(['invoice' => 'no-such-invoice', 'repair' => []]));
    $records = json_decode($server->respond('GET', '/__fake/records?organization=' . FakeEfaktura::ORG, [], '')->body, true)['records'];
    $record = array_values(array_filter($records, fn ($r) => ($r['id'] ?? null) === $id))[0] ?? null;
    $send = $server->respond('POST', "/v1/agent/peppol/send/{$id}", efakturaFakeHeaders(), '');

    expect([$credits->status, $preflight->status, $error->status, $unknown->status])->toBe([200, 200, 200, 400])
        ->and($record['preflight_repair'] ?? null)->toBe(['MISSING_IBAN'])
        ->and($record['peppol_error'] ?? null)->toBe('AS4 delivery failed.')
        ->and($send->status)->toBe(402);
});
