<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFinaEfaktura\Payments\PaymentIntents;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = [], array $config = []): void {
        $this->s = efakturaExport($this->fake, $package, $config);
    };
    ($this->setUp)();
    $this->order = fn (array $o = []) => $this->s['orders']->put(efakturaOrder($o));
    $this->deliver = fn (array $o = []) => $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured($o));
    $this->invoices = fn () => array_values($this->fake->invoices());
    $this->document = fn (string $id) => $this->s['queries']->find($id);
});

// ---- MVP (spec §28.2-1) --------------------------------------------------------------------------------------

it('issues, records in K44, sends through Peppol, and posts the payment once efaktura.sk confirms SENT', function () {
    ($this->order)();

    $first = ($this->deliver)(['eventId' => '0192a4f0-0000-7000-8000-000000000001']);
    $invoice = ($this->invoices)()[0];
    $job = efakturaRunOriginalJob($this->s);
    $second = ($this->deliver)(['eventId' => '0192a4f0-0000-7000-8000-000000000001']);
    $invoice = $this->fake->invoice($invoice['id']);
    $document = ($this->document)($second->receipt['document_id']);

    expect($first->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($first->code)->toBe('AWAITING_SENT')
        ->and($job->kind)->toBe('succeeded')
        ->and($job->result)->toBe(['submission' => 'accepted', 'original' => 'stored'])
        ->and($second->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($second->receipt)->toMatchArray(['invoice_id' => $invoice['id'], 'number' => 'FA' . $invoice['number'], 'peppol' => 'expected'])
        ->and($invoice['peppol_status'])->toBe('SENT')
        ->and($invoice['status'])->toBe('paid')
        ->and($invoice['payments'])->toHaveCount(1)
        ->and($document->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::ACCEPTED)
        ->and($document->original()->role)->toBe(DocumentFile::ORIGINAL)
        ->and(DB::table(PaymentIntents::TABLE)->value('status'))->toBe('posted');
});

it('posts the payment of a fact id with separators once, under its URL-encoded ref', function () {
    ($this->order)();
    $event = ['eventId' => '0192a4f0-0000-7000-8000-0000000000f1', 'factId' => 'pay:shop/1 x'];

    ($this->deliver)($event);
    efakturaRunOriginalJob($this->s);
    $second = ($this->deliver)($event);
    $again = ($this->deliver)($event);
    $invoice = $this->fake->invoice(($this->invoices)()[0]['id']);

    expect($second->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($again->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($invoice['payments'])->toHaveCount(1)
        ->and(DB::table(PaymentIntents::TABLE)->pluck('fact_ref')->all())->toBe(['pay%3Ashop%2F1%20x']);
});

it('records the invoice in K44 before the send, with the buyer as the Peppol recipient, deadlines and the variable symbol', function () {
    ($this->order)();

    ($this->deliver)(['entityId' => '0192a4f0-7c1e-7d3a-9b1e-00000000aaaa']);
    $documentId = $this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder());
    $before = ($this->document)($documentId);
    efakturaRunOriginalJob($this->s);
    ($this->deliver)(['entityId' => '0192a4f0-7c1e-7d3a-9b1e-00000000aaaa']);
    $document = ($this->document)($documentId);
    $invoice = ($this->invoices)()[0];

    expect([$document->provider, $document->kind, $document->externalId, $document->number, $document->series, $document->format, $document->jurisdiction])
        ->toBe(['efaktura', 'invoice', $invoice['id'], '20260001', 'FA', 'peppol_bis3', 'SK'])
        ->and($before->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::ISSUED)
        ->and($before->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::PENDING)
        ->and($before->original())->toBeNull()
        ->and($document->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::ACCEPTED)
        ->and([$document->recipient->peppolScheme, $document->recipient->peppolId])->toBe(['9915', '2099000001'])
        ->and([$document->totals->total->amount_minor, $document->totals->taxBase->amount_minor, $document->totals->vat->amount_minor])->toBe([12300, 10000, 2300])
        ->and(array_map(fn ($d) => [$d->kind, $d->due], $document->deadlines))->toContain(['issue_by', '2026-12-23'])
        ->and($document->identifiers)->toBe(['payment_reference' => '20260001'])
        ->and(array_map(fn ($l) => [$l->type, $l->id], $document->links))->toEqualCanonicalizing([['order', '1001'], ['payment', '0192a4f0-7c1e-7d3a-9b1e-00000000aaaa']])
        ->and($document->original()->mime)->toBe('application/xml');
});

it('sends the invoice once: the send is not repeated by a redelivery while it waits for SENT', function () {
    ($this->order)();

    ($this->deliver)(['eventId' => '0192a4f0-0000-7000-8000-000000000002']);
    $again = ($this->deliver)(['eventId' => '0192a4f0-0000-7000-8000-000000000002']);

    expect($again->code)->toBe('AWAITING_SENT')
        ->and($this->fake->calls('POST', 'invoices'))->toHaveCount(1)
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1)
        ->and($this->s['quota']->sends($this->s['connection']))->toBe(1);
});

// ---- Creates in doubt (spec §18) ------------------------------------------------------------------------------

it('recovers a create whose answer was lost: waits inside the window, then sends the same key and gets the same invoice', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');

    $lost = ($this->deliver)();
    $inside = ($this->deliver)();
    efakturaTravel($this->fake, 600);
    $after = ($this->deliver)();
    $keys = array_map(fn ($c) => $c->idempotencyKey, $this->fake->calls('POST', 'invoices'));

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($inside->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($after->code)->toBe('AWAITING_SENT')
        ->and(($this->invoices)())->toHaveCount(1)
        ->and(count(array_unique($keys)))->toBe(1);
});

it('issues for an order without a delivery country only with the setting, sends the same invoice and keeps that it was assumed', function (bool $lost) {
    efakturaFreeze($this->fake, '2027-01-05T10:00:00Z');
    $issue = function (array $package, array $order) use ($lost): array {
        ($this->setUp)($package);
        ($this->order)($order);
        $lost && $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
        $outcome = ($this->deliver)();

        if ($lost) {
            // Recovered from what the attempt kept, whatever the setting is by now.
            ($this->setUp)([]);
            ($this->order)($order);
            efakturaTravel($this->fake, 600);
            $outcome = ($this->deliver)();
        }

        $this->payload = $this->s['builder']->build($this->s['connection'], $this->s['orders']->get('1001'), new \Elcreator\aFinaEfaktura\Invoice\InvoiceContext($this->s['clock']->now(), new DateTimeImmutable('2027-01-05T10:00:00Z')))->payload;

        return [$outcome->code, $this->s['orderRefs']->metadata($this->s['connection'], $this->s['orders']->get('1001'))['delivery_country_assumed'] ?? null];
    };

    if (!$lost) {
        expect($issue([], ['shipping' => []]))->toBe(['ISSUER_MAY_BE_REQUIRED', null])->and(($this->invoices)())->toBe([]);
        $off = $this->payload;
    }

    expect($issue(['buyers' => ['assume_delivery_slovakia' => true]], ['shipping' => []]))->toBe(['AWAITING_SENT', 'SK'])
        ->and(($this->invoices)())->toHaveCount(1)->and($this->payload)->toBe($off ?? $this->payload);
})->with(['answered' => false, 'its answer was lost' => true]);

it('issues again under a new key and today\'s date when the create failed before reaching efaktura.sk', function () {
    efakturaFreeze($this->fake, '2027-01-05T22:20:00Z'); // 23:20 in Bratislava
    ($this->setUp)();
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::error(422, 'VALIDATION_ERROR', 'Neplatné údaje.'), 'POST', 'invoices');

    $refused = ($this->deliver)();
    efakturaTravel($this->fake, 50 * 60); // 00:10 the next day
    $issued = ($this->deliver)();
    $invoice = ($this->invoices)()[0];
    $intent = DB::table('efaktura_create_intents')->first();

    expect($refused->kind)->toBe(DeliveryOutcome::PERMANENT)
        ->and($issued->code)->toBe('AWAITING_SENT')
        ->and($invoice['issue_date'])->toBe('2027-01-06')
        ->and([(int) $intent->attempt, $intent->status, $intent->issue_date])->toBe([2, 'created', '2027-01-06'])
        ->and(count(array_unique(array_map(fn ($c) => $c->idempotencyKey, $this->fake->calls('POST', 'invoices')))))->toBe(2);
});

it('adopts the invoice of a lost create when the order content changed under the same number, and raises ORDER_CHANGED_AFTER_ISSUE', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');

    ($this->deliver)();
    efakturaTravel($this->fake, 600);
    ($this->order)(['lines' => [efakturaLine(['unit' => 20000])], 'total' => 24600]);
    $changed = ($this->deliver)(['amount' => 24600]);
    $review = DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->first();
    $invoice = ($this->invoices)()[0];

    expect($this->fake->calls('POST', 'invoices'))->toHaveCount(1)
        ->and(($this->invoices)())->toHaveCount(1)
        ->and($this->s['orderRefs']->invoice($this->s['connection'], efakturaOrder())?->id)->toBe($invoice['id'])
        ->and($review)->not->toBeNull()
        ->and(json_decode($review->details, true))->toMatchArray(['order_id' => '1001', 'invoice_id' => $invoice['id']])
        ->and(json_decode($review->details, true)['fields'])->toContain('payload')
        ->and(json_decode($review->details, true)['fields'])->not->toContain('order_number')
        ->and(DB::table('efaktura_create_intents')->value('status'))->toBe('created')
        ->and($changed->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($changed->code)->toBe('ORDER_CHANGED_AFTER_ISSUE');
});

it('holds the send and the payment of an invoice adopted for a changed order until its review is closed', function (string $close) {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    efakturaTravel($this->fake, 600);
    ($this->order)(['lines' => [efakturaLine(['unit' => 20000])], 'total' => 24600]);

    $held = ($this->deliver)(['amount' => 24600]);
    $again = ($this->deliver)(['amount' => 24600]);
    $invoice = ($this->invoices)()[0];
    $review = DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->first();
    $document = ($this->document)($this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()));
    $unsent = $this->fake->invoice($invoice['id'])['peppol_status'];
    $this->s['reviews']->{$close}((int) $review->id, 'operator-1', 'The invoice stands as issued.');
    $sending = ($this->deliver)(['amount' => 24600]);
    efakturaRunOriginalJob($this->s);
    $paid = ($this->deliver)(['amount' => 24600]);
    $after = $this->fake->invoice($invoice['id']);

    expect([$held->kind, $held->code, $again->code])->toBe([DeliveryOutcome::PARKED, 'ORDER_CHANGED_AFTER_ISSUE', 'ORDER_CHANGED_AFTER_ISSUE'])
        ->and(array_map(fn ($w) => $w->toArray(), $held->wakeOn))->toContain(\Elcreator\aFinaEfaktura\Review\ReviewQueue::wakeSubject((int) $review->id)->toArray())
        ->and($document->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::ISSUED)
        ->and($unsent)->toBe('not_sent')
        ->and($invoice['payments'])->toBe([])
        ->and($sending->code)->toBe('AWAITING_SENT')
        ->and($paid->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($after['peppol_status'])->toBe('SENT')
        ->and($after['payments'])->toHaveCount(1)
        ->and($this->fake->calls('POST', 'invoices'))->toHaveCount(1);
})->with(['resolve', 'dismiss']);

it('keeps the hold of an adopted invoice when its review cannot be stored after the adoption counted as done', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    efakturaTravel($this->fake, 600);
    ($this->order)(['lines' => [efakturaLine(['unit' => 20000])], 'total' => 24600]);

    // The review store fails right after the recovery has recorded the adoption.
    \Illuminate\Support\Facades\Schema::rename('efaktura_reviews', 'efaktura_reviews_off');
    $crashed = ($this->deliver)(['amount' => 24600]);
    \Illuminate\Support\Facades\Schema::rename('efaktura_reviews_off', 'efaktura_reviews');
    $intent = DB::table('efaktura_create_intents')->first();
    $operation = DB::table('afina_operations')->where('idempotency_key', $intent->operation_key)->value('state');
    $held = ($this->deliver)(['amount' => 24600]);
    $invoice = ($this->invoices)()[0];

    expect($crashed->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($intent->status)->toBe('created')
        ->and($operation)->toBe('succeeded')
        ->and([$held->kind, $held->code])->toBe([DeliveryOutcome::PARKED, 'ORDER_CHANGED_AFTER_ISSUE'])
        ->and(DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->value('status'))->toBe('open')
        ->and($this->fake->invoice($invoice['id'])['peppol_status'])->toBe('not_sent')
        ->and($this->fake->calls('POST', 'invoices'))->toHaveCount(1);
});

it('finds the invoice of a lost create by the stored order number after the trust window, though the order number changed', function () {
    ($this->setUp)(['operations' => ['idempotency_trust_hours' => 1]]);
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');

    ($this->deliver)();
    $stored = DB::table('efaktura_create_intents')->value('order_number');
    efakturaTravel($this->fake, 2 * 3600);
    ($this->order)(['reference' => 'DEMO-1001-B']);
    ($this->deliver)();
    $review = DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->first();
    $invoices = ($this->invoices)();

    expect($stored)->toBe('DEMO-1001')
        ->and($this->fake->calls('POST', 'invoices'))->toHaveCount(1)
        ->and($invoices)->toHaveCount(1)
        ->and($invoices[0]['order_number'])->toBe('DEMO-1001')
        ->and($this->s['orderRefs']->invoice($this->s['connection'], efakturaOrder())?->id)->toBe($invoices[0]['id'])
        ->and(json_decode($review->details, true)['fields'])->toContain('order_number');
});

it('creates the changed order anew once its uncertain attempt is proven absent, under the next key', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::serverError(), 'POST', 'invoices');

    ($this->deliver)();
    efakturaTravel($this->fake, 600);
    ($this->order)(['lines' => [efakturaLine(['unit' => 20000])], 'total' => 24600]);
    $proven = ($this->deliver)(['amount' => 24600]);
    $posts = count($this->fake->calls('POST', 'invoices'));
    ($this->deliver)(['amount' => 24600]);
    $keys = array_map(fn ($c) => $c->idempotencyKey, $this->fake->calls('POST', 'invoices'));
    $invoices = ($this->invoices)();

    // Proven absent, the new create waits for the next run, which checks the order first.
    expect([$proven->kind, $posts])->toBe([DeliveryOutcome::RETRY, 1])
        ->and($keys)->toHaveCount(2)
        ->and($keys[1])->not->toBe($keys[0])
        ->and((int) DB::table('efaktura_create_intents')->value('attempt'))->toBe(2)
        ->and($invoices)->toHaveCount(1)
        ->and($invoices[0]['total'])->toEqual(246.0)
        ->and(DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->count())->toBe(0);
});

