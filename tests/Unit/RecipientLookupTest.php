<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Is the buyer on Peppol (spec §11.2, A.18): the recipient lookup, its cache, the wait while efaktura.sk cannot look
 * it up, and the fake's `GET /peppol/recipient`.
 */

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFinaEfaktura\Exceptions\AuthFailed;
use Elcreator\aFinaEfaktura\Exceptions\LookupDeferred;
use Elcreator\aFinaEfaktura\Exceptions\QuotaExhausted;
use Elcreator\aFinaEfaktura\Exceptions\RateLimited;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Http\OutcomeMapper;
use Elcreator\aFinaEfaktura\Peppol\ParticipantId;
use Elcreator\aFinaEfaktura\Peppol\RecipientLookup;
use Elcreator\aFinaEfaktura\Peppol\RecipientResult;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->services = efakturaServices($this->fake);
    $this->connection = efakturaKeyConnection($this->services);
    $this->cache = new Repository(new ArrayStore());
    $this->lookup = new RecipientLookup($this->services['clients'], $this->services['settings'], $this->cache);
    $this->buyer = ParticipantId::forBuyer(EFAKTURA_BUYER_DIC, 'test');
    $this->other = ParticipantId::forBuyer('2099000999', 'test');
    $this->lookups = fn () => count($this->fake->calls('GET', 'peppol/recipient'));
});

it('finds a registered buyer and reports one that is not', function () {
    $found = $this->lookup->lookup($this->connection, $this->buyer);
    $missing = $this->lookup->lookup($this->connection, $this->other);

    expect($found->outcome)->toBe(RecipientResult::FOUND)
        ->and($found->smlState)->toBe('registered')
        ->and($found->checkedAt->format(DATE_ATOM))->toBe('2026-12-08T10:00:00+00:00')
        ->and($missing->outcome)->toBe(RecipientResult::NOT_REGISTERED)
        ->and($this->fake->calls('GET', 'peppol/recipient')[0]->query['peppolId'] ?? null)->toBe('9915:' . EFAKTURA_BUYER_DIC);
});

it('reports the provider that holds a participant enrolled elsewhere', function () {
    efakturaFake($this->fake, 'POST', 'peppol/enroll', ['verificationTokenHex' => FakeEfaktura::ENROLL_HELD_ELSEWHERE], ['X-Organization-Id' => FakeEfaktura::ORG_NEW]);

    $result = $this->lookup->lookup($this->connection, ParticipantId::parse('9915:2099000200'));

    expect($result->outcome)->toBe(RecipientResult::FOUND)->and($result->heldBy)->toBe('other');
});

it('treats an unavailable directory, a server failure and a timeout as unknown, and never keeps them', function () {
    $this->fake->recipientLookupUnavailable();
    $unavailable = $this->lookup->lookup($this->connection, $this->buyer);
    $this->fake->recipientLookupUnavailable(false);
    $this->fake->inject(Fault::serverError(), 'GET', 'peppol/recipient', 10);
    $server = $this->lookup->lookup($this->connection, $this->buyer);
    $this->fake->clearFaults();
    $this->fake->inject(Fault::timeout(), 'GET', 'peppol/recipient', 10);
    $timeout = $this->lookup->lookup($this->connection, $this->buyer);
    $this->fake->clearFaults();
    $after = $this->lookup->lookup($this->connection, $this->buyer);

    expect([$unavailable->outcome, $server->outcome, $timeout->outcome])->toBe([RecipientResult::UNKNOWN, RecipientResult::UNKNOWN, RecipientResult::UNKNOWN])
        ->and($unavailable->reason)->toBe('lookup_unavailable')
        ->and($server->reason)->toBe('TRANSIENT')
        ->and([$after->outcome, $after->cached])->toBe([RecipientResult::FOUND, false]);
});

it('lets credentials, rate limits and quota fail as they are', function (Fault $fault, string $class) {
    $this->fake->inject($fault, 'GET', 'peppol/recipient', 10);

    expect(efakturaCatch(fn () => $this->lookup->lookup($this->connection, $this->buyer)))->toBeInstanceOf($class);
})->with([
    'refused key' => [Fault::unauthorized(), AuthFailed::class],
    'rate limit' => [Fault::rateLimited(17), RateLimited::class],
    'monthly quota' => [Fault::apiLimitExceeded(), QuotaExhausted::class],
]);

