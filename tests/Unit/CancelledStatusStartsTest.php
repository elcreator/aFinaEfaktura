<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFinaEfaktura\Console\PollCommand;
use Elcreator\aFinaEfaktura\Refunds\CancelledStatusStarts;
use Elcreator\aFinaEfaktura\Support\Settings;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = efakturaInbound($this->fake);
    $this->setting = new ArrayObject(['statuses' => ['shop' => [9]]]);
    $settings = new Settings(fn () => ['enabled' => true, 'orders' => ['cancelled_statuses' => $this->setting['statuses']]]);
    $this->starts = new CancelledStatusStarts(new CheckpointRepository(), $settings, $this->s['clock']);
    $this->package = new DateTimeImmutable('2026-12-01T00:00:00Z');
    $this->of = fn (int $status, string $source = 'shop'): ?string => $this->starts->of($this->s['connection'], $source, $status, $this->package)?->format('m-d H:i');
    // The setting becomes this and the next minute's poll sees it.
    $this->set = function (array $statuses): void {
        $this->setting['statuses'] = $statuses;
        efakturaTravel($this->fake, 60);
        $this->starts->notice($this->s['connection']);
    };
    $this->stored = fn () => DB::table('afina_checkpoints')->where('cursor_type', 'cancelled_statuses')->get(['cursor', 'revision'])->map(fn ($r) => (array) $r)->all();
});

it('gives the statuses of the first look the start of the package and a later one the time it was noticed', function () {
    $first = [($this->of)(9), ($this->of)(7)];
    $this->setting['statuses'] = ['shop' => [9, 7]];
    $unnoticed = ($this->of)(7);
    ($this->set)(['shop' => [9, ' 7 ']]);

    expect($first)->toBe(['12-01 00:00', null])
        ->and($unnoticed)->toBeNull()
        ->and([($this->of)(9), ($this->of)(7), ($this->of)(7, 'other')])->toBe(['12-01 00:00', '12-08 10:01', null])
        ->and($this->starts->latest($this->s['connection'], 'shop', $this->package)->format('m-d H:i'))->toBe('12-08 10:01')
        ->and($this->starts->latest($this->s['connection'], 'other', $this->package))->toEqual($this->package);
});

it('starts a status anew that was removed and added again, unless nothing looked in between', function () {
    ($this->of)(9);
    $this->setting['statuses'] = [];
    ($this->set)(['shop' => [9]]);
    $unseen = ($this->of)(9);
    ($this->set)([]);
    $gone = ($this->of)(9);
    ($this->set)(['shop' => [9]]);

    expect([$unseen, $gone, ($this->of)(9)])->toBe(['12-01 00:00', null, '12-08 10:03']);
});

it('keeps the starts when a list for one source becomes one for all, and back', function () {
    ($this->of)(9);
    ($this->set)([9, 7]);
    $all = [($this->of)(9), ($this->of)(9, 'other'), ($this->of)(7)];
    ($this->set)(['shop' => [9], 'other' => [9], 'third' => [5]]);

    expect($all)->toBe(['12-01 00:00', '12-08 10:01', '12-08 10:01'])
        ->and([($this->of)(9), ($this->of)(9, 'other'), ($this->of)(5, 'third')])->toBe(['12-01 00:00', '12-08 10:01', '12-08 10:02']);
});

it('writes only on a change, and a second poll at the same moment changes nothing', function () {
    ($this->of)(9);
    $this->starts->notice($this->s['connection']);
    $same = ($this->stored)();
    ($this->set)(['shop' => [7, 9]]);
    $changed = ($this->stored)();
    efakturaTravel($this->fake, 60);
    // It read the row before the first one wrote: decided again under the lock, the earlier time stays.
    (new ReflectionMethod(CancelledStatusStarts::class, 'store'))->invoke($this->starts, $this->s['connection'], true);

    expect(array_column($same, 'revision'))->toEqual([1])
        ->and(array_column($changed, 'revision'))->toEqual([2])
        ->and(($this->stored)()[0]['cursor'])->toBe($changed[0]['cursor'])
        ->and(($this->of)(7))->toBe('12-08 10:01');
});

it('keeps what was seen when the write of a change fails, and notices it at the next poll', function () {
    ($this->of)(9);
    $fail = true;
    DB::listen(function ($query) use (&$fail): void {
        if ($fail && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'afina_checkpoints')) {
            throw new RuntimeException('no space left');
        }
    });

    expect(fn () => ($this->set)(['shop' => [9, 7]]))->toThrow(RuntimeException::class)
        ->and(($this->of)(7))->toBeNull();

    $fail = false;
    ($this->set)(['shop' => [9, 7]]);

    expect(($this->of)(7))->toBe('12-08 10:02');
});

it('is noticed by the minute tick, without a request to efaktura.sk', function () {
    ($this->of)(9);
    $this->setting['statuses'] = ['shop' => [9, 7]];
    $this->fake->clearJournal();
    $command = new PollCommand();
    $command->setLaravel(Container::getInstance());
    efakturaRun($command, [], $this->s['connections'], $this->s['poller'], $this->s['inboundQueue'], $this->s['settings'], statuses: $this->starts);

    expect(($this->of)(7))->toBe('12-08 10:00')->and($this->fake->calls())->toBe([]);
});
