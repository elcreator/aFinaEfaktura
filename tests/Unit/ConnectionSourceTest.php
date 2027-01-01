<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The efaktura.sk connection kind in the kernel (spec §5): its form, validation before anything is stored, and its
 * check step by step with an API key (the OAuth path is in OAuthConnectTest).
 */

use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\Console\ConnectionCreateCommand;
use Elcreator\aFinaEfaktura\Account\OrganizationSnapshots;
use Elcreator\aFinaEfaktura\Connections\ConnectionHealth;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Quota\ConnectionFlags;
use Elcreator\aFinaEfaktura\Support\Lang;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;

const EFAKTURA_WEBHOOK = 'https://shop.example.test/efaktura/webhook';

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = efakturaServices($this->fake);
    $this->fake->addWebhook(FakeEfaktura::ORG, EFAKTURA_WEBHOOK)->addWebhook(FakeEfaktura::ORG_LIVE, EFAKTURA_WEBHOOK);
    $this->check = fn ($connection) => $this->s['repo']->lastCheck($connection->id());
    $this->refused = function (array $config, string $environment = 'test', array $credentials = ['api_key' => FakeEfaktura::KEY_TEST]): array {
        try {
            efakturaKeyConnection($this->s, $config, $credentials, $environment, 'refused');
        } catch (ConnectionRefused $e) {
            $errors = [];

            foreach ($e->details as $detail) {
                [$field, $message] = explode(': ', $detail, 2);
                $errors[$field] = $message;
            }

            return $errors;
        }

        return [];
    };
});

it('declares one schema with the form fields, the secrets and organization_id bound after Connect', function () {
    $schema = $this->s['sources']->schema('efaktura');
    $fields = [];

    foreach ($schema->fields as $field) {
        $fields[$field->key] = $field;
    }

    expect($schema->type)->toBe(EfakturaConnections::TYPE)
        ->and($schema->environments)->toBe(['live', 'test'])
        ->and(array_keys($fields))->toBe(['label', 'auth_mode', 'organization_id', 'seller_dic', 'vat_payer', 'plan', 'api_key', 'webhook_secret'])
        ->and($fields['organization_id']->required)->toBeTrue()
        ->and($fields['organization_id']->boundAfterConnect)->toBeTrue()
        ->and($fields['api_key']->secret)->toBeTrue()
        ->and($fields['webhook_secret']->secret)->toBeTrue()
        ->and($fields['auth_mode']->options)->toBe(['oauth', 'api_key'])
        ->and($fields['plan']->options)->toBe(['auto', 'pro', 'ultra', 'max', 'partner', 'test']);

    foreach ($schema->fields as $field) {
        expect(Lang::has($field->label))->toBeTrue()->and(Lang::has((string) $field->help))->toBeTrue();
    }
});

it('creates an API key connection and checks it active with the organisation snapshot stored', function () {
    $connection = efakturaKeyConnection($this->s);
    $check = ($this->check)($connection);
    $snapshot = OrganizationSnapshots::stored($connection);

    expect($connection->status())->toBe('active')
        ->and($check['message'])->toBe('Connected to Demo Shop Example s.r.o..')
        ->and($check['checks']['plan'])->toBe('test')
        ->and($check['checks']['peppol'])->toBe(OrganizationSnapshots::PEPPOL_ACTIVE)
        ->and($check['checks']['webhooks'])->toBeTrue()
        ->and($snapshot['dic'])->toBe(EFAKTURA_DIC)
        ->and($snapshot['peppol']['participant_id'])->toBe('9915:2099000100')
        ->and(efakturaAgentCalls($this->fake)[0]->organization)->toBeNull();
});

it('validates the form before storing: organisation, DIČ, plan and Connect on test', function () {
    expect(($this->refused)(['organization_id' => '']))->toHaveKey('organization_id')
        ->and(($this->refused)(['organization_id' => 'not an id!']))->toHaveKey('organization_id')
        ->and(($this->refused)(['seller_dic' => 'SK2099000100']))->toBe(['seller_dic' => Lang::get('validate_seller_dic_vat_id')])
        ->and(($this->refused)(['seller_dic' => '12345']))->toBe(['seller_dic' => Lang::get('validate_seller_dic')])
        ->and(($this->refused)(['plan' => 'pro']))->toBe(['plan' => Lang::get('validate_plan_live_test')])
        ->and(($this->refused)(['plan' => 'test'], 'live', ['api_key' => FakeEfaktura::KEY_LIVE]))->toHaveKey('plan')
        ->and(($this->refused)(['auth_mode' => 'oauth', 'organization_id' => '']))->toHaveKey('auth_mode')
        ->and(($this->refused)(['auth_mode' => 'oauth', 'organization_id' => FakeEfaktura::ORG_LIVE], 'live', []))->toBe(['organization_id' => Lang::get('validate_organization_by_connect')])
        ->and($this->s['repo']->list('efaktura'))->toBe([])
        ->and($this->fake->calls())->toBe([]);
});