it('keeps a decided answer for 24 hours by the package clock, without the DIČ', function () {
    $first = $this->lookup->lookup($this->connection, $this->buyer);
    $second = $this->lookup->lookup($this->connection, $this->buyer);
    $stored = $this->cache->get('afinaefaktura:recipient:' . $this->connection->id() . ':' . hash('sha256', (string) $this->buyer));

    expect(($this->lookups)())->toBe(1)
        ->and([$second->outcome, $second->cached])->toBe([RecipientResult::FOUND, true])
        ->and($second->checkedAt->getTimestamp())->toBe($first->checkedAt->getTimestamp())
        ->and($stored['outcome'])->toBe('found')
        ->and(json_encode($stored))->not->toContain(EFAKTURA_BUYER_DIC);

    efakturaTravel($this->fake, RecipientLookup::TTL_SECONDS);
    $this->lookup->lookup($this->connection, $this->buyer);

    expect(($this->lookups)())->toBe(2);
});

it('asks again when fresh, and after forget', function () {
    $this->lookup->lookup($this->connection, $this->buyer);
    $this->fake->unregisterParticipant('9915:' . EFAKTURA_BUYER_DIC, '0245:' . EFAKTURA_BUYER_DIC);
    $fresh = $this->lookup->lookup($this->connection, $this->buyer, true);
    $cached = $this->lookup->lookup($this->connection, $this->buyer);
    $this->fake->registerParticipant('9915:' . EFAKTURA_BUYER_DIC);
    $this->lookup->forget($this->connection, $this->buyer);
    $forgotten = $this->lookup->lookup($this->connection, $this->buyer);

    expect([$fresh->outcome, $cached->outcome, $forgotten->outcome])->toBe([RecipientResult::NOT_REGISTERED, RecipientResult::NOT_REGISTERED, RecipientResult::FOUND])
        ->and(($this->lookups)())->toBe(3);
});

it('drops the kept answer when a check asked for again fails', function () {
    $this->lookup->lookup($this->connection, $this->buyer);
    $this->fake->inject(Fault::serverError(), 'GET', 'peppol/recipient', 100);
    $fresh = $this->lookup->lookup($this->connection, $this->buyer, true);
    $calls = ($this->lookups)();
    $retry = $this->lookup->lookup($this->connection, $this->buyer);

    expect($fresh->outcome)->toBe(RecipientResult::UNKNOWN)
        ->and([$retry->outcome, $retry->cached])->toBe([RecipientResult::UNKNOWN, false])
        ->and(($this->lookups)())->toBeGreaterThan($calls);
});

it('works without a cache', function () {
    $lookup = new RecipientLookup($this->services['clients'], $this->services['settings']);
    $lookup->lookup($this->connection, $this->buyer);
    $lookup->lookup($this->connection, $this->buyer);

    expect(($this->lookups)())->toBe(2);
});

it('waits five minutes while the lookup is unavailable, then hands it to a person, without a cache', function () {
    $lookup = new RecipientLookup($this->services['clients'], $this->services['settings']);
    $this->fake->recipientLookupUnavailable();
    $first = $this->fake->now();
    $wait = efakturaCatch(fn () => $lookup->decide($this->connection, $this->buyer, 'demo-shop:1001', $first));
    efakturaTravel($this->fake, 59 * 60);
    $stillWaiting = efakturaCatch(fn () => $lookup->decide($this->connection, $this->buyer, 'demo-shop:1001', $wait->firstTriedAt));
    efakturaTravel($this->fake, 60);
    $review = efakturaCatch(fn () => $lookup->decide($this->connection, $this->buyer, 'demo-shop:1001', $stillWaiting->firstTriedAt));
    $outcome = (new OutcomeMapper())->map($wait);

    expect($wait)->toBeInstanceOf(LookupDeferred::class)
        ->and($wait->firstTriedAt->getTimestamp())->toBe($first->getTimestamp())
        ->and($stillWaiting)->toBeInstanceOf(LookupDeferred::class)
        ->and([$outcome->code, $outcome->retryAfterSeconds])->toBe([DeliveryOutcome::DEFERRED, 300])
        ->and($review)->toBeInstanceOf(ReviewRequired::class)
        ->and($review->errorCode)->toBe(ReviewRequired::PEPPOL_LOOKUP_UNAVAILABLE)
        ->and(json_encode($review->details))->not->toContain(EFAKTURA_BUYER_DIC)
        ->and(($this->lookups)())->toBe(3);
});

