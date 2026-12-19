<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The review queue on `efaktura_reviews` (spec §20.3): one open item per connection, code and subject, closing
 * frees the slot, details without personal data, and settle() ending or parking a delivery.
 */

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Http\OutcomeMapper;
use Elcreator\aFinaEfaktura\Review\ReviewItem;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Settings;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    efakturaBoot();
    $this->queue = new ReviewQueue();
    $this->connection = efakturaBareConnection(FakeEfaktura::ORG);
    $this->raise = fn (string $code = 'BUYER_IDS_MISMATCH', string $subject = 'order:demo-shop:1001', array $details = []) => $this->queue->raise($this->connection->id(), 'test', $code, $subject, $details);
});

it('opens an item, counts a repeat on it with fresh details, and keeps one row', function () {
    $first = ($this->raise)(details: ['fields' => ['dic']]);
    $again = ($this->raise)(details: ['fields' => ['dic', 'ic_dph']]);

    expect($first->isOpen())->toBeTrue()
        ->and($first->count)->toBe(1)
        ->and($again->id)->toBe($first->id)
        ->and($again->count)->toBe(2)
        ->and($again->details)->toBe(['fields' => ['dic', 'ic_dph']])
        ->and(DB::table(ReviewQueue::TABLE)->count())->toBe(1);
});

it('keeps the last recheck of an open item when the same hold is raised again', function () {
    $first = ($this->raise)('PEPPOL_NO_RECIPIENT', details: ['reason' => 'not_registered', 'order_id' => '1001']);
    $this->queue->noteRecheck($first->id, ['recheck' => 'not_registered', 'recheck_at' => '2026-12-08T10:00:00Z', 'recheck_by' => 'manager:7'], 'Asked them.');

    $again = ($this->raise)('PEPPOL_NO_RECIPIENT', details: ['reason' => 'unknown', 'order_id' => '1001']);

    expect($again->count)->toBe(2)
        ->and($again->details)->toBe(['order_id' => '1001', 'reason' => 'unknown', 'recheck' => 'not_registered',
            'recheck_at' => '2026-12-08T10:00:00Z', 'recheck_by' => 'manager:7'])
        ->and($this->queue->recheckReason($first->id))->toBe('Asked them.');
});

it('keeps a recheck reason out of details, whatever note() is given, and clears it for an agent that gave none (EF10b)', function () {
    $item = ($this->raise)('PEPPOL_NO_RECIPIENT', 'order:1001', ['order_id' => '1001']);
    $this->queue->note($item->id, ['recheck_reason' => 'Jana Novakova, +421 900 123 456']);

    expect($this->queue->find($item->id)->details)->toBe(['order_id' => '1001'])
        ->and($this->queue->recheckReason($item->id))->toBeNull();

    $this->queue->noteRecheck($item->id, ['recheck' => 'unknown'], '  Called Jana Novakova  ');
    expect($this->queue->recheckReason($item->id))->toBe('Called Jana Novakova');

    $this->queue->noteRecheck($item->id, ['recheck' => 'unknown'], null);
    expect($this->queue->recheckReason($item->id))->toBeNull()
        ->and($this->queue->find($item->id)->details)->toBe(['order_id' => '1001', 'recheck' => 'unknown']);
});

it('moves reasons kept in details by an earlier version to the audit column (EF10b migration)', function () {
    $item = ($this->raise)('PEPPOL_NO_RECIPIENT', 'order:1001', ['order_id' => '1001']);
    $migration = require efakturaPath('database/migrations/2026_12_14_200010_add_efaktura_review_recheck_reason.php');
    $migration->down();
    DB::table(ReviewQueue::TABLE)->where('id', $item->id)->update(['details' => json_encode(['order_id' => '1001', 'recheck_reason' => 'Called Jana'])]);

    $migration->up();

    expect($this->queue->find($item->id)->details)->toBe(['order_id' => '1001'])
        ->and($this->queue->recheckReason($item->id))->toBe('Called Jana');
});

