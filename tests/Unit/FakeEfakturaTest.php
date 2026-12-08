<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaEfaktura\Testing\FakeApi;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\FakeResponse;
use Elcreator\aFinaEfaktura\Testing\Fault;

/** One request to the engine; JSON bodies are encoded. */
function efakturaFake(FakeEfaktura $fake, string $method, string $path, array|string|null $body = null, array $headers = []): FakeResponse
{
    $headers = array_replace(efakturaFakeHeaders(), $headers);

    return $fake->handle($method, 'https://api.efaktura.sk/v1/agent/' . ltrim($path, '/'), array_filter($headers, static fn ($v) => $v !== null),
        is_array($body) ? (string) json_encode($body) : (string) $body);
}

it('answers the sandbox texts for a missing key, an unknown key and a missing organisation', function () {
    $fake = FakeEfaktura::seeded();

    $noKey = efakturaFake($fake, 'GET', 'organizations', null, ['X-API-Key' => null]);
    $badKey = efakturaFake($fake, 'GET', 'organizations', null, ['X-API-Key' => 'efk_pk_test_no-such-key']);
    $noOrg = efakturaFake($fake, 'GET', 'invoices', null, ['X-Organization-Id' => null]);
    $foreign = efakturaFake($fake, 'GET', 'invoices', null, ['X-Organization-Id' => FakeEfaktura::ORG_FOREIGN]);
    $orgs = efakturaFake($fake, 'GET', 'organizations', null, ['X-Organization-Id' => null]);

    expect([$noKey->status, $noKey->data()['error']['code'], $noKey->data()['error']['message']])->toBe([401, 'UNAUTHORIZED', 'Chýba hlavička X-API-Key.'])
        ->and($badKey->data()['error']['message'])->toStartWith('Neplatný API kľúč.')
        ->and([$noOrg->status, $noOrg->data()['error']['message']])->toBe([403, 'X-Organization-Id header is required for this endpoint'])
        ->and($foreign->status)->toBe(403)
        ->and($orgs->status)->toBe(200)
        ->and(array_column($orgs->data()['data'], 'id'))->toBe([FakeEfaktura::ORG, FakeEfaktura::ORG_NEW])
        ->and($noKey->data()['error']['request_id'])->toBe($noKey->headers['X-Request-Id'])
        ->and($orgs->headers)->toHaveKeys(['X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset', 'X-Request-Id']);
});

it('answers one organisation as a plain object with its Peppol status', function () {
    $fake = FakeEfaktura::seeded();

    $org = efakturaFake($fake, 'GET', 'organizations/' . FakeEfaktura::ORG, null, ['X-Organization-Id' => null]);
    $other = efakturaFake($fake, 'GET', 'organizations/' . FakeEfaktura::ORG_LIVE);

    expect($org->data())->not->toHaveKey('data')
        ->and($org->data()['id'])->toBe(FakeEfaktura::ORG)
        ->and($org->data()['peppol_status'])->toBe(['status' => 'enrolled', 'participant_id' => '9915:2099000100'])
        ->and($other->status)->toBe(403);
});

it('enrols with the sandbox test tokens: refused, held by another provider, migrated or enrolled', function () {
    $fake = FakeEfaktura::seeded();
    $enroll = fn (array $body, string $org = FakeEfaktura::ORG_NEW, array $headers = []) => efakturaFake($fake, 'POST', 'peppol/enroll', $body, ['X-Organization-Id' => $org] + $headers);

    $invalid = $enroll(['verificationTokenHex' => FakeEfaktura::ENROLL_INVALID]);
    $notHex = $enroll(['verificationTokenHex' => 'xyz']);
    $held = $enroll(['verificationTokenHex' => FakeEfaktura::ENROLL_HELD_ELSEWHERE]);
    $heldStatus = $fake->organization(FakeEfaktura::ORG_NEW)['peppol_status'];
    $migrated = $enroll(['verificationTokenHex' => FakeEfaktura::ENROLL_HELD_ELSEWHERE, 'migrationCode' => 'MIG-0001']);
    $live = $enroll(['verificationTokenHex' => FakeEfaktura::ENROLL_INVALID], FakeEfaktura::ORG_LIVE, ['X-API-Key' => FakeEfaktura::KEY_LIVE]);

    expect([$invalid->status, $invalid->data()['error']['code']])->toBe([400, 'VALIDATION_ERROR'])
        ->and($notHex->status)->toBe(400)
        ->and([$held->status, $held->data()['status']])->toBe([201, 'send_only'])
        ->and($held->data()['reception']['held_by']['ap_host'])->toEndWith('.example.test')
        ->and($heldStatus['held_by']['provider'])->toBe('other')
        ->and($migrated->data())->toBe(['status' => 'enrolled', 'participant_id' => '9915:2099000200'])
        ->and($live->data())->toBe(['status' => 'enrolled', 'participant_id' => '0245:2099000400'])
        ->and(json_encode($fake->calls('POST', 'peppol/enroll')))->not->toContain('MIG-0001');
});

