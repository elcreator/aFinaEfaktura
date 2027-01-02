<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * ACC-13c: a refund of an invoice of several VAT rates parks on its REFUND_MIXED_RATES review until a person confirms
 * an allocation. Once the kernel's park limit ended its delivery, a confirmation would wake nothing: it is refused until
 * the delivery is run again in aFina, and the review says how the delivery stands.
 */

use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentAllocation;
use Elcreator\aFina\Events\Payments\PaymentEvents;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem as AfinaReviewItem;
use Elcreator\aFinaEfaktura\Delivery\Consumers;
use Elcreator\aFinaEfaktura\Delivery\RefundsSubscriber;
use Elcreator\aFinaEfaktura\Refunds\RefundAllocations;
use Elcreator\aFinaEfaktura\Refunds\RefundParks;
use Elcreator\aFinaEfaktura\Refunds\RefundReviewActions;
use Elcreator\aFinaEfaktura\Review\EfakturaReviewSource;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = efakturaInbound($this->fake, ['invoice' => ['scope' => 'all']]);
    $config = Container::getInstance()['config'];
    (new Consumers($this->s['settings'], fn () => $this->s['delivery']))->register($this->s['subscriptions'], $config, $this->s['connections']->all());
    $this->consumer = RefundsSubscriber::consumerId($this->s['connection']->id());
    $minimiser = Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation', []));
    // The refunds consumer may stay parked one day.
    $this->worker = fn () => (new DeliveryWorker($this->s['subscriptions'], new EventStore(), Backoff::fromConfig([]), new Heartbeat(), 60, 50,
        minimiser: $minimiser, parking: new Parking(90, 21600, [$this->consumer => 1])))->run(100);
    $this->actions = new RefundReviewActions($this->s['reviews'], new RefundAllocations(), $this->s['repo'], $this->s['settings'], $this->s['clock'], parks: new RefundParks());
    $this->source = new EfakturaReviewSource($this->s['reviews'], null, fn () => $this->actions);

    // 100.00 at 23 % (123.00) and 20.00 at 5 % (21.00), invoiced and paid; 21.00 of it refunded through the kernel.
    $this->s['orders']->put(efakturaOrder(['customer' => efakturaPerson(), 'total' => 14400,
        'lines' => [efakturaLine(), efakturaLine(['lineKey' => 'l2', 'sku' => 'FLT-200', 'taxRate' => '5', 'unit' => 2000])]]));
    $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured(['amount' => 14400]));
    $this->event = PaymentEvents::refunded('afina', '0192a4f0-7c1e-7d3a-9b1e-00000000beef', '2026-12-08T09:45:00.000Z', new Money(2100, 'EUR'), 'final', 'card', 're_1',
        'test', null, [new PaymentAllocation(EFAKTURA_TEST_SOURCE, '1001', 2100)], [], [], 'card', 'refund-fact-1');
    $this->s['publisher']->publish($this->event);
    ($this->worker)();

    $this->delivery = fn () => DB::table('afina_deliveries')->where('consumer_id', $this->consumer)->where('event_id', $this->event->event_id)->first();
    $this->allocation = fn () => DB::table(RefundAllocations::TABLE)->first();
    $this->credits = fn () => array_values(array_filter($this->fake->invoices(), static fn (array $i) => $i['type'] === 'credit_note'));
    $this->item = function (): AfinaReviewItem {
        $id = DB::table('efaktura_reviews')->where('code', 'REFUND_MIXED_RATES')->orderByDesc('id')->value('id');

        return $this->source->find((string) $id) ?? throw new RuntimeException('no open review');
    };
    $this->act = fn (string $action, array $inputs) => $this->source->resolveWithInputs(($this->item)()->id, $action, 'manager:4', 'Returned goods.', $inputs);
    $this->propose = function (): string {
        ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']);

        return explode(':', ($this->item)()->details['proposal'])[0];
    };
    $this->expire = function (): void {
        efakturaTravel($this->fake, 2 * 86400);
        ($this->worker)();
    };
    $this->retry = fn () => (new DeliveryOperations())->retryNow(($this->delivery)()->id, 'operator-1', 'Run the refund again.');
});

it('stores the refund\'s event and confirms while its delivery is parked: the credit note is issued', function () {
    $code = ($this->propose)();
    $item = ($this->item)();

    expect(($this->allocation)()->event_id)->toBe($this->event->event_id)
        ->and(($this->delivery)()->status)->toBe('parked')
        ->and($item->details['delivery'])->toBe('Delivery ' . ($this->delivery)()->id . ' waits for this review since 2026-12-08 10:00 UTC.')
        ->and($item->deadline)->toBe('2027-01-15');

    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]);
    ($this->worker)();

    expect(($this->delivery)()->status)->toBe('succeeded')
        ->and(($this->credits)())->toHaveCount(1);
});

