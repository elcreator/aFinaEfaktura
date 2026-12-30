<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * EF08: refunds become credit notes (spec §13.1) and cancelled orders follow the table of §13.3.
 */

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Corrections\MirroredRefunds;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFinaEfaktura\Documents\DocumentRecorder;
use Elcreator\aFinaEfaktura\Refunds\CreditNoteIssuer;
use Elcreator\aFinaEfaktura\Refunds\CreditNotes;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = []): void {
        $this->s = efakturaExport($this->fake, $package);
    };
    ($this->setUp)();
    $this->order = fn (array $o = []) => $this->s['orders']->put(efakturaOrder($o));
    $this->deliver = fn (array $o = []) => $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured($o));
    $this->refund = fn (array $o = []) => $this->s['delivery']->refund($this->s['connection']->id(), efakturaRefunded($o));
    $this->orderEvent = fn (int $status = 5) => $this->s['delivery']->order($this->s['connection']->id(), new IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(), 'OrderUpdated', 1,
        EFAKTURA_TEST_SOURCE, 'order', '1001', null, '2026-12-08T10:00:00.000Z', '2026-12-08T10:00:00.000Z', \Illuminate\Support\Str::uuid()->toString(), null, ['status' => $status, 'environment' => 'test']));
    $this->credits = fn () => array_values(array_filter($this->fake->invoices(), static fn (array $i) => $i['type'] === 'credit_note'));
    $this->invoice = fn () => array_values(array_filter($this->fake->invoices(), static fn (array $i) => $i['type'] === 'invoice'))[0];
    // An invoice issued, sent through Peppol, confirmed SENT and paid.
    $this->paid = function (array $order = []): void {
        ($this->order)($order);
        ($this->deliver)();
        efakturaRunOriginalJob($this->s);
        ($this->deliver)();
    };
    $this->reviews = fn (string $code) => DB::table('efaktura_reviews')->where('code', $code)->count();
});

// ---- Credit notes (§13.1) ------------------------------------------------------------------------------------