it('sends a create that timed out before reaching efaktura.sk again at once, dated today, under a new key', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeout(), 'POST', 'invoices');

    $first = ($this->deliver)();
    $second = ($this->deliver)();
    $keys = array_map(fn ($c) => $c->idempotencyKey, $this->fake->calls('POST', 'invoices'));

    expect($first->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($second->code)->toBe('AWAITING_SENT')
        ->and($keys)->toHaveCount(2)
        ->and($keys[0])->not->toBe($keys[1]);
});

it('after the idempotency trust hours adopts the one invoice of the order, or raises IN_DOUBT_AMBIGUOUS for two', function (int $existing) {
    ($this->setUp)(['operations' => ['idempotency_trust_hours' => 1]]);
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();

    if ($existing === 2) {
        $this->fake->seedInvoices(1, FakeEfaktura::ORG, ['order_number' => 'DEMO-1001', 'created_at' => $this->fake->now()->format('Y-m-d\TH:i:s\Z')]);
    }

    efakturaTravel($this->fake, 2 * 3600);
    $outcome = ($this->deliver)();

    if ($existing === 1) {
        expect($outcome->code)->toBe('AWAITING_SENT')
            ->and(($this->invoices)())->toHaveCount(1)
            ->and($this->fake->calls('POST', 'invoices'))->toHaveCount(1);
    } else {
        expect(($outcome->kind === DeliveryOutcome::PARKED ? $outcome->code : null))->toBe('IN_DOUBT_AMBIGUOUS')
            ->and(json_decode((string) DB::table('efaktura_reviews')->where('code', 'IN_DOUBT_AMBIGUOUS')->value('details'), true)['invoice_ids'])->toHaveCount(2)
            ->and($this->fake->calls('POST', 'invoices'))->toHaveCount(1);
    }
})->with([1, 2]);

it('after the trust hours sends under a new key when efaktura.sk lists no invoice of the order', function () {
    ($this->setUp)(['operations' => ['idempotency_trust_hours' => 1]]);
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::serverError(), 'POST', 'invoices');
    ($this->deliver)();

    efakturaTravel($this->fake, 2 * 3600);
    $proven = ($this->deliver)();
    $outcome = ($this->deliver)();
    $keys = array_map(fn ($c) => $c->idempotencyKey, $this->fake->calls('POST', 'invoices'));

    expect($proven->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($outcome->code)->toBe('AWAITING_SENT')
        ->and(($this->invoices)())->toHaveCount(1)
        ->and($keys)->toHaveCount(2)
        ->and($keys[0])->not->toBe($keys[1])
        ->and((int) DB::table('efaktura_create_intents')->value('attempt'))->toBe(2);
});

// ---- The send (spec §15) ------------------------------------------------------------------------------------

it('waits until after midnight when the order comes after the send cut-off, without issuing', function () {
    efakturaFreeze($this->fake, '2026-12-08T22:40:00Z'); // 23:40 in Bratislava
    ($this->setUp)();
    ($this->order)();

    $outcome = ($this->deliver)();

    expect($outcome->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($outcome->waits)->toBeTrue()
        ->and($outcome->retryAfterSeconds)->toBe(25 * 60)
        ->and(($this->invoices)())->toBe([]);
});

it('holds a new attempt after a proven unsent create back until 00:05 when the cut-off has passed', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::rateLimited(), 'POST', 'invoices');
    ($this->deliver)();
    $failed = DB::table('efaktura_create_intents')->first();

    efakturaTravel($this->fake, 12 * 3600 + 40 * 60); // 23:40 in Bratislava
    $outcome = ($this->deliver)();
    $held = DB::table('efaktura_create_intents')->first();
    $posts = count($this->fake->calls('POST', 'invoices'));
    efakturaTravel($this->fake, 25 * 60);
    $issued = ($this->deliver)();

    expect([$failed->status, $failed->attempt])->toBe(['failed', 1])
        ->and($outcome->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($outcome->waits)->toBeTrue()
        ->and($outcome->retryAfterSeconds)->toBe(25 * 60)
        ->and([$held->status, $held->attempt])->toBe(['failed', 1])
        ->and($posts)->toBe(1)
        ->and($issued->code)->toBe('AWAITING_SENT')
        ->and(($this->invoices)())->toHaveCount(1)
        ->and((int) DB::table('efaktura_create_intents')->value('attempt'))->toBe(2);
});

it('holds the new key back after the cut-off once recovery proved the old attempt unsent', function () {
    ($this->setUp)(['operations' => ['idempotency_trust_hours' => 1]]);
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::serverError(), 'POST', 'invoices');
    ($this->deliver)();

    efakturaTravel($this->fake, 12 * 3600 + 40 * 60); // 23:40 in Bratislava
    $proven = ($this->deliver)();
    $outcome = ($this->deliver)();
    $held = DB::table('efaktura_create_intents')->first();

    expect([$proven->kind, $proven->waits])->toBe([DeliveryOutcome::RETRY, false])
        ->and($outcome->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($outcome->waits)->toBeTrue()
        ->and($outcome->retryAfterSeconds)->toBe(25 * 60)
        ->and([$held->status, $held->attempt])->toBe(['failed', 1])
        ->and($this->fake->calls('POST', 'invoices'))->toHaveCount(1)
        ->and(($this->invoices)())->toBe([]);
});

it('raises PEPPOL_PREFLIGHT_FAILED with the repair codes and sends nothing while the preflight fails', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeout(), 'POST', 'peppol/send/*');
    ($this->deliver)();
    $invoice = ($this->invoices)()[0];
    $this->fake->preflightRepair($invoice['id'], ['MISSING_BUYER_ADDRESS']);
    efakturaTravel($this->fake, 600);

    $outcome = ($this->deliver)();

    expect(($outcome->kind === DeliveryOutcome::PARKED ? $outcome->code : null))->toBe('PEPPOL_PREFLIGHT_FAILED')
        ->and(json_decode((string) DB::table('efaktura_reviews')->where('code', 'PEPPOL_PREFLIGHT_FAILED')->value('details'), true)['codes'])->toBe(['MISSING_BUYER_ADDRESS'])
        ->and($this->fake->invoice($invoice['id'])['peppol_status'])->toBe('not_sent');
});

it('raises PEPPOL_NO_CREDIT when the organisation has no Peppol credits, and the invoice stays unsent', function () {
    $this->fake->credits(FakeEfaktura::ORG, 0);
    ($this->order)();

    $outcome = ($this->deliver)();
    $invoice = ($this->invoices)()[0];

    expect(DB::table('efaktura_reviews')->pluck('code')->all())->toContain('PEPPOL_NO_CREDIT')
        ->and($outcome->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($invoice['peppol_status'])->toBe('not_sent');
});

it('refuses to send an invoice issued on an earlier day from 2027 on and raises SEND_DAY_MISSED', function () {
    efakturaFreeze($this->fake, '2027-01-05T21:00:00Z'); // 22:00 in Bratislava
    ($this->setUp)();
    $this->fake->credits(FakeEfaktura::ORG, 0);
    ($this->order)();
    ($this->deliver)();
    $this->fake->credits(FakeEfaktura::ORG, null);
    efakturaTravel($this->fake, 3 * 3600); // 01:00 the next day

    $outcome = ($this->deliver)();

    expect(($outcome->kind === DeliveryOutcome::PARKED ? $outcome->code : null))->toBe('SEND_DAY_MISSED')
        ->and(($this->invoices)()[0]['peppol_status'])->toBe('not_sent')
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1);
});

it('holds the invoice of a buyer the recipient lookup does not find: PEPPOL_NO_RECIPIENT parked, a deadline row, nothing issued', function () {
    $this->fake->unregisterParticipant('9915:2099000001', '0245:2099000001');
    ($this->order)();

    $outcome = ($this->deliver)();

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($outcome->code)->toBe('PEPPOL_NO_RECIPIENT')
        ->and(($this->invoices)())->toBe([])
        ->and(DB::table('efaktura_deadlines')->get(['kind', 'status'])->map(fn ($r) => [$r->kind, $r->status])->all())->toBe([['issue_by', 'open']])
        ->and(DB::table('efaktura_reviews')->value('details'))->toContain('9915:2099000001');
});