it('refuses a confirmation once the park limit ended the delivery, naming it, and changes nothing', function () {
    $code = ($this->propose)();
    ($this->expire)();
    $delivery = ($this->delivery)();
    $before = ($this->allocation)();

    expect([$delivery->status, $delivery->error_code])->toBe(['dead', 'PARKED_EXPIRED'])
        ->and(($this->item)()->details['delivery'])->toBe("Delivery {$delivery->id} no longer waits (parked_expired): run it again in aFina before you confirm.")
        ->and(array_column(($this->item)()->actions, 'key'))->toContain(RefundReviewActions::CONFIRM)
        ->and(fn () => ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]))
        ->toThrow(ReviewException::class, "The refund's delivery {$delivery->id} in aFina no longer waits for this review (parked_expired)")
        ->and(($this->allocation)())->toEqual($before)
        ->and(DB::table('efaktura_reviews')->where('code', 'REFUND_MIXED_RATES')->value('status'))->toBe('open')
        ->and(($this->delivery)()->status)->toBe('dead')
        ->and(($this->credits)())->toBe([]);
});

it('refuses a confirmation of a refund whose delivery is cancelled or missing', function () {
    $code = ($this->propose)();
    DB::table('afina_deliveries')->where('id', ($this->delivery)()->id)->update(['status' => 'cancelled']);

    expect(fn () => ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]))->toThrow(ReviewException::class, '(cancelled)');

    DB::table('afina_deliveries')->where('consumer_id', $this->consumer)->delete();

    expect(($this->item)()->details['delivery'])->toContain("aFina has no delivery of event {$this->event->event_id}")
        ->and(fn () => ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]))->toThrow(ReviewException::class, 'run the refund again in aFina first')
        ->and(($this->allocation)()->status)->toBe(RefundAllocations::PROPOSED);
});

it('confirms once the expired delivery was run again: it parks on the open review and issues one credit note', function () {
    $code = ($this->propose)();
    ($this->expire)();

    expect(($this->retry)())->toBeTrue();
    ($this->worker)();

    expect(($this->delivery)()->status)->toBe('parked')
        ->and(($this->allocation)()->status)->toBe(RefundAllocations::PROPOSED)
        ->and(explode(':', ($this->item)()->details['proposal'])[0])->toBe($code);

    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]);
    ($this->worker)();
    efakturaTravel($this->fake, 3600);
    ($this->worker)();

    expect(($this->delivery)()->status)->toBe('succeeded')
        ->and(($this->credits)())->toHaveCount(1)
        ->and(($this->allocation)()->status)->toBe(RefundAllocations::CONFIRMED);
});

it('keeps today\'s behaviour for a row from before the update, and says so', function () {
    $code = ($this->propose)();
    ($this->expire)();
    // As left by the update: the refund has not run since.
    DB::table(RefundAllocations::TABLE)->update(['event_id' => null]);

    expect(($this->item)()->details['delivery'])->toStartWith('Not checked in advance whether the refund\'s delivery still waits');

    // Not refused: the review closes, but the dead delivery issues nothing until it is run again.
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]);
    ($this->worker)();

    expect(($this->credits)())->toBe([])
        ->and(($this->delivery)()->status)->toBe('dead');

    ($this->retry)();
    ($this->worker)();

    expect(($this->credits)())->toHaveCount(1);
});

it('fills the event of a proposed row from before the update when the refund runs again, keeping the proposal', function () {
    $code = ($this->propose)();
    ($this->expire)();
    DB::table(RefundAllocations::TABLE)->update(['event_id' => null]);
    ($this->retry)();
    ($this->worker)();

    expect(($this->allocation)()->event_id)->toBe($this->event->event_id)
        ->and(($this->allocation)()->proposal)->toBe($code)
        ->and(($this->item)()->details['delivery'])->toContain('waits for this review since');
});

it('counts a parked or due delivery as waiting, and an ended or missing one not', function (?string $status, bool $waits) {
    $record = $status === null ? null : new \Elcreator\aFina\Delivery\DeliveryRecord('d1', 'c', 'e', 't', 's', 'payment', '1', $status, 0, null, '', '', null, null, null, null, null, null);

    expect(RefundParks::waits($record))->toBe($waits);
})->with([
    'parked' => ['parked', true], 'queued' => ['queued', true], 'retry' => ['retry', true], 'running' => ['running', true],
    'dead' => ['dead', false], 'cancelled' => ['cancelled', false], 'ignored' => ['ignored', false], 'succeeded' => ['succeeded', false], 'none' => [null, false],
]);

