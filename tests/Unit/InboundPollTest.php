<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Console\PollCommand;
use Elcreator\aFinaEfaktura\Documents\DocumentRecorder;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Inbound\InboundFacts;
use Elcreator\aFinaEfaktura\Inbound\InboundJob;
use Elcreator\aFinaEfaktura\Inbound\PollJob;
use Elcreator\aFinaEfaktura\Inbound\SentDocuments;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\FakeResponse;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->boot = function (array $package = []): void {
        $this->s = efakturaInbound($this->fake, $package);
        $this->connection = $this->s['connection'];
    };
    ($this->boot)();
    $this->send = function (string $order = '1001'): array {
        $this->s['orders']->put(efakturaOrder(['localId' => $order]));
        $this->s['delivery']->payment($this->connection->id(), efakturaCaptured(['orderId' => $order]));
        $invoice = array_values(array_filter($this->fake->invoices(), static fn (array $i) => ($i['order_number'] ?? null) === $order))[0] ?? array_values($this->fake->invoices())[0];

        return [$invoice['id'], $this->s['orderRefs']->documentId($this->connection, efakturaOrder(['localId' => $order]))];
    };
    $this->poll = function (int $seconds = 0): array {
        efakturaTravel($this->fake, $seconds);
        $receipt = $this->s['poller']->run($this->connection);
        efakturaWork($this->s);

        return $receipt;
    };
    $this->document = fn (string $id) => $this->s['queries']->find($id);
    $this->scope = fn () => new CheckpointScope('afinaefaktura/' . $this->connection->id() . '/poll', 'events', $this->connection->id(), '', 'test');
});

it('reads a send every poll.minutes for 2 hours, then hourly, then daily, and stops after 14 days', function () {
    $sent = new DateTimeImmutable('2026-12-08T10:00:00Z');
    $at = fn (string $offset) => SentDocuments::nextPoll($sent, $sent->modify($offset), 5)?->format('Y-m-d H:i');

    expect($at('+1 minute'))->toBe('2026-12-08 10:06')
        ->and($at('+119 minutes'))->toBe('2026-12-08 12:04')
        ->and($at('+2 hours'))->toBe('2026-12-08 13:00')
        ->and($at('+47 hours'))->toBe('2026-12-10 10:00')
        ->and($at('+48 hours'))->toBe('2026-12-11 10:00')
        ->and($at('+14 days -1 second'))->toBe('2026-12-23 09:59')
        ->and($at('+14 days'))->toBeNull();
});

it('watches a send from the moment efaktura.sk accepted it, and confirms SENT by polling without any webhook', function () {
    [$invoiceId, $documentId] = ($this->send)();
    // Only the poller reads the send here.
    DB::table('afina_jobs')->where('job_type', DocumentRecorder::JOB)->delete();
    $row = $this->s['sent']->find($this->connection->id(), $invoiceId);

    $early = ($this->poll)(60);
    $due = ($this->poll)(240);
    $row2 = $this->s['sent']->find($this->connection->id(), $invoiceId);

    expect($row->next_poll_at)->toBe('2026-12-08 10:05:00')
        ->and($row->document_id)->toBe($documentId)
        ->and($early['queued'])->toBe([])
        ->and($due['queued'])->toBe([$invoiceId])
        ->and(($this->document)($documentId)->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::ACCEPTED)
        ->and(($this->document)($documentId)->original())->not->toBeNull()
        ->and($row2->settled_at)->not->toBeNull()
        ->and($row2->next_poll_at)->toBeNull()
        ->and($row2->state)->toBe('SENT')
        ->and($this->s['poller']->due($this->connection))->toBeFalse();
});

it('raises PEPPOL_STATUS_UNKNOWN once when a send is neither confirmed nor refused within 14 days, and reads it no more', function () {
    $this->fake->switch('peppol_settle_seconds', 30 * 86400);
    [$invoiceId] = ($this->send)();

    for ($i = 0; $i < 20; $i++) {
        ($this->poll)(86400);
    }

    $row = $this->s['sent']->find($this->connection->id(), $invoiceId);
    $again = ($this->poll)(86400);

    expect(DB::table('efaktura_reviews')->where('code', ReviewRequired::PEPPOL_STATUS_UNKNOWN)->count())->toBe(1)
        ->and($row->status_unknown_at)->not->toBeNull()
        ->and($row->next_poll_at)->toBeNull()
        ->and($again['queued'])->toBe([])
        ->and($again['status_unknown'])->toBe([]);
});