it('keeps the first try of a lookup across deliveries, so the retry window does not restart', function () {
    $this->fake->recipientLookupUnavailable();
    ($this->order)();

    $first = ($this->deliver)();
    $at = DB::table('efaktura_first_tries')->value('first_tried_at');
    efakturaTravel($this->fake, 600);
    ($this->deliver)();

    expect($first->kind)->toBe(DeliveryOutcome::RETRY)
        ->and(DB::table('efaktura_first_tries')->count())->toBe(1)
        ->and(DB::table('efaktura_first_tries')->value('first_tried_at'))->toBe($at)
        ->and(($this->invoices)())->toBe([]);
});

it('marks the K44 delivery failed and raises PEPPOL_NO_RECIPIENT when efaktura.sk refuses the send for an unregistered receiver', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::error(422, 'RECEIVER_NOT_REGISTERED', 'Príjemca nie je registrovaný v sieti Peppol.'), 'POST', 'peppol/send/*');

    $outcome = ($this->deliver)();
    $document = ($this->document)($this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()));

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($outcome->code)->toBe('PEPPOL_NO_RECIPIENT')
        ->and($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::FAILED)
        ->and(DB::table('efaktura_reviews')->pluck('code')->all())->toBe(['PEPPOL_NO_RECIPIENT']);
});

it('records the later discovery check and parks the payment when efaktura.sk reports the receiver unregistered after queuing', function () {
    $this->fake->switch('receiver_not_registered_on', 'status');
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeout(), 'POST', 'peppol/send/*');
    ($this->deliver)();
    $this->fake->unregisterParticipant('9915:2099000001', '0245:2099000001');
    efakturaTravel($this->fake, 60);
    ($this->deliver)();
    efakturaTravel($this->fake, 60);

    $job = efakturaRunOriginalJob($this->s);
    $after = ($this->deliver)();
    $document = ($this->document)($this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()));

    expect($job->kind)->toBe('permanent')
        ->and($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::FAILED)
        ->and($document->checks['discovery']->outcome)->toBe('not_registered')
        ->and($after->code)->toBe('PEPPOL_NO_RECIPIENT')
        ->and(DB::table(PaymentIntents::TABLE)->count())->toBe(0);
});

it('refuses the send permanently when the organisation\'s Peppol account is not active', function () {
    ($this->order)();
    $this->fake->peppolStatus(FakeEfaktura::ORG, 'pending');

    $outcome = ($this->deliver)();

    expect($outcome->kind)->toBe(DeliveryOutcome::PERMANENT)
        ->and($outcome->code)->toBe('peppol_inactive');
});

// ---- The original job (spec §12) ----------------------------------------------------------------------------

it('retries while the send is queued, and raises PEPPOL_SEND_FAILED when efaktura.sk reports ERROR', function () {
    $this->fake->switch('peppol_settle_seconds', 300);
    ($this->order)();
    ($this->deliver)();
    $invoice = ($this->invoices)()[0];

    $queued = efakturaRunOriginalJob($this->s);
    $this->fake->peppolError($invoice['id'], 'AS4 delivery failed.');
    efakturaTravel($this->fake, 600);
    $failed = efakturaRunOriginalJob($this->s, 2);
    $after = ($this->deliver)();

    expect($queued->kind)->toBe('retry')
        ->and($failed->kind)->toBe('permanent')
        ->and(($this->document)($this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()))->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::FAILED)
        ->and(DB::table('efaktura_reviews')->pluck('code')->all())->toContain('PEPPOL_SEND_FAILED')
        ->and($after->code)->toBe('PEPPOL_SEND_FAILED')
        ->and(DB::table(PaymentIntents::TABLE)->count())->toBe(0);
});

it('gives up waiting for SENT after original.max_wait_hours, raises ORIGINAL_MISSING and still posts no payment', function () {
    $this->fake->switch('peppol_settle_seconds', 999999);
    ($this->order)();
    ($this->deliver)();

    efakturaTravel($this->fake, 25 * 3600);
    $given = efakturaRunOriginalJob($this->s, 5);
    $after = ($this->deliver)();

    expect($given->kind)->toBe('permanent')
        ->and(DB::table('efaktura_reviews')->pluck('code')->all())->toContain('ORIGINAL_MISSING')
        ->and($after->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(DB::table(PaymentIntents::TABLE)->count())->toBe(0);
});

it('posts the payment after SENT even when only the preview UBL is served, once the job gives up on the archive', function () {
    ($this->order)();
    ($this->deliver)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::previewUbl(), 'GET', '**', 10);

    $preview = efakturaRunOriginalJob($this->s);
    $waiting = ($this->deliver)();
    efakturaTravel($this->fake, 25 * 3600);
    $given = efakturaRunOriginalJob($this->s, 5);
    $paid = ($this->deliver)();

    expect($preview->kind)->toBe('retry')
        ->and($waiting->code)->toBe('AWAITING_ORIGINAL')
        ->and($given->kind)->toBe('permanent')
        ->and($paid->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($paid->receipt)->toHaveKey('payment_id');
});

// ---- Payments (spec §16) ------------------------------------------------------------------------------------

it('issues nothing for a deposit and waits for the full payment', function () {
    ($this->order)();

    $outcome = ($this->deliver)(['amount' => 5000]);

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($outcome->code)->toBe('AWAITING_FULL_PAYMENT')
        ->and(($this->invoices)())->toBe([]);
});

it('counts only its own allocation of a payment split across orders, so half a payment does not cover the order', function (?int $finance) {
    ($this->order)();
    ($this->order)(['localId' => '1002', 'reference' => 'DEMO-1002', 'lines' => [efakturaLine(['unit' => 5000])], 'total' => 6150]);
    // A Finance payment belongs to one order (aFina 0.1.7): the order's record of this payment holds only its share.
    $payment = '0192a4f0-7c1e-7d3a-9b1e-00000000c001';
    $this->s['financeHolder']['finance'] = $finance !== null ? [efakturaFinancePayment($finance, $payment)] : [];

    $outcome = ($this->deliver)(['entityId' => $payment, 'amount' => 12300, 'allocations' => [[EFAKTURA_TEST_SOURCE, '1001', 6150], [EFAKTURA_TEST_SOURCE, '1002', 6150]]]);

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($outcome->code)->toBe('AWAITING_FULL_PAYMENT')
        ->and(array_map(fn ($w) => $w->toArray(), $outcome->wakeOn))->toContain(['source' => EFAKTURA_TEST_SOURCE, 'entity_type' => 'order', 'entity_id' => '1001'])
        ->and(array_column(($this->invoices)(), 'order_number'))->toBe(['DEMO-1002']);
})->with([
    'without Finance' => null,
    'with the share in Finance' => 6150,
]);

it('issues when two captures of one Finance payment cover the order together', function () {
    ($this->order)();
    $payment = '0192a4f0-7c1e-7d3a-9b1e-00000000c002';
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(6150, $payment)];

    $first = ($this->deliver)(['entityId' => $payment, 'amount' => 6150, 'factId' => 'fact-capture-1', 'eventId' => '0192a4f0-0000-7000-8000-0000000000c1']);
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(12300, $payment)];
    $second = ($this->deliver)(['entityId' => $payment, 'amount' => 6150, 'factId' => 'fact-capture-2', 'eventId' => '0192a4f0-0000-7000-8000-0000000000c2']);

    expect([$first->kind, $first->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT'])
        ->and($second->code)->toBe('AWAITING_SENT')
        ->and(($this->invoices)())->toHaveCount(1);
});

it('counts an external capture that is also a Finance record once, never on top of it', function (string $paymentId) {
    ($this->order)();
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(6150, '0192a4f0-7c1e-7d3a-9b1e-00000000e001')];

    $outcome = ($this->deliver)(['source' => 'shop', 'amount' => 6150, 'providerRef' => $paymentId]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT'])
        ->and(($this->invoices)())->toBe([]);
})->with([
    'matched by the Finance uuid it names' => '0192a4f0-7c1e-7d3a-9b1e-00000000e001',
    'unmatched, same provider' => 'ch_external_1',
]);

it('counts only Finance\'s net for the provider of an unmatched capture, never the capture on top or instead', function (array $finance, int $amount) {
    // The order total is the capture's when the capture alone would cover it.
    ($this->order)(['total' => $amount === 10000 ? 10000 : 12300]);
    $this->s['financeHolder']['finance'] = $finance;

    $outcome = ($this->deliver)(['source' => 'shop', 'amount' => $amount, 'providerRef' => 'ch_external_2']);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT'])
        ->and(str_contains($outcome->error, 'cover ' . ($finance[0]->capturedMinor - $finance[0]->refundedMinor) . ' of'))->toBeTrue()
        ->and(($this->invoices)())->toBe([]);
})->with([
    'a larger unmatched capture: 61.50 counts, not 80.00' => [[efakturaFinancePayment(6150, '0192a4f0-7c1e-7d3a-9b1e-00000000e002')], 8000],
    'a payment refunded in full plus an unmatched capture of the same sum' => [[efakturaFinancePayment(10000, '0192a4f0-7c1e-7d3a-9b1e-00000000e005', refunded: 10000)], 10000],
]);

it('adds an external capture of a provider Finance holds nothing from to the Finance records', function () {
    ($this->order)();
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(6150, '0192a4f0-7c1e-7d3a-9b1e-00000000e003')];

    $outcome = ($this->deliver)(['source' => 'shop', 'amount' => 6150, 'provider' => 'bank_transfer', 'providerRef' => 'bt_external_3']);

    expect($outcome->code)->toBe('AWAITING_SENT')
        ->and(($this->invoices)())->toHaveCount(1);
});

it('counts an external capture in full when Finance holds no record of the order', function () {
    ($this->order)();
    $this->s['financeHolder']['finance'] = [];

    $outcome = ($this->deliver)(['source' => 'shop', 'amount' => 12300, 'providerRef' => 'ch_external_4']);

    expect($outcome->code)->toBe('AWAITING_SENT')
        ->and(($this->invoices)())->toHaveCount(1);
});

it('counts no Finance record of another order type with the same local id: parks, nothing issued', function () {
    ($this->order)();
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(12300, '0192a4f0-7c1e-7d3a-9b1e-00000000f101', type: 'subscription')];

    $outcome = ($this->deliver)(['amount' => 6150, 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-00000000f102']);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT'])
        ->and(($this->invoices)())->toBe([]);
});

it('ignores a Finance record of another order', function () {
    ($this->order)();
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(12300, '0192a4f0-7c1e-7d3a-9b1e-00000000c003', orderId: '1002')];

    $outcome = ($this->deliver)(['amount' => 6150]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT'])
        ->and(($this->invoices)())->toBe([]);
});

