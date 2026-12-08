<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaEfaktura\Exceptions\ConfigurationError;
use Elcreator\aFinaEfaktura\Exceptions\Conflict;
use Elcreator\aFinaEfaktura\Exceptions\DownloadTooLarge;
use Elcreator\aFinaEfaktura\Exceptions\InDoubt;
use Elcreator\aFinaEfaktura\Exceptions\PaginationLimit;
use Elcreator\aFinaEfaktura\Exceptions\QuotaExhausted;
use Elcreator\aFinaEfaktura\Exceptions\RateLimited;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Http\ClientConfig;
use Elcreator\aFinaEfaktura\Http\Download;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Elcreator\aFinaEfaktura\Http\StaticTokenProvider;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;

/** A factory that records every request and answers `$status` with `$body` and `$headers`. */
function efakturaRecordingHttp(array &$requests, int $status = 200, string $body = '{"data":[]}', array $headers = []): Factory
{
    $http = new Factory();
    $http->fake(function (Request $request) use (&$requests, $status, $body, $headers) {
        $requests[] = $request;

        return Factory::response($body, $status, $headers + ['Content-Type' => 'application/json']);
    });

    return $http;
}

it('sends the API key, the organisation, Accept and the User-Agent with every request', function () {
    $requests = [];
    $client = efakturaClient(FakeEfaktura::seeded(), efakturaRecordingHttp($requests))['client'];

    $client->get('invoices', ['limit' => 1]);
    $client->post('invoices', ['type' => 'invoice']);

    foreach ($requests as $request) {
        expect($request->header('X-API-Key'))->toBe([FakeEfaktura::KEY_TEST])
            ->and($request->header('X-Organization-Id'))->toBe([FakeEfaktura::ORG])
            ->and($request->header('Accept'))->toBe(['application/json'])
            ->and($request->header('User-Agent'))->toBe(['aFinaEfaktura/0.1.0'])
            ->and($request->hasHeader('Authorization'))->toBeFalse();
    }

    expect($requests[0]->url())->toBe('https://api.efaktura.sk/v1/agent/invoices?limit=1')
        ->and($requests[1]->method())->toBe('POST');
});

it('sends a bearer token instead of the key in OAuth mode, with the organisation only when one is set', function () {
    $requests = [];
    $http = efakturaRecordingHttp($requests);
    $tokenOnly = ClientConfig::fromArray(efakturaPackage(), ['auth_mode' => 'oauth'], 'test');
    $other = ClientConfig::fromArray(efakturaPackage(), ['auth_mode' => 'oauth', 'organization_id' => FakeEfaktura::ORG_NEW], 'live');

    (new EfakturaClient($tokenOnly, $http, new StaticTokenProvider('fake-oauth-access-0001')))->get('invoices');
    (new EfakturaClient($other, $http, new StaticTokenProvider('fake-oauth-access-0001')))->get('invoices');

    expect($requests[0]->header('Authorization'))->toBe(['Bearer fake-oauth-access-0001'])
        ->and($requests[0]->hasHeader('X-API-Key'))->toBeFalse()
        ->and($requests[0]->hasHeader('X-Organization-Id'))->toBeFalse()
        ->and($requests[1]->header('X-Organization-Id'))->toBe([FakeEfaktura::ORG_NEW])
        ->and(fn () => new EfakturaClient($tokenOnly, $http))->toThrow(ConfigurationError::class);
});

it('renews a token once on a 401 and stops at a revoked connection', function () {
    $fake = FakeEfaktura::seeded()->addToken('fake-oauth-access-0002', [FakeEfaktura::ORG]);
    $config = ClientConfig::fromArray(efakturaPackage(), ['auth_mode' => 'oauth'], 'test');
    $tokens = new StaticTokenProvider('fake-oauth-expired-0001', 'fake-oauth-access-0002');
    $client = efakturaClient($fake, null, $config, $tokens)['client'];

    $client->get('invoices');

    $fake->revokeToken('fake-oauth-access-0002');
    $error = efakturaCatch(fn () => $client->get('invoices'));

    expect($tokens->invalidations)->toBe(1)
        ->and($error)->toBeInstanceOf(\Elcreator\aFinaEfaktura\Exceptions\AuthFailed::class)
        ->and($error->revoked)->toBeTrue()
        ->and($fake->calls('GET', 'invoices'))->toHaveCount(3);
});