it('moves every reason of more than one chunk and resumes after the column exists without overwriting a newer reason (EF10b migration)', function () {
    $migration = require efakturaPath('database/migrations/2026_12_14_200010_add_efaktura_review_recheck_reason.php');
    $migration->down();
    $now = '2026-12-14 10:00:00';
    $rows = [];

    for ($i = 1; $i <= 1200; $i++) {
        $rows[] = [
            'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-000000000001', 'environment' => 'test', 'code' => 'PEPPOL_NO_RECIPIENT',
            'subject_key' => 'order:' . $i, 'details' => json_encode(['recheck_reason' => 'Reason ' . $i]), 'created_at' => $now, 'updated_at' => $now,
        ];
    }

    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table(ReviewQueue::TABLE)->insert($chunk);
    }

    // An interrupted run: the column exists, and one review already got a newer reason.
    Schema::table(ReviewQueue::TABLE, fn ($table) => $table->string('recheck_reason', 500)->nullable());
    DB::table(ReviewQueue::TABLE)->where('subject_key', 'order:7')->update(['recheck_reason' => 'Newer reason']);

    $migration->up();

    expect(DB::table(ReviewQueue::TABLE)->where('details', 'like', '%recheck_reason%')->count())->toBe(0)
        ->and(DB::table(ReviewQueue::TABLE)->whereNull('recheck_reason')->count())->toBe(0)
        ->and(DB::table(ReviewQueue::TABLE)->where('subject_key', 'order:1200')->value('recheck_reason'))->toBe('Reason 1200')
        ->and(DB::table(ReviewQueue::TABLE)->where('subject_key', 'order:7')->value('recheck_reason'))->toBe('Newer reason');
});

it('puts the reasons back into details on rollback and moves them again on the next run (EF10b migration)', function () {
    $migration = require efakturaPath('database/migrations/2026_12_14_200010_add_efaktura_review_recheck_reason.php');
    $migrated = ($this->raise)('PEPPOL_NO_RECIPIENT', 'order:1001', ['order_id' => '1001']);
    $kept = ($this->raise)('PEPPOL_NO_RECIPIENT', 'order:1002', ['order_id' => '1002']);
    $none = ($this->raise)('PEPPOL_NO_RECIPIENT', 'order:1003', ['order_id' => '1003']);
    $migration->down();
    DB::table(ReviewQueue::TABLE)->where('id', $migrated->id)->update(['details' => json_encode(['order_id' => '1001', 'recheck_reason' => 'Called Jana'])]);
    $migration->up();
    $this->queue->noteRecheck($kept->id, ['recheck' => 'unknown'], 'Newer reason');

    $migration->down();

    expect(Schema::hasColumn(ReviewQueue::TABLE, 'recheck_reason'))->toBeFalse()
        ->and($this->queue->find($migrated->id)->details)->toBe(['order_id' => '1001', 'recheck_reason' => 'Called Jana'])
        ->and($this->queue->find($kept->id)->details['recheck_reason'])->toBe('Newer reason')
        ->and($this->queue->find($none->id)->details)->toBe(['order_id' => '1003']);

    $migration->up();

    expect($this->queue->recheckReason($migrated->id))->toBe('Called Jana')
        ->and($this->queue->recheckReason($kept->id))->toBe('Newer reason')
        ->and($this->queue->find($kept->id)->details)->toBe(['order_id' => '1002', 'recheck' => 'unknown']);
});

it('merges a recheck and counts a repeat each under a row lock inside a transaction (review ef10-c)', function () {
    $first = ($this->raise)('PEPPOL_NO_RECIPIENT', details: ['reason' => 'not_registered']);
    // SQLite drops FOR UPDATE from the SQL, so the grammar records the lock each query asks for.
    $db = DB::connection();
    $log = [];
    $db->setQueryGrammar(new class($db, $log) extends SQLiteGrammar {
        public function __construct(Connection $connection, private array &$log)
        {
            parent::__construct($connection);
        }

        protected function compileLock(Builder $query, $value)
        {
            $this->log[] = ['lock' => $value, 'level' => $query->getConnection()->transactionLevel()];

            return parent::compileLock($query, $value);
        }
    });
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, ReviewQueue::TABLE)) {
            $writes[] = DB::transactionLevel();
        }
    });
    $outside = DB::transactionLevel();

    $this->queue->note($first->id, ['recheck' => 'not_registered']);
    ($this->raise)('PEPPOL_NO_RECIPIENT', details: ['reason' => 'unknown']);

    expect($log)->toBe([['lock' => true, 'level' => $outside + 1], ['lock' => true, 'level' => $outside + 1]])
        ->and($writes)->toBe([$outside + 1, $outside + 1]);
});