it('adopts a lost create whatever the changed order became, records it in K44 and holds it without a send', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    efakturaTravel($this->fake, 600);
    // No longer issuable now: the total is raised past the capture, and the buyer left Peppol.
    ($this->order)(['lines' => [efakturaLine(['unit' => 20000])], 'total' => 24600]);
    $this->fake->unregisterParticipant('9915:2099000001', '0245:2099000001');

    $held = ($this->deliver)();
    $invoice = ($this->invoices)()[0];
    $document = ($this->document)($this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()));

    expect([$held->kind, $held->code])->toBe([DeliveryOutcome::PARKED, 'ORDER_CHANGED_AFTER_ISSUE'])
        ->and($this->s['orderRefs']->invoice($this->s['connection'], efakturaOrder())?->id)->toBe($invoice['id'])
        ->and($document->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::ISSUED)
        ->and($this->s['orderRefs']->peppolExpected($this->s['connection'], efakturaOrder()))->toBeTrue()
        ->and($this->fake->invoice($invoice['id'])['peppol_status'])->toBe('not_sent')
        ->and($this->fake->calls('POST', 'invoices'))->toHaveCount(1)
        ->and(DB::table('efaktura_reviews')->pluck('code')->all())->not->toContain('PEPPOL_NO_RECIPIENT');
});

it('posts what is left after a refund: the net of the Finance payment', function () {
    ($this->order)();
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(12300, '0192a4f0-7c1e-7d3a-9b1e-00000000bbbb')];

    ($this->deliver)(['entityId' => '0192a4f0-7c1e-7d3a-9b1e-00000000bbbb']);
    efakturaRunOriginalJob($this->s);
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(12300, '0192a4f0-7c1e-7d3a-9b1e-00000000bbbb', refunded: 2300)];
    $paid = ($this->deliver)(['entityId' => '0192a4f0-7c1e-7d3a-9b1e-00000000bbbb']);
    $invoice = $this->fake->invoice(($this->invoices)()[0]['id']);

    expect($paid->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($invoice['payments'][0]['amount_minor'])->toBe(10000)
        ->and($invoice['status'])->toBe('partially_paid');
});

it('adopts the payment a lost answer recorded, without posting it twice', function () {
    ($this->order)();
    ($this->deliver)();
    efakturaRunOriginalJob($this->s);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices/*/payments');

    $lost = ($this->deliver)();
    efakturaTravel($this->fake, 600);
    $adopted = ($this->deliver)();
    $invoice = $this->fake->invoice(($this->invoices)()[0]['id']);

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($adopted->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($adopted->receipt['payment_adopted'] ?? false)->toBeTrue()
        ->and($invoice['payments'])->toHaveCount(1);
});

it('raises IN_DOUBT_AMBIGUOUS for a payment in doubt when efaktura.sk does not list the payments of an invoice', function () {
    $this->fake->switch('invoice_payments_listed', false);
    ($this->order)();
    ($this->deliver)();
    efakturaRunOriginalJob($this->s);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices/*/payments');

    ($this->deliver)();
    efakturaTravel($this->fake, 600);
    $outcome = ($this->deliver)();

    expect(($outcome->kind === DeliveryOutcome::PARKED ? $outcome->code : null))->toBe('IN_DOUBT_AMBIGUOUS')
        ->and($this->fake->invoice(($this->invoices)()[0]['id'])['payments'])->toHaveCount(1);
});

it('adopts the only matching payment on ALREADY_PAID, and raises ALREADY_PAID when none matches', function () {
    ($this->order)();
    ($this->deliver)();
    efakturaRunOriginalJob($this->s);
    $id = ($this->invoices)()[0]['id'];
    $this->fake->handle('POST', 'https://' . FakeEfaktura::HOST . FakeEfaktura::PREFIX . "/invoices/{$id}/payments", efakturaFakeHeaders(),
        (string) json_encode(['amount' => '123.00', 'payment_date' => '2026-12-08']));

    $outcome = ($this->deliver)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['payment_adopted'] ?? false)->toBeTrue()
        ->and($this->fake->invoice($id)['payments'])->toHaveCount(1);
});

// ---- Delivery rules ------------------------------------------------------------------------------------------

it('skips its own events and captures efaktura.sk is the provider of', function () {
    ($this->order)();

    $own = ($this->deliver)(['source' => 'afinaefaktura']);
    $inbound = ($this->deliver)(['provider' => 'efaktura']);

    expect($own->receipt)->toMatchArray(['skipped' => 'own_event'])
        ->and($inbound->receipt)->toMatchArray(['skipped' => 'efaktura_capture'])
        ->and(($this->invoices)())->toBe([]);
});

it('issues nothing for a private buyer under invoice.scope = peppol_only', function () {
    ($this->order)(['customer' => efakturaPerson()]);

    $outcome = ($this->deliver)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toMatchArray(['skipped' => 'not_peppol'])
        ->and(($this->invoices)())->toBe([]);
});

it('issues a private buyer\'s invoice without Peppol under invoice.scope = all, keeps its PDF and posts the payment at once', function () {
    ($this->setUp)(['invoice' => ['scope' => 'all']]);
    ($this->order)(['customer' => efakturaPerson()]);

    $outcome = ($this->deliver)();
    $document = ($this->document)($outcome->receipt['document_id'] ?? '');

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toMatchArray(['peppol' => 'not_expected'])
        ->and($outcome->receipt)->toHaveKey('payment_id')
        ->and($document->format)->toBe('pdf')
        ->and($document->original()->mime)->toBe('application/pdf')
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toBe([]);
});

it('raises ALREADY_PAID when efaktura.sk refuses the payment and no payment of the invoice matches', function () {
    ($this->order)();
    ($this->deliver)();
    efakturaRunOriginalJob($this->s);
    $id = ($this->invoices)()[0]['id'];
    $this->fake->handle('POST', 'https://' . FakeEfaktura::HOST . FakeEfaktura::PREFIX . "/invoices/{$id}/payments", efakturaFakeHeaders(),
        (string) json_encode(['amount' => '123.00', 'payment_date' => '2026-12-01']));

    $outcome = ($this->deliver)();

    expect(($outcome->kind === DeliveryOutcome::PARKED ? $outcome->code : null))->toBe('ALREADY_PAID')
        ->and($this->fake->invoice($id)['payments'])->toHaveCount(1)
        ->and(DB::table(PaymentIntents::TABLE)->value('status'))->not->toBe('posted');
});

it('sends the payment as a decimal string dated in Bratislava, under the operation key as its Idempotency-Key', function () {
    ($this->order)();
    ($this->deliver)(['capturedAt' => '2026-12-07T23:30:00.000Z']);
    efakturaRunOriginalJob($this->s);

    ($this->deliver)(['capturedAt' => '2026-12-07T23:30:00.000Z']);
    $call = $this->fake->calls('POST', 'invoices/*/payments')[0];

    // 23:30 UTC on the 7th is the 8th in Bratislava.
    expect($call->body)->toBe(['amount' => '123.00', 'payment_date' => '2026-12-08'])
        ->and(DB::table(PaymentIntents::TABLE)->value('operation_key'))->toContain('/invoice.payment/')
        ->and($call->idempotencyKey)->toBe(substr(hash('sha256', DB::table(PaymentIntents::TABLE)->value('operation_key') . '/amount-12300'), 0, 8));
});

it('issues the ready order of a payment of several orders and parks the event on the one that waits', function () {
    ($this->order)(['localId' => '1001']);
    ($this->order)(['localId' => '1002', 'total' => 24600, 'lines' => [efakturaLine(['quantity' => '2'])], 'reference' => 'DEMO-1002']);
    $event = ['amount' => 24600, 'factId' => 'fact-two', 'allocations' => [[EFAKTURA_TEST_SOURCE, '1002', 12300], [EFAKTURA_TEST_SOURCE, '1001', 12300]]];

    $first = ($this->deliver)($event);
    $writes = count($this->fake->calls('POST', 'invoices'));
    $again = ($this->deliver)($event);

    expect($first->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($first->code)->toBe('AWAITING_FULL_PAYMENT')
        ->and(($this->invoices)())->toHaveCount(1)
        ->and(($this->invoices)()[0]['order_number'])->toBe('DEMO-1001')
        ->and($again->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(count($this->fake->calls('POST', 'invoices')))->toBe($writes);
});

it('refuses a view whose minimisation policy stripped allocations, and acknowledges an explicit empty list', function () {
    ($this->order)();
    $event = efakturaCaptured();
    $bare = new \Elcreator\aFina\Events\IntegrationEvent($event->event_id, $event->event_type, 1, $event->source, $event->source_entity_type, $event->source_entity_id, null,
        $event->occurred_at, $event->recorded_at, $event->correlation_id, null, array_diff_key($event->payload, ['allocations' => 1]));

    $stripped = $this->s['delivery']->payment($this->s['connection']->id(), $bare);
    $empty = $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured(['allocations' => []]));

    expect([$stripped->kind, $stripped->code])->toBe([DeliveryOutcome::PERMANENT, 'minimisation_policy_missing'])
        ->and($empty->receipt)->toBe(['skipped' => 'no_order'])
        ->and(($this->invoices)())->toBe([]);
});

it('refuses deleted, cancelled, missing and other-environment orders permanently, with a remedy', function (array $order, array $package, string $code) {
    ($this->setUp)($package);

    if ($order !== []) {
        ($this->order)($order);
    }

    $outcome = ($this->deliver)();

    expect($outcome->kind)->toBe(DeliveryOutcome::PERMANENT)
        ->and($outcome->code)->toBe(strtolower($code))
        ->and($outcome->remedy)->toBe('aFinaEfaktura::global.remedy_' . strtolower($code))
        ->and(($this->invoices)())->toBe([]);
})->with([
    'deleted' => [['deleted' => true], [], 'ORDER_DELETED'],
    'cancelled' => [['status' => 5], ['orders' => ['cancelled_statuses' => ['5']]], 'ORDER_CANCELLED'],
    'missing' => [[], [], 'ORDER_NOT_FOUND'],
    'live order' => [['environment' => 'live'], [], 'ORDER_ENVIRONMENT_MISMATCH'],
]);

it('recovers a lost create of an order since cancelled or deleted: adopted, recorded in K44 and held, nothing sent', function (array $change, string $field) {
    ($this->setUp)(['orders' => ['cancelled_statuses' => ['5']]]);
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    efakturaTravel($this->fake, 600);
    ($this->order)($change);

    $held = ($this->deliver)();
    $again = ($this->deliver)();
    $invoice = ($this->invoices)()[0];
    $documentId = $this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder());
    $review = DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->first();

    expect([$held->kind, $held->code, $again->code])->toBe([DeliveryOutcome::PARKED, 'ORDER_CHANGED_AFTER_ISSUE', 'ORDER_CHANGED_AFTER_ISSUE'])
        ->and($this->s['orderRefs']->invoice($this->s['connection'], efakturaOrder())?->id)->toBe($invoice['id'])
        ->and(($this->document)($documentId)->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::ISSUED)
        ->and(json_decode($review->details, true)['fields'])->toBe([$field])
        ->and($this->fake->invoice($invoice['id'])['peppol_status'])->toBe('not_sent')
        ->and($invoice['payments'])->toBe([])
        ->and(($this->invoices)())->toHaveCount(1);
})->with([
    'cancelled' => [['status' => 5], 'cancelled'],
    'deleted' => [['deleted' => true], 'deleted'],
]);