it('accepts a DIČ with spaces', function () {
    $connection = efakturaKeyConnection($this->s, ['seller_dic' => '2099 000 100']);

    expect($connection->status())->toBe('active');
});

it('refuses a key of the other environment before sending anything', function () {
    $live = efakturaKeyConnection($this->s, ['organization_id' => FakeEfaktura::ORG_LIVE, 'seller_dic' => EFAKTURA_DIC_LIVE], ['api_key' => FakeEfaktura::KEY_TEST], 'live');
    $test = efakturaKeyConnection($this->s, [], ['api_key' => FakeEfaktura::KEY_LIVE]);

    expect($live->status())->toBe('error')
        ->and(($this->check)($live)['message'])->toStartWith('KEY_ENVIRONMENT_MISMATCH: ')
        ->and(($this->check)($live)['checks']['error'])->toBe(ConnectionHealth::KEY_ENVIRONMENT_MISMATCH)
        ->and($test->status())->toBe('error')
        ->and($this->fake->calls())->toBe([]);
});

it('is pending_auth without a key', function () {
    $connection = efakturaKeyConnection($this->s, [], []);

    expect($connection->status())->toBe('pending_auth')
        ->and(($this->check)($connection)['message'])->toBe('Store the efaktura.sk API key of the connection.')
        ->and($this->fake->calls())->toBe([]);
});

it('fails when the key cannot use the organisation, naming efaktura:organizations', function () {
    $connection = efakturaKeyConnection($this->s, ['organization_id' => FakeEfaktura::ORG_FOREIGN, 'seller_dic' => '2099000300']);

    expect($connection->status())->toBe('error')
        ->and(($this->check)($connection)['message'])->toBe('organization_missing: ' . Lang::get('check_organization_missing', ['id' => FakeEfaktura::ORG_FOREIGN]))
        ->and(($this->check)($connection)['message'])->toContain(FakeEfaktura::ORG_FOREIGN . '; efaktura:organizations lists');
});

it('fails on a seller DIČ that differs from the organisation in efaktura.sk', function () {
    $connection = efakturaKeyConnection($this->s, ['seller_dic' => '2099000999']);

    expect($connection->status())->toBe('error')
        ->and(($this->check)($connection)['message'])->toBe('seller_mismatch: ' . Lang::get('check_seller_mismatch', ['dic' => EFAKTURA_DIC, 'seller' => '2099000999']));
});

it('moves to needs_reauth on a refused key and back to active with a new one', function () {
    $connection = efakturaKeyConnection($this->s, [], ['api_key' => 'efk_pk_test_unknown-key']);

    expect($connection->status())->toBe('needs_reauth')
        ->and(($this->check)($connection)['message'])->toBe(Lang::get('check_refused'));

    $saved = $this->s['manager']->update($connection->id(), $connection->configRevision(), $connection->config(), ['api_key' => FakeEfaktura::KEY_TEST]);

    expect($saved->connection->status())->toBe('active');
});

it('connects an organisation once per environment', function () {
    efakturaKeyConnection($this->s);
    $second = efakturaKeyConnection($this->s, [], null, 'test', 'second-shop');

    expect($second->status())->toBe('error')
        ->and(($this->check)($second)['message'])->toStartWith('organization_taken: ');
});

it('reports what is degraded: unverified seller, Peppol state and no webhooks', function (string $fields, mixed $peppol, bool $webhooks, string $codes) {
    $this->fake->switch('organization_fields', $fields)->peppolStatus(FakeEfaktura::ORG, $peppol);

    if (!$webhooks) {
        $this->fake->state()->organizations[FakeEfaktura::ORG]['webhooks'] = [];
    }

    $connection = efakturaKeyConnection($this->s, ['plan' => 'test']);
    $check = ($this->check)($connection);

    expect($connection->status())->toBe($codes === '' ? 'active' : 'degraded')
        ->and($check['checks']['codes'])->toBe($codes);
})->with([
    'all fine' => ['full', ['status' => 'enrolled'], true, ''],
    'no DIČ shown' => ['none', ['status' => 'enrolled'], true, 'seller_unverified'],
    'Peppol pending' => ['full', 'pending', true, 'peppol_pending'],
    'Peppol at another provider' => ['full', ['status' => 'enrolled', 'held_by' => ['provider' => 'Other AP']], true, 'peppol_send_only'],
    'Peppol inactive, no webhooks' => ['full', 'not_enrolled', false, 'peppol_inactive,no_webhooks'],
]);

