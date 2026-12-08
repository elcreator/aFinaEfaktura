<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\ErrorCode;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\ValidationFailed;
use Elcreator\aFinaEfaktura\Http\ClientConfig;
use Elcreator\aFinaEfaktura\Http\OutcomeMapper;
use Elcreator\aFinaEfaktura\Http\Redactor;
use Elcreator\aFinaEfaktura\Http\StaticTokenProvider;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Http\Client\Factory;

const EFAKTURA_REDACT_TOKEN = 'fake-oauth-token-value-for-redaction-tests';
const EFAKTURA_REDACT_SECRET = 'whsec-value-for-redaction-tests-only';
const EFAKTURA_REDACT_SIGNATURE = 't=1796700000,v1=5257a869e7ecebeda32affa62cdca3fa51cad7e77a0e56ff536d0ce8e108d8bd';

it('keeps the API key, the token, the webhook secret, the signature and e-mails out of logs, errors, outcomes and the fake journal', function () {
    $fake = FakeEfaktura::seeded()->addToken(EFAKTURA_REDACT_TOKEN, [FakeEfaktura::ORG]);
    $secrets = ['api_key' => FakeEfaktura::KEY_TEST, 'webhook_secret' => EFAKTURA_REDACT_SECRET];
    $c = efakturaClient($fake, null, efakturaClientConfig([], [], 'test', $secrets));
    $oauth = efakturaClient($fake, null, ClientConfig::fromArray(efakturaPackage(), ['auth_mode' => 'oauth'], 'test', ['webhook_secret' => EFAKTURA_REDACT_SECRET]), new StaticTokenProvider(EFAKTURA_REDACT_TOKEN));

    // The fake knows only its own credentials, so client secrets reach its journal only under secret-named keys.
    $c['client']->post('invoices', efakturaInvoiceBody(['webhook_secret' => EFAKTURA_REDACT_SECRET, 'signature' => EFAKTURA_REDACT_SIGNATURE]));
    $oauth['client']->get('invoices');
    $fake->inject(Fault::error(400, 'VALIDATION_ERROR', 'Key ' . FakeEfaktura::KEY_TEST . ' secret ' . EFAKTURA_REDACT_SECRET . ' buyer jana.example@example.test'));
    $fake->inject(Fault::error(401, 'UNAUTHORIZED', 'Token ' . EFAKTURA_REDACT_TOKEN . ' refused'), '*', '**', 2);
    $errors = [efakturaCatch(fn () => $c['client']->get('invoices')), efakturaCatch(fn () => $oauth['client']->get('invoices'))];
    $outcomes = array_map(fn (Throwable $e) => (new OutcomeMapper())->map($e)->error, $errors);

    $haystack = json_encode([
        'logs' => [$c['logger']->records, $oauth['logger']->records],
        'errors' => array_map(fn (Throwable $e) => [get_class($e), $e->getMessage(), $e instanceof ValidationFailed ? $e->fields : null], $errors),
        'outcomes' => $outcomes,
        'journal' => $fake->toArray()['journal'],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    expect($haystack)->not->toContain(FakeEfaktura::KEY_TEST)
        ->and($haystack)->not->toContain(EFAKTURA_REDACT_TOKEN)
        ->and($haystack)->not->toContain(EFAKTURA_REDACT_SECRET)
        ->and($haystack)->not->toContain('5257a869e7ecebeda32affa62cdca3fa51cad7e77a0e56ff536d0ce8e108d8bd')
        ->and($haystack)->not->toContain('@example.test')
        ->and($haystack)->not->toContain('buyer@')
        ->and(stripos($haystack, 'x-api-key'))->toBeFalse();
});

it('scrubs credential values efaktura.sk echoes back in an error answer', function () {
    $http = new Factory();
    $http->fake(fn () => Factory::response(json_encode(['error' => [
        'code' => 'BAD_REQUEST',
        'message' => 'Key ' . FakeEfaktura::KEY_TEST . ' token ' . EFAKTURA_REDACT_TOKEN . ' (' . base64_encode(EFAKTURA_REDACT_SECRET) . ')',
    ]]), 400, ['Content-Type' => 'application/json']));
    $c = efakturaClient(FakeEfaktura::seeded(), $http, efakturaClientConfig([], [], 'test', ['api_key' => FakeEfaktura::KEY_TEST, 'webhook_secret' => EFAKTURA_REDACT_SECRET]));

    $error = efakturaCatch(fn () => $c['client']->get('invoices'));

    expect($error->getMessage())->toContain('BAD_REQUEST')
        ->and($error->getMessage())->not->toContain(FakeEfaktura::KEY_TEST)
        ->and($error->getMessage())->not->toContain(EFAKTURA_REDACT_TOKEN)
        ->and($error->getMessage())->not->toContain(base64_encode(EFAKTURA_REDACT_SECRET));
});

it('writes delivery reasons the kernel stores unchanged, so their codes stay filterable', function (EfakturaException $error) {
    $reason = (new OutcomeMapper())->map($error, fn () => false)->error;

    expect(SecretMask::redact($reason))->toBe($reason)
        ->and(ErrorCode::of($reason))->toBe(str_starts_with($reason, 'SERVICE_UNAVAILABLE') ? 'SERVICE_UNAVAILABLE' : $error->errorCode)
        ->and(strlen($error->errorCode))->toBeLessThan(32);
})->with([
    'access refused' => [new \Elcreator\aFinaEfaktura\Exceptions\AuthFailed('efaktura.sk refused the credentials (HTTP 401).')],
    'read-only' => [new \Elcreator\aFinaEfaktura\Exceptions\AccountBlocked('ORG_READ_ONLY', 'The efaktura.sk organisation is read-only (HTTP 403).', 403)],
    'credit' => [new \Elcreator\aFinaEfaktura\Exceptions\CreditExhausted('efaktura.sk has no Peppol credit left for the send (HTTP 402).')],
    'long validation field' => [new ValidationFailed(['customer.address.postal_code_with_more_words' => ['is invalid']], 'efaktura.sk refused the data (HTTP 400).')],
    'identity' => [new ValidationFailed([], "The buyer's ids do not match the register (HTTP 409).", 409, [], ValidationFailed::BUYER_IDENTITY_MISMATCH)],
    'scope' => [new \Elcreator\aFinaEfaktura\Exceptions\PolicyRefused('SCOPE_MISSING', 'efaktura.sk refused the request (HTTP 403): FORBIDDEN (API key does not have scope: invoice:create).')],
    'Peppol not active' => [new \Elcreator\aFinaEfaktura\Exceptions\PolicyRefused('PEPPOL_INACTIVE', 'efaktura.sk refused the Peppol send (HTTP 422).', 422)],
    'send day' => [new \Elcreator\aFinaEfaktura\Exceptions\SendDateRefused('SEND_DAY_MISSED', 'efaktura.sk refused the send because of the issue date (HTTP 422).')],
    'rate' => [new \Elcreator\aFinaEfaktura\Exceptions\RateLimited(30, "efaktura.sk's request limit is reached (HTTP 429).")],
    'quota' => [new \Elcreator\aFinaEfaktura\Exceptions\QuotaExhausted(3600, "The organisation's monthly efaktura.sk calls are used up (HTTP 429).")],
    'outage' => [new \Elcreator\aFinaEfaktura\Exceptions\Transient('server', 'efaktura.sk failed (HTTP 503).', 503)],
    'in doubt' => [new \Elcreator\aFinaEfaktura\Exceptions\InDoubt('efaktura.sk did not answer the write in time; it may have been applied (cURL error 28).')],
    'missing key' => [new \Elcreator\aFinaEfaktura\Exceptions\ConfigurationError('CONFIG_KEY_MISSING', 'The connection has no efaktura.sk API key.')],
    'key environment' => [new \Elcreator\aFinaEfaktura\Exceptions\ConfigurationError('KEY_ENVIRONMENT_MISMATCH', 'The key is not an efaktura.sk sandbox key (efk_pk_test_); a live key never works on a test connection.')],
]);

it('masks secret keys in nested structures, URLs, headers and log queries', function () {
    $tree = Redactor::tree([
        'api_key' => 'x1', 'nested' => ['webhook_secret' => 'x2', 'X-Webhook-Signature' => 'x3', 'note' => 'contains ' . EFAKTURA_REDACT_SECRET],
        'name' => 'Jana',
    ], [EFAKTURA_REDACT_SECRET]);

    expect($tree)->toBe([
        'api_key' => Redactor::MASK,
        'nested' => ['webhook_secret' => Redactor::MASK, 'X-Webhook-Signature' => Redactor::MASK, 'note' => 'contains ' . Redactor::MASK],
        'name' => 'Jana',
    ])
        ->and(Redactor::url('https://api.efaktura.sk/v1/agent/x?api_key=abc&limit=2'))->toBe('https://api.efaktura.sk/v1/agent/x?api_key=' . Redactor::MASK . '&limit=2')
        ->and(Redactor::headers(['X-API-Key' => 'k', 'Authorization' => 'Bearer t', 'X-Webhook-Signature' => 's', 'Accept' => 'application/json']))
        ->toBe(['X-API-Key' => Redactor::MASK, 'Authorization' => Redactor::MASK, 'X-Webhook-Signature' => Redactor::MASK, 'Accept' => 'application/json'])
        ->and(Redactor::query(['limit' => 5, 'peppolId' => '9915:2099000001', 'order_number' => 'R-1']))->toBe(['limit' => '5', 'peppolId' => Redactor::MASK, 'order_number' => Redactor::MASK])
        ->and(Redactor::text('mail jana@example.test'))->toBe('mail ' . Redactor::MASK)
        ->and(Redactor::text('short ab', ['ab']))->toBe('short ab');
});
