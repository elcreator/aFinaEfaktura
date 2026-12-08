<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFinaEfaktura\Exceptions\AccountBlocked;
use Elcreator\aFinaEfaktura\Exceptions\AuthFailed;
use Elcreator\aFinaEfaktura\Exceptions\ClientError;
use Elcreator\aFinaEfaktura\Exceptions\ConfigurationError;
use Elcreator\aFinaEfaktura\Exceptions\Conflict;
use Elcreator\aFinaEfaktura\Exceptions\ConnectionInactive;
use Elcreator\aFinaEfaktura\Exceptions\CreditExhausted;
use Elcreator\aFinaEfaktura\Exceptions\DownloadTooLarge;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\InDoubt;
use Elcreator\aFinaEfaktura\Exceptions\NotConnected;
use Elcreator\aFinaEfaktura\Exceptions\NotFound;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\PaginationLimit;
use Elcreator\aFinaEfaktura\Exceptions\PolicyRefused;
use Elcreator\aFinaEfaktura\Exceptions\QuotaExhausted;
use Elcreator\aFinaEfaktura\Exceptions\RateLimited;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Exceptions\SendDateRefused;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Exceptions\ValidationFailed;
use Elcreator\aFinaEfaktura\Http\ErrorMap;
use Elcreator\aFinaEfaktura\Http\OutcomeMapper;
use Elcreator\aFinaEfaktura\Support\Lang;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Http\Client\Factory;

/** The error a client gets for one canned efaktura.sk answer. */
function efakturaAnswerError(int $status, array|string $body, array $headers = [], string $method = 'GET'): EfakturaException
{
    $http = new Factory();
    $http->fake(fn () => Factory::response(is_array($body) ? json_encode($body) : $body, $status, $headers + ['Content-Type' => 'application/json']));
    $fake = FakeEfaktura::seeded()->freeze('2026-12-08T09:00:00Z');
    $client = efakturaClient($fake, $http)['client'];

    return efakturaCatch(fn () => $client->send($method, 'invoices', [], $method === 'GET' ? null : ['x' => 1]));
}

/** efaktura.sk's nested error body (A.25). */
function efakturaErrorBody(string $code, string $message = 'x', array $details = []): array
{
    return ['error' => ['code' => $code, 'message' => $message, 'request_id' => '11111111-2222-4333-8444-555555555555'] + ($details !== [] ? ['details' => $details] : [])];
}

