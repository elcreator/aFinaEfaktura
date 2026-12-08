<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The fake's OAuth endpoints behave as efaktura.sk documents them (A.55–A.60), so the kernel's flow is tested
 * against something strict: DCR, PKCE S256, resource, rotating refresh tokens with reuse detection, MCP-only
 * tokens; and the kernel's errors become package errors that send nothing.
 */

use Elcreator\aFina\Connections\OAuth\OAuthException;
use Elcreator\aFinaEfaktura\Auth\KernelTokenProvider;
use Elcreator\aFinaEfaktura\Auth\OAuthProfiles;
use Elcreator\aFinaEfaktura\Exceptions\AuthFailed;
use Elcreator\aFinaEfaktura\Exceptions\ConfigurationError;
use Elcreator\aFinaEfaktura\Exceptions\ConnectionInactive;
use Elcreator\aFinaEfaktura\Exceptions\NotConnected;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\FakeOAuth;

beforeEach(function () {
    $this->fake = FakeEfaktura::seeded();
    $this->fake->freeze('2026-12-08T10:00:00Z');
    $this->post = fn (string $path, array $form, ?string $basic = null, string $type = 'application/x-www-form-urlencoded') => $this->fake->handle('POST', 'https://api.efaktura.sk' . $path,
        array_filter(['Content-Type' => $type, 'Authorization' => $basic !== null ? 'Basic ' . base64_encode($basic) : null]),
        $type === 'application/json' ? json_encode($form) : http_build_query($form));
    $this->register = function (array $resources = [FakeOAuth::RESOURCE]): array {
        $answer = ($this->post)(FakeOAuth::REGISTER, ['client_name' => 'Shop', 'redirect_uris' => [EFAKTURA_TEST_CALLBACK], 'resources' => $resources], null, 'application/json');

        return $answer->data();
    };
    $this->verifier = str_repeat('v', 50);
    $this->authorize = function (array $client, array $override = []): string {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '=');

        return 'https://api.efaktura.sk' . FakeOAuth::AUTHORIZE . '?' . http_build_query($override + [
            'response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => EFAKTURA_TEST_CALLBACK,
            'scope' => 'openid offline_access invoice:read', 'state' => 'st-1', 'code_challenge' => $challenge,
            'code_challenge_method' => 'S256', 'resource' => FakeOAuth::RESOURCE,
        ]);
    };
    $this->exchange = fn (array $client, string $code, array $override = []) => ($this->post)(FakeOAuth::TOKEN, $override + [
        'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => EFAKTURA_TEST_CALLBACK,
        'code_verifier' => $this->verifier, 'resource' => FakeOAuth::RESOURCE,
    ], $client['client_id'] . ':' . $client['client_secret']);
});

it('registers a client and serves the metadata the profile points at', function () {
    $client = ($this->register)();
    $meta = $this->fake->handle('GET', 'https://api.efaktura.sk' . FakeOAuth::METADATA)->data();
    $profile = OAuthProfiles::build(efakturaPackage(), 'live', 'Demo Shop');

    expect($client)->toHaveKeys(['client_id', 'client_secret'])
        ->and($client['token_endpoint_auth_method'])->toBe('client_secret_basic')
        ->and($meta['authorization_endpoint'])->toBe($profile->authorizeUrl)
        ->and($meta['token_endpoint'])->toBe($profile->tokenUrl)
        ->and($meta['registration_endpoint'])->toBe($profile->registration->endpoint)
        ->and($meta['code_challenge_methods_supported'])->toBe(['S256'])
        ->and($profile->resource)->toBe(FakeOAuth::RESOURCE)
        ->and($profile->scopes)->toBe(['openid', 'offline_access', 'invoice:read', 'invoice:create', 'invoice:update', 'invoice:send', 'invoice:download', 'settings:update'])
        ->and($profile->registration->metadata)->toBe(['client_name' => 'aFinaEfaktura · Demo Shop', 'resources' => [FakeOAuth::RESOURCE]])
        ->and($profile->claims)->toBe(['org_id'])
        ->and($profile->revokeUrl)->toBeNull();
});

