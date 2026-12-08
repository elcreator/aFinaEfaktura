<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Routing an order to one efaktura.sk connection (spec §6): rules, candidates, parks, the pin, and the kernel
 * outcomes of each refusal.
 */

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\WaitingFor;
use Elcreator\aFinaEfaktura\Http\OutcomeMapper;
use Elcreator\aFinaEfaktura\Routing\RouteDecision;
use Elcreator\aFinaEfaktura\Routing\Router;
use Elcreator\aFinaEfaktura\Support\Settings;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    efakturaBoot();
    $this->router = function (array $rules = []): Router {
        $repo = \Illuminate\Container\Container::getInstance()->make(\Elcreator\aFina\Connections\ConnectionRepository::class);

        return new Router(new \Elcreator\aFinaEfaktura\Connections\EfakturaConnections($repo), new ExternalReferenceRepository(),
            new Settings(efakturaPackage(['routing' => ['rules' => $rules]])));
    };
});

it('routes to the only connection of the environment without rules', function () {
    $sk = efakturaBareConnection('org-sk');
    efakturaBareConnection('org-live', 'live');

    $decision = ($this->router)()->route(efakturaOrder());

    expect($decision->connectionId)->toBe($sk->id())
        ->and($decision->rule)->toBe('single')
        ->and($decision->pinned)->toBeFalse()
        ->and($decision->isFor($sk))->toBeTrue();
});

it('matches rules on currency, language, domain and country, case-insensitive and by lists', function (array $match, array $order) {
    efakturaBareConnection('org-a');
    $b = efakturaBareConnection('org-b');

    $decision = ($this->router)([['match' => $match, 'connection' => 'org-b']])->route(efakturaOrder($order));

    expect($decision->connectionId)->toBe($b->id())->and($decision->rule)->toBe('rule:0');
})->with([
    'currency' => [['currency' => 'czk'], ['currency' => 'CZK']],
    'language list' => [['lang' => ['cs', 'SK']], ['lang' => 'sk']],
    'domain' => [['domain' => 'Shop.Example.test'], ['domain' => 'shop.example.test']],
    'country' => [['country' => 'cz'], ['billing' => efakturaAddress(['country' => 'CZ'])]],
    'empty match takes all' => [[], []],
]);

it('names a rule target by id, organisation id, account key or config key', function (string $by) {
    efakturaBareConnection('org-a');
    $b = efakturaBareConnection('org-b', account: 'oauth-shop', configKey: 'shop-b');
    $name = ['id' => $b->id(), 'organisation' => 'org-b', 'account' => 'oauth-shop', 'config' => 'shop-b'][$by];

    expect(($this->router)([['match' => ['currency' => 'EUR'], 'connection' => $name]])->route(efakturaOrder())->connectionId)->toBe($b->id());
})->with(['id', 'organisation', 'account', 'config']);

it('names a rule target by a prefixed reference of one kind', function (string $prefix) {
    $a = efakturaBareConnection('org-a', account: 'org-b');
    $b = efakturaBareConnection('org-b', account: 'shop-b', configKey: 'org-a');
    $names = ['id' => 'id:' . $b->id(), 'org' => 'org:org-b', 'key' => 'key:shop-b', 'config' => 'config:org-a'];

    expect(($this->router)([['match' => [], 'connection' => $names[$prefix]]])->route(efakturaOrder())->connectionId)->toBe($b->id())
        ->and(($this->router)([['match' => [], 'connection' => 'key:org-b']])->route(efakturaOrder())->connectionId)->toBe($a->id());
})->with(['id', 'org', 'key', 'config']);