it('maps every row of the card table to its error class and kernel outcome', function (int $status, array|string $body, string $class, string $code, string $kind, ?string $wait) {
    $error = efakturaAnswerError($status, $body, $status === 429 ? ['Retry-After' => '17'] : []);
    $outcome = (new OutcomeMapper())->map($error);

    expect($error)->toBeInstanceOf($class)
        ->and($error->errorCode)->toBe($code)
        ->and($error->httpStatus)->toBe($status)
        ->and($outcome->kind)->toBe($kind)
        ->and($outcome->waits)->toBe($wait !== null)
        ->and($outcome->error)->toStartWith($code . ': ');

    if ($wait !== null) {
        expect($outcome->code)->toBe($wait);
    }

    if ($kind === DeliveryOutcome::PERMANENT) {
        expect($outcome->code)->toBe(strtolower($code))
            ->and($outcome->remedy)->toStartWith('aFinaEfaktura::global.remedy_')
            ->and(Lang::has($outcome->remedy))->toBeTrue();
    }
})->with([
    '400 validation' => [400, efakturaErrorBody('VALIDATION_ERROR', 'Neplatné údaje', [['field' => 'items[0].vat_rate', 'message' => 'Povolené sadzby']]), ValidationFailed::class, 'VALIDATION_ITEMS_0_VAT_RATE', DeliveryOutcome::PERMANENT, null],
    '400 bad request' => [400, efakturaErrorBody('BAD_REQUEST'), ValidationFailed::class, 'VALIDATION', DeliveryOutcome::PERMANENT, null],
    '401' => [401, efakturaErrorBody('UNAUTHORIZED', 'Neplatný API kľúč.'), AuthFailed::class, 'ACCESS_REFUSED', DeliveryOutcome::RETRY, DeliveryOutcome::INACTIVE],
    '403 scope' => [403, efakturaErrorBody('FORBIDDEN', 'API key does not have scope: invoice:create'), PolicyRefused::class, 'SCOPE_MISSING', DeliveryOutcome::PERMANENT, null],
    '403 organisation (any other text)' => [403, efakturaErrorBody('FORBIDDEN', 'X-Organization-Id header is required for this endpoint'), PolicyRefused::class, 'FORBIDDEN', DeliveryOutcome::PERMANENT, null],
    '403 token of another organisation' => [403, efakturaErrorBody('FORBIDDEN', 'Token je viazaný na inú organizáciu.'), PolicyRefused::class, 'FORBIDDEN', DeliveryOutcome::PERMANENT, null],
    '403 plan feature' => [403, efakturaErrorBody('PLAN_FEATURE_UNAVAILABLE'), PolicyRefused::class, 'PLAN_FEATURE_UNAVAILABLE', DeliveryOutcome::PERMANENT, null],
    '400 prices with VAT refused' => [400, efakturaErrorBody('PRICES_INCLUDE_VAT_UNSUPPORTED'), PolicyRefused::class, 'PRICES_INCLUDE_VAT_UNSUPPORTED', DeliveryOutcome::PERMANENT, null],
    '422 prices with VAT refused' => [422, efakturaErrorBody('PRICES_INCLUDE_VAT_UNSUPPORTED'), PolicyRefused::class, 'PRICES_INCLUDE_VAT_UNSUPPORTED', DeliveryOutcome::PERMANENT, null],
    '403 plan limit' => [403, efakturaErrorBody('PLAN_LIMIT_REACHED'), PolicyRefused::class, 'PLAN_LIMIT_REACHED', DeliveryOutcome::PERMANENT, null],
    '403 module' => [403, efakturaErrorBody('MODULE_ACCESS_DENIED'), PolicyRefused::class, 'MODULE_ACCESS_DENIED', DeliveryOutcome::PERMANENT, null],
    '403 read-only' => [403, efakturaErrorBody('ORG_READ_ONLY'), AccountBlocked::class, 'ORG_READ_ONLY', DeliveryOutcome::RETRY, DeliveryOutcome::INACTIVE],
    '402 credit, flat' => [402, ['error' => 'Nedostatok kreditov', 'code' => 'INSUFFICIENT_CREDIT'], CreditExhausted::class, 'PEPPOL_NO_CREDIT', DeliveryOutcome::RETRY, DeliveryOutcome::INACTIVE],
    '402 credit, flat code only' => [402, ['error' => 'INSUFFICIENT_CREDIT'], CreditExhausted::class, 'PEPPOL_NO_CREDIT', DeliveryOutcome::RETRY, DeliveryOutcome::INACTIVE],
    '402 seat payment' => [402, efakturaErrorBody('SEAT_PAYMENT_FAILED'), AccountBlocked::class, 'ACCOUNT_BLOCKED', DeliveryOutcome::RETRY, DeliveryOutcome::INACTIVE],
    '404' => [404, efakturaErrorBody('NOT_FOUND'), NotFound::class, 'NOT_FOUND', DeliveryOutcome::PERMANENT, null],
    '409 conflict' => [409, efakturaErrorBody('CONFLICT'), Conflict::class, 'CONFLICT', DeliveryOutcome::RETRY, null],
    '409 identity' => [409, efakturaErrorBody('IDENTITY_MISMATCH'), ValidationFailed::class, 'BUYER_IDENTITY_MISMATCH', DeliveryOutcome::PERMANENT, null],
    '413 flat' => [413, ['error' => 'Payload too large'], ClientError::class, 'HTTP_413', DeliveryOutcome::PERMANENT, null],
    '422 not the send day, flat' => [422, ['error' => 'Dátum vyhotovenia faktúry (BT-2) sa nezhoduje', 'code' => 'INVOICE_ISSUE_DATE_NOT_SEND_DATE'], SendDateRefused::class, 'SEND_DAY_MISSED', DeliveryOutcome::PERMANENT, null],
    '422 not the send day, code in the text' => [422, ['error' => 'INVOICE_ISSUE_DATE_NOT_SEND_DATE: Vystavte doklad znova'], SendDateRefused::class, 'SEND_DAY_MISSED', DeliveryOutcome::PERMANENT, null],
    '422 too old' => [422, ['error' => 'INVOICE_ISSUE_DATE_TOO_OLD'], SendDateRefused::class, 'ISSUE_DATE_TOO_OLD', DeliveryOutcome::PERMANENT, null],
    '429 rate' => [429, efakturaErrorBody('RATE_LIMITED'), RateLimited::class, 'RATE_LIMITED', DeliveryOutcome::RETRY, DeliveryOutcome::DEFERRED],
    '429 month' => [429, efakturaErrorBody('API_LIMIT_EXCEEDED'), QuotaExhausted::class, 'QUOTA_EXHAUSTED', DeliveryOutcome::RETRY, DeliveryOutcome::DEFERRED],
    '500 internal' => [500, efakturaErrorBody('INTERNAL_ERROR'), Transient::class, 'TRANSIENT', DeliveryOutcome::RETRY, null],
    '500 database' => [500, efakturaErrorBody('DATABASE_ERROR'), Transient::class, 'TRANSIENT', DeliveryOutcome::RETRY, null],
    '502 without body' => [502, '', Transient::class, 'TRANSIENT', DeliveryOutcome::RETRY, null],
    '405 unknown 4xx' => [405, '<html>', ClientError::class, 'HTTP_405', DeliveryOutcome::PERMANENT, null],
    'Peppol not active' => [422, efakturaErrorBody('BAD_REQUEST', 'Peppol účet nie je aktívny. Najprv zavolajte enroll.'), PolicyRefused::class, 'PEPPOL_INACTIVE', DeliveryOutcome::PERMANENT, null],
    'other Peppol network' => [400, ['error' => 'Organizácia je registrovaná v inej Peppol sieti ako kľúč.'], PolicyRefused::class, 'PEPPOL_NETWORK_MISMATCH', DeliveryOutcome::PERMANENT, null],
]);