it('credits a refund of a Peppol invoice with one line at its rate, records it in K44 and sends it through Peppol', function () {
    ($this->paid)();
    ($this->order)(['status' => 5]);

    $outcome = ($this->refund)();
    $credit = ($this->credits)()[0];
    $invoice = ($this->invoice)();
    $document = $this->s['queries']->find($outcome->receipt['document_id']);
    $links = array_map(static fn ($l) => [$l->type, $l->relation, $l->id], $document->links);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toMatchArray(['invoice_id' => $invoice['id'], 'credit_note_id' => $credit['id'], 'sent' => 'queued'])
        ->and($credit)->toMatchArray(['original_invoice_id' => $invoice['id'], 'total' => 123.0, 'issue_date' => '2026-12-08', 'delivery_date' => '2026-12-08',
            'prices_include_vat' => false, 'order_number' => $invoice['order_number']])
        ->and($credit['items'])->toBe([['description' => 'Refund', 'quantity' => '1', 'unit' => $invoice['items'][0]['unit'], 'unit_price' => '100.00', 'vat_rate' => '23']])
        ->and($credit['customer'])->toBe($invoice['customer'])
        ->and($this->fake->invoice($credit['id'])['peppol_status'])->not->toBe('not_sent')
        ->and($invoice['status'])->toBe('paid')
        ->and([$document->kind, $document->format, $document->totals->total->amount_minor])->toBe([LegalDocument::CREDIT_NOTE, LegalDocument::PEPPOL_BIS3, 12300])
        ->and($document->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::PENDING)
        ->and($document->deadlines)->toBe([])
        ->and($links)->toContain(['document', 'corrects', $this->s['orderRefs']->metadataFor($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001')['document_id']])
        ->and($links)->toContain(['payment', 'refund', '0192a4f0-7c1e-7d3a-9b1e-00000000beef'])
        // The invoice's reference still names the invoice.
        ->and($this->s['orderRefs']->metadataFor($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001')['invoice']['id'])->toBe($invoice['id']);
});

it('makes no credit note for a refund that only follows money an accounting service took away', function () {
    if (!class_exists(MirroredRefunds::class)) {
        $this->markTestSkipped('This aFina does not tell such refunds.');
    }

    ($this->paid)();
    $row = static fn (string $table, array $values): array => $values + array_map(static fn (array $c) => str_contains($c['type_name'], 'int') ? 0 : (str_contains($c['type_name'], 'date') ? '2026-12-08 10:00:00' : ''),
        array_column(array_filter(Schema::getColumns($table), static fn (array $c) => !$c['nullable'] && !$c['auto_increment'] && $c['default'] === null), null, 'name'));
    $money = DB::table(ExternalMoneyLedger::TABLE)->insertGetId($row(ExternalMoneyLedger::TABLE, ['source' => 'fakturoid']));
    DB::table(ExternalMoneyLedger::EVENTS)->insert($row(ExternalMoneyLedger::EVENTS, ['money_id' => $money, 'seq' => 1, 'refund_uuid' => '0192a4f0-7c1e-7d3a-9b1e-00000000f009']));

    // A site's own minimisation policy may hide the refund's id; aFina finds it by the event.
    $payment = DB::table('afina_payments')->insertGetId($row('afina_payments', ['uuid' => '0192a4f0-7c1e-7d3a-9b1e-0000000000aa']));
    $fact = '0192a4f0-7c1e-7d3a-9b1e-0000000000bb';
    DB::table('afina_refunds')->insert($row('afina_refunds', ['uuid' => '0192a4f0-7c1e-7d3a-9b1e-00000000f009', 'payment_id' => $payment, 'fact_id' => $fact]));
    DB::table('afina_transactions')->insert($row('afina_transactions', ['payment_id' => $payment, 'fact_id' => $fact, 'event_id' => '0192a4f0-7c1e-7d3a-9b1e-0000000000cc']));
    $event = efakturaRefunded(['factId' => 'mirror']);
    $hidden = IntegrationEvent::fromArray(['event_id' => '0192a4f0-7c1e-7d3a-9b1e-0000000000cc', 'source_entity_id' => '0192a4f0-7c1e-7d3a-9b1e-0000000000aa',
        'payload' => array_diff_key($event->payload, ['refund_id' => 1])] + $event->toArray());

    expect(($this->refund)(['refundId' => '0192a4f0-7c1e-7d3a-9b1e-00000000f009', 'factId' => 'mirror'])->receipt)->toBe(['skipped' => 'follows_accounting_service'])
        ->and($this->s['delivery']->refund($this->s['connection']->id(), $hidden)->receipt)->toBe(['skipped' => 'follows_accounting_service'])
        ->and(($this->credits)())->toBe([])
        ->and(($this->refund)()->receipt)->not->toHaveKey('skipped')
        ->and(($this->credits)())->toHaveCount(1);
});

it('lets a refund wait while aFina is not migrated and cannot tell whether it needs a credit note', function () {
    if (!class_exists(MirroredRefunds::class)) {
        $this->markTestSkipped('This aFina does not tell such refunds.');
    }

    ($this->paid)();
    $rename = static fn (string $from, string $to) => Schema::table(ExternalMoneyLedger::EVENTS, static fn ($table) => $table->renameColumn($from, $to));
    $rename('refund_uuid', 'refund_away');
    $waits = ($this->refund)();
    $none = ($this->credits)();
    $rename('refund_away', 'refund_uuid');

    expect([$waits->kind, $waits->code, $waits->wakeAt?->format('H:i:s')])->toBe([DeliveryOutcome::PARKED, 'AWAITING_AFINA_MIGRATION', '10:05:00'])
        ->and($none)->toBe([])
        ->and(($this->refund)()->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->credits)())->toHaveCount(1);
});

it('only issues the credit note of an invoice that never went through Peppol, in its PDF format', function () {
    ($this->setUp)(['invoice' => ['scope' => 'all']]);
    ($this->order)(['customer' => efakturaPerson()]);
    ($this->deliver)();
    efakturaFreeze($this->fake, '2026-12-20T10:00:00Z');

    $outcome = ($this->refund)(['amount' => 2000, 'refundedAt' => '2026-12-20T09:00:00.000Z']);
    $credit = ($this->credits)()[0];
    $document = $this->s['queries']->find($outcome->receipt['document_id']);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->not->toHaveKey('sent')
        ->and($credit['peppol_status'])->toBe('not_sent')
        // Issued today, with the supply date of the invoice it corrects (LB-SK-VAT-74-3C).
        ->and([$credit['issue_date'], $credit['delivery_date']])->toBe(['2026-12-20', ($this->invoice)()['delivery_date']])
        ->and(($this->invoice)()['delivery_date'])->toBe('2026-12-08')
        // 16.26 net + 23 % VAT (3.74) is exactly the refunded 20.00.
        ->and([$credit['items'][0]['unit_price'], $credit['total']])->toBe(['16.26', 20.0])
        ->and($this->fake->calls('POST', 'peppol/send/' . $credit['id']))->toBe([])
        ->and($document->format)->toBe(LegalDocument::PDF);
});

it('writes the credit note price in the minor units of its currency', function () {
    ($this->setUp)(['invoice' => ['scope' => 'all'], 'currency' => ['rate_source' => 'fixed', 'fixed' => ['JPY' => '0.0061']]]);
    ($this->order)(['customer' => efakturaPerson(), 'currency' => 'JPY', 'lines' => [efakturaLine(['currency' => 'JPY'])]]);
    ($this->deliver)(['currency' => 'JPY']);

    $outcome = ($this->refund)(['amount' => 2000, 'currency' => 'JPY']);
    $credit = ($this->credits)()[0] ?? null;

    expect($outcome->receipt)->toHaveKey('credit_note_id')
        ->and($outcome->receipt)->not->toHaveKey('total_mismatch')
        // 1626 net + 23 % VAT (374) is exactly the refunded 2000 yen, which has no minor unit.
        ->and([$credit['currency'], $credit['items'][0]['unit_price'], $credit['total']])->toBe(['JPY', '1626', 2000.0]);
});

it('runs a refund in a currency of three decimals (KWD) from capture and payment to the credit note and its K44 record', function () {
    ($this->setUp)(['currency' => ['rate_source' => 'fixed', 'fixed' => ['KWD' => '2.9800']]]);
    ($this->order)(['currency' => 'KWD', 'lines' => [efakturaLine(['currency' => 'KWD'])]]);
    ($this->deliver)(['currency' => 'KWD']);
    efakturaRunOriginalJob($this->s);
    ($this->deliver)(['currency' => 'KWD']);
    $invoice = ($this->invoice)();

    $outcome = ($this->refund)(['amount' => 2000, 'currency' => 'KWD']);
    $credit = ($this->credits)()[0] ?? null;
    $document = $this->s['queries']->find($outcome->receipt['document_id']);

    expect($invoice['currency'])->toBe('KWD')
        ->and($invoice['status'])->toBe('paid')
        ->and(array_column($this->fake->invoice($invoice['id'])['payments'], 'amount'))->toBe([12.3])
        ->and($outcome->receipt)->toHaveKey('credit_note_id')
        ->and($outcome->receipt)->not->toHaveKey('total_mismatch')
        // 1.626 net + 23 % VAT (0.374) is exactly the refunded 2.000 dinars.
        ->and([$credit['currency'], $credit['items'][0]['unit_price'], $credit['total']])->toBe(['KWD', '1.626', 2.0])
        ->and([$document->totals->total->amount_minor, $document->totals->total->currency])->toBe([2000, 'KWD']);
});

it('posts the fake\'s payments in the minor units of the invoice currency, outside EUR too', function () {
    ($this->setUp)(['invoice' => ['scope' => 'all'], 'currency' => ['rate_source' => 'fixed', 'fixed' => ['JPY' => '0.0061', 'KWD' => '2.9800']]]);
    $paid = [];

    foreach (['JPY' => '1001', 'KWD' => '1002'] as $currency => $id) {
        ($this->order)(['localId' => $id, 'customer' => efakturaPerson(), 'currency' => $currency, 'lines' => [efakturaLine(['currency' => $currency])]]);
        ($this->deliver)(['currency' => $currency, 'orderId' => $id, 'factId' => 'fact-' . $currency]);
        $invoice = array_values(array_filter($this->fake->invoices(), static fn (array $i) => $i['currency'] === $currency))[0];
        $paid[$currency] = [$invoice['status'], array_column($this->fake->invoice($invoice['id'])['payments'], 'amount'), $invoice['total']];
    }

    expect($paid)->toBe(['JPY' => ['paid', [12300.0], 12300.0], 'KWD' => ['paid', [12.3], 12.3]]);
});

it('issues one credit note per refund ref: a redelivery adds none, two refunds of the same amount and day add two', function () {
    ($this->paid)();

    ($this->refund)(['amount' => 1000, 'factId' => 'refund-a']);
    $again = ($this->refund)(['amount' => 1000, 'factId' => 'refund-a']);
    ($this->refund)(['amount' => 1000, 'factId' => 'refund-b']);

    expect($again->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->credits)())->toHaveCount(2)
        ->and(DB::table(CreditNotes::TABLE)->orderBy('id')->pluck('refund_ref')->all())->toBe(['refund-a', 'refund-b'])
        ->and($this->fake->calls('POST', 'invoices'))->toHaveCount(3);
});

it('adds partial refunds up and refuses the one that would credit more than the invoice', function () {
    ($this->paid)();

    ($this->refund)(['amount' => 5000, 'factId' => 'refund-a']);
    ($this->refund)(['amount' => 5000, 'factId' => 'refund-b']);
    $over = ($this->refund)(['amount' => 3000, 'factId' => 'refund-c']);
    $rest = ($this->refund)(['amount' => 2300, 'factId' => 'refund-d']);

    expect($over->receipt)->toMatchArray(['review' => 'REFUND_EXCEEDS_INVOICE'])
        ->and($rest->receipt)->toHaveKey('credit_note_id')
        ->and(array_map(static fn ($c) => $c['total'], ($this->credits)()))->toBe([50.0, 50.0, 23.0])
        ->and(DB::table(CreditNotes::TABLE)->sum('amount_minor'))->toEqual(12300);
});

it('parks a refund of an invoice of several rates on a REFUND_MIXED_RATES review of its own and issues nothing, with or without lines', function () {
    ($this->order)(['lines' => [efakturaLine(), efakturaLine(['lineKey' => 'l2', 'sku' => 'BK-1', 'name' => 'Book', 'taxRate' => '5', 'unit' => 2000])], 'total' => 14400]);
    ($this->deliver)(['amount' => 14400]);

    $plain = ($this->refund)(['amount' => 1000]);
    $lines = ($this->refund)(['amount' => 1000, 'factId' => 'refund-lines', 'lines' => [['line_key' => 'l2', 'amount_minor' => 1000]]]);
    $details = DB::table('efaktura_reviews')->where('code', 'REFUND_MIXED_RATES')->orderBy('id')->pluck('details')->all();

    // One review per refund, as each is allocated on its own (ACC-13).
    expect([$plain->kind, $plain->code, $lines->kind, $lines->code])->toBe([DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES', DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES'])
        ->and(array_map(static fn ($d) => json_decode((string) $d, true)['reason'], $details))->toBe(['no_lines', 'lines_unmatched'])
        ->and(($this->credits)())->toBe([])
        ->and(DB::table(CreditNotes::TABLE)->count())->toBe(0);
});

it('parks a refund of an order unknown to the shop, and skips one of an invoice cancelled in efaktura.sk', function () {
    $none = ($this->refund)();
    ($this->setUp)(['invoice' => ['scope' => 'all']]);
    ($this->order)(['customer' => efakturaPerson()]);
    $this->fake->inject(Fault::rateLimited(), 'POST', 'invoices/*/payments');
    ($this->deliver)();
    efakturaFake($this->fake, 'PATCH', 'invoices/' . ($this->invoice)()['id'] . '/status', ['status' => 'cancelled']);

    $cancelled = ($this->refund)();

    // A hard-deleted order may still be invoiced by a worker that read it before; only the review ends the wait.
    expect([$none->kind, $none->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_INVOICE'])
        ->and($none->error)->toContain('(order_not_found)')
        ->and($cancelled->receipt)->toMatchArray(['skipped' => 'invoice_cancelled'])
        ->and(($this->credits)())->toBe([]);
});

it('parks a refund delivered before its capture on the order and credits it once the invoice is recorded', function () {
    ($this->order)();

    $early = ($this->refund)();
    ($this->deliver)();
    efakturaRunOriginalJob($this->s);
    ($this->deliver)();
    $later = ($this->refund)();

    expect($early->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($early->code)->toBe('AWAITING_INVOICE')
        ->and(array_map(static fn ($w) => is_array($w) ? $w : $w->toArray(), $early->wakeOn))->toContain(['source' => EFAKTURA_TEST_SOURCE, 'entity_type' => 'order', 'entity_id' => '1001'])
        ->and($later->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($later->receipt)->toHaveKey('credit_note_id')
        ->and(($this->credits)())->toHaveCount(1);
});

it('ends a refund part whose REFUND_NO_INVOICE review was raised even when its park age was cleared by a retry', function () {
    ($this->order)();
    $part = \Elcreator\aFinaEfaktura\Refunds\RefundPart::fromEvent(efakturaRefunded())[0];
    $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'REFUND_NO_INVOICE', CreditNoteIssuer::reviewSubject($part), ['order_id' => '1001']);

    $outcome = ($this->refund)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toMatchArray(['skipped' => 'reviewed', 'order_local_id' => '1001'])
        ->and(($this->reviews)('REFUND_NO_INVOICE'))->toBe(1);
});

it('issues no credit note for a reviewed refund part once its invoice appears, nor parks it on the invoice\'s send', function () {
    $raise = function (): void {
        $part = \Elcreator\aFinaEfaktura\Refunds\RefundPart::fromEvent(efakturaRefunded())[0];
        $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'REFUND_NO_INVOICE', CreditNoteIssuer::reviewSubject($part), ['order_id' => '1001']);
    };
    ($this->order)();
    $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');
    ($this->deliver)();
    $raise();
    $unsent = ($this->refund)();
    ($this->setUp)();
    ($this->paid)();
    $raise();
    $invoiced = ($this->refund)();

    expect([$unsent->kind, $invoiced->kind])->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])
        ->and($unsent->receipt)->toMatchArray(['skipped' => 'reviewed', 'order_local_id' => '1001'])
        ->and($invoiced->receipt)->toMatchArray(['skipped' => 'reviewed', 'invoice_id' => ($this->invoice)()['id']])
        ->and(($this->credits)())->toBe([])
        ->and(DB::table(CreditNotes::TABLE)->count())->toBe(0);
});

it('tells the operator once when the invoice of a reviewed refund part appears, also after the review is closed', function () {
    $part = \Elcreator\aFinaEfaktura\Refunds\RefundPart::fromEvent(efakturaRefunded())[0];
    $first = $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'REFUND_NO_INVOICE', CreditNoteIssuer::reviewSubject($part),
        ['order_id' => '1001', 'amount_minor' => $part->money->amount_minor]);
    ($this->order)();
    ($this->paid)();
    ($this->refund)();
    $appeared = fn () => $this->s['reviews']->findOpen($this->s['connection']->id(), 'REFUND_INVOICE_APPEARED', CreditNoteIssuer::reviewSubject($part));
    $item = $appeared();
    $this->s['reviews']->resolve($item->id, 'manager:1', 'credited by hand');
    $this->s['reviews']->resolve($first->id, 'manager:1', 'done');
    ($this->refund)();

    expect($item)->not->toBeNull()
        ->and($item->details)->toMatchArray(['order_id' => '1001', 'amount_minor' => $part->money->amount_minor])
        ->and($appeared())->toBeNull()
        ->and(DB::table(\Elcreator\aFinaEfaktura\Review\ReviewQueue::TABLE)->where('code', 'REFUND_INVOICE_APPEARED')->count())->toBe(1)
        ->and(($this->credits)())->toBe([]);
});

it('tells the operator when the invoice of a reviewed refund part is recorded, with no redelivery of the refund', function () {
    $part = \Elcreator\aFinaEfaktura\Refunds\RefundPart::fromEvent(efakturaRefunded())[0];
    $subject = CreditNoteIssuer::reviewSubject($part);
    $first = $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'REFUND_NO_INVOICE', $subject, ['order_id' => '1001', 'amount_minor' => 1250]);
    $other = $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'REFUND_NO_INVOICE', 'order:demo-shop:10010:refund:r1', ['order_id' => '10010']);
    $this->s['reviews']->resolve($first->id, 'manager:1', 'settled by hand');
    ($this->paid)();
    ($this->paid)();

    $item = $this->s['reviews']->findOpen($this->s['connection']->id(), 'REFUND_INVOICE_APPEARED', $subject);

    expect($item)->not->toBeNull()
        ->and($item->count)->toBe(1)
        ->and($item->details)->toMatchArray(['order_id' => '1001', 'invoice_id' => ($this->invoice)()['id'], 'amount_minor' => 1250])
        ->and($this->s['reviews']->raised($this->s['connection']->id(), 'REFUND_INVOICE_APPEARED', $other->subjectKey))->toBeFalse()
        ->and(($this->credits)())->toBe([]);
});