it('discovers a send made before the watch existed, from the create intents, and flags it after 14 days without a webhook', function () {
    $this->fake->switch('peppol_settle_seconds', 30 * 86400);
    [$invoiceId, $documentId] = ($this->send)();
    [, $settledDocument] = ($this->send)('1002');
    $settledId = (string) DB::table('efaktura_create_intents')->where('order_local_id', '1002')->value('invoice_id');
    // A send K44 already holds as accepted needs no watch.
    $this->s['registry']->transition($settledDocument, new \Elcreator\aFina\Documents\StatusReport(DocumentStatus::SUBMISSION, DocumentStatus::ACCEPTED,
        $this->fake->now(), null, aFinaEfakturaServiceProvider::PROVIDER));
    // As before the upgrade: no watch rows, and the original jobs long given up.
    DB::table(SentDocuments::TABLE)->delete();
    DB::table('afina_jobs')->delete();

    efakturaTravel($this->fake, 3600);
    $due = $this->s['poller']->due($this->connection);
    $first = ($this->poll)();
    $row = $this->s['sent']->find($this->connection->id(), $invoiceId);
    $second = ($this->poll)(60);

    for ($i = 0; $i < 15; $i++) {
        ($this->poll)(86400);
    }

    expect($due)->toBeTrue()
        ->and($settledId)->not->toBe($invoiceId)
        ->and($first['discovered'] ?? [])->toBe([$invoiceId])
        ->and($row->document_id)->toBe($documentId)
        ->and($row->sent_at)->toBe('2026-12-08 10:00:00')
        ->and($second)->not->toHaveKey('discovered')
        ->and($this->s['sent']->find($this->connection->id(), $settledId))->toBeNull()
        ->and($this->s['sent']->find($this->connection->id(), $invoiceId)->status_unknown_at)->not->toBeNull()
        ->and(DB::table('efaktura_reviews')->where('code', ReviewRequired::PEPPOL_STATUS_UNKNOWN)->count())->toBe(1);
});

it('watches a discovered send from the send, not from an invoice created 20 days before it', function () {
    $this->fake->switch('peppol_settle_seconds', 30 * 86400);
    [$invoiceId] = ($this->send)();
    // The invoice was created 20 days before efaktura.sk took its send.
    DB::table('efaktura_create_intents')->update(['attempt_at' => '2026-11-18 10:00:00', 'updated_at' => '2026-11-18 10:00:00']);
    DB::table(SentDocuments::TABLE)->delete();
    DB::table('afina_jobs')->delete();

    $first = ($this->poll)(3600);
    $row = $this->s['sent']->find($this->connection->id(), $invoiceId);

    expect($first['discovered'] ?? [])->toBe([$invoiceId])
        ->and($row->sent_at)->toBe('2026-12-08 10:00:00')
        ->and($row->status_unknown_at)->toBeNull()
        ->and($first['status_unknown'])->toBe([])
        ->and($first['queued'])->toBe([$invoiceId])
        ->and(DB::table('efaktura_reviews')->where('code', ReviewRequired::PEPPOL_STATUS_UNKNOWN)->count())->toBe(0);
});