it('sends nothing without an API key, or without an organisation for an organisation call', function () {
    $requests = [];
    $http = efakturaRecordingHttp($requests);
    $noOrg = efakturaClient(FakeEfaktura::seeded(), $http, ClientConfig::fromArray(efakturaPackage(), [], 'test', ['api_key' => FakeEfaktura::KEY_TEST]))['client'];

    $missingKey = efakturaCatch(fn () => ClientConfig::fromArray(efakturaPackage(), ['organization_id' => FakeEfaktura::ORG], 'test', []));
    $blankKey = efakturaCatch(fn () => ClientConfig::fromArray(efakturaPackage(), [], 'test', ['api_key' => '  ']));
    $missingOrg = efakturaCatch(fn () => $noOrg->get('invoices'));
    $noOrg->get('/v1/agent/organizations');

    expect($missingKey)->toBeInstanceOf(ConfigurationError::class)
        ->and($missingKey->errorCode)->toBe(ConfigurationError::CREDENTIALS)
        ->and($blankKey->errorCode)->toBe(ConfigurationError::CREDENTIALS)
        ->and($missingOrg->errorCode)->toBe(ConfigurationError::ORGANIZATION)
        ->and($requests)->toHaveCount(1)
        ->and($requests[0]->url())->toBe('https://api.efaktura.sk/v1/agent/organizations')
        ->and($requests[0]->hasHeader('X-Organization-Id'))->toBeFalse();
});

it('refuses a key of the other environment before the network, in all four combinations', function (string $key, string $environment, bool $fits) {
    $result = efakturaCatch(function () use ($key, $environment) {
        ClientConfig::fromArray(efakturaPackage(), ['organization_id' => FakeEfaktura::ORG], $environment, ['api_key' => $key]);

        throw new RuntimeException('accepted');
    });

    expect($fits ? $result->getMessage() : $result->errorCode)->toBe($fits ? 'accepted' : ConfigurationError::KEY_ENVIRONMENT_MISMATCH)
        ->and($result->getMessage())->not->toContain($key);
})->with([
    'sandbox key on test' => ['efk_pk_test_fake-key-0001', 'test', true],
    'company key on live' => ['efk_live_fake-key-0001', 'live', true],
    'partner live key on live' => ['efk_pk_live_fake-key-0001', 'live', true],
    'sandbox key on live' => ['efk_pk_test_fake-key-0001', 'live', false],
    'company key on test' => ['efk_live_fake-key-0001', 'test', false],
    'partner live key on test' => ['efk_pk_live_fake-key-0001', 'test', false],
    'unknown key on live' => ['plain-key-0001', 'live', false],
]);

it('accepts the fake base URL on test and refuses it on live unless explicitly allowed', function () {
    $fakeUrl = ['http' => ['base_url' => 'http://fake-efaktura.test:8099/']];

    $test = ClientConfig::fromArray(efakturaPackage($fakeUrl), ['organization_id' => FakeEfaktura::ORG], 'test', ['api_key' => FakeEfaktura::KEY_TEST]);
    $refused = efakturaCatch(fn () => ClientConfig::fromArray(efakturaPackage($fakeUrl), ['organization_id' => FakeEfaktura::ORG_LIVE], 'live', ['api_key' => FakeEfaktura::KEY_LIVE]));
    $allowed = ClientConfig::fromArray(efakturaPackage(['http' => ['base_url' => 'http://fake-efaktura.test:8099', 'allow_custom_base_url' => true]]), [], 'live', ['api_key' => FakeEfaktura::KEY_LIVE]);
    $bad = efakturaCatch(fn () => ClientConfig::fromArray(efakturaPackage(['http' => ['base_url' => 'ftp://x']]), [], 'test', ['api_key' => FakeEfaktura::KEY_TEST]));

    expect($test->baseUrl)->toBe('http://fake-efaktura.test:8099')
        ->and($refused->errorCode)->toBe(ConfigurationError::BASE_URL)
        ->and($allowed->baseUrl)->toBe('http://fake-efaktura.test:8099')
        ->and($bad->errorCode)->toBe(ConfigurationError::BASE_URL)
        ->and(efakturaCatch(fn () => ClientConfig::fromArray(efakturaPackage(), [], 'staging', ['api_key' => FakeEfaktura::KEY_TEST]))->errorCode)->toBe(ConfigurationError::ENVIRONMENT)
        ->and(efakturaCatch(fn () => ClientConfig::fromArray(efakturaPackage(), ['auth_mode' => 'basic'], 'test'))->errorCode)->toBe(ConfigurationError::AUTH_MODE)
        ->and(efakturaCatch(fn () => ClientConfig::fromArray(efakturaPackage(), ['organization_id' => 'not valid!'], 'test', ['api_key' => FakeEfaktura::KEY_TEST]))->errorCode)->toBe(ConfigurationError::ORGANIZATION)
        ->and(efakturaCatch(fn () => ClientConfig::fromArray(efakturaPackage(['http' => ['app_name' => 'bad name']]), [], 'test', ['api_key' => FakeEfaktura::KEY_TEST]))->errorCode)->toBe(ConfigurationError::APP_NAME);
});

