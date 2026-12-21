<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * EF07: the operator's actions on a buyer outside Peppol (spec §14.4), the package's deadline watch (§14.3) and the
 * manual record of a delivery state or the buyer's answer (§14.5), all against the fake.
 */

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFinaEfaktura\Deadlines\DeadlineWatcher;
use Elcreator\aFinaEfaktura\Documents\HoldDeadlines;
use Elcreator\aFinaEfaktura\Documents\ManualStatus;
use Elcreator\aFinaEfaktura\Payments\PaymentIntents;
use Elcreator\aFinaEfaktura\Peppol\NoRecipientActions;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Support\Facades\DB;

const EF07_PARTICIPANTS = ['9915:2099000001', '0245:2099000001'];

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = []): void {
        $this->s = efakturaExport($this->fake, $package);
        $this->actions = new NoRecipientActions($this->s['reviews'], $this->s['holds'], $this->s['lookup'], $this->s['repo'], $this->s['queries'], $this->s['recorder'],
            $this->s['orderRefs'], $this->s['settings'], $this->s['clock']);
        $this->watcher = new DeadlineWatcher($this->s['holds'], $this->s['queries'], $this->s['orderRefs'], $this->s['reviews'], $this->s['settings'], $this->s['clock']);
        $this->manual = new ManualStatus($this->s['queries'], $this->s['registry'], $this->s['clock']);
    };
    ($this->setUp)();
    $this->order = fn (array $o = []) => $this->s['orders']->put(efakturaOrder($o));
    $this->deliver = fn (array $o = []) => $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured($o));
    $this->invoices = fn () => array_values($this->fake->invoices());
    $this->review = fn (string $code) => DB::table('efaktura_reviews')->where('code', $code)->orderByDesc('id')->first();
    $this->documentOf = fn () => $this->s['queries']->find((string) $this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()));
    $this->hold = function (): int {
        $this->fake->unregisterParticipant(...EF07_PARTICIPANTS);
        ($this->order)();
        $outcome = ($this->deliver)();
        expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'PEPPOL_NO_RECIPIENT']);

        return (int) ($this->review)('PEPPOL_NO_RECIPIENT')->id;
    };
    $this->consent = ['channel' => 'email', 'basis' => 'written', 'consent_on' => '2026-12-07'];
});

// ---- The hold's notice --------------------------------------------------------------------------------------

it('tells the operator about a hold once: the deadline, the actions, and one ReviewRaised event when it opens', function () {
    $events = [];
    $dispatcher = new \Illuminate\Events\Dispatcher(\Illuminate\Container\Container::getInstance());
    \Illuminate\Container\Container::getInstance()->instance('events', $dispatcher);
    $dispatcher->listen(ReviewQueue::EVENT_RAISED, function (array $payload) use (&$events) {
        $events[] = $payload;
    });

    $id = ($this->hold)();
    ($this->deliver)();
    $item = $this->s['reviews']->find($id);

    expect($item->details)->toMatchArray(['peppol_id' => '9915:2099000001', 'order_id' => '1001', 'due_on' => '2026-12-23', 'actions' => NoRecipientActions::BEFORE_ISSUE])
        ->and($item->count)->toBe(2)
        ->and($events)->toHaveCount(1)
        ->and($events[0])->toMatchArray(['review_id' => $id, 'code' => 'PEPPOL_NO_RECIPIENT', 'connection_id' => $this->s['connection']->id(), 'environment' => 'test'])
        ->and(array_keys($events[0]))->toBe(['review_id', 'code', 'connection_id', 'environment', 'subject_key', 'at']);
});

// ---- recheck ------------------------------------------------------------------------------------------------

it('re-checks a held buyer who registered meanwhile: the review is resolved and the redelivery issues and sends one invoice', function () {
    $id = ($this->hold)();
    $this->fake->registerParticipant(...EF07_PARTICIPANTS);

    $done = $this->actions->recheck($id, 'manager:7', 'The buyer says they registered today.');
    $after = ($this->deliver)();

    expect($done)->toMatchArray(['action' => 'recheck', 'outcome' => 'found', 'review' => 'resolved'])
        ->and($this->s['reviews']->find($id)->resolution)->toBe(['action' => 'recheck'])
        ->and($after->code)->toBe('AWAITING_SENT')
        ->and(($this->invoices)())->toHaveCount(1)
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1)
        ->and(DB::table('efaktura_deadlines')->where('kind', 'issue_by')->value('status'))->toBe('met');
});

it('leaves the review open when the buyer is still not registered, asking efaktura.sk afresh', function () {
    $id = ($this->hold)();
    $before = count($this->fake->calls('GET', 'peppol/recipient'));

    $done = $this->actions->recheck($id, 'manager:7', 'Checking again.');

    expect($done)->toMatchArray(['outcome' => 'not_registered', 'review' => 'open'])
        ->and($this->fake->calls('GET', 'peppol/recipient'))->toHaveCount($before + 1)
        ->and($this->s['reviews']->find($id)->isOpen())->toBeTrue()
        ->and(($this->invoices)())->toBe([]);
});

it('refuses an action without a reason, with a bad actor, or on a review that is not an open hold', function () {
    $id = ($this->hold)();

    expect(fn () => $this->actions->recheck($id, 'manager:7', ' '))->toThrow(InvalidArgumentException::class, 'Give the reason')
        ->and(fn () => $this->actions->recheck($id, 'Jana Novak', 'x'))->toThrow(InvalidArgumentException::class, 'manager:<id>')
        ->and(fn () => $this->actions->act($id, 'cancel', 'manager:7', 'x'))->toThrow(InvalidArgumentException::class, 'recheck, send_anyway, alternative')
        ->and(fn () => $this->actions->recheck(999, 'manager:7', 'x'))->toThrow(LogicException::class, 'not an open PEPPOL_NO_RECIPIENT review');
});

// ---- send anyway --------------------------------------------------------------------------------------------

it('issues and sends anyway on the operator\'s word: one invoice, one send, then the expected issued-stage review', function () {
    $id = ($this->hold)();

    $done = $this->actions->sendAnyway($id, 'manager:7', 'Send it; keep the attempt on record.');
    $after = ($this->deliver)();
    $document = ($this->documentOf)();
    $second = ($this->review)('PEPPOL_NO_RECIPIENT');

    expect($done)->toMatchArray(['action' => 'send_anyway', 'review' => 'resolved'])
        ->and(DB::table('efaktura_deadlines')->where('kind', 'issue_by')->first())->decision->toBe('send_anyway')
        ->and([$after->kind, $after->code])->toBe([DeliveryOutcome::PARKED, 'PEPPOL_NO_RECIPIENT'])
        ->and(($this->invoices)())->toHaveCount(1)
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1)
        ->and($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::FAILED)
        ->and($document->checks['discovery']->outcome)->toBe('not_registered')
        ->and((int) $second->id)->not->toBe($id)
        ->and(json_decode($second->details, true))->toMatchArray(['invoice_id' => ($this->invoices)()[0]['id'], 'actions' => NoRecipientActions::AFTER_ISSUE])
        ->and(fn () => $this->actions->sendAnyway((int) $second->id, 'manager:7', 'Again'))->toThrow(LogicException::class, 'never sent again');

    // A redelivery sends nothing again and parks on the issued-stage review; a re-check of the issued invoice only
    // tells, and once that review is closed without another channel the send is still never repeated.
    $again = ($this->deliver)();
    $this->fake->registerParticipant(...EF07_PARTICIPANTS);
    $told = $this->actions->recheck((int) $second->id, 'manager:7', 'Registered now?');
    $this->s['reviews']->resolve((int) $second->id, 'manager:7', 'Handled outside the package.');
    $closed = ($this->deliver)();

    expect([$again->kind, $again->code])->toBe([DeliveryOutcome::PARKED, 'PEPPOL_NO_RECIPIENT'])
        ->and($told)->toMatchArray(['outcome' => 'found', 'review' => 'open'])
        ->and([$closed->kind, $closed->code])->toBe([DeliveryOutcome::PARKED, 'PEPPOL_NO_RECIPIENT'])
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1)
        ->and(DB::table(PaymentIntents::TABLE)->count())->toBe(0);
});

