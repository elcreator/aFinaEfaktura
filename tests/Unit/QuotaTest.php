<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The monthly budget and the guard around every request (spec §19, §20.1): counts in efaktura.sk's month,
 * plans, sends from 2027, the used-up month, long waits, and the status moves run-time refusals cause.
 */

use Elcreator\aFinaEfaktura\Account\Plans;
use Elcreator\aFinaEfaktura\Exceptions\AccountBlocked;
use Elcreator\aFinaEfaktura\Exceptions\AuthFailed;
use Elcreator\aFinaEfaktura\Exceptions\ConnectionInactive;
use Elcreator\aFinaEfaktura\Exceptions\CreditExhausted;
use Elcreator\aFinaEfaktura\Exceptions\QuotaExhausted;
use Elcreator\aFinaEfaktura\Exceptions\RateLimited;
use Elcreator\aFinaEfaktura\Quota\ConnectionFlags;
use Elcreator\aFinaEfaktura\Quota\QuotaBudget;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->fake = FakeEfaktura::seeded();
    $this->fake->addWebhook(FakeEfaktura::ORG_LIVE, 'https://shop.example.test/efaktura/webhook');
    // A fresh database with the live key connection, its creation's check calls not counted.
    $this->boot = function (array $package = []): void {
        efakturaBoot();
        efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
        $this->s = efakturaServices($this->fake, $package);
        $this->connection = efakturaKeyConnection($this->s, ['organization_id' => FakeEfaktura::ORG_LIVE, 'seller_dic' => EFAKTURA_DIC_LIVE, 'plan' => 'pro'],
            ['api_key' => FakeEfaktura::KEY_LIVE], 'live');
        $this->fake->clearJournal();
        DB::table('efaktura_quota')->delete();
    };
    $this->calls = function (int $n): void {
        for ($i = 0; $i < $n; $i++) {
            $this->s['quota']->countCall($this->connection);
        }
    };
    $this->client = fn () => $this->s['clients']->forConnection(efakturaFresh($this->s, $this->connection));
    ($this->boot)();
});

it('counts in the month of Europe/Bratislava, one row per month, from separate instances', function () {
    efakturaFreeze($this->fake, '2026-12-31T22:30:00Z');
    $other = new QuotaBudget($this->s['settings'], $this->s['flags']);
    $this->s['quota']->countCall($this->connection);
    $other->countCall($this->connection);
    $this->s['quota']->countSend($this->connection);

    expect($this->s['quota']->month($this->connection))->toBe('2026-12')
        ->and($this->s['quota']->calls($this->connection))->toBe(2);

    efakturaFreeze($this->fake, '2026-12-31T23:30:00Z');
    $this->s['quota']->countCall($this->connection);

    expect($this->s['quota']->month($this->connection))->toBe('2027-01')
        ->and($this->s['quota']->calls($this->connection))->toBe(1)
        ->and($this->s['quota']->sends($this->connection))->toBe(0)
        ->and(DB::table('efaktura_quota')->orderBy('month')->pluck('calls', 'month')->all())->toBe(['2026-12' => 2, '2027-01' => 1]);
});

it('counts every Agent API answer of a client, errors too', function () {
    ($this->client)()->get('/v1/agent/invoices');
    $this->fake->inject(Fault::error(404, 'NOT_FOUND'), 'GET', '/v1/agent/invoices/*');
    efakturaCatch(fn () => ($this->client)()->get('/v1/agent/invoices/missing'));

    expect($this->s['quota']->calls($this->connection))->toBe(2);
});

it('resumes on the first of next month at 00:05 Bratislava time', function () {
    expect($this->s['quota']->resumeAt($this->connection)->format('Y-m-d\TH:i\Z'))->toBe('2026-12-31T23:05Z');

    efakturaFreeze($this->fake, '2027-06-15T12:00:00Z');

    expect($this->s['quota']->resumeAt($this->connection)->format('Y-m-d\TH:i\Z'))->toBe('2027-06-30T22:05Z');
});

