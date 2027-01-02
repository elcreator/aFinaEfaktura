<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * EF15: a cancelled order cancels its invoice (storno) when it is unpaid and was never sent through Peppol; everything
 * else stops for a person.
 */

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Exceptions\InDoubt;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Export\Capture;
use Elcreator\aFinaEfaktura\Http\Download;
use Elcreator\aFinaEfaktura\Payments\PaymentIntents;
use Elcreator\aFinaEfaktura\Peppol\NoRecipientActions;
use Elcreator\aFinaEfaktura\Peppol\PeppolSender;
use Elcreator\aFinaEfaktura\Peppol\PeppolStatus;
use Elcreator\aFinaEfaktura\Peppol\PreflightResult;
use Elcreator\aFinaEfaktura\Peppol\Transport;
use Elcreator\aFinaEfaktura\Refunds\InvoiceVoider;
use Elcreator\aFinaEfaktura\Refunds\OrderCancellations;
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
    $this->order = fn (array $o = []) => $this->s['orders']->put(efakturaOrder($o));
    $this->event = fn () => $this->s['delivery']->order($this->s['connection']->id(), new IntegrationEvent(Str::uuid()->toString(), 'OrderUpdated', 1,
        EFAKTURA_TEST_SOURCE, 'order', '1001', null, '2026-12-08T10:00:00.000Z', '2026-12-08T10:00:00.000Z', Str::uuid()->toString(), null, ['environment' => 'test']));
    // The order is supplied on account: its invoice is issued, the Peppol send is turned away by the rate limit.
    $this->unsent = function (): array {
        ($this->order)(['status' => 4]);
        $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');
        ($this->event)();
        efakturaTravel($this->fake, 60);

        return ($this->invoice)();
    };
    $this->cancel = function (array $order = []): DeliveryOutcome {
        ($this->order)($order + ['status' => 5]);

        return ($this->event)();
    };
    $this->invoice = fn (): array => array_values(array_filter($this->fake->invoices(), static fn (array $i) => $i['type'] === 'invoice'))[0];
    $this->meta = fn (): array => $this->s['orderRefs']->metadataFor($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001');
    $this->lifecycle = fn (): ?string => $this->s['queries']->find(($this->meta)()['document_id'])->status(DocumentStatus::LIFECYCLE);
    $this->patches = fn (): int => count($this->fake->calls('PATCH'));
    $this->open = fn (): array => DB::table('efaktura_reviews')->where('open_marker', true)->orderBy('id')->pluck('code')->all();
    $this->details = fn (string $code = 'CANCEL_UNSENT_INVOICE'): array => (array) json_decode((string) DB::table('efaktura_reviews')->where('code', $code)->orderByDesc('id')->value('details'), true);
    // Cancels with $hook run at the last moment before the storno is written.
    $this->cancelWith = function (Closure $hook): array {
        $s = $this->s;
        $voider = new InvoiceVoider($s['runner'], $s['orderRefs'], $s['reader'], $s['issuer'], $s['recorder'], $s['transport'], $s['intents'], $s['creditNotes'], $s['reviews'], $s['settings'],
            $s['clock'], static function (OrderSnapshot $order) use ($hook): array {
                $hook();

                return [];
            }, $s['cancellationStart']);

        return (new OrderCancellations($s['orderRefs'], $s['reviews'], $voider, $s['sentCredits'], $s['settings'], $s['cancellationStart']))->cancelled($s['connection'], EFAKTURA_TEST_SOURCE, '1001', $s['client'], true);
    };
});

it('cancels the unpaid, unsent invoice of a cancelled order once, in efaktura.sk and in aFina', function () {
    $invoice = ($this->unsent)();

    $first = ($this->cancel)();
    $again = ($this->event)();

    expect($first->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($first->receipt)->toMatchArray(['order_local_id' => '1001', 'invoice_id' => $invoice['id'], 'cancelled' => true])
        ->and($again->receipt)->toMatchArray(['skipped' => 'invoice_cancelled'])
        ->and(($this->invoice)()['status'])->toBe('cancelled')
        ->and(($this->patches)())->toBe(1)
        ->and(($this->lifecycle)())->toBe(DocumentStatus::CANCELLED)
        ->and(($this->meta)()['void']['state'])->toBe('done')
        ->and(($this->open)())->toBe([])
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1);
});