it('keeps the decision for an order with no parked delivery: efaktura:invoice issues by it', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'delivery_date' => 'trigger_date']]);
    $this->fake->unregisterParticipant(...EF07_PARTICIPANTS);
    ($this->order)();
    $run = fn () => efakturaRun(new \Elcreator\aFinaEfaktura\Console\InvoiceCommand(), ['order' => '1001', '--reason' => 'Counter sale'], $this->s['reader'], $this->s['router'],
        $this->s['repo'], $this->s['clients'], $this->s['exporter'], $this->s['reviews'], $this->s['clock']);

    [$held] = $run();
    $id = (int) ($this->review)('PEPPOL_NO_RECIPIENT')->id;
    $this->actions->alternative($id, 'manager:7', 'Buyer agreed to e-mail.', 'email', 'written', '2026-12-07');
    [$code, $out] = $run();

    expect($held)->toBe(1)
        ->and($code)->toBe(0)
        ->and($out)->toStartWith('Issued efaktura.sk invoice')
        ->and(($this->invoices)())->toHaveCount(1)
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toBe([]);
});

// ---- the alternative path -----------------------------------------------------------------------------------

it('refuses the alternative path without a valid consent, writing nothing', function (array $consent) {
    $id = ($this->hold)();

    expect(fn () => $this->actions->act($id, 'alternative', 'manager:7', 'Agreed.', $consent))->toThrow(InvalidArgumentException::class, 'needs the channel (email, post')
        ->and($this->s['reviews']->find($id)->isOpen())->toBeTrue()
        ->and(DB::table('efaktura_deadlines')->value('decision'))->toBeNull();
})->with([
    'no channel' => [['basis' => 'written', 'consent_on' => '2026-12-07']],
    'unknown channel' => [['channel' => 'fax', 'basis' => 'written', 'consent_on' => '2026-12-07']],
    'unknown basis' => [['channel' => 'email', 'basis' => 'nod', 'consent_on' => '2026-12-07']],
    'no date' => [['channel' => 'email', 'basis' => 'written']],
    'not a date' => [['channel' => 'email', 'basis' => 'written', 'consent_on' => '2026-02-30']],
    'future date' => [['channel' => 'email', 'basis' => 'written', 'consent_on' => '2026-12-09']],
]);

it('issues on the alternative path without any Peppol send: K44 keeps the e-invoice format, the operator\'s delivery and the UBL', function () {
    $id = ($this->hold)();

    $done = $this->actions->act($id, 'alternative', 'manager:7', 'Buyer agreed to e-mail on the phone; confirmed in writing.', $this->consent);
    $after = ($this->deliver)();
    $job = efakturaRunOriginalJob($this->s);
    $document = ($this->documentOf)();
    $meta = $this->s['orderRefs']->metadata($this->s['connection'], efakturaOrder());
    $history = collect($this->s['queries']->history($document->id))->firstWhere('dimension', DocumentStatus::DELIVERY);

    expect($done)->toMatchArray(['action' => 'alternative', 'outcome' => 'decided', 'review' => 'resolved'])
        ->and($this->s['reviews']->find($id)->resolution)->toBe(['action' => 'alternative', 'path' => 'email', 'basis' => 'written', 'consent_on' => '2026-12-07'])
        ->and([$after->kind, $after->code])->toBe([DeliveryOutcome::PARKED, 'PAYMENT_WITHOUT_SENT'])
        ->and(($this->invoices)())->toHaveCount(1)
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toBe([])
        ->and($document->format)->toBe(LegalDocument::PEPPOL_BIS3)
        ->and($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::SENT)
        ->and([$history->source, $history->actor, $history->reason])->toBe(['operator', 'manager:7', 'alternative_channel'])
        ->and($document->checks['discovery']->outcome)->toBe('not_registered')
        ->and($meta)->toMatchArray(['delivery_path' => 'alternative', 'original_source' => 'preview'])
        ->and($meta['alternative'])->toMatchArray(['actor' => 'manager:7', 'channel' => 'email', 'basis' => 'written', 'consent_on' => '2026-12-07'])
        ->and($job->result)->toBe(['original' => 'stored', 'path' => 'alternative'])
        ->and($document->original()->mime)->toBe('application/xml')
        ->and(array_values(array_map(fn (DocumentFile $f) => $f->role, $document->files)))->toContain(DocumentFile::VISUAL)
        ->and(DB::table(PaymentIntents::TABLE)->count())->toBe(0)
        ->and(DB::table('efaktura_deadlines')->pluck('status', 'kind')->all())->toBe(['issue_by' => 'met']);

    // Redelivered: still no send and no payment.
    ($this->deliver)();

    expect($this->fake->calls('POST', 'peppol/send/*'))->toBe([])
        ->and(DB::table(PaymentIntents::TABLE)->count())->toBe(0);
});

it('gives up on the original of the alternative path when efaktura.sk serves no UBL for an unsent invoice', function () {
    $this->fake->switch('unsent_ubl_download', 'none');
    $id = ($this->hold)();
    $this->actions->act($id, 'alternative', 'manager:7', 'Agreed.', $this->consent);
    ($this->deliver)();

    $first = efakturaRunOriginalJob($this->s);
    efakturaTravel($this->fake, 25 * 3600);
    $last = efakturaRunOriginalJob($this->s);

    expect($first->kind)->toBe('retry')
        ->and($last->kind)->toBe('permanent')
        ->and(($this->review)('ORIGINAL_MISSING'))->not->toBeNull()
        ->and(($this->documentOf)()->original())->toBeNull();
});

it('never sends a recovered create of an order on the alternative path', function () {
    $id = ($this->hold)();
    $this->actions->act($id, 'alternative', 'manager:7', 'Agreed.', $this->consent);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');

    $lost = ($this->deliver)();
    efakturaTravel($this->fake, 600);
    $recovered = ($this->deliver)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($recovered->code)->toBe('PAYMENT_WITHOUT_SENT')
        ->and(($this->invoices)())->toHaveCount(1)
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toBe([])
        ->and(($this->documentOf)()->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::SENT);
});

it('records the alternative path on an issued invoice whose send was refused: delivery sent over failed, no send again', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::error(422, 'RECEIVER_NOT_REGISTERED', 'Príjemca nie je registrovaný v sieti Peppol.'), 'POST', 'peppol/send/*');
    ($this->deliver)();
    $review = ($this->review)('PEPPOL_NO_RECIPIENT');

    $done = $this->actions->act((int) $review->id, 'alternative', 'mcp:agent-1', 'Buyer accepts PDF and XML by post.', ['channel' => 'post', 'basis' => 'contract', 'consent_on' => '2026-12-01']);
    $after = ($this->deliver)();
    $document = ($this->documentOf)();

    expect($done)->toMatchArray(['outcome' => 'delivered', 'review' => 'resolved'])
        ->and($this->s['reviews']->find((int) $review->id)->resolution)->toMatchArray(['action' => 'alternative', 'path' => 'post', 'invoice_id' => $document->externalId])
        ->and($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::SENT)
        ->and($after->code)->toBe('PAYMENT_WITHOUT_SENT')
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1);
});