it('takes the limit from the plan, the organisation snapshot or quota.monthly', function () {
    $repo = $this->s['repo'];
    $auto = efakturaFresh($this->s, $this->connection);

    expect($this->s['quota']->limit($auto))->toBe(1000)
        ->and(Plans::resolve('auto', ['plan' => 'ultra'], 'live', $assumed))->toBe('ultra')
        ->and($assumed)->toBeFalse()
        ->and(Plans::resolve('auto', ['plan' => 'gold'], 'live', $assumed))->toBe('pro')
        ->and($assumed)->toBeTrue()
        ->and(Plans::resolve('auto', null, 'test', $assumed))->toBe('test')
        ->and($assumed)->toBeFalse()
        ->and(Plans::monthlyCalls('max'))->toBe(12000)
        ->and(Plans::monthlyCalls('partner'))->toBeNull();

    ($this->boot)(['quota' => ['monthly' => 250]]);

    expect($this->s['quota']->limit($this->connection))->toBe(250);
});

it('includes Peppol sends from 2027 by plan, free until the end of 2026', function () {
    expect(Plans::sendsIncluded('pro', '2026-12'))->toBeNull()
        ->and(Plans::sendsIncluded('pro', '2027-01'))->toBe(80)
        ->and(Plans::sendsIncluded('ultra', '2027-01'))->toBe(200)
        ->and(Plans::sendsIncluded('max', '2027-01'))->toBe(500)
        ->and(Plans::sendsIncluded('partner', '2027-01'))->toBeNull();

    for ($i = 0; $i < 81; $i++) {
        $this->s['quota']->countSend($this->connection);
    }

    expect($this->s['quota']->sendsOverPlan($this->connection))->toBeFalse();

    efakturaFreeze($this->fake, '2027-01-05T10:00:00Z');

    for ($i = 0; $i < 81; $i++) {
        $this->s['quota']->countSend($this->connection);
    }

    expect($this->s['quota']->sendsOverPlan($this->connection))->toBeTrue()
        ->and($this->s['quota']->usage($this->connection)['sends_included'])->toBe(80);
});

it('estimates the orders and the polling the month still holds', function () {
    $plan = function (string $plan) {
        $c = efakturaFresh($this->s, $this->connection);

        return $this->s['manager']->update($c->id(), $c->configRevision(), ['plan' => $plan] + $c->config())->connection;
    };

    expect($this->s['quota']->estimateOrdersLeft($plan('ultra')))->toBe(363)
        ->and($this->s['quota']->estimateOrdersLeft($plan('max')))->toBe(1090)
        ->and($this->s['quota']->estimateOrdersLeft($plan('partner')))->toBeNull();

    $this->connection = $plan('pro');
    DB::table('efaktura_quota')->delete();
    ($this->calls)(120);

    expect($this->s['quota']->estimateOrdersLeft($this->connection))->toBe(80)
        ->and($this->s['quota']->estimateOrdersLeft($this->connection, false))->toBe(293)
        ->and($this->s['quota']->pollAllowance($this->connection))->toBe(176)
        ->and($this->s['quota']->usage($this->connection))->toMatchArray(['calls' => 120, 'limit' => 1000, 'share' => 0.12, 'orders_left' => 80]);
});

it('holds business calls back when the month is used up (defer), and lets the check read', function () {
    ($this->calls)(1000);

    $e = efakturaCatch(fn () => ($this->client)()->get('/v1/agent/invoices'));
    $stored = efakturaFresh($this->s, $this->connection);

    expect($e)->toBeInstanceOf(QuotaExhausted::class)
        ->and($stored->throttledUntil()?->format('Y-m-d\TH:i\Z'))->toBe('2026-12-31T23:05Z')
        ->and($this->fake->calls())->toBe([]);

    $check = $this->s['manager']->test($this->connection->id());

    expect($check->check->checks['codes'])->toContain('quota_exhausted')
        ->and($check->connection->status())->toBe('degraded')
        ->and(efakturaAgentCalls($this->fake))->not->toBe([]);

    // Next month the throttle has run out and calls go out again.
    efakturaFreeze($this->fake, '2027-01-01T00:00:00Z');
    ($this->client)()->get('/v1/agent/invoices');

    expect($this->fake->calls('GET', '/v1/agent/invoices'))->toHaveCount(1);
});