it('looks for reviewed refunds of an order only after the recorded invoice is committed', function () {
    $levels = [];
    DB::listen(function ($query) use (&$levels): void {
        if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'efaktura_reviews') && in_array('REFUND_NO_INVOICE', $query->bindings, true)) {
            $levels[] = DB::transactionLevel();
        }
    });
    $outside = DB::transactionLevel();
    ($this->paid)();

    expect($levels)->not->toBe([])
        ->and(array_unique($levels))->toBe([$outside]);
});

it('parks a refund before any invoice while the order may still be invoiced: outside Peppol, cancelled or deleted', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => ['5']]]);
    ($this->order)(['customer' => efakturaPerson()]);
    $person = ($this->refund)();
    ($this->order)(['status' => 5]);
    $cancelled = ($this->refund)();
    ($this->order)(['deleted' => true]);
    $deleted = ($this->refund)();

    expect(array_map(static fn ($o) => [$o->kind, $o->code], [$person, $cancelled, $deleted]))->toBe(array_fill(0, 3, [DeliveryOutcome::PARKED, 'AWAITING_INVOICE']))
        ->and($person->error)->toContain('(not_peppol)')
        ->and($cancelled->error)->toContain('(order_cancelled)')
        ->and($deleted->error)->toContain('(order_deleted)')
        ->and(($this->credits)())->toBe([]);
});

