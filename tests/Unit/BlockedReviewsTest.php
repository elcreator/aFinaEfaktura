<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * ACC-13b2: each blocked refund of an order has a review of its own; one raised before on the order, which its blocked
 * refunds shared, is split by the poll: moved to the refund it names, and the others asked once.
 */

use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionPosition;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Console\PollCommand;
use Elcreator\aFinaEfaktura\Delivery\Consumers;
use Elcreator\aFinaEfaktura\Refunds\BlockedReviews;
use Elcreator\aFinaEfaktura\Refunds\CreditNoteAdoptions;
use Elcreator\aFinaEfaktura\Refunds\CreditNoteIssuer;
use Elcreator\aFinaEfaktura\Refunds\CreditNotes;
use Elcreator\aFinaEfaktura\Refunds\RefundAllocations;
use Elcreator\aFinaEfaktura\Refunds\RefundReviewActions;
use Elcreator\aFinaEfaktura\Refunds\SettlementBackfill;
use Elcreator\aFinaEfaktura\Review\EfakturaReviewSource;
use Elcreator\aFinaEfaktura\Review\ReviewItem;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

const ACC13B2 = ['refund-a' => '0192a4f0-7c1e-7d3a-9b1e-0000000r013a', 'refund-b' => '0192a4f0-7c1e-7d3a-9b1e-0000000r013b', 'refund-c' => '0192a4f0-7c1e-7d3a-9b1e-0000000r013c'];

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = $s = efakturaInbound($this->fake, ['refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]]);
    $config = Container::getInstance()['config'];
    (new Consumers($s['settings'], static fn () => $s['delivery']))->register($s['subscriptions'], $config, $s['connections']->all());
    Container::getInstance()->instance(Minimiser::class,
        Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation', [])));
    $this->actions = new RefundReviewActions($s['reviews'], new RefundAllocations(), $s['repo'], $s['settings'], $s['clock'],
        adoptions: new CreditNoteAdoptions($s['clients'], $s['creditNotes'], $s['recorder']));
    $this->source = new EfakturaReviewSource($s['reviews'], null, fn () => $this->actions);
    $this->blockedReviews = new BlockedReviews($s['reviews'], $s['creditNotes'], $s['credits'], new SettlementBackfill($s['creditNotes'], $s['credits']), $s['repo']);
    $this->split = fn (): int => $this->blockedReviews->split();

    $s['orders']->put(efakturaOrder());
    $s['delivery']->payment($s['connection']->id(), efakturaCaptured());
    efakturaRunOriginalJob($s);
    $s['delivery']->payment($s['connection']->id(), efakturaCaptured());
    $s['orders']->put(efakturaOrder(['status' => 5]));

    // Refunds of 41.00 each whose credit notes efaktura.sk refuses, delivered by aFina's own worker.
    $this->block = function (string ...$facts): void {
        foreach ($facts as $fact) {
            efakturaFinanceRefund(ACC13B2[$fact], 4100);
            $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');
            $view = efakturaRefunded(['amount' => 4100, 'factId' => $fact, 'refundId' => ACC13B2[$fact]]);
            $this->s['publisher']->publish(efakturaRefunded(['payload' => $view->payload + ['fees' => []]]));
            (new DeliveryWorker($this->s['subscriptions'], new EventStore(), Backoff::fromConfig([]),
                new Heartbeat(), 60, 50, minimiser: Container::getInstance()->make(Minimiser::class)))->run(100);
        }
    };
    $this->order = BuyerPayload::subjectKeyFor(EFAKTURA_TEST_SOURCE, '1001');
    $this->row = fn (string $fact) => $this->s['creditNotes']->find($this->s['connection'], $fact);
    $this->key = fn (string $fact): string => CreditNoteIssuer::rowSubject(($this->row)($fact));
    $this->items = fn (): array => DB::table('efaktura_reviews')->where('code', 'CREDIT_NOTE_BLOCKED')->orderBy('id')->get()->all();
    $this->item = function (string $fact): ReviewItem {
        $rows = array_values(array_filter(($this->items)(), fn (object $r) => $r->subject_key === ($this->key)($fact)));
        expect($rows)->toHaveCount(1);

        return $this->s['reviews']->find((int) $rows[0]->id);
    };
    // The state the version before left: the first item of the refunds, on the order, with the details of the last.
    $this->legacy = function (string ...$facts): int {
        $items = array_map($this->item, $facts);
        $id = $items[0]->id;
        DB::table('efaktura_reviews')->whereIn('id', array_map(static fn (ReviewItem $i) => $i->id, array_slice($items, 1)))->delete();
        DB::table('efaktura_reviews')->where('id', $id)->update(['subject_key' => $this->order, 'count' => count($facts),
            'details' => json_encode(array_diff_key(end($items)->details, ['order_hash' => true]))]);

        return $id;
    };
    $this->act = fn (int $id, string $action, array $inputs = []) => $this->source->resolveWithInputs((string) $id, $action, 'manager:4', 'By hand.', $inputs);
    $this->record = fn (int $id, string $number) => ($this->act)($id, RefundReviewActions::RECORD, ['evidence' => $number, 'issued_on' => '2026-12-08']);
    $this->position = fn (): CorrectionPosition => (new CorrectionQueries())->position(
        $this->s['orderRefs']->metadataFor($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001')['document_id']);
    $this->statuses = fn (): array => array_map(static fn (CorrectionRecord $c) => $c->status, ($this->position)()->corrections);
    // A refund whose lines aFina was not told: no correction is held.
    $this->unheld = function (): void {
        DB::table('afina_document_correction_lines')->delete();
        DB::table('afina_document_corrections')->delete();
        foreach (($this->items)() as $item) {
            DB::table('efaktura_reviews')->where('id', $item->id)->update(['details' => json_encode(array_diff_key(json_decode($item->details, true), ['correction_id' => true]))]);
        }
    };
});

it('asks about each blocked refund of an order in a review of its own, which still names the order', function () {
    ($this->block)('refund-a', 'refund-b');
    $a = ($this->item)('refund-a');
    $b = ($this->item)('refund-b');

    expect($a->id)->not->toBe($b->id)
        ->and([$a->count, $b->count])->toBe([1, 1])
        ->and([$a->details['order_id'], $a->details['order_hash']])->toBe(['1001', hash('sha256', $this->order)])
        ->and([$a->details['refund_id'], $b->details['refund_id']])->toBe([ACC13B2['refund-a'], ACC13B2['refund-b']])
        ->and($a->details['correction_id'])->not->toBe($b->details['correction_id'])
        ->and(($this->split)())->toBe(0)
        ->and(($this->items)())->toHaveCount(2);
});

it('adopts, records and checks one refund and leaves the others of the same amount as they are', function () {
    ($this->block)('refund-a', 'refund-b', 'refund-c');
    $invoice = array_values(array_filter($this->fake->invoices(), static fn (array $i) => $i['type'] === 'invoice'))[0]['id'];
    $note = (string) efakturaFake($this->fake, 'POST', 'invoices', efakturaInvoiceBody(['type' => 'credit_note', 'original_invoice_id' => $invoice,
        'items' => [['description' => 'Returned', 'quantity' => '1', 'unit_price' => '33.33', 'vat_rate' => '23']]]))->data()['data']['id'];
    $rest = [($this->item)('refund-b'), ($this->item)('refund-c')];

    ($this->act)(($this->item)('refund-a')->id, RefundReviewActions::ADOPT, ['credit_note' => $note]);

    expect(($this->row)('refund-a')->creditNote?->id)->toBe($note)
        ->and([($this->item)('refund-b'), ($this->item)('refund-c')])->toEqual($rest)
        ->and(($this->statuses)())->toBe([CorrectionRecord::ISSUED, CorrectionRecord::PENDING, CorrectionRecord::PENDING]);

    ($this->act)($rest[0]->id, RefundReviewActions::CHECK);
    ($this->record)($rest[1]->id, 'DOB-3');

    expect(($this->item)('refund-b')->isOpen())->toBeTrue()
        ->and(($this->item)('refund-b')->details['recheck'])->toBe('pending')
        ->and(($this->item)('refund-c')->isOpen())->toBeFalse()
        ->and(($this->statuses)())->toBe([CorrectionRecord::ISSUED, CorrectionRecord::PENDING, CorrectionRecord::ISSUED]);
});

it('moves a shared open review to the refund it names, with its id, and asks about the others once', function () {
    ($this->block)('refund-a', 'refund-b', 'refund-c');
    $whole = array_map(fn (string $f) => ($this->item)($f)->details, ['refund-a', 'refund-b']);
    $id = ($this->legacy)('refund-a', 'refund-b', 'refund-c');
    $shared = $this->s['reviews']->find($id);
    $calls = count($this->fake->calls());

    expect(($this->split)())->toBe(2)
        ->and(($this->item)('refund-c')->id)->toBe($id)
        ->and(($this->item)('refund-c')->details)->toBe($shared->details)
        // As their own deliveries would have told them, with the refund that settles each.
        ->and([($this->item)('refund-a')->details, ($this->item)('refund-b')->details])->toEqual($whole)
        ->and($this->s['reviews']->onOrders('CREDIT_NOTE_BLOCKED'))->toBe([])
        ->and(($this->split)())->toBe(0)
        ->and(($this->items)())->toHaveCount(3)
        ->and(count($this->fake->calls()))->toBe($calls);

    ($this->record)(($this->item)('refund-a')->id, 'DOB-1');
    ($this->split)();

    expect(($this->statuses)())->toBe([CorrectionRecord::ISSUED, CorrectionRecord::PENDING, CorrectionRecord::PENDING])
        ->and(DB::table('afina_document_correction_settlements')->pluck('ref')->all())->toBe([ACC13B2['refund-a']])
        ->and(($this->items)())->toHaveCount(3);
});

it('asks once about the refunds whose shared review was closed before, and not about the one it named', function () {
    ($this->block)('refund-a', 'refund-b');
    $id = ($this->legacy)('refund-a', 'refund-b');
    ($this->record)($id, 'DOB-2');

    $raised = ($this->split)();
    $a = ($this->item)('refund-a');

    expect($raised)->toBe(1)
        ->and($a->isOpen())->toBeTrue()
        ->and([($this->item)('refund-b')->id, ($this->item)('refund-b')->status])->toBe([$id, ReviewItem::RESOLVED]);

    ($this->record)($a->id, 'DOB-1');

    expect(($this->split)())->toBe(0)
        ->and(($this->items)())->toHaveCount(2);
});

it('asks nothing about a refund that was recorded, taken back or adopted', function (string $how) {
    ($this->block)('refund-a', 'refund-b');
    $correction = ($this->item)('refund-a')->details['correction_id'];
    $id = ($this->legacy)('refund-a', 'refund-b');

    if ($how === 'recorded') {
        $c = (new CorrectionQueries())->find($correction);
        (new CorrectionLedger())->record(new Correction($c->originalId, $c->source, $c->key, $c->currency, $c->lines,
            issuedOn: '2026-12-08', route: Correction::EXTERNAL, evidence: 'DOB-1', actor: 'manager:1'));
    } elseif ($how === 'taken back') {
        (new CorrectionLedger())->abandon($correction, 'not_sent');
    } else {
        DB::table(CreditNotes::TABLE)->where('refund_ref', 'refund-a')->update(['status' => CreditNotes::CREATED, 'adopted_by' => 'manager:1']);
    }

    expect(($this->split)())->toBe(0)
        ->and(array_column(($this->items)(), 'id'))->toEqual([$id])
        ->and(($this->item)('refund-b')->id)->toBe($id);
})->with(['recorded', 'taken back', 'adopted']);

it('leaves a refund whose code is kept to its own delivery', function () {
    ($this->block)('refund-a', 'refund-b');
    ($this->legacy)('refund-a', 'refund-b');
    DB::table(CreditNotes::TABLE)->where('refund_ref', 'refund-a')->update(['blocked_code' => 'CREDIT_NOTE_LIMIT']);

    expect(($this->split)())->toBe(0)
        ->and(($this->items)())->toHaveCount(1);
});

it('closes the shared review when its refund got a review of its own meanwhile', function (bool $held) {
    ($this->block)('refund-a', 'refund-b');
    $own = (array) ($this->items)()[1];
    $id = ($this->legacy)('refund-a', 'refund-b');
    // The worker of the version before stopped after the shared review; the redelivery raised the refund's own.
    DB::table('efaktura_reviews')->insert($own);
    $held || ($this->unheld)();

    expect(($this->split)())->toBe(1)
        ->and($this->s['reviews']->find($id)->resolution)->toBe(['action' => 'superseded'])
        ->and($this->s['reviews']->find((int) $own['id'])->isOpen())->toBeTrue()
        ->and(($this->item)('refund-a')->isOpen())->toBeTrue()
        ->and(($this->split)())->toBe(0);
})->with([[true], [false]]);

it('changes nothing of an order when it stops halfway, and does it whole at the next run', function () {
    ($this->block)('refund-a', 'refund-b', 'refund-c');
    $id = ($this->legacy)('refund-a', 'refund-b', 'refund-c');
    $before = ($this->items)();
    DB::statement("CREATE TRIGGER stop_second BEFORE INSERT ON efaktura_reviews WHEN NEW.subject_key LIKE '%refund-b' BEGIN SELECT RAISE(ABORT, 'stopped'); END");
    $stopped = ($this->split)();
    $kept = ($this->items)();
    DB::statement('DROP TRIGGER stop_second');

    expect($stopped)->toBe(0)
        ->and($kept)->toEqual($before)
        ->and(($this->split)())->toBe(2)
        ->and(($this->item)('refund-c')->id)->toBe($id)
        ->and(($this->items)())->toHaveCount(3);
});

it('asks once when two runs read the shared review at the same time', function () {
    ($this->block)('refund-a', 'refund-b');
    ($this->legacy)('refund-a', 'refund-b');
    $inner = null;
    // The second run starts after the first one read the shared items, before it holds the order's lock.
    DB::listen(function ($query) use (&$inner): void {
        if ($inner === null && str_contains($query->sql, CreditNotes::TABLE)) {
            $inner = 0;
            $inner = ($this->split)();
        }
    });
    $outer = ($this->split)();

    expect([$inner, $outer])->toBe([1, 0])
        ->and(($this->items)())->toHaveCount(2)
        ->and(array_column(($this->items)(), 'count'))->toEqual([2, 1]);
});

it('undoes the order when a worker of the version before raises the shared review for another refund meanwhile', function () {
    ($this->block)('refund-a', 'refund-b');
    $other = ($this->item)('refund-a')->details;
    $id = ($this->legacy)('refund-a', 'refund-b');
    $before = ($this->items)();
    $raise = fn () => $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'CREDIT_NOTE_BLOCKED', $this->order, $other);
    $done = false;
    // After the shared item was read under the lock, before it is moved.
    DB::listen(function ($query) use (&$done, $raise): void {
        if (!$done && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'afina_document_corrections')) {
            $done = true;
            $raise();
        }
    });
    $first = ($this->split)();

    // The one connection of the suite takes the other worker's raise back too: it is made again.
    expect([$done, $first])->toBe([true, 0])
        ->and(($this->items)())->toEqual($before);

    $raise();

    expect(($this->split)())->toBe(1)
        ->and(($this->item)('refund-a')->id)->toBe($id)
        ->and(($this->item)('refund-b')->details['refund_id'])->toBe(ACC13B2['refund-b']);
});

it('raises one item when two workers tell the same refund at the same time', function () {
    ($this->block)('refund-a');
    DB::table('efaktura_reviews')->where('code', 'CREDIT_NOTE_BLOCKED')->delete();
    DB::table(CreditNotes::TABLE)->update(['blocked_code' => 'CREDIT_NOTE_LIMIT']);
    $refund = fn () => $this->s['delivery']->refund($this->s['connection']->id(), efakturaRefunded(['amount' => 4100, 'factId' => 'refund-a', 'refundId' => ACC13B2['refund-a']]));
    $inner = null;
    // The second worker runs after the first one found no open item, before it inserts one.
    DB::listen(function ($query) use (&$inner, $refund): void {
        if ($inner === null && str_contains($query->sql, 'efaktura_reviews')) {
            $inner = false;
            $inner = $refund();
        }
    });
    $outer = $refund();

    expect($inner->receipt['review_id'])->toBe(($this->item)('refund-a')->id)
        ->and($outer->receipt['review_id'])->toBe($inner->receipt['review_id'])
        ->and(($this->items)())->toHaveCount(1);
});

it('tells a refund with its code kept again in the same item', function () {
    ($this->block)('refund-a');
    DB::table(CreditNotes::TABLE)->update(['blocked_code' => 'CREDIT_NOTE_LIMIT']);
    $refund = fn () => $this->s['delivery']->refund($this->s['connection']->id(), efakturaRefunded(['amount' => 4100, 'factId' => 'refund-a', 'refundId' => ACC13B2['refund-a']]));

    expect($refund()->receipt['review_id'])->toBe(($this->item)('refund-a')->id)
        ->and($refund()->receipt)->toMatchArray(['skipped' => 'blocked'])
        ->and(($this->items)())->toHaveCount(1);
});

it('finds the refund by its own data when aFina held no correction, also among equal amounts', function (bool $closed) {
    ($this->block)('refund-a', 'refund-b');
    ($this->unheld)();
    // Named the last raised here: the first refund, not the last row.
    $id = ($this->legacy)('refund-b', 'refund-a');
    $closed && $this->s['reviews']->resolve($id, 'manager:4', 'Done.');

    expect(($this->split)())->toBe(1)
        ->and(($this->item)('refund-a')->id)->toBe($id)
        ->and(($this->item)('refund-b')->details)->toMatchArray(['refund_id' => ACC13B2['refund-b']])
        ->and(($this->item)('refund-b')->details)->not->toHaveKey('correction_id')
        ->and(($this->split)())->toBe(0);
})->with([[false], [true]]);

it('asks about every refund alike when nothing tells which one a shared review named', function (bool $closed) {
    ($this->block)('refund-a', 'refund-b');
    ($this->unheld)();
    // Named the first refund, raised last after a retry.
    $id = ($this->legacy)('refund-b', 'refund-a');
    DB::table('afina_deliveries')->delete();
    $closed && $this->s['reviews']->resolve($id, 'manager:4', 'Done.');
    $raised = ($this->split)();
    $again = ($this->split)();
    $open = array_filter([($this->item)('refund-a'), ($this->item)('refund-b')], static fn (ReviewItem $i) => $i->isOpen());

    $shared = $this->s['reviews']->find($id);

    expect([$raised, $again])->toBe([2, 0])
        ->and($open)->toHaveCount(2)
        // It stays on the order: closed as the person left it, or now that each refund is asked about.
        ->and([$shared->subjectKey, $shared->isOpen()])->toBe([$this->order, false])
        ->and($shared->details['refund_id'] ?? null)->toBe(ACC13B2['refund-a']);
})->with([[false], [true]]);

it('names no refund when aFina no longer has its event', function () {
    ($this->block)('refund-a', 'refund-b');
    ($this->legacy)('refund-a', 'refund-b');
    DB::table('afina_deliveries')->delete();
    ($this->split)();

    expect(($this->item)('refund-a')->details)->toHaveKeys(['correction_id', 'amount_minor', 'code'])
        ->and(($this->item)('refund-a')->details)->not->toHaveKeys(['refund_id', 'refunded_on', 'payment_id']);
});

it('keeps two refunds with long refs apart', function () {
    ($this->block)('refund-a');
    $row = ($this->row)('refund-a');
    $subject = static fn (string $ref): string => CreditNoteIssuer::rowSubject(new \Elcreator\aFinaEfaktura\Refunds\CreditNote($row->id, $ref, $row->invoiceId, 1, 'EUR', 1, [], 'blocked', null, null, false,
        commerceSource: $row->commerceSource, orderLocalId: $row->orderLocalId));

    expect(strlen($subject(str_repeat('x', 190) . 'a')))->toBeLessThanOrEqual(128)
        ->and($subject(str_repeat('x', 190) . 'a'))->not->toBe($subject(str_repeat('x', 190) . 'b'));
});

it('runs with the scheduled poll', function () {
    ($this->block)('refund-a', 'refund-b');
    ($this->legacy)('refund-a', 'refund-b');
    $command = new PollCommand();
    $input = new \Symfony\Component\Console\Input\ArrayInput([], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new \Illuminate\Console\OutputStyle($input, new \Symfony\Component\Console\Output\BufferedOutput()));
    $code = Container::getInstance()->call([$command, 'handle'], ['connections' => $this->s['connections'], 'poller' => $this->s['poller'],
        'queue' => $this->s['inboundQueue'], 'settings' => $this->s['settings'], 'answers' => null, 'statuses' => null, 'blocked' => $this->blockedReviews]);

    expect($code)->toBe(0)
        ->and(($this->items)())->toHaveCount(2);
});