it('keeps sending with on_exhausted=continue and warns once a day', function () {
    ($this->boot)(['quota' => ['on_exhausted' => 'continue']]);
    ($this->calls)(1000);

    ($this->client)()->get('/v1/agent/invoices');
    ($this->client)()->get('/v1/agent/invoices');
    $warnings = array_filter($this->s['logger']->records, static fn ($r) => $r['message'] === 'afinaefaktura.quota_exhausted');

    expect($this->fake->calls('GET', '/v1/agent/invoices'))->toHaveCount(2)
        ->and($warnings)->toHaveCount(1);
});

it('throttles to next month and opens one review item on API_LIMIT_EXCEEDED', function () {
    $this->fake->inject(Fault::apiLimitExceeded(), 'GET', '/v1/agent/invoices', 2);

    $e = efakturaCatch(fn () => ($this->client)()->get('/v1/agent/invoices'));
    $stored = efakturaFresh($this->s, $this->connection);
    $items = $this->s['reviews']->pending($this->connection->id());

    expect($e)->toBeInstanceOf(QuotaExhausted::class)
        ->and($stored->throttledUntil()?->format('Y-m-d\TH:i\Z'))->toBe('2026-12-31T23:05Z')
        ->and($items)->toHaveCount(1)
        ->and($items[0]->code)->toBe(ReviewQueue::QUOTA_EXHAUSTED)
        ->and($items[0]->subjectKey)->toBe('month:2026-12')
        ->and($items[0]->details)->toBe(['resume_at' => '2026-12-31T23:05:00Z']);

    // efaktura.sk's word holds over the local count (1 of 1 000) until the month ends.
    $again = efakturaCatch(fn () => ($this->client)()->get('/v1/agent/invoices'));

    expect($again)->toBeInstanceOf(QuotaExhausted::class)
        ->and($this->s['quota']->exhausted($this->connection))->toBeTrue()
        ->and($this->fake->calls('GET', '/v1/agent/invoices'))->toHaveCount(1)
        ->and($this->s['reviews']->pending($this->connection->id())[0]->count)->toBe(1);

    expect($this->s['manager']->test($this->connection->id())->check->checks['codes'])->toContain('quota_exhausted');

    efakturaFreeze($this->fake, '2027-01-01T00:00:00Z');

    expect($this->s['quota']->exhausted($this->connection))->toBeFalse();
});

it('throttles the connection on a 429 asking to wait more than 15 minutes', function () {
    $this->fake->inject(Fault::rateLimited(1800), 'GET', '/v1/agent/invoices');

    $e = efakturaCatch(fn () => ($this->client)()->get('/v1/agent/invoices'));

    expect($e)->toBeInstanceOf(RateLimited::class)
        ->and(efakturaFresh($this->s, $this->connection)->throttledUntil()?->format('Y-m-d\TH:i\Z'))->toBe('2026-12-08T10:30Z');

    $held = efakturaCatch(fn () => ($this->client)()->get('/v1/agent/invoices'));

    expect($held)->toBeInstanceOf(RateLimited::class)
        ->and($this->fake->calls('GET', '/v1/agent/invoices'))->toHaveCount(1);
});

it('moves an API key connection to needs_reauth on a refused key, with a plain reason', function () {
    $this->fake->inject(Fault::unauthorized(), 'GET', '/v1/agent/invoices');

    $e = efakturaCatch(fn () => ($this->client)()->get('/v1/agent/invoices'));
    $stored = efakturaFresh($this->s, $this->connection);

    expect($e)->toBeInstanceOf(AuthFailed::class)
        ->and($stored->status())->toBe('needs_reauth')
        ->and($stored->statusReason())->toBe('unauthorized');

    expect(efakturaCatch(fn () => ($this->client)()->get('/v1/agent/invoices')))->toBeInstanceOf(ConnectionInactive::class);
});