it('refuses a plain name that fits several connections, naming them, even when the rule does not match the order', function () {
    $a = efakturaBareConnection('org-a');
    $b = efakturaBareConnection('org-b', configKey: 'org-a');
    $plain = efakturaCatch(fn () => ($this->router)([['match' => [], 'connection' => 'org-a']])->route(efakturaOrder()));
    $elsewhere = efakturaCatch(fn () => ($this->router)([['match' => ['currency' => 'CZK'], 'connection' => 'org-a']])->route(efakturaOrder()));

    expect($plain)->toBeInstanceOf(WaitingFor::class)
        ->and($plain->errorCode)->toBe(WaitingFor::ROUTING_RULES_INVALID)
        ->and($plain->getMessage())->toContain($a->id())->toContain($b->id())->toContain('org:')
        ->and($elsewhere?->errorCode)->toBe(WaitingFor::ROUTING_RULES_INVALID)
        ->and(efakturaCatch(fn () => ($this->router)([['match' => [], 'connection' => 'org:org-b'], ['match' => [], 'connection' => 'org-a']])->route(efakturaOrder()))?->errorCode)
            ->toBe(WaitingFor::ROUTING_RULES_INVALID)
        ->and(($this->router)([['match' => [], 'connection' => 'org:org-a']])->route(efakturaOrder())->connectionId)->toBe($a->id());
});

it('takes the one connection no rule targets when no rule matches, else parks or refuses', function () {
    efakturaBareConnection('org-a');
    $b = efakturaBareConnection('org-b');
    $rules = [['match' => ['currency' => 'CZK'], 'connection' => 'org-a']];

    $fallback = ($this->router)($rules)->route(efakturaOrder());
    $ambiguous = efakturaCatch(fn () => ($this->router)([['match' => ['currency' => 'CZK'], 'connection' => 'nowhere']])->route(efakturaOrder()));
    $none = efakturaCatch(fn () => ($this->router)([...$rules, ['match' => ['currency' => 'HUF'], 'connection' => 'org-b']])->route(efakturaOrder()));

    expect([$fallback->connectionId, $fallback->rule])->toBe([$b->id(), 'fallback'])
        ->and($ambiguous)->toBeInstanceOf(OrderRefused::class)
        ->and($ambiguous->errorCode)->toBe(OrderRefused::ROUTING_AMBIGUOUS)
        ->and($ambiguous->getMessage())->toContain('org-a')->toContain('org-b')
        ->and($none)->toBeInstanceOf(WaitingFor::class)
        ->and($none->errorCode)->toBe(WaitingFor::ROUTING_NO_CONNECTION)
        ->and($none->wakeOn)->toBe([]);
});

it('parks on a matching rule whose connection is not usable and never falls through to the next rule', function (string $status) {
    efakturaBareConnection('org-a', status: $status);
    efakturaBareConnection('org-b');

    $e = efakturaCatch(fn () => ($this->router)([
        ['match' => ['currency' => 'EUR'], 'connection' => 'org-a'],
        ['match' => [], 'connection' => 'org-b'],
    ])->route(efakturaOrder()));

    expect($e)->toBeInstanceOf(WaitingFor::class)
        ->and($e->errorCode)->toBe(WaitingFor::ROUTING_NO_CONNECTION)
        ->and($e->getMessage())->toContain($status);
})->with(['pending_auth', 'needs_reauth', 'paused', 'error']);

it('parks on a matching rule naming no connection of the environment', function () {
    efakturaBareConnection('org-a');
    efakturaBareConnection('org-live', 'live');

    $e = efakturaCatch(fn () => ($this->router)([['match' => [], 'connection' => 'org-live']])->route(efakturaOrder()));

    expect($e)->toBeInstanceOf(WaitingFor::class)->and($e->errorCode)->toBe(WaitingFor::ROUTING_NO_CONNECTION);
});

it('parks without any connection, and ignores other environments and disabled connections', function () {
    efakturaBareConnection('org-live', 'live');
    efakturaBareConnection('org-off', status: 'disabled');

    $e = efakturaCatch(fn () => ($this->router)()->route(efakturaOrder()));

    expect($e)->toBeInstanceOf(WaitingFor::class)->and($e->errorCode)->toBe(WaitingFor::ROUTING_NO_CONNECTION);
});

it('still waits for its only connection while it is not usable rather than routing elsewhere', function () {
    efakturaBareConnection('org-a', status: 'needs_reauth');

    expect(efakturaCatch(fn () => ($this->router)()->route(efakturaOrder())))->toBeInstanceOf(WaitingFor::class);
});

