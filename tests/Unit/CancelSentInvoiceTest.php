<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * EF16: the invoice of a cancelled order that Peppol delivered already is taken back by one credit note of its whole
 * amount; anything else about a sent invoice stops for a person.
 */

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Export\Capture;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Refunds\CreditNoteIssuer;
use Elcreator\aFinaEfaktura\Refunds\CreditNotes;
use Elcreator\aFinaEfaktura\Refunds\InvoiceReversal;
use Elcreator\aFinaEfaktura\Refunds\InvoiceVoider;
use Elcreator\aFinaEfaktura\Refunds\OrderCancellations;
use Elcreator\aFinaEfaktura\Refunds\RefundPart;
use Elcreator\aFinaEfaktura\Refunds\SentInvoiceCredits;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $orders = [], array $package = []): void {
        $this->s = efakturaExport($this->fake, $package + ['invoice' => ['trigger' => 'on_status', 'supply_statuses' => ['4'], 'delivery_date' => 'trigger_date'],
            'orders' => $orders + ['cancelled_statuses' => ['5']]]);
    };
    ($this->setUp)();
    $this->content = [];
    $this->order = fn (int $status, array $o = []) => $this->s['orders']->put(efakturaOrder($o + ['status' => $status] + $this->content));
    $this->event = fn () => $this->s['delivery']->order($this->s['connection']->id(), new IntegrationEvent(Str::uuid()->toString(), 'OrderUpdated', 1,
        EFAKTURA_TEST_SOURCE, 'order', '1001', null, '2026-12-08T10:00:00.000Z', '2026-12-08T10:00:00.000Z', Str::uuid()->toString(), null, ['environment' => 'test']));
    $this->byType = fn (string $type): array => array_values(array_filter($this->fake->invoices(), static fn (array $i) => $i['type'] === $type));
    $this->invoice = fn (): array => ($this->byType)('invoice')[0];
    $this->credits = fn (): array => ($this->byType)('credit_note');
    // The order is supplied on account and its invoice goes out through Peppol.
    $this->sent = function (array $content = []): array {
        $this->content = $content;
        ($this->order)(4);
        ($this->event)();

        return ($this->invoice)();
    };
    $this->cancel = function (array $o = []): DeliveryOutcome {
        ($this->order)(5, $o);

        return ($this->event)();
    };
    $this->capture = fn () => $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
    $this->refund = fn (array $o = []) => $this->s['delivery']->refund($this->s['connection']->id(), efakturaRefunded($o));
    $this->meta = fn (): array => $this->s['orderRefs']->metadataFor($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001');
    $this->open = fn (): array => DB::table('efaktura_reviews')->where('open_marker', true)->orderBy('id')->pluck('code')->all();
    $this->details = fn (string $code = 'CANCEL_SENT_INVOICE'): array => (array) json_decode((string) DB::table('efaktura_reviews')->where('code', $code)->orderByDesc('id')->value('details'), true);
    $this->change = fn (string $id, array $fields) => (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, $fields))->call($this->fake);
    $this->creditPosts = fn (): array => array_values(array_filter($this->fake->calls('POST', 'invoices'), static fn ($r) => ($r->body['type'] ?? null) === 'credit_note'));
    // Someone works in efaktura.sk: the document carries no order number.
    $this->byHand = fn (array $o): array => json_decode(efakturaFake($this->fake, 'POST', 'invoices', $o + array_diff_key(efakturaInvoiceBody(), ['order_number' => true]))->body, true)['data'];
    // From now on the order (of 09:00, invoiced and sent at 10:00) may have been cancelled before the update; it is 12:00.
    $this->old = function (): void {
        efakturaCancellationStart('2026-12-08 11:00:00');
        efakturaTravel($this->fake, 7200);
    };
    $this->askedOnce = function (DeliveryOutcome $outcome, int $posts = 0): void {
        $again = ($this->event)();
        $this->s['reviews']->dismiss((int) $outcome->receipt['review_id'], 'manager:1', 'kept');
        $later = ($this->event)();

        expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and($outcome->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'cancelled_before_update'])
            ->and(($this->details)()['reason'])->toBe('cancelled_before_update')
            ->and([$again->receipt['skipped'], $later->receipt['skipped']])->toBe(['decided', 'decided'])
            ->and(DB::table('efaktura_reviews')->count())->toBe(1)
            ->and(($this->creditPosts)())->toHaveCount($posts)
            ->and(($this->credits)())->toBe([])
            ->and($this->fake->calls('PATCH'))->toBe([])
            ->and(DB::table(CreditNotes::TABLE)->where('status', '!=', CreditNotes::FAILED)->count())->toBe(0)
            ->and(($this->meta)())->not->toHaveKey('void');
    };
    // Cancels with $hook run when the order's payments are read, the last check before the credit note is reserved.
    $this->cancelWith = function (Closure $hook): array {
        $s = $this->s;
        $voider = new InvoiceVoider($s['runner'], $s['orderRefs'], $s['reader'], $s['issuer'], $s['recorder'], $s['transport'], $s['intents'], $s['creditNotes'], $s['reviews'], $s['settings'],
            $s['clock'], static function (OrderSnapshot $order) use ($hook): array {
                $hook();

                return [];
            }, $s['cancellationStart']);
        $credits = new SentInvoiceCredits($s['credits'], $s['creditNotes'], $s['orderRefs'], $voider, $s['recorder'], $s['sender'], $s['transport'], $s['window'], $s['reader'], $s['settings'], $s['clock']);

        return (new OrderCancellations($s['orderRefs'], $s['reviews'], $voider, $credits, $s['settings'], $s['cancellationStart']))->cancelled($s['connection'], EFAKTURA_TEST_SOURCE, '1001', $s['client'], true);
    };
});