it('rolls an alternative decision on an issued invoice back when the review\'s resolution fails, and records it once on the retry', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::error(422, 'RECEIVER_NOT_REGISTERED', 'Príjemca nie je registrovaný v sieti Peppol.'), 'POST', 'peppol/send/*');
    ($this->deliver)();
    $id = (int) ($this->review)('PEPPOL_NO_RECIPIENT')->id;
    $meta = fn () => $this->s['orderRefs']->metadata($this->s['connection'], efakturaOrder());
    $jobs = fn () => DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB)->where('deduplication_key', 'like', '%:alternative')->count();

    DB::statement("CREATE TRIGGER ef07_no_resolve BEFORE UPDATE ON efaktura_reviews BEGIN SELECT RAISE(ABORT, 'crash'); END");
    expect(fn () => $this->actions->act($id, 'alternative', 'manager:7', 'Agreed.', $this->consent))->toThrow(\Illuminate\Database\QueryException::class, 'crash');
    DB::statement('DROP TRIGGER ef07_no_resolve');

    expect($meta())->not->toHaveKey('delivery_path')
        ->and($jobs())->toBe(0)
        ->and(($this->documentOf)()->status(DocumentStatus::DELIVERY))->not->toBe(DocumentStatus::SENT);

    $done = $this->actions->act($id, 'alternative', 'manager:7', 'Agreed.', $this->consent);

    expect($done['review'])->toBe('resolved')
        ->and($meta()['delivery_path'])->toBe('alternative')
        ->and($jobs())->toBe(1);
});

it('repeats an alternative decision recorded before its review was resolved without touching what it recorded or a later delivery', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::error(422, 'RECEIVER_NOT_REGISTERED', 'Príjemca nie je registrovaný v sieti Peppol.'), 'POST', 'peppol/send/*');
    ($this->deliver)();
    $id = (int) ($this->review)('PEPPOL_NO_RECIPIENT')->id;
    $meta = fn () => $this->s['orderRefs']->metadata($this->s['connection'], efakturaOrder());
    $jobs = fn () => DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB)->where('deduplication_key', 'like', '%:alternative')->count();
    $document = ($this->documentOf)();
    // A decision recorded with its review left open (as before both committed together).
    $this->s['recorder']->alternativeDelivery($this->s['connection'], 'demo-shop', efakturaOrder()->localId, \Elcreator\aFinaEfaktura\Invoice\IssuedInvoice::fromArray((array) $meta()['invoice']),
        $document->id, ['actor' => 'manager:7', 'at' => '2026-12-08T10:00:00+00:00'] + $this->consent, 'order:demo-shop:' . efakturaOrder()->localId);
    $decided = $meta()['alternative'];
    efakturaTravel($this->fake, 60);
    $this->manual->record($this->s['connection'], $document->id, 'delivery', 'delivered', 'manager:7', 'Buyer confirmed receipt.');
    efakturaTravel($this->fake, 60);

    $done = $this->actions->act($id, 'alternative', 'manager:7', 'Agreed.', $this->consent);

    expect($done['review'])->toBe('resolved')
        ->and(($this->documentOf)()->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::DELIVERED)
        ->and($meta()['alternative'])->toBe($decided)
        ->and($jobs())->toBe(1);
});

it('records no alternative decision on an issued invoice whose review was closed between its check and its resolution', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::error(422, 'RECEIVER_NOT_REGISTERED', 'Príjemca nie je registrovaný v sieti Peppol.'), 'POST', 'peppol/send/*');
    ($this->deliver)();
    $id = (int) ($this->review)('PEPPOL_NO_RECIPIENT')->id;
    // Another operator closes the review while this decision is being written (its job is queued inside the decision).
    DB::statement("CREATE TRIGGER ef07_closed AFTER INSERT ON afina_jobs BEGIN UPDATE efaktura_reviews SET status = 'dismissed', open_marker = NULL WHERE id = {$id}; END");

    expect(fn () => $this->actions->act($id, 'alternative', 'manager:7', 'Agreed.', $this->consent))->toThrow(LogicException::class, "Review {$id} is not an open");
    DB::statement('DROP TRIGGER ef07_closed');

    expect($this->s['orderRefs']->metadata($this->s['connection'], efakturaOrder()))->not->toHaveKey('delivery_path')
        ->and(DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB)->where('deduplication_key', 'like', '%:alternative')->count())->toBe(0)
        ->and(($this->documentOf)()->status(DocumentStatus::DELIVERY))->not->toBe(DocumentStatus::SENT);
});

it('fetches the alternative original once after an accepted send turned out unregistered, and the Peppol-mode job never overwrites it', function () {
    $this->fake->switch('receiver_not_registered_on', 'status');
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeout(), 'POST', 'peppol/send/*');
    ($this->deliver)();
    $this->fake->unregisterParticipant(...EF07_PARTICIPANTS);
    efakturaTravel($this->fake, 60);
    ($this->deliver)();
    efakturaTravel($this->fake, 60);
    $peppolJob = DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB)->orderByDesc('id')->first();
    $refused = efakturaRunOriginalJob($this->s);
    $review = ($this->review)('PEPPOL_NO_RECIPIENT');

    $this->actions->act((int) $review->id, 'alternative', 'manager:7', 'Buyer accepts the XML by e-mail.', $this->consent);
    $before = count($this->fake->calls('GET', 'invoices/*/xml'));
    $stored = efakturaRunOriginalJob($this->s);
    $again = efakturaRunOriginalJob($this->s);
    $old = $this->s['originalJob']->execute(new \Elcreator\aFina\Jobs\JobRequest(\Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB, 1, json_decode($peppolJob->payload, true),
        new \Elcreator\aFina\Jobs\ExecutionContext('afinaefaktura', $this->s['connection']->id(), 'test'), '', '',
        new \Elcreator\aFina\Jobs\RetryPolicy(3, 60, 1800)), efakturaRuntime(1));
    $document = ($this->documentOf)();
    $originals = array_filter($document->files, fn (DocumentFile $f) => $f->role === DocumentFile::ORIGINAL);

    expect($refused->kind)->toBe('permanent')
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(2)
        ->and(DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB)->where('deduplication_key', 'like', '%:alternative')->count())->toBe(1)
        ->and($stored->result)->toBe(['original' => 'stored', 'path' => 'alternative'])
        ->and($again->kind)->toBe('succeeded')
        ->and($old->result)->toBe(['original' => 'superseded', 'path' => 'alternative'])
        ->and($this->fake->calls('GET', 'invoices/*/xml'))->toHaveCount($before + 1)
        ->and($originals)->toHaveCount(1)
        ->and($this->s['orderRefs']->metadata($this->s['connection'], efakturaOrder())['original_source'])->toBe('preview')
        ->and(DB::table('efaktura_reviews')->where('code', 'DOCUMENT_CHANGED_AFTER_ISSUE')->count())->toBe(0);
});

it('takes implied consent, and lets the operator record the buyer\'s receipt after the alternative hand-over', function () {
    $id = ($this->hold)();
    $this->actions->act($id, 'alternative', 'manager:7', 'Buyer paid the e-mailed invoices before without objection.', ['channel' => 'email', 'basis' => 'implied', 'consent_on' => '2026-12-01']);
    ($this->deliver)();
    $document = ($this->documentOf)();
    efakturaTravel($this->fake, 60);

    $received = $this->manual->record($this->s['connection'], $document->id, 'delivery', 'delivered', 'manager:7', 'Buyer confirmed receipt by e-mail.');

    expect($this->s['reviews']->find($id)->resolution['basis'])->toBe('implied')
        ->and($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::SENT)
        ->and($received['applied'])->toBeTrue()
        ->and(($this->documentOf)()->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::DELIVERED);
});