it('records a recovered invoice in K44 with the buyer it was issued to, not the buyer the order names now', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    efakturaTravel($this->fake, 600);
    ($this->order)(['customer' => efakturaCustomer(['company' => 'Other Buyer s.r.o.', 'companyId' => '99000002', 'taxId' => '2099000002', 'vatId' => 'SK2099000002'])]);

    $held = ($this->deliver)();
    $recipient = ($this->document)($this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()))->recipient;
    $invoice = ($this->invoices)()[0];

    expect([$held->kind, $held->code])->toBe([DeliveryOutcome::PARKED, 'ORDER_CHANGED_AFTER_ISSUE'])
        ->and([$recipient->name, $recipient->companyId, $recipient->taxId, $recipient->vatId, $recipient->peppolId])
        ->toBe(['Example Buyer s.r.o.', EFAKTURA_BUYER_ICO, EFAKTURA_BUYER_DIC, EFAKTURA_BUYER_VAT, '2099000001'])
        ->and($this->fake->invoice($invoice['id'])['peppol_status'])->toBe('not_sent')
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(0);
});

it('keeps the buyer on the create attempt only until K44 records the invoice', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    $kept = json_decode((string) DB::table('efaktura_create_intents')->value('recipient'), true);
    efakturaTravel($this->fake, 600);

    ($this->deliver)();
    $recipient = ($this->document)($this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()))->recipient;

    expect($kept['name'] ?? null)->toBe('Example Buyer s.r.o.')
        ->and(DB::table('efaktura_create_intents')->value('recipient'))->toBeNull()
        ->and($recipient->name)->toBe('Example Buyer s.r.o.');
});

it('records nothing in K44 when the buyer an invoice was issued to is not known, and parks for a review', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    efakturaTravel($this->fake, 600);
    DB::table('efaktura_create_intents')->update(['recipient' => null]);

    $held = ($this->deliver)();
    $review = DB::table('efaktura_reviews')->where('code', 'ISSUED_RECIPIENT_UNKNOWN')->first();

    expect([$held->kind, $held->code])->toBe([DeliveryOutcome::PARKED, 'ISSUED_RECIPIENT_UNKNOWN'])
        ->and($review)->not->toBeNull()
        ->and(DB::table('afina_documents')->count())->toBe(0)
        ->and($this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()))->toBeNull()
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(0);
});

it('recovers with efaktura:invoice a manual create in doubt of an order since cancelled or deleted: adopted, recorded, held', function (array $change, string $field) {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'delivery_date' => 'trigger_date'], 'orders' => ['cancelled_statuses' => ['5']]]);
    ($this->order)();
    $run = fn () => efakturaRun(new \Elcreator\aFinaEfaktura\Console\InvoiceCommand(), ['order' => '1001', '--reason' => 'Issued at the counter'], $this->s['reader'], $this->s['router'],
        $this->s['repo'], $this->s['clients'], $this->s['exporter'], $this->s['reviews'], $this->s['clock']);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    [$doubt] = $run();
    efakturaTravel($this->fake, 600);
    ($this->order)($change);

    [$code, $out] = $run();
    $invoice = ($this->invoices)()[0];
    $documentId = $this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder());
    $review = DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->first();

    expect($doubt)->toBe(1)
        ->and($code)->toBe(1)
        ->and($out)->toContain('ORDER_CHANGED_AFTER_ISSUE')
        ->and(DB::table('efaktura_create_intents')->value('status'))->toBe('created')
        ->and(($this->document)($documentId)->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::ISSUED)
        ->and(json_decode($review->details, true)['fields'])->toBe([$field])
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(0)
        ->and(($this->invoices)())->toHaveCount(1)
        ->and($invoice['payments'])->toBe([]);
})->with([
    'cancelled' => [['status' => 5], 'cancelled'],
    'deleted' => [['deleted' => true], 'deleted'],
]);

it('recovers with efaktura:invoice a manual create in doubt of an order the source no longer gives: adopted, held, nothing sent', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'delivery_date' => 'trigger_date']]);
    ($this->order)();
    $run = fn () => efakturaRun(new \Elcreator\aFinaEfaktura\Console\InvoiceCommand(), ['order' => '1001', '--reason' => 'Issued at the counter'], $this->s['reader'], $this->s['router'],
        $this->s['repo'], $this->s['clients'], $this->s['exporter'], $this->s['reviews'], $this->s['clock']);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    [$doubt] = $run();
    efakturaTravel($this->fake, 600);
    unset($this->s['orders']->orders['1001']);

    [$code, $out] = $run();
    $review = DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->first();
    $intent = DB::table('efaktura_create_intents')->first();

    expect([$doubt, $code])->toBe([1, 1])
        ->and($out)->toContain('ORDER_CHANGED_AFTER_ISSUE')
        ->and(json_decode($review->details, true)['fields'])->toBe(['unreadable'])
        ->and([$intent->status, $intent->invoice_id])->toBe(['created', ($this->invoices)()[0]['id']])
        ->and(($this->invoices)())->toHaveCount(1)
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(0);
});

it('refuses efaktura:invoice when the order id has creates in more than one connection or shop', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'delivery_date' => 'trigger_date']]);
    ($this->order)();
    $run = fn () => efakturaRun(new \Elcreator\aFinaEfaktura\Console\InvoiceCommand(), ['order' => '1001', '--reason' => 'Issued at the counter'], $this->s['reader'], $this->s['router'],
        $this->s['repo'], $this->s['clients'], $this->s['exporter'], $this->s['reviews'], $this->s['clock']);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    $run();
    $row = (array) DB::table('efaktura_create_intents')->first();
    unset($row['id']);
    DB::table('efaktura_create_intents')->insert(['commerce_source' => 'other_shop', 'operation_key' => $row['operation_key'] . '-other'] + $row);
    $calls = count($this->fake->calls('POST', 'invoices'));

    [$code, $out] = $run();

    expect($code)->toBe(1)
        ->and($out)->toBe('Order 1001 has 2 invoice creates in doubt or issued in different connections or shops; the command cannot tell which one is meant. Nothing was done.')
        ->and($this->fake->calls('POST', 'invoices'))->toHaveCount($calls);
});

it('holds an invoice efaktura.sk gives no issue date of: no K44 record, no send, until a later read has it', function () {
    // Recovery reads the invoice back instead of replaying the create under a trusted key.
    ($this->setUp)(['operations' => ['idempotency_trust_hours' => 0]]);
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    $id = ($this->invoices)()[0]['id'];
    $this->fake->invoiceDates($id, ['issue_date' => null]);
    efakturaTravel($this->fake, 600);

    $held = ($this->deliver)();
    $review = DB::table('efaktura_reviews')->where('code', 'INVOICE_DATE_UNKNOWN')->first();
    $documents = DB::table('afina_documents')->count();
    $sends = count($this->fake->calls('POST', 'peppol/send/*'));
    $this->fake->invoiceDates($id, ['issue_date' => '2026-12-08']);
    $this->s['reviews']->resolve((int) $review->id, 'operator-1', 'efaktura.sk shows the date now.');
    $later = ($this->deliver)();
    $document = ($this->document)($this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()));

    expect([$held->kind, $held->code])->toBe([DeliveryOutcome::PARKED, 'INVOICE_DATE_UNKNOWN'])
        ->and(json_decode($review->details, true)['fields'])->toBe(['issue_date'])
        ->and([$documents, $sends])->toBe([0, 0])
        ->and($later->code)->toBe('AWAITING_SENT')
        ->and($document->dates->issue)->toBe('2026-12-08')
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1);
});

it('refuses to record or send an invoice without its legal dates even when handed one directly', function () {
    ($this->order)();
    $undated = new \Elcreator\aFinaEfaktura\Invoice\IssuedInvoice('inv-undated', '0001', 'FA', 'issued', 'invoice', 'EUR', 12300, 10000, 2300, null, null, null, null, 'DEMO-1001', null);
    $recipient = new \Elcreator\aFina\Documents\DocumentRecipient('Example Buyer s.r.o.');

    $record = efakturaCatch(fn () => $this->s['recorder']->record($this->s['connection'], efakturaOrder(), $undated, false, $recipient));
    $send = efakturaCatch(fn () => $this->s['sender']->send($this->s['connection'], efakturaOrder(), $undated, 'doc-1'));

    expect([$record->errorCode, $record->details['fields']])->toBe(['INVOICE_DATE_UNKNOWN', ['issue_date', 'delivery_date']])
        ->and($send->errorCode)->toBe('INVOICE_DATE_UNKNOWN')
        ->and(DB::table('afina_documents')->count())->toBe(0)
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(0);
});

it('parks a payment on a failed Peppol preflight and sends once and posts the payment after the review is resolved', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::rateLimited(), 'POST', 'invoices/*/preflight');
    $first = ($this->deliver)();
    $id = ($this->invoices)()[0]['id'];
    $this->fake->preflightRepair($id, ['BUYER_ADDRESS_MISSING']);

    $held = ($this->deliver)();
    $review = DB::table('efaktura_reviews')->where('code', 'PEPPOL_PREFLIGHT_FAILED')->first();
    $this->fake->preflightRepair($id, []);
    $this->s['reviews']->resolve((int) $review->id, 'operator-1', 'The buyer address is fixed in efaktura.sk.');
    $woken = ($this->deliver)();
    efakturaRunOriginalJob($this->s);
    $paid = ($this->deliver)();
    $invoice = $this->fake->invoice($id);

    expect($first->kind)->toBe(DeliveryOutcome::RETRY)
        ->and([$held->kind, $held->code])->toBe([DeliveryOutcome::PARKED, 'PEPPOL_PREFLIGHT_FAILED'])
        ->and(array_map(fn ($w) => $w->toArray(), $held->wakeOn))->toContain(['source' => EFAKTURA_TEST_SOURCE, 'entity_type' => 'order', 'entity_id' => '1001'])
        ->and($woken->code)->toBe('AWAITING_SENT')
        ->and($paid->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1)
        ->and($invoice['payments'])->toHaveCount(1)
        ->and($invoice['status'])->toBe('paid');
});

it('parks a delivery on any review raised while exporting, also one raised as informational', function () {
    ($this->order)(['lines' => [efakturaLine(['unit' => 10000])], 'total' => 99999]);

    $held = ($this->deliver)(['amount' => 99999]);

    expect([$held->kind, $held->code])->toBe([DeliveryOutcome::PARKED, 'TOTAL_MISMATCH'])
        ->and(array_map(fn ($w) => $w->toArray(), $held->wakeOn))->toContain(['source' => EFAKTURA_TEST_SOURCE, 'entity_type' => 'order', 'entity_id' => '1001'])
        ->and(($this->invoices)())->toBe([]);
});

it('keeps both markers when the job gives up on the original while a delivery marks the send', function (string $first) {
    ($this->order)();
    $order = efakturaOrder();
    $invoice = new \Elcreator\aFinaEfaktura\Invoice\IssuedInvoice('inv-race', '0001', 'FA', 'issued', 'invoice', 'EUR', 12300, 10000, 2300, '2026-12-08', '2026-12-08', null, null, 'DEMO-1001', null);
    $refs = $this->s['orderRefs'];
    $refs->attach($this->s['connection'], $order, $invoice, ['document_id' => 'doc-race']);
    $job = fn () => $refs->update($this->s['connection'], $order->source, $order->localId, ['original' => \Elcreator\aFinaEfaktura\Export\OrderReferences::GIVEN_UP]);
    $delivery = fn () => $refs->attach($this->s['connection'], $order, $invoice, ['sent' => true]);

    // The other writer runs between this writer's read and its write.
    $refs->interleave($first === 'job' ? $delivery : $job);
    $first === 'job' ? $job() : $delivery();
    $meta = $refs->metadata($this->s['connection'], $order);

    expect([$meta['original'] ?? null, $meta['sent'] ?? null, $meta['document_id'] ?? null])->toBe(['given_up', true, 'doc-race']);
})->with(['job', 'delivery']);

