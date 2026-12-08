<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * "Connect with eFaktúra" through the kernel's OAuth connect (spec §5.3): DCR once, PKCE, the organisation bound
 * from the token's org_id by the check, refresh with rotation, revocation and reconnect, on the fake only.
 */

use Elcreator\aFina\Connections\ConnectionConfigSync;
use Elcreator\aFina\Connections\OAuth\OAuthConnect;
use Elcreator\aFina\Connections\OAuth\OAuthCredentials;
use Elcreator\aFinaEfaktura\Account\OrganizationSnapshots;
use Elcreator\aFinaEfaktura\Account\OrganizationTaken;
use Elcreator\aFinaEfaktura\Auth\KernelTokenProvider;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Exceptions\AuthFailed;
use Elcreator\aFinaEfaktura\Exceptions\ConfigurationError;
use Elcreator\aFinaEfaktura\Exceptions\ConnectionInactive;
use Elcreator\aFinaEfaktura\Exceptions\PolicyRefused;
use Elcreator\aFinaEfaktura\Quota\ConnectionFlags;
use Elcreator\aFinaEfaktura\Support\Lang;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\FakeOAuth;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = efakturaServices($this->fake);
    $this->fake->addWebhook(FakeEfaktura::ORG_LIVE, 'https://shop.example.test/efaktura/webhook');
    $this->fake->addOrganization(EFAKTURA_ORG_OTHER, 'live', ['name' => 'Other Live Example s.r.o.', 'ico' => '99000900', 'dic' => '2099000900', 'country' => 'SK']);
});

it('saves an OAuth connection without an organisation as pending_auth, with Connect offered on live only', function () {
    $connection = efakturaOAuthConnection($this->s);

    expect($connection->status())->toBe('pending_auth')
        ->and($this->s['repo']->lastCheck($connection->id())['message'] ?? null)->toBe('Missing: organization_id. Press Connect and approve access on efaktura.sk.')
        ->and($this->s['sources']->oauthProfile($connection))->not->toBeNull()
        ->and($this->fake->calls())->toBe([]);

    $key = efakturaKeyConnection($this->s);

    expect($this->s['sources']->oauthProfile($key))->toBeNull();
});