it('stores no event for a part made without one, so its confirmation is not refused as missing', function () {
    $part = new \Elcreator\aFinaEfaktura\Refunds\RefundPart(EFAKTURA_TEST_SOURCE, '1001', new \Elcreator\aFina\Events\Money(100, 'EUR'), new DateTimeImmutable('2026-12-08'),
        'cancel-ref', null, '', cancellation: true);
    $row = (new RefundAllocations())->open($this->s['connection'], $part, '2026-12-08', 'inv-x', false, [], [], 'no_lines', 'order:x:refund:cancel-ref');

    expect($row->event_id)->toBeNull();
});

it('queues the delivery again when the worker buried it between the check and the close of the review', function () {
    $code = ($this->propose)();
    $buried = false;
    // The kernel's park expiry lands once the review is being closed.
    DB::listen(function ($query) use (&$buried) {
        if (!$buried && str_contains($query->sql, 'efaktura_reviews') && str_starts_with($query->sql, 'update') && in_array('resolved', $query->bindings, true)) {
            $buried = true;
            DB::table('afina_deliveries')->where('consumer_id', $this->consumer)->update(['status' => 'dead', 'error_code' => 'PARKED_EXPIRED']);
        }
    });

    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]);

    expect($buried)->toBeTrue()
        ->and(DB::table('efaktura_reviews')->where('code', 'REFUND_MIXED_RATES')->value('status'))->toBe('resolved')
        ->and(($this->delivery)()->status)->not->toBe('dead')
        ->and(($this->credits)())->toBe([]);

    ($this->worker)();

    expect(($this->credits)())->toHaveCount(1);
})->skip(fn () => RefundParks::canHold(), 'aFina holds the delivery from 0.1.86 on');

// Runs $then once, as the review is being closed: before the hold, which is the transaction's last lock.
function efakturaAtReviewClose(Closure $then): void
{
    $done = false;
    DB::listen(function ($query) use (&$done, $then) {
        if (!$done && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'efaktura_reviews') && in_array('resolved', $query->bindings, true)) {
            $done = true;
            $then();
        }
    });
}

it('refuses the confirmation and undoes it when the held delivery ended after the review was closed', function (?string $status, string $message) {
    $code = ($this->propose)();
    $before = ($this->allocation)();
    efakturaAtReviewClose(function () use ($status) {
        $delivery = DB::table('afina_deliveries')->where('consumer_id', $this->consumer);
        $status === null ? $delivery->delete() : $delivery->update(['status' => $status, 'error_code' => 'PARKED_EXPIRED']);
    });

    expect(fn () => ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]))->toThrow(ReviewException::class, $message)
        ->and(($this->allocation)())->toEqual($before)
        ->and(DB::table('efaktura_reviews')->where('code', 'REFUND_MIXED_RATES')->value('status'))->toBe('open')
        ->and(($this->credits)())->toBe([]);
})->with([
    'expired' => ['dead', '(parked_expired)'], 'cancelled' => ['cancelled', '(cancelled)'], 'missing' => [null, 'run the refund again in aFina first'],
])->skip(fn () => !RefundParks::canHold(), 'needs aFina 0.1.86');

it('holds the delivery after every lock of the package and touches only it afterwards', function () {
    $code = ($this->propose)();
    $log = [];
    DB::listen(function ($query) use (&$log) {
        $log[] = [DB::transactionLevel(), strtolower($query->sql)];
    });
    DB::connection()->getEventDispatcher()->listen(\Illuminate\Database\Events\TransactionCommitting::class, function () use (&$log) {
        $log[] = [0, 'commit'];
    });

    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]);

    // SQLite has no row locks: the kernel's hold shows as an update that changes nothing.
    $hold = array_key_first(array_filter($log, static fn (array $q) => preg_match('/^update .afina_deliveries. set .status. = status/', $q[1]) === 1));
    $writes = static fn (array $queries): array => array_values(array_filter(array_map(static fn (array $q) => $q[0] > 0
        && preg_match('/^(?:insert (?:or ignore )?into|update|delete from) .(\w+)/', $q[1], $m) === 1 ? $m[1] : null, $queries)));

    // The review wakes its subject after the commit, in a transaction of its own.
    $commit = array_key_first(array_filter($log, static fn (array $q, int $i) => $i > $hold && $q[1] === 'commit', ARRAY_FILTER_USE_BOTH));

    expect($hold)->not->toBeNull()
        ->and($commit)->not->toBeNull()
        ->and($log[$hold][0])->toBeGreaterThan(0)
        ->and($writes(array_slice($log, 0, $hold)))->toContain('efaktura_locks', RefundAllocations::TABLE, 'efaktura_reviews')
        ->and(array_diff($writes(array_slice($log, $hold, $commit - $hold)), ['afina_deliveries']))->toBe([]);
})->skip(fn () => !RefundParks::canHold(), 'needs aFina 0.1.86');