it('stops all routing on a malformed rule', function (mixed $rules) {
    efakturaBareConnection('org-a');

    $e = efakturaCatch(fn () => ($this->router)($rules)->route(efakturaOrder()));

    expect($e)->toBeInstanceOf(WaitingFor::class)->and($e->errorCode)->toBe(WaitingFor::ROUTING_RULES_INVALID);
})->with([
    'not a rule' => [['org-a']],
    'no connection' => [[['match' => []]]],
    'match is a list' => [[['match' => ['EUR'], 'connection' => 'org-a']]],
    'unknown field' => [[['match' => ['site' => 'x'], 'connection' => 'org-a']]],
    'unknown key' => [[['match' => [], 'connection' => 'org-a', 'priority' => 1]]],
    'empty value list' => [[['match' => ['currency' => []], 'connection' => 'org-a']]],
]);

it('does not match a field the order lacks', function () {
    efakturaBareConnection('org-a');
    $b = efakturaBareConnection('org-b');

    $decision = ($this->router)([['match' => ['lang' => 'sk'], 'connection' => 'org-a']])->route(efakturaOrder(['lang' => null]));

    expect($decision->connectionId)->toBe($b->id())->and($decision->rule)->toBe('fallback');
});

it('keeps a pinned decision whatever the rules say later and refuses to pin another connection', function () {
    $a = efakturaBareConnection('org-a');
    $b = efakturaBareConnection('org-b');
    $order = efakturaOrder();
    $first = ($this->router)([['match' => [], 'connection' => 'org-a']]);

    $pinned = $first->pin($order, $first->route($order));
    $later = ($this->router)([['match' => [], 'connection' => 'org-b']]);
    $repin = efakturaCatch(fn () => $later->pin($order, new RouteDecision($b->id(), 'rule:0')));

    expect($pinned->pinned)->toBeTrue()
        ->and($later->route($order)->connectionId)->toBe($a->id())
        ->and($later->route($order)->pinned)->toBeTrue()
        ->and($later->route($order)->rule)->toBe('rule:0')
        ->and($repin)->toBeInstanceOf(\Elcreator\aFina\References\ReferenceException::class);
});

it('answers the stored decision when the same pin comes again', function () {
    $a = efakturaBareConnection('org-a');
    $order = efakturaOrder();
    $router = ($this->router)();

    $router->pin($order, $router->route($order));
    $again = $router->pin($order, new RouteDecision($a->id(), 'single'));

    expect($again->connectionId)->toBe($a->id())->and($again->rule)->toBe('single')->and($again->pinned)->toBeTrue();
});

it('reads only: route() writes nothing', function () {
    efakturaBareConnection('org-a');
    $before = DB::table('afina_external_refs')->count();

    ($this->router)()->route(efakturaOrder());

    expect(DB::table('afina_external_refs')->count())->toBe($before);
});

it('maps a routing wait to a park with its remedy and an ambiguity to a permanent failure', function () {
    $mapper = new OutcomeMapper();

    $park = $mapper->map(new WaitingFor(WaitingFor::ROUTING_NO_CONNECTION, 'No connection.'));
    $rules = $mapper->map(new WaitingFor(WaitingFor::ROUTING_RULES_INVALID, 'Bad rules.'));
    $ambiguous = $mapper->map(new OrderRefused(OrderRefused::ROUTING_AMBIGUOUS, 'Two.'));

    expect([$park->kind, $park->code, $park->remedy])->toBe([DeliveryOutcome::PARKED, 'ROUTING_NO_CONNECTION', 'aFinaEfaktura::global.remedy_routing_no_connection'])
        ->and($park->wakeOn)->toBe([])
        ->and([$rules->kind, $rules->code])->toBe([DeliveryOutcome::PARKED, 'ROUTING_RULES_INVALID'])
        ->and([$ambiguous->kind, $ambiguous->remedy])->toBe([DeliveryOutcome::PERMANENT, 'aFinaEfaktura::global.remedy_routing_ambiguous'])
        ->and($ambiguous->error)->toStartWith('ROUTING_AMBIGUOUS: ');
});