it('recovers a lost on_status create of an order since cancelled before the status filters', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'on_status', 'supply_statuses' => ['4'], 'delivery_date' => 'trigger_date'], 'orders' => ['cancelled_statuses' => ['5'], 'cancel_mode' => 'review']]);
    $event = fn (int $status) => new \Elcreator\aFina\Events\IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(), 'OrderUpdated', 1, EFAKTURA_TEST_SOURCE, 'order', '1001', null,
        '2026-12-08T08:00:00.000Z', '2026-12-08T08:00:00.000Z', \Illuminate\Support\Str::uuid()->toString(), null, ['status' => $status, 'environment' => 'test']);
    ($this->order)(['status' => 4]);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    $this->s['delivery']->order($this->s['connection']->id(), $event(4));
    efakturaTravel($this->fake, 600);
    ($this->order)(['status' => 5]);

    $held = $this->s['delivery']->order($this->s['connection']->id(), $event(5));
    $invoice = ($this->invoices)()[0];

    expect([$held->kind, $held->code])->toBe([DeliveryOutcome::PARKED, 'ORDER_CHANGED_AFTER_ISSUE'])
        ->and($this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()))->not->toBeNull()
        ->and($this->fake->invoice($invoice['id'])['peppol_status'])->toBe('not_sent')
        ->and(($this->invoices)())->toHaveCount(1);
});

it('recovers a lost create of an order that cannot be read from its intent alone, and records it once the order is back', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    efakturaTravel($this->fake, 600);
    $kept = $this->s['orders']->orders['1001'];
    unset($this->s['orders']->orders['1001']);

    $unreadable = ($this->deliver)();
    $intent = DB::table('efaktura_create_intents')->first();
    $recorded = $this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder());
    $this->s['orders']->put($kept);
    $back = ($this->deliver)();
    $review = DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->first();
    $this->s['reviews']->resolve((int) $review->id, 'operator-1', 'The order is back unchanged.');
    $sending = ($this->deliver)();
    $invoice = ($this->invoices)()[0];

    expect([$unreadable->kind, $unreadable->code])->toBe([DeliveryOutcome::PARKED, 'ORDER_CHANGED_AFTER_ISSUE'])
        ->and([$intent->status, $intent->invoice_id, $intent->changed_fields])->toBe(['created', $invoice['id'], 'unreadable'])
        ->and($recorded)->toBeNull()
        ->and([$back->kind, $back->code])->toBe([DeliveryOutcome::PARKED, 'ORDER_CHANGED_AFTER_ISSUE'])
        ->and($this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()))->not->toBeNull()
        ->and($sending->code)->toBe('AWAITING_SENT')
        ->and($this->fake->calls('POST', 'invoices'))->toHaveCount(1);
});

it('recovers a lost create from its intent when the changed order no longer builds, and holds it without a send', function (string $change, string $code) {
    $mapped = $change === 'mapping removed';

    if ($mapped) {
        efakturaMapping($this->s['connection'], \Elcreator\aFinaEfaktura\Mappings\MappingDomains::VAT_RATE, 'rate:20', ['vat_rate' => '23']);
    }

    ($this->order)($mapped ? ['lines' => [efakturaLine(['taxRate' => '20'])]] : []);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    efakturaTravel($this->fake, 600);

    if ($mapped) {
        $repo = new \Elcreator\aFina\Mappings\MappingRepository();
        $query = new \Elcreator\aFina\Mappings\MappingQuery(\Elcreator\aFinaEfaktura\Mappings\MappingDomains::VAT_RATE, 'rate:20', $this->s['connection']->id(), 'test', '');
        $repo->delete($this->s['connection']->id(), 'test', \Elcreator\aFinaEfaktura\Mappings\MappingDomains::VAT_RATE, 'rate:20', $repo->getExact($query)->revision, 'operator-1', 'Removed.');
    } else {
        ($this->order)(['lines' => [efakturaLine(['quantity' => '0'])]]);
    }

    $held = ($this->deliver)();
    $again = ($this->deliver)();
    $invoice = ($this->invoices)()[0];
    $intent = DB::table('efaktura_create_intents')->first();
    $details = json_decode((string) DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->value('details'), true);

    expect([$held->kind, $held->code, $again->code])->toBe([DeliveryOutcome::PARKED, 'ORDER_CHANGED_AFTER_ISSUE', 'ORDER_CHANGED_AFTER_ISSUE'])
        ->and([$intent->status, $intent->invoice_id, $intent->changed_fields])->toBe(['created', $invoice['id'], 'unbuildable'])
        ->and($details)->toMatchArray(['order_id' => '1001', 'invoice_id' => $invoice['id'], 'fields' => ['unbuildable'], 'code' => $code])
        ->and(array_keys($details))->toEqualCanonicalizing(['order_id', 'invoice_id', 'fields', 'code', 'attempts'])
        ->and($this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()))->toBeNull()
        ->and($this->fake->invoice($invoice['id'])['peppol_status'])->toBe('not_sent')
        ->and($invoice['payments'])->toBe([])
        ->and(($this->invoices)())->toHaveCount(1);
})->with([
    'lines changed' => ['lines changed', 'LINE_QUANTITY_INVALID'],
    'mapping removed' => ['mapping removed', 'INVALID_VAT_RATE'],
]);

it('gives the normal build error once a lost create whose order no longer builds is proven absent', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::serverError(), 'POST', 'invoices');
    ($this->deliver)();
    efakturaTravel($this->fake, 600);
    ($this->order)(['lines' => [efakturaLine(['quantity' => '0'])]]);

    $proven = ($this->deliver)();
    $normal = ($this->deliver)();

    expect($proven->kind)->toBe(DeliveryOutcome::RETRY)
        ->and(DB::table('efaktura_create_intents')->value('status'))->toBe('failed')
        ->and([$normal->kind, $normal->code])->toBe([DeliveryOutcome::PERMANENT, 'line_quantity_invalid'])
        ->and(DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->count())->toBe(0)
        ->and(($this->invoices)())->toBe([])
        ->and($this->fake->calls('POST', 'invoices'))->toHaveCount(1);
});

it('holds a cached create success whose order changed before its reference was attached, sending nothing', function () {
    $order = ($this->order)();
    $context = ['paid_at' => '2026-12-08T09:30:00+00:00', 'trigger_at' => '2026-12-08T09:30:00+00:00', 'trigger' => 'on_payment', 'method' => 'card'];
    $build = (fn ($connection, $order, $context) => $this->draft($connection, $order, $context))->call($this->s['exporter'], $this->s['connection'], $order, $context);
    // The create succeeds and the process dies before the exporter attaches the order's reference.
    $this->s['issuer']->issue($this->s['connection'], $order, $build, $this->s['client'], 'invoice', null, true, $context);
    $before = $this->s['orderRefs']->invoice($this->s['connection'], $order);
    ($this->order)(['lines' => [efakturaLine(['unit' => 20000])], 'total' => 24600]);

    $held = ($this->deliver)(['amount' => 24600]);
    $invoice = ($this->invoices)()[0];
    $intent = DB::table('efaktura_create_intents')->first();

    expect($before)->toBeNull()
        ->and([$held->kind, $held->code])->toBe([DeliveryOutcome::PARKED, 'ORDER_CHANGED_AFTER_ISSUE'])
        ->and([$intent->status, $intent->changed_fields, $intent->hold_review_id !== null])->toBe(['created', 'payload', true])
        ->and($this->s['orderRefs']->invoice($this->s['connection'], efakturaOrder())?->id)->toBe($invoice['id'])
        ->and($this->fake->invoice($invoice['id'])['peppol_status'])->toBe('not_sent')
        ->and($this->fake->calls('POST', 'invoices'))->toHaveCount(1)
        ->and(($this->invoices)())->toHaveCount(1);
});

it('sends and posts a freshly issued invoice whose order did not change, through the same gate', function () {
    ($this->order)();

    ($this->deliver)();
    efakturaRunOriginalJob($this->s);
    $paid = ($this->deliver)();
    $intent = DB::table('efaktura_create_intents')->first();
    $invoice = $this->fake->invoice(($this->invoices)()[0]['id']);

    expect($paid->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($invoice['peppol_status'])->toBe('SENT')
        ->and($invoice['payments'])->toHaveCount(1)
        ->and([$intent->held_fingerprint, $intent->hold_review_id])->toBe([null, null])
        ->and(json_decode((string) $intent->build_context, true))->toMatchArray(['trigger' => 'on_payment'])
        ->and(DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->count())->toBe(0);
});

it('accepts a difference with its closed review, and holds a later other change on a new review', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    efakturaTravel($this->fake, 600);
    ($this->order)(['lines' => [efakturaLine(['unit' => 20000])], 'total' => 24600]);

    $first = ($this->deliver)(['amount' => 24600]);
    $review = DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->first();
    $this->s['reviews']->resolve((int) $review->id, 'operator-1', 'The invoice stands as issued.');
    $accepted = ($this->deliver)(['amount' => 24600]);
    $again = ($this->deliver)(['amount' => 24600]);
    ($this->order)(['lines' => [efakturaLine(['unit' => 30000])], 'total' => 36900]);
    $second = ($this->deliver)(['amount' => 36900]);
    $reviews = DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->orderBy('id')->get();
    $invoice = $this->fake->invoice(($this->invoices)()[0]['id']);

    expect([$first->kind, $first->code])->toBe([DeliveryOutcome::PARKED, 'ORDER_CHANGED_AFTER_ISSUE'])
        ->and($accepted->code)->toBe('AWAITING_SENT')
        ->and($again->code)->toBe('AWAITING_SENT')
        ->and([$second->kind, $second->code])->toBe([DeliveryOutcome::PARKED, 'ORDER_CHANGED_AFTER_ISSUE'])
        ->and($reviews->pluck('status')->all())->toBe(['resolved', 'open'])
        ->and((int) DB::table('efaktura_create_intents')->value('hold_review_id'))->toBe((int) $reviews[1]->id)
        ->and($invoice['payments'])->toBe([])
        ->and(($this->invoices)())->toHaveCount(1);
});

it('keeps the hold of an open review when the order goes back to a difference accepted earlier', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    efakturaTravel($this->fake, 600);
    ($this->order)(['lines' => [efakturaLine(['unit' => 20000])], 'total' => 24600]);
    ($this->deliver)(['amount' => 24600]);
    $this->s['reviews']->resolve((int) DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->value('id'), 'operator-1', 'The invoice stands as issued.');
    $accepted = ($this->deliver)(['amount' => 24600]);
    ($this->order)(['lines' => [efakturaLine(['unit' => 30000])], 'total' => 36900]);
    ($this->deliver)(['amount' => 36900]);
    ($this->order)(['lines' => [efakturaLine(['unit' => 20000])], 'total' => 24600]);
    efakturaRunOriginalJob($this->s);

    $reverted = ($this->deliver)(['amount' => 24600]);
    $invoice = $this->fake->invoice(($this->invoices)()[0]['id']);

    expect($accepted->code)->toBe('AWAITING_SENT')
        ->and([$reverted->kind, $reverted->code])->toBe([DeliveryOutcome::PARKED, 'ORDER_CHANGED_AFTER_ISSUE'])
        ->and(DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->orderBy('id')->pluck('status')->all())->toBe(['resolved', 'open'])
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1)
        ->and($invoice['payments'])->toBe([]);
});