it('counts on an open row written by another process', function () {
    // Another process's row, written straight to the table.
    DB::table(ReviewQueue::TABLE)->insert(['connection_id' => $this->connection->id(), 'environment' => 'test', 'code' => 'BUYER_IDS_MISMATCH',
        'subject_key' => 'order:demo-shop:1001', 'count' => 1, 'status' => 'open', 'open_marker' => true, 'created_at' => '2026-12-08 10:00:00', 'updated_at' => '2026-12-08 10:00:00']);

    $item = ($this->raise)();

    expect($item->count)->toBe(2)->and(DB::table(ReviewQueue::TABLE)->count())->toBe(1);
});

it('keeps items of other codes, subjects and connections apart', function () {
    $a = ($this->raise)();
    $b = ($this->raise)('BUYER_ICO_INVALID');
    $c = ($this->raise)(subject: 'order:demo-shop:1002');
    $d = $this->queue->raise(efakturaBareConnection('org-b')->id(), 'test', 'BUYER_IDS_MISMATCH', 'order:demo-shop:1001');

    expect(array_unique([$a->id, $b->id, $c->id, $d->id]))->toHaveCount(4);
});

it('resolves with a resolution and dismisses, refuses closing twice, and opens a new item when the problem returns', function () {
    $item = ($this->raise)();

    $resolved = $this->queue->resolve($item->id, 'manager:7', 'Buyer confirmed the DIČ; order corrected.', ['action' => 'order_corrected', 'basis_note' => 'Jana Testová by phone', 'path' => 'Call Jana']);
    $twice = efakturaCatch(fn () => $this->queue->dismiss($item->id, 'manager:7', 'again'));
    $new = ($this->raise)();
    $dismissed = $this->queue->dismiss($new->id, 'manager:7', 'Duplicate order.');

    expect($resolved->status)->toBe(ReviewItem::RESOLVED)
        ->and($resolved->resolvedBy)->toBe('manager:7')
        ->and($resolved->resolution)->toBe(['action' => 'order_corrected'])
        ->and($twice)->toBeInstanceOf(\RuntimeException::class)
        ->and($new->id)->not->toBe($item->id)
        ->and($new->count)->toBe(1)
        ->and($dismissed->status)->toBe(ReviewItem::DISMISSED)
        ->and($dismissed->resolution)->toBeNull()
        ->and($this->queue->findOpen($this->connection->id(), 'BUYER_IDS_MISMATCH', 'order:demo-shop:1001'))->toBeNull();
});

it('needs an operator and a reason to close, and masks email addresses in the reason', function () {
    $item = ($this->raise)();

    expect(efakturaCatch(fn () => $this->queue->resolve($item->id, '', 'x')))->toBeInstanceOf(\InvalidArgumentException::class)
        ->and(efakturaCatch(fn () => $this->queue->resolve($item->id, 'manager:7', ' ')))->toBeInstanceOf(\InvalidArgumentException::class)
        ->and($this->queue->resolve($item->id, 'manager:7', 'Asked buyer@example.test')->reason)->not->toContain('buyer@example.test');
});

it('refuses malformed codes and subject keys', function (string $code, string $subject) {
    expect(efakturaCatch(fn () => ($this->raise)($code, $subject)))->toBeInstanceOf(\InvalidArgumentException::class);
})->with([
    ['buyer_ids', 'order:1'],
    ['AB', 'order:1'],
    ['BUYER_IDS_MISMATCH', ''],
    ['BUYER_IDS_MISMATCH', str_repeat('x', 129)],
]);