// ---- The credit note ----------------------------------------------------------------------------------------

it('credits the sent invoice of a cancelled order once, records it as its correction and sends it through Peppol', function () {
    $invoice = ($this->sent)();

    $first = ($this->cancel)();
    $again = ($this->event)();
    $credit = ($this->credits)()[0];
    $document = $this->s['queries']->find($first->receipt['document_id']);
    $links = array_map(static fn ($l) => [$l->type, $l->relation, $l->id], $document->links);

    expect($first->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($first->receipt)->toMatchArray(['order_local_id' => '1001', 'invoice_id' => $invoice['id'], 'credited' => true, 'credit_note_id' => $credit['id'], 'sent' => 'queued'])
        ->and($again->receipt)->toMatchArray(['skipped' => 'invoice_credited'])
        ->and(($this->credits)())->toHaveCount(1)
        ->and($credit)->toMatchArray(['original_invoice_id' => $invoice['id'], 'total' => $invoice['total'], 'items' => $invoice['items'], 'customer' => $invoice['customer'],
            'delivery_date' => $invoice['delivery_date'], 'issue_date' => '2026-12-08', 'order_number' => $invoice['order_number']])
        ->and($this->fake->invoice($credit['id'])['peppol_status'])->not->toBe('not_sent')
        ->and(($this->invoice)()['status'])->toBe('issued')
        ->and([$document->kind, $document->format, $document->totals->total->amount_minor])->toBe([LegalDocument::CREDIT_NOTE, LegalDocument::PEPPOL_BIS3, 12300])
        ->and($document->status(DocumentStatus::SUBMISSION))->toBe(DocumentStatus::PENDING)
        ->and($links)->toContain(['document', 'corrects', ($this->meta)()['document_id']])
        // No money came, so no payment and no refund is named.
        ->and(array_column($links, 0))->not->toContain('payment')
        ->and($this->s['queries']->find(($this->meta)()['document_id'])->status(DocumentStatus::LIFECYCLE))->toBe(DocumentStatus::ISSUED)
        ->and(($this->creditPosts)()[0]->idempotencyKey)->toBe(substr(hash('sha256', CreditNoteIssuer::cancellationKey($this->s['connection'], $invoice['id'])), 0, 8))
        ->and(($this->open)())->toBe([])
        ->and($this->fake->calls('PATCH'))->toBe([]);
});

it('reverses every line of an invoice of several rates with a discount and a rounding line', function (bool $gross, string $vatRounding, string $sign) {
    $this->fake->switch('vat_rounding', $vatRounding)->switch('credit_note_sign', $sign);
    ($this->setUp)([], ['refunds' => ['amount_sign' => $sign]]);
    $lines = [
        efakturaLine(['unit' => 3333, 'quantity' => '3', 'discount' => 250, 'pricesIncludeTax' => $gross]),
        efakturaLine(['lineKey' => 'l2', 'sku' => 'BK-1', 'name' => 'Book', 'taxRate' => '5', 'unit' => 1999, 'pricesIncludeTax' => $gross]),
        efakturaLine(['lineKey' => 'l3', 'sku' => 'HT-1', 'name' => 'Hotel', 'taxRate' => '19', 'unit' => 777, 'quantity' => '1.5', 'pricesIncludeTax' => $gross]),
    ];
    $net = [9999, -250, 1999, 1166];
    $total = $gross ? array_sum($net) : 9999 + 2300 - 250 - 58 + 1999 + 100 + 1166 + 222;
    $invoice = ($this->sent)(['lines' => $lines, 'total' => $total + 1]);

    $outcome = ($this->cancel)();
    $credit = ($this->credits)()[0];
    $factor = $sign === 'negative' ? -1 : 1;
    $key = $gross ? 'unit_price_gross' : 'unit_price';

    expect($invoice['items'])->toHaveCount(5)
        ->and($invoice['prices_include_vat'])->toBe($gross)
        ->and($outcome->receipt)->toMatchArray(['credited' => true, 'sent' => 'queued'])
        ->and(array_map(static fn (array $i) => [$i['description'], $i['quantity'], $i['vat_rate'], (float) $i[$key]], $credit['items']))
        ->toBe(array_map(static fn (array $i) => [$i['description'], $i['quantity'], $i['vat_rate'], $factor * (float) $i[$key]], $invoice['items']))
        ->and([$credit['total'], $credit['total_without_vat'], $credit['vat_total']])->toEqual([$factor * $invoice['total'], $factor * $invoice['total_without_vat'], $factor * $invoice['vat_total']])
        ->and($this->s['queries']->find($outcome->receipt['document_id'])->totals->total->amount_minor)->toBe($total + 1);
})->with([
    'net prices' => [false, 'line', 'positive'],
    'gross prices' => [true, 'line', 'positive'],
    'gross prices, VAT rounded per rate' => [true, 'document', 'positive'],
    'negative credit notes' => [false, 'line', 'negative'],
]);

it('repeats only lines it can repeat to the cent', function (array $change, bool $ok) {
    $original = array_replace(['id' => 'i1', 'currency' => 'EUR', 'prices_include_vat' => false, 'total' => 123.0, 'total_without_vat' => 100.0, 'vat_total' => 23.0,
        'items' => [['description' => 'Filter', 'quantity' => 1, 'unit' => 'ks', 'unit_price' => 100.0, 'vat_rate' => 23, 'id' => 'x']]], $change);
    $items = InvoiceReversal::items($original, IssuedInvoice::fromApi($original, 'EUR'), 1);

    expect($items)->toBe($ok ? [['description' => 'Filter', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '100.00', 'vat_rate' => '23']] : null);
})->with([
    'numbers for strings' => [[], true],
    'a total one cent off' => [['total' => 123.01], false],
    'the same total, another VAT' => [['total_without_vat' => 99.99, 'vat_total' => 23.01], false],
    'no items' => [['items' => []], false],
    'a price of more decimals' => [['items' => [['description' => 'Filter', 'quantity' => '1', 'unit_price' => '100.001', 'vat_rate' => '23']]], false],
    'a price in the other mode' => [['items' => [['description' => 'Filter', 'quantity' => '1', 'unit_price_gross' => '123.00', 'vat_rate' => '23']]], false],
    'no rate' => [['items' => [['description' => 'Filter', 'quantity' => '1', 'unit_price' => '100.00']]], false],
    'a discount the package does not know' => [['total' => 110.7, 'total_without_vat' => 90.0, 'vat_total' => 20.7], false],
]);

// ---- A person decides ----------------------------------------------------------------------------------------

it('asks a person and writes nothing for a sent invoice it cannot simply take back', function (string $case, string $reason) {
    $invoice = ($this->sent)();
    $finance = [
        'captured' => [efakturaFinancePayment(12300, 'p1')],
        'captured and refunded' => [efakturaFinancePayment(12300, 'p1', refunded: 12300)],
        'pending' => [new PaymentRecord('p1', '', 'card', 'test', EFAKTURA_TEST_SOURCE, 'order', '1001', 12300, 'EUR', 'pending', 0, 0, null)],
        'not all read' => null,
    ];
    $this->s['financeHolder']['finance'] = array_key_exists($case, $finance) ? $finance[$case] : [];
    match ($case) {
        'a payment being posted' => $this->s['intents']->open($this->s['connection'], $invoice['id'], 12300, 'EUR', '2026-12-08', 'fact-1', 'key-1'),
        'part paid in efaktura.sk' => ($this->change)($invoice['id'], ['status' => 'partially_paid']),
        'an unknown status' => ($this->change)($invoice['id'], ['status' => 'disputed']),
        'changed by hand' => ($this->change)($invoice['id'], ['due_date' => '2027-03-01']),
        'lines changed by hand' => ($this->change)($invoice['id'], ['items' => [['unit_price' => '90.00'] + $invoice['items'][0]]]),
        'a credit note made by hand' => ($this->byHand)(['type' => 'credit_note', 'original_invoice_id' => $invoice['id']]),
        'the send failed' => ($this->change)($invoice['id'], ['peppol_status' => 'ERROR']),
        default => null,
    };
    $before = count(($this->credits)());

    $outcome = ($this->cancel)();
    $again = ($this->event)();

    expect($outcome->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => $reason])
        ->and($again->receipt)->toMatchArray(['skipped' => 'decided'])
        ->and(($this->creditPosts)())->toHaveCount($before)
        ->and(DB::table(CreditNotes::TABLE)->count())->toBe(0)
        ->and(($this->meta)())->not->toHaveKey('void')
        ->and(($this->details)())->toMatchArray(['invoice_id' => $invoice['id'], 'reason' => $reason]);
})->with([['captured', 'payment'], ['captured and refunded', 'payment'], ['pending', 'payment_pending'], ['not all read', 'payments_unread'], ['a payment being posted', 'payment'],
    ['part paid in efaktura.sk', 'payment'], ['an unknown status', 'status_unknown'], ['changed by hand', 'changed'], ['lines changed by hand', 'lines'],
    ['a credit note made by hand', 'credit_note'], ['the send failed', 'send_failed']]);