it('keeps the fields and messages of a validation error, its code and the request id', function () {
    $error = efakturaAnswerError(400, efakturaErrorBody('VALIDATION_ERROR', 'Neplatné údaje', [
        ['field' => 'customer.name', 'message' => 'Povinné pole.'],
        ['field' => 'items[0].quantity', 'message' => 'Musí byť kladné číslo.'],
    ]), [], 'POST');

    expect($error->fields)->toBe(['customer.name' => ['Povinné pole.'], 'items[0].quantity' => ['Musí byť kladné číslo.']])
        ->and($error->errorCode)->toBe('VALIDATION_CUSTOMER_NAME')
        ->and($error->apiCode)->toBe('VALIDATION_ERROR')
        ->and($error->requestId)->toBe('11111111-2222-4333-8444-555555555555')
        ->and($error->getMessage())->toContain('customer.name: Povinné pole.')
        ->and($error->messageKey())->toBe('aFinaEfaktura::global.error_validation');
});

it('reads the request id from the header when the body has none, and a revoked connection from WWW-Authenticate', function () {
    $plain = efakturaAnswerError(404, '', ['X-Request-Id' => 'req-0001']);
    $revoked = efakturaAnswerError(401, efakturaErrorBody('UNAUTHORIZED', 'invalid_token'), ['WWW-Authenticate' => 'Bearer error="invalid_token", error_description="connection_revoked"']);

    expect($plain->requestId)->toBe('req-0001')
        ->and($revoked->revoked)->toBeTrue()
        ->and($revoked->getMessage())->toContain('revoked');
});