it('issues a JWT with org_id for the first company chosen, and acts for the chosen companies only', function () {
    $client = ($this->register)();
    $answer = $this->fake->oauth()->approve(($this->authorize)($client), [FakeEfaktura::ORG_LIVE]);
    $tokens = ($this->exchange)($client, $answer['code'])->data();
    $payload = json_decode(base64_decode(strtr(explode('.', $tokens['access_token'])[1], '-_', '+/')), true);

    expect($answer['state'])->toBe('st-1')
        ->and($payload['org_id'])->toBe(FakeEfaktura::ORG_LIVE)
        ->and($tokens['expires_in'])->toBe(3600)
        ->and($tokens)->toHaveKey('refresh_token');

    $own = $this->fake->handle('GET', 'https://api.efaktura.sk/v1/agent/organizations', ['Authorization' => 'Bearer ' . $tokens['access_token']]);
    $other = $this->fake->handle('GET', 'https://api.efaktura.sk/v1/agent/invoices', ['Authorization' => 'Bearer ' . $tokens['access_token'], 'X-Organization-Id' => FakeEfaktura::ORG]);

    expect($own->status)->toBe(200)
        ->and(array_column($own->data()['data'], 'id'))->toBe([FakeEfaktura::ORG_LIVE])
        ->and($other->status)->toBe(403);
});

it('refuses a code without the right verifier, redirect URI or client, and a code used twice', function () {
    $client = ($this->register)();
    $code = fn () => $this->fake->oauth()->approve(($this->authorize)($client))['code'];

    expect(($this->exchange)($client, $code(), ['code_verifier' => str_repeat('x', 50)])->status)->toBe(400)
        ->and(($this->exchange)($client, $code(), ['redirect_uri' => 'https://elsewhere.example.test/cb'])->status)->toBe(400)
        ->and(($this->exchange)(['client_id' => $client['client_id'], 'client_secret' => 'wrong'], $code())->status)->toBe(401);

    $once = $code();

    expect(($this->exchange)($client, $once)->status)->toBe(200)
        ->and(($this->exchange)($client, $once)->status)->toBe(400);
});

it('refuses an authorize request without PKCE S256 or for another resource, and lets the user deny', function () {
    $client = ($this->register)();

    expect($this->fake->oauth()->approve(($this->authorize)($client, ['code_challenge_method' => 'plain'])))->toBe(['error' => 'invalid_request', 'state' => 'st-1'])
        ->and($this->fake->oauth()->approve(($this->authorize)($client, ['resource' => 'https://api.efaktura.sk/mcp'])))->toBe(['error' => 'invalid_target', 'state' => 'st-1'])
        ->and($this->fake->oauth()->deny(($this->authorize)($client)))->toBe(['error' => 'access_denied', 'state' => 'st-1']);
});

it('rotates refresh tokens and revokes the grant when an old one is used again', function () {
    $client = ($this->register)();
    $first = ($this->exchange)($client, $this->fake->oauth()->approve(($this->authorize)($client))['code'])->data();
    $refresh = fn (string $token) => ($this->post)(FakeOAuth::TOKEN, ['grant_type' => 'refresh_token', 'refresh_token' => $token], $client['client_id'] . ':' . $client['client_secret']);

    $second = $refresh($first['refresh_token']);

    expect($second->status)->toBe(200)->and($second->data()['refresh_token'])->not->toBe($first['refresh_token']);

    $reused = $refresh($first['refresh_token']);
    $after = $refresh($second->data()['refresh_token']);

    expect($reused->status)->toBe(400)
        ->and($after->data()['error_description'] ?? null)->toBe('connection_revoked')
        ->and($this->fake->handle('GET', 'https://api.efaktura.sk/v1/agent/organizations', ['Authorization' => 'Bearer ' . $second->data()['access_token']])->status)->toBe(401);
});