it('connects: registers a client once, uses PKCE and the resource, binds org_id and becomes active', function () {
    $connection = efakturaOAuthConnection($this->s);

    $outcome = efakturaConnect($this->s, $this->fake, $connection);
    $stored = efakturaFresh($this->s, $connection);

    expect($outcome->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and($stored->status())->toBe('active')
        ->and(EfakturaConnections::organizationId($stored))->toBe(FakeEfaktura::ORG_LIVE)
        ->and($stored->accountKey())->toBe('live-shop')
        ->and($this->fake->calls('POST', FakeOAuth::REGISTER))->toHaveCount(1)
        ->and($this->fake->state()->clients)->toHaveCount(1);

    $client = array_values($this->fake->state()->clients)[0];
    $token = $this->fake->calls('POST', FakeOAuth::TOKEN)[0];

    expect($client['resources'])->toBe([FakeOAuth::RESOURCE])
        ->and($client['name'])->toBe('aFinaEfaktura · Demo Shop')
        ->and($client['redirect_uris'])->toBe([EFAKTURA_TEST_CALLBACK])
        ->and($token->auth)->toBe('basic')
        ->and($token->body['grant_type'])->toBe('authorization_code')
        ->and($token->body['resource'])->toBe(FakeOAuth::RESOURCE)
        ->and($token->body['code'])->toBe('********')
        ->and($token->body['code_verifier'])->toBe('********');

    // A second Connect (same callback) reuses the registered client.
    efakturaConnect($this->s, $this->fake, $stored);

    expect($this->fake->calls('POST', FakeOAuth::REGISTER))->toHaveCount(1)
        ->and(efakturaFresh($this->s, $connection)->status())->toBe('active');
});

it('sends the bearer token and the bound organisation on business calls, and keeps org_id through a settings save', function () {
    $connection = efakturaOAuthConnection($this->s);
    efakturaConnect($this->s, $this->fake, $connection);
    $stored = efakturaFresh($this->s, $connection);
    $this->fake->clearJournal();

    $client = $this->s['clients']->forConnection($stored);
    $client->get('/v1/agent/invoices');
    $call = $this->fake->calls()[0];

    expect($call->auth)->toBe('bearer')->and($call->organization)->toBe(FakeEfaktura::ORG_LIVE)->and($call->status)->toBe(200);

    $saved = $this->s['manager']->update($stored->id(), $stored->configRevision(), [
        'label' => 'Renamed', 'auth_mode' => 'oauth', 'organization_id' => FakeEfaktura::ORG_LIVE, 'seller_dic' => EFAKTURA_DIC_LIVE, 'vat_payer' => 'yes',
    ]);

    expect(EfakturaConnections::organizationId($saved->connection))->toBe(FakeEfaktura::ORG_LIVE)
        ->and($saved->connection->status())->toBe('active');
});

it('refuses a business client of an OAuth connection that has no organisation yet, before any request', function () {
    $connection = efakturaOAuthConnection($this->s);

    $e = efakturaCatch(fn () => $this->s['clients']->forConnection($connection));

    expect($e)->toBeInstanceOf(ConfigurationError::class)
        ->and($e->errorCode)->toBe(ConfigurationError::ORGANIZATION)
        ->and($this->fake->calls())->toBe([]);
});

it('refreshes an expired access token once, keeps the rotated refresh token and still calls once per request', function () {
    $connection = efakturaOAuthConnection($this->s);
    efakturaConnect($this->s, $this->fake, $connection);
    $first = $this->s['repo']->credentials($connection->id())[OAuthCredentials::REFRESH_TOKEN];
    efakturaTravel($this->fake, 3700);
    $this->fake->clearJournal();

    $this->s['clients']->forConnection(efakturaFresh($this->s, $connection))->get('/v1/agent/invoices');
    $after = $this->s['repo']->credentials($connection->id());

    expect($this->fake->calls('POST', FakeOAuth::TOKEN))->toHaveCount(1)
        ->and($this->fake->calls('POST', FakeOAuth::TOKEN)[0]->body['grant_type'])->toBe('refresh_token')
        ->and($after[OAuthCredentials::REFRESH_TOKEN])->not->toBe($first)
        ->and(efakturaAgentCalls($this->fake))->toHaveCount(1)
        ->and(efakturaAgentCalls($this->fake)[0]->status)->toBe(200);
});

it('moves to needs_reauth when the user revokes the connection, and a new Connect makes it active again', function () {
    $connection = efakturaOAuthConnection($this->s);
    efakturaConnect($this->s, $this->fake, $connection);
    $this->fake->revokeConnection()->clearJournal();

    $e = efakturaCatch(fn () => $this->s['clients']->forConnection(efakturaFresh($this->s, $connection))->get('/v1/agent/invoices'));
    $stored = efakturaFresh($this->s, $connection);

    expect($e)->toBeInstanceOf(AuthFailed::class)
        ->and($e->revoked)->toBeTrue()
        ->and($stored->status())->toBe('needs_reauth')
        ->and($stored->statusReason())->toBe('connection_revoked')
        ->and(efakturaAgentCalls($this->fake))->toHaveCount(1);

    // Not in use now: nothing more goes out.
    $again = efakturaCatch(fn () => $this->s['clients']->forConnection($stored)->get('/v1/agent/invoices'));

    expect($again)->toBeInstanceOf(ConnectionInactive::class)->and(efakturaAgentCalls($this->fake))->toHaveCount(1);

    $outcome = efakturaConnect($this->s, $this->fake, $stored);

    expect($outcome->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and(efakturaFresh($this->s, $connection)->status())->toBe('active');
});

it('moves to needs_reauth when the refresh token is refused (invalid_grant)', function () {
    $connection = efakturaOAuthConnection($this->s);
    efakturaConnect($this->s, $this->fake, $connection);
    $this->fake->state()->refreshTokens = [];
    $this->fake->clearJournal();
    efakturaTravel($this->fake, 3700);

    $e = efakturaCatch(fn () => $this->s['clients']->forConnection(efakturaFresh($this->s, $connection))->get('/v1/agent/invoices'));

    expect($e)->toBeInstanceOf(AuthFailed::class)
        ->and(efakturaFresh($this->s, $connection)->status())->toBe('needs_reauth')
        ->and(efakturaAgentCalls($this->fake))->toBe([]);
});

it('keeps the organisation when Connect is approved for another company: ORG_CHANGED, and business calls are refused', function () {
    $connection = efakturaOAuthConnection($this->s);
    efakturaConnect($this->s, $this->fake, $connection);

    efakturaConnect($this->s, $this->fake, efakturaFresh($this->s, $connection), [EFAKTURA_ORG_OTHER]);
    $stored = efakturaFresh($this->s, $connection);
    $check = $this->s['repo']->lastCheck($connection->id());

    expect($stored->status())->toBe('error')
        ->and(EfakturaConnections::organizationId($stored))->toBe(FakeEfaktura::ORG_LIVE)
        ->and($check['message'])->toContain(FakeEfaktura::ORG_LIVE)
        ->and($check['checks']['error'] ?? null)->toBe('ORG_CHANGED');

    $e = efakturaCatch(fn () => $this->s['clients']->forConnection($stored)->get('/v1/agent/invoices'));

    expect($e)->toBeInstanceOf(ConnectionInactive::class);

    // Approved again for the right company: active.
    efakturaConnect($this->s, $this->fake, $stored, [FakeEfaktura::ORG_LIVE]);

    expect(efakturaFresh($this->s, $connection)->status())->toBe('active');
});

it('takes the token organisation, binds it only when its DIČ is the seller\'s, and a Connect with the right company works', function () {
    $connection = efakturaOAuthConnection($this->s);

    efakturaConnect($this->s, $this->fake, $connection, [EFAKTURA_ORG_OTHER, FakeEfaktura::ORG_LIVE]);
    $stored = efakturaFresh($this->s, $connection);

    expect(EfakturaConnections::organizationId($stored))->toBeNull()
        ->and($stored->status())->toBe('pending_auth')
        ->and($this->s['repo']->lastCheck($connection->id())['message'])->toContain('2099000900')->toContain('seller_mismatch');

    efakturaConnect($this->s, $this->fake, $stored, [FakeEfaktura::ORG_LIVE]);
    $fixed = efakturaFresh($this->s, $connection);

    expect(EfakturaConnections::organizationId($fixed))->toBe(FakeEfaktura::ORG_LIVE)
        ->and($fixed->status())->toBe('active');
});

it('reports a custom OAuth host on live in the check and offers no Connect, without throwing', function () {
    $s = efakturaServices($this->fake, ['oauth' => ['base_url' => 'http://127.0.0.1:8099']]);
    $connection = efakturaOAuthConnection($s);

    expect($s['sources']->oauthProfile($connection))->toBeNull()
        // Still missing its organisation, so the kernel keeps it pending_auth and adds the check's reason.
        ->and($connection->status())->toBe('pending_auth')
        ->and($s['repo']->lastCheck($connection->id())['message'])->toContain('BASE_URL: ')
        ->and($s['repo']->lastCheck($connection->id())['checks']['error'])->toBe(ConfigurationError::BASE_URL)
        ->and($this->fake->calls())->toBe([]);
});

it('refuses a business call when the token is bound to another organisation (403 FORBIDDEN)', function () {
    $connection = efakturaOAuthConnection($this->s);
    efakturaConnect($this->s, $this->fake, $connection);
    $stored = efakturaFresh($this->s, $connection);
    // The grant now covers only another company, as after a reconnect elsewhere that the check did not see yet.
    foreach ($this->fake->state()->tokens as $token => $row) {
        $this->fake->state()->tokens[$token]['organizations'] = [EFAKTURA_ORG_OTHER];
    }

    $e = efakturaCatch(fn () => $this->s['clients']->forConnection($stored)->get('/v1/agent/invoices'));

    expect($e)->toBeInstanceOf(PolicyRefused::class)
        ->and($this->fake->calls()[array_key_last($this->fake->calls())]->status)->toBe(403);
});

it('never shows a token, a code, a verifier or a client secret in the journal, the stored check or the log', function () {
    $connection = efakturaOAuthConnection($this->s);
    efakturaConnect($this->s, $this->fake, $connection);
    efakturaTravel($this->fake, 3700);
    $this->s['clients']->forConnection(efakturaFresh($this->s, $connection))->get('/v1/agent/invoices');
    $secrets = $this->fake->knownSecrets();
    $public = json_encode([$this->fake->calls(), $this->s['repo']->lastCheck($connection->id()), efakturaFresh($this->s, $connection)->config(), $this->s['logger']->records ?? []]);

    expect($secrets)->not->toBe([]);

    foreach ($secrets as $secret) {
        expect($public)->not->toContain($secret);
    }
});

it('keeps the bound organisation and the snapshot through config sync', function () {
    $this->fake->addWebhook(FakeEfaktura::ORG_LIVE, 'https://shop.example.test/efaktura/webhook');
    $sync = fn (array $config) => (new ConnectionConfigSync($this->s['repo'], $this->s['manager'], static fn () => null))->sync([[
        'key' => 'efaktura-live', 'provider' => 'efaktura', 'environment' => 'live', 'account_key' => 'synced-shop', 'config' => $config,
    ]]);
    $config = ['label' => 'Synced', 'auth_mode' => 'oauth', 'seller_dic' => EFAKTURA_DIC_LIVE, 'vat_payer' => 'yes'];

    $created = $sync($config);
    $connection = $this->s['repo']->getByConfigKey('efaktura-live');
    efakturaConnect($this->s, $this->fake, $connection);
    $updated = $sync(['label' => 'Synced again'] + $config);
    $stored = $this->s['repo']->getByConfigKey('efaktura-live');

    expect($created['created'])->toBe(['efaktura-live'])
        ->and($updated['failed'])->toBe([])
        ->and($stored->config()['label'])->toBe('Synced again')
        ->and(EfakturaConnections::organizationId($stored))->toBe(FakeEfaktura::ORG_LIVE)
        ->and(OrganizationSnapshots::stored($stored)['dic'])->toBe(EFAKTURA_DIC_LIVE);
});

it('refuses invalid settings from config sync before storing them', function () {
    $report = (new ConnectionConfigSync($this->s['repo'], $this->s['manager'], static fn () => null))->sync([[
        'key' => 'efaktura-bad', 'provider' => 'efaktura', 'environment' => 'live', 'account_key' => 'bad',
        'config' => ['auth_mode' => 'api_key', 'seller_dic' => 'SK2099000400', 'vat_payer' => 'yes', 'plan' => 'test'],
    ]]);

    expect(array_keys($report['failed']))->toBe(['efaktura-bad'])
        ->and($report['failed']['efaktura-bad'])->toContain('seller_dic')->toContain('organization_id')->toContain('plan')
        ->and($this->s['repo']->list('efaktura'))->toBe([]);
});

it('refreshes once when two processes find the token expired', function () {
    $connection = efakturaOAuthConnection($this->s);
    efakturaConnect($this->s, $this->fake, $connection);
    efakturaTravel($this->fake, 3700);
    $this->fake->clearJournal();
    $stored = efakturaFresh($this->s, $connection);

    $one = KernelTokenProvider::for($stored)->token();
    $two = KernelTokenProvider::for($stored)->token();

    expect($one)->toBe($two)->and($this->fake->calls('POST', FakeOAuth::TOKEN))->toHaveCount(1);
});

it('wipes the stored tokens when the connection is revoked', function () {
    $connection = efakturaOAuthConnection($this->s);
    efakturaConnect($this->s, $this->fake, $connection);
    $this->fake->revokeConnection();

    efakturaCatch(fn () => $this->s['clients']->forConnection(efakturaFresh($this->s, $connection))->get('/v1/agent/invoices'));
    $credentials = $this->s['repo']->credentials($connection->id());

    expect($credentials[OAuthCredentials::ACCESS_TOKEN] ?? '')->toBe('')
        ->and($this->fake->calls('POST', FakeOAuth::TOKEN))->toHaveCount(1);
});

it('registers a new client when the callback URL of the site changes', function () {
    $connection = efakturaOAuthConnection($this->s);
    efakturaConnect($this->s, $this->fake, $connection);

    $started = $this->s['connect']->start($connection->id(), EFAKTURA_TEST_MANAGER, 'https://shop.127.0.0.1.nip.io/afina-oauth/callback');

    expect($started->outcome)->toBeIn([OAuthConnect::REDIRECT, OAuthConnect::REDIRECT_CHANGED])
        ->and($this->fake->calls('POST', FakeOAuth::REGISTER))->toHaveCount(2);
});

it('keeps the snapshot when the owner saves the form, and on a denied Connect stays as it was', function () {
    $connection = efakturaOAuthConnection($this->s);
    $this->fake->addWebhook(FakeEfaktura::ORG_LIVE, 'https://shop.example.test/efaktura/webhook');
    efakturaConnect($this->s, $this->fake, $connection);
    $stored = efakturaFresh($this->s, $connection);

    $saved = $this->s['manager']->update($stored->id(), $stored->configRevision(), ['label' => 'Owner edit'] + $stored->config());

    expect(OrganizationSnapshots::stored($saved->connection)['name'])->toBe('Live Shop Example s.r.o.');

    $started = $this->s['connect']->start($connection->id(), EFAKTURA_TEST_MANAGER, EFAKTURA_TEST_CALLBACK);
    $denied = $this->s['connect']->complete($this->fake->oauth()->deny((string) $started->url), EFAKTURA_TEST_MANAGER, EFAKTURA_TEST_CALLBACK);

    expect($denied->outcome)->not->toBe(OAuthConnect::CONNECTED)
        ->and(efakturaFresh($this->s, $connection)->status())->toBe('active');
});

it('binds an organisation to one connection only when two Connects check it at once', function () {
    $first = efakturaOAuthConnection($this->s);
    $second = efakturaOAuthConnection($this->s, ['label' => 'Second shop'], 'second-shop');
    $raced = false;
    // The first connection's check binds the organisation while the second's is past its look at the others.
    $this->s['http']->globalRequestMiddleware(function ($request) use ($first, &$raced) {
        if (!$raced && str_ends_with($request->getUri()->getPath(), '/v1/agent/organizations/' . FakeEfaktura::ORG_LIVE)) {
            $raced = true;
            $this->s['snapshots']->store(efakturaFresh($this->s, $first), ['id' => FakeEfaktura::ORG_LIVE], FakeEfaktura::ORG_LIVE);
        }

        return $request;
    });

    efakturaConnect($this->s, $this->fake, $second, [FakeEfaktura::ORG_LIVE]);
    $stored = efakturaFresh($this->s, $second);

    expect($raced)->toBeTrue()
        ->and(EfakturaConnections::organizationId(efakturaFresh($this->s, $first)))->toBe(FakeEfaktura::ORG_LIVE)
        ->and(EfakturaConnections::organizationId($stored))->toBeNull()
        ->and(OrganizationSnapshots::stored($stored))->toBeNull()
        // Still without an organisation, so the kernel keeps it pending_auth and puts "Missing: ..." first.
        ->and($stored->status())->toBe('pending_auth')
        ->and($this->s['repo']->lastCheck($second->id())['message'])->toContain('organization_taken: ' . Lang::get('check_organization_taken', ['id' => $first->id()]));
});

it('refuses a second bind of a bound organisation in the same environment, and leaves the loser as it was', function () {
    $first = efakturaOAuthConnection($this->s);
    $second = efakturaOAuthConnection($this->s, ['label' => 'Second shop'], 'second-shop');
    $snapshot = ['id' => FakeEfaktura::ORG_LIVE];

    $this->s['snapshots']->store($first, $snapshot, FakeEfaktura::ORG_LIVE);
    $e = efakturaCatch(fn () => $this->s['snapshots']->store($second, $snapshot, FakeEfaktura::ORG_LIVE));
    $loser = efakturaFresh($this->s, $second);

    expect($e)->toBeInstanceOf(OrganizationTaken::class)
        ->and($e->connectionId)->toBe($first->id())
        ->and(EfakturaConnections::organizationId($loser))->toBeNull()
        ->and($loser->configRevision())->toBe($second->configRevision())
        ->and($this->s['flags']->at($second->id(), ConnectionFlags::ORGANIZATION_SYNCED))->toBeNull();

    // The winner stores again without trouble.
    expect(EfakturaConnections::organizationId($this->s['snapshots']->store(efakturaFresh($this->s, $first), $snapshot + ['name' => 'Live'], FakeEfaktura::ORG_LIVE)))
        ->toBe(FakeEfaktura::ORG_LIVE);
});

it('loses the bind to an API key connection of the organisation created while its check runs', function () {
    $oauth = efakturaOAuthConnection($this->s);
    $key = null;
    $this->s['http']->globalRequestMiddleware(function ($request) use (&$key) {
        if ($key === null && str_ends_with($request->getUri()->getPath(), '/v1/agent/organizations/' . FakeEfaktura::ORG_LIVE)) {
            $key = false;
            $key = efakturaKeyConnection($this->s, ['organization_id' => FakeEfaktura::ORG_LIVE, 'seller_dic' => EFAKTURA_DIC_LIVE], ['api_key' => FakeEfaktura::KEY_LIVE], 'live');
        }

        return $request;
    });

    efakturaConnect($this->s, $this->fake, $oauth, [FakeEfaktura::ORG_LIVE]);

    expect($key->status())->toBe('active')
        ->and(EfakturaConnections::organizationId(efakturaFresh($this->s, $oauth)))->toBeNull()
        ->and($this->s['repo']->lastCheck($oauth->id())['checks']['error'] ?? null)->toBe('organization_taken');
});