it('creates, numbers per organisation and year, and lists invoices', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z');

    $first = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody());
    $second = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody(['order_number' => 'R-814', 'issue_date' => '2027-01-02']));
    $otherOrg = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody(), ['X-Organization-Id' => FakeEfaktura::ORG_NEW]);
    $list = efakturaFake($fake, 'GET', 'invoices?limit=1&offset=1');

    expect($first->status)->toBe(201)
        ->and($first->data()['data'])->toMatchArray(['number' => '20260001', 'number_prefix' => 'FA', 'status' => 'issued', 'total' => 123.0, 'peppol_status' => 'not_sent'])
        ->and($second->data()['data']['number'])->toBe('20270001')
        ->and($otherOrg->data()['data']['number_prefix'])->toBe('FB')
        ->and($otherOrg->data()['data']['number'])->toBe('20260001')
        ->and($list->data())->toMatchArray(['total' => 2, 'limit' => 1, 'offset' => 1])
        ->and($list->data()['data'][0]['order_number'])->toBe('R-814');
});

it('previews with dry_run without a number or a record', function () {
    $fake = FakeEfaktura::seeded();

    $preview = efakturaFake($fake, 'POST', 'invoices?dry_run=true', efakturaInvoiceBody());

    expect($preview->status)->toBe(200)
        ->and($preview->data()['data'])->toMatchArray(['dry_run' => true, 'id' => null, 'number' => null, 'status' => 'preview'])
        ->and($fake->invoices())->toBe([]);
});

it('validates like efaktura.sk: details per field, a taken number, register identity in the sandbox', function () {
    $fake = FakeEfaktura::seeded();
    $invalid = efakturaFake($fake, 'POST', 'invoices', ['customer' => ['name' => ''], 'items' => [['description' => 'x', 'quantity' => 0, 'vat_rate' => 20]]]);
    efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody(['invoice_number' => 'X-1']));
    $taken = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody(['invoice_number' => 'X-1']));
    $unregistered = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody(['made_up_details' => false]));
    $registered = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody(['made_up_details' => false, 'customer' => ['name' => 'Registered Example s.r.o.', 'ico' => '99000500', 'dic' => '2099000500']]));
    $live = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody(['made_up_details' => false]), ['X-API-Key' => FakeEfaktura::KEY_LIVE, 'X-Organization-Id' => FakeEfaktura::ORG_LIVE]);

    expect($invalid->status)->toBe(400)
        ->and(array_column($invalid->data()['error']['details'], 'field'))->toBe(['customer.name', 'items[0].quantity', 'items[0].vat_rate', 'items[0].unit_price'])
        ->and([$taken->status, $taken->data()['error']['code']])->toBe([409, 'CONFLICT'])
        ->and([$unregistered->status, $unregistered->data()['error']['code']])->toBe([409, 'IDENTITY_MISMATCH'])
        ->and($registered->status)->toBe(201)
        ->and($live->status)->toBe(201);
});

it('replays an idempotent create within the TTL, refuses another body, and forgets after the TTL', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z');
    $key = ['Idempotency-Key' => 'afinaefaktura/c/invoice.create/order-813'];

    $first = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody(), $key);
    $replay = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody(), $key);
    $other = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody(['order_number' => 'R-1']), $key);
    $fake->advance(24 * 3600);
    $later = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody(), $key);
    $fake->switch('idempotency_ttl_hours', null);
    $forever = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody(), $key);

    expect($replay->body)->toBe($first->body)
        ->and([$other->status, $other->data()['error']['code']])->toBe([409, 'CONFLICT'])
        ->and($later->data()['data']['id'])->not->toBe($first->data()['data']['id'])
        ->and($forever->data()['data']['id'])->toBe($later->data()['data']['id'])
        ->and($fake->invoices())->toHaveCount(2);
});

it('limits invoice creates to 30 and PDFs to 10 a minute per organisation, and keys by their own window', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z');
    $statuses = [];

    for ($i = 0; $i < 31; $i++) {
        $statuses[] = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody())->status;
    }

    $id = $fake->invoices()[0]['id'];
    $pdfs = array_map(fn () => efakturaFake($fake, 'GET', "invoices/{$id}/pdf")->status, range(1, 11));
    $fake->advance(60);
    $again = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody());
    $fake->keyLimit(FakeEfaktura::KEY_TEST, 1);
    $fake->advance(60);
    efakturaFake($fake, 'GET', 'invoices');
    $keyLimited = efakturaFake($fake, 'GET', 'invoices');

    expect(array_count_values($statuses))->toBe([201 => 30, 429 => 1])
        ->and(array_count_values($pdfs))->toBe([200 => 10, 429 => 1])
        ->and($again->status)->toBe(201)
        ->and([$keyLimited->status, $keyLimited->headers['Retry-After'], $keyLimited->headers['X-RateLimit-Remaining']])->toBe([429, '60', '0']);
});