it('has a delivery that was running at the confirmation run once more, without queueing it again by hand', function () {
    $code = ($this->propose)();
    DB::table('afina_deliveries')->where('consumer_id', $this->consumer)->update(['status' => 'running']);

    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]);

    expect(($this->delivery)()->status)->toBe('running')
        ->and(($this->delivery)()->wake_held_at)->not->toBeNull()
        ->and(DB::table('efaktura_reviews')->where('code', 'REFUND_MIXED_RATES')->value('status'))->toBe('resolved');
})->skip(fn () => !RefundParks::canHold(), 'needs aFina 0.1.86');

it('confirms a delivery that is already due without changing it', function (string $status) {
    $code = ($this->propose)();
    DB::table('afina_deliveries')->where('consumer_id', $this->consumer)->update(['status' => $status]);

    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]);

    expect(($this->delivery)()->status)->toBe($status)
        ->and(($this->allocation)()->status)->toBe(RefundAllocations::CONFIRMED);
})->with(['queued', 'retry']);

it('leaves a delivery alone that is cancelled after the confirmation', function () {
    $code = ($this->propose)();
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]);
    DB::table('afina_deliveries')->where('consumer_id', $this->consumer)->update(['status' => 'cancelled']);

    expect((new RefundParks())->rerunIfExpired($this->s['connection']->id(), $this->event->event_id, 'manager:4', 'x'))->toBeFalse()
        ->and(($this->delivery)()->status)->toBe('cancelled');
});

it('queues the delivery again on the next poll when the worker held it running at the close and buried it after', function () {
    $code = ($this->propose)();
    // The container fills in RefundParks, as for the scheduled command; the service provider binds it.
    Container::getInstance()->bind(\Elcreator\aFinaEfaktura\Refunds\RefundParks::class);
    $poll = function (): array {
        $command = new \Elcreator\aFinaEfaktura\Console\PollCommand();
        $output = new \Symfony\Component\Console\Output\BufferedOutput();
        $input = new \Symfony\Component\Console\Input\ArrayInput([], $command->getDefinition());
        $command->setInput($input);
        $command->setOutput(new \Illuminate\Console\OutputStyle($input, $output));

        return [Container::getInstance()->call([$command, 'handle'], ['connections' => $this->s['connections'], 'poller' => $this->s['poller'],
            'queue' => $this->s['inboundQueue'], 'settings' => $this->s['settings'], 'answers' => null, 'blocked' => null, 'statuses' => null]), $output->fetch()];
    };
    // The worker has claimed it: the confirmation's own look after the close finds it running.
    DB::table('afina_deliveries')->where('consumer_id', $this->consumer)->update(['status' => 'running']);

    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]);

    expect(DB::table('efaktura_reviews')->where('code', 'REFUND_MIXED_RATES')->value('status'))->toBe('resolved')
        ->and(($this->delivery)()->status)->toBe('running');

    // Its run read the review still open and parks past the deadline.
    DB::table('afina_deliveries')->where('consumer_id', $this->consumer)->update(['status' => 'dead', 'error_code' => 'PARKED_EXPIRED']);
    [$exit] = $poll();

    expect($exit)->toBe(0)
        ->and(($this->delivery)()->status)->toBe('queued')
        ->and(($this->delivery)()->park_code)->toBeNull();

    ($this->worker)();
    $poll();
    ($this->worker)();

    expect(($this->delivery)()->status)->toBe('succeeded')
        ->and(($this->credits)())->toHaveCount(1);
});

it('leaves an expired refund delivery alone on the poll unless its allocation review was closed with a confirmation', function (string $case) {
    $code = ($this->propose)();
    $case === 'proposed' || ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]);
    $dead = ['status' => $case === 'cancelled' ? 'cancelled' : 'dead', 'error_code' => 'PARKED_EXPIRED'] + ($case === 'other_park' ? ['park_code' => 'AWAITING_SENT'] : []);
    DB::table('afina_deliveries')->where('consumer_id', $this->consumer)->update($dead);
    $case === 'old' && efakturaTravel($this->fake, RefundParks::RERUN_HOURS * 3600 + 60);
    // Another order's part of the same refund still waits for its own review.
    $case === 'other_part_open' && DB::table(RefundAllocations::TABLE)->insert(array_merge((array) ($this->allocation)(),
        ['id' => null, 'refund_ref' => 'other-part', 'review_subject' => 'order:other', 'status' => RefundAllocations::PROPOSED, 'confirmed_at' => null]));

    expect((new RefundParks())->rerunConfirmed(new RefundAllocations(), \Carbon\Carbon::now()->toDateTimeImmutable(), 'efaktura:poll', 'x'))->toBe(0)
        ->and(($this->delivery)()->status)->toBe($dead['status']);
})->with(['proposed', 'other_park', 'cancelled', 'old', 'other_part_open']);