it('leaves a watch row due when its read cannot be queued, and queues it on the retry', function () {
    [$invoiceId] = ($this->send)();
    DB::table('afina_jobs')->delete();
    $inner = $this->s['queue'];
    $failing = new class ($inner) implements \Elcreator\aFina\Jobs\TaskQueue {
        public int $failures = 1;

        public function __construct(private readonly \Elcreator\aFina\Jobs\TaskQueue $inner)
        {
        }

        public function enqueue(\Elcreator\aFina\Jobs\JobRequest $request): \Elcreator\aFina\Jobs\JobId
        {
            if ($this->failures-- > 0) {
                throw new \Elcreator\aFina\Jobs\JobException('The queue is down.');
            }

            return $this->inner->enqueue($request);
        }

        public function requestCancel(\Elcreator\aFina\Jobs\JobId $id): void
        {
            $this->inner->requestCancel($id);
        }

        public function status(\Elcreator\aFina\Jobs\JobId $id): \Elcreator\aFina\Jobs\JobStatus
        {
            return $this->inner->status($id);
        }
    };
    $poller = new \Elcreator\aFinaEfaktura\Inbound\Poller($this->s['clients'], $this->s['checkpoints'], $this->s['queries'], $this->s['sent'], $this->s['facts'],
        new \Elcreator\aFinaEfaktura\Inbound\InboundQueue($failing), $this->s['reviews'], $this->s['settings'], $this->s['clock']);
    efakturaTravel($this->fake, 300);
    $before = $this->s['sent']->find($this->connection->id(), $invoiceId);

    $error = efakturaCatch(fn () => $poller->run($this->connection));
    $kept = $this->s['sent']->find($this->connection->id(), $invoiceId);
    $retry = $poller->run($this->connection);
    $after = $this->s['sent']->find($this->connection->id(), $invoiceId);

    expect($error)->toBeInstanceOf(\Elcreator\aFina\Jobs\JobException::class)
        ->and($kept->next_poll_at)->toBe($before->next_poll_at)
        ->and((int) $kept->polls)->toBe((int) $before->polls)
        ->and($kept->revision)->toBe($before->revision)
        ->and($retry['queued'])->toBe([$invoiceId])
        ->and($after->next_poll_at)->not->toBe($before->next_poll_at)
        ->and(DB::table('afina_jobs')->where('job_type', InboundJob::TYPE)->count())->toBe(1);
});

it('folds a poll and a webhook of the same invoice into one queued read', function () {
    [$invoiceId] = ($this->send)();
    efakturaTravel($this->fake, 300);

    $this->s['poller']->run($this->connection);
    $this->s['inboundQueue']->document($this->connection, $invoiceId);

    expect(DB::table('afina_jobs')->where('job_type', InboundJob::TYPE)->whereIn('status', ['queued', 'pending'])->count())->toBeLessThanOrEqual(1)
        ->and(DB::table('afina_jobs')->where('job_type', InboundJob::TYPE)->count())->toBe(1);
});

it('asks for the archive again after a late SENT when the original job had given up and only a preview is served', function () {
    [$invoiceId, $documentId] = ($this->send)();
    $this->s['orderRefs']->update($this->connection, EFAKTURA_TEST_SOURCE, '1001', ['original' => OrderReferences::GIVEN_UP]);
    DB::table('afina_jobs')->where('job_type', DocumentRecorder::JOB)->delete();
    $this->fake->inject(Fault::previewUbl(), 'GET', 'invoices/*/xml', 5);

    ($this->poll)(300);

    expect(($this->document)($documentId)->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::ACCEPTED)
        ->and(($this->document)($documentId)->original())->toBeNull()
        ->and(DB::table('afina_jobs')->where('job_type', DocumentRecorder::JOB)->count())->toBe(1);
});

// ---- The Peppol event list (from 2027) -------------------------------------------------------------------------

it('reads no event list before poll.events_from', function () {
    expect(($this->poll)()['events'])->toBe('not_yet')
        ->and($this->fake->calls('GET', 'peppol/events'))->toBe([]);
});

it('takes a lost report webhook from the event list, counts events of other invoices, and moves the window', function () {
    efakturaFreeze($this->fake, '2027-01-04T09:00:00Z');
    [$invoiceId, $documentId] = ($this->send)();
    ($this->poll)(300);
    $this->fake->webhooks()->reported(FakeEfaktura::ORG, $invoiceId);
    $this->fake->state()->organizations[FakeEfaktura::ORG]['events'][] = ['id' => 'ev-x', 'type' => 'fs_report.accepted', 'invoice_id' => 'not-ours', 'at' => $this->fake->now()->getTimestamp()];

    $receipt = ($this->poll)(3600);
    $cursor = $this->s['checkpoints']->get(($this->scope)())->cursor;

    expect($receipt)->toMatchArray(['reports' => 1, 'unmatched' => 1, 'events_saved' => true])
        ->and(($this->document)($documentId)->status(DocumentStatus::REPORTING))->toBe('reported')
        ->and(DB::table(InboundFacts::TABLE)->where('source', InboundFacts::SOURCE_EVENTS)->count())->toBe(1)
        ->and($cursor['since'])->toBe('2027-01-04 10:05:00')
        ->and($this->fake->calls('GET', 'peppol/events')[1]->query['from'] ?? null)->toBe('2027-01-04T08:50:00Z');
});

