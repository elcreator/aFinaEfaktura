<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Hooks\EdgeBypass;
use Elcreator\aFina\Webhooks\VerifiedWebhook;
use Elcreator\aFina\Webhooks\WebhookRejectedException;
use Elcreator\aFina\Webhooks\WebhookRequest;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Inbound\InboundFacts;
use Elcreator\aFinaEfaktura\Inbound\InboundJob;
use Elcreator\aFinaEfaktura\Inbound\SentDocuments;
use Elcreator\aFinaEfaktura\Inbound\WebhookEvents;
use Elcreator\aFinaEfaktura\Inbound\WebhookVerifier;
use Elcreator\aFinaEfaktura\Quota\ConnectionFlags;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\FakeWebhooks;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = efakturaInbound($this->fake);
    $this->connection = $this->s['connection'];
    $this->events = [];
    $dispatcher = new \Illuminate\Events\Dispatcher(\Illuminate\Container\Container::getInstance());
    $dispatcher->listen(WebhookVerifier::EVENT_REJECTED, function (array $payload) {
        $this->events[] = $payload;
    });
    \Illuminate\Container\Container::getInstance()->instance('events', $dispatcher);
    // An issued and sent Peppol invoice of order 1001: its id and K44 document id.
    $this->send = function (): array {
        $this->s['orders']->put(efakturaOrder());
        $this->s['delivery']->payment($this->connection->id(), efakturaCaptured());
        $invoice = array_values($this->fake->invoices())[0];

        return [$invoice['id'], $this->s['orderRefs']->documentId($this->connection, efakturaOrder())];
    };
    $this->document = fn (string $id) => $this->s['queries']->find($id);
    // efaktura.sk moves on by its clock: the due webhooks are delivered and the jobs they queue run.
    $this->settle = function (int $seconds = 0): void {
        efakturaTravel($this->fake, $seconds);
        $this->fake->tick();
        efakturaPump($this->fake, $this->s);
        efakturaWork($this->s);
    };
    $this->secret = fn () => (string) ($this->s['repo']->credentials($this->connection->id())['webhook_secret'] ?? '');
    $this->sign = function (array $body, ?int $t = null, ?string $secret = null, string $id = 'whd-x1'): WebhookRequest {
        $raw = (string) json_encode($body);
        $headers = FakeWebhooks::headers($id, (string) ($body['event'] ?? ''), $raw, $secret ?? ($this->secret)(), $t ?? $this->fake->now()->getTimestamp());

        return new WebhookRequest($raw, array_change_key_case($headers, CASE_LOWER), $this->fake->now());
    };
    $this->body = fn (array $data = [], string $event = 'peppol.document.sent') => ['event' => $event, 'timestamp' => '2026-12-08T10:00:00.000Z',
        'data' => $data + ['orgId' => FakeEfaktura::ORG, 'mode' => 'test']];
    $this->jobs = fn () => DB::table('afina_jobs')->where('job_type', InboundJob::TYPE)->get();
});

// ---- Install and rotate ----------------------------------------------------------------------------------------

it('installs the endpoint over https with the sandbox flag, stores the secret from the answer, and never journals it', function () {
    $result = efakturaInstallWebhook($this->s);
    $connection = efakturaFresh($this->s, $this->connection);
    $hook = $this->fake->organization(FakeEfaktura::ORG)['webhooks'][0];
    $again = $this->s['webhooks']->install($connection, $result['url']);

    expect($result)->toMatchArray(['created' => true, 'removed' => [], 'url' => 'https://shop.example.test/afina/webhooks/' . $this->connection->publicId()])
        ->and(($this->secret)())->toBe($hook['secret'])
        ->and($hook['test'])->toBeTrue()
        ->and($hook['events'])->toContain('peppol.document.delivered', 'participant.failed', 'peppol.document.fs_report_rejected')
        ->and($connection->config()['webhook'])->toMatchArray(['id' => $hook['id'], 'url' => $result['url'], 'test' => true])
        ->and(json_encode($connection->config()))->not->toContain($hook['secret'])
        ->and($again['created'])->toBeFalse()
        ->and(json_encode($this->fake->state()->journal))->not->toContain($hook['secret'])
        ->and($this->s['logger']->records ?? [])->each(fn ($r) => $r->not->toContain($hook['secret']));
});

it('refuses a plain http or missing site URL before calling efaktura.sk', function () {
    expect(efakturaCatch(fn () => \Elcreator\aFinaEfaktura\Inbound\Webhooks::url($this->connection, 'http://shop.example.test'))->getMessage())->toBe('console_webhooks_https')
        ->and(efakturaCatch(fn () => \Elcreator\aFinaEfaktura\Inbound\Webhooks::url($this->connection, null))->getMessage())->toBe('console_webhooks_no_url')
        ->and($this->fake->calls('POST', '/v1/agent/webhooks'))->toBe([]);
});

it('replaces an endpoint whose secret was lost with the answer, and removes the orphan', function () {
    $url = \Elcreator\aFinaEfaktura\Inbound\Webhooks::url($this->connection, 'https://shop.example.test');
    $this->fake->addWebhook(FakeEfaktura::ORG, $url, ['peppol.*']);
    $orphan = $this->fake->organization(FakeEfaktura::ORG)['webhooks'][0]['id'];

    $result = $this->s['webhooks']->install($this->connection, $url);
    $hooks = $this->fake->organization(FakeEfaktura::ORG)['webhooks'];

    expect($result['created'])->toBeTrue()
        ->and($result['removed'])->toBe([$orphan])
        ->and(array_column($hooks, 'id'))->toBe([$result['id']]);
});

it('rotates by a new endpoint: both secrets verify in between, then the old endpoint is gone and its secret refused', function () {
    efakturaInstallWebhook($this->s);
    $old = ($this->secret)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::serverError(503), 'DELETE', '/v1/agent/webhooks/*', 1);

    $failed = efakturaCatch(fn () => $this->s['webhooks']->rotate(efakturaFresh($this->s, $this->connection)));
    $credentials = $this->s['repo']->credentials($this->connection->id());
    $mid = efakturaFresh($this->s, $this->connection);
    $bothOld = $this->s['verifier']->verify(($this->sign)(($this->body)(), null, $old), $mid);
    $bothNew = $this->s['verifier']->verify(($this->sign)(($this->body)(), null, $credentials['webhook_secret']), $mid);
    $done = $this->s['webhooks']->rotate($mid);
    $after = efakturaFresh($this->s, $this->connection);

    expect($failed)->toBeInstanceOf(\Elcreator\aFinaEfaktura\Exceptions\EfakturaException::class)
        ->and($mid->config()['webhook']['rotation']['phase'])->toBe('promoted')
        ->and($credentials['webhook_secret_next'])->toBe($old)
        ->and([$bothOld->eventType, $bothNew->eventType])->toBe(['peppol.document.sent', 'peppol.document.sent'])
        ->and(($this->secret)())->toBe($credentials['webhook_secret'])
        ->and($after->config()['webhook']['rotation']['phase'])->toBe('done')
        ->and($this->s['repo']->credentials($this->connection->id())['webhook_secret_next'] ?? null)->toBeNull()
        ->and(array_column($this->fake->organization(FakeEfaktura::ORG)['webhooks'], 'id'))->toBe([$done['id']])
        ->and($after->config()['webhook']['id'])->toBe($done['id'])
        ->and(efakturaCatch(fn () => $this->s['verifier']->verify(($this->sign)(($this->body)(), null, $old), $after)))->toBeInstanceOf(WebhookRejectedException::class);
});