it('counts monthly calls per organisation and starts again in a new Bratislava month', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-31T22:00:00Z')->monthlyLimit(FakeEfaktura::ORG, 2);

    $statuses = array_map(fn () => efakturaFake($fake, 'GET', 'invoices')->status, range(1, 3));
    $limited = efakturaFake($fake, 'GET', 'invoices');
    $orgList = efakturaFake($fake, 'GET', 'organizations');
    $fake->advance(3600);
    $january = efakturaFake($fake, 'GET', 'invoices');

    expect($statuses)->toBe([200, 200, 429])
        ->and($limited->data()['error']['code'])->toBe('API_LIMIT_EXCEEDED')
        ->and($orgList->status)->toBe(200)
        ->and($january->status)->toBe(200)
        ->and($fake->callsThisMonth())->toBe(1);
});

it('refuses missing scopes with the documented text', function () {
    $fake = FakeEfaktura::seeded();

    $create = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody(), ['X-API-Key' => FakeEfaktura::KEY_TEST_READ_ONLY]);
    $read = efakturaFake($fake, 'GET', 'invoices', null, ['X-API-Key' => FakeEfaktura::KEY_TEST_READ_ONLY]);

    expect([$create->status, $create->data()['error']['message']])->toBe([403, 'API key does not have scope: invoice:create'])
        ->and($read->status)->toBe(200);
});

it('serves bearer tokens: the token names its organisation, expiry and revocation answer WWW-Authenticate', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z')->addToken('fake-oauth-short-0001', [FakeEfaktura::ORG_NEW], 'test', null, 60);
    $bearer = ['X-API-Key' => null, 'X-Organization-Id' => null, 'Authorization' => 'Bearer fake-oauth-short-0001'];

    $ok = efakturaFake($fake, 'GET', 'invoices', null, $bearer);
    $foreign = efakturaFake($fake, 'GET', 'invoices', null, ['X-Organization-Id' => FakeEfaktura::ORG] + $bearer);
    $fake->advance(61);
    $expired = efakturaFake($fake, 'GET', 'invoices', null, $bearer);
    $fake->addToken('fake-oauth-long-0001', [FakeEfaktura::ORG])->revokeToken('fake-oauth-long-0001');
    $revoked = efakturaFake($fake, 'GET', 'invoices', null, ['Authorization' => 'Bearer fake-oauth-long-0001'] + $bearer);

    expect($ok->status)->toBe(200)
        ->and([$foreign->status, $foreign->data()['error']['message']])->toBe([403, 'Token je viazaný na inú organizáciu.'])
        ->and([$expired->status, $expired->headers['WWW-Authenticate']])->toBe([401, 'Bearer error="invalid_token"'])
        ->and($revoked->headers['WWW-Authenticate'])->toContain('connection_revoked')
        ->and($fake->calls()[0]->auth)->toBe('bearer');
});

it('injects faults for matching requests only, a limited number of times', function () {
    $fake = FakeEfaktura::seeded();
    $fake->inject(Fault::serverError(503), 'GET', 'invoices/*/pdf', 2);
    $fake->inject(Fault::paymentRequired());
    $id = efakturaFake($fake, 'POST', 'invoices?dry_run=1', efakturaInvoiceBody())->status;
    $fake->clearFaults();
    $fake->inject(Fault::serverError(503), 'GET', 'invoices/*/pdf', 2);
    $invoice = efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody())->data()['data']['id'];

    $pdf = array_map(fn () => efakturaFake($fake, 'GET', "invoices/{$invoice}/pdf")->status, range(1, 3));
    $fake->inject(Fault::paymentRequired());
    $credit = efakturaFake($fake, 'GET', 'invoices');
    $fake->inject(Fault::forbidden('ORG_READ_ONLY'));
    $readOnly = efakturaFake($fake, 'GET', 'invoices');

    expect($id)->toBe(402)
        ->and($pdf)->toBe([503, 503, 200])
        ->and($credit->data())->toBe(['error' => 'Nedostatok kreditov na odoslanie cez Peppol.', 'code' => 'INSUFFICIENT_CREDIT'])
        ->and($readOnly->data()['error']['code'])->toBe('ORG_READ_ONLY')
        ->and(FakeEfaktura::pathMatches('invoices', '/v1/agent/invoices'))->toBeTrue()
        ->and(FakeEfaktura::pathMatches('invoices/*/pdf', '/v1/agent/invoices/a/b/pdf'))->toBeFalse()
        ->and(FakeEfaktura::pathMatches('**', '/v1/agent/invoices/a/pdf'))->toBeTrue()
        ->and(fn () => Fault::fromArray(['kind' => 'gremlins']))->toThrow(InvalidArgumentException::class);
});

