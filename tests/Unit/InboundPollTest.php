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

it('never moves the window past a truncated page: it goes on from the latest event read, or stays put without one', function () {
    efakturaFreeze($this->fake, '2027-01-04T09:00:00Z');
    $events = [['id' => 'e1', 'type' => 'fs_report.accepted', 'invoice_id' => 'x', 'occurred_at' => '2027-01-03T12:00:00Z']];
    $this->fake->route('GET', '/peppol/events', function () use (&$events) {
        return FakeResponse::json(200, ['data' => $events], ['X-Events-Truncated' => 'true']);
    });

    $first = ($this->poll)();
    $after = $this->s['checkpoints']->get(($this->scope)())->cursor;
    $events = [];
    $stuck = $this->s['poller']->run($this->connection, true);
    $kept = $this->s['checkpoints']->get(($this->scope)())->cursor;

    expect($first['events_saved'])->toBeTrue()
        ->and($after['since'])->toBe('2027-01-03 12:00:00')
        ->and($stuck['events_stuck'])->toBeTrue()
        ->and($kept['since'])->toBe('2027-01-03 12:00:00')
        ->and($kept['next_at'])->toBe('2027-01-04 09:15:00');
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