it('finishes a rotation that stopped after any phase with one endpoint, whose secret verifies, and no second create', function (string $stop, bool $byInstall) {
    $install = efakturaInstallWebhook($this->s);
    $old = ($this->secret)();
    $crashing = new \Elcreator\aFinaEfaktura\Inbound\Webhooks($this->s['repo'], $this->s['clients'], $this->s['clock'],
        static fn (string $phase) => $phase === $stop ? throw new \RuntimeException('stopped') : null);

    $crash = efakturaCatch(fn () => $crashing->rotate(efakturaFresh($this->s, $this->connection)));
    $mid = efakturaFresh($this->s, $this->connection);
    $next = (string) $mid->config()['webhook']['rotation']['next_id'];
    $minted = array_column($this->fake->organization(FakeEfaktura::ORG)['webhooks'], 'secret', 'id')[$next];
    $between = array_map(fn (string $secret) => $this->s['verifier']->verify(($this->sign)(($this->body)(), null, $secret), $mid)->eventType, [$old, $minted]);
    $done = $byInstall ? $this->s['webhooks']->install($mid, $install['url']) : $this->s['webhooks']->rotate($mid);
    $after = efakturaFresh($this->s, $this->connection);
    $hooks = $this->fake->organization(FakeEfaktura::ORG)['webhooks'];

    expect($crash->getMessage())->toBe('stopped')
        ->and($mid->config()['webhook']['rotation']['phase'])->toBe($stop)
        ->and($between)->toBe(['peppol.document.sent', 'peppol.document.sent'])
        ->and($this->fake->calls('POST', '/v1/agent/webhooks'))->toHaveCount(2)
        ->and(array_column($hooks, 'id'))->toBe([$next])
        ->and($done['id'])->toBe($next)
        ->and($after->config()['webhook'])->toMatchArray(['id' => $next, 'rotation' => ['phase' => 'done', 'old_id' => $install['id'], 'next_id' => $next] + $after->config()['webhook']['rotation']])
        ->and(($this->secret)())->toBe($hooks[0]['secret'])
        ->and($this->s['repo']->credentials($this->connection->id())['webhook_secret_next'] ?? null)->toBeNull()
        ->and($this->s['verifier']->verify(($this->sign)(($this->body)()), $after)->eventType)->toBe('peppol.document.sent')
        ->and(efakturaCatch(fn () => $this->s['verifier']->verify(($this->sign)(($this->body)(), null, $old), $after)))->toBeInstanceOf(WebhookRejectedException::class);
})->with([
    'after create' => ['created_next', false],
    'after promote' => ['promoted', false],
    'after delete' => ['old_deleted', false],
    'after promote, finished by install' => ['promoted', true],
]);

it('finishes a rotation that stopped before or right after the create answered, leaving no endpoint it holds no secret for', function (string $stop, int $creates) {
    $install = efakturaInstallWebhook($this->s);
    $old = ($this->secret)();
    $crashing = new \Elcreator\aFinaEfaktura\Inbound\Webhooks($this->s['repo'], $this->s['clients'], $this->s['clock'],
        static fn (string $phase) => $phase === $stop ? throw new \RuntimeException('stopped') : null);

    $crash = efakturaCatch(fn () => $crashing->rotate(efakturaFresh($this->s, $this->connection)));
    $mid = efakturaFresh($this->s, $this->connection);
    $done = $this->s['webhooks']->rotate($mid);
    $after = efakturaFresh($this->s, $this->connection);
    $hooks = $this->fake->organization(FakeEfaktura::ORG)['webhooks'];

    expect($crash->getMessage())->toBe('stopped')
        ->and($mid->config()['webhook']['rotation'])->toMatchArray(['phase' => 'creating', 'old_id' => $install['id'], 'next_id' => null])
        ->and($this->fake->calls('POST', '/v1/agent/webhooks'))->toHaveCount($creates)
        ->and(array_column($hooks, 'id'))->toBe([$done['id']])
        ->and($after->config()['webhook'])->toMatchArray(['id' => $done['id']])
        ->and($after->config()['webhook']['rotation']['phase'])->toBe('done')
        ->and(($this->secret)())->toBe($hooks[0]['secret'])
        ->and($this->s['verifier']->verify(($this->sign)(($this->body)()), $after)->eventType)->toBe('peppol.document.sent')
        ->and(efakturaCatch(fn () => $this->s['verifier']->verify(($this->sign)(($this->body)(), null, $old), $after)))->toBeInstanceOf(WebhookRejectedException::class);
})->with([
    'before create' => ['creating', 2],
    'create answered, write lost' => ['answered', 3],
]);

it('stays before done while the endpoint list cannot be read, and finishes on the next run', function () {
    efakturaInstallWebhook($this->s);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::serverError(503), 'GET', '/v1/agent/webhooks', 1000);

    $failed = efakturaCatch(fn () => $this->s['webhooks']->rotate(efakturaFresh($this->s, $this->connection)));
    $phase = efakturaFresh($this->s, $this->connection)->config()['webhook']['rotation']['phase'];
    $next = $this->s['repo']->credentials($this->connection->id())['webhook_secret_next'] ?? null;
    $this->fake->clearFaults();
    $done = $this->s['webhooks']->rotate(efakturaFresh($this->s, $this->connection));

    expect($failed)->toBeInstanceOf(\Elcreator\aFinaEfaktura\Exceptions\EfakturaException::class)
        ->and($phase)->toBe('old_deleted')
        ->and($next)->not->toBeNull()
        ->and(array_column($this->fake->organization(FakeEfaktura::ORG)['webhooks'], 'id'))->toBe([$done['id']])
        ->and(efakturaFresh($this->s, $this->connection)->config()['webhook']['rotation']['phase'])->toBe('done');
});

it('installs the endpoint and its secret in one write: a stop after the create answered leaves nothing a retry adopts', function () {
    $url = \Elcreator\aFinaEfaktura\Inbound\Webhooks::url($this->connection, 'https://shop.example.test');
    $crashing = new \Elcreator\aFinaEfaktura\Inbound\Webhooks($this->s['repo'], $this->s['clients'], $this->s['clock'],
        static fn (string $phase) => $phase === 'answered' ? throw new \RuntimeException('stopped') : null);

    $crash = efakturaCatch(fn () => $crashing->install($this->connection, $url));
    $between = efakturaFresh($this->s, $this->connection);
    $result = $this->s['webhooks']->install($between, $url);
    $after = efakturaFresh($this->s, $this->connection);
    $hooks = $this->fake->organization(FakeEfaktura::ORG)['webhooks'];

    expect($crash->getMessage())->toBe('stopped')
        ->and($between->config()['webhook'] ?? null)->toBeNull()
        ->and(($this->secret)())->toBe($hooks[0]['secret'])
        ->and($result['created'])->toBeTrue()
        ->and(array_column($hooks, 'id'))->toBe([$result['id']])
        ->and($after->config()['webhook'])->toMatchArray(['id' => $result['id'], 'secret_endpoint_id' => $result['id']])
        ->and($this->s['verifier']->verify(($this->sign)(($this->body)()), $after)->eventType)->toBe('peppol.document.sent');
});

it('replaces an endpoint for a new URL through the rotation: a stop between its writes is finished by install, the old secret valid until then', function (string $stop) {
    $first = efakturaInstallWebhook($this->s);
    $old = ($this->secret)();
    $url = \Elcreator\aFinaEfaktura\Inbound\Webhooks::url($this->connection, 'https://new.example.test');
    $crashing = new \Elcreator\aFinaEfaktura\Inbound\Webhooks($this->s['repo'], $this->s['clients'], $this->s['clock'],
        static fn (string $phase) => $phase === $stop ? throw new \RuntimeException('stopped') : null);

    $crash = efakturaCatch(fn () => $crashing->install(efakturaFresh($this->s, $this->connection), $url));
    $between = efakturaFresh($this->s, $this->connection);
    $oldValid = $this->s['verifier']->verify(($this->sign)(($this->body)(), null, $old), $between)->eventType;
    $result = $this->s['webhooks']->install($between, $url);
    $again = $this->s['webhooks']->install(efakturaFresh($this->s, $this->connection), $url);
    $after = efakturaFresh($this->s, $this->connection);
    $hooks = $this->fake->organization(FakeEfaktura::ORG)['webhooks'];

    expect($crash->getMessage())->toBe('stopped')
        ->and($oldValid)->toBe('peppol.document.sent')
        ->and($this->fake->calls('POST', '/v1/agent/webhooks'))->toHaveCount(2)
        ->and(array_column($hooks, 'url'))->toBe([$url])
        ->and(array_column($hooks, 'id'))->toBe([$result['id']])
        ->and($again)->toMatchArray(['id' => $result['id'], 'created' => false])
        ->and($after->config()['webhook'])->toMatchArray(['id' => $result['id'], 'url' => $url, 'secret_endpoint_id' => $result['id']])
        ->and($after->config()['webhook']['rotation'])->toMatchArray(['phase' => 'done', 'old_id' => $first['id']])
        ->and(($this->secret)())->toBe($hooks[0]['secret'])
        ->and($this->s['verifier']->verify(($this->sign)(($this->body)()), $after)->eventType)->toBe('peppol.document.sent')
        ->and(efakturaCatch(fn () => $this->s['verifier']->verify(($this->sign)(($this->body)(), null, $old), $after)))->toBeInstanceOf(WebhookRejectedException::class);
})->with(['after create' => ['created_next'], 'after promote' => ['promoted'], 'after delete' => ['old_deleted']]);

