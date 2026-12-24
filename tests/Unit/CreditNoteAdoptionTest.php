<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * ACC-13b: a credit note issued in efaktura.sk by hand, because its API took none, is read there and adopted as the
 * package's own from the review; one that is not exactly the awaited one is refused and nothing is stored.
 */

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionPosition;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\Corrections\SettlementRecord;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Refunds\CreditNoteAdoptions;
use Elcreator\aFinaEfaktura\Refunds\CreditNotes;
use Elcreator\aFinaEfaktura\Refunds\RefundAllocations;
use Elcreator\aFinaEfaktura\Refunds\RefundReviewActions;
use Elcreator\aFinaEfaktura\Review\EfakturaReviewSource;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

const ACC13B_REFUND = '0192a4f0-7c1e-7d3a-9b1e-0000000r0131';

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = []): void {
        $this->s = efakturaExport($this->fake, array_replace_recursive(['refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]], $package));
        $this->actions = new RefundReviewActions($this->s['reviews'], new RefundAllocations(), $this->s['repo'], $this->s['settings'], $this->s['clock'],
            adoptions: new CreditNoteAdoptions($this->s['clients'], $this->s['creditNotes'], $this->s['recorder']));
        $this->source = new EfakturaReviewSource($this->s['reviews'], null, fn () => $this->actions);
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
    // A refund whose credit note efaktura.sk takes not through its API; the id of its review.
    $this->blocked = function (array $o = []): string {
        $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');
        ($this->refund)($o);

        return (string) DB::table('efaktura_reviews')->where('code', 'CREDIT_NOTE_BLOCKED')->orderByDesc('id')->value('id');
    };
    $this->invoice = fn (): array => array_values(array_filter($this->fake->invoices(), static fn (array $i) => $i['type'] === 'invoice'))[0];
    // The credit note a person makes in efaktura.sk; its id.
    $this->byHand = fn (string $net = '100.00', array $o = []): string => (string) efakturaFake($this->fake, 'POST', 'invoices', efakturaInvoiceBody($o + ['type' => 'credit_note',
        'original_invoice_id' => ($this->invoice)()['id'], 'items' => [['description' => 'Returned', 'quantity' => '1', 'unit_price' => $net, 'vat_rate' => '23']]]))->data()['data']['id'];
    $this->adopt = fn (string $review, string $id, string $actor = 'manager:4') => $this->source->resolveWithInputs($review, RefundReviewActions::ADOPT, $actor, 'Issued by hand.', ['credit_note' => $id]);
    $this->position = fn (): CorrectionPosition => (new CorrectionQueries())->position(
        $this->s['orderRefs']->metadataFor($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001')['document_id']);
    $this->row = fn (string $like = '%'): object => DB::table('efaktura_credit_notes')->where('refund_ref', 'like', $like)->first();
    $this->review = fn (string $id): string => $this->s['reviews']->find((int) $id)->status;
    // What an adoption stores: the row, the correction and the credit notes in aFina.
    $this->stored = fn (): array => [(array) ($this->row)(), array_map(static fn (CorrectionRecord $c) => [$c->status, $c->documentId, $c->evidence], ($this->position)()->corrections),
        DB::table('afina_documents')->where('kind', LegalDocument::CREDIT_NOTE)->count(), DB::table('afina_document_correction_settlements')->count()];
});

it('adopts the credit note issued by hand: its document, the correction, the refund that settles it, and the row', function () {
    ($this->paid)();
    efakturaFinanceRefund(ACC13B_REFUND);
    $id = ($this->blocked)(['refundId' => ACC13B_REFUND]);
    $note = ($this->byHand)();
    $writes = count($this->fake->writes());

    expect(array_column($this->source->find($id)->actions, 'key'))->toBe([RefundReviewActions::ADOPT, RefundReviewActions::RECORD, RefundReviewActions::CHECK]);

    ($this->adopt)($id, $note);
    $corrections = ($this->position)()->corrections;
    $document = $this->s['queries']->findByExternal('efaktura', $this->s['connection']->id(), 'test', $note);
    $row = ($this->row)();

    expect($corrections)->toHaveCount(1)
        ->and([$corrections[0]->status, $corrections[0]->route, $corrections[0]->documentId, $corrections[0]->issuedOn, $corrections[0]->actor])
        ->toBe([CorrectionRecord::ISSUED, Correction::EXTERNAL, $document->id, '2026-12-08', 'manager:4'])
        ->and($corrections[0]->evidence)->toBe($this->fake->invoice($note)['number_prefix'] . $this->fake->invoice($note)['number'])
        ->and(array_map(static fn (SettlementRecord $s) => [$s->kind, $s->ref, $s->amountMinor, $s->actor], $corrections[0]->settlements))
        ->toBe([[Settlement::REFUND, ACC13B_REFUND, 12300, 'manager:4']])
        ->and(($this->position)()->duties(CorrectionDuty::ISSUE))->toBe([])
        ->and($document->kind)->toBe(LegalDocument::CREDIT_NOTE)
        ->and(array_map(static fn ($l) => $l->relation, $document->links))->toContain('corrects', 'refund')
        ->and([$row->status, $row->credit_note_id, $row->document_id, $row->adopted_by, $row->sent_at, $row->blocked_code])->toBe([CreditNotes::CREATED, $note, $document->id, 'manager:4', null, null])
        ->and($this->s['reviews']->find((int) $id)->resolution)->toBe(['action' => RefundReviewActions::ADOPT, 'document_id' => $document->id])
        ->and(count($this->fake->writes()))->toBe($writes);
});

it('never sends an adopted credit note when the refund is delivered again, and settles what the adoption could not', function () {
    ($this->paid)();
    $id = ($this->blocked)(['refundId' => ACC13B_REFUND]);
    $note = ($this->byHand)();
    // aFina does not know the refund yet: the adoption stands without a settlement.
    ($this->adopt)($id, $note);
    $writes = count($this->fake->writes());

    expect([($this->review)($id), ($this->position)()->corrections[0]->settlements])->toBe(['resolved', []]);

    efakturaFinanceRefund(ACC13B_REFUND);
    $again = ($this->refund)(['refundId' => ACC13B_REFUND]);
    ($this->refund)(['refundId' => ACC13B_REFUND]);

    expect($again->receipt)->toMatchArray(['skipped' => 'adopted', 'credit_note_id' => $note])
        ->and(count($this->fake->writes()))->toBe($writes)
        ->and(($this->position)()->corrections[0]->settlements)->toHaveCount(1)
        ->and(($this->row)()->sent_at)->toBeNull();
});

it('refuses a document that is not the awaited credit note, and stores nothing', function (string $case, string $message) {
    ($this->paid)();
    $id = ($this->blocked)();
    $change = function (string $note, array $values): string {
        foreach ($values as $key => $value) {
            $this->fake->state()->organizations[FakeEfaktura::ORG]['invoices'][$note][$key] = $value;
        }

        return $note;
    };
    $note = match ($case) {
        'no id' => 'not an id',
        'unknown' => '5e1c0d2a-0000-4000-b000-999999999999',
        'an invoice' => ($this->invoice)()['id'],
        'another invoice' => $change(($this->byHand)(), ['original_invoice_id' => '5e1c0d2a-0000-4000-b000-000000000777']),
        'no invoice' => $change(($this->byHand)(), ['original_invoice_id' => null]),
        'another amount' => ($this->byHand)('99.99'),
        'the other sign' => $change(($this->byHand)(), ['total' => -123.0, 'total_without_vat' => -100.0, 'vat_total' => -23.0]),
        'no amount' => $change(($this->byHand)(), ['total' => null]),
        'another VAT' => ($this->byHand)('0', ['items' => [['description' => 'Returned', 'quantity' => '1', 'unit_price' => '123.00', 'vat_rate' => '0']]]),
        'cancelled' => $change(($this->byHand)(), ['status' => 'cancelled']),
        'a draft' => $change(($this->byHand)(), ['status' => 'draft']),
        'another currency' => $change(($this->byHand)(), ['currency' => 'CZK']),
        'no currency' => $change(($this->byHand)(), ['currency' => null]),
        'empty currency' => $change(($this->byHand)(), ['currency' => '']),
        'no date' => $change(($this->byHand)(), ['issue_date' => null]),
    };
    $before = ($this->stored)();

    expect(fn () => ($this->adopt)($id, $note))->toThrow(ReviewException::class, $message)
        ->and(($this->stored)())->toBe($before)
        ->and(($this->review)($id))->toBe('open');
})->with([
    ['no id', 'Give the id'], ['unknown', 'no document with this id'], ['an invoice', 'is no credit note'], ['another invoice', 'does not correct invoice'],
    ['no invoice', 'does not correct invoice'], ['another amount', 'for 122.99, not for 123.00 EUR'], ['the other sign', 'for -123.00, not for 123.00'], ['no amount', 'for ?, not for'],
    ['another VAT', '100.00 and 23.00 EUR are expected'], ['cancelled', 'is cancelled'], ['a draft', 'not issued yet'], ['another currency', 'not in EUR'], ['no currency', 'not in EUR'],
    ['empty currency', 'not in EUR'], ['no date', 'no issue date'],
]);

it('changes nothing when efaktura.sk cannot be read, and adopts on the next try', function () {
    ($this->paid)();
    $id = ($this->blocked)();
    $note = ($this->byHand)();
    $before = ($this->stored)();
    $this->fake->inject(Fault::error(403, 'FORBIDDEN'), 'GET', 'invoices/' . $note);

    expect(fn () => ($this->adopt)($id, $note))->toThrow(ReviewException::class, 'could not be read')
        ->and(($this->stored)())->toBe($before);

    $this->fake->clearFaults();
    ($this->adopt)($id, $note);

    expect(($this->review)($id))->toBe('resolved');
});

it('adopts a credit note with amounts below zero when the account shows them so', function () {
    ($this->setUp)(['refunds' => ['amount_sign' => 'negative']]);
    $this->fake->switch('credit_note_sign', 'negative');
    ($this->paid)();
    $id = ($this->blocked)();

    ($this->adopt)($id, ($this->byHand)('-100.00'));

    expect(($this->position)()->corrections[0]->status)->toBe(CorrectionRecord::ISSUED)
        ->and(($this->review)($id))->toBe('resolved');
});

it('stores the document, the correction and the row together or not at all', function () {
    ($this->paid)();
    $id = ($this->blocked)();
    $note = ($this->byHand)();
    $before = ($this->stored)();
    // The process stops between the K44 record and the row.
    DB::statement("CREATE TRIGGER acc13b_stop BEFORE UPDATE ON efaktura_credit_notes WHEN NEW.adopted_by IS NOT NULL BEGIN SELECT RAISE(ABORT, 'stopped'); END");

    expect(fn () => ($this->adopt)($id, $note))->toThrow(ReviewException::class)
        ->and(($this->stored)())->toBe($before);

    DB::statement('DROP TRIGGER acc13b_stop');
    ($this->adopt)($id, $note);

    expect(($this->review)($id))->toBe('resolved');
});

it('finishes an adoption that stopped before the review was closed, for the same credit note only', function () {
    ($this->paid)();
    efakturaFinanceRefund(ACC13B_REFUND);
    $id = ($this->blocked)(['refundId' => ACC13B_REFUND]);
    [$note, $other] = [($this->byHand)(), ($this->byHand)()];
    DB::statement("CREATE TRIGGER acc13b_stop BEFORE UPDATE ON efaktura_reviews WHEN NEW.status = 'resolved' BEGIN SELECT RAISE(ABORT, 'stopped'); END");

    expect(fn () => ($this->adopt)($id, $note))->toThrow(ReviewException::class);
    DB::statement('DROP TRIGGER acc13b_stop');
    $stopped = ($this->stored)();

    expect([($this->review)($id), ($this->row)()->credit_note_id])->toBe(['open', $note])
        ->and(fn () => ($this->adopt)($id, $other))->toThrow(ReviewException::class, 'No credit note is waited for');

    ($this->adopt)($id, $note);
    $now = ($this->stored)();
    unset($stopped[0]['updated_at'], $now[0]['updated_at']);

    expect($now)->toBe($stopped)->and(($this->review)($id))->toBe('resolved')->and(($this->position)()->corrections[0]->settlements)->toHaveCount(1);
});

it('takes the document to a correction recorded by its number when record_external stopped before the review was closed', function () {
    ($this->paid)();
    $id = ($this->blocked)();
    [$note, $other] = [($this->byHand)(), ($this->byHand)()];
    $number = $this->fake->invoice($note)['number'];
    DB::statement("CREATE TRIGGER acc13b_stop BEFORE UPDATE ON efaktura_reviews WHEN NEW.status = 'resolved' BEGIN SELECT RAISE(ABORT, 'stopped'); END");

    expect(fn () => $this->source->resolveWithInputs($id, RefundReviewActions::RECORD, 'manager:4', 'By hand.', ['evidence' => $number, 'issued_on' => '2026-12-08']))->toThrow(ReviewException::class);
    DB::statement('DROP TRIGGER acc13b_stop');

    expect(fn () => ($this->adopt)($id, $other))->toThrow(ReviewException::class, 'issued or taken back already');
    ($this->adopt)($id, $note);

    expect(($this->position)()->corrections[0])->documentId->toBe(($this->row)()->document_id)->evidence->toBe($number)
        ->and(DB::table('afina_documents')->where('kind', LegalDocument::CREDIT_NOTE)->count())->toBe(1);
});

it('gives one credit note to one of two refunds, also when both are adopted at the same time', function (bool $atOnce) {
    ($this->paid)();
    // Two refunds of an order share the review: each keeps the item as it was shown for its own refund.
    $first = $this->s['reviews']->find((int) ($this->blocked)(['amount' => 6150, 'factId' => 'refund-a']));
    $second = $this->s['reviews']->find((int) ($this->blocked)(['amount' => 6150, 'factId' => 'refund-b']));
    $note = ($this->byHand)('50.00');
    $adopt = fn ($item) => $this->actions->act($item, RefundReviewActions::ADOPT, 'manager:4', 'Issued by hand.', ['credit_note' => $note]);
    $refused = null;

    if ($atOnce) {
        // The second one passes while the first reads the credit note in efaktura.sk.
        $once = false;
        $this->s['http']->globalRequestMiddleware(function ($request) use (&$once, $adopt, $second) {
            if (!$once) {
                $once = true;
                $adopt($second);
            }

            return $request;
        });
    } else {
        $adopt($second);
    }

    try {
        $adopt($first);
    } catch (InvalidArgumentException $e) {
        $refused = $e->getMessage();
    }

    expect($refused)->toContain('belongs to another refund')
        ->and([($this->row)('%refund-a')->status, ($this->row)('%refund-a')->credit_note_id])->toBe([CreditNotes::BLOCKED, null])
        ->and([($this->row)('%refund-b')->status, ($this->row)('%refund-b')->credit_note_id])->toBe([CreditNotes::CREATED, $note])
        ->and(array_map(static fn (CorrectionRecord $c) => $c->status, ($this->position)()->corrections))->toBe([CorrectionRecord::PENDING, CorrectionRecord::ISSUED])
        ->and(DB::table('afina_documents')->where('kind', LegalDocument::CREDIT_NOTE)->count())->toBe(1);
})->with([[false], [true]]);

it('refuses a credit note recorded by its number for another refund already', function (bool $withPrefix) {
    ($this->paid)();
    $first = ($this->blocked)(['amount' => 6150, 'factId' => 'refund-a']);
    $note = ($this->byHand)('50.00');
    $shown = $this->fake->invoice($note);
    $this->source->resolveWithInputs($first, RefundReviewActions::RECORD, 'manager:4', 'By hand.',
        ['evidence' => ($withPrefix ? $shown['number_prefix'] : '') . $shown['number'], 'issued_on' => '2026-12-08']);
    $second = ($this->blocked)(['amount' => 6150, 'factId' => 'refund-b']);

    expect($second)->not->toBe($first)
        ->and(fn () => ($this->adopt)($second, $note))->toThrow(ReviewException::class, 'by its number for another correction')
        ->and(($this->row)('%refund-b')->status)->toBe(CreditNotes::BLOCKED)
        ->and(DB::table('afina_documents')->where('kind', LegalDocument::CREDIT_NOTE)->count())->toBe(0);
})->with([[true], [false]]);

it('waits while another refund of the same amount may have made the credit note', function () {
    ($this->paid)();
    $id = ($this->blocked)(['amount' => 6150, 'factId' => 'refund-a']);
    $this->fake->inject(Fault::error(500, 'INTERNAL'), 'POST', 'invoices');
    ($this->refund)(['amount' => 6150, 'factId' => 'refund-b']);
    $note = ($this->byHand)('50.00');

    expect(($this->row)('%refund-b')->status)->toBe(CreditNotes::PENDING)
        ->and(fn () => ($this->adopt)($id, $note))->toThrow(ReviewException::class, 'it may be this one')
        ->and(($this->row)('%refund-a')->status)->toBe(CreditNotes::BLOCKED);
});

it('no longer lists an adopted credit note among the ones the package did not issue', function (bool $adopted) {
    ($this->setUp)(['invoice' => ['scope' => 'all']]);
    // 100.00 at 23 % and 20.00 at 5 %, without VAT.
    $this->s['orders']->put(efakturaOrder(['customer' => efakturaPerson(), 'total' => 14400,
        'lines' => [efakturaLine(), efakturaLine(['lineKey' => 'l2', 'sku' => 'FLT-200', 'taxRate' => '5', 'unit' => 2000])]]));
    $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured(['amount' => 14400]));
    $mixed = fn (string $fact) => (string) DB::table('efaktura_reviews')->where('code', 'REFUND_MIXED_RATES')->where('subject_key', 'like', '%' . $fact)->value('id');
    $act = fn (string $action, array $inputs) => $this->source->resolveWithInputs($mixed('refund-a'), $action, 'manager:4', 'Returned goods.', $inputs);

    ($this->refund)(['amount' => 2100, 'factId' => 'refund-a']);
    $act(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']);
    $act(RefundReviewActions::CONFIRM, ['proposal' => explode(':', $this->source->find($mixed('refund-a'))->details['proposal'])[0]]);
    $id = ($this->blocked)(['amount' => 2100, 'factId' => 'refund-a']);
    $note = ($this->byHand)('0', ['items' => [['description' => 'Returned', 'quantity' => '1', 'unit_price' => '20.00', 'vat_rate' => '5']]]);
    $adopted ? ($this->adopt)($id, $note)
        : $this->source->resolveWithInputs($id, RefundReviewActions::RECORD, 'manager:4', 'By hand.', ['evidence' => $this->fake->invoice($note)['number'], 'issued_on' => '2026-12-08']);

    ($this->refund)(['amount' => 1230, 'factId' => 'refund-b']);
    $details = $this->source->find($mixed('refund-b'))->details;

    expect($details['invoice_ids'] ?? null)->toBe($adopted ? null : $note)
        ->and($details['line_2'])->toContain('left 0.00');
})->with([[true], [false]]);

it('adopts the credit note of a cancelled order, without a settlement, and never sends it', function (bool $told) {
    $trigger = ['invoice' => ['trigger' => 'on_status', 'supply_statuses' => ['4'], 'delivery_date' => 'trigger_date'], 'orders' => ['cancelled_statuses' => ['5']]];
    ($this->setUp)($trigger);
    $event = fn () => $this->s['delivery']->order($this->s['connection']->id(), new IntegrationEvent(Str::uuid()->toString(), 'OrderUpdated', 1,
        EFAKTURA_TEST_SOURCE, 'order', '1001', null, '2026-12-08T10:00:00.000Z', '2026-12-08T10:00:00.000Z', Str::uuid()->toString(), null, ['environment' => 'test']));
    $this->s['orders']->put(efakturaOrder(['status' => 4]));
    $event();
    efakturaRunOriginalJob($this->s);
    $this->s['orders']->put(efakturaOrder(['status' => 5]));
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');
    $event();
    $id = (string) DB::table('efaktura_reviews')->where('code', 'CANCEL_SENT_INVOICE')->value('id');

    if (!$told) {
        // The worker stopped after the review, before the invoice was closed.
        $meta = $this->s['orderRefs']->metadataFor($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001');
        $this->s['orderRefs']->update($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001', ['void' => ['state' => 'pending', 'by' => 'credit_note', 'at' => $meta['void']['at']]]);
    }

    $note = ($this->byHand)();
    ($this->adopt)($id, $note);
    $writes = count($this->fake->writes());
    $receipt = $event()->receipt;

    expect($receipt)->toMatchArray($told ? ['skipped' => 'invoice_credited'] : ['credited' => true, 'credit_note_id' => $note])
        ->and(count($this->fake->writes()))->toBe($writes)
        ->and([($this->review)($id), ($this->row)()->credit_note_id])->toBe(['resolved', $note])
        ->and([($this->position)()->corrections[0]->status, ($this->position)()->corrections[0]->settlements])->toBe([CorrectionRecord::ISSUED, []])
        ->and($event()->receipt)->toMatchArray(['skipped' => 'invoice_credited']);
})->with([[true], [false]]);

it('needs aFina\'s refund permission and a person: an agent sees the action and cannot take it', function () {
    ($this->paid)();
    $id = ($this->blocked)();
    $note = ($this->byHand)();
    $app = Container::getInstance();
    $loader = new FileLoader(new Filesystem(), efakturaPath('lang'));
    $loader->addNamespace('aFinaEfaktura', efakturaPath('lang'));
    $app->instance('translator', new Translator($loader, 'en'));
    $app->instance('log', $this->s['logger']);
    (new aFinaEfakturaServiceProvider($app))->register();
    $app->instance(RefundReviewActions::class, $this->actions);
    EfakturaTestCore::$manager = 7;
    $act = fn (string $channel, array $permissions) => (function () use ($app, $channel, $permissions, $id, $note) {
        EfakturaTestCore::$permissions = $permissions;

        return (new Operations($app, new Access(7, $channel)))->reviewAct(['source' => 'efaktura', 'id' => $id, 'action' => RefundReviewActions::ADOPT, 'inputs' => ['credit_note' => $note],
            'reason' => 'Issued by hand.', 'confirm' => true], $channel === Access::MCP);
    })();
    $all = [Permissions::VIEW, Permissions::MANAGE, Permissions::REFUND];
    $shown = array_column($this->source->find($id)->toArray()['actions'], null, 'key')[RefundReviewActions::ADOPT];

    expect($shown)->toMatchArray(['permission' => Permissions::REFUND, 'needs_confirm' => true])
        ->and($shown['inputs'][0]['help'])->toContain('review_input_credit_note_help') // aFina's secret mask leaves the key whole
        ->and(isset($shown['people_only']))->toBe(defined(ReviewSources::class . '::FEATURES') && in_array('people_only', ReviewSources::FEATURES, true))
        ->and(fn () => $act(Access::MCP, $all))->toThrow(AdminFailure::class, 'Only a person may')
        // The action refuses an agent itself, for an aFina that does not know actions for people only.
        ->and(fn () => ($this->adopt)($id, $note, 'mcp:7'))->toThrow(ReviewException::class, 'Only a person may adopt')
        ->and(fn () => $act(Access::MANAGER, [Permissions::VIEW, Permissions::MANAGE]))->toThrow(AdminFailure::class)
        ->and(($this->review)($id))->toBe('open');

    $act(Access::MANAGER, $all);

    expect(($this->review)($id))->toBe('resolved')->and(($this->row)()->adopted_by)->toBe('manager:7');
});