it('does not mind the credit note of another invoice', function () {
    $other = ($this->byHand)([]);
    ($this->byHand)(['type' => 'credit_note', 'original_invoice_id' => $other['id']]);
    $this->content = [];
    ($this->order)(4);
    ($this->event)();

    expect(($this->cancel)()->receipt)->toMatchArray(['credited' => true])
        ->and(($this->credits)())->toHaveCount(2);
});

it('asks a person when the shop says the order is paid, and leaves an invoice paid in efaktura.sk to the refund', function () {
    ($this->setUp)(['paid_statuses' => [3]]);
    $invoice = ($this->sent)();
    $shop = ($this->cancel)(['paymentStatus' => 3]);
    ($this->order)(4);
    ($this->event)();
    ($this->change)($invoice['id'], ['status' => 'paid']);

    expect($shop->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'payment'])
        ->and(($this->cancel)()->receipt)->toMatchArray(['skipped' => 'paid'])
        ->and(($this->credits)())->toBe([]);
});

it('never credits the invoice a capture issued, though efaktura.sk still shows it unpaid', function () {
    ($this->setUp)([], ['invoice' => ['trigger' => 'on_payment']]);
    ($this->order)(4);
    ($this->capture)();

    expect(($this->invoice)()['status'])->toBe('issued')
        ->and(($this->cancel)()->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'payment'])
        ->and(($this->credits)())->toBe([]);
});