it('does not report an endpoint as installed when the stored secret belongs to another endpoint, and replaces it', function (?string $pairedWith) {
    $first = efakturaInstallWebhook($this->s);
    $connection = efakturaFresh($this->s, $this->connection);
    // As a write cut between the secret and the endpoint left it: the secret of an endpoint the setting does not name.
    $stored = array_diff_key($connection->config()['webhook'], ['secret_endpoint_id' => true]) + ($pairedWith === null ? [] : ['secret_endpoint_id' => $pairedWith]);
    $this->s['repo']->upsert(new \Elcreator\aFina\Connections\ConnectionChange($connection->provider(), $connection->type(), $connection->environment(), $connection->accountKey(),
        $connection->status(), array_replace($connection->config(), ['webhook' => $stored]), $connection->configRevision(), $connection->configKey()));

    $result = $this->s['webhooks']->install(efakturaFresh($this->s, $this->connection), $first['url']);
    $after = efakturaFresh($this->s, $this->connection);
    $hooks = $this->fake->organization(FakeEfaktura::ORG)['webhooks'];

    expect($result['created'])->toBeTrue()
        ->and($result['removed'])->toBe([$first['id']])
        ->and(array_column($hooks, 'id'))->toBe([$result['id']])
        ->and($after->config()['webhook']['secret_endpoint_id'])->toBe($result['id'])
        ->and(($this->secret)())->toBe($hooks[0]['secret'])
        ->and($this->s['verifier']->verify(($this->sign)(($this->body)()), $after)->eventType)->toBe('peppol.document.sent');
})->with(['another endpoint' => ['wh-other'], 'no pairing stored' => [null]]);

it('keeps a replaced endpoint of another URL owed until a later cleanup deletes it', function (bool $byRotation) {
    $first = efakturaInstallWebhook($this->s);
    $connection = efakturaFresh($this->s, $this->connection);
    $stored = array_diff_key($connection->config()['webhook'], ['secret_endpoint_id' => true]);
    $this->s['repo']->upsert(new \Elcreator\aFina\Connections\ConnectionChange($connection->provider(), $connection->type(), $connection->environment(), $connection->accountKey(),
        $connection->status(), array_replace($connection->config(), ['webhook' => $stored]), $connection->configRevision(), $connection->configKey()));
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::serverError(503), 'DELETE', '/v1/agent/webhooks/*', 1);

    $result = $this->s['webhooks']->install(efakturaFresh($this->s, $this->connection), 'https://other.example.test');
    $owed = efakturaFresh($this->s, $this->connection)->config()['webhook'];
    $this->fake->clearFaults();
    $byRotation ? $this->s['webhooks']->rotate(efakturaFresh($this->s, $this->connection)) : $this->s['webhooks']->cleanup(efakturaFresh($this->s, $this->connection));
    $after = efakturaFresh($this->s, $this->connection)->config()['webhook'];

    expect($result)->toMatchArray(['created' => true, 'cleanup_pending' => true])
        ->and($owed['cleanup_ids'])->toBe([$first['id']])
        ->and($after)->not->toHaveKey('cleanup_pending')
        ->and($after)->not->toHaveKey('cleanup_ids')
        ->and(array_column($this->fake->organization(FakeEfaktura::ORG)['webhooks'], 'id'))->toBe([$after['id']]);
})->with(['by cleanup' => [false], 'by rotation' => [true]]);

it('refuses a second webhook run while one holds the connection: one endpoint, the second changes nothing', function () {
    efakturaInstallWebhook($this->s);
    $second = null;
    $first = new \Elcreator\aFinaEfaktura\Inbound\Webhooks($this->s['repo'], $this->s['clients'], $this->s['clock'],
        function (string $phase) use (&$second): void {
            if ($phase === 'created_next') {
                $second = efakturaCatch(fn () => $this->s['webhooks']->rotate(efakturaFresh($this->s, $this->connection)));
            }
        });

    $done = $first->rotate(efakturaFresh($this->s, $this->connection));
    $hooks = $this->fake->organization(FakeEfaktura::ORG)['webhooks'];

    expect($second)->toBeInstanceOf(\LogicException::class)
        ->and($second->getMessage())->toBe('console_webhooks_busy')
        ->and($this->fake->calls('POST', '/v1/agent/webhooks'))->toHaveCount(2)
        ->and(array_column($hooks, 'id'))->toBe([$done['id']])
        ->and(efakturaFresh($this->s, $this->connection)->config()['webhook']['rotation']['phase'])->toBe('done')
        ->and(DB::table(\Elcreator\aFinaEfaktura\Support\Leases::TABLE)->count())->toBe(0);
});

it('takes over the lease of a run that died once it has expired, and finishes the rotation from its phase', function () {
    efakturaInstallWebhook($this->s);
    $crashing = new \Elcreator\aFinaEfaktura\Inbound\Webhooks($this->s['repo'], $this->s['clients'], $this->s['clock'],
        static fn (string $phase) => $phase === 'promoted' ? throw new \RuntimeException('stopped') : null);
    efakturaCatch(fn () => $crashing->rotate(efakturaFresh($this->s, $this->connection)));
    // The run died holding its lease.
    DB::table(\Elcreator\aFinaEfaktura\Support\Leases::TABLE)->insert(['name' => 'webhooks:' . $this->connection->id(), 'owner' => 'dead',
        'expires_at' => $this->fake->now()->modify('+600 seconds')->format('Y-m-d H:i:s')]);
    $deletes = count($this->fake->calls('DELETE', '/v1/agent/webhooks/*'));

    $busy = efakturaCatch(fn () => $this->s['webhooks']->rotate(efakturaFresh($this->s, $this->connection)));
    $held = efakturaFresh($this->s, $this->connection)->config()['webhook']['rotation']['phase'];
    efakturaTravel($this->fake, 601);
    $done = $this->s['webhooks']->rotate(efakturaFresh($this->s, $this->connection));

    expect($busy->getMessage())->toBe('console_webhooks_busy')
        ->and($held)->toBe('promoted')
        ->and(count($this->fake->calls('DELETE', '/v1/agent/webhooks/*')))->toBe($deletes + 1)
        ->and(array_column($this->fake->organization(FakeEfaktura::ORG)['webhooks'], 'id'))->toBe([$done['id']])
        ->and(efakturaFresh($this->s, $this->connection)->config()['webhook']['rotation']['phase'])->toBe('done')
        ->and($this->s['verifier']->verify(($this->sign)(($this->body)()), efakturaFresh($this->s, $this->connection))->eventType)->toBe('peppol.document.sent');
});

it('never writes from a run whose expired lease another run took over', function () {
    efakturaInstallWebhook($this->s);
    $taken = null;
    $stale = new \Elcreator\aFinaEfaktura\Inbound\Webhooks($this->s['repo'], $this->s['clients'], $this->s['clock'],
        function (string $phase) use (&$taken): void {
            if ($phase === 'created_next') {
                efakturaTravel($this->fake, 601);
                $this->s['webhooks']->rotate(efakturaFresh($this->s, $this->connection));
                $taken = [efakturaFresh($this->s, $this->connection)->config(), $this->s['repo']->credentials($this->connection->id())];
            }
        });

    $lost = efakturaCatch(fn () => $stale->rotate(efakturaFresh($this->s, $this->connection)));
    $after = efakturaFresh($this->s, $this->connection);
    $hooks = $this->fake->organization(FakeEfaktura::ORG)['webhooks'];

    expect($lost->getMessage())->toBe('console_webhooks_lease_lost')
        ->and([$after->config(), $this->s['repo']->credentials($this->connection->id())])->toBe($taken)
        ->and($after->config()['webhook']['rotation']['phase'])->toBe('done')
        ->and(array_column($hooks, 'id'))->toBe([$after->config()['webhook']['id']])
        ->and($this->s['verifier']->verify(($this->sign)(($this->body)()), $after)->eventType)->toBe('peppol.document.sent');
});