it('keeps the start of a first read that fails, so a read after two days of failures takes the events from the start', function () {
    efakturaFreeze($this->fake, '2027-01-04T09:00:00Z');
    $start = $this->fake->now()->getTimestamp();
    $this->fake->state()->organizations[FakeEfaktura::ORG]['events'][] = ['id' => 'ev-early', 'type' => 'fs_report.accepted', 'invoice_id' => 'not-ours', 'at' => $start - 6 * 3600];
    $this->fake->state()->organizations[FakeEfaktura::ORG]['events'][] = ['id' => 'ev-outage', 'type' => 'fs_report.accepted', 'invoice_id' => 'not-ours', 'at' => $start + 3600];
    $this->fake->inject(Fault::serverError(503), 'GET', 'peppol/events', 1000);

    $failed = [($this->poll)(), ($this->poll)(86400), ($this->poll)(86400)];
    $kept = $this->s['checkpoints']->get(($this->scope)())->cursor['since'];
    $this->fake->clearFaults();
    $recovered = ($this->poll)(900);
    $calls = $this->fake->calls('GET', 'peppol/events');

    expect(array_column($failed, 'events'))->toBe(['failed', 'failed', 'failed'])
        ->and($kept)->toBe('2027-01-03 09:00:00')
        ->and(end($calls)->query['from'] ?? null)->toBe('2027-01-03T08:45:00Z')
        ->and($recovered)->toMatchArray(['events' => 2, 'unmatched' => 2, 'events_saved' => true])
        ->and($this->fake->state()->servedEvents)->toBe(['ev-early', 'ev-outage']);
});

it('saves the start of a first read before the request, so a run that dies in it is retried from that start', function () {
    efakturaFreeze($this->fake, '2027-01-04T09:00:00Z');
    $this->fake->route('GET', '/peppol/events', static fn () => throw new RuntimeException('died'));

    $died = efakturaCatch(fn () => $this->s['poller']->run($this->connection, true));

    expect($died->getMessage())->toBe('died')
        ->and($this->s['checkpoints']->get(($this->scope)())->cursor['since'] ?? null)->toBe('2027-01-03 09:00:00');
});

it('brings a daily event read forward to poll.events_minutes when an invoice is sent or confirmed SENT, in the same transaction', function () {
    efakturaFreeze($this->fake, '2027-01-04T09:00:00Z');
    $next = fn () => $this->s['checkpoints']->get(($this->scope)())->cursor['next_at'] ?? null;
    $this->s['poller']->run($this->connection, true);
    $daily = $next();
    $rolledBack = efakturaCatch(fn () => DB::transaction(function () {
        $this->s['sent']->track($this->connection, 'inv-gone', 'doc-gone', 'evo', '1', 'k', $this->fake->now(), $this->fake->now());

        throw new RuntimeException('rolled back');
    }));
    $afterRollback = $next();
    [$invoiceId] = ($this->send)();
    $onSend = $next();
    DB::table('afina_jobs')->where('job_type', DocumentRecorder::JOB)->delete();
    $this->s['checkpoints']->locked(($this->scope)(), static fn ($c) => ['next_at' => '2027-01-06 00:00:00'] + $c->cursor);
    ($this->poll)(300);

    expect($daily)->toBe('2027-01-05 09:00:00')
        ->and($rolledBack->getMessage())->toBe('rolled back')
        ->and($afterRollback)->toBe('2027-01-05 09:00:00')
        ->and($this->s['sent']->find($this->connection->id(), 'inv-gone'))->toBeNull()
        ->and($onSend)->toBe('2027-01-04 10:00:00')
        ->and($this->s['sent']->find($this->connection->id(), $invoiceId)->state)->toBe('SENT')
        ->and($next())->toBe('2027-01-04 10:05:00');
});