it('queues the alternative original with the decision or not at all, and a later export queues a missing one once', function () {
    $id = ($this->hold)();
    $this->actions->act($id, 'alternative', 'manager:7', 'Agreed.', $this->consent);
    $jobs = fn () => DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB)->where('deduplication_key', 'like', '%:alternative')->count();
    $meta = fn () => $this->s['orderRefs']->metadata($this->s['connection'], efakturaOrder());

    // The enqueue fails: the decision's writes roll back with it.
    DB::statement("CREATE TRIGGER ef07_no_job BEFORE INSERT ON afina_jobs WHEN NEW.deduplication_key LIKE '%:alternative' BEGIN SELECT RAISE(ABORT, 'crash'); END");
    try {
        ($this->deliver)();
    } catch (\Throwable) {
    }
    $crashed = [$jobs(), $meta()['delivery_path'] ?? null, ($this->documentOf)()?->status(DocumentStatus::DELIVERY)];
    DB::statement('DROP TRIGGER ef07_no_job');
    ($this->deliver)();
    $committed = [$jobs(), $meta()['delivery_path'], $meta()['alternative_original']];

    // A decision committed without its job (written before the job joined the transaction): the next export queues it.
    DB::table('afina_jobs')->where('deduplication_key', 'like', '%:alternative')->delete();
    $this->s['orderRefs']->update($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001', ['alternative_original' => null]);
    ($this->deliver)();
    ($this->deliver)();
    $job = efakturaRunOriginalJob($this->s);
    ($this->deliver)();

    expect([$crashed[0], $crashed[1]])->toBe([0, null])
        ->and($crashed[2])->not->toBe(DocumentStatus::SENT)
        ->and($committed)->toBe([1, 'alternative', 'queued'])
        ->and($jobs())->toBe(1)
        ->and($job->result)->toBe(['original' => 'stored', 'path' => 'alternative'])
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toBe([]);
});

it('sends an unsent invoice whose delivery an operator marked failed by hand, and never one efaktura.sk refused', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'delivery_date' => 'trigger_date']]);
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeout(), 'POST', 'peppol/send/*');
    $run = fn () => efakturaRun(new \Elcreator\aFinaEfaktura\Console\InvoiceCommand(), ['order' => '1001', '--reason' => 'Counter sale'], $this->s['reader'], $this->s['router'],
        $this->s['repo'], $this->s['clients'], $this->s['exporter'], $this->s['reviews'], $this->s['clock']);
    $run();
    $document = ($this->documentOf)();
    $this->manual->record($this->s['connection'], $document->id, 'delivery', 'failed', 'manager:7', 'Mistaken entry.');
    efakturaTravel($this->fake, 600);

    $run();

    expect($this->s['recorder']->sendRefused($this->s['connection'], $document->id))->toBeFalse()
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(2)
        ->and(($this->documentOf)()->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::PENDING);
});

it('never sends again once efaktura.sk refused the send, also when a failed delivery was recorded by hand before', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'delivery_date' => 'trigger_date']]);
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeout(), 'POST', 'peppol/send/*');
    $run = fn () => efakturaRun(new \Elcreator\aFinaEfaktura\Console\InvoiceCommand(), ['order' => '1001', '--reason' => 'Counter sale'], $this->s['reader'], $this->s['router'],
        $this->s['repo'], $this->s['clients'], $this->s['exporter'], $this->s['reviews'], $this->s['clock']);
    $run();
    $document = ($this->documentOf)();
    $this->manual->record($this->s['connection'], $document->id, 'delivery', 'failed', 'manager:7', 'Buyer says nothing arrived.');
    efakturaTravel($this->fake, 600);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::error(422, 'RECEIVER_NOT_REGISTERED', 'Príjemca nie je registrovaný v sieti Peppol.'), 'POST', 'peppol/send/*');
    $run();
    efakturaTravel($this->fake, 600);

    $run();

    expect($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(2)
        ->and($this->s['recorder']->sendRefused($this->s['connection'], $document->id))->toBeTrue()
        ->and($this->s['orderRefs']->metadata($this->s['connection'], efakturaOrder())['send_refused'])->toMatchArray(['document_id' => $document->id, 'reason' => 'recipient_not_registered'])
        ->and(collect($this->s['queries']->history($document->id, DocumentStatus::DELIVERY))->where('source', 'efaktura')->count())->toBe(0);
});

it('refuses the alternative path once the transitional regime has ended', function () {
    $id = ($this->hold)();
    efakturaFreeze($this->fake, '2030-07-01T08:00:00Z');

    expect(fn () => $this->actions->act($id, 'alternative', 'manager:7', 'Agreed.', ['channel' => 'email', 'basis' => 'written', 'consent_on' => '2030-06-30']))
        ->toThrow(LogicException::class, '2030-06-30');
});

it('sets an alternative decision aside once the transitional regime ended before the held delivery carried it out: nothing issued, the hold raised again', function () {
    efakturaFreeze($this->fake, '2030-06-30T08:00:00Z');
    $id = ($this->hold)();
    $this->actions->act($id, 'alternative', 'manager:7', 'Agreed.', ['channel' => 'email', 'basis' => 'written', 'consent_on' => '2030-06-30']);
    efakturaFreeze($this->fake, '2030-07-01T08:00:00Z');

    $after = ($this->deliver)();
    $again = ($this->review)('PEPPOL_NO_RECIPIENT');

    expect([$after->kind, $after->code])->toBe([DeliveryOutcome::PARKED, 'PEPPOL_NO_RECIPIENT'])
        ->and(($this->invoices)())->toBe([])
        ->and((int) $again->id)->not->toBe($id)
        ->and($this->s['reviews']->find((int) $again->id)->isOpen())->toBeTrue()
        ->and($this->s['reviews']->find($id)->resolution)->toMatchArray(['action' => 'alternative', 'path' => 'email'])
        ->and(DB::table('efaktura_deadlines')->where('kind', 'issue_by')->value('decision'))->toBe('alternative');
});

it('records no alternative delivery for a create recovered after the transitional regime ended: it takes the Peppol path', function () {
    efakturaFreeze($this->fake, '2030-06-30T08:00:00Z');
    $id = ($this->hold)();
    $this->actions->act($id, 'alternative', 'manager:7', 'Agreed.', ['channel' => 'email', 'basis' => 'written', 'consent_on' => '2030-06-30']);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');

    $lost = ($this->deliver)();
    efakturaFreeze($this->fake, '2030-07-01T08:00:00Z');
    $recovered = ($this->deliver)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        // The buyer is still outside Peppol: held before the send.
        ->and([$recovered->kind, $recovered->code])->toBe([DeliveryOutcome::PARKED, 'PEPPOL_NO_RECIPIENT'])
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toBe([])
        ->and(($this->invoices)())->toHaveCount(1)
        ->and($this->s['orderRefs']->metadata($this->s['connection'], efakturaOrder()))->not->toHaveKey('delivery_path')
        ->and(($this->documentOf)()->status(DocumentStatus::DELIVERY))->not->toBe(DocumentStatus::SENT)
        ->and(DB::table('efaktura_deadlines')->where('kind', 'issue_by')->value('decision'))->toBe('alternative');
});

it('holds an invoice issued under an alternative decision set aside before it was carried out while the buyer is not in Peppol, and sends it once registered', function () {
    // Ended before 2027, so the same-day send rule does not hold the send back.
    ($this->setUp)(['peppol' => ['alternative_until' => '2026-12-08']]);
    $id = ($this->hold)();
    $this->actions->act($id, 'alternative', 'manager:7', 'Agreed.', ['channel' => 'email', 'basis' => 'written', 'consent_on' => '2026-12-08']);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    efakturaFreeze($this->fake, '2026-12-09T10:00:00Z');

    // The recovery and then the invoice on record (the reference path), both after the cutoff.
    $recovered = ($this->deliver)();
    $again = ($this->deliver)();
    $review = ($this->review)('PEPPOL_NO_RECIPIENT');
    $item = $this->s['reviews']->find((int) $review->id);

    expect([$recovered->kind, $recovered->code])->toBe([DeliveryOutcome::PARKED, 'PEPPOL_NO_RECIPIENT'])
        ->and([$again->kind, $again->code])->toBe([DeliveryOutcome::PARKED, 'PEPPOL_NO_RECIPIENT'])
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toBe([])
        ->and(($this->invoices)())->toHaveCount(1)
        ->and((int) $review->id)->not->toBe($id)
        ->and($item->isOpen())->toBeTrue()
        ->and($item->details)->toMatchArray(['peppol_id' => '9915:2099000001', 'order_id' => '1001', 'reason' => 'alternative_ended', 'actions' => NoRecipientActions::AFTER_ISSUE])
        ->and($item->details['invoice_id'] ?? null)->toBeString();

    $this->fake->registerParticipant(...EF07_PARTICIPANTS);
    $done = $this->actions->recheck((int) $review->id, 'manager:7', 'The buyer registered.');
    ($this->deliver)();
    ($this->deliver)();

    expect($done)->toMatchArray(['outcome' => 'found', 'review' => 'resolved'])
        ->and($this->s['reviews']->find((int) $review->id)->isOpen())->toBeFalse()
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1)
        ->and(($this->invoices)())->toHaveCount(1);
});