it('removes other endpoints of its URL on an install that keeps the endpoint, and retries a failed removal on the hourly poll', function () {
    $install = new \Elcreator\aFinaEfaktura\Console\WebhooksInstallCommand();
    $install->setLaravel(\Illuminate\Container\Container::getInstance());
    $first = efakturaInstallWebhook($this->s);
    $this->fake->addWebhook(FakeEfaktura::ORG, $first['url'], ['peppol.*']);
    $orphan = end($this->fake->state()->organizations[FakeEfaktura::ORG]['webhooks'])['id'];

    $kept = $this->s['webhooks']->install(efakturaFresh($this->s, $this->connection), $first['url']);
    $this->fake->addWebhook(FakeEfaktura::ORG, $first['url'], ['peppol.*']);
    $stuck = end($this->fake->state()->organizations[FakeEfaktura::ORG]['webhooks'])['id'];
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::serverError(503), 'DELETE', '/v1/agent/webhooks/*', 1000);
    [$code, $out] = efakturaRun($install, ['connection' => $this->connection->id(), '--url' => 'https://shop.example.test'], $this->s['connections'], $this->s['webhooks']);
    $flagged = efakturaFresh($this->s, $this->connection)->config()['webhook'];
    $this->fake->clearFaults();
    $early = $this->s['poller']->run(efakturaFresh($this->s, $this->connection));
    efakturaTravel($this->fake, 3600);
    $due = $this->s['poller']->due(efakturaFresh($this->s, $this->connection));
    $retried = $this->s['poller']->run(efakturaFresh($this->s, $this->connection));
    $after = efakturaFresh($this->s, $this->connection)->config()['webhook'];

    expect($kept)->toMatchArray(['id' => $first['id'], 'created' => false, 'removed' => [$orphan]])
        ->and($kept)->not->toHaveKey('cleanup_pending')
        ->and($code)->toBe(0)
        ->and($out)->toContain('installed already')
        ->and($out)->toContain('could not be removed yet')
        ->and($flagged['cleanup_pending'])->toBeTrue()
        ->and($early)->not->toHaveKey('webhook_cleanup')
        ->and($due)->toBeTrue()
        ->and($retried['webhook_cleanup'])->toBe('done')
        ->and($after)->not->toHaveKey('cleanup_pending')
        ->and(array_column($this->fake->organization(FakeEfaktura::ORG)['webhooks'], 'id'))->toBe([$first['id']])
        ->and($stuck)->not->toBe($first['id']);
});

it('backs a poll cleanup off for an hour while a stopped rotation holds it, and while another run holds the lease', function () {
    $first = efakturaInstallWebhook($this->s);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::serverError(503), 'GET', '/v1/agent/webhooks', 1000);
    $this->s['webhooks']->install(efakturaFresh($this->s, $this->connection), $first['url']);
    $this->fake->clearFaults();
    $crashing = new \Elcreator\aFinaEfaktura\Inbound\Webhooks($this->s['repo'], $this->s['clients'], $this->s['clock'],
        static fn (string $phase) => $phase === 'created_next' ? throw new \RuntimeException('stopped') : null);
    efakturaCatch(fn () => $crashing->rotate(efakturaFresh($this->s, $this->connection)));
    efakturaTravel($this->fake, 3600);

    $due = $this->s['poller']->due(efakturaFresh($this->s, $this->connection));
    $receipt = $this->s['poller']->run(efakturaFresh($this->s, $this->connection));
    $after = $this->s['poller']->due(efakturaFresh($this->s, $this->connection));
    efakturaTravel($this->fake, 3600);
    $lease = (new \Elcreator\aFinaEfaktura\Support\Leases($this->s['clock']))->acquire('webhooks:' . $this->connection->id(), 600);
    $busy = $this->s['poller']->due(efakturaFresh($this->s, $this->connection));
    $install = new \Elcreator\aFinaEfaktura\Console\WebhooksInstallCommand();
    $install->setLaravel(\Illuminate\Container\Container::getInstance());
    [$code, $out] = efakturaRun($install, ['connection' => $this->connection->id(), '--url' => 'https://shop.example.test'], $this->s['connections'], $this->s['webhooks']);

    expect([$due, $receipt['webhook_cleanup'], $after, $busy])->toBe([true, 'pending', false, false])
        ->and($lease)->toBeString()
        ->and($code)->toBe(1)
        ->and($out)->toContain('webhook change for this connection is in progress');
});

it('clears a pending cleanup on the next install or rotation run', function (bool $byRotation) {
    $first = efakturaInstallWebhook($this->s);
    $this->fake->addWebhook(FakeEfaktura::ORG, $first['url'], ['peppol.*']);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::serverError(503), 'GET', '/v1/agent/webhooks', 1000);
    $pending = $this->s['webhooks']->install(efakturaFresh($this->s, $this->connection), $first['url']);
    $this->fake->clearFaults();

    $byRotation ? $this->s['webhooks']->rotate(efakturaFresh($this->s, $this->connection)) : $this->s['webhooks']->install(efakturaFresh($this->s, $this->connection), $first['url']);
    $after = efakturaFresh($this->s, $this->connection)->config()['webhook'];

    expect($pending)->toMatchArray(['created' => false, 'cleanup_pending' => true])
        ->and($after)->not->toHaveKey('cleanup_pending')
        ->and(array_column($this->fake->organization(FakeEfaktura::ORG)['webhooks'], 'id'))->toBe([$after['id']]);
})->with(['install' => [false], 'rotation' => [true]]);

it('takes a 404 on deleting the old endpoint as deleted when a rotation goes on', function () {
    $install = efakturaInstallWebhook($this->s);
    $crashing = new \Elcreator\aFinaEfaktura\Inbound\Webhooks($this->s['repo'], $this->s['clients'], $this->s['clock'],
        static fn (string $phase) => $phase === 'promoted' ? throw new \RuntimeException('stopped') : null);
    efakturaCatch(fn () => $crashing->rotate(efakturaFresh($this->s, $this->connection)));
    $this->s['clients']->forConnection($this->connection)->delete('webhooks/' . rawurlencode($install['id']));

    $done = $this->s['webhooks']->rotate(efakturaFresh($this->s, $this->connection));

    expect($done['previous'])->toBe($install['id'])
        ->and(array_column($this->fake->organization(FakeEfaktura::ORG)['webhooks'], 'id'))->toBe([$done['id']])
        ->and(efakturaFresh($this->s, $this->connection)->config()['webhook']['rotation']['phase'])->toBe('done');
});

// ---- Verifier ------------------------------------------------------------------------------------------------

it('verifies HMAC over t.body, takes X-Webhook-Id as the event id, and leaves the replay window to its own age check', function () {
    efakturaInstallWebhook($this->s);

    $verified = $this->s['verifier']->verify(($this->sign)(($this->body)()), efakturaFresh($this->s, $this->connection));

    expect($verified)->toEqual(new VerifiedWebhook('test', 'peppol.document.sent', 'whd-x1'))
        ->and($this->events)->toBe([]);
});

it('refuses with its own event: no secret, malformed, wrong signature, too old, ahead, other organisation, other mode', function () {
    $refuse = fn (WebhookRequest $r) => efakturaCatch(fn () => $this->s['verifier']->verify($r, efakturaFresh($this->s, $this->connection)));
    $none = $refuse(($this->sign)(($this->body)(), null, 'x'));
    efakturaInstallWebhook($this->s);
    $now = $this->fake->now()->getTimestamp();
    $raw = (string) json_encode(($this->body)());

    $malformed = $refuse(new WebhookRequest($raw, ['x-webhook-signature' => 'sha256=abc']));
    $wrong = $refuse(($this->sign)(($this->body)(), null, 'another-secret'));
    $old = $refuse(($this->sign)(($this->body)(), $now - 72 * 3600 - 1));
    $ahead = $refuse(($this->sign)(($this->body)(), $now + 301));
    $org = $refuse(($this->sign)(($this->body)(['orgId' => FakeEfaktura::ORG_FOREIGN])));
    $noOrg = $refuse(($this->sign)(['event' => 'peppol.document.sent', 'data' => ['mode' => 'test']]));
    $live = $refuse(($this->sign)(($this->body)(['mode' => 'live'])));
    $missing = $refuse(($this->sign)(['event' => 'peppol.document.sent', 'data' => ['orgId' => FakeEfaktura::ORG]]));

    expect([$none, $malformed, $wrong, $old, $ahead, $org, $noOrg, $live, $missing])->each->toBeInstanceOf(WebhookRejectedException::class)
        ->and(array_column($this->events, 'reason'))->toBe(['no_secret', 'malformed', 'signature', 'stale', 'stale', 'organization', 'organization', 'environment', 'environment'])
        ->and($this->events[0])->toHaveKeys(['route', 'provider', 'connection_public_id', 'reason', 'ip', 'at'])
        ->and($this->events[0]['route'])->toBe('afina/webhooks/{publicId}')
        ->and(json_encode($this->events))->not->toContain(($this->secret)());
});

