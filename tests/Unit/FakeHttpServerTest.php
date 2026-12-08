<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaEfaktura\Exceptions\InDoubt;
use Elcreator\aFinaEfaktura\Http\Download;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\FakeHttpServer;
use Elcreator\aFinaEfaktura\Testing\FakeResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;

beforeEach(function () {
    $this->stateFile = EFAKTURA_TEST_ROOT . '/fake-efaktura-' . bin2hex(random_bytes(4)) . '.json';
    $this->server = fn () => new FakeHttpServer($this->stateFile);
});

/**
 * The basic scenario through one transport: organisations, one organisation, enroll, create, replay, list, PDF, XML.
 *
 * @param callable(string $method, string $path, array $headers, string $body): FakeResponse $send
 * @return list<array{0: int, 1: string}> status and body of every answer
 */
function efakturaScenario(callable $send): array
{
    $answers = [];
    $call = function (string $method, string $path, array $body = [], array $headers = []) use ($send, &$answers) {
        $response = $send($method, '/v1/agent' . $path, $headers + efakturaFakeHeaders(), $body === [] ? '' : (string) json_encode($body));
        $answers[] = [$response->status, $response->body];

        return $response->data();
    };

    $call('GET', '/organizations');
    $call('GET', '/organizations/' . FakeEfaktura::ORG_NEW);
    $call('POST', '/peppol/enroll', ['verificationTokenHex' => FakeEfaktura::ENROLL_HELD_ELSEWHERE], ['X-Organization-Id' => FakeEfaktura::ORG_NEW]);
    $id = $call('POST', '/invoices', efakturaInvoiceBody(), ['Idempotency-Key' => 'afinaefaktura/c/invoice.create/order-813'])['data']['id'];
    $call('POST', '/invoices', efakturaInvoiceBody(), ['Idempotency-Key' => 'afinaefaktura/c/invoice.create/order-813']);
    $call('GET', '/invoices?limit=10');
    $call('GET', "/invoices/{$id}/pdf");
    $call('GET', "/invoices/{$id}/xml");
    $call('GET', '/invoices/no-such-id');

    return $answers;
}

it('answers the basic scenario the same in-process and over its HTTP mode', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z');
    ($this->server)()->respond('POST', '/__fake/clock', [], json_encode(['freeze' => '2026-12-08T09:00:00Z']));

    $inProcess = efakturaScenario(fn ($m, $p, $h, $b) => $fake->handle($m, 'https://api.efaktura.sk' . $p, $h, $b));
    $overHttp = efakturaScenario(fn ($m, $p, $h, $b) => ($this->server)()->respond($m, $p, $h, $b, 'fake-efaktura.test:8099'));

    expect(array_column($inProcess, 0))->toBe([200, 200, 201, 201, 201, 200, 200, 200, 404])
        ->and($overHttp)->toBe($inProcess);
});

it('keeps state in its file, drives faults, clock, limits, switches and the journal through /__fake, and does not journal them', function () {
    $server = ($this->server)();
    $json = fn (FakeResponse $response) => json_decode($response->body, true);
    $clock = $json($server->respond('POST', '/__fake/clock', [], json_encode(['freeze' => '2026-12-08T10:00:00Z', 'advance' => 30])));

    $server->respond('POST', '/__fake/faults', [], json_encode(['kind' => 'server_error', 'status' => 503, 'method' => 'GET', 'path' => 'invoices']));
    $server->respond('POST', '/__fake/limits', [], json_encode(['key' => FakeEfaktura::KEY_TEST, 'per_minute' => 50, 'organization' => FakeEfaktura::ORG, 'monthly' => 1000]));
    $server->respond('POST', '/__fake/switches', [], json_encode(['list_filter_order_number' => true, 'idempotency_ttl_hours' => 48, 'organization_fields' => 'basic']));
    $down = ($this->server)()->respond('GET', '/v1/agent/invoices', efakturaFakeHeaders(), '');
    $up = ($this->server)()->respond('GET', '/v1/agent/invoices', efakturaFakeHeaders(), '');
    $created = $json(($this->server)()->respond('POST', '/v1/agent/invoices', efakturaFakeHeaders(), (string) json_encode(efakturaInvoiceBody())))['data'];
    $server->respond('POST', '/__fake/mark-sent', [], json_encode(['invoice' => $created['id']]));
    $records = $json($server->respond('GET', '/__fake/records?organization=' . FakeEfaktura::ORG, [], ''))['records'];
    $journal = $json($server->respond('GET', '/__fake/journal', [], ''))['calls'];
    $state = json_decode((string) file_get_contents($this->stateFile), true);

    expect($clock['now'])->toBe('2026-12-08T10:00:30+00:00')
        ->and([$down->status, $up->status])->toBe([503, 200])
        ->and($up->headers['X-RateLimit-Limit'])->toBe('50')
        ->and($state['switches']['list_filter_order_number'])->toBeTrue()
        ->and($state['switches']['idempotency_ttl_hours'])->toBe(48)
        ->and($state['switches']['organization_fields'])->toBe('basic')
        ->and($state['organizations'][FakeEfaktura::ORG]['monthly_limit'])->toBe(1000)
        ->and(array_column($records, 'peppol_status'))->toBe(['SENT'])
        ->and(array_column($journal, 'path'))->toBe(['/v1/agent/invoices', '/v1/agent/invoices', '/v1/agent/invoices']);

    $server->respond('DELETE', '/__fake/journal', [], '');
    $server->respond('POST', '/__fake/faults', [], json_encode(['kind' => 'rate_limited', 'times' => 5]));
    $server->respond('DELETE', '/__fake/faults', [], '');

    expect($json($server->respond('GET', '/__fake/journal', [], ''))['calls'])->toBe([])
        ->and($server->respond('GET', '/v1/agent/invoices', efakturaFakeHeaders(), '')->status)->toBe(200)
        ->and($server->respond('POST', '/__fake/faults', [], json_encode(['kind' => 'gremlins']))->status)->toBe(400)
        ->and($server->respond('POST', '/__fake/switches', [], json_encode(['gremlins' => true]))->status)->toBe(400)
        ->and($server->respond('POST', '/__fake/mark-sent', [], json_encode(['invoice' => 'nope']))->status)->toBe(400)
        ->and($server->respond('GET', '/__fake/nothing', [], '')->status)->toBe(404)
        ->and($server->respond('POST', '/__fake/reset', [], '')->status)->toBe(200)
        ->and(json_decode((string) file_get_contents($this->stateFile), true)['organizations'][FakeEfaktura::ORG]['invoices'])->toBe([])
        ->and($json($server->respond('GET', '/__fake/health', [], '')))->toBe(['ok' => true]);
});

