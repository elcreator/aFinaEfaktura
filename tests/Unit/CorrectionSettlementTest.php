<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * ACC-12ef-b: a refund's credit note is settled in aFina's correction ledger by the aFina refund that returned the money
 * (Settlement::REFUND), once, whatever the redeliveries; aFina's refusals stay its duties.
 */

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionPosition;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\Corrections\SettlementRecord;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFinaEfaktura\Refunds\CreditCorrections;
use Elcreator\aFinaEfaktura\Refunds\RefundAllocations;
use Elcreator\aFinaEfaktura\Refunds\RefundPart;
use Elcreator\aFinaEfaktura\Refunds\RefundReviewActions;
use Elcreator\aFinaEfaktura\Review\EfakturaReviewSource;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Support\Facades\DB;

const ACC12B_REFUND = '0192a4f0-7c1e-7d3a-9b1e-0000000r0001';
const ACC12B_REFUND_2 = '0192a4f0-7c1e-7d3a-9b1e-0000000r0002';

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = []): void {
        $this->s = efakturaExport($this->fake, $package);
        $this->source = new EfakturaReviewSource($this->s['reviews'], null,
            fn () => new RefundReviewActions($this->s['reviews'], new RefundAllocations(), $this->s['repo'], $this->s['settings'], $this->s['clock']));
    };
    ($this->setUp)();
    $this->refund = fn (array $o = []) => $this->s['delivery']->refund($this->s['connection']->id(), efakturaRefunded($o));
    // An invoice issued, sent through Peppol, confirmed SENT and paid.
    $this->paid = function (): void {
        $this->s['orders']->put(efakturaOrder());
        $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
        efakturaRunOriginalJob($this->s);
        $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
        $this->s['orders']->put(efakturaOrder(['status' => 5]));
    };
    $this->position = fn (): CorrectionPosition => (new CorrectionQueries())->position(
        $this->s['orderRefs']->metadataFor($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001')['document_id']);
    $this->settlements = fn (): array => array_merge(...array_map(static fn (CorrectionRecord $r) => $r->settlements, ($this->position)()->corrections));
    $this->duties = fn (): array => array_map(static fn (CorrectionDuty $d) => $d->kind, ($this->position)()->duties);
});

it('settles a refund\'s credit note with the aFina refund the event names', function () {
    ($this->paid)();
    efakturaFinanceRefund(ACC12B_REFUND);

    $outcome = ($this->refund)(['refundId' => ACC12B_REFUND]);
    $settlements = ($this->settlements)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['settlement_id'])->toBe($settlements[0]->id)
        ->and(array_map(static fn (SettlementRecord $s) => [$s->kind, $s->ref, $s->amountMinor, $s->currency, $s->settledOn, $s->actor, $s->status], $settlements))
        ->toBe([[Settlement::REFUND, ACC12B_REFUND, 12300, 'EUR', '2026-12-08', 'efaktura', SettlementRecord::SETTLED]])
        ->and(($this->position)()->corrections[0]->outstandingMinor())->toBe(0)
        ->and(($this->duties)())->not->toContain(CorrectionDuty::SETTLE);
});

it('names the refund once however often it is delivered, also after a crash between the record and the settlement', function () {
    ($this->paid)();
    efakturaFinanceRefund(ACC12B_REFUND);
    // A delivery of an earlier version (or one stopped before the settlement) recorded the correction only.
    ($this->refund)();
    $before = ($this->settlements)();

    $first = ($this->refund)(['refundId' => ACC12B_REFUND]);
    $again = ($this->refund)(['refundId' => ACC12B_REFUND]);

    expect($before)->toBe([])
        ->and([$first->kind, $again->kind])->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])
        ->and($again->receipt['settlement_id'])->toBe($first->receipt['settlement_id'])
        ->and(($this->settlements)())->toHaveCount(1)
        ->and(DB::table('afina_document_correction_settlements')->count())->toBe(1);
});

it('keeps two equal partial refunds and their settlements apart', function () {
    ($this->paid)();
    efakturaFinanceRefund(ACC12B_REFUND, 5000);
    efakturaFinanceRefund(ACC12B_REFUND_2, 5000);

    ($this->refund)(['amount' => 5000, 'factId' => 'refund-a', 'refundId' => ACC12B_REFUND]);
    ($this->refund)(['amount' => 5000, 'factId' => 'refund-b', 'refundId' => ACC12B_REFUND_2]);
    $position = ($this->position)();

    expect(array_map(static fn (CorrectionRecord $r) => [$r->netMinor, array_map(static fn (SettlementRecord $s) => [$s->ref, $s->amountMinor], $r->settlements)], $position->corrections))
        ->toBe([[-5000, [[ACC12B_REFUND, 5000]]], [-5000, [[ACC12B_REFUND_2, 5000]]]])
        ->and(($this->duties)())->not->toContain(CorrectionDuty::SETTLE);
});

