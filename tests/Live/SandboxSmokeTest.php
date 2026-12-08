<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Opt-in, read-only smoke test against the real efaktura.sk sandbox. Not in the default suite:
 *
 *     EFAKTURA_SANDBOX_KEY=<your own efk_pk_test_ key> pest --testsuite live
 *
 * Only safe reads (the organisation list and two refused requests); it never creates, enrols or sends. Skipped
 * without the variable, and when the sandbox cannot be reached or fails (the sandbox has no SLA). Mind the sandbox
 * terms in CONTRIBUTING.md: your own key, no real data, fair use.
 */

use Elcreator\aFinaEfaktura\Exceptions\AuthFailed;
use Elcreator\aFinaEfaktura\Exceptions\ConfigurationError;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Http\ClientConfig;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Illuminate\Http\Client\Factory;

beforeEach(function () {
    $this->key = (string) getenv('EFAKTURA_SANDBOX_KEY');

    if ($this->key === '') {
        $this->markTestSkipped('EFAKTURA_SANDBOX_KEY is not set.');
    }

    $this->client = fn (array $secrets) => new EfakturaClient(ClientConfig::fromArray(efakturaPackage(), [], 'test', $secrets), new Factory());

    /** Runs a sandbox call; skips the test when the sandbox is down or unreachable. */
    $this->live = function (callable $call) {
        try {
            return $call();
        } catch (Transient $e) {
            $this->markTestSkipped('The efaktura.sk sandbox is unavailable: ' . $e->errorCode);
        }
    };
});

it('lists the organisations of the sandbox key with the rate-limit window and a request id', function () {
    $client = ($this->client)(['api_key' => $this->key]);
    $response = ($this->live)(fn () => $client->get('/v1/agent/organizations'));

    expect($response->status)->toBe(200)
        ->and($response->data)->toBeArray()
        ->and($response->rateLimit->limit)->toBeGreaterThan(0)
        ->and($response->rateLimit->reset)->toBeGreaterThan(time() - 60)
        ->and($response->requestId)->not->toBeNull();
});

it('is refused without a valid key, with a request id in the error', function () {
    $wrong = ($this->client)(['api_key' => 'efk_pk_test_not-a-real-key']);
    $error = ($this->live)(fn () => efakturaCatch(fn () => $wrong->get('/v1/agent/organizations')));

    expect($error)->toBeInstanceOf(AuthFailed::class)
        ->and($error->apiCode)->toBe('UNAUTHORIZED')
        ->and($error->requestId)->not->toBeNull()
        // A boolean, so a failure never prints the key.
        ->and(str_contains($error->getMessage(), $this->key))->toBeFalse();
});

it('refuses an organisation call without X-Organization-Id before the network', function () {
    $client = ($this->client)(['api_key' => $this->key]);

    expect(efakturaCatch(fn () => $client->get('invoices')))->toBeInstanceOf(ConfigurationError::class);
});