it('asks a person when a refund of the invoice was credited in part, or refused and to be tried again', function (string $status) {
    $invoice = ($this->sent)();
    $part = new RefundPart(EFAKTURA_TEST_SOURCE, '1001', new Money(1000, 'EUR'), new DateTimeImmutable('2026-12-08'), 'refund-1', null, 'e1');
    [$row] = $this->s['creditNotes']->reserve($this->s['connection'], $part, $invoice['id'], 12300, static fn () => []);

    if ($status === CreditNotes::FAILED) {
        $this->s['creditNotes']->failed($row);
    }

    expect(($this->cancel)()->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'credit_note'])
        ->and(($this->credits)())->toBe([]);
})->with([CreditNotes::PENDING, CreditNotes::FAILED]);

it('asks a person in the review mode, for a deleted order and for one a person decided before', function (string $case) {
    ($this->setUp)($case === 'review' ? ['cancel_mode' => 'review'] : []);
    ($this->sent)();

    if ($case === 'decided') {
        $this->s['orderRefs']->update($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001', ['cancel_review' => 'CANCEL_SENT_INVOICE']);
    }

    expect(($this->cancel)($case === 'deleted' ? ['deleted' => true] : [])->receipt)
        ->toMatchArray($case === 'decided' ? ['skipped' => 'decided'] : ['review' => 'CANCEL_SENT_INVOICE'])
        ->and(($this->credits)())->toBe([]);
})->with(['review', 'deleted', 'decided']);

it('asks a person when efaktura.sk refuses the credit note, and gives the invoice free', function () {
    ($this->sent)();
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_REFUSED'), 'POST', 'invoices');

    $outcome = ($this->cancel)();

    expect($outcome->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'refused'])
        ->and(($this->details)()['code'])->toBe('CREDIT_NOTE_REFUSED')
        ->and(($this->meta)())->not->toHaveKey('void')
        ->and(DB::table(CreditNotes::TABLE)->value('status'))->toBe(CreditNotes::FAILED);
});

it('does not send a credit note efaktura.sk issued with another VAT than the invoice', function () {
    ($this->sent)(['lines' => [efakturaLine(['unit' => 10, 'quantity' => '1']), efakturaLine(['lineKey' => 'l2', 'unit' => 10, 'quantity' => '1'])], 'total' => 24]);
    // VAT per line (2 × 0.02) for the invoice, per rate (0.05) for the credit note.
    $this->fake->switch('vat_rounding', 'document');
    $outcome = ($this->cancel)();
    $credit = ($this->credits)()[0];

    expect($outcome->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'total_mismatch'])
        ->and(($this->details)()['credit_note_id'])->toBe($credit['id'])
        ->and($this->fake->invoice($credit['id'])['peppol_status'])->toBe('not_sent')
        ->and(($this->event)()->receipt)->toMatchArray(['skipped' => 'invoice_credited'])
        ->and(($this->credits)())->toHaveCount(1);
});