it('waits for Retry-After, else the reset, else a minute', function () {
    $reset = (string) ((new DateTimeImmutable('2026-12-08T09:00:00Z'))->getTimestamp() + 25);

    expect(efakturaAnswerError(429, efakturaErrorBody('RATE_LIMITED'), ['Retry-After' => '17'])->retryAfterSeconds)->toBe(17)
        ->and(efakturaAnswerError(429, efakturaErrorBody('RATE_LIMITED'), ['X-RateLimit-Reset' => $reset])->retryAfterSeconds)->toBe(25)
        ->and(efakturaAnswerError(429, '')->retryAfterSeconds)->toBe(60);
});

it('counts the monthly wait to the 1st of the next month, 00:05 in Bratislava', function (string $now, int $seconds) {
    $map = new ErrorMap(new \Elcreator\aFinaEfaktura\Support\Clock(fn () => new DateTimeImmutable($now)));

    expect($map->secondsToNextMonth())->toBe($seconds);
})->with([
    'mid-month' => ['2026-12-08T09:00:00Z', (23 * 86400) + (14 * 3600) + (5 * 60)],
    'last evening, UTC still December' => ['2026-12-31T22:30:00Z', 35 * 60],
    'already January in Bratislava' => ['2026-12-31T23:30:00Z', (31 * 86400) - (30 * 60) + (5 * 60)],
]);