it('degrades on a read-only organisation and a refused credit, keeping both as flags', function () {
    $this->fake->inject(Fault::forbidden('ORG_READ_ONLY', 'Organizácia je len na čítanie.'), 'GET', '/v1/agent/invoices');
    $this->fake->inject(Fault::paymentRequired(), 'GET', '/v1/agent/invoices');

    expect(efakturaCatch(fn () => ($this->client)()->get('/v1/agent/invoices')))->toBeInstanceOf(AccountBlocked::class)
        ->and(efakturaCatch(fn () => ($this->client)()->get('/v1/agent/invoices')))->toBeInstanceOf(CreditExhausted::class);

    $stored = efakturaFresh($this->s, $this->connection);

    expect($stored->status())->toBe('degraded')
        ->and($stored->statusReason())->toBe('org_read_only')
        ->and($this->s['flags']->recent($stored->id(), ConnectionFlags::ORG_READ_ONLY))->toBeTrue()
        ->and($this->s['flags']->recent($stored->id(), ConnectionFlags::INSUFFICIENT_CREDIT))->toBeTrue();

    // A degraded connection still sends; a successful send proves the credit is back.
    ($this->client)()->get('/v1/agent/invoices');
    $this->s['quota']->countSend($stored);

    expect($this->s['flags']->at($stored->id(), ConnectionFlags::INSUFFICIENT_CREDIT))->toBeNull();
});

it('sends nothing for a paused connection, not even a health read', function () {
    $this->s['repo']->transitionStatus($this->connection->id(), 'paused', 'owner');

    expect(efakturaCatch(fn () => ($this->client)()->get('/v1/agent/invoices')))->toBeInstanceOf(ConnectionInactive::class)
        ->and(efakturaCatch(fn () => $this->s['clients']->forConnection(efakturaFresh($this->s, $this->connection), checking: true)->get('/v1/agent/organizations')))
        ->toBeInstanceOf(ConnectionInactive::class)
        ->and($this->fake->calls())->toBe([])
        ->and(efakturaFresh($this->s, $this->connection)->status())->toBe('paused');
});

it('holds the organisation and webhook reads of a business client back too; only the check client passes', function () {
    ($this->calls)(1000);

    foreach (['/v1/agent/organizations', '/v1/agent/organizations/' . FakeEfaktura::ORG_LIVE, '/v1/agent/webhooks'] as $path) {
        expect(efakturaCatch(fn () => ($this->client)()->get($path)))->toBeInstanceOf(QuotaExhausted::class);
    }

    expect($this->fake->calls())->toBe([]);

    // Next month a throttle of its own (a long 429) still holds them back.
    efakturaFreeze($this->fake, '2027-01-01T00:00:00Z');
    $this->s['repo']->throttle($this->connection->id(), new DateTimeImmutable('2027-01-01T01:00:00Z'));

    expect(efakturaCatch(fn () => ($this->client)()->get('/v1/agent/organizations')))->toBeInstanceOf(RateLimited::class)
        ->and($this->fake->calls())->toBe([]);

    $this->s['clients']->forConnection(efakturaFresh($this->s, $this->connection), checking: true)->get('/v1/agent/organizations');

    expect($this->fake->calls('GET', '/v1/agent/organizations'))->toHaveCount(1);
});

it('opens one review item when the local count uses the month up, however many calls wait', function () {
    ($this->calls)(1000);

    foreach (range(1, 3) as $ignored) {
        expect(efakturaCatch(fn () => ($this->client)()->get('/v1/agent/invoices')))->toBeInstanceOf(QuotaExhausted::class);
    }

    $items = $this->s['reviews']->pending($this->connection->id());

    expect($items)->toHaveCount(1)
        ->and($items[0]->code)->toBe(ReviewQueue::QUOTA_EXHAUSTED)
        ->and($items[0]->subjectKey)->toBe('month:2026-12')
        ->and($items[0]->count)->toBe(1)
        ->and($this->fake->calls())->toBe([]);
});