it('sends the Idempotency-Key as given and logs only its hash', function () {
    $fake = FakeEfaktura::seeded();
    $c = efakturaClient($fake);
    $key = 'afinaefaktura/conn-1/invoice.create/order-813';

    $first = $c['client']->post('invoices', efakturaInvoiceBody(), [], $key);
    $again = $c['client']->post('invoices', efakturaInvoiceBody(), [], $key);
    $conflict = efakturaCatch(fn () => $c['client']->post('invoices', efakturaInvoiceBody(['order_number' => 'R-999']), [], $key));

    expect($first->status)->toBe(201)
        ->and($again->data['id'])->toBe($first->data['id'])
        ->and($again->data['number'])->toBe($first->data['number'])
        ->and($fake->invoices())->toHaveCount(1)
        ->and($conflict)->toBeInstanceOf(Conflict::class)
        ->and($fake->calls('POST', 'invoices')[0]->idempotencyKey)->toBe(substr(hash('sha256', $key), 0, 8))
        ->and(json_encode($c['logger']->records))->not->toContain($key)
        ->and($c['logger']->records[0]['context']['idempotency_key'])->toBe(substr(hash('sha256', $key), 0, 8));
});

it('unwraps the data envelope softly and keeps X-Request-Id', function () {
    $fake = FakeEfaktura::seeded();
    $c = efakturaClient($fake);
    $created = $c['client']->post('invoices', efakturaInvoiceBody());

    $fake->switch('data_envelope', false);
    $bare = $c['client']->get('invoices/' . $created->data['id']);
    $org = $c['client']->get('/v1/agent/organizations/' . FakeEfaktura::ORG);

    expect($created->data['status'])->toBe('issued')
        ->and($created->requestId)->toMatch('~^00000000-0000-4000-a000-\d{12}$~')
        ->and($bare->data['id'])->toBe($created->data['id'])
        ->and($org->data['peppol_status']['status'])->toBe('enrolled')
        ->and($org->meta)->toBe([])
        ->and($c['logger']->records[0]['context']['request_id'])->toBe($created->requestId);
});

it('waits for the reset when few requests are left and the reset is near', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z')->keyLimit(FakeEfaktura::KEY_TEST, 5);
    $c = efakturaClient($fake);

    for ($i = 0; $i < 2; $i++) {
        $c['client']->get('invoices');
    }

    $fake->advance(52);
    $c['client']->get('invoices');

    expect($c['sleeper']->slept)->toBe([8])
        ->and($c['client']->lastRateLimit()->remaining)->toBe(4);
});

it('defers instead of sleeping when the reset is far away', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z')->keyLimit(FakeEfaktura::KEY_TEST, 5);
    $c = efakturaClient($fake);

    for ($i = 0; $i < 2; $i++) {
        $c['client']->get('invoices');
    }

    $error = efakturaCatch(fn () => $c['client']->get('invoices'));

    expect($error)->toBeInstanceOf(RateLimited::class)
        ->and($error->retryAfterSeconds)->toBe(60)
        ->and($c['sleeper']->slept)->toBe([])
        ->and($fake->calls())->toHaveCount(2);
});

