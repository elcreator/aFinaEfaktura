<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * ACC-12: every credit note of the package is told to aFina's correction ledger: reserved before it is sent, recorded
 * once issued, abandoned when proven not sent, blocked when efaktura.sk takes no more through its API.
 */

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionPosition;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Refunds\CreditCorrections;
use Elcreator\aFinaEfaktura\Refunds\CreditNote;
use Elcreator\aFinaEfaktura\Refunds\CreditNotes;
use Elcreator\aFinaEfaktura\Refunds\SentInvoiceCredits;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = []): void {
        $this->s = efakturaExport($this->fake, $package);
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
    $this->original = fn (): string => $this->s['orderRefs']->metadataFor($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001')['document_id'];
    $this->position = fn (): CorrectionPosition => (new CorrectionQueries())->position(($this->original)());
    $this->credits = fn () => array_values(array_filter($this->fake->invoices(), static fn (array $i) => $i['type'] === 'credit_note'));
    $this->review = fn (string $code): array => (array) json_decode((string) DB::table('efaktura_reviews')->where('code', $code)->orderByDesc('id')->value('details'), true);
});

/** The package's row of a refund ref, whatever the capture prefix. */
function correctionsRow(string $ref): CreditNote
{
    return CreditNote::hydrate(DB::table(CreditNotes::TABLE)->where('refund_ref', 'like', '%' . $ref . '%')->first());
}

it('reserves, then records the credit note of a refund as a correction of the invoice in aFina', function () {
    ($this->paid)();

    $outcome = ($this->refund)();
    $position = ($this->position)();
    $correction = $position->corrections[0];
    $row = correctionsRow('refund-fact-1');

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($position->corrections)->toHaveCount(1)
        ->and([$correction->source, $correction->key, $correction->status, $correction->direction, $correction->relation])
        ->toBe(['efaktura', CreditCorrections::key($this->s['connection'], $row), CorrectionRecord::ISSUED, CorrectionRecord::CREDIT, Correction::CORRECTS])
        ->and([$correction->netMinor, $correction->currency, $correction->route, $correction->reasonCode, $correction->issuedOn])->toBe([-12300, 'EUR', Correction::API, 'refund', '2026-12-08'])
        ->and($correction->documentId)->toBe($outcome->receipt['document_id'])
        ->and($outcome->receipt['correction_id'])->toBe($correction->id)
        // 100.00 net and 23.00 VAT at the invoice's only rate.
        ->and(array_map(static fn (CorrectionLine $l) => [$l->rate, $l->baseDeltaMinor, $l->vatDeltaMinor], $correction->lines))->toBe([['23', -10000, -2300]])
        ->and($position->remainingMinor)->toBe(0)
        ->and($position->documents)->toBe([])
        // The refund came first: the money is aFina's, the credit is still to be named as settled by it.
        ->and(array_map(static fn (CorrectionDuty $d) => $d->kind, $position->duties))->toContain(CorrectionDuty::SETTLE)
        ->and(array_map(static fn (CorrectionDuty $d) => $d->kind, $position->duties))->not->toContain(CorrectionDuty::ISSUE);
});

it('keeps two equal partial refunds apart and a redelivery changes nothing', function () {
    ($this->paid)();

    ($this->refund)(['amount' => 5000, 'factId' => 'refund-a']);
    ($this->refund)(['amount' => 5000, 'factId' => 'refund-b']);
    $again = ($this->refund)(['amount' => 5000, 'factId' => 'refund-b']);
    $position = ($this->position)();

    expect($again->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->credits)())->toHaveCount(2)
        ->and(array_map(static fn (CorrectionRecord $r) => [$r->status, $r->netMinor], $position->corrections))->toBe([[CorrectionRecord::ISSUED, -5000], [CorrectionRecord::ISSUED, -5000]])
        ->and($position->remainingMinor)->toBe(2300);
});