it('cancels an invoice that never was for Peppol', function () {
    ($this->setUp)([], ['invoice' => ['scope' => 'all', 'trigger' => 'on_status', 'supply_statuses' => ['4'], 'delivery_date' => 'trigger_date']]);
    $this->fake->inject(Fault::error(404, 'NOT_FOUND'), 'GET', 'invoices/*/pdf', 2);
    ($this->order)(['status' => 4, 'customer' => efakturaPerson()]);
    ($this->event)();

    expect(($this->cancel)(['customer' => efakturaPerson()])->receipt)->toMatchArray(['cancelled' => true])
        ->and(($this->lifecycle)())->toBe(DocumentStatus::CANCELLED)
        ->and($this->fake->calls('GET', 'peppol/status/*'))->toBe([]);

    // The PDF was not there at the issue: its job ends quietly, however late it runs.
    efakturaTravel($this->fake, 3 * 86400);

    expect(efakturaRunOriginalJob($this->s)->result ?? null)->toBe(['original' => 'invoice_cancelled'])
        ->and(($this->open)())->toBe([]);
});

it('takes the cancelled status from the order source: 9 of sCommerce by default, none of another shop', function (string $source, mixed $configured, int $status, bool $cancelled) {
    $config = require efakturaPath('config/aFinaEfaktura.php');
    $package = $configured === 'default' ? $config : aFinaEfakturaServiceProvider::mergeConfig($config, ['orders' => ['cancelled_statuses' => $configured]]);
    $reader = new \Elcreator\aFinaEfaktura\Orders\OrderReader(static fn () => null, new \Elcreator\aFinaEfaktura\Support\Settings($package));

    expect($reader->state($this->s['connection'], efakturaOrder(['source' => $source, 'status' => $status])))->toBe($cancelled ? ['cancelled'] : []);
})->with([
    'sCommerce, cancelled' => ['scommerce', 'default', 9, true],
    'sCommerce, another status' => ['scommerce', 'default', 8, false],
    'another shop' => ['demo-shop', 'default', 9, false],
    'the own list of the shop wins' => ['scommerce', [5], 9, false],
    'the own code of the shop' => ['demo-shop', [5], 5, true],
    'an empty published list stays none' => ['scommerce', [], 9, false],
    'lists by source' => ['demo-shop', ['demo-shop' => [7]], 7, true],
]);

it('counts every sCommerce payment status but pending, failed, canceled, rejected and expired as money', function () {
    $reader = new \Elcreator\aFinaEfaktura\Orders\OrderReader(static fn () => null, new \Elcreator\aFinaEfaktura\Support\Settings(require efakturaPath('config/aFinaEfaktura.php')));
    $free = fn (string $source) => array_values(array_filter(range(0, 13), fn (int $status) => !$reader->paid($this->s['connection'], efakturaOrder(['source' => $source, 'paymentStatus' => $status]))));

    expect($free('scommerce'))->toBe([0, 4, 9, 10, 13])
        ->and($free('demo-shop'))->toBe(range(0, 13));
});

it('is on by default, and asks a person for any mode but auto', function (array $orders, bool $auto) {
    ($this->setUp)($orders);
    ($this->unsent)();
    $outcome = ($this->cancel)();

    expect(($this->patches)())->toBe($auto ? 1 : 0)
        ->and(($this->invoice)()['status'])->toBe($auto ? 'cancelled' : 'issued')
        ->and(($outcome->receipt['review'] ?? null))->toBe($auto ? null : 'CANCEL_UNSENT_INVOICE');
})->with(['default' => [[], true], 'review' => [['cancel_mode' => 'review'], false], 'a typo' => [['cancel_mode' => 'Auto '], false]]);

// ---- What stops it ------------------------------------------------------------------------------------------

it('asks a person and writes nothing while money came for the order or is on its way', function (string $case, string $reason) {
    ($this->unsent)();
    $this->s['financeHolder']['finance'] = match ($case) {
        'captured' => [efakturaFinancePayment(12300, 'p1')],
        'partly captured' => [efakturaFinancePayment(100, 'p1')],
        'captured and refunded' => [efakturaFinancePayment(12300, 'p1', refunded: 12300)],
        'pending' => [new PaymentRecord('p1', '', 'card', 'test', EFAKTURA_TEST_SOURCE, 'order', '1001', 12300, 'EUR', 'pending', 0, 0, null)],
        'not all read' => null,
    };

    $outcome = ($this->cancel)();
    $again = ($this->event)();

    expect($outcome->receipt)->toMatchArray(['review' => 'CANCEL_UNSENT_INVOICE', 'reason' => $reason])
        ->and($again->receipt)->toMatchArray(['skipped' => 'decided'])
        ->and(($this->patches)())->toBe(0)
        ->and(($this->meta)())->not->toHaveKey('void')
        ->and(($this->lifecycle)())->toBe(DocumentStatus::ISSUED);
})->with([['captured', 'payment'], ['partly captured', 'payment'], ['captured and refunded', 'payment'], ['pending', 'payment_pending'], ['not all read', 'payments_unread']]);

it('cancels when the only payment of the order failed', function () {
    ($this->unsent)();
    $this->s['financeHolder']['finance'] = [new PaymentRecord('p1', '', 'card', 'test', EFAKTURA_TEST_SOURCE, 'order', '1001', 12300, 'EUR', 'failed', 0, 0, null)];

    expect(($this->cancel)()->receipt)->toMatchArray(['cancelled' => true]);
});