it('goes on after a truncated page from its last event, without the overlap, and overlaps again after a complete one', function () {
    efakturaFreeze($this->fake, '2027-01-04T09:00:00Z');
    $pages = [
        [[['id' => 'e2', 'type' => 'fs_report.accepted', 'invoice_id' => 'x', 'occurred_at' => '2027-01-03T12:00:05Z'],
            ['id' => 'e1', 'type' => 'fs_report.accepted', 'invoice_id' => 'x', 'occurred_at' => '2027-01-03T12:00:00Z']], true],
        [[], false],
        [[], false],
    ];
    $this->fake->route('GET', '/peppol/events', function () use (&$pages) {
        [$rows, $truncated] = array_shift($pages);

        return FakeResponse::json(200, ['data' => $rows], $truncated ? ['X-Events-Truncated' => 'true'] : []);
    });

    $first = $this->s['poller']->run($this->connection, true);
    $after = $this->s['checkpoints']->get(($this->scope)())->cursor;
    $this->s['poller']->run($this->connection);
    $complete = $this->s['checkpoints']->get(($this->scope)())->cursor;
    $this->s['poller']->run($this->connection, true);
    $from = array_map(fn ($call) => $call->query['from'] ?? null, $this->fake->calls('GET', 'peppol/events'));

    expect($first['events_saved'])->toBeTrue()
        ->and($after)->toMatchArray(['since' => '2027-01-03 12:00:05', 'after_id' => 'e2', 'truncated' => true, 'next_at' => '2027-01-04 09:00:00'])
        ->and($complete)->toMatchArray(['since' => '2027-01-04 09:00:00', 'after_id' => null, 'truncated' => false])
        ->and($from)->toBe(['2027-01-03T08:45:00Z', '2027-01-03T12:00:05Z', '2027-01-04T08:45:00Z']);
});

it('raises PEPPOL_EVENTS_STUCK once and keeps the cursor when a full page sits in the second it started at', function (string $fraction) {
    efakturaFreeze($this->fake, '2027-01-04T09:00:00Z');
    // The first read starts a day and 15 minutes back; later fractions of that second are no progress.
    $rows = array_map(static fn (int $i) => ['id' => sprintf('e%04d', $i), 'type' => 'fs_report.accepted', 'invoice_id' => 'x',
        'occurred_at' => '2027-01-03T08:45:00' . ($fraction === '' ? '' : '.' . sprintf('%03d', min(999, $i))) . 'Z'], range(1, 1000));
    $this->fake->route('GET', '/peppol/events', fn () => FakeResponse::json(200, ['data' => $rows], ['X-Events-Truncated' => 'true']));

    $first = $this->s['poller']->run($this->connection, true);
    $kept = $this->s['checkpoints']->get(($this->scope)())->cursor;
    $again = $this->s['poller']->run($this->connection, true);
    $reviews = DB::table('efaktura_reviews')->where('code', ReviewRequired::PEPPOL_EVENTS_STUCK)->get();

    expect($first)->toMatchArray(['events_stuck' => true, 'events_review' => ReviewRequired::PEPPOL_EVENTS_STUCK, 'events_saved' => true])
        ->and($again['events_stuck'])->toBeTrue()
        ->and($again)->not->toHaveKey('events_review')
        ->and($kept)->toMatchArray(['since' => '2027-01-03 08:45:00', 'truncated' => true])
        ->and($this->s['checkpoints']->get(($this->scope)())->cursor['since'])->toBe('2027-01-03 08:45:00')
        ->and($this->fake->calls('GET', 'peppol/events')[1]->query['from'] ?? null)->toBe('2027-01-03T08:45:00Z')
        ->and($reviews)->toHaveCount(1)
        ->and((int) $reviews[0]->count)->toBe(1);
})->with(['whole seconds' => [''], 'with milliseconds' => ['ms']]);