it('gives a client registered without the Agent API resource tokens the Agent API refuses', function () {
    $client = ($this->register)([]);
    $tokens = ($this->exchange)($client, $this->fake->oauth()->approve(($this->authorize)($client))['code'])->data();

    expect($this->fake->handle('GET', 'https://api.efaktura.sk/v1/agent/organizations', ['Authorization' => 'Bearer ' . $tokens['access_token']])->status)->toBe(401);
});

it('refuses a request carrying both an API key and a bearer token', function () {
    $this->fake->addToken(FakeEfaktura::TOKEN, [FakeEfaktura::ORG]);

    $answer = $this->fake->handle('GET', 'https://api.efaktura.sk/v1/agent/organizations', ['X-API-Key' => FakeEfaktura::KEY_TEST, 'Authorization' => 'Bearer ' . FakeEfaktura::TOKEN]);

    expect($answer->status)->toBe(400);
});

it('turns every kernel token failure into a package error that names no token and sent nothing', function (string $reason, ?string $oauthError, string $class, ?string $code) {
    $e = KernelTokenProvider::map(new OAuthException($reason, $oauthError, 503));

    expect($e)->toBeInstanceOf($class);

    if ($code !== null) {
        expect($e->errorCode)->toBe($code);
    }

    if ($e instanceof Transient) {
        expect($e->sent)->toBeFalse();
    }
})->with([
    'not connected' => [OAuthException::NOT_CONNECTED, null, NotConnected::class, 'NOT_CONNECTED'],
    'not in use' => [OAuthException::INACTIVE, null, ConnectionInactive::class, 'CONNECTION_NOT_ACTIVE'],
    'refused grant' => [OAuthException::REFUSED, 'invalid_grant', AuthFailed::class, null],
    'unreachable' => [OAuthException::UNREACHABLE, null, Transient::class, null],
    'odd answer' => [OAuthException::INVALID_RESPONSE, null, Transient::class, null],
    'rejected' => [OAuthException::REJECTED, null, Transient::class, null],
    'in a transaction' => [OAuthException::IN_TRANSACTION, null, ConfigurationError::class, ConfigurationError::REFRESH_IN_TRANSACTION],
    'no client' => [OAuthException::CONFIGURATION, null, ConfigurationError::class, ConfigurationError::CREDENTIALS],
]);

it('marks a refusal for a revoked connection as revoked', function () {
    expect(KernelTokenProvider::map(new OAuthException(OAuthException::REFUSED, 'connection_revoked'))->revoked)->toBeTrue()
        ->and(KernelTokenProvider::map(new OAuthException(OAuthException::REFUSED, 'invalid_grant'))->revoked)->toBeFalse();
});

it('names the client after the site, or as configured, in plain text up to 100 characters', function () {
    expect(OAuthProfiles::clientName(null, 'Demo Shop'))->toBe('aFinaEfaktura · Demo Shop')
        ->and(OAuthProfiles::clientName(null, ''))->toBe('aFinaEfaktura')
        ->and(OAuthProfiles::clientName("My\nShop", 'x'))->toBe('My Shop')
        ->and(mb_strlen(OAuthProfiles::clientName(str_repeat('a', 300), '')))->toBe(100);
});

it('refuses a custom OAuth host on live unless allowed', function () {
    expect(fn () => OAuthProfiles::build(efakturaPackage(['oauth' => ['base_url' => 'http://127.0.0.1:8099']]), 'live'))->toThrow(ConfigurationError::class);

    $allowed = OAuthProfiles::build(efakturaPackage(['oauth' => ['base_url' => 'http://127.0.0.1:8099'], 'http' => ['allow_custom_base_url' => true]]), 'live');

    expect($allowed->tokenUrl)->toBe('http://127.0.0.1:8099/api/auth/oauth2/token');
});