it('asks a person when the shop itself says the order is paid', function () {
    ($this->setUp)(['paid_statuses' => [EFAKTURA_TEST_SOURCE => [3]]]);
    ($this->unsent)();

    expect(($this->cancel)(['paymentStatus' => 3])->receipt)->toMatchArray(['review' => 'CANCEL_UNSENT_INVOICE', 'reason' => 'payment'])
        ->and(($this->patches)())->toBe(0);
});

it('never cancels the invoice a capture issued, though efaktura.sk still shows it unpaid', function () {
    ($this->setUp)([], ['invoice' => ['trigger' => 'on_payment']]);
    ($this->order)();
    $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');
    $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
    efakturaTravel($this->fake, 60);

    expect(($this->invoice)()['status'])->toBe('issued')
        ->and(($this->cancel)()->receipt)->toMatchArray(['review' => 'CANCEL_UNSENT_INVOICE', 'reason' => 'payment'])
        ->and(($this->patches)())->toBe(0);
});

it('asks a person about a part payment recorded in efaktura.sk', function () {
    $invoice = ($this->unsent)();
    efakturaFake($this->fake, 'POST', 'invoices/' . $invoice['id'] . '/payments', ['amount' => '1.00', 'payment_date' => '2026-12-08']);

    expect(($this->invoice)()['status'])->toBe('partially_paid')
        ->and(($this->cancel)()->receipt)->toMatchArray(['review' => 'CANCEL_UNSENT_INVOICE', 'reason' => 'payment'])
        ->and(($this->patches)())->toBe(0);
});

it('asks a person about an invoice changed by hand, naming the fields', function () {
    $invoice = ($this->unsent)();
    $this->fake->state()->organizations[FakeEfaktura::ORG]['invoices'][$invoice['id']]['total'] = 123.01;
    $this->fake->state()->organizations[FakeEfaktura::ORG]['invoices'][$invoice['id']]['due_date'] = '2027-01-31';

    expect(($this->cancel)()->receipt)->toMatchArray(['reason' => 'changed'])
        ->and(($this->details)()['fields'])->toBe(['total', 'due_date'])
        ->and(($this->patches)())->toBe(0);
});

it('asks a person when efaktura.sk refuses the storno, and gives the claim back', function () {
    ($this->unsent)();
    $this->fake->inject(Fault::error(422, 'PERIOD_LOCKED'), 'PATCH', 'invoices/*/status');

    $outcome = ($this->cancel)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toMatchArray(['review' => 'CANCEL_UNSENT_INVOICE', 'reason' => 'refused'])
        ->and(($this->details)()['code'])->toBe('PERIOD_LOCKED')
        ->and(($this->meta)())->not->toHaveKey('void');
});

