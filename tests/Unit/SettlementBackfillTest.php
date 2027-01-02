<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * ACC-12ef-c: `efaktura:refunds:settle` settles the refund credit notes recorded before ACC-12ef-b from the refund's
 * event in aFina's delivery; a dry run by default.
 */

use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionPosition;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Console\SettleRefundsCommand;
use Elcreator\aFinaEfaktura\Delivery\Consumers;
use Elcreator\aFinaEfaktura\Delivery\InvoiceDelivery;
use Elcreator\aFinaEfaktura\Delivery\RefundsSubscriber;
use Elcreator\aFinaEfaktura\Http\OutcomeMapper;
use Elcreator\aFinaEfaktura\Refunds\CreditCorrections;
use Elcreator\aFinaEfaktura\Refunds\CreditNoteIssuer;
use Elcreator\aFinaEfaktura\Refunds\SettlementBackfill;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

const ACC12C_REFUND = '0192a4f0-7c1e-7d3a-9b1e-0000000r0001';
const ACC12C_REFUND_2 = '0192a4f0-7c1e-7d3a-9b1e-0000000r0002';

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = $s = efakturaExport($this->fake);
    // The package before ACC-12ef-b: the same refund flow, without the settlement step.
    $old = new CreditNoteIssuer($s['runner'], $s['creditNotes'], $s['orderRefs'], $s['issuer'], $s['recorder'], $s['sender'], $s['reader'], $s['reviews'], $s['settings'],
        $s['clock'], $s['window'], $s['exporter'], corrections: new CreditCorrections(settles: false));
    $delivery = new InvoiceDelivery($s['repo'], $s['clients'], $s['reader'], $s['exporter'], new OutcomeMapper(), $s['reviews'], $s['settings'], $old);
    $config = Container::getInstance()['config'];
    (new Consumers($s['settings'], static fn () => $delivery))->register($s['subscriptions'], $config, $s['connections']->all());
    // As aFina binds it on a site: DeliveryQueries reads each payload through it.
    Container::getInstance()->instance(Minimiser::class, Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation', [])));
    $this->consumer = RefundsSubscriber::consumerId($s['connection']->id());

    // As aFina emits it: the suite's helper gives the consumer's view, without the fees.
    $this->refunded = static function (array $o): IntegrationEvent {
        $view = efakturaRefunded($o);

        return efakturaRefunded(['payload' => $view->payload + ['fees' => []]]);
    };
    // Published and delivered by aFina's own outbox and worker.
    $this->deliver = function (IntegrationEvent $event): void {
        $this->s['publisher']->publish($event);
        (new DeliveryWorker($this->s['subscriptions'], new EventStore(), Backoff::fromConfig([]), new Heartbeat(), 60, 50,
            minimiser: Container::getInstance()->make(Minimiser::class)))->run(100);
        expect(DB::table('afina_deliveries')->where('event_id', $event->event_id)->where('consumer_id', $this->consumer)->value('status'))->toBe('succeeded');
    };
    $this->s['orders']->put(efakturaOrder());
    $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
    efakturaRunOriginalJob($this->s);
    $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
    $this->s['orders']->put(efakturaOrder(['status' => 5]));

    $this->run = fn (array $input = [], ?CreditCorrections $corrections = null): array => efakturaRun(new SettleRefundsCommand(),
        $input + ['connection' => $this->s['connection']->id()], $this->s['connections'],
        new SettlementBackfill($this->s['creditNotes'], $this->s['credits'], corrections: $corrections ?? new CreditCorrections()));
    $this->position = fn (): CorrectionPosition => (new CorrectionQueries())->position(
        $this->s['orderRefs']->metadataFor($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001')['document_id']);
    $this->due = fn (): bool => in_array(CorrectionDuty::SETTLE, array_map(static fn (CorrectionDuty $d) => $d->kind, ($this->position)()->duties), true);
    $this->rows = fn (): array => DB::table('afina_document_correction_settlements')->orderBy('id')->get(['kind', 'ref', 'amount_minor', 'currency', 'settled_on', 'actor'])
        ->map(static fn (object $r) => array_values((array) $r))->all();
});

it('lists an earlier credit note in a dry run, settles it with --apply and nothing at a second run', function () {
    efakturaFinanceRefund(ACC12C_REFUND);
    // 23:30 UTC is the next day in the shop's time zone.
    ($this->deliver)(($this->refunded)(['refundId' => ACC12C_REFUND, 'refundedAt' => '2026-12-07T23:30:00.000Z']));
    $before = ($this->due)();
    $calls = count($this->fake->calls());

    [$dryCode, $dry] = ($this->run)();
    $written = ($this->rows)();
    [$code, $out] = ($this->run)(['--apply' => true]);
    $settled = ($this->rows)();
    [, $again] = ($this->run)(['--apply' => true]);

    expect([$before, $dryCode, $written])->toBe([true, 0, []])
        ->and($dry)->toContain('(123.00 EUR) would be settled by refund ' . ACC12C_REFUND, '1 to settle, 0 to stay')
        ->and($code)->toBe(0)
        ->and($out)->toContain('is settled by refund ' . ACC12C_REFUND, 'Settled 1 credit notes; 0 stay')
        ->and($settled)->toEqual([[Settlement::REFUND, ACC12C_REFUND, 12300, 'EUR', '2026-12-08', 'efaktura']])
        ->and(($this->due)())->toBeFalse()
        ->and($again)->toBe('Settled 0 credit notes; 0 stay as they are.')
        ->and(($this->rows)())->toEqual($settled)
        ->and(count($this->fake->calls()))->toBe($calls);
});

it('settles two equal partial refunds each with its own refund', function () {
    efakturaFinanceRefund(ACC12C_REFUND, 5000);
    efakturaFinanceRefund(ACC12C_REFUND_2, 5000);
    ($this->deliver)(($this->refunded)(['amount' => 5000, 'factId' => 'refund-a', 'refundId' => ACC12C_REFUND]));
    ($this->deliver)(($this->refunded)(['amount' => 5000, 'factId' => 'refund-b', 'refundId' => ACC12C_REFUND_2]));

    ($this->run)(['--apply' => true]);

    expect(array_map(static fn ($r) => [$r->key, $r->settlements[0]->ref ?? null], ($this->position)()->corrections))->toBe([
        [CreditCorrections::key($this->s['connection'], $this->s['creditNotes']->find($this->s['connection'], 'refund-a')), ACC12C_REFUND],
        [CreditCorrections::key($this->s['connection'], $this->s['creditNotes']->find($this->s['connection'], 'refund-b')), ACC12C_REFUND_2],
    ]);
});

it('settles an order\'s credit note with its share of a refund of several orders', function () {
    efakturaFinanceRefund(ACC12C_REFUND);
    $event = ($this->refunded)(['refundId' => ACC12C_REFUND, 'allocations' => [[EFAKTURA_TEST_SOURCE, '1001', 5000], [EFAKTURA_TEST_SOURCE, '2002', 7300]]]);
    $this->s['publisher']->publish($event);
    // Only this order's part has an invoice; the other one waits.
    $part = \Elcreator\aFinaEfaktura\Refunds\RefundPart::fromEvent($event)[0];
    $this->s['credits']->refund($this->s['connection'], new \Elcreator\aFinaEfaktura\Refunds\RefundPart($part->commerceSource, $part->orderLocalId, $part->money,
        $part->refundedAt, $part->ref, $part->paymentId, $part->eventId), $this->s['client']);

    ($this->run)(['--apply' => true]);

    expect(array_map(static fn (array $r) => [$r[1], (int) $r[2]], ($this->rows)()))->toBe([[ACC12C_REFUND, 5000]]);
});

it('lists what it cannot settle with the reason and leaves it due', function (string $reason) {
    $event = ($this->refunded)($reason === 'no_refund_id' ? [] : ['refundId' => ACC12C_REFUND]);
    match ($reason) {
        'refund_not_related' => efakturaFinanceRefund(ACC12C_REFUND, orderId: '2002', paymentId: '0192a4f0-7c1e-7d3a-9b1e-00000000f002'),
        'refund_exhausted' => efakturaFinanceRefund(ACC12C_REFUND, 10000),
        'refund_unknown' => null,
        default => efakturaFinanceRefund(ACC12C_REFUND),
    };
    ($this->deliver)($event);

    if ($reason === 'event_missing') {
        DB::table('afina_deliveries')->delete();
        DB::table('afina_events')->delete();
    }
    if ($reason === 'refund_day_unknown') {
        $key = 'cms.settings.aFina.minimisation';
        $config = Container::getInstance()['config'];
        $policies = (array) $config->get($key, []);
        array_walk_recursive($policies, static function (mixed &$v): void {
            $v = $v === '/refunded_at' ? '/reason' : $v;
        });
        Container::getInstance()->instance(Minimiser::class, Minimiser::fromConfig($policies));
    }

    [$code, $out] = ($this->run)(['--apply' => true]);

    expect($code)->toBe(0)
        ->and($out)->toContain("stays to be settled in aFina: {$reason}.", 'Settled 0 credit notes; 1 stay')
        ->and(($this->rows)())->toBe([])
        ->and(($this->due)())->toBeTrue();
})->with(['event_missing', 'no_refund_id', 'refund_day_unknown', 'refund_not_related', 'refund_exhausted', 'refund_unknown']);

it('settles from the event that both names the refund and tells its day, whichever was delivered first', function (bool $datedFirst) {
    efakturaFinanceRefund(ACC12C_REFUND);
    $dated = ($this->refunded)(['refundId' => ACC12C_REFUND]);
    $payload = $dated->payload;
    unset($payload['refunded_at']);
    $undated = efakturaRefunded(['payload' => $payload]);

    foreach ($datedFirst ? [$dated, $undated] : [$undated, $dated] as $event) {
        ($this->deliver)($event);
    }

    [, $out] = ($this->run)(['--apply' => true]);

    expect($out)->toContain('is settled by refund ' . ACC12C_REFUND, 'Settled 1 credit notes; 0 stay')
        ->and(($this->rows)())->toEqual([[Settlement::REFUND, ACC12C_REFUND, 12300, 'EUR', '2026-12-08', 'efaktura']]);
})->with(['dated first' => true, 'undated first' => false]);

it('leaves alone a credit note settled by hand and a cancelled order\'s', function (string $case) {
    efakturaFinanceRefund(ACC12C_REFUND);
    ($this->deliver)(($this->refunded)(['refundId' => ACC12C_REFUND]));

    if ($case === 'cancelled') {
        DB::table('efaktura_credit_notes')->update(['refund_ref' => \Elcreator\aFinaEfaktura\Refunds\SentInvoiceCredits::ref('inv-1')]);
    } else {
        (new \Elcreator\aFina\Documents\Corrections\CorrectionLedger())->settle(($this->position)()->corrections[0]->id,
            new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 2300, 'EUR', evidence: 'statement 12'));
    }
    $before = ($this->rows)();

    [, $out] = ($this->run)(['--apply' => true]);

    expect($out)->toBe('Settled 0 credit notes; 0 stay as they are.')->and(($this->rows)())->toEqual($before);
})->with(['by hand', 'cancelled']);

it('refuses an unknown connection and an aFina without settlements', function () {
    [$unknown, $why] = ($this->run)(['connection' => 'nope']);
    [$old, $message] = ($this->run)([], new CreditCorrections(settles: false));

    expect([$unknown, $old])->toBe([1, 1])
        ->and($why)->toContain('No efaktura.sk connection')
        ->and($message)->toContain('records no settlements');
});

it('is registered with the package', function () {
    $app = efakturaBoot();
    (new aFinaEfakturaServiceProvider($app))->register();

    expect($app->bound(SettlementBackfill::class))->toBeTrue()
        ->and($app->bound(\Elcreator\aFinaEfaktura\Refunds\BlockedReviews::class))->toBeTrue()
        ->and($app->bound(\Elcreator\aFinaEfaktura\Refunds\CancelledStatusStarts::class))->toBeTrue()
        ->and((string) file_get_contents(efakturaPath('src/aFinaEfakturaServiceProvider.php')))->toContain('SettleRefundsCommand::class]');
});