// ---- the deadline watch -------------------------------------------------------------------------------------

it('warns of a held invoice\'s issue deadline three days before and once after its day ended in Bratislava, once each', function () {
    $id = ($this->hold)();
    $run = fn () => $this->watcher->run($this->s['connection']);

    $early = $run();
    efakturaFreeze($this->fake, '2026-12-20T00:30:00Z');
    $near = $run();
    $again = $run();
    $warning = ($this->review)('ISSUE_DEADLINE_NEAR');
    $this->s['reviews']->resolve((int) $warning->id, 'manager:7', 'Waiting for the buyer.');
    efakturaFreeze($this->fake, '2026-12-23T22:59:00Z'); // 23:59 in Bratislava: the day has not ended
    $lastDay = $run();
    efakturaFreeze($this->fake, '2026-12-23T23:00:00Z');
    $missed = $run();
    $after = $run();

    expect($early[ 'ISSUE_DEADLINE_NEAR'])->toBe(0)
        ->and($near['ISSUE_DEADLINE_NEAR'])->toBe(1)
        ->and($again['ISSUE_DEADLINE_NEAR'])->toBe(0)
        ->and(json_decode($warning->details, true))->toBe(['order_id' => '1001', 'due_on' => '2026-12-23'])
        ->and($lastDay['ISSUE_DEADLINE_MISSED'] + $lastDay['ISSUE_DEADLINE_NEAR'])->toBe(0)
        ->and(DB::table('efaktura_reviews')->where('code', 'ISSUE_DEADLINE_NEAR')->count())->toBe(1)
        ->and($missed['ISSUE_DEADLINE_MISSED'])->toBe(1)
        ->and($after['ISSUE_DEADLINE_MISSED'])->toBe(0)
        ->and(DB::table('efaktura_deadlines')->where('kind', 'issue_by')->value('status'))->toBe('missed')
        ->and($this->s['reviews']->find($id)->isOpen())->toBeTrue()
        ->and(($this->invoices)())->toBe([]);
});

it('checks every open row in one run, page after page, also when the first page stays open', function () {
    $rows = [];

    foreach (range(1, DeadlineWatcher::BATCH + 1) as $i) {
        // The first page only warns (the rows stay open), the last row is already missed.
        $rows[] = ['connection_id' => $this->s['connection']->id(), 'environment' => 'test', 'commerce_source' => EFAKTURA_TEST_SOURCE, 'order_local_id' => (string) (5000 + $i),
            'kind' => HoldDeadlines::ISSUE_BY, 'due_on' => $i > DeadlineWatcher::BATCH ? '2026-12-07' : '2026-12-10', 'status' => HoldDeadlines::OPEN];
    }

    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table(HoldDeadlines::TABLE)->insert($chunk);
    }

    $report = $this->watcher->run($this->s['connection']);

    expect($report['ISSUE_DEADLINE_NEAR'])->toBe(DeadlineWatcher::BATCH)
        ->and($report['ISSUE_DEADLINE_MISSED'])->toBe(1)
        ->and(DB::table(HoldDeadlines::TABLE)->where('order_local_id', (string) (5001 + DeadlineWatcher::BATCH))->value('status'))->toBe(HoldDeadlines::MISSED);
});

it('writes the watches of invoices in flight at the upgrade once, from their send and issue dates', function () {
    ($this->setUp)(['deadlines' => ['report_days' => 5]]);
    $this->fake->switch('peppol_settle_seconds', 999999);
    ($this->order)();
    ($this->deliver)();
    $sentAt = (string) DB::table('efaktura_sent_documents')->value('sent_at');
    // Before the upgrade: no watch rows, and no backfill done yet.
    DB::table('efaktura_deadlines')->whereIn('kind', [HoldDeadlines::STATUS_BY, HoldDeadlines::REPORT_BY])->delete();
    efakturaTravel($this->fake, 3600);

    $first = $this->watcher->run($this->s['connection']);
    $rows = DB::table('efaktura_deadlines')->pluck('due_on', 'kind')->all();
    $statusDue = DB::table('efaktura_deadlines')->where('kind', HoldDeadlines::STATUS_BY)->value('due_at');
    $again = $this->watcher->backfill($this->s['connection']);
    DB::table('efaktura_deadlines')->whereIn('kind', [HoldDeadlines::STATUS_BY, HoldDeadlines::REPORT_BY])->delete();
    $second = $this->watcher->run($this->s['connection']);

    expect($first['backfilled'])->toBe(2)
        ->and(substr((string) $rows[HoldDeadlines::REPORT_BY], 0, 10))->toBe('2026-12-13')
        ->and($statusDue)->toBe(\Carbon\Carbon::parse($sentAt, 'UTC')->addHours(4)->format('Y-m-d H:i:s'))
        ->and($first['PEPPOL_STATUS_UNKNOWN'])->toBe(0)
        ->and($again)->toBe(0)
        ->and($second['backfilled'])->toBe(0)
        ->and(DB::table('efaktura_deadlines')->whereIn('kind', [HoldDeadlines::STATUS_BY, HoldDeadlines::REPORT_BY])->count())->toBe(0);
});

it('backfills the watches of a send the poller has not discovered yet, from its pending state in K44', function () {
    ($this->setUp)(['deadlines' => ['report_days' => 5]]);
    $this->fake->switch('peppol_settle_seconds', 999999);
    ($this->order)();
    ($this->deliver)();
    $pendingAt = ($this->documentOf)()->statusTimes[DocumentStatus::SUBMISSION];
    // A send made before the watch existed: no sent row (Poller::discover() adds it later), no watch rows.
    DB::table('efaktura_sent_documents')->delete();
    DB::table('efaktura_deadlines')->whereIn('kind', [HoldDeadlines::STATUS_BY, HoldDeadlines::REPORT_BY])->delete();
    efakturaTravel($this->fake, 3600);

    $report = $this->watcher->run($this->s['connection']);

    expect($report['backfilled'])->toBe(2)
        ->and(DB::table('efaktura_deadlines')->where('kind', HoldDeadlines::STATUS_BY)->value('due_at'))
        ->toBe(\Carbon\Carbon::parse($pendingAt)->utc()->addHours(4)->format('Y-m-d H:i:s'))
        ->and(DB::table('efaktura_deadlines')->where('kind', HoldDeadlines::REPORT_BY)->value('document_id'))->toBe(($this->documentOf)()->id);
});

it('backfills the report watches later when report_days is set after the first backfill ran without it, once', function () {
    ($this->setUp)();
    ($this->order)();
    ($this->deliver)();
    DB::table('efaktura_deadlines')->whereIn('kind', [HoldDeadlines::STATUS_BY, HoldDeadlines::REPORT_BY])->delete();
    $days = new \ArrayObject(['n' => null]);
    $package = $this->s['settings']->package();
    $watcher = new DeadlineWatcher($this->s['holds'], $this->s['queries'], $this->s['orderRefs'], $this->s['reviews'],
        new \Elcreator\aFinaEfaktura\Support\Settings(static fn () => ['deadlines' => ['report_days' => $days['n']]] + $package), $this->s['clock']);

    $watcher->run($this->s['connection']);
    $none = DB::table('efaktura_deadlines')->where('kind', HoldDeadlines::REPORT_BY)->count();
    $days['n'] = 5;
    $second = $watcher->run($this->s['connection']);
    $third = $watcher->run($this->s['connection']);

    expect($none)->toBe(0)
        ->and($second['backfilled'])->toBe(1)
        ->and($third['backfilled'])->toBe(0)
        ->and(DB::table('efaktura_deadlines')->where('kind', HoldDeadlines::REPORT_BY)->count())->toBe(1);
});