// ---- The send of the invoice --------------------------------------------------------------------------------

it('waits for a Peppol send on its way and credits the invoice once it is SENT', function () {
    $this->fake->switch('peppol_settle_seconds', 600);
    $invoice = ($this->sent)();

    $waits = ($this->cancel)();
    $claimed = isset(($this->meta)()['void']);
    $reviews = ($this->open)();
    efakturaTravel($this->fake, 700);
    $credited = ($this->event)();

    expect([$waits->kind, $waits->code])->toBe([DeliveryOutcome::PARKED, 'AWAITING_SENT'])
        ->and(json_encode($waits->wakeOn))->toContain($invoice['id'])
        ->and($claimed)->toBeFalse()
        ->and($reviews)->toBe([])
        ->and($credited->receipt)->toMatchArray(['credited' => true])
        ->and(($this->credits)())->toHaveCount(1);
});

it('finds out first whether a send without an answer arrived, then credits', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'peppol/send/*');
    ($this->sent)();

    $early = ($this->cancel)();
    efakturaTravel($this->fake, 400);
    $late = ($this->event)();

    expect($early->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($late->receipt)->toMatchArray(['credited' => true])
        ->and(($this->meta)())->toMatchArray(['sent' => true])->not->toHaveKey('sending')
        // One send of the invoice, one of the credit note.
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(2);
});

it('leaves an invoice someone sent by hand in efaktura.sk to a person', function () {
    $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');
    $invoice = ($this->sent)();
    efakturaTravel($this->fake, 60);
    ($this->change)($invoice['id'], ['peppol_status' => 'SENT']);

    expect(($this->cancel)()->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'sent_elsewhere'])
        ->and(($this->credits)())->toBe([]);
});