it('leaves the settlement to aFina\'s duties when aFina refuses the refund, and the delivery still succeeds', function (string $reason) {
    ($this->paid)();
    match ($reason) {
        // A refund of a payment of another order.
        'refund_not_related' => efakturaFinanceRefund(ACC12B_REFUND, orderId: '2002', paymentId: '0192a4f0-7c1e-7d3a-9b1e-00000000f002'),
        // The refund returned less than the credit note: what it holds is not enough.
        'refund_exhausted' => efakturaFinanceRefund(ACC12B_REFUND, 10000),
        // Not a refund aFina holds.
        'refund_unknown' => null,
        'refund_failed' => efakturaFinanceRefund(ACC12B_REFUND, status: 'failed'),
    };

    $outcome = ($this->refund)(['refundId' => ACC12B_REFUND]);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toHaveKey('correction_id')
        ->and($outcome->receipt['settlement'])->toBe($reason)
        ->and(($this->settlements)())->toBe([])
        ->and(($this->duties)())->toContain(CorrectionDuty::SETTLE)
        ->and(DB::table('efaktura_reviews')->count())->toBe(0);
})->with(['refund_not_related', 'refund_exhausted', 'refund_unknown', 'refund_failed']);

it('settles nothing when the event names no refund, and refuses a correction aFina does not hold', function () {
    ($this->paid)();
    efakturaFinanceRefund(ACC12B_REFUND);

    $unnamed = ($this->refund)();

    expect($unnamed->receipt)->toHaveKey('correction_id')->not->toHaveKey('settlement')->not->toHaveKey('settlement_id')
        ->and(($this->settlements)())->toBe([])
        ->and((new CreditCorrections())->settle('no-correction', ACC12B_REFUND, 12300, 'EUR', '2026-12-08'))->toBe(['settlement' => 'correction_unknown']);
});

it('settles nothing with an older aFina that records no settlements', function () {
    ($this->paid)();
    efakturaFinanceRefund(ACC12B_REFUND);
    ($this->refund)();
    $correction = ($this->position)()->corrections[0];

    expect((new CreditCorrections(settles: false))->settle($correction->id, ACC12B_REFUND, 12300, 'EUR', '2026-12-08'))->toBe(['settlement' => 'unsupported'])
        ->and(($this->settlements)())->toBe([]);
});

it('takes the refund only from aFina\'s own refund events', function () {
    $event = efakturaRefunded(['refundId' => ACC12B_REFUND]);
    $other = new \Elcreator\aFina\Events\IntegrationEvent($event->event_id, $event->event_type, 1, 'stripe', 'charge', 'ch_1', null, $event->occurred_at,
        $event->recorded_at, $event->correlation_id, null, $event->payload);

    expect(RefundPart::fromEvent($event)[0]->refundId)->toBe(ACC12B_REFUND)
        ->and(RefundPart::fromEvent(efakturaRefunded())[0]->refundId)->toBeNull()
        ->and(RefundPart::fromEvent($other)[0]->refundId)->toBeNull()
        ->and(RefundPart::fromEvent(efakturaRefunded(['refundId' => ' bad id']))[0]->refundId)->toBeNull();
});