it('credits a refund that arrived while the buyer was outside Peppol once the corrected order is invoiced', function () {
    ($this->order)(['customer' => efakturaPerson()]);
    $early = ($this->refund)();
    ($this->paid)();
    $later = ($this->refund)();

    expect([$early->kind, $early->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_INVOICE'])
        ->and($later->receipt)->toHaveKey('credit_note_id')
        ->and(($this->credits)())->toHaveCount(1);
});

it('keeps a refund parked when the order is cancelled while an invoice worker still creates its invoice', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => ['5']], 'invoice' => ['delivery_date' => 'trigger_date']]);
    $read = ($this->order)();
    ($this->order)(['status' => 5]);

    $raced = ($this->refund)();
    // The worker that read the order before the cancel creates the invoice from that snapshot.
    $this->s['exporter']->export($this->s['connection'], $read, $this->s['client'], \Elcreator\aFinaEfaktura\Export\InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    efakturaRunOriginalJob($this->s);
    $this->s['exporter']->export($this->s['connection'], $read, $this->s['client'], \Elcreator\aFinaEfaktura\Export\InvoiceExporter::MANUAL, null, $this->s['clock']->now());
    $later = ($this->refund)();

    expect([$raced->kind, $raced->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_INVOICE'])
        ->and($later->receipt)->toHaveKey('credit_note_id')
        ->and(($this->credits)())->toHaveCount(1);
});

it('parks a refund of an order routed to another connection by the current rules, and skips it once pinned there', function () {
    $other = efakturaBareConnection('org_other_demo');
    ($this->setUp)(['routing' => ['rules' => [['match' => [], 'connection' => 'org_other_demo']]]]);
    $order = ($this->order)();
    $routed = ($this->refund)();
    $this->s['router']->pin($order, new \Elcreator\aFinaEfaktura\Routing\RouteDecision($other->id(), 'rule:0'));
    $pinned = ($this->refund)();

    expect([$routed->kind, $routed->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_INVOICE'])
        ->and($routed->error)->toContain('(routed_elsewhere)')
        ->and($pinned->receipt)->toBe(['skipped' => 'no_invoice', 'order_local_id' => '1001', 'reason' => 'other_connection']);
});

it('skips a refund before any invoice only for an order pinned to another connection or of another environment', function () {
    $order = ($this->order)();
    $this->s['router']->pin($order, new \Elcreator\aFinaEfaktura\Routing\RouteDecision('0192a4f0-7c1e-7d3a-9b1e-0000000000ee', 'rule'));
    $pinned = ($this->refund)();
    ($this->order)(['environment' => 'prod', 'localId' => '1002']);
    $other = ($this->refund)(['orderId' => '1002']);

    expect($pinned->receipt)->toBe(['skipped' => 'no_invoice', 'order_local_id' => '1001', 'reason' => 'other_connection'])
        ->and($other->receipt)->toMatchArray(['skipped' => 'no_invoice', 'reason' => 'other_environment'])
        ->and(CreditNoteIssuer::NEVER_INVOICED)->toBe(['other_environment', 'other_connection', 'other_issuer']);
});

it('parks a refund before any invoice on an unknown Peppol decision, whether it would be held or issue nothing', function () {
    ($this->order)(['customer' => efakturaCustomer(['taxId' => null, 'vatId' => null])]);
    $held = ($this->refund)();
    ($this->setUp)(['peppol' => ['block_on_unknown' => false]]);
    ($this->order)(['customer' => efakturaCustomer(['taxId' => null, 'vatId' => null])]);
    $open = ($this->refund)();

    expect($held->kind)->toBe(DeliveryOutcome::PARKED)
        ->and([$open->kind, $open->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_INVOICE'])
        ->and($open->error)->toContain('(not_peppol)');
});

it('raises REFUND_CURRENCY_MISMATCH for a refund in another currency than the invoice', function () {
    ($this->paid)();

    $outcome = ($this->refund)(['currency' => 'CZK']);

    expect($outcome->receipt)->toMatchArray(['review' => 'REFUND_CURRENCY_MISMATCH'])
        ->and(($this->credits)())->toBe([]);
});

it('sends negative prices under refunds.amount_sign = negative and keeps K44 totals absolute', function () {
    ($this->setUp)(['refunds' => ['amount_sign' => CreditNoteIssuer::SIGN_NEGATIVE]]);
    $this->fake->switch('credit_note_sign', 'negative');
    ($this->paid)();

    $outcome = ($this->refund)();
    $credit = ($this->credits)()[0];

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([$credit['items'][0]['unit_price'], $credit['total']])->toBe(['-100.00', -123.0])
        ->and($outcome->receipt)->not->toHaveKey('total_mismatch')
        ->and($this->s['queries']->find($outcome->receipt['document_id'])->totals->total->amount_minor)->toBe(12300);
});

it('issues no Peppol credit note after the send cut-off: it waits for 00:05', function () {
    ($this->paid)();
    efakturaFreeze($this->fake, '2026-12-08T22:45:00Z'); // 23:45 in Bratislava

    $late = ($this->refund)();

    expect([$late->kind, $late->code])->toBe([DeliveryOutcome::RETRY, 'deferred'])
        ->and(($this->credits)())->toBe([])
        ->and(DB::table(CreditNotes::TABLE)->count())->toBe(0);
});

it('credits each order of a refund of several orders on its own: a review on one holds back none of the others', function () {
    ($this->setUp)(['invoice' => ['scope' => 'all']]);
    ($this->order)(['customer' => efakturaPerson(), 'lines' => [efakturaLine(), efakturaLine(['lineKey' => 'l2', 'sku' => 'BK-1', 'name' => 'Book', 'taxRate' => '5', 'unit' => 2000])],
        'total' => 14400]);
    ($this->deliver)(['amount' => 14400, 'factId' => 'cap-1001']);
    ($this->order)(['localId' => '1002', 'customer' => efakturaPerson(), 'reference' => 'DEMO-1002']);
    $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured(['orderId' => '1002', 'factId' => 'cap-1002']));

    $outcome = ($this->refund)(['amount' => 3000, 'allocations' => [[EFAKTURA_TEST_SOURCE, '1001', 1000], [EFAKTURA_TEST_SOURCE, '1002', 2000]]]);
    $credit = ($this->credits)()[0];

    // The order of several rates waits for its allocation; the other is credited.
    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES'])
        ->and(($this->credits)())->toHaveCount(1)
        ->and($credit['total'])->toBe(20.0)
        ->and(DB::table(CreditNotes::TABLE)->pluck('refund_ref')->all())->toBe(['refund-fact-1:' . rawurlencode(EFAKTURA_TEST_SOURCE) . ':1002']);
});

it('leaves out a rounding line of the invoice when it picks the rate', function () {
    ($this->setUp)(['invoice' => ['scope' => 'all']]);
    ($this->order)(['customer' => efakturaPerson(), 'total' => 12301]);
    ($this->deliver)(['amount' => 12301]);

    $outcome = ($this->refund)(['amount' => 1000]);

    expect(($this->invoice)()['items'])->toHaveCount(2)
        ->and($outcome->receipt)->toHaveKey('credit_note_id')
        ->and(($this->credits)()[0]['items'][0]['vat_rate'])->toBe('23');
});

it('takes a low-value line at another rate for goods, not for the rounding line: REFUND_MIXED_RATES', function () {
    ($this->setUp)(['invoice' => ['scope' => 'all']]);
    ($this->order)(['customer' => efakturaPerson(), 'lines' => [efakturaLine(), efakturaLine(['lineKey' => 'l2', 'sku' => 'PIN-1', 'name' => 'Pin', 'taxRate' => '5', 'unit' => 4])], 'total' => 12304]);
    ($this->deliver)(['amount' => 12304]);

    $outcome = ($this->refund)(['amount' => 1000]);

    expect(($this->invoice)()['items'])->toHaveCount(2)
        ->and($outcome->code)->toBe('REFUND_MIXED_RATES')
        ->and(($this->credits)())->toBe([]);
});

it('builds a new draft after a credit note proven not sent: today\'s date under the next key', function () {
    ($this->setUp)(['invoice' => ['scope' => 'all']]);
    ($this->order)(['customer' => efakturaPerson()]);
    ($this->deliver)();
    $this->fake->inject(Fault::timeout(), 'POST', 'invoices');

    $unsent = ($this->refund)();
    efakturaFreeze($this->fake, '2026-12-09T10:00:00Z');
    $again = ($this->refund)();
    $posts = $this->fake->calls('POST', 'invoices');

    expect($unsent->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($again->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->credits)()[0]['issue_date'])->toBe('2026-12-09')
        ->and(DB::table(CreditNotes::TABLE)->value('attempt'))->toBe(2)
        ->and($posts[count($posts) - 1]->body['issue_date'] ?? null)->toBe('2026-12-09');
});

it('releases the amount of a credit note efaktura.sk refused and issues it when the part is tried again', function () {
    ($this->paid)();
    $this->fake->switch('credit_note_sign', 'negative');

    $refused = ($this->refund)();
    $this->fake->switch('credit_note_sign', 'positive');
    $again = ($this->refund)();

    expect($refused->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($again->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->credits)())->toHaveCount(1)
        ->and(DB::table(CreditNotes::TABLE)->value('attempt'))->toBe(2);
});

it('recovers a credit note whose answer was lost by sending the same key and body again', function () {
    ($this->paid)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');

    $lost = ($this->refund)();
    efakturaTravel($this->fake, 600);
    $recovered = ($this->refund)();
    $posts = $this->fake->calls('POST', 'invoices');

    expect($lost->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($recovered->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->credits)())->toHaveCount(1)
        ->and($posts[count($posts) - 1]->idempotencyKey)->not->toBeNull()
        ->and($posts[count($posts) - 1]->idempotencyKey)->toBe($posts[count($posts) - 2]->idempotencyKey)
        ->and($posts[count($posts) - 1]->body)->toBe($posts[count($posts) - 2]->body);
});

it('sends the buyer frozen with the draft again after a lost answer, even when the invoice\'s buyer changed since', function () {
    ($this->paid)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');

    $lost = ($this->refund)();
    $invoice = ($this->invoice)();
    (fn () => $this->changeInvoice($invoice['id'], FakeEfaktura::ORG, ['customer' => ['name' => 'Renamed s.r.o.'] + $invoice['customer']]))->call($this->fake);
    efakturaTravel($this->fake, 600);
    $recovered = ($this->refund)();
    $posts = $this->fake->calls('POST', 'invoices');

    expect($lost->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($recovered->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->credits)())->toHaveCount(1)
        ->and($posts[count($posts) - 1]->body)->toBe($posts[count($posts) - 2]->body)
        ->and($posts[count($posts) - 1]->body['customer']['name'])->toBe($invoice['customer']['name'])
        // Once issued, the stored request keeps no buyer.
        ->and(json_decode((string) DB::table(CreditNotes::TABLE)->value('draft'), true))->not->toHaveKey('customer');
});

it('adopts no credit note found by amount while another refund of the same amount and invoice is in doubt too', function () {
    ($this->paid)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->refund)(['amount' => 1000, 'factId' => 'refund-a']);
    $this->fake->inject(Fault::serverError(502, 'BAD_GATEWAY'), 'POST', 'invoices');
    ($this->refund)(['amount' => 1000, 'factId' => 'refund-b']);
    $status = fn () => DB::table(CreditNotes::TABLE)->orderBy('id')->pluck('status')->all();
    $pending = $status();
    efakturaTravel($this->fake, 25 * 3600);

    $ambiguous = ($this->refund)(['amount' => 1000, 'factId' => 'refund-a']);
    $held = DB::table(CreditNotes::TABLE)->whereNotNull('credit_note_id')->count();
    // Without the rival (its try proven not sent), the only candidate is adopted.
    DB::table(CreditNotes::TABLE)->where('refund_ref', 'like', 'refund-b%')->update(['status' => CreditNotes::FAILED]);
    $adopted = ($this->refund)(['amount' => 1000, 'factId' => 'refund-a']);

    expect($pending)->toBe([CreditNotes::PENDING, CreditNotes::PENDING])
        ->and(($this->credits)())->toHaveCount(1)
        ->and($ambiguous->receipt['orders'][0] ?? $ambiguous->receipt)->toMatchArray(['review' => 'IN_DOUBT_AMBIGUOUS'])
        ->and($held)->toBe(0)
        ->and(($this->reviews)('IN_DOUBT_AMBIGUOUS'))->toBe(1)
        ->and($adopted->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($adopted->receipt['credit_note_id'] ?? null)->toBe(($this->credits)()[0]['id']);
});

it('parks a refund while the invoice\'s Peppol send is still retrying and credits through Peppol once it is sent', function () {
    ($this->order)();
    $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');
    $retrying = ($this->deliver)();

    $waiting = ($this->refund)();
    $rowsWhileWaiting = DB::table(CreditNotes::TABLE)->count();
    $sendKey = \Elcreator\aFina\Delivery\Subject::of(DocumentRecorder::originalSubject($this->s['connection']->id(), ($this->invoice)()['id']))->key();
    $woken = [];
    DB::listen(function ($q) use (&$woken): void {
        if (str_contains($q->sql, 'afina_delivery_wakes')) {
            $woken = [...$woken, ...$q->bindings];
        }
    });
    ($this->deliver)();
    $credited = ($this->refund)();
    $credit = ($this->credits)()[0];

    expect($retrying->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([$waiting->kind, $waiting->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_SENT'])
        ->and($rowsWhileWaiting)->toBe(0)
        ->and(array_map(fn ($w) => $w->key(), $waiting->wakeOn))->toContain($sendKey)
        // The send itself wakes what parked on it.
        ->and($woken)->toContain($sendKey)
        ->and($credited->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($credited->receipt)->toMatchArray(['credit_note_id' => $credit['id'], 'sent' => 'queued'])
        ->and($this->fake->calls('POST', 'peppol/send/' . $credit['id']))->toHaveCount(1);
});

it('recovers a credit note whose answer was lost before it looks at an invoice cancelled since', function () {
    ($this->setUp)(['invoice' => ['scope' => 'all']]);
    ($this->order)(['customer' => efakturaPerson()]);
    $this->fake->inject(Fault::rateLimited(), 'POST', 'invoices/*/payments');
    ($this->deliver)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');
    $lost = ($this->refund)();
    efakturaFake($this->fake, 'PATCH', 'invoices/' . ($this->invoice)()['id'] . '/status', ['status' => 'cancelled']);
    efakturaTravel($this->fake, 600);

    $recovered = ($this->refund)();

    expect($lost->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($recovered->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($recovered->receipt)->not->toHaveKey('skipped')
        ->and($recovered->receipt['credit_note_id'] ?? null)->toBe(($this->credits)()[0]['id'])
        ->and(($this->invoice)()['status'])->toBe('cancelled')
        ->and(($this->credits)())->toHaveCount(1)
        ->and(DB::table(CreditNotes::TABLE)->value('status'))->toBe(CreditNotes::CREATED);
});

it('refuses a refund whose view lacks the allocations: the minimisation policy is too narrow', function () {
    $event = efakturaRefunded();
    $payload = $event->payload;
    unset($payload['allocations']);

    $outcome = ($this->refund)(['payload' => $payload]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PERMANENT, 'minimisation_policy_missing']);
});

it('finds the net price whose VAT gives the refunded gross exactly', function () {
    expect(CreditNoteIssuer::net(2000, '23'))->toBe(1626)
        ->and(CreditNoteIssuer::net(12300, '23'))->toBe(10000)
        ->and(CreditNoteIssuer::net(1, '19'))->toBe(1)
        ->and(CreditNoteIssuer::net(1050, '5'))->toBe(1000);
});

// ---- Cancelled orders (§13.3) --------------------------------------------------------------------------------

it('§13.3 no invoice: a cancelled order without an invoice does nothing', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => ['5']]]);
    ($this->order)(['status' => 5]);

    $outcome = ($this->orderEvent)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toBe(['skipped' => 'trigger'])
        ->and($this->fake->invoices())->toBe([])
        ->and(DB::table('efaktura_reviews')->count())->toBe(0);
});

it('§13.3 paid invoice: nothing, the refund flow decides', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => ['5']]]);
    ($this->paid)();
    ($this->order)(['status' => 5]);

    $outcome = ($this->orderEvent)();

    expect($outcome->receipt)->toMatchArray(['skipped' => 'paid'])
        ->and(DB::table('efaktura_reviews')->count())->toBe(0)
        ->and(($this->invoice)()['status'])->toBe('paid');
});

it('§13.3 unpaid unsent invoice in the review mode: CANCEL_UNSENT_INVOICE once, no storno by the package', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => ['5'], 'cancel_mode' => 'review']]);
    ($this->order)();
    $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');
    ($this->deliver)();
    ($this->order)(['status' => 5]);

    $first = ($this->orderEvent)();
    $this->s['reviews']->dismiss((int) $first->receipt['review_id'], 'manager:1', 'kept');
    $again = ($this->orderEvent)();
    $invoice = ($this->invoice)();

    expect($first->receipt)->toMatchArray(['review' => 'CANCEL_UNSENT_INVOICE', 'invoice_id' => $invoice['id']])
        ->and($again->receipt)->toMatchArray(['skipped' => 'decided', 'code' => 'CANCEL_UNSENT_INVOICE'])
        ->and(($this->reviews)('CANCEL_UNSENT_INVOICE'))->toBe(1)
        ->and([$invoice['status'], $invoice['peppol_status']])->toBe(['issued', 'not_sent'])
        ->and($this->fake->calls('PATCH'))->toBe([]);
});