it('issues no credit note outside the send window and holds nothing meanwhile', function () {
    ($this->sent)();
    efakturaFreeze($this->fake, '2026-12-08T22:45:00Z'); // 23:45 in Bratislava

    $late = ($this->cancel)();
    $claimed = isset(($this->meta)()['void']);
    efakturaFreeze($this->fake, '2026-12-08T23:10:00Z');

    expect($late->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($claimed)->toBeFalse()
        ->and(($this->event)()->receipt)->toMatchArray(['credited' => true])
        ->and(($this->credits)()[0]['issue_date'])->toBe('2026-12-09');
});

// ---- Lost answers -------------------------------------------------------------------------------------------

it('brings a credit note whose answer was lost to its end, though the order is active again', function () {
    ($this->sent)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');

    $lost = ($this->cancel)();
    $payment = ($this->capture)();
    efakturaTravel($this->fake, 600);
    ($this->order)(4);
    $found = ($this->event)();
    $again = ($this->event)();
    $posts = ($this->creditPosts)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($payment->kind)->toBe(DeliveryOutcome::RETRY)
        ->and(($this->credits)())->toHaveCount(1)
        ->and([$posts[1]->idempotencyKey, $posts[1]->body])->toBe([$posts[0]->idempotencyKey, $posts[0]->body])
        ->and($found->receipt)->toMatchArray(['skipped' => 'invoice_credited', 'review' => 'CANCELLED_INVOICE_NEEDED'])
        ->and($again->receipt)->toBe(['order_local_id' => '1001', 'invoice_id' => ($this->invoice)()['id'], 'skipped' => 'invoice_credited'])
        ->and($this->fake->invoice(($this->credits)()[0]['id'])['peppol_status'])->not->toBe('not_sent')
        ->and($this->fake->calls('POST', 'invoices/*/payments'))->toBe([]);
});

it('looks for the credit note once its key is no longer kept, and asks a person when there is none', function (bool $landed) {
    ($this->sent)();
    $this->fake->inject($landed ? Fault::timeoutAfterWrite() : Fault::serverError(502, 'BAD_GATEWAY'), 'POST', 'invoices');
    ($this->cancel)();
    efakturaTravel($this->fake, 25 * 3600);

    $outcome = ($this->event)();

    expect($outcome->receipt)->toMatchArray($landed ? ['credited' => true] : ['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'credit_unclear'])
        ->and(($this->credits)())->toHaveCount($landed ? 1 : 0)
        ->and(($this->creditPosts)())->toHaveCount(1)
        // Either way the invoice stays closed: money that comes is a person's to settle.
        ->and(($this->capture)()->receipt)->toMatchArray(['review' => 'CANCELLED_INVOICE_NEEDED'])
        ->and(($this->event)()->receipt)->toMatchArray(['skipped' => 'invoice_credited']);
})->with(['it landed' => true, 'it did not' => false]);

it('starts over after a create proven not sent, with every check again', function (bool $paid) {
    ($this->sent)();
    $this->fake->inject(Fault::rateLimited(), 'POST', 'invoices');
    $limited = ($this->cancel)();
    $claimed = isset(($this->meta)()['void']);
    efakturaTravel($this->fake, 60);
    $this->s['financeHolder']['finance'] = $paid ? [efakturaFinancePayment(12300, 'p1')] : [];

    expect($limited->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($claimed)->toBeFalse()
        ->and(($this->event)()->receipt)->toMatchArray($paid ? ['reason' => 'payment'] : ['credited' => true])
        ->and(($this->credits)())->toHaveCount($paid ? 0 : 1);
})->with(['paid meanwhile' => true, 'still unpaid' => false]);

it('sends no request a crashed run reserved but never sent: every check runs again', function () {
    $invoice = ($this->sent)();
    $s = $this->s;
    $ref = SentInvoiceCredits::ref($invoice['id']);
    $s['orderRefs']->claimCredit($s['connection'], EFAKTURA_TEST_SOURCE, '1001', 'crashed', $s['clock']->now(), $s['clock']->now());
    $s['creditNotes']->reserve($s['connection'], new RefundPart(EFAKTURA_TEST_SOURCE, '1001', new Money(12300, 'EUR'), $s['clock']->now(), $ref, null, '', cancellation: true), $invoice['id'], 12300,
        static fn () => ['type' => 'credit_note', 'stale' => true]);
    ($this->order)(5);

    $first = ($this->event)();
    $second = ($this->event)();

    expect($first->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($second->receipt)->toMatchArray(['credited' => true])
        ->and(($this->creditPosts)())->toHaveCount(1)
        ->and(($this->creditPosts)()[0]->body)->not->toHaveKey('stale')
        ->and(($this->creditPosts)()[0]->idempotencyKey)->toBe(substr(hash('sha256', CreditNoteIssuer::cancellationKey($s['connection'], $invoice['id'], 2)), 0, 8));
});

it('waits for the claim of another run and takes over only a stale one', function () {
    ($this->sent)();
    $s = $this->s;
    $s['orderRefs']->claimCredit($s['connection'], EFAKTURA_TEST_SOURCE, '1001', 'other', $s['clock']->now(), $s['clock']->now());

    $early = ($this->cancel)();
    $held = ($this->meta)()['void']['token'];
    efakturaTravel($this->fake, 600);

    expect($early->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($held)->toBe('other')
        ->and(($this->event)()->receipt)->toMatchArray(['credited' => true])
        ->and(($this->meta)()['void'])->toMatchArray(['state' => 'done', 'by' => 'credit_note', 'settled' => true, 'credit_note' => ($this->credits)()[0]['id']])->not->toHaveKey('token');
});

it('tries only the Peppol send again when the credit note is issued but not sent', function () {
    ($this->sent)();
    $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');

    $limited = ($this->cancel)();
    $payment = ($this->capture)();
    efakturaTravel($this->fake, 60);
    $sent = ($this->event)();

    expect($limited->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($payment->receipt)->toMatchArray(['skipped' => 'invoice_credited', 'review' => 'CANCELLED_INVOICE_NEEDED'])
        ->and($sent->receipt)->toMatchArray(['credited' => true, 'sent' => 'queued'])
        ->and(($this->creditPosts)())->toHaveCount(1);
});

it('tells a person once when the credit note missed its send day', function () {
    efakturaFreeze($this->fake, '2027-01-05T10:00:00Z');
    ($this->sent)();
    $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');
    ($this->cancel)();
    efakturaTravel($this->fake, 86400);

    $missed = ($this->event)();

    expect($missed->receipt)->toMatchArray(['review' => 'SEND_DAY_MISSED'])
        ->and(($this->event)()->receipt)->toMatchArray(['skipped' => 'invoice_credited'])
        ->and(($this->credits)())->toHaveCount(1);
});

// ---- Races --------------------------------------------------------------------------------------------------

it('lets neither a payment nor a refund of the invoice through while it is being credited', function () {
    ($this->sent)();
    ($this->order)(5);
    $s = $this->s;
    $refused = null;
    $refund = null;

    $receipt = ($this->cancelWith)(function () use ($s, &$refused, &$refund): void {
        try {
            $s['poster']->post($s['connection'], efakturaOrder(), $s['orderRefs']->invoice($s['connection'], efakturaOrder()), Capture::fromEvent(efakturaCaptured())[0], $s['client']);
        } catch (Transient $e) {
            $refused = $e->getMessage();
        }

        $refund = ($this->refund)(['amount' => 1000]);
    });

    expect($receipt)->toMatchArray(['credited' => true])
        ->and($refused)->toContain('being cancelled')
        ->and($refund->kind)->toBe(DeliveryOutcome::RETRY)
        ->and(($this->refund)(['amount' => 1000])->receipt)->toMatchArray(['skipped' => 'invoice_credited'])
        ->and($this->fake->calls('POST', 'invoices/*/payments'))->toBe([])
        ->and(($this->credits)())->toHaveCount(1);
});

it('stops when a refund reserved its part of the invoice first', function () {
    $invoice = ($this->sent)();
    ($this->order)(5);
    $s = $this->s;

    $receipt = ($this->cancelWith)(static function () use ($s, $invoice): void {
        $s['creditNotes']->reserve($s['connection'], new RefundPart(EFAKTURA_TEST_SOURCE, '1001', new Money(1, 'EUR'), $s['clock']->now(), 'refund-1', null, 'e1'), $invoice['id'], 12300, static fn () => []);
    });

    expect($receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'credit_note'])
        ->and(($this->credits)())->toBe([])
        ->and(($this->meta)())->not->toHaveKey('void');
});

it('keeps a refund credit note that may have landed while the invoice is claimed: one credit note, not two', function () {
    ($this->sent)();
    $s = $this->s;
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->refund)(['amount' => 1000]);
    efakturaTravel($this->fake, 600);
    $s['orderRefs']->claimCredit($s['connection'], EFAKTURA_TEST_SOURCE, '1001', 'other', $s['clock']->now(), $s['clock']->now());
    ($this->refund)(['amount' => 1000]);
    $s['orderRefs']->releaseVoid($s['connection'], EFAKTURA_TEST_SOURCE, '1001', 'other');
    ($this->refund)(['amount' => 1000]);

    expect(($this->credits)())->toHaveCount(1)
        ->and(DB::table(CreditNotes::TABLE)->get(['attempt', 'status'])->map(static fn ($r) => (array) $r)->all())->toBe([['attempt' => 1, 'status' => CreditNotes::CREATED]]);
});

it('sends nothing once another run took its claim over', function () {
    ($this->sent)();
    ($this->order)(5);

    $run = fn () => ($this->cancelWith)(function (): void {
        $this->s['orderRefs']->update($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001', ['void' => ['state' => 'pending', 'by' => 'credit_note', 'token' => 'other', 'at' => '2026-12-08T10:00:00+00:00']]);
    });

    expect($run)->toThrow(Transient::class, 'not sent')
        ->and(($this->creditPosts)())->toBe([])
        ->and(($this->meta)()['void']['token'])->toBe('other');
});

it('credits nothing when the order is taken back right before, and decides the next cancellation anew', function () {
    ($this->sent)();
    $s = $this->s;
    // The event read the order as cancelled; the shop has it active again by now.
    $restored = (new OrderCancellations($s['orderRefs'], $s['reviews'], $s['voider'], $s['sentCredits'], $s['settings'], $s['cancellationStart']))->cancelled($s['connection'], EFAKTURA_TEST_SOURCE, '1001', $s['client'], true);

    expect($restored)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'order_restored'])
        ->and(($this->credits)())->toBe([])
        ->and(($this->cancel)()->receipt)->toMatchArray(['credited' => true]);
});

// ---- Cancelled before the update ----------------------------------------------------------------------------

it('asks a person once about the sent invoice of an order that may have been cancelled before the update', function (bool $stored) {
    ($this->sent)();
    ($this->old)();
    $stored || efakturaCancellationStart(null);

    ($this->askedOnce)(($this->cancel)());
})->with(['cancelled long ago, edited now' => true, 'no start stored' => false]);

it('asks about an old cancelled order once its invoice send is settled', function (string $case) {
    $case === 'on its way' ? $this->fake->switch('peppol_settle_seconds', 7500) : $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'peppol/send/*');
    ($this->sent)();
    $first = $case === 'lost answer' ? ($this->cancel)() : null;
    ($this->old)();
    $first ??= ($this->cancel)();
    $reviews = ($this->open)();
    efakturaTravel($this->fake, 600);

    expect($first->kind)->toBe($case === 'on its way' ? DeliveryOutcome::PARKED : DeliveryOutcome::RETRY)
        ->and($reviews)->toBe([]);
    ($this->askedOnce)(($this->event)());
    expect($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1);
})->with(['on its way', 'lost answer']);

it('asks about an old cancelled order when the send window opens', function () {
    ($this->sent)();
    ($this->old)();
    efakturaFreeze($this->fake, '2026-12-08T22:45:00Z'); // 23:45 in Bratislava
    $late = ($this->cancel)();
    efakturaFreeze($this->fake, '2026-12-08T23:10:00Z');

    expect($late->kind)->toBe(DeliveryOutcome::RETRY);
    ($this->askedOnce)(($this->event)());
});

it('asks about an old cancelled order when a credit note proven not sent starts over', function () {
    ($this->sent)();
    $this->fake->inject(Fault::rateLimited(), 'POST', 'invoices');
    $limited = ($this->cancel)();
    ($this->old)();

    expect($limited->kind)->toBe(DeliveryOutcome::RETRY);
    ($this->askedOnce)(($this->event)(), 1);
});

it('asks about an old cancelled order when a run crashed before it sent anything', function (bool $reserved) {
    $invoice = ($this->sent)();
    $s = $this->s;
    $s['orderRefs']->claimCredit($s['connection'], EFAKTURA_TEST_SOURCE, '1001', 'crashed', $s['clock']->now(), $s['clock']->now());
    $reserved && $s['creditNotes']->reserve($s['connection'], new RefundPart(EFAKTURA_TEST_SOURCE, '1001', new Money(12300, 'EUR'), $s['clock']->now(), SentInvoiceCredits::ref($invoice['id']),
        null, '', cancellation: true), $invoice['id'], 12300, static fn () => ['type' => 'credit_note']);
    ($this->old)();
    $outcome = ($this->cancel)();

    if ($reserved) {
        expect($outcome->kind)->toBe(DeliveryOutcome::RETRY); // gives the reserved request up first
        $outcome = ($this->event)();
    }

    ($this->askedOnce)($outcome);
})->with(['the request was reserved' => true, 'only the claim was taken' => false]);

it('finishes a credit note that began, though the order is not known to be cancelled after the update', function (string $case) {
    $invoice = ($this->sent)();
    match ($case) {
        'issued, answer lost' => $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices'),
        'issued, its key no longer kept' => $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices'),
        'issued, not sent' => $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*'),
    };
    $first = ($this->cancel)();
    ($this->old)();
    $case === 'issued, its key no longer kept' && efakturaTravel($this->fake, 25 * 3600);
    $outcome = ($this->event)();
    $credits = ($this->credits)();

    expect($first->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($outcome->receipt)->toMatchArray(['credited' => true, 'sent' => 'queued'])
        ->and($credits)->toHaveCount(1)
        ->and($credits[0]['original_invoice_id'])->toBe($invoice['id'])
        ->and($this->fake->invoice($credits[0]['id'])['peppol_status'])->not->toBe('not_sent')
        ->and(($this->meta)()['void'])->toMatchArray(['state' => 'done', 'settled' => true, 'credit_note' => $credits[0]['id']])
        ->and(($this->open)())->toBe([])
        ->and(($this->event)()->receipt)->toMatchArray(['skipped' => 'invoice_credited']);
})->with(['issued, answer lost', 'issued, its key no longer kept', 'issued, not sent']);

it('credits by itself for an old order it saw open after the start', function (string $seen) {
    ($this->sent)();
    ($this->old)();
    $first = null;

    if ($seen === 'right before the credit note') {
        // The event read the order as cancelled; the shop has it active again by now.
        $s = $this->s;
        $first = (new OrderCancellations($s['orderRefs'], $s['reviews'], $s['voider'], $s['sentCredits'], $s['settings'], $s['cancellationStart']))
            ->cancelled($s['connection'], EFAKTURA_TEST_SOURCE, '1001', $s['client'], true);
    } else {
        $seen === 'taken back after the review' && $first = ($this->cancel)()->receipt;
        ($this->order)(4);
        ($this->event)();
    }

    $kept = ($this->meta)()['seen_open'] ?? null;
    efakturaTravel($this->fake, 60);

    expect($first['reason'] ?? null)->toBe(['at an event' => null, 'taken back after the review' => 'cancelled_before_update', 'right before the credit note' => 'order_restored'][$seen])
        ->and($kept['status'] ?? null)->toBe(4)
        ->and(($this->cancel)()->receipt)->toMatchArray(['credited' => true, 'sent' => 'queued'])
        ->and(($this->credits)())->toHaveCount(1);
})->with(['at an event', 'taken back after the review', 'right before the credit note']);

it('credits by itself for an order created after the start', function () {
    efakturaCancellationStart('2026-12-08 08:59:59');
    ($this->sent)(['createdAt' => '2026-12-08T09:00:00.000Z']);

    expect(($this->meta)())->not->toHaveKey('seen_open')
        ->and(($this->cancel)()->receipt)->toMatchArray(['credited' => true]);
});

it('tells the more telling reason of an old cancelled order with a sent invoice first', function () {
    ($this->sent)();
    ($this->old)();
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(12300, 'p1')];

    expect(($this->cancel)()->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'payment'])
        ->and(($this->credits)())->toBe([]);
});