it('pages more than a thousand events in the overlap: the cursor moves on, nothing is skipped, repeats apply once', function (?string $continuation, int $dense) {
    efakturaFreeze($this->fake, '2027-01-04T09:00:00Z');
    ($this->boot)(['poll' => ['minutes' => 5, 'events_minutes' => 60, 'events_from' => '2027-01-01', 'events_continuation' => $continuation]]);
    $this->fake->switch('events_continuation', $continuation);
    [$invoiceId, $documentId] = ($this->send)();
    ($this->poll)(300);
    $since = $this->fake->now()->getTimestamp();
    $events = &$this->fake->state()->organizations[FakeEfaktura::ORG]['events'];
    $ids = [];

    // `$dense` events in one second of the overlap, then 900 spread over its other seconds, and the invoice's report last.
    for ($i = 0; $i < $dense + 900; $i++) {
        $ids[] = $id = sprintf('ev-d%05d', $i);
        $events[] = ['id' => $id, 'type' => 'fs_report.submitted', 'invoice_id' => 'not-ours', 'at' => $since - 800 + ($i < $dense ? 0 : intdiv($i - $dense, 2) + 1)];
    }

    $ids[] = 'ev-zz';
    $events[] = ['id' => 'ev-zz', 'type' => 'fs_report.accepted', 'invoice_id' => $invoiceId, 'at' => $since - 1];
    unset($events);
    // Pages until the list is complete; the first read is forced, the next pages are due at once.
    $drain = function (): array {
        $this->fake->state()->servedEvents = [];
        $receipts = [];

        do {
            $receipts[] = $this->s['poller']->run($this->connection, $receipts === []);
            efakturaWork($this->s);
        } while (($this->s['checkpoints']->get(($this->scope)())->cursor['truncated'] ?? false) && count($receipts) < 10);

        return [$receipts, $this->fake->state()->servedEvents];
    };

    [$receipts, $served] = $drain();
    [$again, $servedAgain] = $drain();

    expect(count($receipts))->toBeGreaterThan(1)->toBeLessThan(10)
        ->and(array_filter(array_column($receipts, 'events_stuck')))->toBe([])
        ->and(array_values(array_unique($served)))->toEqualCanonicalizing($ids)
        ->and(array_values(array_unique($servedAgain)))->toEqualCanonicalizing($ids)
        ->and(array_sum(array_column($again, 'reports')))->toBeGreaterThanOrEqual(1)
        ->and(DB::table(InboundFacts::TABLE)->where('source', InboundFacts::SOURCE_EVENTS)->count())->toBe(1)
        ->and(($this->document)($documentId)->status(DocumentStatus::REPORTING))->toBe('reported')
        ->and(DB::table('efaktura_reviews')->where('code', ReviewRequired::PEPPOL_EVENTS_STUCK)->count())->toBe(0);
})->with([
    'by time, 600 in one second' => [null, 600],
    'after an id, 1200 in one second' => ['after_id', 1200],
]);

it('stops without a way to page a second of more than a thousand events, and raises the review instead of looping', function () {
    efakturaFreeze($this->fake, '2027-01-04T09:00:00Z');
    ($this->send)();
    ($this->poll)(300);
    $at = $this->fake->now()->getTimestamp() - 900;

    for ($i = 0; $i < 1200; $i++) {
        $this->fake->state()->organizations[FakeEfaktura::ORG]['events'][] = ['id' => sprintf('ev-d%05d', $i), 'type' => 'fs_report.submitted', 'invoice_id' => 'not-ours', 'at' => $at];
    }

    $receipt = $this->s['poller']->run($this->connection, true);

    expect($receipt)->toMatchArray(['events' => 1000, 'events_stuck' => true, 'events_review' => ReviewRequired::PEPPOL_EVENTS_STUCK])
        ->and($this->s['checkpoints']->get(($this->scope)())->cursor['since'])->toBe('2027-01-04 08:50:00');
});

it('does not save its window over one another run saved meanwhile', function () {
    efakturaFreeze($this->fake, '2027-01-04T09:00:00Z');
    $this->fake->route('GET', '/peppol/events', function () {
        $this->s['checkpoints']->locked(($this->scope)(), static fn () => ['since' => '2027-01-04 08:59:00', 'next_at' => '2027-01-04 10:00:00']);

        return FakeResponse::json(200, ['data' => []]);
    });

    $receipt = ($this->poll)();

    expect($receipt['events_saved'])->toBeFalse()
        ->and($this->s['checkpoints']->get(($this->scope)())->cursor['since'])->toBe('2027-01-04 08:59:00');
});