it('journals every request with secrets and e-mails masked, and keeps the writes apart', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z');
    efakturaFake($fake, 'POST', 'invoices', efakturaInvoiceBody(), ['Idempotency-Key' => 'k-1']);
    efakturaFake($fake, 'GET', 'invoices?limit=5');
    $call = $fake->calls('POST', 'invoices')[0];

    expect($fake->calls())->toHaveCount(2)
        ->and($fake->writes())->toHaveCount(1)
        ->and([$call->status, $call->auth, $call->organization, $call->idempotencyKey])->toBe([201, 'api_key', FakeEfaktura::ORG, substr(hash('sha256', 'k-1'), 0, 8)])
        ->and($call->body['customer']['email'])->toBe(FakeEfaktura::MASK)
        ->and($call->at)->toBe('2026-12-08T09:00:00.000+00:00')
        ->and($fake->calls('GET', 'invoices')[0]->query)->toBe(['limit' => '5'])
        ->and(json_encode($fake->toArray()['journal']))->not->toContain(FakeEfaktura::KEY_TEST)
        ->and($fake->clearJournal()->calls())->toBe([]);
});

it('marks an invoice sent and applies the send-day rule from 2027-01-01', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-31T12:00:00Z');
    $invoice = ['issue_date' => '2026-12-15'];

    $before = $fake->sendDayRefusal($invoice, 'test');
    $oldLive = $fake->sendDayRefusal($invoice, 'live');
    $fake->freeze('2027-01-01T08:00:00Z');
    $after = $fake->sendDayRefusal(['issue_date' => '2026-12-31'], 'test');
    $today = $fake->sendDayRefusal(['issue_date' => '2027-01-01'], 'live');
    // 23:30 UTC on 1 January is already 2 January in Bratislava.
    $fake->freeze('2027-01-01T23:30:00Z');
    $lateEvening = $fake->sendDayRefusal(['issue_date' => '2027-01-01'], 'live');

    expect($before)->toBeNull()
        ->and([$oldLive->status, $oldLive->data()['code']])->toBe([422, 'INVOICE_ISSUE_DATE_TOO_OLD'])
        ->and([$after->status, $after->data()['code']])->toBe([422, 'INVOICE_ISSUE_DATE_NOT_SEND_DATE'])
        ->and($today)->toBeNull()
        ->and($lateEvening->data()['code'])->toBe('INVOICE_ISSUE_DATE_NOT_SEND_DATE')
        ->and(fn () => $fake->markSent('no-such-invoice'))->toThrow(InvalidArgumentException::class);
});

it('switches the data envelope and the order_number list filter', function () {
    $fake = FakeEfaktura::seeded()->seedInvoices(2)->seedInvoices(1, FakeEfaktura::ORG, ['order_number' => 'R-900']);

    $unfiltered = efakturaFake($fake, 'GET', 'invoices?order_number=R-900');
    $fake->switch('list_filter_order_number')->switch('data_envelope', false);
    $filtered = efakturaFake($fake, 'GET', 'invoices?order_number=R-900');

    expect($unfiltered->data()['total'])->toBe(3)
        ->and($filtered->data())->toHaveCount(1)
        ->and($filtered->data()[0]['order_number'])->toBe('R-900')
        ->and(fn () => $fake->switch('gremlins'))->toThrow(InvalidArgumentException::class);
});

it('round-trips its state and ships only invented data', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z')->seedInvoices(2);
    $copy = FakeEfaktura::fromArray(json_decode((string) json_encode($fake->toArray(), JSON_PRESERVE_ZERO_FRACTION), true));
    $seed = (string) file_get_contents(FakeEfaktura::fixturePath('seed.json'));
    $sample = json_encode(FakeApi::sampleInvoice());

    expect($copy->toArray())->toBe($fake->toArray())
        ->and($copy->invoices())->toHaveCount(2)
        ->and($seed)->toContain('Invented data')
        ->and(preg_match_all('~"ico": "(\d+)"~', $seed, $m))->toBe(4)
        ->and(array_filter($m[1], static fn ($ico) => !str_starts_with($ico, '99')))->toBe([])
        ->and($sample)->toContain('example.test')
        ->and(FakeApi::sampleInvoice()['made_up_details'])->toBeTrue();
});