it('holds the payment of an invoiced order cancelled since, instead of refusing the order', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => ['5']]]);
    ($this->order)();
    ($this->deliver)();
    efakturaRunOriginalJob($this->s);
    ($this->order)(['status' => 5]);

    $held = ($this->deliver)();
    $invoice = $this->fake->invoice(($this->invoices)()[0]['id']);
    $details = json_decode((string) DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->value('details'), true);

    expect([$held->kind, $held->code])->toBe([DeliveryOutcome::PARKED, 'ORDER_CHANGED_AFTER_ISSUE'])
        ->and($details['fields'])->toBe(['cancelled'])
        ->and($invoice['peppol_status'])->toBe('SENT')
        ->and($invoice['payments'])->toBe([]);
});

it('raises CANCEL_UNSENT_INVOICE and sends nothing for an order event of an invoiced, unsent order cancelled since (§13.3)', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'on_status', 'supply_statuses' => ['4'], 'delivery_date' => 'trigger_date'], 'orders' => ['cancelled_statuses' => ['5'], 'cancel_mode' => 'review']]);
    $event = fn (int $status) => new \Elcreator\aFina\Events\IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(), 'OrderUpdated', 1, EFAKTURA_TEST_SOURCE, 'order', '1001', null,
        '2026-12-08T08:00:00.000Z', '2026-12-08T08:00:00.000Z', \Illuminate\Support\Str::uuid()->toString(), null, ['status' => $status, 'environment' => 'test']);
    ($this->order)(['status' => 4]);
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::rateLimited(), 'POST', 'peppol/send/*');
    $first = $this->s['delivery']->order($this->s['connection']->id(), $event(4));
    ($this->order)(['status' => 5]);

    $held = $this->s['delivery']->order($this->s['connection']->id(), $event(5));
    $invoice = ($this->invoices)()[0];

    expect($first->kind)->toBe(DeliveryOutcome::RETRY)
        ->and([$held->kind, $held->receipt['review'] ?? null])->toBe([DeliveryOutcome::SUCCEEDED, 'CANCEL_UNSENT_INVOICE'])
        ->and($this->fake->invoice($invoice['id'])['peppol_status'])->toBe('not_sent')
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1);
});

it('raises CANCEL_SENT_INVOICE for an order event of an invoiced, sent order cancelled since (§13.3), in the review mode', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'on_status', 'supply_statuses' => ['4'], 'delivery_date' => 'trigger_date'], 'orders' => ['cancelled_statuses' => ['5'], 'cancel_mode' => 'review']]);
    $event = fn (int $status) => new \Elcreator\aFina\Events\IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(), 'OrderUpdated', 1, EFAKTURA_TEST_SOURCE, 'order', '1001', null,
        '2026-12-08T08:00:00.000Z', '2026-12-08T08:00:00.000Z', \Illuminate\Support\Str::uuid()->toString(), null, ['status' => $status, 'environment' => 'test']);
    ($this->order)(['status' => 4]);
    $first = $this->s['delivery']->order($this->s['connection']->id(), $event(4));
    ($this->order)(['status' => 5]);

    $held = $this->s['delivery']->order($this->s['connection']->id(), $event(5));

    expect($first->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($this->fake->invoice(($this->invoices)()[0]['id'])['peppol_status'])->toBe('SENT')
        ->and([$held->kind, $held->receipt['review'] ?? null])->toBe([DeliveryOutcome::SUCCEEDED, 'CANCEL_SENT_INVOICE'])
        ->and(DB::table('efaktura_reviews')->where('code', 'ORDER_CHANGED_AFTER_ISSUE')->count())->toBe(0);
});

it('fails closed when the K44 document of the invoice is gone: a review, no payment', function () {
    ($this->order)();
    ($this->deliver)();
    efakturaRunOriginalJob($this->s);
    $documentId = $this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder());
    DB::table('afina_documents')->where('uuid', $documentId)->delete();

    $held = ($this->deliver)();
    $invoice = $this->fake->invoice(($this->invoices)()[0]['id']);
    $review = DB::table('efaktura_reviews')->where('code', 'LEGAL_DOCUMENT_MISSING')->first();

    expect([$held->kind, $held->code])->toBe([DeliveryOutcome::PARKED, 'LEGAL_DOCUMENT_MISSING'])
        ->and($review)->not->toBeNull()
        ->and(json_decode($review->details, true))->toMatchArray(['document_id' => $documentId, 'invoice_id' => $invoice['id']])
        ->and($invoice['payments'])->toBe([]);
});

it('leaves an order pinned to another connection to that connection, issuing nothing', function () {
    $order = ($this->order)();
    $this->s['router']->pin($order, new \Elcreator\aFinaEfaktura\Routing\RouteDecision('0192a4f0-7c1e-7d3a-9b1e-0000000000ee', 'rule'));

    $outcome = ($this->deliver)();

    expect($outcome->receipt)->toMatchArray(['skipped' => 'other_connection'])
        ->and(($this->invoices)())->toBe([]);
})->skip(fn () => !method_exists(\Elcreator\aFinaEfaktura\Routing\Router::class, 'pin'), 'the router has no pin');

it('issues on a supply status under on_status, and skips other statuses and other triggers', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'on_status', 'supply_statuses' => ['4'], 'delivery_date' => 'trigger_date']]);
    $event = fn (int $status) => new \Elcreator\aFina\Events\IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(), 'OrderUpdated', 1, EFAKTURA_TEST_SOURCE, 'order', '1001', null,
        '2026-12-08T08:00:00.000Z', '2026-12-08T08:00:00.000Z', \Illuminate\Support\Str::uuid()->toString(), null, ['status' => $status, 'environment' => 'test']);
    ($this->order)(['status' => 2]);
    $skipped = $this->s['delivery']->order($this->s['connection']->id(), $event(2));
    ($this->order)(['status' => 4]);
    $issued = $this->s['delivery']->order($this->s['connection']->id(), $event(4));

    expect($skipped->receipt)->toBe(['skipped' => 'status'])
        ->and($issued->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($issued->receipt)->toMatchArray(['peppol' => 'expected', 'sent' => 'queued'])
        ->and(($this->invoices)())->toHaveCount(1);

    ($this->setUp)(['invoice' => ['trigger' => 'on_payment']]);
    ($this->order)(['status' => 4]); // the new order port starts empty: a missing invoiced order counts as deleted

    expect($this->s['delivery']->order($this->s['connection']->id(), $event(4))->receipt)->toBe(['skipped' => 'trigger']);
});

it('posts a capture of a connection with the manual trigger only once the invoice exists', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'delivery_date' => 'trigger_date']]);
    $order = ($this->order)();

    $parked = ($this->deliver)();
    $receipt = $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], \Elcreator\aFinaEfaktura\Export\InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    efakturaRunOriginalJob($this->s);
    $posted = ($this->deliver)();

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_INVOICE'])
        ->and($receipt)->not->toHaveKey('payment_id')
        ->and($posted->receipt['invoice_id'])->toBe($receipt['invoice_id'])
        ->and($this->fake->invoice($receipt['invoice_id'])['payments'])->toHaveCount(1);
});

// ---- Manual trigger ------------------------------------------------------------------------------------------

it('issues an invoice by hand with efaktura:invoice, and refuses without a reason', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'delivery_date' => 'trigger_date']]);
    ($this->order)();
    $run = fn (array $input) => efakturaRun(new \Elcreator\aFinaEfaktura\Console\InvoiceCommand(), $input, $this->s['reader'], $this->s['router'], $this->s['repo'],
        $this->s['clients'], $this->s['exporter'], $this->s['reviews'], $this->s['clock']);

    [$refused, $why] = $run(['order' => '1001']);
    [$code, $out] = $run(['order' => '1001', '--reason' => 'Paid in cash at the counter']);
    $invoice = ($this->invoices)()[0];

    expect([$refused, $why])->toBe([1, 'Give the reason the invoice is issued by hand: --reason="…".'])
        ->and($code)->toBe(0)
        ->and($out)->toStartWith("Issued efaktura.sk invoice FA{$invoice['number']} (id {$invoice['id']}), kept in aFina as document ")
        ->and($invoice['peppol_status'])->toBe('QUEUED')
        ->and($invoice['payments'])->toBe([]);
});

it('says so and fails when efaktura:invoice issues nothing for a private buyer under peppol_only', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual']]);
    ($this->order)(['customer' => efakturaPerson()]);

    [$code, $out] = efakturaRun(new \Elcreator\aFinaEfaktura\Console\InvoiceCommand(), ['order' => '1001', '--reason' => 'Test'], $this->s['reader'], $this->s['router'], $this->s['repo'],
        $this->s['clients'], $this->s['exporter'], $this->s['reviews'], $this->s['clock']);

    expect([$code, $out])->toBe([1, 'No invoice was issued (not_peppol).'])
        ->and(($this->invoices)())->toBe([]);
});


// ---- Advisor follow-ups: recovery, network, pins, coverage, gate, job window ----------------------------------

it('recovers a send whose answer was lost from its status, without a second send and counting it once', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'peppol/send/*');

    $lost = ($this->deliver)();
    $inside = ($this->deliver)();
    efakturaTravel($this->fake, 600);
    $recovered = ($this->deliver)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($inside->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($recovered->code)->toBe('AWAITING_SENT')
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1)
        ->and($this->fake->calls('GET', 'peppol/status/*'))->not->toBe([])
        ->and($this->s['quota']->sends($this->s['connection']))->toBe(1)
        ->and(($this->document)($this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()))->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::PENDING);
});

it('refuses the send permanently when the organisation is in the other Peppol network, whatever status efaktura.sk answers', function (int $status) {
    $this->fake->switch('peppol_network_status', $status);
    $this->fake->peppolStatus(FakeEfaktura::ORG, ['status' => 'enrolled', 'participant_id' => '9915:2099000100', 'network' => 'live']);
    ($this->order)();

    $outcome = ($this->deliver)();

    expect($outcome->kind)->toBe(DeliveryOutcome::PERMANENT)
        ->and($outcome->code)->toBe('peppol_network_mismatch')
        ->and(($this->invoices)()[0]['peppol_status'])->toBe('not_sent');
})->with([422, 403]);

it('raises PEPPOL_NO_CREDIT and waits, the connection inactive, until credits are bought', function () {
    $this->fake->credits(FakeEfaktura::ORG, 0);
    ($this->order)();

    $outcome = ($this->deliver)();
    $this->fake->credits(FakeEfaktura::ORG, null);
    efakturaTravel($this->fake, 600);
    $after = ($this->deliver)();

    expect([$outcome->kind, $outcome->code, $outcome->waits])->toBe([DeliveryOutcome::RETRY, DeliveryOutcome::INACTIVE, true])
        ->and($outcome->error)->toStartWith('PEPPOL_NO_CREDIT: ')
        ->and(DB::table('efaktura_reviews')->where('code', 'PEPPOL_NO_CREDIT')->count())->toBe(1)
        ->and($after->code)->toBe('AWAITING_SENT');
});