it('queues the invoice job when the original job confirms the send first, so a deferred failed delivery and the evidence follow', function () {
    $this->fake->switch('peppol_settle_seconds', 120)->switch('peppol_deliver_seconds', null);
    [$invoiceId, $documentId] = ($this->send)();
    // A failed delivery told before the send was confirmed: it waits for the confirmation.
    $this->s['facts']->record($this->connection, $invoiceId, InboundFacts::DELIVERY_FAILED, 'failed', new DateTimeImmutable('2026-12-08T10:01:00Z'), InboundFacts::SOURCE_WEBHOOK, 'whd-early');
    $before = DB::table('afina_jobs')->where('job_type', InboundJob::TYPE)->count();

    for ($i = 0; $i < 4; $i++) {
        efakturaTravel($this->fake, 300);
        efakturaWork($this->s);
    }

    $document = ($this->document)($documentId);
    $row = $this->s['sent']->find($this->connection->id(), $invoiceId);

    expect($before)->toBe(0)
        ->and(DB::table('afina_jobs')->where('job_type', InboundJob::TYPE)->count())->toBe(1)
        ->and(DB::table('afina_jobs')->where('job_type', PollJob::TYPE)->count())->toBe(0)
        ->and($document->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::ACCEPTED)
        ->and($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::FAILED)
        ->and(DB::table(InboundFacts::TABLE)->whereNull('applied_at')->count())->toBe(0)
        ->and(DB::table('efaktura_reviews')->where('code', ReviewRequired::PEPPOL_DELIVERY_FAILED)->count())->toBe(1)
        ->and($row->evidence)->toBe(SentDocuments::EVIDENCE_DELIVERED)
        ->and(array_filter($document->files, static fn ($f) => $f->role === \Elcreator\aFina\Documents\DocumentFile::DELIVERY_EVIDENCE))->toHaveCount(1);
});

// ---- Evidence --------------------------------------------------------------------------------------------------

it('marks an evidence stage done only once its file is stored, and has the poller read a missing one again with backoff', function () {
    $this->fake->switch('evidence_available', false)->switch('peppol_deliver_seconds', null);
    [$invoiceId, $documentId] = ($this->send)();
    ($this->poll)(300);
    $missing = $this->s['sent']->find($this->connection->id(), $invoiceId);
    $early = ($this->poll)(200);
    $due = ($this->poll)(100);
    $again = $this->s['sent']->find($this->connection->id(), $invoiceId);
    $this->fake->switch('evidence_available', true);
    $stored = ($this->poll)(600);
    $row = $this->s['sent']->find($this->connection->id(), $invoiceId);
    $files = array_filter(($this->document)($documentId)->files, static fn ($f) => $f->role === \Elcreator\aFina\Documents\DocumentFile::DELIVERY_EVIDENCE);

    expect($missing->evidence)->toBeNull()
        ->and($missing->evidence_want)->toBe(SentDocuments::EVIDENCE_SENT)
        ->and((int) $missing->evidence_tries)->toBe(1)
        ->and($missing->evidence_next_at)->toBe('2026-12-08 10:10:00')
        ->and($early['evidence'] ?? [])->toBe([])
        ->and($due['evidence'] ?? [])->toBe([$invoiceId])
        ->and((int) $again->evidence_tries)->toBe(2)
        ->and($again->evidence_next_at)->toBe('2026-12-08 10:20:00')
        ->and($stored['evidence'] ?? [])->toBe([$invoiceId])
        ->and($row->evidence)->toBe(SentDocuments::EVIDENCE_SENT)
        ->and($row->evidence_want)->toBeNull()
        ->and($row->evidence_next_at)->toBeNull()
        ->and($files)->toHaveCount(1);
});

it('gives an evidence stage up after evidence.max_wait_hours, records it, and reads it no more', function () {
    ($this->boot)(['evidence' => ['fetch' => true, 'max_wait_hours' => 1]]);
    $this->fake->switch('evidence_available', false)->switch('peppol_deliver_seconds', null);
    [$invoiceId] = ($this->send)();
    ($this->poll)(300);

    for ($i = 0; $i < 3; $i++) {
        ($this->poll)(1800);
    }

    $row = $this->s['sent']->find($this->connection->id(), $invoiceId);
    $reads = count($this->fake->calls('GET', "peppol/sent/{$invoiceId}/evidence"));
    ($this->poll)(86400);

    expect($row->evidence)->toBe(SentDocuments::EVIDENCE_SENT_NONE)
        ->and($row->evidence_want)->toBeNull()
        ->and($row->evidence_next_at)->toBeNull()
        ->and($reads)->toBe(3)
        ->and(count($this->fake->calls('GET', "peppol/sent/{$invoiceId}/evidence")))->toBe($reads)
        ->and($this->s['sent']->evidenceDue($this->connection->id(), $this->fake->now(), 10))->toBe([]);
});