it('answers 500 instead of success when it cannot save its state', function () {
    // A directory where the state file should be: the write fails.
    $unwritable = (new FakeHttpServer(efakturaTempDir('state-dir')))->respond('POST', '/__fake/reset', [], '');

    // Bytes that are not UTF-8 in the journaled query: the state cannot be encoded.
    $server = ($this->server)();
    $server->respond('POST', '/__fake/reset', [], '');
    $saved = (string) file_get_contents($this->stateFile);
    $unencodable = $server->respond('GET', '/v1/agent/organizations?q=%FF', efakturaFakeHeaders(), '');

    expect($unwritable->status)->toBe(500)
        ->and($unwritable->data()['error']['code'])->toBe('INTERNAL_ERROR')
        ->and($unencodable->status)->toBe(500)
        ->and((string) file_get_contents($this->stateFile))->toBe($saved);
});

it('serves the client over real HTTP from php -S, including a write whose answer is lost', function () {
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $base = "http://127.0.0.1:{$port}";
    $log = EFAKTURA_TEST_ROOT . "/fake-efaktura-{$port}.log";

    $process = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", efakturaPath('src/Testing/fake-efaktura-router.php')],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes,
        null,
        getenv() + ['EFAKTURA_FAKE_STATE' => $this->stateFile],
    );

    try {
        $http = new Factory();
        $ready = false;

        for ($i = 0; $i < 100 && !$ready; $i++) {
            try {
                $ready = $http->timeout(1)->get("{$base}/__fake/health")->json('ok') === true;
            } catch (ConnectionException) {
                usleep(100_000);
            }
        }

        expect($ready)->toBeTrue();

        $config = efakturaClientConfig([], ['http' => ['base_url' => $base, 'timeout' => 1, 'connect_timeout' => 1]]);
        $client = new EfakturaClient($config, $http, null, null, new Clock(), efakturaSleeper());

        $orgs = $client->get('/v1/agent/organizations')->data;
        $invoice = $client->post('invoices', efakturaInvoiceBody(), [], 'afinaefaktura/c/invoice.create/order-813')->data;
        $listed = $client->paginate('invoices');
        $xml = $client->download("invoices/{$invoice['id']}/xml", 'application/xml');

        $http->post("{$base}/__fake/faults", ['kind' => 'timeout_after_write', 'delay' => 2.5, 'method' => 'POST', 'path' => 'invoices']);
        $lost = efakturaCatch(fn () => $client->post('invoices', efakturaInvoiceBody(['order_number' => 'R-lost']), [], 'afinaefaktura/c/invoice.create/order-lost'));
        $records = $http->get("{$base}/__fake/records")->json('records');

        expect(array_column($orgs, 'id'))->toBe([FakeEfaktura::ORG, FakeEfaktura::ORG_NEW])
            ->and($invoice['number_prefix'])->toBe('FA')
            ->and(array_column($listed, 'id'))->toBe([$invoice['id']])
            ->and($client->lastRateLimit()?->limit)->toBe(100)
            ->and($xml->ublSource)->toBe(Download::PREVIEW)
            ->and($lost)->toBeInstanceOf(InDoubt::class)
            ->and(array_column($records, 'order_number'))->toBe(['R-813', 'R-lost']);
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

it('serves the OAuth endpoints over HTTP: registration, and an authorize that redirects back at once', function () {
    $server = ($this->server)();
    $client = json_decode($server->respond('POST', '/api/auth/oauth2/register', ['Content-Type' => 'application/json'], json_encode([
        'client_name' => 'Demo', 'redirect_uris' => ['https://shop.127.0.0.1.nip.io/cb'], 'resources' => ['https://api.efaktura.sk/v1/agent'],
    ]))->body, true);
    $authorize = $server->respond('GET', '/api/auth/oauth2/authorize?' . http_build_query([
        'response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => 'https://shop.127.0.0.1.nip.io/cb', 'state' => 'st-1',
        'code_challenge' => str_repeat('A', 43), 'code_challenge_method' => 'S256', 'resource' => 'https://api.efaktura.sk/v1/agent',
    ]), [], '');
    parse_str((string) parse_url($authorize->headers['Location'], PHP_URL_QUERY), $back);
    $unknown = $server->respond('GET', '/api/auth/oauth2/authorize?client_id=nobody&redirect_uri=https%3A%2F%2Fevil.example.test', [], '');

    expect($authorize->status)->toBe(302)
        ->and($authorize->headers['Location'])->toStartWith('https://shop.127.0.0.1.nip.io/cb?')
        ->and($back)->toHaveKeys(['code', 'state'])
        ->and($back['state'])->toBe('st-1')
        ->and($unknown->status)->toBe(400)
        ->and($unknown->headers)->not->toHaveKey('Location');
});

it('takes the EF03 switches over HTTP and keeps their defaults for a state file written before them', function () {
    $server = ($this->server)();
    $server->respond('POST', '/__fake/reset', [], '');
    $state = json_decode((string) file_get_contents($this->stateFile), true);
    $state['switches'] = array_diff_key($state['switches'], array_flip(['customer_address_strict', 'item_description_max', 'payment_method_values']));
    file_put_contents($this->stateFile, json_encode($state));
    $body = efakturaInvoiceBody(['payment_method' => 'cash']);
    $body['items'][0]['description'] = str_repeat('a', 50);

    $before = ($this->server)()->respond('POST', '/v1/agent/invoices', efakturaFakeHeaders(), (string) json_encode($body));
    $server->respond('POST', '/__fake/switches', [], json_encode(['payment_method_values' => 'bank_transfer,card', 'item_description_max' => 40, 'customer_address_strict' => false]));
    $after = ($this->server)()->respond('POST', '/v1/agent/invoices', efakturaFakeHeaders(), (string) json_encode($body));
    $fields = array_column(json_decode($after->body, true)['error']['details'], 'field');

    expect($before->status)->toBe(201)
        ->and($after->status)->toBe(400)
        ->and($fields)->toBe(['items[0].description', 'payment_method'])
        ->and(json_decode((string) file_get_contents($this->stateFile), true)['switches']['item_description_max'])->toBe(40);
});

it('serves webhooks over HTTP: create, signed deliveries, tick, deliver and report controls, and refuses an unknown invoice', function () {
    $server = ($this->server)();
    $json = static fn (FakeResponse $r) => json_decode($r->body, true);
    $headers = efakturaFakeHeaders();
    $server->respond('POST', '/__fake/clock', [], json_encode(['freeze' => '2026-12-08T10:00:00Z']));
    $hook = $json($server->respond('POST', '/v1/agent/webhooks', $headers, json_encode(['url' => 'https://shop.example.test/afina/webhooks/x', 'events' => ['*'], 'test' => true])));
    $invoice = $json($server->respond('POST', '/v1/agent/invoices', $headers, json_encode(efakturaInvoiceBody())));
    $id = $invoice['data']['id'] ?? $invoice['id'];

    $server->respond('POST', '/__fake/mark-sent', [], json_encode(['invoice' => $id]));
    $deliver = $server->respond('POST', '/__fake/deliver', [], json_encode(['invoice' => $id]));
    $report = $server->respond('POST', '/__fake/report', [], json_encode(['invoice' => $id, 'status' => 'rejected']));
    $tick = $server->respond('POST', '/__fake/tick', [], '{}');
    $unknown = $server->respond('POST', '/__fake/deliver', [], json_encode(['invoice' => 'nope']));
    $deliveries = $json($server->respond('GET', '/__fake/deliveries', [], ''))['deliveries'];

    expect($hook['data']['secret'])->toStartWith('whsec_')
        ->and([$deliver->status, $report->status, $tick->status])->toBe([200, 200, 200])
        ->and($unknown->status)->toBe(400)
        ->and(array_column($deliveries, 'event'))->toBe(['peppol.document.delivered', 'peppol.document.fs_report_rejected'])
        ->and($deliveries[0]['headers']['X-Webhook-Signature'])->toStartWith('t=');
});