it('takes back the reservation of a credit note efaktura.sk refused, and reserves the next attempt under a new key', function () {
    ($this->paid)();
    $this->fake->switch('credit_note_sign', 'negative');

    $refused = ($this->refund)();
    $between = ($this->position)();
    $this->fake->switch('credit_note_sign', 'positive');
    $again = ($this->refund)();
    $position = ($this->position)();

    expect($refused->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_map(static fn (CorrectionRecord $r) => [$r->status, $r->reasonCode], $between->corrections))->toBe([[CorrectionRecord::ABANDONED, 'refused']])
        ->and($between->remainingMinor)->toBe(12300)
        ->and($again->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_map(static fn (CorrectionRecord $r) => $r->status, $position->corrections))->toBe([CorrectionRecord::ABANDONED, CorrectionRecord::ISSUED])
        ->and($position->corrections[1]->key)->toEndWith('/2')
        ->and($position->corrections[0]->key)->toEndWith('/1')
        ->and($position->remainingMinor)->toBe(0);
});

it('records a credit note whose answer was lost once it is found again', function () {
    ($this->paid)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');

    $lost = ($this->refund)();
    $pending = ($this->position)();
    efakturaTravel($this->fake, 600);
    $recovered = ($this->refund)();
    $position = ($this->position)();

    expect($lost->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        // Reserved before the send: the amount is held while the answer is unknown.
        ->and(array_map(static fn (CorrectionRecord $r) => $r->status, $pending->corrections))->toBe([CorrectionRecord::PENDING])
        ->and($pending->remainingMinor)->toBe(0)
        ->and($recovered->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->credits)())->toHaveCount(1)
        ->and(array_map(static fn (CorrectionRecord $r) => [$r->status, $r->documentId], $position->corrections))->toBe([[CorrectionRecord::ISSUED, $recovered->receipt['document_id']]]);
});

it('takes back a reservation a crash left behind before it reserves the next attempt', function () {
    ($this->paid)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->refund)();
    // The request was proven not sent and the row failed, but the worker stopped before the reservation was taken back.
    DB::table(CreditNotes::TABLE)->update(['status' => CreditNotes::FAILED]);
    efakturaTravel($this->fake, 600);

    $again = ($this->refund)();
    $position = ($this->position)();

    expect($again->receipt)->toHaveKey('correction_id')
        ->and(array_map(static fn (CorrectionRecord $r) => [$r->status, $r->reasonCode], $position->corrections))
        ->toBe([[CorrectionRecord::ABANDONED, 'not_sent'], [CorrectionRecord::ISSUED, 'refund']]);
});

it('records a credit note whose request was sent before the update, without a reservation', function () {
    ($this->paid)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->refund)();
    DB::table('afina_document_correction_lines')->delete();
    DB::table('afina_document_corrections')->delete();
    DB::table(CreditNotes::TABLE)->update(['ledger' => false]);
    efakturaTravel($this->fake, 600);

    $recovered = ($this->refund)();
    $position = ($this->position)();

    expect($recovered->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_map(static fn (CorrectionRecord $r) => [$r->status, $r->netMinor, $r->documentId], $position->corrections))
        ->toBe([[CorrectionRecord::ISSUED, -12300, $recovered->receipt['document_id']]]);
});

it('reserves on the next attempt when the first one stopped before its reservation, and sends nothing aFina refuses', function () {
    ($this->paid)();
    // The worker stops inside the first attempt, before the reservation: the ledger cannot be written.
    DB::statement('ALTER TABLE afina_document_corrections RENAME TO afina_document_corrections_away');
    $stopped = ($this->refund)();
    DB::statement('ALTER TABLE afina_document_corrections_away RENAME TO afina_document_corrections');
    (new CorrectionLedger())->record(new Correction(($this->original)(), 'manager', 'by-hand-1', 'EUR', [new CorrectionLine('23', -2000, -460)],
        issuedOn: '2026-12-08', route: Correction::EXTERNAL, evidence: 'DOB-2026-7', actor: 'manager:1'));
    efakturaTravel($this->fake, 600);

    $again = ($this->refund)();

    expect($stopped->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($this->fake->calls('POST', 'invoices'))->toHaveCount(1) // the invoice only
        ->and($again->receipt)->toMatchArray(['review' => 'REFUND_CORRECTION_REFUSED'])
        ->and(correctionsRow('refund-fact-1')->status)->toBe(CreditNotes::FAILED)
        ->and(($this->credits)())->toBe([])
        ->and(array_map(static fn (CorrectionRecord $r) => $r->source, ($this->position)()->corrections))->toBe(['manager']);
});

it('takes back the reservation of a refund\'s credit note issued with another total, which aFina counts from its own', function () {
    ($this->paid)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->refund)();
    $row = correctionsRow('refund-fact-1');
    $credit = new IssuedInvoice('cn-1', '1', 'DOB', 'issued', 'credit_note', 'EUR', 12000, 9756, 2244, '2026-12-08', '2026-12-08', null, null, null, null);

    $receipt = (new CreditCorrections())->record($this->s['connection'], $row, ($this->original)(), 'not-recorded', $credit, 'refund');

    expect($receipt)->toBe(['correction' => 'total_mismatch'])
        ->and(array_map(static fn (CorrectionRecord $r) => [$r->status, $r->reasonCode], ($this->position)()->corrections))->toBe([[CorrectionRecord::ABANDONED, 'total_mismatch']]);
});

