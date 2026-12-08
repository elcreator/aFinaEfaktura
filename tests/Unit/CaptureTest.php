<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaEfaktura\Export\Capture;

it('bounds a long key by a hash of the whole instead of cutting the order away, and leaves short keys alone', function () {
    $long = str_repeat('f', 191);
    [$a, $b] = Capture::fromEvent(efakturaCaptured(['factId' => $long, 'amount' => 24200, 'allocations' => [[EFAKTURA_TEST_SOURCE, '1001', 12100], [EFAKTURA_TEST_SOURCE, '1002', 12100]]]));
    $short = Capture::fromEvent(efakturaCaptured(['factId' => 'fact-1', 'amount' => 24200, 'allocations' => [[EFAKTURA_TEST_SOURCE, '1001', 12100], [EFAKTURA_TEST_SOURCE, '1002', 12100]]]));

    expect($a->factRef)->not->toBe($b->factRef)
        ->and(strlen($a->factRef))->toBe(Capture::REF_MAX)
        ->and($a->factRef)->toBe(substr($long . ':demo-shop:1001', 0, 156) . '/h-' . substr(hash('sha256', $long . ':demo-shop:1001'), 0, 32))
        ->and(Capture::ref($a->factRef))->toBe($a->factRef)
        ->and([$short[0]->factRef, $short[1]->factRef])->toBe(['fact-1:demo-shop:1001', 'fact-1:demo-shop:1002']);
});

it('encodes the parts of a ref, so no fact id, source or order id can make two allocations share one', function () {
    $refs = fn (string $fact, array $allocations) => array_map(fn ($c) => $c->factRef,
        Capture::fromEvent(efakturaCaptured(['factId' => $fact, 'amount' => 200, 'allocations' => $allocations])));

    $sources = $refs('f', [['shop-a', '1', 100], ['shop-b', '1', 100]]);
    $colons = [...$refs('f:shop', [['x', '1', 100], ['y', '1', 100]]), ...$refs('f', [['shop:x', '1', 100], ['shop:y', '1', 100]])];

    expect($sources)->toBe(['f:shop-a:1', 'f:shop-b:1'])
        ->and(count(array_unique($colons)))->toBe(4)
        ->and(Capture::fromEvent(efakturaCaptured(['factId' => 'f:shop-a:1']))[0]->factRef)->toBe('f%3Ashop-a%3A1');
});

it('refuses a view that dropped an incomplete allocation instead of taking it for no order or a part of the orders', function () {
    $one = efakturaCaptured();
    $two = efakturaCaptured(['amount' => 24200, 'allocations' => [[EFAKTURA_TEST_SOURCE, '1001', 12100], [EFAKTURA_TEST_SOURCE, '1002', 12100]]]);
    $strip = static function ($event, int $i) {
        $payload = $event->payload;
        unset($payload['allocations'][$i]['order_local_id']);

        return new \Elcreator\aFina\Events\IntegrationEvent($event->event_id, $event->event_type, 1, $event->source, $event->source_entity_type, $event->source_entity_id, null,
            $event->occurred_at, $event->recorded_at, $event->correlation_id, null, $payload);
    };

    expect(efakturaCatch(fn () => Capture::fromEvent($strip($one, 0)))->errorCode)->toBe('MINIMISATION_POLICY_MISSING')
        ->and(efakturaCatch(fn () => Capture::fromEvent($strip($two, 1)))->errorCode)->toBe('MINIMISATION_POLICY_MISSING');
});

it('keys a capture by its fact id, else its event id, and dates it by captured_at', function () {
    $fact = Capture::fromEvent(efakturaCaptured(['factId' => 'fact-1', 'capturedAt' => '2026-12-07T23:30:00.000Z']))[0];
    $ref = Capture::fromEvent(efakturaCaptured(['factId' => null, 'providerRef' => 'ch_1', 'eventId' => '0192a4f0-0000-7000-8000-0000000000e2']))[0];
    $bare = efakturaCaptured(['factId' => null, 'providerRef' => null, 'eventId' => '0192a4f0-0000-7000-8000-0000000000e1']);

    expect([$fact->factRef, $fact->paidAt->format('Y-m-d H:i'), $fact->paymentId, $fact->financePaymentId])
        ->toBe(['fact-1', '2026-12-07 23:30', $fact->financePaymentId, $fact->financePaymentId])
        ->and($ref->factRef)->toBe('event-0192a4f0-0000-7000-8000-0000000000e2')
        ->and(Capture::fromEvent($bare)[0]->factRef)->toBe('event-0192a4f0-0000-7000-8000-0000000000e1')
        ->and(Capture::fromEvent(efakturaCaptured(['source' => EFAKTURA_TEST_SOURCE, 'factId' => null, 'providerRef' => 'ch_9']))[0]->paymentId)->toBe('ch_9');
});