it('tries again after a rate limit or when efaktura.sk was not reached, instead of asking', function (bool $limit) {
    ($this->unsent)();
    $this->fake->inject($limit ? Fault::rateLimited() : Fault::timeout(), 'PATCH', 'invoices/*/status');

    $limited = ($this->cancel)();
    $released = ($this->meta)();
    efakturaTravel($this->fake, 60);

    expect($limited->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($released)->not->toHaveKey('void')
        ->and(($this->event)()->receipt)->toMatchArray(['cancelled' => true])
        ->and(($this->open)())->toBe([]);
})->with(['rate limit' => true, 'no connection' => false]);

it('never cancels for an order deleted or gone: a person decides', function (string $case) {
    ($this->unsent)();

    if ($case === 'deleted') {
        $outcome = ($this->cancel)(['deleted' => true]);
    } else {
        unset($this->s['orders']->orders['1001']);
        $outcome = ($this->event)();
    }

    expect($outcome->receipt)->toMatchArray(['review' => 'CANCEL_UNSENT_INVOICE'])
        ->and(($this->patches)())->toBe(0);
})->with(['deleted', 'gone']);

it('never cancels an invoice handed to Peppol: it is credited (CancelSentInvoiceTest)', function () {
    ($this->order)(['status' => 4]);
    ($this->event)();

    expect(($this->cancel)()->receipt)->toMatchArray(['credited' => true])
        ->and(($this->patches)())->toBe(0);
});

it('leaves an invoice handed over on the alternative path, or refused by Peppol for its buyer, to a person', function (string $reason) {
    ($this->unsent)();
    $this->s['orderRefs']->update($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001', $reason === 'handed_over'
        ? ['delivery_path' => 'alternative'] : ['send_refused' => ['document_id' => ($this->meta)()['document_id']]]);

    expect(($this->cancel)()->receipt)->toMatchArray(['review' => 'CANCEL_UNSENT_INVOICE', 'reason' => $reason])
        ->and(($this->patches)())->toBe(0);
})->with(['handed_over', 'send_refused']);

// ---- Cancelled before the update ----------------------------------------------------------------------------

// The order is of 09:00 and its invoice of 10:00; the next event comes at 12:01 (UTC).
it('asks a person once about an order that may have been cancelled before the update', function (?string $start, array $order) {
    ($this->unsent)();
    efakturaCancellationStart($start);
    efakturaTravel($this->fake, 7200);

    $edited = ($this->cancel)($order);
    $again = ($this->event)();
    $this->s['reviews']->dismiss((int) $edited->receipt['review_id'], 'manager:1', 'kept');
    $later = ($this->event)();

    expect($edited->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($edited->receipt)->toMatchArray(['review' => 'CANCEL_UNSENT_INVOICE', 'reason' => 'cancelled_before_update'])
        ->and(($this->details)()['reason'])->toBe('cancelled_before_update')
        ->and([$again->receipt['skipped'], $later->receipt['skipped']])->toBe(['decided', 'decided'])
        ->and(DB::table('efaktura_reviews')->count())->toBe(1)
        ->and(($this->patches)())->toBe(0)
        ->and(($this->meta)())->not->toHaveKey('void')
        ->and(($this->invoice)()['status'])->toBe('issued');
})->with([
    'cancelled long ago, edited now' => ['2026-12-08 11:00:00', []],
    'no start stored' => [null, []],
    'no start stored, a new order' => [null, ['createdAt' => '2026-12-08T09:30:00Z']],
    'created before the start in another time zone' => ['2026-12-08 09:15:00', ['createdAt' => '2026-12-08T10:00:00+01:00']],
    'a creation time without a zone' => ['2026-12-08 08:00:00', ['createdAt' => '2026-12-08T09:30:00']],
    // The kernel's answer for an order stored without one.
    'a creation time younger than the invoice' => ['2026-12-08 11:00:00', ['createdAt' => '2026-12-08T12:01:00.000Z']],
]);

it('cancels for an order created after the start, by the clock of UTC', function (string $start, string $created) {
    ($this->unsent)();
    // Only the order's own time is left as a proof.
    $this->s['orderRefs']->update($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001', ['seen_open' => null]);
    efakturaCancellationStart($start);

    expect(($this->cancel)(['createdAt' => $created])->receipt)->toMatchArray(['cancelled' => true]);
})->with([
    'UTC' => ['2026-12-08 08:59:59', '2026-12-08T09:00:00.000Z'],
    'another zone' => ['2026-12-08 08:59:59', '2026-12-08T04:00:00-05:00'],
]);

it('cancels for an old order it saw open after the start, in either mode', function (string $mode) {
    ($this->setUp)(['cancel_mode' => $mode]);
    ($this->unsent)();
    efakturaCancellationStart('2026-12-08 11:00:00');
    efakturaTravel($this->fake, 7200);
    $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');
    ($this->order)(['status' => 4]);
    ($this->event)();
    $seen = ($this->meta)()['seen_open'] ?? null;
    efakturaTravel($this->fake, 60);
    ($this->setUp)(['cancel_mode' => 'auto']);

    expect($seen)->toBe(['at' => '2026-12-08T12:01:00+00:00', 'status' => 4])
        ->and(($this->cancel)()->receipt)->toMatchArray(['cancelled' => true]);
})->with(['auto', 'review']);

it('cancels for an old order invoiced after the start, whose cancellation is its next event', function () {
    efakturaCancellationStart('2026-12-08 09:30:00');
    ($this->unsent)();

    expect(($this->meta)()['seen_open'] ?? null)->toBe(['at' => '2026-12-08T10:00:00+00:00', 'status' => 4])
        ->and(($this->cancel)()->receipt)->toMatchArray(['cancelled' => true]);
});

it('does not take a status for open that was set as a cancelled one only later', function () {
    ($this->setUp)(['cancelled_statuses' => []]);
    ($this->unsent)();
    efakturaCancellationStart('2026-12-08 11:00:00');
    efakturaTravel($this->fake, 7200);
    $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');
    ($this->cancel)();
    $seen = ($this->meta)()['seen_open']['status'] ?? null;
    efakturaTravel($this->fake, 60);
    ($this->setUp)(['cancelled_statuses' => [5]]);
    $this->s['statusStarts']->notice($this->s['connection']);
    efakturaTravel($this->fake, 60);

    expect($seen)->toBe(5)
        ->and(($this->cancel)()->receipt)->toMatchArray(['reason' => 'cancelled_before_update'])
        ->and(($this->patches)())->toBe(0);

    // Taken back and cancelled again: a new cancellation.
    $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');
    ($this->order)(['status' => 4]);
    ($this->event)();
    efakturaTravel($this->fake, 60);

    expect(($this->cancel)()->receipt)->toMatchArray(['cancelled' => true]);
});

it('acts on a status added later only for an order cancelled after the change was noticed', function (string $when, bool $acts) {
    ($this->setUp)(['cancelled_statuses' => [5]]);
    ($this->unsent)();
    ($this->order)(['status' => 4]);
    $open = function (): void {
        $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');
        ($this->event)();
        efakturaTravel($this->fake, 60);
    };
    $open();
    $when === 'before the change' && ($this->order)(['status' => 6]);
    ($this->setUp)(['cancelled_statuses' => [5, 6]]);
    ($this->order)(['status' => $when === 'after it was noticed' ? 4 : 6]);

    if ($when !== 'never noticed') {
        $this->s['statusStarts']->notice($this->s['connection']);
        efakturaTravel($this->fake, 60);
    }

    $when === 'after it was noticed' && $open();
    $outcome = ($this->cancel)(['status' => 6]);

    expect($outcome->receipt)->toMatchArray($acts ? ['cancelled' => true] : ['review' => 'CANCEL_UNSENT_INVOICE', 'reason' => 'cancelled_before_update'])
        ->and(($this->patches)())->toBe($acts ? 1 : 0);
})->with([
    'before the change' => ['before the change', false],
    'between the change and the notice' => ['between', false],
    'never noticed' => ['never noticed', false],
    'after it was noticed' => ['after it was noticed', true],
]);

it('leaves the statuses of before as they were when another is added', function () {
    ($this->setUp)(['cancelled_statuses' => [5]]);
    ($this->unsent)();
    ($this->setUp)(['cancelled_statuses' => [5, 6]]);
    $this->s['statusStarts']->notice($this->s['connection']);

    expect(($this->cancel)()->receipt)->toMatchArray(['cancelled' => true]);
});

it('acts on an order created after the status was added', function () {
    ($this->setUp)(['cancelled_statuses' => [5]]);
    $this->s['statusStarts']->notice($this->s['connection']);
    efakturaFreeze($this->fake, '2026-12-08T09:30:00Z');
    ($this->setUp)(['cancelled_statuses' => [5, 6]]);
    $this->s['statusStarts']->notice($this->s['connection']);
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    ($this->setUp)(['cancelled_statuses' => [5, 6]]);
    ($this->unsent)();
    $this->s['orderRefs']->update($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001', ['seen_open' => null]);
    $older = $this->s['cancellationStart']->isNew($this->s['connection'], efakturaOrder(['status' => 6, 'createdAt' => '2026-12-08T09:29:00Z']));

    expect($older)->toBeFalse()->and(($this->cancel)(['status' => 6, 'createdAt' => '2026-12-08T09:31:00Z'])->receipt)->toMatchArray(['cancelled' => true]);
});

it('tells the more telling reason of an old cancelled order first', function () {
    ($this->unsent)();
    efakturaCancellationStart('2026-12-08 11:00:00');
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(12300, 'p1')];

    expect(($this->cancel)()->receipt)->toMatchArray(['reason' => 'payment']);
});

it('keeps the review mode as it was for an old cancelled order', function () {
    ($this->setUp)(['cancel_mode' => 'review']);
    ($this->unsent)();
    efakturaCancellationStart('2026-12-08 11:00:00');
    $outcome = ($this->cancel)();

    expect($outcome->receipt)->toMatchArray(['review' => 'CANCEL_UNSENT_INVOICE'])
        ->and($outcome->receipt)->not->toHaveKey('reason')
        ->and(($this->patches)())->toBe(0);
});

// ---- A lost answer ------------------------------------------------------------------------------------------

it('finds a storno whose answer was lost, without a second one', function () {
    ($this->unsent)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'PATCH', 'invoices/*/status');

    $lost = ($this->cancel)();
    $between = ($this->meta)()['void']['state'];
    $found = ($this->event)();

    expect($lost->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($between)->toBe('pending')
        ->and($found->receipt)->toMatchArray(['cancelled' => true])
        ->and(($this->patches)())->toBe(1)
        ->and(($this->lifecycle)())->toBe(DocumentStatus::CANCELLED);
});

it('repeats a storno that never arrived only after the send window, with every check again', function (bool $paid) {
    ($this->unsent)();
    $this->fake->inject(Fault::serverError(), 'PATCH', 'invoices/*/status');
    ($this->cancel)();

    $early = ($this->event)();
    $between = ($this->patches)();
    efakturaTravel($this->fake, 200);
    $this->s['financeHolder']['finance'] = $paid ? [efakturaFinancePayment(12300, 'p1')] : [];
    $late = ($this->event)();

    expect($early->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($late->receipt)->toMatchArray($paid ? ['review' => 'CANCEL_UNSENT_INVOICE', 'reason' => 'payment'] : ['cancelled' => true])
        ->and([$between, ($this->patches)()])->toBe([1, $paid ? 1 : 2])
        ->and(($this->invoice)()['status'])->toBe($paid ? 'issued' : 'cancelled')
        ->and(($this->meta)()['void']['state'] ?? null)->toBe($paid ? null : 'done');
})->with(['paid meanwhile' => true, 'still unpaid' => false]);

it('sends nothing while a storno is not settled', function () {
    ($this->unsent)();
    $this->fake->inject(Fault::serverError(), 'PATCH', 'invoices/*/status');
    ($this->cancel)();

    expect(fn () => $this->s['exporter']->export($this->s['connection'], efakturaOrder(['status' => 4]), $this->s['client'], 'manual', null, $this->s['clock']->now()))
        ->toThrow(Transient::class, 'being cancelled')
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1);
});

// ---- Races --------------------------------------------------------------------------------------------------

it('refuses a Peppol send that starts while the invoice is being cancelled', function () {
    ($this->unsent)();
    ($this->order)(['status' => 5]);
    $refused = null;

    $receipt = ($this->cancelWith)(function () use (&$refused): void {
        try {
            $this->s['sender']->send($this->s['connection'], efakturaOrder(['status' => 4]), $this->s['orderRefs']->invoice($this->s['connection'], efakturaOrder()), ($this->meta)()['document_id']);
        } catch (Transient $e) {
            $refused = $e->getMessage();
        }
    });

    expect($receipt)->toMatchArray(['cancelled' => true])
        ->and($refused)->toContain('being cancelled')
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1)
        ->and(($this->invoice)())->toMatchArray(['status' => 'cancelled', 'peppol_status' => 'not_sent'])
        ->and(($this->meta)())->not->toHaveKey('sending');
});

it('waits for a Peppol send that is on its way, then sees it as sent', function () {
    ($this->unsent)();
    $during = null;
    $transport = new class ($this->s['transport'], function () use (&$during): void {
        $during = ($this->cancel)();
    }) implements Transport {
        public function __construct(private readonly Transport $inner, private readonly Closure $hook)
        {
        }

        public function preflight(Connection $connection, string $invoiceId): PreflightResult
        {
            return $this->inner->preflight($connection, $invoiceId);
        }

        public function send(Connection $connection, string $invoiceId, string $idempotencyKey): void
        {
            ($this->hook)();
            $this->inner->send($connection, $invoiceId, $idempotencyKey);
        }

        public function status(Connection $connection, string $invoiceId): PeppolStatus
        {
            return $this->inner->status($connection, $invoiceId);
        }

        public function ubl(Connection $connection, string $invoiceId): Download
        {
            return $this->inner->ubl($connection, $invoiceId);
        }

        public function pdf(Connection $connection, string $invoiceId): Download
        {
            return $this->inner->pdf($connection, $invoiceId);
        }

        public function evidence(Connection $connection, string $invoiceId): ?array
        {
            return $this->inner->evidence($connection, $invoiceId);
        }
    };
    $s = $this->s;
    $sender = new PeppolSender($s['runner'], $transport, $s['window'], $s['recorder'], $s['quota'], $s['reviews'], $s['settings'], $s['clock'], $s['orderRefs']);
    $sender->send($s['connection'], efakturaOrder(['status' => 4]), $s['orderRefs']->invoice($s['connection'], efakturaOrder()), ($this->meta)()['document_id']);
    $after = ($this->event)();

    expect($during->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($after->receipt)->toMatchArray(['credited' => true])
        ->and(($this->patches)())->toBe(0)
        ->and(($this->meta)())->not->toHaveKey('sending');
});

it('looks an unclear send up once it can no longer arrive: never sent is cancelled, anything unknown is for a person', function (bool $known) {
    $invoice = ($this->unsent)();
    $this->fake->inject(Fault::serverError(), 'POST', 'peppol/send/*');
    ($this->event)();

    $early = ($this->cancel)();
    efakturaTravel($this->fake, 200);

    if (!$known) {
        (fn () => $this->changeInvoice($invoice['id'], FakeEfaktura::ORG, ['peppol_status' => 'PARKED_SOMEWHERE']))->call($this->fake);
    }

    $late = ($this->event)();

    expect($early->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($late->receipt)->toMatchArray($known ? ['cancelled' => true] : ['review' => 'CANCEL_UNSENT_INVOICE', 'reason' => 'send_unclear'])
        ->and(($this->patches)())->toBe($known ? 1 : 0)
        ->and(isset(($this->meta)()['sending']))->toBe(!$known);
})->with(['not sent' => true, 'a status the package does not know' => false]);

it('gives the claim of a send back once the send is proven absent', function () {
    ($this->unsent)();
    $this->fake->inject(Fault::serverError(), 'POST', 'peppol/send/*');
    ($this->event)();
    $claimed = isset(($this->meta)()['sending']);
    efakturaTravel($this->fake, 200);
    $this->fake->inject(Fault::rateLimited(), 'POST', 'invoices/*/preflight');
    ($this->event)();

    expect($claimed)->toBeTrue()
        ->and(($this->meta)())->not->toHaveKey('sending');
});

it('refuses a payment that starts during the storno', function () {
    ($this->unsent)();
    ($this->order)(['status' => 5]);
    $s = $this->s;
    $refused = null;

    $receipt = ($this->cancelWith)(function () use ($s, &$refused): void {
        try {
            $s['poster']->post($s['connection'], efakturaOrder(), $s['orderRefs']->invoice($s['connection'], efakturaOrder()), Capture::fromEvent(efakturaCaptured())[0], $s['client']);
        } catch (Transient $e) {
            $refused = $e->getMessage();
        }
    });

    expect($receipt)->toMatchArray(['cancelled' => true])
        ->and($refused)->toContain('being cancelled')
        ->and($this->fake->calls('POST', 'invoices/*/payments'))->toBe([]);
});

it('stops for a payment whose intent is stored already', function () {
    $invoice = ($this->unsent)();
    $this->s['intents']->open($this->s['connection'], $invoice['id'], 12300, 'EUR', '2026-12-08', 'fact-1', 'key-1');

    expect(($this->cancel)()->receipt)->toMatchArray(['reason' => 'payment'])
        ->and(($this->patches)())->toBe(0)
        ->and(DB::table(PaymentIntents::TABLE)->value('status'))->toBe('pending');
});

it('asks a person about money that comes after the storno, and posts nothing', function () {
    $invoice = ($this->unsent)();
    ($this->cancel)();

    $outcome = $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
    $refund = $this->s['delivery']->refund($this->s['connection']->id(), efakturaRefunded());

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toMatchArray(['skipped' => 'invoice_cancelled', 'review' => 'CANCELLED_INVOICE_NEEDED', 'invoice_id' => $invoice['id']])
        ->and(($this->details)('CANCELLED_INVOICE_NEEDED'))->toMatchArray(['reason' => 'payment', 'amount_minor' => 12300])
        ->and($refund->receipt)->toMatchArray(['skipped' => 'invoice_cancelled'])
        ->and($this->fake->calls('POST', 'invoices/*/payments'))->toBe([])
        ->and($this->fake->invoices())->toHaveCount(1);
});

// ---- The order comes back -----------------------------------------------------------------------------------

it('writes nothing when the order is taken back right before the storno, and decides the next cancellation anew', function () {
    ($this->unsent)();
    ($this->order)(['status' => 5]);
    // Between the first read of the order and the claim.
    $this->s['orderRefs']->interleave(fn () => ($this->order)(['status' => 4]));

    $restored = ($this->event)();
    $next = ($this->cancel)();

    expect($restored->receipt)->toMatchArray(['review' => 'CANCEL_UNSENT_INVOICE', 'reason' => 'order_restored'])
        ->and($next->receipt)->toMatchArray(['cancelled' => true])
        ->and(($this->patches)())->toBe(1)
        ->and(($this->open)())->toBe([]);
});

it('tells a person once about an order active again after its invoice was cancelled, and issues and sends nothing', function () {
    ($this->unsent)();
    ($this->cancel)();
    ($this->order)(['status' => 4]);

    $first = ($this->event)();
    $this->s['reviews']->resolve((int) $first->receipt['review_id'], 'manager:1', 'issued by hand');
    $again = ($this->event)();
    ($this->cancel)();
    ($this->order)(['status' => 4]);
    $secondTime = ($this->event)();

    expect($first->receipt)->toMatchArray(['skipped' => 'invoice_cancelled', 'review' => 'CANCELLED_INVOICE_NEEDED'])
        ->and($again->receipt)->not->toHaveKey('review')
        ->and($secondTime->receipt)->toHaveKey('review')
        ->and(($this->details)('CANCELLED_INVOICE_NEEDED')['reason'])->toBe('order_restored')
        ->and($this->fake->invoices())->toHaveCount(1)
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1);
});

it('settles a storno in doubt first when the order is active again', function (bool $applied) {
    ($this->unsent)();
    $this->fake->inject($applied ? Fault::timeoutAfterWrite() : Fault::serverError(), 'PATCH', 'invoices/*/status');
    ($this->cancel)();
    efakturaTravel($this->fake, 200);
    ($this->order)(['status' => 4]);

    $outcome = ($this->event)();

    expect($outcome->receipt)->toMatchArray(['review' => $applied ? 'CANCELLED_INVOICE_NEEDED' : 'CANCEL_UNSENT_INVOICE'])
        ->and(($this->patches)())->toBe(1)
        ->and(($this->invoice)()['status'])->toBe($applied ? 'cancelled' : 'issued')
        ->and(($this->meta)()['void']['state'] ?? null)->toBe($applied ? 'done' : null);
})->with(['applied' => true, 'never arrived' => false]);

it('keeps what a person decided until the order was active again', function () {
    ($this->unsent)();
    $this->s['financeHolder']['finance'] = null;
    $review = ($this->cancel)();
    $this->s['reviews']->dismiss((int) $review->receipt['review_id'], 'manager:1', 'kept');
    $this->s['financeHolder']['finance'] = [];

    $kept = ($this->event)();
    $this->fake->inject(Fault::rateLimited(), 'POST', 'peppol/send/*');
    ($this->order)(['status' => 4]);
    ($this->event)();
    efakturaTravel($this->fake, 60);

    expect($kept->receipt)->toMatchArray(['skipped' => 'decided'])
        ->and(($this->cancel)()->receipt)->toMatchArray(['cancelled' => true]);
});

// ---- Around it ----------------------------------------------------------------------------------------------

it('records a storno someone made in efaktura.sk', function () {
    $invoice = ($this->unsent)();
    efakturaFake($this->fake, 'PATCH', 'invoices/' . $invoice['id'] . '/status', ['status' => 'cancelled']);
    $before = ($this->patches)();

    expect(($this->cancel)()->receipt)->toMatchArray(['skipped' => 'invoice_cancelled'])
        ->and(($this->lifecycle)())->toBe(DocumentStatus::CANCELLED)
        ->and(($this->patches)())->toBe($before);
});

it('does not watch the tax report of a cancelled invoice', function () {
    ($this->setUp)([], ['invoice' => ['trigger' => 'on_status', 'supply_statuses' => ['4'], 'delivery_date' => 'trigger_date'], 'deadlines' => ['report_days' => 5]]);
    ($this->unsent)();
    $watches = fn () => DB::table(\Elcreator\aFinaEfaktura\Documents\HoldDeadlines::TABLE)->where('kind', 'report_by')->pluck('status')->all();
    $before = $watches();
    ($this->cancel)();
    $after = $watches();
    DB::table(\Elcreator\aFinaEfaktura\Documents\HoldDeadlines::TABLE)->delete();
    (new \Elcreator\aFinaEfaktura\Deadlines\DeadlineWatcher($this->s['holds'], $this->s['queries'], $this->s['orderRefs'], $this->s['reviews'], $this->s['settings'], $this->s['clock']))
        ->backfill($this->s['connection']);

    expect($before)->toBe(['open'])
        ->and($after)->toBe(['void'])
        ->and($watches())->toBe([]);
});

it('finds an invoice whose create lost its answer, under any trigger, and cancels it', function (string $trigger) {
    ($this->setUp)([], ['invoice' => ['trigger' => $trigger, 'supply_statuses' => ['4'], 'delivery_date' => 'trigger_date']]);
    $order = ($this->order)(['status' => 4]);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');

    try {
        $this->s['exporter']->export($this->s['connection'], $order, $this->s['client'], $trigger, null, $this->s['clock']->now());
    } catch (InDoubt) {
        // As meant: the invoice is there, its answer is not.
    }

    efakturaTravel($this->fake, 600);

    expect(($this->cancel)()->receipt)->toMatchArray(['cancelled' => true])
        ->and($this->fake->invoices())->toHaveCount(1)
        ->and(($this->lifecycle)())->toBe(DocumentStatus::CANCELLED)
        ->and(($this->open)())->toBe([])
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toBe([]);
})->with(['on_status', 'manual']);

it('closes the reviews about sending the cancelled invoice and offers no delivery of it', function () {
    $invoice = ($this->unsent)();
    $s = $this->s;
    $subject = \Elcreator\aFinaEfaktura\Buyers\BuyerPayload::subjectKeyFor(EFAKTURA_TEST_SOURCE, '1001');
    $documentId = ($this->meta)()['document_id'];
    $raise = fn (string $code) => $s['reviews']->raise($s['connection']->id(), 'test', $code, $subject, ['invoice_id' => $invoice['id'], 'document_id' => $documentId, 'order_id' => '1001']);
    $raise('PEPPOL_NO_RECIPIENT');
    $raise('SEND_DAY_MISSED');
    $raise('TOTAL_MISMATCH');

    ($this->cancel)();
    $open = ($this->open)();
    $later = $raise('PEPPOL_NO_RECIPIENT');
    $actions = new NoRecipientActions($s['reviews'], $s['holds'], $s['lookup'], $s['repo'], $s['queries'], $s['recorder'], $s['orderRefs'], $s['settings'], $s['clock']);

    expect($open)->toBe(['TOTAL_MISMATCH'])
        ->and(fn () => $actions->alternative($later->id, 'manager:1', 'agreed', 'email', 'email', '2026-12-08'))->toThrow(LogicException::class)
        ->and(($this->meta)())->not->toHaveKey('delivery_path');
});