it('keeps a window per delivery: a second order for the same buyer starts at its own first try', function () {
    $this->fake->recipientLookupUnavailable();
    $firstOrder = $this->fake->now();
    efakturaCatch(fn () => $this->lookup->decide($this->connection, $this->buyer, 'demo-shop:1001', $firstOrder));
    efakturaTravel($this->fake, 50 * 60);
    $secondOrder = $this->fake->now();
    efakturaCatch(fn () => $this->lookup->decide($this->connection, $this->buyer, 'demo-shop:1002', $secondOrder));
    efakturaTravel($this->fake, 10 * 60);
    $first = efakturaCatch(fn () => $this->lookup->decide($this->connection, $this->buyer, 'demo-shop:1001', $firstOrder));
    $second = efakturaCatch(fn () => $this->lookup->decide($this->connection, $this->buyer, 'demo-shop:1002', $secondOrder));

    expect($first)->toBeInstanceOf(ReviewRequired::class)->and($second)->toBeInstanceOf(LookupDeferred::class)
        ->and($this->cache->get('afinaefaktura:recipient:' . $this->connection->id() . ':' . hash('sha256', (string) $this->buyer) . ':unavailable'))->toBeNull();
});

it('counts the window from the first failure the caller keeps, never from the future, and returns decided answers', function () {
    $this->fake->recipientLookupUnavailable();
    $review = efakturaCatch(fn () => $this->lookup->decide($this->connection, $this->buyer, 'demo-shop:1001', new DateTimeImmutable('2026-12-08T08:59:00Z')));
    $future = efakturaCatch(fn () => $this->lookup->decide($this->connection, $this->buyer, 'demo-shop:1001', new DateTimeImmutable('2026-12-09T10:00:00Z')));
    $this->fake->recipientLookupUnavailable(false);

    expect($review)->toBeInstanceOf(ReviewRequired::class)
        ->and($future->firstTriedAt->format(DATE_ATOM))->toBe('2026-12-08T10:00:00+00:00')
        ->and($this->lookup->decide($this->connection, $this->buyer, 'demo-shop:1001', $this->fake->now())->found())->toBeTrue()
        ->and($this->lookup->decide($this->connection, $this->other, 'demo-shop:1001', $this->fake->now())->notRegistered())->toBeTrue();
});

it('gives the K44 discovery check', function () {
    $check = $this->lookup->lookup($this->connection, $this->buyer)->toRecipientCheck();

    expect($check->toArray())->toMatchArray(['outcome' => 'found', 'source' => 'efaktura', 'subject' => '9915:' . EFAKTURA_BUYER_DIC]);
});

it('serves the recipient on the fake: the alias 0245 on test, a bad id and the scope switch', function () {
    $ask = fn (string $id) => efakturaFake($this->fake, 'GET', 'peppol/recipient?peppolId=' . rawurlencode($id));
    $live = efakturaFake($this->fake, 'GET', 'peppol/recipient?peppolId=0245:2099000001', null, ['X-API-Key' => FakeEfaktura::KEY_LIVE, 'X-Organization-Id' => FakeEfaktura::ORG_LIVE]);
    $alias = $ask('0245:' . EFAKTURA_BUYER_DIC);
    $bad = $ask('2099000001');
    $this->fake->unregisterParticipant('0245:' . EFAKTURA_BUYER_DIC);
    $liveGone = efakturaFake($this->fake, 'GET', 'peppol/recipient?peppolId=0245:2099000001', null, ['X-API-Key' => FakeEfaktura::KEY_LIVE, 'X-Organization-Id' => FakeEfaktura::ORG_LIVE]);
    $this->fake->switch('recipient_scope', 'peppol:read');
    $scoped = $ask('9915:' . EFAKTURA_BUYER_DIC);

    expect($alias->data()['data'])->toMatchArray(['peppol_id' => '0245:' . EFAKTURA_BUYER_DIC, 'found' => true])
        ->and($live->data()['data']['found'])->toBeTrue()
        ->and($liveGone->data()['data']['found'])->toBeFalse()
        ->and([$bad->status, $bad->data()['error']['details'][0]['field']])->toBe([400, 'peppolId'])
        ->and([$scoped->status, $scoped->data()['error']['code']])->toBe([403, 'FORBIDDEN']);
});