it('reads Retry-After of a 429 and maps API_LIMIT_EXCEEDED to the next Bratislava month', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-31T22:30:00Z');
    $c = efakturaClient($fake);
    $fake->inject(Fault::rateLimited(17));
    $limited = efakturaCatch(fn () => $c['client']->get('invoices'));
    $fake->monthlyLimit(FakeEfaktura::ORG, 1);
    $c['client']->get('invoices');
    $quota = efakturaCatch(fn () => $c['client']->get('invoices'));

    // 22:30 UTC on 31 December is 23:30 in Bratislava: 35 minutes to 1 January 00:05.
    expect($limited)->toBeInstanceOf(RateLimited::class)
        ->and($limited->retryAfterSeconds)->toBe(17)
        ->and($quota)->toBeInstanceOf(QuotaExhausted::class)
        ->and($quota->retryAfterSeconds)->toBe(35 * 60);
});

it('treats a write whose answer was lost as in doubt and never sends it again', function () {
    $fake = FakeEfaktura::seeded();
    $c = efakturaClient($fake);
    $fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');

    $error = efakturaCatch(fn () => $c['client']->post('invoices', efakturaInvoiceBody(), [], 'afinaefaktura/c/invoice.create/order-1'));
    $again = $c['client']->post('invoices', efakturaInvoiceBody(), [], 'afinaefaktura/c/invoice.create/order-1');

    expect($error)->toBeInstanceOf(InDoubt::class)
        ->and($fake->calls('POST', 'invoices'))->toHaveCount(2)
        ->and($fake->writes('invoices'))->toHaveCount(2)
        ->and($fake->invoices())->toHaveCount(1)
        ->and($again->data['id'])->toBe($fake->invoices()[0]['id']);
});

it('reports a connect timeout as not sent and a read timeout on a GET as transient', function () {
    $fake = FakeEfaktura::seeded();
    $c = efakturaClient($fake);
    $fake->inject(Fault::timeout(), 'POST', 'invoices');
    $fake->inject(Fault::timeoutAfterWrite(), 'GET', 'invoices');

    $notSent = efakturaCatch(fn () => $c['client']->post('invoices', efakturaInvoiceBody()));
    $read = efakturaCatch(fn () => $c['client']->get('invoices'));

    expect($notSent)->toBeInstanceOf(Transient::class)
        ->and($notSent->sent)->toBeFalse()
        ->and($read)->toBeInstanceOf(Transient::class)
        ->and($read->kind)->toBe(Transient::TIMEOUT)
        ->and($fake->invoices())->toBe([]);
});

it('downloads the PDF and the XML with the UBL source, preview before the send and archive after', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z');
    $c = efakturaClient($fake);
    $id = $c['client']->post('invoices', efakturaInvoiceBody())->data['id'];

    $pdf = $c['client']->download("invoices/{$id}/pdf", 'application/pdf');
    $preview = $c['client']->download("invoices/{$id}/xml", 'application/xml');
    $fake->markSent($id);
    $archive = $c['client']->download("invoices/{$id}/xml", 'application/xml');
    $fake->inject(Fault::previewUbl(), 'GET', 'invoices/*/xml');
    $stillPreview = $c['client']->download("invoices/{$id}/xml", 'application/xml');

    expect($pdf->contentType)->toBe('application/pdf')
        ->and($pdf->bytes)->toStartWith('%PDF-')
        ->and($pdf->filename)->toBe('FA20260001.pdf')
        ->and($pdf->ublSource)->toBeNull()
        ->and($preview->ublSource)->toBe(Download::PREVIEW)
        ->and($preview->isArchive())->toBeFalse()
        ->and($archive->ublSource)->toBe(Download::ARCHIVE)
        ->and($archive->bytes)->toContain('<cbc:ID>FA20260001</cbc:ID>')
        ->and($archive->bytes)->toContain('<cbc:PayableAmount currencyID="EUR">123.00</cbc:PayableAmount>')
        ->and($archive->sha256())->toBe(hash('sha256', $archive->bytes))
        ->and($stillPreview->ublSource)->toBe(Download::PREVIEW);
});