it('takes back the reservation when aFina refuses to record the issued credit note', function () {
    ($this->paid)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->refund)();
    $row = correctionsRow('refund-fact-1');
    $credit = new IssuedInvoice('cn-1', '1', 'DOB', 'issued', 'credit_note', 'EUR', 12300, 10000, 2300, '2026-12-08', '2026-12-08', null, null, null, null);

    // A document aFina does not hold as correcting the invoice.
    $receipt = (new CreditCorrections())->record($this->s['connection'], $row, ($this->original)(), ($this->original)(), $credit, 'refund');

    expect($receipt)->toHaveKey('correction')
        ->and(array_map(static fn (CorrectionRecord $r) => [$r->status, $r->reasonCode], ($this->position)()->corrections))->toBe([[CorrectionRecord::ABANDONED, 'not_recorded']]);
});

it('takes back the reservation when the issued credit note cannot be told as a correction', function () {
    ($this->paid)();
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');
    ($this->refund)();
    $row = correctionsRow('refund-fact-1');
    $credit = new IssuedInvoice('cn-1', '1', 'DOB', 'issued', 'credit_note', 'EUR', 12300, 10000, 2300, '2026-13-45', '2026-12-08', null, null, null, null);

    $receipt = (new CreditCorrections())->record($this->s['connection'], $row, ($this->original)(), 'cn-document', $credit, 'refund');

    expect($receipt)->toBe(['correction' => 'invalid'])
        ->and(array_map(static fn (CorrectionRecord $r) => [$r->status, $r->reasonCode], ($this->position)()->corrections))->toBe([[CorrectionRecord::ABANDONED, 'not_recorded']]);
});

it('sends nothing when aFina refuses the correction, as another source credited the invoice already', function () {
    ($this->paid)();
    (new CorrectionLedger())->record(new Correction(($this->original)(), 'manager', 'by-hand-1', 'EUR', [new CorrectionLine('23', -2000, -460)],
        issuedOn: '2026-12-08', route: Correction::EXTERNAL, evidence: 'DOB-2026-7', actor: 'manager:1'));

    $outcome = ($this->refund)();
    $smaller = ($this->refund)(['amount' => 9840, 'factId' => 'refund-2']);
    $position = ($this->position)();

    expect($outcome->receipt)->toMatchArray(['review' => 'REFUND_CORRECTION_REFUSED'])
        ->and(($this->review)('REFUND_CORRECTION_REFUSED'))->toMatchArray(['correction_reason' => 'exceeds_correctable', 'amount_minor' => 12300])
        ->and(correctionsRow('refund-fact-1')->status)->toBe(CreditNotes::FAILED)
        // The rest is credited as usual.
        ->and($smaller->receipt)->toHaveKey('credit_note_id')
        ->and(array_map(static fn (array $c) => $c['total'], ($this->credits)()))->toBe([98.4])
        ->and(array_map(static fn (CorrectionRecord $r) => [$r->source, $r->status], $position->corrections))->toBe([['manager', CorrectionRecord::ISSUED], ['efaktura', CorrectionRecord::ISSUED]])
        ->and($position->remainingMinor)->toBe(0);
});