it('lists open items by pages and filters, and those of one subject', function () {
    $ids = [];

    foreach (range(1, 5) as $n) {
        $ids[] = ($this->raise)(subject: "order:demo-shop:{$n}")->id;
    }

    $ico = ($this->raise)('BUYER_ICO_INVALID', 'order:demo-shop:1');
    $this->queue->dismiss($ids[4], 'manager:7', 'done');
    $page1 = $this->queue->pending($this->connection->id(), null, 2);
    $page2 = $this->queue->pending($this->connection->id(), null, 2, end($page1)->id);

    expect(array_map(static fn (ReviewItem $i) => $i->id, $page1))->toBe([$ids[0], $ids[1]])
        ->and(array_map(static fn (ReviewItem $i) => $i->id, $page2))->toBe([$ids[2], $ids[3]])
        ->and($this->queue->pending(null, 'BUYER_ICO_INVALID'))->toHaveCount(1)
        ->and($this->queue->pending('other'))->toBe([])
        ->and(array_map(static fn (ReviewItem $i) => $i->code, $this->queue->openFor($this->connection->id(), 'order:demo-shop:1')))->toBe(['BUYER_IDS_MISMATCH', 'BUYER_ICO_INVALID'])
        ->and($this->queue->find($ico->id)?->code)->toBe('BUYER_ICO_INVALID')
        ->and($this->queue->find(999))->toBeNull();
});

it('stores only allowed keys with values of their kind, so no personal data under any key', function () {
    $details = ['fields' => ['dic', 'ic_dph'], 'resume_at' => '2027-01-01T00:05:00Z', 'count' => 3, 'order_id' => '1001', 'code' => 'PEPPOL_NO_RECIPIENT',
        'buyer_email' => 'buyer@example.test', 'name' => 'Jana Testová', 'note' => 'Jana Testová, +421900000001', 'value' => 'Testová 1, Bratislava',
        'reason' => 'call +421900000001', 'nested' => ['a' => 1], 'flag' => true];

    $safe = ReviewQueue::safeDetails($details);

    expect($safe)->toBe(['fields' => ['dic', 'ic_dph'], 'code' => 'PEPPOL_NO_RECIPIENT', 'resume_at' => '2027-01-01T00:05:00Z', 'count' => 3, 'order_id' => '1001'])
        ->and(($this->raise)(details: $details)->details)->toBe($safe);
});

it('drops an allowed key whose value is free text or of another kind', function (string $key, mixed $value) {
    expect(ReviewQueue::safeDetails([$key => $value]))->toBe([]);
})->with([
    'name in fields' => ['fields', ['dic', 'Jana Testová']],
    'too many fields' => ['fields', array_fill(0, 21, 'dic')],
    'phone as an id' => ['order_id', '+421 900 000 001'],
    'address as an id' => ['order_id', 'Testová 1'],
    'text as a code' => ['code', 'call the buyer'],
    'text as a date' => ['resume_at', 'tomorrow at noon'],
    'negative count' => ['count', -1],
    'string count' => ['count', '3'],
    'map as codes' => ['codes', ['a' => 'BUYER_IDS_MISMATCH']],
]);

it('keeps the details its own callers send', function () {
    $error = efakturaCatch(fn () => (new BuyerPayload(new Settings(efakturaPackage())))->build($this->connection,
        efakturaOrder(['customer' => efakturaCustomer(['taxId' => '2099000999'])])));

    $this->queue->settle($error, $this->connection);

    expect($this->queue->pending($this->connection->id())[0]->details)->toBe(['fields' => ['dic', 'ic_dph']]);
});

it('bounds a long order subject so the review is still recorded, and keeps two long subjects apart', function () {
    $long = fn (string $id) => efakturaOrder(['source' => str_repeat('s', 64), 'localId' => str_repeat('9', 100) . $id,
        'customer' => efakturaCustomer(['taxId' => '2099000999'])]);
    $subjects = [BuyerPayload::subjectKey($long('1')), BuyerPayload::subjectKey($long('2'))];

    foreach (['1', '2'] as $id) {
        $this->queue->settle(efakturaCatch(fn () => (new BuyerPayload(new Settings(efakturaPackage())))->build($this->connection, $long($id))), $this->connection);
    }

    expect(strlen($subjects[0]))->toBe(ReviewQueue::SUBJECT_MAX)
        ->and($subjects[0])->not->toBe($subjects[1])
        ->and($subjects[0])->toStartWith('order:ssss')
        ->and(BuyerPayload::subjectKey(efakturaOrder()))->toBe('order:' . EFAKTURA_TEST_SOURCE . ':' . efakturaOrder()->localId)
        ->and(strlen(ReviewQueue::subject(str_repeat('ž', 100))))->toBeLessThanOrEqual(ReviewQueue::SUBJECT_MAX)
        ->and(mb_check_encoding(ReviewQueue::subject(str_repeat('ž', 100)), 'UTF-8'))->toBeTrue()
        ->and(array_map(static fn (ReviewItem $i) => $i->subjectKey, $this->queue->pending($this->connection->id())))->toBe($subjects);
});