it('refuses a file larger than the kernel stores, by its length or as it streams', function () {
    $fake = FakeEfaktura::seeded();
    $id = efakturaClient($fake)['client']->post('invoices', efakturaInvoiceBody())->data['id'];
    $small = efakturaClient($fake, null, efakturaClientConfig([], [], 'test', null, 16))['client'];
    $requests = [];
    $streamed = efakturaClient($fake, efakturaRecordingHttp($requests, 200, str_repeat('x', 64), ['Content-Type' => 'application/pdf']), efakturaClientConfig([], [], 'test', null, 16))['client'];
    $declared = new Factory();
    $declared->fake(fn () => Factory::response('%PDF', 200, ['Content-Type' => 'application/pdf', 'Content-Length' => '999999999']));

    expect(efakturaCatch(fn () => $small->download("invoices/{$id}/pdf")))->toBeInstanceOf(DownloadTooLarge::class)
        ->and(efakturaCatch(fn () => $streamed->download('invoices/x/pdf')))->toBeInstanceOf(DownloadTooLarge::class)
        ->and(efakturaCatch(fn () => efakturaClient($fake, $declared)['client']->download('invoices/x/pdf')))->toBeInstanceOf(DownloadTooLarge::class)
        ->and(Download::filename('attachment; filename="../../etc/FA 1.xml"'))->toBe('FA_1.xml')
        ->and(Download::filename("attachment; filename*=UTF-8''FA%C3%A1.pdf"))->toBe('FAá.pdf')
        ->and(Download::filename(null))->toBeNull();
});

it('pages with limit and offset until a short page', function (int $records, int $requests) {
    $fake = FakeEfaktura::seeded()->seedInvoices($records);
    $c = efakturaClient($fake);

    $rows = $c['client']->paginate('invoices');
    $offsets = array_map(static fn ($call) => $call->query['offset'] ?? null, $fake->calls('GET', 'invoices'));

    expect($rows)->toHaveCount($records)
        ->and($fake->calls('GET', 'invoices'))->toHaveCount($requests)
        ->and($offsets)->toBe(array_map('strval', array_map(static fn (int $p) => $p * 100, range(0, $requests - 1))))
        ->and(count(array_unique(array_column($rows, 'id'))))->toBe($records);
})->with([
    'none' => [0, 1],
    'one' => [1, 1],
    'exactly a page' => [100, 2],
    'a page and one' => [101, 2],
    'two and a half pages' => [250, 3],
]);

it('stops paging at http.max_pages', function () {
    $fake = FakeEfaktura::seeded()->seedInvoices(30);
    $c = efakturaClient($fake, null, efakturaClientConfig([], ['http' => ['max_pages' => 2]]));

    expect(efakturaCatch(fn () => $c['client']->paginate('invoices', [], 10)))->toBeInstanceOf(PaginationLimit::class)
        ->and($fake->calls())->toHaveCount(2);
});

it('logs one line per request with the method, path, safe query, status, window and request id only', function () {
    $fake = FakeEfaktura::seeded();
    $c = efakturaClient($fake);
    $c['client']->get('invoices', ['limit' => 5, 'order_number' => 'R-813', 'type' => 'invoice']);
    $fake->inject(Fault::serverError(503));
    efakturaCatch(fn () => $c['client']->get('invoices'));

    [$ok, $failed] = $c['logger']->records;

    expect($ok['level'])->toBe('info')
        ->and($ok['message'])->toBe('afinaefaktura.http')
        ->and(array_keys($ok['context']))->toBe(['method', 'path', 'query', 'status', 'duration_ms', 'rate_remaining', 'rate_reset', 'request_id'])
        ->and($ok['context']['path'])->toBe('/v1/agent/invoices')
        ->and($ok['context']['query'])->toBe(['limit' => '5', 'order_number' => '********', 'type' => 'invoice'])
        ->and($failed['level'])->toBe('warning')
        ->and($failed['context']['status'])->toBe(503)
        ->and($failed['context']['request_id'])->toMatch('~^00000000-~');
});