it('§13.3 an invoiced unpaid order gone from the shop: CANCEL_UNSENT_INVOICE under the payment trigger too', function () {
    ($this->order)();
    $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');
    ($this->deliver)();
    unset($this->s['orders']->orders['1001']);

    $first = ($this->orderEvent)();
    $again = ($this->orderEvent)();

    expect($first->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($first->receipt)->toMatchArray(['review' => 'CANCEL_UNSENT_INVOICE', 'invoice_id' => ($this->invoice)()['id']])
        ->and($again->receipt)->toMatchArray(['skipped' => 'decided', 'code' => 'CANCEL_UNSENT_INVOICE'])
        ->and(($this->reviews)('CANCEL_UNSENT_INVOICE'))->toBe(1);
});

it('§13.3 unpaid invoice sent through Peppol: CANCEL_SENT_INVOICE, nothing cancelled or credited', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => ['5']]]);
    ($this->order)();
    ($this->deliver)();
    ($this->order)(['status' => 5]);

    $outcome = ($this->orderEvent)();

    expect($outcome->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE'])
        ->and(($this->invoice)()['status'])->toBe('issued')
        ->and(($this->credits)())->toBe([])
        ->and($this->fake->calls('PATCH'))->toBe([]);
});

it('§13.3 an invoice cancelled in efaktura.sk already: nothing', function () {
    ($this->setUp)(['orders' => ['cancelled_statuses' => ['5']]]);
    ($this->order)();
    $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');
    ($this->deliver)();
    efakturaFake($this->fake, 'PATCH', 'invoices/' . ($this->invoice)()['id'] . '/status', ['status' => 'cancelled']);
    ($this->order)(['status' => 5]);

    $outcome = ($this->orderEvent)();

    expect($outcome->receipt)->toMatchArray(['skipped' => 'invoice_cancelled'])
        ->and(DB::table('efaktura_reviews')->whereIn('code', ['CANCEL_UNSENT_INVOICE', 'CANCEL_SENT_INVOICE'])->count())->toBe(0);
});