it('pins the route before the create call: a lost create leaves the order pinned here', function () {
    $order = ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');

    $lost = ($this->deliver)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($this->s['router']->route($order))->toMatchObject(['connectionId' => $this->s['connection']->id(), 'pinned' => true]);
});

it('raises ROUTE_PIN_CONFLICT instead of moving the pin when the order is pinned to another connection than its invoice', function () {
    ($this->order)();
    ($this->deliver)();
    DB::table('afina_external_refs')->where('provider', 'efaktura')->where('entity_type', 'order_route')->update(['external_id' => '0192a4f0-7c1e-7d3a-9b1e-0000000000ee']);

    $outcome = ($this->deliver)(['factId' => 'fact-again']);

    expect(($outcome->kind === DeliveryOutcome::PARKED ? $outcome->code : null))->toBe('ROUTE_PIN_CONFLICT')
        ->and(DB::table('afina_external_refs')->where('entity_type', 'order_route')->value('external_id'))->toBe('0192a4f0-7c1e-7d3a-9b1e-0000000000ee');
});

it('issues on the final payment once Finance covers the total, and posts the deposit too after SENT', function () {
    ($this->order)();
    $deposit = ['amount' => 2300, 'factId' => 'fact-deposit', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000d1', 'ledgerKind' => 'deposit', 'capturedAt' => '2026-12-05T10:00:00.000Z'];
    $final = ['amount' => 10000, 'factId' => 'fact-final', 'entityId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000f1'];

    $parked = ($this->deliver)($deposit);
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(2300, $deposit['entityId']), efakturaFinancePayment(10000, $final['entityId'])];
    ($this->deliver)($final);
    efakturaRunOriginalJob($this->s);
    ($this->deliver)($final);
    ($this->deliver)($deposit);
    $invoice = $this->fake->invoice(($this->invoices)()[0]['id']);

    expect($parked->code)->toBe('AWAITING_FULL_PAYMENT')
        ->and(array_map(fn ($p) => [$p['payment_date'], $p['amount_minor']], $invoice['payments']))->toBe([['2026-12-08', 10000], ['2026-12-05', 2300]])
        ->and($invoice['status'])->toBe('paid');
});

it('counts no efaktura.sk capture and no other currency towards the order total', function () {
    ($this->order)();
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(12300, 'x1', 'efaktura'), efakturaFinancePayment(12300, 'x2', 'card', 'CZK'), efakturaFinancePayment(100, 'x3')];

    $outcome = ($this->deliver)(['amount' => 100, 'entityId' => 'x3']);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_FULL_PAYMENT'])
        ->and(($this->invoices)())->toBe([]);
});

it('reports a recipient outside Peppol at the payment gate without touching the document again', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::error(422, 'RECEIVER_NOT_REGISTERED', 'Príjemca nie je registrovaný v sieti Peppol.'), 'POST', 'peppol/send/*');
    ($this->deliver)();
    $order = efakturaOrder();
    $documentId = $this->s['orderRefs']->documentId($this->s['connection'], $order);
    $invoice = $this->s['orderRefs']->invoice($this->s['connection'], $order);
    $before = DB::table('afina_documents')->where('id', $documentId)->value('updated_at');
    $history = DB::table('afina_document_statuses')->count();
    efakturaTravel($this->fake, 60);

    $error = efakturaCatch(fn () => $this->s['recorder']->gate($this->s['connection'], $order, $invoice, $documentId, true));

    expect($error->errorCode)->toBe('PEPPOL_NO_RECIPIENT')
        ->and($error->parks)->toBeTrue()
        ->and(DB::table('afina_documents')->where('id', $documentId)->value('updated_at'))->toBe($before)
        ->and(DB::table('afina_document_statuses')->count())->toBe($history);
});

it('keeps the original job asking until original.max_wait_hours by time, going on as its next round when attempts run out', function () {
    ($this->setUp)(['original' => ['max_wait_hours' => 120]]);
    $this->fake->switch('peppol_settle_seconds', 99999999);
    ($this->order)();
    ($this->deliver)();
    $queuedAt = json_decode((string) DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB)->value('payload'), true)['queued_at'];
    $delay = fn (int $attempt, int $remaining) => \Elcreator\aFinaEfaktura\Documents\OriginalFetchJob::delay($attempt, $remaining);

    efakturaTravel($this->fake, 2 * 3600);
    $last = efakturaRunOriginalJob($this->s, \Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB_ATTEMPTS);
    $next = json_decode((string) DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB)->orderByDesc('created_at')->value('payload'), true);
    efakturaTravel($this->fake, 117 * 3600);
    $inside = efakturaRunOriginalJob($this->s, 50);
    $givenUpEarly = $this->s['orderRefs']->metadata($this->s['connection'], efakturaOrder())['original'] ?? null;
    efakturaTravel($this->fake, 3600 + 60);
    $after = efakturaRunOriginalJob($this->s, 51);

    expect([$last->kind, $last->result['rescheduled'] ?? null])->toBe(['succeeded', 1])
        ->and([$next['round'] ?? null, $next['queued_at']])->toBe([1, $queuedAt])
        ->and([$inside->kind, $inside->retryAfterSeconds])->toBe(['retry', 1800])
        ->and($givenUpEarly)->toBeNull()
        ->and($after->kind)->toBe('permanent')
        ->and($this->s['orderRefs']->metadata($this->s['connection'], efakturaOrder())['original'] ?? null)->toBe('given_up')
        ->and(DB::table('efaktura_reviews')->where('code', 'ORIGINAL_MISSING')->count())->toBe(1)
        ->and([$delay(1, 86400), $delay(2, 86400), $delay(6, 86000), $delay(40, 600), $delay(1, 30)])->toBe([60, 120, 1800, 600, 30]);
});

it('validates with a dry run before the create when invoice.dry_run_first is on', function () {
    ($this->setUp)(['invoice' => ['dry_run_first' => true]]);
    ($this->order)();

    ($this->deliver)();
    $posts = $this->fake->calls('POST', 'invoices');

    expect($posts)->toHaveCount(2)
        ->and($posts[0]->query['dry_run'] ?? null)->toBe('true')
        ->and($posts[1]->query['dry_run'] ?? null)->toBeNull()
        ->and(($this->invoices)())->toHaveCount(1);
});

it('issues nothing when the dry run is refused', function () {
    ($this->setUp)(['invoice' => ['dry_run_first' => true]]);
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::error(422, 'VALIDATION_ERROR', 'Neplatné údaje.'), 'POST', 'invoices');

    $refused = ($this->deliver)();

    expect($refused->kind)->toBe(DeliveryOutcome::PERMANENT)
        ->and($this->fake->calls('POST', 'invoices'))->toHaveCount(1)
        ->and($this->fake->calls('POST', 'invoices')[0]->query['dry_run'] ?? null)->toBe('true')
        ->and(($this->invoices)())->toBe([]);
});

it('retries a create that may have landed under its key without a dry run', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->deliver)();
    efakturaTravel($this->fake, 600);
    ($this->setUp)(['invoice' => ['dry_run_first' => true]]);
    ($this->order)();

    ($this->deliver)();
    $posts = $this->fake->calls('POST', 'invoices');

    expect($posts)->toHaveCount(2)
        ->and(array_filter($posts, fn ($c) => isset($c->query['dry_run'])))->toBe([])
        ->and($posts[1]->idempotencyKey)->toBe($posts[0]->idempotencyKey)
        ->and(($this->invoices)())->toHaveCount(1)
        ->and(DB::table('efaktura_create_intents')->value('status'))->toBe('created');
});

it('treats a server error to the dry run as nothing sent, so the next run validates and creates at once', function () {
    ($this->setUp)(['invoice' => ['dry_run_first' => true]]);
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::serverError(), 'POST', 'invoices');

    $failed = ($this->deliver)();
    $status = DB::table('efaktura_create_intents')->value('status');
    ($this->deliver)();
    $posts = $this->fake->calls('POST', 'invoices');

    expect($failed->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($status)->toBe('failed')
        ->and($posts)->toHaveCount(3)
        ->and($posts[1]->query['dry_run'] ?? null)->toBe('true')
        ->and($posts[2]->query['dry_run'] ?? null)->toBeNull()
        ->and(($this->invoices)())->toHaveCount(1);
});

it('treats a conflict on the dry run as nothing sent, so the next run validates again', function () {
    ($this->setUp)(['invoice' => ['dry_run_first' => true]]);
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::error(409, 'CONFLICT', 'Konflikt.'), 'POST', 'invoices');

    $failed = ($this->deliver)();
    $status = DB::table('efaktura_create_intents')->value('status');
    ($this->deliver)();
    $posts = $this->fake->calls('POST', 'invoices');

    expect($failed->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($status)->toBe('failed')
        ->and(array_map(fn ($c) => $c->query['dry_run'] ?? null, $posts))->toBe(['true', 'true', null])
        ->and(($this->invoices)())->toHaveCount(1);
});

it('validates with a dry run when a worker stopped after opening the create intent and before sending anything', function () {
    $runner = new class () implements \Elcreator\aFina\Operations\OperationRunner {
        public bool $stopped = false;

        private \Elcreator\aFina\Operations\DatabaseOperationRunner $inner;

        public function __construct()
        {
            $this->inner = new \Elcreator\aFina\Operations\DatabaseOperationRunner();
        }

        public function run(\Elcreator\aFina\Operations\OperationRequest $request, callable $effect, ?callable $recover = null): \Elcreator\aFina\Operations\OperationResult
        {
            if (!$this->stopped && $request->scope === \Elcreator\aFinaEfaktura\Invoice\InvoiceIssuer::SCOPE) {
                $this->stopped = true;

                throw new \RuntimeException('The worker stopped.');
            }

            return $this->inner->run($request, $effect, $recover);
        }
    };
    $this->s = efakturaExport($this->fake, ['invoice' => ['dry_run_first' => true]], [], 'test', $runner);
    ($this->order)();

    try {
        ($this->deliver)();
    } catch (\RuntimeException) {
    }
    $status = DB::table('efaktura_create_intents')->value('status');
    ($this->deliver)();
    $posts = $this->fake->calls('POST', 'invoices');

    expect($runner->stopped)->toBeTrue()
        ->and($status)->toBe('pending')
        ->and(array_map(fn ($c) => $c->query['dry_run'] ?? null, $posts))->toBe(['true', null])
        ->and(($this->invoices)())->toHaveCount(1);
});

it('validates again before the next key after a refused create', function () {
    ($this->order)();
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::error(422, 'VALIDATION_ERROR', 'Neplatné údaje.'), 'POST', 'invoices');
    ($this->deliver)();
    ($this->setUp)(['invoice' => ['dry_run_first' => true]]);
    ($this->order)();

    ($this->deliver)();
    $posts = $this->fake->calls('POST', 'invoices');

    expect(array_map(fn ($c) => $c->query['dry_run'] ?? null, $posts))->toBe([null, 'true', null])
        ->and($posts[2]->idempotencyKey)->not->toBe($posts[0]->idempotencyKey)
        ->and(DB::table('efaktura_create_intents')->value('create_sent_at'))->not->toBeNull()
        ->and(($this->invoices)())->toHaveCount(1);
});

it('makes no dry run by default', function () {
    ($this->order)();

    ($this->deliver)();

    expect($this->fake->calls('POST', 'invoices'))->toHaveCount(1);
});