it('pings with the organisation list: down only when efaktura.sk fails or cannot be reached', function () {
    $fake = FakeEfaktura::seeded();
    $c = efakturaClient($fake);

    $up = $c['client']->ping();
    $fake->inject(Fault::unauthorized());
    $refused = $c['client']->ping();
    $fake->inject(Fault::serverError(502));
    $down = $c['client']->ping();

    expect([$up, $refused, $down])->toBe([true, true, false])
        ->and($fake->calls('GET', 'organizations'))->toHaveCount(3);
});

it('builds paths below /v1/agent and keeps absolute ones', function () {
    expect(EfakturaClient::fullPath('invoices/abc/pdf'))->toBe('/v1/agent/invoices/abc/pdf')
        ->and(EfakturaClient::fullPath('/v1/agent/organizations'))->toBe('/v1/agent/organizations')
        ->and(EfakturaClient::fullPath('invoices?x=1'))->toBe('/v1/agent/invoices');
});

it('records an exhausted window: X-RateLimit-Remaining 0 makes the next request wait for the reset', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z');
    $reset = (string) ($fake->now()->getTimestamp() + 5);
    $requests = [];
    $c = efakturaClient($fake, efakturaRecordingHttp($requests, 200, '{"data":[]}', ['X-RateLimit-Limit' => '100', 'X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => $reset]));

    $c['client']->get('invoices');
    $c['client']->get('invoices');

    expect($c['client']->lastRateLimit()?->remaining)->toBe(0)
        ->and($c['sleeper']->slept)->toBe([5]);
});

it('runs the window gate and the request guard again before the retry with a renewed token', function () {
    $fake = FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z');
    $reset = (string) ($fake->now()->getTimestamp() + 4);
    $http = new Factory();
    $answers = [
        Factory::response('{"error":{"code":"UNAUTHORIZED","message":"invalid_token"}}', 401, ['Content-Type' => 'application/json', 'WWW-Authenticate' => 'Bearer error="invalid_token"', 'X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => $reset]),
        Factory::response('{"data":[]}', 200, ['Content-Type' => 'application/json']),
    ];
    $http->fake(function () use (&$answers) {
        return array_shift($answers);
    });
    $guard = new class () implements \Elcreator\aFinaEfaktura\Http\RequestGuard {
        public array $before = [];

        public function before(string $method, string $path): void
        {
            $this->before[] = $method . ' ' . $path;
        }

        public function answered(string $path, int $status): void
        {
        }

        public function failed(string $path, \Elcreator\aFinaEfaktura\Exceptions\EfakturaException $error): void
        {
        }
    };
    $sleeper = efakturaSleeper($fake);
    $tokens = new StaticTokenProvider('fake-oauth-expired-0001', 'fake-oauth-access-0002');
    $config = ClientConfig::fromArray(efakturaPackage(), ['auth_mode' => 'oauth'], 'test');
    $client = new EfakturaClient($config, $http, $tokens, null, new \Elcreator\aFinaEfaktura\Support\Clock(fn () => $fake->now()), $sleeper, $guard);

    $client->get('invoices');

    expect($tokens->invalidations)->toBe(1)
        ->and($guard->before)->toBe(['GET /v1/agent/invoices', 'GET /v1/agent/invoices'])
        ->and($sleeper->slept)->toBe([4]);
});

it('keeps a streamed 401 body for the error, so connection_revoked in the body is not lost', function () {
    $http = new Factory();
    $http->fake(fn () => \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(401, ['Content-Type' => 'application/json'],
        new \GuzzleHttp\Psr7\NoSeekStream(\GuzzleHttp\Psr7\Utils::streamFor('{"error":{"code":"UNAUTHORIZED","message":"connection_revoked"}}')))));
    $tokens = new StaticTokenProvider('fake-oauth-access-0001');
    $config = ClientConfig::fromArray(efakturaPackage(), ['auth_mode' => 'oauth'], 'test');
    $client = new EfakturaClient($config, $http, $tokens);

    $error = efakturaCatch(fn () => $client->download('invoices/x/pdf', 'application/pdf'));

    expect($error)->toBeInstanceOf(\Elcreator\aFinaEfaktura\Exceptions\AuthFailed::class)
        ->and($error->revoked)->toBeTrue()
        ->and($error->apiCode)->toBe('UNAUTHORIZED')
        ->and($tokens->invalidations)->toBe(0);
});