it('treats an unknown webhook list or organisation detail as no fault', function () {
    $this->fake->switch('webhooks_list', false)->inject(Fault::error(405, 'METHOD_NOT_ALLOWED'), 'GET', '/v1/agent/organizations/*');

    $connection = efakturaKeyConnection($this->s, ['plan' => 'test']);
    $check = ($this->check)($connection);

    expect($connection->status())->toBe('active')
        ->and($check['checks']['webhooks'])->toBeNull()
        ->and($check['checks']['peppol'])->toBe(OrganizationSnapshots::PEPPOL_UNKNOWN)
        ->and(OrganizationSnapshots::stored($connection)['dic'])->toBe(EFAKTURA_DIC);
});

it('shows recent run-time refusals as degraded codes and forgets them after a day', function () {
    $connection = efakturaKeyConnection($this->s, ['plan' => 'test']);
    $this->s['flags']->set($connection->id(), ConnectionFlags::INSUFFICIENT_CREDIT);
    $this->s['flags']->set($connection->id(), ConnectionFlags::ORG_READ_ONLY);

    $degraded = $this->s['manager']->test($connection->id());

    expect($degraded->connection->status())->toBe('degraded')
        ->and($degraded->check->checks['codes'])->toBe('insufficient_credit,org_read_only');

    efakturaTravel($this->fake, 86400 + 60);
    $healed = $this->s['manager']->test($connection->id());

    expect($healed->connection->status())->toBe('active')
        ->and($this->s['flags']->at($connection->id(), ConnectionFlags::INSUFFICIENT_CREDIT))->toBeNull();
});

it('warns when three quarters of the month are used and when sends exceed the plan', function () {
    $connection = efakturaKeyConnection($this->s, ['organization_id' => FakeEfaktura::ORG_LIVE, 'seller_dic' => EFAKTURA_DIC_LIVE, 'plan' => 'pro'], ['api_key' => FakeEfaktura::KEY_LIVE], 'live');

    for ($i = 0; $i < 760; $i++) {
        $this->s['quota']->countCall($connection);
    }

    expect($this->s['manager']->test($connection->id())->check->checks['codes'])->toBe('quota_low');

    efakturaFreeze($this->fake, '2027-02-10T10:00:00Z');

    for ($i = 0; $i < 81; $i++) {
        $this->s['quota']->countSend($connection);
    }

    expect($this->s['manager']->test($connection->id())->check->checks['codes'])->toBe('sends_over_plan');
});

it('keeps a usable connection usable when efaktura.sk cannot be asked, and makes no other usable', function () {
    $connection = efakturaKeyConnection($this->s, ['plan' => 'test']);
    $this->fake->inject(Fault::serverError(503, 'SERVICE_UNAVAILABLE'), 'GET', '/v1/agent/organizations', 10);

    $saved = $this->s['manager']->test($connection->id());

    expect($saved->connection->status())->toBe('degraded')
        ->and($saved->check->message)->toStartWith('efaktura.sk could not be asked');

    $pending = efakturaKeyConnection($this->s, ['organization_id' => FakeEfaktura::ORG_NEW, 'seller_dic' => '2099000200', 'plan' => 'test']);

    expect($pending->status())->toBe('error');
});

it('warns when a policy of the site hides the refund id, and the connection stays usable', function () {
    $connection = efakturaKeyConnection($this->s, ['plan' => 'test']);
    $id = \Elcreator\aFinaEfaktura\Delivery\RefundsSubscriber::consumerId($connection->id());
    $config = \Illuminate\Container\Container::getInstance()['config'];
    $before = ($this->check)($connection);
    $config->set('cms.settings.aFina.minimisation.recipients', [$id => ['mode' => 'allowlist', 'allow' => ['/amount_minor']]]);
    $hidden = $this->s['manager']->test($connection->id());
    [, $doctor] = efakturaRun(tap(new \Elcreator\aFinaEfaktura\Console\DoctorCommand(), fn ($c) => $c->setLaravel(\Illuminate\Container\Container::getInstance())),
        ['connection' => $connection->id()], $this->s['connections'], $this->s['clients']);

    expect($before['checks']['codes'])->toBe('')
        ->and($hidden->connection->status())->toBe('degraded')
        ->and($hidden->check->checks['codes'])->toBe('refund_id_hidden')
        ->and($doctor)->toContain('refund_id_hidden')->toContain('Add /refund_id to the policy');
});

