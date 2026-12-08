<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * efaktura:organizations and efaktura:doctor (EF02 part): what they show, and that they never show a secret.
 */

use Elcreator\aFinaEfaktura\Console\DoctorCommand;
use Elcreator\aFinaEfaktura\Console\OrganizationsCommand;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = efakturaServices($this->fake);
    $this->fake->addWebhook(FakeEfaktura::ORG, 'https://shop.example.test/efaktura/webhook');
    $this->run = fn (object $command, array $input) => efakturaRun($command, $input, $this->s['connections'], $this->s['clients']);
    $this->private = function (string $output): void {
        foreach ($this->fake->knownSecrets() as $secret) {
            expect($output)->not->toContain($secret);
        }
    };
});

it('lists the organisations of a key with id, name, DIČ and Peppol state, even when the connection has the wrong one', function () {
    $connection = efakturaKeyConnection($this->s, ['organization_id' => FakeEfaktura::ORG_FOREIGN, 'seller_dic' => '2099000300']);

    [$code, $output] = ($this->run)(new OrganizationsCommand(), ['connection' => $connection->id(), '--details' => true]);

    expect($connection->status())->toBe('error')
        ->and($code)->toBe(0)
        ->and($output)->toContain(FakeEfaktura::ORG)->toContain('Demo Shop Example s.r.o.')->toContain(EFAKTURA_DIC)->toContain('enrolled')
        ->and($output)->toContain(FakeEfaktura::ORG_NEW)->toContain('not_enrolled')
        ->and($output)->not->toContain(FakeEfaktura::ORG_FOREIGN);
    ($this->private)($output);
});

it('marks the organisation of the connection and finds the connection by it', function () {
    efakturaKeyConnection($this->s);
    $this->fake->clearJournal();

    [$code, $output] = ($this->run)(new OrganizationsCommand(), ['connection' => FakeEfaktura::ORG]);

    expect($code)->toBe(0)
        ->and($output)->toContain('this connection')
        ->and($this->fake->calls('GET', '/v1/agent/organizations/*'))->toBe([]);
});

it('fails with a reason for an unknown connection or a refused key', function () {
    [$unknown, $why] = ($this->run)(new OrganizationsCommand(), ['connection' => 'nothing-here']);
    $connection = efakturaKeyConnection($this->s, [], ['api_key' => 'efk_pk_test_unknown-key']);
    [$refused, $output] = ($this->run)(new OrganizationsCommand(), ['connection' => $connection->id()]);

    expect($unknown)->toBe(1)
        ->and($why)->not->toBe('')
        ->and($refused)->toBe(1)
        ->and($output)->toContain('ACCESS_REFUSED');
    ($this->private)($output);
});

it('diagnoses a connection: check steps, plan, calls, orders left, sends and Peppol', function () {
    $connection = efakturaKeyConnection($this->s, ['plan' => 'test']);
    $this->s['quota']->countSend($connection);

    [$code, $output] = ($this->run)(new DoctorCommand(), ['connection' => $connection->id()]);

    expect($code)->toBe(0)
        ->and($output)->toContain('stored status active')
        ->and($output)->toContain('Connected to Demo Shop Example s.r.o.')
        ->and($output)->toContain('peppol')->toContain('active')
        ->and($output)->toContain('plan')->toContain('test')
        ->and($output)->toContain('calls 2026-12')
        ->and($output)->toContain('Peppol sends')->toContain('1 / not limited this month')
        ->and($output)->toContain('credit refused')->toContain('no');
    ($this->private)($output);
});

it('explains degraded codes and fails for a connection that is not usable', function () {
    $this->fake->state()->organizations[FakeEfaktura::ORG]['webhooks'] = [];
    efakturaKeyConnection($this->s, ['plan' => 'test']);
    $broken = efakturaKeyConnection($this->s, ['organization_id' => FakeEfaktura::ORG_NEW, 'seller_dic' => '2099000999', 'plan' => 'test']);

    [$code, $output] = ($this->run)(new DoctorCommand(), []);

    expect($code)->toBe(1)
        ->and($output)->toContain('no_webhooks')->toContain('statuses come by polling only')
        ->and($output)->toContain($broken->id())->toContain('seller_mismatch');
    ($this->private)($output);
});

it('shows when the access token of an OAuth connection expires, never the token', function () {
    $this->fake->addWebhook(FakeEfaktura::ORG_LIVE, 'https://shop.example.test/efaktura/webhook');
    $connection = efakturaOAuthConnection($this->s);
    efakturaConnect($this->s, $this->fake, $connection);

    [$code, $output] = ($this->run)(new DoctorCommand(), ['connection' => $connection->id()]);

    expect($code)->toBe(0)
        ->and($output)->toContain('oauth')
        ->and($output)->toContain('expires in 60 min (renewed automatically)');
    ($this->private)($output);
});

it('says so when there is no connection', function () {
    [$code, $output] = ($this->run)(new DoctorCommand(), []);

    expect($code)->toBe(1)->and($output)->toContain('no efaktura.sk connection');
});