it('moves the due day of open report watches when report_days changes, never of a closed one', function () {
    ($this->setUp)(['deadlines' => ['report_days' => 5]]);
    $this->s['orders']->put(efakturaOrder(['localId' => '1001', 'reference' => 'DEMO-1001']));
    $this->s['orders']->put(efakturaOrder(['localId' => '1002', 'reference' => 'DEMO-1002']));
    ($this->deliver)();
    ($this->deliver)(['orderId' => '1002', 'factId' => 'fact-1002']);
    $days = new \ArrayObject(['n' => 5]);
    $package = $this->s['settings']->package();
    $watcher = new DeadlineWatcher($this->s['holds'], $this->s['queries'], $this->s['orderRefs'], $this->s['reviews'],
        new \Elcreator\aFinaEfaktura\Support\Settings(static fn () => ['deadlines' => ['report_days' => $days['n']]] + $package), $this->s['clock']);
    $due = fn (string $order) => substr((string) DB::table('efaktura_deadlines')->where('kind', HoldDeadlines::REPORT_BY)->where('order_local_id', $order)->value('due_on'), 0, 10);

    $watcher->run($this->s['connection']);
    $before = [$due('1001'), $due('1002')];
    DB::table('efaktura_deadlines')->where('kind', HoldDeadlines::REPORT_BY)->where('order_local_id', '1002')->update(['status' => HoldDeadlines::MISSED]);
    $days['n'] = 10;
    $watcher->run($this->s['connection']);

    expect($before)->toBe(['2026-12-13', '2026-12-13'])
        ->and($due('1001'))->toBe('2026-12-18')
        ->and($due('1002'))->toBe('2026-12-13')
        ->and(DB::table('efaktura_deadlines')->where('kind', HoldDeadlines::REPORT_BY)->where('order_local_id', '1001')->value('status'))->toBe(HoldDeadlines::OPEN);
});

it('backfills no watch for a settled send, nor a report deadline for a reported invoice or without report_days', function () {
    ($this->setUp)(['deadlines' => ['report_days' => 5]]);
    ($this->order)();
    ($this->deliver)();
    $this->s['registry']->transition(($this->documentOf)()->id, new \Elcreator\aFina\Documents\StatusReport(DocumentStatus::SUBMISSION, DocumentStatus::ACCEPTED, '2026-12-08T10:01:00.000Z', null, 'efaktura'));
    $this->s['registry']->transition(($this->documentOf)()->id, new \Elcreator\aFina\Documents\StatusReport(DocumentStatus::REPORTING, DocumentStatus::REPORTED, '2026-12-08T10:02:00.000Z', null, 'efaktura'));
    DB::table('efaktura_deadlines')->whereIn('kind', [HoldDeadlines::STATUS_BY, HoldDeadlines::REPORT_BY])->delete();
    $reported = $this->watcher->run($this->s['connection']);
    ($this->setUp)();
    ($this->order)();
    ($this->deliver)();
    $this->s['registry']->transition(($this->documentOf)()->id, new \Elcreator\aFina\Documents\StatusReport(DocumentStatus::SUBMISSION, DocumentStatus::ACCEPTED, '2026-12-08T10:01:00.000Z', null, 'efaktura'));
    DB::table('efaktura_deadlines')->whereIn('kind', [HoldDeadlines::STATUS_BY, HoldDeadlines::REPORT_BY])->delete();
    $unset = $this->watcher->run($this->s['connection']);

    expect($reported['backfilled'])->toBe(0)
        ->and($unset['backfilled'])->toBe(0)
        ->and(DB::table('efaktura_deadlines')->whereIn('kind', [HoldDeadlines::STATUS_BY, HoldDeadlines::REPORT_BY])->count())->toBe(0);
});

it('watches the issue deadline of an order held before the upgrade, from its row as EF05 wrote it', function () {
    ($this->order)();
    DB::table('efaktura_deadlines')->insert(['connection_id' => $this->s['connection']->id(), 'environment' => $this->s['connection']->environment(), 'order_local_id' => '1001',
        'commerce_source' => efakturaOrder()->source, 'kind' => HoldDeadlines::ISSUE_BY, 'due_on' => '2026-12-09', 'status' => 'open', 'created_at' => '2026-12-01 10:00:00',
        'updated_at' => '2026-12-01 10:00:00']);
    efakturaFreeze($this->fake, '2026-12-10T08:00:00Z');

    $report = $this->watcher->run($this->s['connection']);

    expect($report['backfilled'])->toBe(0)
        ->and($report['ISSUE_DEADLINE_MISSED'])->toBe(1)
        ->and(DB::table('efaktura_deadlines')->where('kind', HoldDeadlines::ISSUE_BY)->value('status'))->toBe(HoldDeadlines::MISSED);
});

it('counts no backfilled row as a raised review in the console summary', function () {
    ($this->setUp)(['deadlines' => ['report_days' => 5]]);
    $this->fake->switch('peppol_settle_seconds', 999999);
    ($this->order)();
    ($this->deliver)();
    DB::table('efaktura_deadlines')->whereIn('kind', [HoldDeadlines::STATUS_BY, HoldDeadlines::REPORT_BY])->delete();

    [$code, $out] = efakturaRun(new \Elcreator\aFinaEfaktura\Console\DeadlinesCommand(), [], $this->s['connections'], $this->watcher, $this->s['settings']);

    expect($code)->toBe(0)
        ->and($out)->toBe('Checked the deadlines of 1 connections; 0 reviews raised.')
        ->and(DB::table('efaktura_deadlines')->whereIn('kind', [HoldDeadlines::STATUS_BY, HoldDeadlines::REPORT_BY])->count())->toBe(2);
});

it('closes the issue deadline of a held order once its invoice exists, raising nothing', function () {
    ($this->hold)();
    $this->fake->registerParticipant(...EF07_PARTICIPANTS);
    $this->actions->recheck((int) ($this->review)('PEPPOL_NO_RECIPIENT')->id, 'manager:7', 'Registered.');
    ($this->deliver)();
    efakturaFreeze($this->fake, '2026-12-24T10:00:00Z');

    $this->watcher->run($this->s['connection']);

    expect(DB::table('efaktura_reviews')->whereIn('code', ['ISSUE_DEADLINE_NEAR', 'ISSUE_DEADLINE_MISSED'])->count())->toBe(0);
});

it('alerts once when a Peppol invoice is not confirmed SENT within peppol.status_alert_hours, and not when it was', function (bool $sent) {
    ($this->order)();
    ($this->deliver)();

    if ($sent) {
        efakturaRunOriginalJob($this->s);
    }

    $row = DB::table('efaktura_deadlines')->where('kind', 'status_by')->first();
    efakturaTravel($this->fake, 3 * 3600 + 3540);
    $before = $this->watcher->run($this->s['connection']);
    efakturaTravel($this->fake, 120);
    $due = $this->watcher->run($this->s['connection']);
    $again = $this->watcher->run($this->s['connection']);

    expect($row->due_at)->toBe('2026-12-08 14:00:00')
        ->and($before['PEPPOL_STATUS_UNKNOWN'])->toBe(0)
        ->and($due['PEPPOL_STATUS_UNKNOWN'])->toBe($sent ? 0 : 1)
        ->and($again['PEPPOL_STATUS_UNKNOWN'])->toBe(0)
        ->and(DB::table('efaktura_deadlines')->where('kind', 'status_by')->value('status'))->toBe($sent ? 'met' : 'missed');
})->with(['not sent' => [false], 'sent' => [true]])->beforeEach(function () {
    $this->fake->switch('peppol_settle_seconds', 999999);
});