it('maps the remaining errors: in doubt and transport failures retry, configuration and limits are permanent', function () {
    $mapper = new OutcomeMapper();

    $inDoubt = $mapper->map(new InDoubt('lost'));
    $network = $mapper->map(new Transient(Transient::NETWORK, 'x', null, false));
    $config = $mapper->map(new ConfigurationError(ConfigurationError::KEY_ENVIRONMENT_MISMATCH, 'x'));
    $paging = $mapper->map(new PaginationLimit('x'));
    $large = $mapper->map(new DownloadTooLarge('x'));
    $foreign = $mapper->map(new RuntimeException('boom token=abcdefabcdefabcdefabcdefabcdefabcdef'));
    $conflict = $mapper->map(new Conflict('x'));

    expect([$inDoubt->kind, $inDoubt->waits])->toBe([DeliveryOutcome::RETRY, false])
        ->and($inDoubt->error)->toStartWith('IN_DOUBT: ')
        ->and([$network->kind, $network->waits])->toBe([DeliveryOutcome::RETRY, false])
        ->and([$config->kind, $config->remedy])->toBe([DeliveryOutcome::PERMANENT, 'aFinaEfaktura::global.remedy_key_environment_mismatch'])
        ->and([$paging->kind, $paging->remedy])->toBe([DeliveryOutcome::PERMANENT, 'aFinaEfaktura::global.remedy_pagination_limit'])
        ->and([$large->kind, $large->remedy])->toBe([DeliveryOutcome::PERMANENT, 'aFinaEfaktura::global.remedy_download_too_large'])
        ->and([$conflict->kind, $conflict->retryAfterSeconds])->toBe([DeliveryOutcome::RETRY, OutcomeMapper::CONFLICT_RETRY_SECONDS])
        ->and($foreign->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($foreign->error)->not->toContain('abcdefabcdef');
});

it('treats a transient failure as an outage only when the organisation list fails too', function () {
    $mapper = new OutcomeMapper();
    $outage = new Transient(Transient::SERVER, 'down', 503);

    $alive = $mapper->map($outage, fn () => true);
    $down = $mapper->map($outage, fn () => false);
    $throwing = $mapper->map($outage, fn () => throw new RuntimeException('no network'));
    $notOutage = $mapper->map(new Transient(Transient::INVALID_RESPONSE, 'odd', 200), fn () => false);

    expect([$alive->kind, $alive->waits])->toBe([DeliveryOutcome::RETRY, false])
        ->and([$down->kind, $down->waits, $down->code])->toBe([DeliveryOutcome::RETRY, true, DeliveryOutcome::INACTIVE])
        ->and($down->error)->toStartWith('SERVICE_UNAVAILABLE: ')
        ->and($throwing->code)->toBe(DeliveryOutcome::INACTIVE)
        ->and([$notOutage->kind, $notOutage->waits])->toBe([DeliveryOutcome::RETRY, false]);
});

it('probes with the client: a failing organisation list makes an outage of a failing write', function () {
    $fake = FakeEfaktura::seeded();
    $c = efakturaClient($fake);
    $fake->inject(Fault::serverError(503), 'POST', 'invoices');
    $fake->inject(Fault::serverError(503), 'GET', 'organizations');

    $error = efakturaCatch(fn () => $c['client']->post('invoices', efakturaInvoiceBody()));
    $outcome = (new OutcomeMapper())->map($error, $c['client']->ping(...));

    expect($error)->toBeInstanceOf(Transient::class)
        ->and($outcome->code)->toBe(DeliveryOutcome::INACTIVE)
        ->and($fake->calls('GET', 'organizations'))->toHaveCount(1);
});

it('has an English message for every error code the client raises, and only English', function () {
    $codes = ['ACCESS_REFUSED', 'ACCOUNT_BLOCKED', 'ORG_READ_ONLY', 'PEPPOL_NO_CREDIT', 'NOT_FOUND', 'CONFLICT', 'BUYER_IDENTITY_MISMATCH',
        'SEND_DAY_MISSED', 'ISSUE_DATE_TOO_OLD', 'RATE_LIMITED', 'QUOTA_EXHAUSTED', 'TRANSIENT', 'IN_DOUBT', 'SERVICE_UNAVAILABLE',
        'PAGINATION_LIMIT', 'DOWNLOAD_TOO_LARGE', 'SCOPE_MISSING', 'FORBIDDEN', 'PEPPOL_INACTIVE', 'PEPPOL_NETWORK_MISMATCH', 'POLICY_REFUSED',
        'HTTP_413', ...ErrorMap::PLAN_CODES,
        ConfigurationError::CREDENTIALS, ConfigurationError::ORGANIZATION, ConfigurationError::KEY_ENVIRONMENT_MISMATCH,
        ConfigurationError::BASE_URL, ConfigurationError::APP_NAME, ConfigurationError::AUTH_MODE, ConfigurationError::ENVIRONMENT,
        ConfigurationError::REFRESH_IN_TRANSACTION, ConnectionInactive::CODE, NotConnected::CODE, ErrorMap::PRICES_INCLUDE_VAT_UNSUPPORTED,
        ...array_values((new ReflectionClass(OrderRefused::class))->getConstants()), ...array_values((new ReflectionClass(ReviewRequired::class))->getConstants())];
    $orderCodes = [...array_values((new ReflectionClass(OrderRefused::class))->getConstants()), ...array_values((new ReflectionClass(ReviewRequired::class))->getConstants()), ErrorMap::PRICES_INCLUDE_VAT_UNSUPPORTED];
    $remedies = array_values(array_filter($orderCodes, static fn (string $c) => !Lang::has('remedy_' . strtolower($c))));
    $missing = array_values(array_filter($codes, static fn (string $c) => !Lang::has('error_' . strtolower($c))));

    expect($missing)->toBe([])
        ->and($remedies)->toBe([])
        ->and(Lang::has('error_validation'))->toBeTrue()
        ->and(array_map('basename', glob(efakturaPath('lang') . '/*', GLOB_ONLYDIR)))->toBe(['en'])
        ->and(Lang::get('no_such_key'))->toBe('aFinaEfaktura::global.no_such_key')
        ->and((new ClientError(418, 'x'))->messageKey())->toBe('aFinaEfaktura::global.error_client_error')
        ->and((new CreditExhausted('x'))->messageKey())->toBe('aFinaEfaktura::global.error_peppol_no_credit');
});