it('settles a review into a succeeded delivery with the item id, or a park when it waits for an event', function () {
    $done = $this->queue->settle(new ReviewRequired('BUYER_IDS_MISMATCH', 'DIČ differs.', 'order:demo-shop:1001', ['fields' => ['dic', 'ic_dph']]), $this->connection);
    $item = $this->queue->findOpen($this->connection->id(), 'BUYER_IDS_MISMATCH', 'order:demo-shop:1001');
    $wake = ['source' => 'afinaefaktura', 'entity_type' => 'review', 'entity_id' => '1'];
    $parked = $this->queue->settle(new ReviewRequired('PEPPOL_NO_RECIPIENT', 'Not on Peppol.', 'order:demo-shop:1002', [], true, [$wake]), $this->connection);

    expect($done->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($done->receipt)->toBe(['review' => 'BUYER_IDS_MISMATCH', 'review_id' => $item->id])
        ->and($parked->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($parked->code)->toBe('PEPPOL_NO_RECIPIENT')
        ->and(array_map(static fn ($s) => $s->key(), $parked->wakeOn))->toBe(['afinaefaktura/review/1', 'afinaefaktura/review/' . $this->queue->findOpen($this->connection->id(), 'PEPPOL_NO_RECIPIENT', 'order:demo-shop:1002')->id])
        ->and($this->queue->pending($this->connection->id()))->toHaveCount(2);
});

it('wakes the delivery parked on a review when the review is resolved or dismissed, after the close commits, and nothing else', function () {
    $park = function (string $order, string $id) {
        $outcome = $this->queue->settle(new ReviewRequired('PEPPOL_NO_RECIPIENT', 'Not on Peppol.', "order:demo-shop:{$order}", [], true), $this->connection);
        DB::table('afina_deliveries')->insert(['id' => $id, 'event_id' => "event-{$id}", 'consumer_id' => 'efaktura.test', 'status' => 'parked',
            'next_at' => '2099-01-01 00:00:00.000', 'created_at' => '2026-12-08 10:00:00.000', 'updated_at' => '2026-12-08 10:00:00.000']);
        Parking::remember(DB::connection(), $id, $outcome->wakeOn);

        return $this->queue->findOpen($this->connection->id(), 'PEPPOL_NO_RECIPIENT', "order:demo-shop:{$order}");
    };
    $due = fn (string $id) => DB::table('afina_deliveries')->where('id', $id)->value('next_at') < '2099-01-01';
    $a = $park('1', 'd-1');
    $b = $park('2', 'd-2');
    $c = $park('3', 'd-3');
    $unrelated = ($this->raise)('BUYER_IDS_MISMATCH', 'order:demo-shop:9');

    $this->queue->dismiss($unrelated->id, 'manager:7', 'Not needed.');
    $untouched = [$due('d-1'), $due('d-2'), $due('d-3')];
    $this->queue->resolve($a->id, 'manager:7', 'Buyer agreed to e-mail delivery.', ['action' => 'email_pdf']);
    $this->queue->dismiss($b->id, 'manager:7', 'Order cancelled.');
    $inTransaction = DB::transaction(function () use ($c, $due) {
        $this->queue->resolve($c->id, 'manager:7', 'Done.');

        return $due('d-3');
    });

    expect($untouched)->toBe([false, false, false])
        ->and([$due('d-1'), $due('d-2')])->toBe([true, true])
        ->and($inTransaction)->toBeFalse()
        ->and($due('d-3'))->toBeTrue()
        ->and(ReviewQueue::wakeSubject($a->id)->key())->toBe("afinaefaktura/review/{$a->id}");
});

it('maps a review without a queue to a permanent failure with its remedy', function () {
    $outcome = (new OutcomeMapper())->map(new ReviewRequired('BUYER_IDS_MISMATCH', 'DIČ differs.', 'order:demo-shop:1001'));

    expect([$outcome->kind, $outcome->remedy])->toBe([DeliveryOutcome::PERMANENT, 'aFinaEfaktura::global.remedy_buyer_ids_mismatch']);
});