it('watches no send status of an invoice waiting before its send (no Peppol credits, the send refused): that wait is told on its own', function () {
    $this->fake->credits(FakeEfaktura::ORG, 0);
    ($this->order)();
    $held = ($this->deliver)();
    efakturaTravel($this->fake, 5 * 3600);

    $report = $this->watcher->run($this->s['connection']);

    expect($held->kind)->toBe(DeliveryOutcome::RETRY)
        ->and(($this->documentOf)()->status(DocumentStatus::SUBMISSION))->toBeNull()
        ->and(DB::table('efaktura_deadlines')->where('kind', 'status_by')->count())->toBe(0)
        ->and($report['PEPPOL_STATUS_UNKNOWN'])->toBe(0);
});

it('writes no report_by by default', function () {
    ($this->order)();
    ($this->deliver)();

    expect(DB::table('efaktura_deadlines')->where('kind', 'report_by')->count())->toBe(0)
        ->and(collect(($this->documentOf)()->deadlines)->firstWhere('kind', 'report_by'))->toBeNull();
});

it('watches the report deadline of an existing document recorded again after the backfill, once', function () {
    ($this->setUp)(['deadlines' => ['report_days' => 5]]);
    ($this->order)();
    ($this->deliver)();
    $document = ($this->documentOf)();
    $invoice = \Elcreator\aFinaEfaktura\Invoice\IssuedInvoice::fromArray((array) $this->s['orderRefs']->metadata($this->s['connection'], efakturaOrder())['invoice']);
    DB::table('efaktura_deadlines')->where('kind', HoldDeadlines::REPORT_BY)->delete();

    $this->s['recorder']->record($this->s['connection'], efakturaOrder(), $invoice, true, null);
    $this->s['recorder']->record($this->s['connection'], efakturaOrder(), $invoice, true, null);

    expect(DB::table('efaktura_deadlines')->where('kind', HoldDeadlines::REPORT_BY)->pluck('document_id')->all())->toBe([$document->id]);
});

it('with deadlines.report_days alerts once the day ended without a reported state', function () {
    ($this->setUp)(['deadlines' => ['report_days' => 5]]);
    ($this->order)();
    ($this->deliver)();
    $row = DB::table('efaktura_deadlines')->where('kind', 'report_by')->first();
    $document = $this->s['queries']->find($row->document_id);
    efakturaFreeze($this->fake, '2026-12-13T22:30:00Z');
    $onTime = $this->watcher->run($this->s['connection']);
    efakturaFreeze($this->fake, '2026-12-13T23:00:00Z');
    $late = $this->watcher->run($this->s['connection']);

    expect($row->due_on)->toStartWith('2026-12-13')
        ->and(collect($document->deadlines)->firstWhere('kind', 'report_by')?->basis)->toBe(\Elcreator\aFinaEfaktura\Documents\DocumentRecorder::BASIS_REPORT)
        ->and($onTime['REPORT_STATUS_UNKNOWN'])->toBe(0)
        ->and($late['REPORT_STATUS_UNKNOWN'])->toBe(1);
});

it('watches no report of an invoice outside Peppol, which nobody reports, and closes a watch written before', function () {
    ($this->setUp)(['invoice' => ['scope' => 'all'], 'deadlines' => ['report_days' => 5]]);
    ($this->order)(['customer' => efakturaPerson()]);
    ($this->deliver)();
    $document = ($this->documentOf)();
    $written = DB::table('efaktura_deadlines')->where('kind', 'report_by')->count();
    $backfilled = $this->watcher->run($this->s['connection'])['backfilled'];
    // As written before EF18.
    $this->s['holds']->track($this->s['connection'], efakturaOrder(), HoldDeadlines::REPORT_BY, '2026-12-13', null, $document->id, $document->externalId);
    efakturaFreeze($this->fake, '2026-12-20T10:00:00Z');
    $late = $this->watcher->run($this->s['connection']);

    expect($document->format)->toBe(LegalDocument::PDF)
        ->and(collect($document->deadlines)->firstWhere('kind', 'report_by'))->toBeNull()
        ->and($written)->toBe(0)
        ->and($backfilled)->toBe(0)
        ->and($late['REPORT_STATUS_UNKNOWN'])->toBe(0)
        ->and(DB::table('efaktura_deadlines')->where('kind', 'report_by')->value('status'))->toBe(HoldDeadlines::VOID);
});

it('watches no report of an invoice on the alternative path: only one the delivery service sends is reported', function () {
    ($this->setUp)(['deadlines' => ['report_days' => 5]]);
    $this->actions->act(($this->hold)(), 'alternative', 'manager:7', 'Agreed.', $this->consent);
    ($this->deliver)();
    $status = fn () => DB::table('efaktura_deadlines')->where('kind', 'report_by')->value('status');
    $closed = $status();
    DB::table('efaktura_deadlines')->where('kind', 'report_by')->delete();
    $backfilled = $this->watcher->run($this->s['connection'])['backfilled'];
    $document = ($this->documentOf)();
    $this->s['holds']->track($this->s['connection'], efakturaOrder(), HoldDeadlines::REPORT_BY, '2026-12-13', null, $document->id, $document->externalId);
    efakturaFreeze($this->fake, '2026-12-20T10:00:00Z');
    $late = $this->watcher->run($this->s['connection']);

    expect($closed)->toBe(HoldDeadlines::VOID)
        ->and($backfilled)->toBe(0)
        ->and($late['REPORT_STATUS_UNKNOWN'])->toBe(0)
        ->and($status())->toBe(HoldDeadlines::VOID);
});

it('meets a report_by on a reported state and raises nothing more on a rejected one', function (string $status, string $rowStatus) {
    ($this->setUp)(['deadlines' => ['report_days' => 5]]);
    ($this->order)();
    ($this->deliver)();
    $row = DB::table('efaktura_deadlines')->where('kind', 'report_by')->first();
    $this->s['registry']->transition($row->document_id, new \Elcreator\aFina\Documents\StatusReport(DocumentStatus::REPORTING, $status, '2026-12-09T10:00:00.000Z', null, 'efaktura'));
    efakturaFreeze($this->fake, '2026-12-20T10:00:00Z');

    $this->watcher->run($this->s['connection']);

    expect(DB::table('efaktura_deadlines')->where('kind', 'report_by')->value('status'))->toBe($rowStatus)
        ->and(DB::table('efaktura_reviews')->where('code', 'REPORT_STATUS_UNKNOWN')->count())->toBe(0);
})->with([['reported', 'met'], ['rejected', 'rejected']]);

it('voids a watched row whose K44 document is gone', function () {
    ($this->order)();
    ($this->deliver)();
    DB::table('efaktura_deadlines')->where('kind', 'status_by')->update(['document_id' => '00000000-0000-4000-8000-000000000000']);

    $report = $this->watcher->run($this->s['connection']);

    expect($report['void'])->toBe(1);
});

it('names the rule of the issue deadline on the K44 document', function () {
    ($this->order)();
    ($this->deliver)();

    expect(collect(($this->documentOf)()->deadlines)->firstWhere('kind', 'issue_by')?->basis)->toBe('SK 222/2004 § 85o ods. 6 (LB-SK-EINV-ISSUE)');
});

// ---- manual record ------------------------------------------------------------------------------------------