it('takes a retry with its first signature within webhooks.max_age_hours, and the IP of a refusal from the request only', function () {
    efakturaInstallWebhook($this->s);
    $app = \Illuminate\Container\Container::getInstance();
    $app->instance('request', \Illuminate\Http\Request::create('/afina/webhooks/x', 'POST', server: ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1']));
    $request = ($this->sign)(($this->body)());

    efakturaTravel($this->fake, 60 * 3600);
    $retry = $this->s['verifier']->verify($request, efakturaFresh($this->s, $this->connection));
    efakturaCatch(fn () => $this->s['verifier']->verify(($this->sign)(($this->body)(), null, 'x'), efakturaFresh($this->s, $this->connection)));

    expect($retry->eventId)->toBe('whd-x1')
        ->and($this->events[0]['ip'])->toBe('203.0.113.7');
});

it('reads the signature header strictly and the mode as test only when it says so', function () {
    $hex = str_repeat('a', 64);

    expect(WebhookVerifier::parse("t=1,v1={$hex}"))->toBe(['1', [$hex]])
        ->and(WebhookVerifier::parse("t=1,v0=zz,v1={$hex},v1=" . str_repeat('b', 64)))->toBe(['1', [$hex, str_repeat('b', 64)]])
        ->and(WebhookVerifier::parse("t=1,t=2,v1={$hex}"))->toBeNull()
        ->and(WebhookVerifier::parse("v1={$hex}"))->toBeNull()
        ->and(WebhookVerifier::parse('t=1,v1=short'))->toBeNull()
        ->and(WebhookVerifier::parse('t=1' . str_repeat(",v1={$hex}", 6)))->toBeNull()
        ->and(WebhookVerifier::environment(['mode' => 'TEST']))->toBe('test')
        ->and(WebhookVerifier::environment(['mode' => 'production']))->toBe('live')
        ->and(WebhookVerifier::environment([], 'test'))->toBe('test')
        ->and(WebhookVerifier::eventId(str_repeat('k', 300)))->toBe('k-' . hash('sha256', str_repeat('k', 300)))
        ->and(WebhookVerifier::eventId(' '))->toBeNull();
});

it('serves the kernel webhook route the edge bypass already lists', function () {
    expect(EdgeBypass::ROUTES)->toContain(WebhookVerifier::ROUTE_TEMPLATE)
        ->and((new EdgeBypass('/'))()['paths'])->toContain('/afina/webhooks/*')
        ->and((new EdgeBypass('/'))()['waf_skip'])->toBeTrue();
});

// ---- Statuses through webhooks ---------------------------------------------------------------------------------

it('confirms SENT, then the delivery with its message id and evidence, then the report, all from signed webhooks', function () {
    efakturaInstallWebhook($this->s);
    [$invoiceId, $documentId] = ($this->send)();

    $this->fake->tick();
    $sent = efakturaPump($this->fake, $this->s);
    efakturaWork($this->s);
    $afterSent = ($this->document)($documentId);
    efakturaTravel($this->fake, 60);
    $this->fake->tick();
    $delivered = efakturaPump($this->fake, $this->s);
    efakturaWork($this->s);
    $afterDelivery = ($this->document)($documentId);
    ($this->settle)(3600);
    $document = ($this->document)($documentId);
    $row = $this->s['sent']->find($this->connection->id(), $invoiceId);
    $evidence = array_values(array_filter($document->files, static fn (DocumentFile $f) => $f->role === DocumentFile::DELIVERY_EVIDENCE));

    expect(array_map(static fn ($r) => $r->status, [...$sent, ...$delivered]))->each->toBeLessThan(300)
        ->and($afterSent->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::ACCEPTED)
        ->and($afterSent->original())->not->toBeNull()
        ->and($afterDelivery->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::DELIVERED)
        ->and($document->identifiers['peppol_message_id'] ?? null)->toBe(FakeWebhooks::messageId($invoiceId))
        ->and($document->status(DocumentStatus::REPORTING))->toBe('reported')
        ->and($evidence)->toHaveCount(2)
        ->and($row->evidence)->toBe(SentDocuments::EVIDENCE_DELIVERED)
        ->and($row->settled_at)->not->toBeNull()
        ->and($row->next_poll_at)->toBeNull()
        ->and($row->reporting)->toBe('reported')
        ->and(DB::table(InboundFacts::TABLE)->whereNull('applied_at')->count())->toBe(0);
});

it('applies the facts by their own time, whatever order they arrive in, and a repeated delivery once', function () {
    efakturaInstallWebhook($this->s);
    [$invoiceId, $documentId] = ($this->send)();
    ($this->settle)();
    $connection = efakturaFresh($this->s, $this->connection);
    $report = ($this->body)(['invoiceId' => $invoiceId], 'peppol.document.fs_report_rejected');
    $report['timestamp'] = '2026-12-08T12:00:00.000Z';
    $earlier = ($this->body)(['invoiceId' => $invoiceId], 'peppol.document.fs_report_submitted');
    $earlier['timestamp'] = '2026-12-08T11:00:00.000Z';

    $first = $this->s['intake']->handle($connection->publicId(), ($this->sign)($report, null, null, 'whd-r2'));
    $second = $this->s['intake']->handle($connection->publicId(), ($this->sign)($earlier, null, null, 'whd-r1'));
    $repeat = $this->s['intake']->handle($connection->publicId(), ($this->sign)($report, null, null, 'whd-r2'));
    efakturaWork($this->s);
    $document = ($this->document)($documentId);
    $reviews = DB::table('efaktura_reviews')->where('code', ReviewRequired::REPORT_REJECTED)->get();

    expect([$first->status, $second->status, $repeat->status])->each->toBeLessThan(300)
        ->and($document->status(DocumentStatus::REPORTING))->toBe('rejected')
        ->and($reviews)->toHaveCount(1)
        ->and(DB::table(InboundFacts::TABLE)->where('kind', InboundFacts::REPORTING)->count())->toBe(2);
});

it('runs the invoice job once more when an event comes while it runs, so nothing is lost', function () {
    efakturaInstallWebhook($this->s);
    [$invoiceId, $documentId] = ($this->send)();
    $this->fake->tick();
    efakturaPump($this->fake, $this->s);
    $connection = efakturaFresh($this->s, $this->connection);
    $posted = false;
    $reads = 0;
    // The PDF is read after the job's transaction: an event then is applied only by the run the kernel adds.
    $this->fake->route('GET', '/invoices/{id}/pdf', function () use (&$posted, &$reads, $connection, $invoiceId) {
        $reads++;

        if (!$posted) {
            $posted = true;
            $body = ($this->body)(['invoiceId' => $invoiceId], 'peppol.document.fs_report_accepted');
            $this->s['intake']->handle($connection->publicId(), ($this->sign)($body, null, null, 'whd-during'));
        }

        return \Elcreator\aFinaEfaktura\Testing\FakeResponse::error(404, 'NOT_FOUND', 'Not yet.');
    });

    efakturaWork($this->s);

    expect($posted)->toBeTrue()
        ->and($reads)->toBeGreaterThanOrEqual(2)
        ->and(($this->document)($documentId)->status(DocumentStatus::REPORTING))->toBe('reported')
        ->and(DB::table(InboundFacts::TABLE)->whereNull('applied_at')->count())->toBe(0);
});

it('takes no delivery without the access point message id and makes up no time for a fact', function () {
    efakturaInstallWebhook($this->s);
    [$invoiceId, $documentId] = ($this->send)();
    ($this->settle)();
    $connection = efakturaFresh($this->s, $this->connection);
    $noTime = ($this->body)(['invoiceId' => $invoiceId, 'messageId' => 'm-1'], 'peppol.document.delivered');
    unset($noTime['timestamp']);

    $this->s['intake']->handle($connection->publicId(), ($this->sign)(($this->body)(['invoiceId' => $invoiceId], 'peppol.document.delivered'), null, null, 'whd-d1'));
    $this->s['intake']->handle($connection->publicId(), ($this->sign)($noTime, null, null, 'whd-d2'));
    efakturaWork($this->s);

    expect(($this->document)($documentId)->status(DocumentStatus::DELIVERY))->not->toBe(DocumentStatus::DELIVERED)
        ->and(DB::table(InboundFacts::TABLE)->where('kind', InboundFacts::DELIVERED)->count())->toBe(0);
});

it('raises DOCUMENT_CHANGED_AFTER_ISSUE for a delivery under another message id than the one kept', function () {
    efakturaInstallWebhook($this->s);
    [$invoiceId, $documentId] = ($this->send)();
    ($this->settle)();
    ($this->settle)(60);
    $other = ($this->body)(['invoiceId' => $invoiceId, 'messageId' => 'as4-other@ap.example.test'], 'peppol.document.delivered');
    $other['timestamp'] = '2026-12-08T10:05:00.000Z';

    $this->s['intake']->handle(efakturaFresh($this->s, $this->connection)->publicId(), ($this->sign)($other, null, null, 'whd-other'));
    efakturaWork($this->s);

    expect(($this->document)($documentId)->identifiers['peppol_message_id'])->toBe(FakeWebhooks::messageId($invoiceId))
        ->and(DB::table('efaktura_reviews')->where('code', ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE)->count())->toBe(1);
});

it('marks the delivery of a confirmed send failed with a review on peppol.document.failed', function () {
    efakturaInstallWebhook($this->s);
    [$invoiceId, $documentId] = ($this->send)();
    ($this->settle)();
    $failed = ($this->body)(['invoiceId' => $invoiceId, 'error' => ['code' => 'DELIVERY_FAILED', 'message' => 'AS4 timeout']], 'peppol.document.failed');
    $failed['timestamp'] = '2026-12-08T10:10:00.000Z';

    $this->s['intake']->handle(efakturaFresh($this->s, $this->connection)->publicId(), ($this->sign)($failed, null, null, 'whd-f1'));
    efakturaWork($this->s);
    $document = ($this->document)($documentId);

    expect($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::FAILED)
        ->and($document->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::ACCEPTED)
        ->and(DB::table('efaktura_reviews')->where('code', ReviewRequired::PEPPOL_DELIVERY_FAILED)->value('details'))->toContain('DELIVERY_FAILED');
});

it('acknowledges events of invoices the package did not issue, and unknown events, without a job', function () {
    efakturaInstallWebhook($this->s);
    $connection = efakturaFresh($this->s, $this->connection);

    $foreign = $this->s['intake']->handle($connection->publicId(), ($this->sign)(($this->body)(['invoiceId' => 'not-ours-1']), null, null, 'whd-n1'));
    $other = $this->s['intake']->handle($connection->publicId(), ($this->sign)(($this->body)([], 'organization.updated'), null, null, 'whd-n2'));
    $broken = $this->s['intake']->handle($connection->publicId(), ($this->sign)(['data' => ['orgId' => FakeEfaktura::ORG, 'mode' => 'test']], null, null, 'whd-n3'));

    expect([$foreign->status, $other->status, $broken->status])->each->toBe(200)
        ->and(DB::table('afina_webhook_receipts')->where('state', 'quarantined')->count())->toBe(1)
        ->and(($this->jobs)())->toHaveCount(0);
});

// ---- Participant -----------------------------------------------------------------------------------------------

it('flags the participant from participant.failed after the dead and beef tokens, checks the connection, and clears on activation', function () {
    efakturaInstallWebhook($this->s);
    $enroll = fn (string $token) => efakturaFake($this->fake, 'POST', 'peppol/enroll', ['verificationTokenHex' => $token]);

    $enroll(FakeEfaktura::ENROLL_INVALID);
    efakturaPump($this->fake, $this->s);
    efakturaWork($this->s);
    $failed = $this->s['flags']->at($this->connection->id(), ConnectionFlags::PARTICIPANT_FAILED);
    $enroll(FakeEfaktura::ENROLL_HELD_ELSEWHERE);
    efakturaTravel($this->fake, 1);
    efakturaPump($this->fake, $this->s);
    efakturaWork($this->s);
    $held = [$this->s['flags']->at($this->connection->id(), ConnectionFlags::PARTICIPANT_FAILED), $this->s['flags']->at($this->connection->id(), ConnectionFlags::PARTICIPANT_SEND_ONLY)];
    $enroll('00000000000000aa');
    efakturaTravel($this->fake, 1);
    efakturaPump($this->fake, $this->s);
    efakturaWork($this->s);

    expect($failed)->not->toBeNull()
        ->and($held[0])->toBeNull()
        ->and($held[1])->not->toBeNull()
        ->and(count($this->s['checks']))->toBe(3)
        ->and($this->s['flags']->at($this->connection->id(), ConnectionFlags::PARTICIPANT_SEND_ONLY))->toBeNull();
});

it('reports participant_failed in the connection check while the flag is set', function () {
    $this->s['flags']->set($this->connection->id(), ConnectionFlags::PARTICIPANT_FAILED);

    $saved = $this->s['manager']->test($this->connection->id());

    expect($saved->check->status)->toBe('degraded')
        ->and($saved->check->message)->toContain('participant_failed');
});

// ---- Fake ------------------------------------------------------------------------------------------------------

it('sends nothing without an endpoint, and sandbox events only to endpoints marked test', function () {
    [$invoiceId] = ($this->send)();
    $this->fake->tick();
    $none = $this->fake->deliveries();
    $this->fake->addWebhook(FakeEfaktura::ORG, 'https://shop.example.test/hook', ['*']);
    $this->fake->webhooks()->reported(FakeEfaktura::ORG, $invoiceId);
    $unflagged = $this->fake->deliveries();
    $this->fake->switch('webhook_test_flag_required', false);
    $this->fake->state()->organizations[FakeEfaktura::ORG]['webhooks'][0]['secret'] = 'whsec_x';
    $this->fake->webhooks()->reported(FakeEfaktura::ORG, $invoiceId, 'rejected');

    expect($none)->toBe([])
        ->and($unflagged)->toBe([])
        ->and($this->fake->deliveries())->toHaveCount(1)
        ->and(json_decode($this->fake->deliveries()[0]['body'], true)['event'])->toBe('peppol.document.fs_report_rejected')
        ->and(json_decode($this->fake->deliveries()[0]['body'], true)['data'])->toMatchArray(['orgId' => FakeEfaktura::ORG, 'mode' => 'test', 'invoiceId' => $invoiceId]);
});

it('keeps the first signature of a redelivery unless webhook_resign_retries, and masks webhook secrets in its journal', function () {
    efakturaInstallWebhook($this->s);
    $this->fake->webhooks()->participant(FakeEfaktura::ORG, 'participant.activated');
    $first = $this->fake->deliveries()[0];
    efakturaTravel($this->fake, 600);

    $kept = $this->fake->webhooks()->redeliver($first['id']);
    $this->fake->switch('webhook_resign_retries');
    $resigned = $this->fake->webhooks()->redeliver($first['id']);

    expect($kept['headers'][FakeWebhooks::SIGNATURE])->toBe($first['headers'][FakeWebhooks::SIGNATURE])
        ->and($resigned['headers'][FakeWebhooks::SIGNATURE])->not->toBe($first['headers'][FakeWebhooks::SIGNATURE])
        ->and($resigned['attempts'])->toBe(3)
        ->and($this->fake->knownSecrets())->toContain(($this->secret)());
});

it('installs and rotates from the console without printing a secret, and refuses an http site URL', function () {
    $install = new \Elcreator\aFinaEfaktura\Console\WebhooksInstallCommand();
    $install->setLaravel(\Illuminate\Container\Container::getInstance());
    $rotate = new \Elcreator\aFinaEfaktura\Console\WebhooksRotateCommand();
    $rotate->setLaravel(\Illuminate\Container\Container::getInstance());

    [$refused, $http] = efakturaRun($install, ['connection' => $this->connection->id(), '--url' => 'http://shop.example.test'], $this->s['connections'], $this->s['webhooks']);
    [$notYet] = efakturaRun($rotate, ['connection' => $this->connection->id()], $this->s['connections'], $this->s['webhooks']);
    [$code, $out] = efakturaRun($install, ['connection' => $this->connection->id(), '--url' => 'https://shop.example.test'], $this->s['connections'], $this->s['webhooks']);
    $first = ($this->secret)();
    [$rotated, $rotateOut] = efakturaRun($rotate, ['connection' => $this->connection->id()], $this->s['connections'], $this->s['webhooks']);

    expect([$refused, $notYet, $code, $rotated])->toBe([1, 1, 0, 0])
        ->and($http)->toContain('https')
        ->and($out)->toContain('Created efaktura.sk webhook')
        ->and($out . $rotateOut)->not->toContain($first)
        ->and($rotateOut)->not->toContain(($this->secret)())
        ->and(($this->secret)())->not->toBe($first);
});

it('takes a buyer outside Peppol from peppol.document.failed after SENT: the discovery check and PEPPOL_NO_RECIPIENT', function () {
    efakturaInstallWebhook($this->s);
    [$invoiceId, $documentId] = ($this->send)();
    ($this->settle)();
    $failed = ($this->body)(['invoiceId' => $invoiceId, 'error' => ['code' => 'RECEIVER_NOT_REGISTERED', 'message' => 'Príjemca nie je registrovaný v sieti Peppol.']], 'peppol.document.failed');

    $this->s['intake']->handle(efakturaFresh($this->s, $this->connection)->publicId(), ($this->sign)($failed, null, null, 'whd-nr'));
    efakturaWork($this->s);

    expect(($this->document)($documentId)->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::FAILED)
        ->and(DB::table('efaktura_reviews')->where('code', ReviewRequired::PEPPOL_NO_RECIPIENT)->count())->toBe(1)
        ->and(DB::table('efaktura_reviews')->where('code', ReviewRequired::PEPPOL_DELIVERY_FAILED)->count())->toBe(0);
});

it('reports a send that ends in ERROR once, though the failed webhook comes too', function (string $message, string $code, ?string $delivery) {
    efakturaInstallWebhook($this->s);
    [$invoiceId, $documentId] = ($this->send)();
    $this->fake->peppolError($invoiceId, $message);

    ($this->settle)();
    ($this->settle)(600);
    $document = ($this->document)($documentId);

    expect(DB::table('efaktura_reviews')->pluck('code')->all())->toBe([$code])
        ->and($document->status(DocumentStatus::DELIVERY))->toBe($delivery)
        ->and(DB::table(InboundFacts::TABLE)->where('kind', InboundFacts::DELIVERY_FAILED)->whereNull('applied_at')->count())->toBe(0);
})->with([
    'send failed' => ['AS4 handshake refused', ReviewRequired::PEPPOL_SEND_FAILED, null],
    'buyer outside Peppol' => ['RECEIVER_NOT_REGISTERED: Príjemca nie je registrovaný v sieti Peppol.', ReviewRequired::PEPPOL_NO_RECIPIENT, DocumentStatus::FAILED],
]);

it('applies the kernel replay window to the signed time only with webhooks.trust_signed_at, a redelivery of a receipt passing', function () {
    $this->s = efakturaInbound($this->fake, ['webhooks' => ['trust_signed_at' => true]]);
    efakturaInstallWebhook($this->s);
    $publicId = efakturaFresh($this->s, $this->connection)->publicId();
    $now = $this->fake->now()->getTimestamp();

    $late = $this->s['intake']->handle($publicId, ($this->sign)(($this->body)([], 'participant.activated'), $now - 301, null, 'whd-late'));
    $first = ($this->sign)(($this->body)([], 'participant.activated'), $now, null, 'whd-on-time');
    $accepted = $this->s['intake']->handle($publicId, $first);
    efakturaTravel($this->fake, 400);
    $again = $this->s['intake']->handle($publicId, new WebhookRequest($first->rawBody, $first->headers, $this->fake->now()));

    expect($late->status)->toBe(400)
        ->and($accepted->body)->toBe(['status' => 'accepted'])
        ->and($again->status)->toBe(200)
        ->and($again->body)->toBe(['status' => 'duplicate']);
});

it('sets the participant deactivated, and clears the flags on reception moved for the snapshot to tell', function () {
    efakturaInstallWebhook($this->s);
    $emit = function (string $event): void {
        efakturaTravel($this->fake, 1);
        $this->fake->webhooks()->participant(FakeEfaktura::ORG, $event);
        efakturaPump($this->fake, $this->s);
        efakturaWork($this->s);
    };

    $emit('participant.deactivated');
    $deactivated = $this->s['flags']->at($this->connection->id(), ConnectionFlags::PARTICIPANT_DEACTIVATED);
    $check = $this->s['manager']->test($this->connection->id())->check;
    $emit('participant.reception_moved');

    expect($deactivated)->not->toBeNull()
        ->and($check->message)->toContain('peppol_inactive')
        ->and(array_filter(array_map(fn ($f) => $this->s['flags']->at($this->connection->id(), $f), ConnectionFlags::PARTICIPANT)))->toBe([]);
});

it('stores a review with the facts it comes from: a failed review leaves the fact to the retry, which raises it once', function () {
    efakturaInstallWebhook($this->s);
    [$invoiceId, $documentId] = ($this->send)();
    ($this->settle)();
    $connection = efakturaFresh($this->s, $this->connection);
    $report = ($this->body)(['invoiceId' => $invoiceId], 'peppol.document.fs_report_rejected');
    // The review cannot be stored while its table is away.
    \Illuminate\Support\Facades\Schema::rename('efaktura_reviews', 'efaktura_reviews_away');

    $this->s['intake']->handle($connection->publicId(), ($this->sign)($report, null, null, 'whd-r1'));
    efakturaWork($this->s, 1);
    $pending = DB::table(InboundFacts::TABLE)->whereNull('applied_at')->count();
    $during = ($this->document)($documentId)->status(DocumentStatus::REPORTING);
    \Illuminate\Support\Facades\Schema::rename('efaktura_reviews_away', 'efaktura_reviews');
    efakturaTravel($this->fake, 3600);
    efakturaWork($this->s);
    efakturaTravel($this->fake, 3600);
    efakturaWork($this->s);
    $reviews = DB::table('efaktura_reviews')->where('code', ReviewRequired::REPORT_REJECTED)->get();

    expect($pending)->toBe(1)
        ->and($during)->not->toBe('rejected')
        ->and($reviews)->toHaveCount(1)
        ->and((int) $reviews[0]->count)->toBe(1)
        ->and(($this->document)($documentId)->status(DocumentStatus::REPORTING))->toBe('rejected')
        ->and(DB::table(InboundFacts::TABLE)->whereNull('applied_at')->count())->toBe(0);
});

it('keeps two deliveries of the same time under different message ids, so their conflict raises DOCUMENT_CHANGED_AFTER_ISSUE', function () {
    efakturaInstallWebhook($this->s);
    [$invoiceId, $documentId] = ($this->send)();
    ($this->settle)();
    ($this->settle)(60);
    $kept = DB::table(InboundFacts::TABLE)->where('kind', InboundFacts::DELIVERED)->first();
    // Another access point message at the very same provider time.
    $other = ($this->body)(['invoiceId' => $invoiceId, 'messageId' => 'as4-other@ap.example.test'], 'peppol.document.delivered');
    $other['timestamp'] = $kept->occurred_at;
    $connection = efakturaFresh($this->s, $this->connection);

    $this->s['intake']->handle($connection->publicId(), ($this->sign)($other, null, null, 'whd-other'));
    $this->s['intake']->handle($connection->publicId(), ($this->sign)($other, null, null, 'whd-other-again'));
    efakturaWork($this->s);

    expect(DB::table(InboundFacts::TABLE)->where('kind', InboundFacts::DELIVERED)->pluck('message_id')->all())
        ->toEqualCanonicalizing([FakeWebhooks::messageId($invoiceId), 'as4-other@ap.example.test'])
        ->and(($this->document)($documentId)->identifiers['peppol_message_id'] ?? null)->toBe(FakeWebhooks::messageId($invoiceId))
        ->and(DB::table('efaktura_reviews')->where('code', ReviewRequired::DOCUMENT_CHANGED_AFTER_ISSUE)->count())->toBe(1);
});

it('names a fact by its content, or by the provider event id with webhooks.event_identity', function () {
    $content = new InboundFacts();
    $byEvent = new InboundFacts(null, true);
    $fact = ['inv-1', InboundFacts::REPORTING, 'reported', '2026-12-08T10:00:00.000Z', null];

    expect($content->identity(...$fact, eventId: 'whd-1'))->toBe($content->identity(...$fact, eventId: 'ev-000001'))
        ->and($content->identity('inv-1', InboundFacts::DELIVERED, 'delivered', '2026-12-08T10:00:00.000Z', 'as4-a', null))
        ->not->toBe($content->identity('inv-1', InboundFacts::DELIVERED, 'delivered', '2026-12-08T10:00:00.000Z', 'as4-b', null))
        ->and($byEvent->identity(...$fact, eventId: 'whd-1'))->not->toBe($byEvent->identity(...$fact, eventId: 'ev-000001'))
        ->and($byEvent->identity(...$fact, eventId: null))->toBe($content->identity(...$fact, eventId: null));
});

it('subscribes to every event the processor handles, the reports in both spellings', function () {
    $handled = [...WebhookEvents::DOCUMENTS, ...array_keys(WebhookEvents::REPORTS), ...WebhookEvents::PARTICIPANTS];

    expect(array_diff($handled, WebhookEvents::SUBSCRIBED))->toBe([])
        ->and(array_filter(WebhookEvents::SUBSCRIBED, static fn (string $e) => !WebhookEvents::document($e) && !WebhookEvents::participant($e)))->toBe([])
        ->and(WebhookEvents::SUBSCRIBED)->toContain('peppol.document.fs_report_submitted', 'peppol.document.fs_report_failed', 'fs_report.submitted', 'fs_report.failed');
});

it('replaces an endpoint subscribed to an older event list on install, and takes the report events it then gets', function () {
    efakturaInstallWebhook($this->s);
    $connection = efakturaFresh($this->s, $this->connection);
    $stored = $connection->config()['webhook'];
    // As an earlier version installed it: without the submitted and failed reports.
    $old = ['peppol.document.sent', 'peppol.document.delivered', 'peppol.document.fs_report_accepted', 'peppol.document.fs_report_rejected'];
    $this->fake->state()->organizations[FakeEfaktura::ORG]['webhooks'][0]['events'] = $old;
    $this->s['repo']->upsert(new \Elcreator\aFina\Connections\ConnectionChange($connection->provider(), $connection->type(), $connection->environment(), $connection->accountKey(),
        $connection->status(), array_replace($connection->config(), ['webhook' => ['events' => $old] + $stored]), $connection->configRevision(), $connection->configKey()));

    $result = $this->s['webhooks']->install(efakturaFresh($this->s, $this->connection), $stored['url']);
    $again = $this->s['webhooks']->install(efakturaFresh($this->s, $this->connection), $stored['url']);
    $hooks = $this->fake->organization(FakeEfaktura::ORG)['webhooks'];

    $this->fake->switch('fs_report_outcome', 'failed');
    [$invoiceId, $documentId] = ($this->send)();
    ($this->settle)();
    ($this->settle)(3600);

    expect($result)->toMatchArray(['created' => true, 'resubscribed' => true, 'removed' => [$stored['id']]])
        ->and($again['created'])->toBeFalse()
        ->and(array_column($hooks, 'id'))->toBe([$result['id']])
        ->and($hooks[0]['events'])->toBe(WebhookEvents::SUBSCRIBED)
        ->and(efakturaFresh($this->s, $this->connection)->config()['webhook']['events'])->toBe(WebhookEvents::SUBSCRIBED)
        ->and(($this->document)($documentId)->status(DocumentStatus::REPORTING))->toBe('failed');
});

it('keeps a newer delivery when an older failure arrives after it: the fact is stale, the buyer stays registered', function (string $code, string $review) {
    efakturaInstallWebhook($this->s);
    $this->fake->switch('peppol_deliver_seconds', null);
    [$invoiceId, $documentId] = ($this->send)();
    ($this->settle)();
    $connection = efakturaFresh($this->s, $this->connection);
    $delivered = ($this->body)(['invoiceId' => $invoiceId, 'messageId' => FakeWebhooks::messageId($invoiceId)], 'peppol.document.delivered');
    $delivered['timestamp'] = '2026-12-08T10:20:00.000Z';
    $failed = ($this->body)(['invoiceId' => $invoiceId, 'error' => ['code' => $code, 'message' => 'Doručenie zlyhalo.']], 'peppol.document.failed');
    $failed['timestamp'] = '2026-12-08T10:10:00.000Z';

    $this->s['intake']->handle($connection->publicId(), ($this->sign)($delivered, null, null, 'whd-t2'));
    efakturaWork($this->s);
    $this->s['intake']->handle($connection->publicId(), ($this->sign)($failed, null, null, 'whd-t1'));
    efakturaWork($this->s);
    $document = ($this->document)($documentId);
    $fact = DB::table(InboundFacts::TABLE)->where('kind', InboundFacts::DELIVERY_FAILED)->first();

    expect($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::DELIVERED)
        ->and($document->statusTimes[DocumentStatus::DELIVERY])->toStartWith('2026-12-08T10:20:00')
        ->and(array_filter($document->checks, static fn ($c) => $c->outcome === 'not_registered'))->toBe([])
        ->and($fact->applied_at)->not->toBeNull()
        ->and($fact->outcome)->toBe(InboundFacts::OUTCOME_STALE)
        ->and(DB::table('efaktura_reviews')->where('code', $review)->count())->toBe(0);
})->with([
    'buyer not registered' => ['RECEIVER_NOT_REGISTERED', ReviewRequired::PEPPOL_NO_RECIPIENT],
    'delivery failed' => ['DELIVERY_ERROR', ReviewRequired::PEPPOL_DELIVERY_FAILED],
]);

it('records a failed delivery and the recipient check at the provider time, not at the time it is applied', function () {
    efakturaInstallWebhook($this->s);
    $this->fake->switch('peppol_deliver_seconds', null);
    [$invoiceId, $documentId] = ($this->send)();
    ($this->settle)();
    $failed = ($this->body)(['invoiceId' => $invoiceId, 'error' => ['code' => 'RECEIVER_NOT_REGISTERED', 'message' => 'Príjemca nie je registrovaný v sieti Peppol.']], 'peppol.document.failed');
    $failed['timestamp'] = '2026-12-08T10:00:30.000Z';
    efakturaTravel($this->fake, 7200);

    $this->s['intake']->handle(efakturaFresh($this->s, $this->connection)->publicId(), ($this->sign)($failed, null, null, 'whd-nr-late'));
    efakturaWork($this->s);
    $document = ($this->document)($documentId);
    $checks = array_values(array_filter($document->checks, static fn ($c) => $c->outcome === 'not_registered'));

    expect($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::FAILED)
        ->and($document->statusTimes[DocumentStatus::DELIVERY])->toStartWith('2026-12-08T10:00:30')
        ->and($checks)->toHaveCount(1)
        ->and($checks[0]->at)->toStartWith('2026-12-08T10:00:30');
});

it('keeps the evidence stage at sent after a stale or conflicting delivery, and fetches the delivered stage after a valid one', function (string $case) {
    efakturaInstallWebhook($this->s);
    $this->fake->switch('peppol_deliver_seconds', null);
    [$invoiceId, $documentId] = ($this->send)();
    ($this->settle)();
    $connection = efakturaFresh($this->s, $this->connection);
    $reads = fn () => count($this->fake->calls('GET', "peppol/sent/{$invoiceId}/evidence"));
    $known = FakeWebhooks::messageId($invoiceId);

    if ($case === 'stale') {
        // The operator recorded the delivery by another channel later than the fact's time.
        $this->s['registry']->transition($documentId, new \Elcreator\aFina\Documents\StatusReport(DocumentStatus::DELIVERY, DocumentStatus::SENT, '2026-12-08T10:30:00.000Z', null, 'operator'));
        $bad = ['invoiceId' => $invoiceId, 'messageId' => $known];
    } else {
        // The message id is known already; the fact names another one.
        $this->s['registry']->amend($documentId, identifiers: ['peppol_message_id' => $known]);
        $bad = ['invoiceId' => $invoiceId, 'messageId' => 'as4-other@ap.example.test'];
    }

    $first = ($this->body)($bad, 'peppol.document.delivered');
    $first['timestamp'] = '2026-12-08T10:10:00.000Z';
    $this->s['intake']->handle($connection->publicId(), ($this->sign)($first, null, null, 'whd-bad'));
    efakturaWork($this->s);
    $after = $this->s['sent']->find($this->connection->id(), $invoiceId);
    $readsAfter = $reads();
    $valid = ($this->body)(['invoiceId' => $invoiceId, 'messageId' => $known], 'peppol.document.delivered');
    $valid['timestamp'] = '2026-12-08T10:40:00.000Z';
    $this->s['intake']->handle($connection->publicId(), ($this->sign)($valid, null, null, 'whd-valid'));
    efakturaWork($this->s);
    $row = $this->s['sent']->find($this->connection->id(), $invoiceId);

    expect($after->evidence)->toBe(SentDocuments::EVIDENCE_SENT)
        ->and($readsAfter)->toBe(1)
        ->and(($this->document)($documentId)->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::DELIVERED)
        ->and($row->evidence)->toBe(SentDocuments::EVIDENCE_DELIVERED)
        ->and($reads())->toBe(2);
})->with(['stale', 'conflicting']);