it('does not ask efaktura.sk for a paused or disabled connection, and the kernel keeps that status', function (string $status) {
    $connection = efakturaKeyConnection($this->s, ['plan' => 'test']);
    $this->s['repo']->transitionStatus($connection->id(), $status, 'owner');
    $this->fake->clearJournal();

    $check = (new ConnectionHealth($this->s['clients'], $this->s['connections']))->run(efakturaFresh($this->s, $connection));
    $tested = $this->s['manager']->test($connection->id());

    expect($check->checked)->toBeFalse()
        ->and($tested->connection->status())->toBe($status)
        ->and($this->fake->calls())->toBe([]);
})->with(['paused', 'disabled']);

it('keeps the webhook secret out of the check, the settings, the log and the journal', function () {
    $secret = 'whsec-fake-0123456789abcdef';
    $connection = efakturaKeyConnection($this->s, ['plan' => 'test'], ['api_key' => FakeEfaktura::KEY_TEST, 'webhook_secret' => $secret]);
    $public = json_encode([($this->check)($connection), $connection->config(), $this->s['logger']->records, $this->fake->calls(), $connection->statusReason()]);

    expect($connection->status())->toBe('active')
        ->and(str_contains((string) $public, $secret))->toBeFalse()
        ->and(str_contains((string) $public, FakeEfaktura::KEY_TEST))->toBeFalse();
});

it('refuses invalid settings from the kernel console before storing them', function () {
    [$code, $output] = efakturaRun(new ConnectionCreateCommand(), [
        'provider' => 'efaktura', '--environment' => 'live', '--account' => 'console',
        '--config' => ['auth_mode=api_key', 'seller_dic=SK2099000400', 'vat_payer=yes'],
    ], $this->s['manager']);

    expect($code)->toBe(1)
        ->and($output)->toContain('seller_dic')->toContain('organization_id')
        ->and($this->s['repo']->list('efaktura'))->toBe([]);
});

it('stores the snapshot once and writes nothing when it did not change', function () {
    $connection = efakturaKeyConnection($this->s, ['plan' => 'test']);
    $revision = efakturaFresh($this->s, $connection)->configRevision();

    $this->s['manager']->test($connection->id());

    expect(efakturaFresh($this->s, $connection)->configRevision())->toBe($revision);

    $this->fake->state()->organizations[FakeEfaktura::ORG]['organization']['name'] = 'Demo Shop Renamed s.r.o.';
    $this->s['manager']->test($connection->id());
    $after = efakturaFresh($this->s, $connection);

    expect($after->configRevision())->toBe($revision + 1)
        ->and(OrganizationSnapshots::stored($after)['name'])->toBe('Demo Shop Renamed s.r.o.')
        ->and($this->s['flags']->at($connection->id(), ConnectionFlags::ORGANIZATION_SYNCED))->not->toBeNull();
});

it('finds a connection by its organisation and environment', function () {
    $connection = efakturaKeyConnection($this->s, ['plan' => 'test'], null, 'test', 'demo');

    expect($this->s['connections']->find(FakeEfaktura::ORG, 'test')?->id())->toBe($connection->id())
        ->and($this->s['connections']->find(FakeEfaktura::ORG, 'live'))->toBeNull()
        ->and($this->s['connections']->resolve(FakeEfaktura::ORG)->id())->toBe($connection->id())
        ->and($this->s['connections']->resolve('nothing-here'))->toBeString();
});

it('declares the form of its account key and of its API key', function () {
    $schema = (new \Elcreator\aFinaEfaktura\Connections\EfakturaConnectionSource(static fn () => null))->schemas()[0];
    $lang = require dirname(__DIR__, 2) . '/lang/en/global.php';

    expect(array_map($schema->acceptsAccount(...), ['oauth-shop', 'org_1', '', 'my shop']))->toBe([true, true, false, false])
        ->and(array_map($schema->field('api_key')->accepts(...), ['efk_' . 'live_x', 'efk_' . 'pk_test_x', 'key', 'efk_ x']))->toBe([true, true, false, false])
        ->and($lang)->toHaveKey('field_account_help');
});