it('records a delivery state and the buyer\'s answer by hand, with the operator as source', function () {
    ($this->order)();
    ($this->deliver)();
    $document = ($this->documentOf)();

    $delivered = $this->manual->record($this->s['connection'], $document->id, 'delivery', 'delivered', 'manager:7', 'efaktura.sk shows the delivery proof.',
        new DateTimeImmutable('2026-12-08T09:59:00Z'));
    $rejected = $this->manual->record($this->s['connection'], $document->id, 'response', 'rejected', 'manager:7', 'Buyer disputes the quantity.');
    $document = ($this->documentOf)();
    $response = collect($this->s['queries']->history($document->id))->firstWhere('dimension', DocumentStatus::RESPONSE);

    expect($delivered['applied'])->toBeTrue()
        ->and($rejected['applied'])->toBeTrue()
        ->and($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::DELIVERED)
        ->and($document->status(DocumentStatus::RESPONSE))->toBe(DocumentStatus::REJECTED)
        ->and([$response->source, $response->actor, $response->reason])->toBe(['operator', 'manager:7', 'Buyer disputes the quantity.'])
        ->and($document->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::ISSUED);
});

it('refuses a hand-made submission state, a future time, another connection\'s document and a missing reason', function () {
    ($this->order)();
    ($this->deliver)();
    $id = ($this->documentOf)()->id;
    $other = efakturaBareConnection('org_other_demo');

    expect(fn () => $this->manual->record($this->s['connection'], $id, 'submission', 'accepted', 'manager:7', 'x'))->toThrow(InvalidArgumentException::class, 'Only delivery')
        ->and(fn () => $this->manual->record($this->s['connection'], $id, 'delivery', 'sent', 'manager:7', 'x'))->toThrow(InvalidArgumentException::class, 'Only delivery')
        ->and(fn () => $this->manual->record($this->s['connection'], $id, 'delivery', 'delivered', 'manager:7', 'x', new DateTimeImmutable('2026-12-08T11:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'future')
        ->and(fn () => $this->manual->record($this->s['connection'], $id, 'delivery', 'delivered', 'manager:7', 'x', new DateTimeImmutable('2026-12-08T10:01:00Z')))
        ->toThrow(InvalidArgumentException::class, 'future')
        ->and(fn () => $this->manual->record($other, $id, 'delivery', 'delivered', 'manager:7', 'x'))->toThrow(InvalidArgumentException::class, 'not an efaktura.sk document')
        ->and(fn () => $this->manual->record($this->s['connection'], $id, 'delivery', 'delivered', 'manager:7', ''))->toThrow(InvalidArgumentException::class, 'reason');
});

it('keeps an older hand record in the history only, and lets a later provider state through', function () {
    ($this->order)();
    ($this->deliver)();
    $id = ($this->documentOf)()->id;
    $this->s['registry']->transition($id, new \Elcreator\aFina\Documents\StatusReport(DocumentStatus::DELIVERY, DocumentStatus::DELIVERED, '2026-12-08T09:50:00.000Z', null, 'efaktura'));

    $older = $this->manual->record($this->s['connection'], $id, 'delivery', 'failed', 'manager:7', 'Mistake', new DateTimeImmutable('2026-12-08T09:40:00Z'));
    $newer = $this->manual->record($this->s['connection'], $id, 'delivery', 'failed', 'manager:7', 'Buyer\'s access point bounced it', new DateTimeImmutable('2026-12-08T09:55:00Z'));
    $this->s['registry']->transition($id, new \Elcreator\aFina\Documents\StatusReport(DocumentStatus::DELIVERY, DocumentStatus::DELIVERED, '2026-12-08T09:58:00.000Z', null, 'efaktura'));

    expect($older['applied'])->toBeFalse()
        ->and($newer['applied'])->toBeTrue()
        ->and($this->s['queries']->find($id)->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::DELIVERED);
});

it('decides staleness after taking the invoice lock', function () {
    ($this->order)();
    ($this->deliver)();
    $id = ($this->documentOf)()->id;
    $done = false;
    // A provider state newer than the hand record lands between the first read and the lock.
    DB::listen(function () use (&$done, $id) {
        if (!$done && DB::transactionLevel() > 0) {
            $done = true;
            $this->s['registry']->transition($id, new \Elcreator\aFina\Documents\StatusReport(DocumentStatus::DELIVERY, DocumentStatus::DELIVERED, '2026-12-08T09:59:00.000Z', null, 'efaktura'));
        }
    });

    $result = $this->manual->record($this->s['connection'], $id, 'delivery', 'failed', 'manager:7', 'Late entry', new DateTimeImmutable('2026-12-08T09:50:00Z'));

    expect($done)->toBeTrue()
        ->and($result['applied'])->toBeFalse()
        ->and($this->s['queries']->find($id)->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::DELIVERED);
});

// ---- console ------------------------------------------------------------------------------------------------

it('runs the actions, the manual record and the deadline watch from the console', function () {
    $id = ($this->hold)();
    $hold = fn (array $input) => efakturaRun(new \Elcreator\aFinaEfaktura\Console\HoldCommand(), $input, $this->actions);

    [$noReason, $why] = $hold(['review' => (string) $id, 'action' => 'send_anyway']);
    [$code, $out] = $hold(['review' => (string) $id, 'action' => 'alternative', '--reason' => 'Agreed', '--actor' => 'manager:7', '--channel' => 'email', '--basis' => 'written',
        '--consent-on' => '2026-12-07']);
    ($this->deliver)();
    $document = ($this->documentOf)();
    [$recorded, $recordOut] = efakturaRun(new \Elcreator\aFinaEfaktura\Console\RecordCommand(), ['document' => $document->id, 'dimension' => 'response', 'status' => 'accepted',
        '--reason' => 'Buyer confirmed by phone'], $this->manual, $this->s['queries'], $this->s['repo']);
    [$watched, $watchOut] = efakturaRun(new \Elcreator\aFinaEfaktura\Console\DeadlinesCommand(), [], $this->s['connections'], $this->watcher, $this->s['settings']);

    expect([$noReason, $why])->toBe([1, 'Give the reason: --reason="…".'])
        ->and($code)->toBe(0)
        ->and($out)->toStartWith("Review {$id} is resolved: the held delivery issues the invoice without a Peppol send")
        ->and($recorded)->toBe(0)
        ->and($recordOut)->toStartWith("Recorded response: accepted on document {$document->id} at ")
        ->and($watched)->toBe(0)
        ->and($watchOut)->toBe('Checked the deadlines of 1 connections; 0 reviews raised.');
});

// ---- fake ---------------------------------------------------------------------------------------------------

it('serves the UBL of an unsent invoice as a preview, or not at all when unsent_ubl_download is none', function (string $value, int $status) {
    $this->fake->switch('unsent_ubl_download', $value);
    $id = json_decode(efakturaFake($this->fake, 'POST', 'invoices', efakturaInvoiceBody())->body, true)['data']['id'];

    $response = efakturaFake($this->fake, 'GET', "invoices/{$id}/xml");

    expect($response->status)->toBe($status)
        ->and($response->headers['X-Efaktura-Ubl-Source'] ?? null)->toBe($status === 200 ? 'preview' : null);
})->with([['preview', 200], ['none', 404]]);

// ---- provider -----------------------------------------------------------------------------------------------

it('builds the actions, the manual record and the watcher lazily, lists their commands and schedules efaktura:deadlines hourly', function () {
    $app = efakturaBoot();
    (new \Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider($app))->register();
    $source = (string) file_get_contents(efakturaPath('src/aFinaEfakturaServiceProvider.php'));

    expect($app->bound(NoRecipientActions::class))->toBeTrue()
        ->and($app->resolved(NoRecipientActions::class))->toBeFalse()
        ->and($app->bound(ManualStatus::class))->toBeTrue()
        ->and($app->bound(DeadlineWatcher::class))->toBeTrue()
        ->and($source)->toContain('HoldCommand::class', 'RecordCommand::class', 'DeadlinesCommand::class', "Schedules::every(\$this->app, 'efaktura:deadlines', 60)");
});
