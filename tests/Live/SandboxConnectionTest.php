<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Opt-in, read-only check of an API key connection against the real efaktura.sk sandbox (EF02):
 *
 *     EFAKTURA_SANDBOX_KEY=<your own efk_pk_test_ key> pest --testsuite live
 *
 * Only GET requests: the organisation list, one organisation and the webhook list (the connection check). It never
 * creates, enrols, registers or sends. The test prints field names and HTTP statuses only, never values or the key.
 */

use Elcreator\aFinaEfaktura\Account\OrganizationSnapshots;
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

    $this->live = function (callable $call) {
        try {
            return $call();
        } catch (Transient $e) {
            $this->markTestSkipped('The efaktura.sk sandbox is unavailable: ' . $e->errorCode);
        }
    };
});

it('reads the organisation and the webhook list the check relies on (shapes only)', function () {
    $client = new EfakturaClient(ClientConfig::fromArray(efakturaPackage(), [], 'test', ['api_key' => $this->key]), new Factory());
    $list = ($this->live)(fn () => $client->get('/v1/agent/organizations'))->data;

    expect($list)->toBeArray();

    if ($list === []) {
        // Creating an organisation in the sandbox is not done here.
        $this->markTestSkipped('The sandbox key has no organisation yet.');
    }

    $id = (string) $list[0]['id'];
    $detail = ($this->live)(fn () => efakturaCatch(fn () => $client->get('/v1/agent/organizations/' . rawurlencode($id))));
    $scoped = new EfakturaClient(ClientConfig::fromArray(efakturaPackage(), ['organization_id' => $id], 'test', ['api_key' => $this->key]), new Factory());
    $webhooks = ($this->live)(fn () => efakturaCatch(fn () => $scoped->get('/v1/agent/webhooks')));

    fwrite(STDERR, "\n[live] organisation list fields: " . implode(',', array_keys($list[0]))
        . "\n[live] organisation detail: " . ($detail instanceof EfakturaException ? $detail->errorCode : 'fields ' . implode(',', array_keys((array) $detail->data)))
        . "\n[live] webhook list: " . ($webhooks instanceof EfakturaException ? $webhooks->errorCode : 'HTTP ' . $webhooks->status . ', ' . (is_array($webhooks->data) && array_is_list($webhooks->data) ? 'a list' : 'not a list')) . "\n");

    expect(true)->toBeTrue();
});

it('checks an API key connection through the kernel, read-only', function () {
    efakturaBoot();
    $s = efakturaServices(\Elcreator\aFinaEfaktura\Testing\FakeEfaktura::seeded(), [], new Factory());
    $probe = new EfakturaClient(ClientConfig::fromArray(efakturaPackage(), [], 'test', ['api_key' => $this->key]), new Factory());
    // Without an organisation of the key, an id it cannot use: the check must say organization_missing.
    $first = ($this->live)(fn () => $probe->get('/v1/agent/organizations'))->data[0] ?? ['id' => 'not-listed-0001'];
    $dic = OrganizationSnapshots::dic(OrganizationSnapshots::parse($first, (string) $first['id']));

    $connection = ($this->live)(fn () => efakturaKeyConnection($s, [
        'organization_id' => (string) $first['id'],
        'seller_dic' => $dic !== null && preg_match('~^\d{10}$~', $dic) === 1 ? $dic : '2099999999',
        'plan' => 'test',
    ], ['api_key' => $this->key], 'test', 'sandbox'));
    $check = $s['repo']->lastCheck($connection->id());

    fwrite(STDERR, "\n[live] check status: {$connection->status()}; codes: " . ($check['checks']['codes'] ?? '-') . '; error: ' . ($check['checks']['error'] ?? '-')
        . '; peppol: ' . ($check['checks']['peppol'] ?? '-') . '; webhooks: ' . var_export($check['checks']['webhooks'] ?? null, true) . "\n");

    expect($connection->status())->toBeIn(['active', 'degraded', 'error'])
        ->and(isset($first['name']) || ($check['checks']['error'] ?? null) === 'organization_missing')->toBeTrue()
        // A boolean, so a failure never prints the key.
        ->and(str_contains((string) json_encode($check), $this->key))->toBeFalse();
});