it('keeps the reservation with the code when efaktura.sk takes no more credit notes, for a person to issue by hand', function () {
    ($this->setUp)(['refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]]);
    ($this->paid)();
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');

    $outcome = ($this->refund)();
    $again = ($this->refund)();
    $position = ($this->position)();
    $correction = $position->corrections[0];
    $issue = $position->duties(CorrectionDuty::ISSUE);
    $details = ($this->review)('CREDIT_NOTE_BLOCKED');
    $posts = count($this->fake->calls('POST', 'invoices'));

    expect($outcome->receipt)->toMatchArray(['review' => 'CREDIT_NOTE_BLOCKED'])
        ->and($again->receipt)->toMatchArray(['skipped' => 'blocked'])
        ->and(correctionsRow('refund-fact-1')->status)->toBe(CreditNotes::BLOCKED)
        ->and([$correction->status, $correction->blockedCode])->toBe([CorrectionRecord::PENDING, 'credit_note_limit'])
        ->and([$issue[0]->code, $issue[0]->amountMinor])->toBe(['credit_note_limit', 12300])
        ->and($details)->toMatchArray(['code' => 'CREDIT_NOTE_LIMIT', 'correction_id' => $correction->id])
        ->and(($this->credits)())->toBe([]);

    // The person issues it in efaktura.sk and records it by the external route under the same source and key.
    $named = (new CorrectionQueries())->find($details['correction_id']);
    $issued = (new CorrectionLedger())->record(new Correction(($this->original)(), $named->source, $named->key, 'EUR', $named->lines,
        issuedOn: '2026-12-09', route: Correction::EXTERNAL, evidence: 'DOB-2026-8', actor: 'manager:1'));

    expect([$issued->id, $issued->status, $issued->route])->toBe([$correction->id, CorrectionRecord::ISSUED, Correction::EXTERNAL])
        ->and(($this->position)()->duties(CorrectionDuty::ISSUE))->toBe([])
        ->and(count($this->fake->calls('POST', 'invoices')))->toBe($posts);
});

it('keeps the reservation and tells a person on redelivery when the worker stopped after the refusal was kept', function () {
    ($this->setUp)(['refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]]);
    ($this->paid)();
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');
    // The ledger cannot be written once the refusal is kept: the worker stops there.
    DB::statement("CREATE TRIGGER stop_block BEFORE UPDATE ON afina_document_corrections WHEN NEW.blocked_code IS NOT NULL BEGIN SELECT RAISE(ABORT, 'stopped'); END");
    $stopped = ($this->refund)();
    DB::statement('DROP TRIGGER stop_block');

    $again = ($this->refund)();
    $third = ($this->refund)();
    $correction = ($this->position)()->corrections[0];

    expect($stopped->receipt)->not->toHaveKey('review')
        ->and($again->receipt)->toMatchArray(['review' => 'CREDIT_NOTE_BLOCKED'])
        ->and([$correction->status, $correction->blockedCode])->toBe([CorrectionRecord::PENDING, 'credit_note_limit'])
        ->and(($this->review)('CREDIT_NOTE_BLOCKED'))->toMatchArray(['code' => 'CREDIT_NOTE_LIMIT', 'correction_id' => $correction->id])
        ->and($third->receipt)->toMatchArray(['skipped' => 'blocked'])
        ->and(DB::table('efaktura_reviews')->where('code', 'CREDIT_NOTE_BLOCKED')->value('count'))->toBe(1)
        ->and(count($this->fake->calls('POST', 'invoices')))->toBe(2); // the invoice and the one refused credit note
});

it('raises the blocked credit note\'s review on redelivery when it could not be raised the first time', function () {
    ($this->setUp)(['refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]]);
    ($this->paid)();
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');
    DB::statement("CREATE TRIGGER stop_review BEFORE INSERT ON efaktura_reviews WHEN NEW.code = 'CREDIT_NOTE_BLOCKED' BEGIN SELECT RAISE(ABORT, 'stopped'); END");
    try {
        ($this->refund)();
    } catch (QueryException) {
        // the worker stops
    }
    DB::statement('DROP TRIGGER stop_review');

    $again = ($this->refund)();

    expect($again->receipt)->toMatchArray(['review' => 'CREDIT_NOTE_BLOCKED'])
        ->and(($this->review)('CREDIT_NOTE_BLOCKED'))->toMatchArray(['code' => 'CREDIT_NOTE_LIMIT'])
        ->and(($this->refund)()->receipt)->toMatchArray(['skipped' => 'blocked']);
});

it('treats any other refusal as before when no blocked code is set', function () {
    ($this->paid)();
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');

    $outcome = ($this->refund)();

    expect($outcome->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(correctionsRow('refund-fact-1')->status)->toBe(CreditNotes::FAILED)
        ->and(array_map(static fn (CorrectionRecord $r) => [$r->status, $r->reasonCode], ($this->position)()->corrections))->toBe([[CorrectionRecord::ABANDONED, 'refused']]);
});

// ---- The credit note of a cancelled order ----------------------------------------------------------------------

beforeEach(function () {
    $this->sentCancel = function (array $content = []): void {
        $this->s = efakturaExport($this->fake, ['invoice' => ['trigger' => 'on_status', 'supply_statuses' => ['4'], 'delivery_date' => 'trigger_date'],
            'orders' => ['cancelled_statuses' => ['5']]]);
        $this->s['orders']->put(efakturaOrder(['status' => 4] + $content));
        ($this->event)();
    };
    $this->event = fn () => $this->s['delivery']->order($this->s['connection']->id(), new IntegrationEvent(Str::uuid()->toString(), 'OrderUpdated', 1,
        EFAKTURA_TEST_SOURCE, 'order', '1001', null, '2026-12-08T10:00:00.000Z', '2026-12-08T10:00:00.000Z', Str::uuid()->toString(), null, ['environment' => 'test']));
    $this->cancel = function (array $content = []) {
        $this->s['orders']->put(efakturaOrder(['status' => 5] + $content));

        return ($this->event)();
    };
});

it('records the credit note of a cancelled order as a correction of the whole invoice', function () {
    ($this->sentCancel)();

    $outcome = ($this->cancel)();
    $position = ($this->position)();
    $correction = $position->corrections[0];

    expect($outcome->receipt)->toMatchArray(['credited' => true, 'correction_id' => $correction->id])
        ->and([$correction->status, $correction->netMinor, $correction->reasonCode, $correction->documentId])
        ->toBe([CorrectionRecord::ISSUED, -12300, 'order_cancelled', $outcome->receipt['document_id']])
        ->and(correctionsRow(SentInvoiceCredits::ref(($this->credits)()[0]['original_invoice_id']))->refundRef)->toStartWith('cancel/')
        ->and($position->remainingMinor)->toBe(0);
});

it('takes back the reservation when efaktura.sk issued the cancelled order\'s credit note with another total', function () {
    ($this->sentCancel)(['lines' => [efakturaLine(['unit' => 10, 'quantity' => '1']), efakturaLine(['lineKey' => 'l2', 'unit' => 10, 'quantity' => '1'])], 'total' => 24]);
    $this->fake->switch('vat_rounding', 'document');

    $outcome = ($this->cancel)();
    $position = ($this->position)();

    expect($outcome->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'total_mismatch'])
        ->and(array_map(static fn (CorrectionRecord $r) => [$r->status, $r->reasonCode], $position->corrections))->toBe([[CorrectionRecord::ABANDONED, 'total_mismatch']])
        // Counted from its own totals instead, and shown as recorded without a correction.
        ->and($position->documents)->toHaveCount(1)
        ->and(array_map(static fn (CorrectionDuty $d) => $d->kind, $position->duties))->toContain(CorrectionDuty::RECORD);
});

it('asks a person and gives the invoice free when aFina refuses the cancelled order\'s credit note', function () {
    ($this->sentCancel)();
    (new CorrectionLedger())->record(new Correction(($this->original)(), 'manager', 'by-hand-1', 'EUR', [new CorrectionLine('23', -100, -23)],
        issuedOn: '2026-12-08', route: Correction::EXTERNAL, evidence: 'DOB-2026-7', actor: 'manager:1'));

    $outcome = ($this->cancel)();

    expect($outcome->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'correction_refused'])
        ->and(($this->review)('CANCEL_SENT_INVOICE')['correction_reason'])->toBe('exceeds_correctable')
        ->and($this->s['orderRefs']->metadataFor($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001'))->not->toHaveKey('void')
        ->and(($this->credits)())->toBe([]);
});

it('keeps the cancelled order\'s invoice closed when efaktura.sk takes no credit note of it', function () {
    ($this->sentCancel)();
    $this->s = efakturaExport($this->fake, ['invoice' => ['trigger' => 'on_status', 'supply_statuses' => ['4'], 'delivery_date' => 'trigger_date'],
        'orders' => ['cancelled_statuses' => ['5']], 'refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]]);
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');

    $outcome = ($this->cancel)();
    $correction = ($this->position)()->corrections[0];

    expect($outcome->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'blocked'])
        ->and(($this->review)('CANCEL_SENT_INVOICE'))->toMatchArray(['code' => 'CREDIT_NOTE_LIMIT', 'correction_id' => $correction->id])
        ->and([$correction->status, $correction->blockedCode])->toBe([CorrectionRecord::PENDING, 'credit_note_limit'])
        ->and(($this->event)()->receipt)->toMatchArray(['skipped' => 'invoice_credited']);
});

it('keeps the cancelled order\'s invoice closed on redelivery when the worker stopped after the refusal was kept', function () {
    ($this->sentCancel)();
    $this->s = efakturaExport($this->fake, ['invoice' => ['trigger' => 'on_status', 'supply_statuses' => ['4'], 'delivery_date' => 'trigger_date'],
        'orders' => ['cancelled_statuses' => ['5']], 'refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]]);
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');
    DB::statement("CREATE TRIGGER stop_block BEFORE UPDATE ON afina_document_corrections WHEN NEW.blocked_code IS NOT NULL BEGIN SELECT RAISE(ABORT, 'stopped'); END");
    $stopped = ($this->cancel)();
    DB::statement('DROP TRIGGER stop_block');

    $again = ($this->event)();
    $correction = ($this->position)()->corrections[0];

    expect($stopped->receipt ?? [])->not->toHaveKey('review')
        ->and($again->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'blocked'])
        ->and(($this->review)('CANCEL_SENT_INVOICE'))->toMatchArray(['code' => 'CREDIT_NOTE_LIMIT', 'correction_id' => $correction->id])
        ->and([$correction->status, $correction->blockedCode])->toBe([CorrectionRecord::PENDING, 'credit_note_limit'])
        ->and(($this->event)()->receipt)->toMatchArray(['skipped' => 'invoice_credited']);
});

it('raises the cancelled order\'s review on redelivery when it could not be raised the first time', function () {
    ($this->sentCancel)();
    $this->s = efakturaExport($this->fake, ['invoice' => ['trigger' => 'on_status', 'supply_statuses' => ['4'], 'delivery_date' => 'trigger_date'],
        'orders' => ['cancelled_statuses' => ['5']], 'refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]]);
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');
    DB::statement("CREATE TRIGGER stop_review BEFORE INSERT ON efaktura_reviews WHEN NEW.code = 'CANCEL_SENT_INVOICE' BEGIN SELECT RAISE(ABORT, 'stopped'); END");

    try {
        ($this->cancel)();
    } catch (QueryException) {
        // the worker stops
    }

    DB::statement('DROP TRIGGER stop_review');

    expect(($this->event)()->receipt)->toMatchArray(['review' => 'CANCEL_SENT_INVOICE', 'reason' => 'blocked'])
        ->and(($this->review)('CANCEL_SENT_INVOICE'))->toMatchArray(['code' => 'CREDIT_NOTE_LIMIT'])
        ->and(($this->event)()->receipt)->toMatchArray(['skipped' => 'invoice_credited']);
});

// ---- Lines ----------------------------------------------------------------------------------------------------

it('tells one line per VAT rate whatever the sign of the prices, and nothing when they do not add up', function (bool $gross, int $sign) {
    $price = static fn (string $amount) => $sign < 0 ? '-' . $amount : $amount;
    $items = [['quantity' => '1', ($gross ? 'unit_price_gross' : 'unit_price') => $price('10.00'), 'vat_rate' => '23'],
        ['quantity' => '2', ($gross ? 'unit_price_gross' : 'unit_price') => $price('5.00'), 'vat_rate' => '5']];
    $total = $gross ? 2000 : 1230 + 1050;
    $row = static fn (int $amount) => new CreditNote(1, 'r', 'i', $amount, 'EUR', 1, ['prices_include_vat' => $gross, 'items' => $items], CreditNotes::PENDING, null, null, false);
    $lines = CreditCorrections::lines($row($total));

    expect(array_map(static fn (CorrectionLine $l) => [$l->rate, $l->baseDeltaMinor + $l->vatDeltaMinor], $lines))->toBe($gross ? [['23', -1000], ['5', -1000]] : [['23', -1230], ['5', -1050]])
        ->and(array_sum(array_map(static fn (CorrectionLine $l) => $l->baseDeltaMinor, $lines)))->toBe($gross ? -(813 + 952) : -2000)
        ->and(CreditCorrections::lines($row($total + 1)))->toBeNull();
})->with(['net, positive' => [false, 1], 'gross, negative' => [true, -1]]);