it('drops a pending evidence retry once evidence.fetch is switched off, so the poller stops queueing it', function () {
    $this->fake->switch('evidence_available', false)->switch('peppol_deliver_seconds', null);
    [$invoiceId] = ($this->send)();
    ($this->poll)(300);
    $pending = $this->s['sent']->find($this->connection->id(), $invoiceId);
    ($this->boot)(['evidence' => ['fetch' => false, 'max_wait_hours' => 24]]);
    $due = ($this->poll)(300);
    $row = $this->s['sent']->find($this->connection->id(), $invoiceId);
    $later = ($this->poll)(7200);

    expect($pending->evidence_want)->toBe(SentDocuments::EVIDENCE_SENT)
        ->and($due['evidence'] ?? [])->toBe([$invoiceId])
        ->and($row->evidence_want)->toBeNull()
        ->and($row->evidence_next_at)->toBeNull()
        ->and($later['evidence'] ?? [])->toBe([]);
});

it('keeps a queued evidence read when a webhook hint joins it', function () {
    $job = $this->s['inboundJob'];
    $hint = ['kind' => InboundJob::KIND_DOCUMENT, 'connection_id' => 'c', 'invoice_id' => 'i'];

    expect($job->mergePending($hint + ['evidence' => true], $hint))->toBe($hint + ['evidence' => true])
        ->and($job->mergePending($hint, $hint + ['evidence' => true]))->toBe($hint + ['evidence' => true])
        ->and($job->mergePending($hint, $hint))->toBe($hint);
});

// ---- Wiring ----------------------------------------------------------------------------------------------------

it('queues the poll job from the scheduler tick only when something is due, or always with --now', function () {
    ($this->send)();
    $command = new PollCommand();
    $command->setLaravel(\Illuminate\Container\Container::getInstance());

    [$code, $quiet] = efakturaRun($command, [], $this->s['connections'], $this->s['poller'], $this->s['inboundQueue'], $this->s['settings']);
    $before = DB::table('afina_jobs')->where('job_type', PollJob::TYPE)->count();
    efakturaTravel($this->fake, 300);
    [, $due] = efakturaRun($command, [], $this->s['connections'], $this->s['poller'], $this->s['inboundQueue'], $this->s['settings']);

    expect($code)->toBe(0)
        ->and($quiet)->toContain('0 connections')
        ->and($before)->toBe(0)
        ->and($due)->toContain('1 connections')
        ->and(DB::table('afina_jobs')->where('job_type', PollJob::TYPE)->count())->toBe(1);
});

it('registers the inbound jobs, the webhook verifier and the commands, and schedules efaktura:poll', function () {
    $app = efakturaBoot();
    (new aFinaEfakturaServiceProvider($app))->register();
    $jobs = $app->make(JobHandlerRegistry::class);
    $app->instance(\Elcreator\aFina\Jobs\TaskQueue::class, new \Elcreator\aFina\Jobs\DatabaseTaskQueue($jobs));
    $webhooks = $app->make(WebhookRegistry::class);
    $source = (string) file_get_contents(efakturaPath('src/aFinaEfakturaServiceProvider.php'));

    expect($jobs->has(InboundJob::TYPE))->toBeTrue()
        ->and($jobs->has(PollJob::TYPE))->toBeTrue()
        ->and($webhooks->verifier('efaktura'))->toBeInstanceOf(\Elcreator\aFinaEfaktura\Inbound\WebhookVerifier::class)
        ->and($source)->toContain('WebhooksInstallCommand::class', 'WebhooksRotateCommand::class', 'PollCommand::class', "Schedules::everyMinute(\$this->app, 'efaktura:poll')");
});