it('settles a blocked credit note recorded by hand with the refund its review names, and only then', function (bool $named) {
    ($this->setUp)(['refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]]);
    ($this->paid)();
    efakturaFinanceRefund(ACC12B_REFUND);
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');
    ($this->refund)(['amount' => 12300] + ($named ? ['refundId' => ACC12B_REFUND] : []));
    $id = (string) DB::table('efaktura_reviews')->where('code', 'CREDIT_NOTE_BLOCKED')->value('id');
    $details = $this->s['reviews']->find((int) $id)->details;

    $this->source->resolveWithInputs($id, RefundReviewActions::RECORD, 'manager:4', 'Issued by hand.', ['evidence' => 'DOB-2026-8', 'issued_on' => '2026-12-08']);
    $correction = ($this->position)()->corrections[0];

    expect($correction->status)->toBe(CorrectionRecord::ISSUED)
        ->and(array_intersect_key($details, ['refund_id' => 1, 'refunded_on' => 1]))->toBe($named ? ['refund_id' => ACC12B_REFUND, 'refunded_on' => '2026-12-08'] : [])
        ->and(array_map(static fn (SettlementRecord $s) => [$s->ref, $s->amountMinor, $s->settledOn, $s->actor], $correction->settlements))
        ->toBe($named ? [[ACC12B_REFUND, 12300, '2026-12-08', 'manager:4']] : [])
        ->and(in_array(CorrectionDuty::SETTLE, ($this->duties)(), true))->toBe(!$named);
})->with(['refund named' => true, 'no refund named' => false]);

it('records a blocked credit note by hand even when aFina refuses the refund its review names', function () {
    ($this->setUp)(['refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]]);
    ($this->paid)();
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');
    ($this->refund)(['amount' => 12300, 'refundId' => ACC12B_REFUND]);
    $id = (string) DB::table('efaktura_reviews')->where('code', 'CREDIT_NOTE_BLOCKED')->value('id');

    $this->source->resolveWithInputs($id, RefundReviewActions::RECORD, 'manager:4', 'Issued by hand.', ['evidence' => 'DOB-2026-8', 'issued_on' => '2026-12-08']);
    $correction = ($this->position)()->corrections[0];

    expect([$correction->status, $correction->settlements])->toBe([CorrectionRecord::ISSUED, []])
        ->and($this->s['reviews']->find((int) $id)->status)->toBe('resolved')
        ->and(($this->duties)())->toContain(CorrectionDuty::SETTLE);
});

it('keeps a blocked credit note recorded by hand when the settlement fails for another reason', function () {
    ($this->setUp)(['refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]]);
    ($this->paid)();
    efakturaFinanceRefund(ACC12B_REFUND);
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');
    ($this->refund)(['amount' => 12300, 'refundId' => ACC12B_REFUND]);
    $id = (string) DB::table('efaktura_reviews')->where('code', 'CREDIT_NOTE_BLOCKED')->value('id');
    DB::statement("CREATE TRIGGER acc12b_fail BEFORE INSERT ON afina_document_correction_settlements BEGIN SELECT RAISE(ABORT, 'database down'); END");

    $this->source->resolveWithInputs($id, RefundReviewActions::RECORD, 'manager:4', 'Issued by hand.', ['evidence' => 'DOB-2026-8', 'issued_on' => '2026-12-08']);
    $correction = ($this->position)()->corrections[0];

    expect([$correction->status, $correction->settlements])->toBe([CorrectionRecord::ISSUED, []])
        ->and($this->s['reviews']->find((int) $id)->status)->toBe('resolved')
        ->and(($this->duties)())->toContain(CorrectionDuty::SETTLE);
});

it('settles before it resolves the review, so an interrupted record_external can be run again', function () {
    ($this->setUp)(['refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]]);
    ($this->paid)();
    efakturaFinanceRefund(ACC12B_REFUND);
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');
    ($this->refund)(['amount' => 12300, 'refundId' => ACC12B_REFUND]);
    $id = (string) DB::table('efaktura_reviews')->where('code', 'CREDIT_NOTE_BLOCKED')->value('id');
    $inputs = ['evidence' => 'DOB-2026-8', 'issued_on' => '2026-12-08'];
    // The process stops when the review is about to be closed.
    DB::statement("CREATE TRIGGER acc12b_stop BEFORE UPDATE ON efaktura_reviews WHEN NEW.status = 'resolved' BEGIN SELECT RAISE(ABORT, 'stopped'); END");

    expect(fn () => $this->source->resolveWithInputs($id, RefundReviewActions::RECORD, 'manager:4', 'Issued by hand.', $inputs))->toThrow(ReviewException::class);
    $interrupted = ($this->position)()->corrections[0];

    expect([$interrupted->status, count($interrupted->settlements), $this->s['reviews']->find((int) $id)->status])->toBe([CorrectionRecord::ISSUED, 1, 'open']);

    DB::statement('DROP TRIGGER acc12b_stop');
    $this->source->resolveWithInputs($id, RefundReviewActions::RECORD, 'manager:4', 'Issued by hand.', $inputs);
    $again = ($this->position)()->corrections[0];

    expect($this->s['reviews']->find((int) $id)->status)->toBe('resolved')
        ->and(array_map(static fn (SettlementRecord $s) => [$s->ref, $s->amountMinor], $again->settlements))->toBe([[ACC12B_REFUND, 12300]])
        ->and(count(($this->position)()->corrections))->toBe(1);
});

it('refuses to run record_external again with another evidence than the one stored', function () {
    ($this->setUp)(['refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]]);
    ($this->paid)();
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');
    ($this->refund)(['amount' => 12300]);
    $id = (string) DB::table('efaktura_reviews')->where('code', 'CREDIT_NOTE_BLOCKED')->value('id');
    DB::statement("CREATE TRIGGER acc12b_stop BEFORE UPDATE ON efaktura_reviews WHEN NEW.status = 'resolved' BEGIN SELECT RAISE(ABORT, 'stopped'); END");
    try {
        $this->source->resolveWithInputs($id, RefundReviewActions::RECORD, 'manager:4', 'Issued by hand.', ['evidence' => 'DOB-2026-8', 'issued_on' => '2026-12-08']);
    } catch (\Throwable) {
    }
    DB::statement('DROP TRIGGER acc12b_stop');

    expect(fn () => $this->source->resolveWithInputs($id, RefundReviewActions::RECORD, 'manager:4', 'Other.', ['evidence' => 'OTHER-1', 'issued_on' => '2026-12-08']))->toThrow(ReviewException::class);
});
