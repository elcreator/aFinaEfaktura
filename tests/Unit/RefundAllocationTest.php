<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * ACC-13: a refund of an invoice of several VAT rates is allocated by a person to the invoice's lines, confirmed and
 * then credited at the lines' own rates; a credit note efaktura.sk did not take stays a duty until it is recorded.
 */

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem as AfinaReviewItem;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFinaEfaktura\Refunds\LineAllocation;
use Elcreator\aFinaEfaktura\Refunds\RefundAllocations;
use Elcreator\aFinaEfaktura\Refunds\RefundReviewActions;
use Elcreator\aFinaEfaktura\Review\EfakturaReviewSource;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Elcreator\aFinaEfaktura\Testing\Fault;
use Illuminate\Support\Facades\DB;

// ---- Allocating to lines ----------------------------------------------------------------------------------------

/** An invoice priced with VAT: two lines named alike at 10 % and 23 %, shipping and a discount. */
function acc13Invoice(bool $gross = true): array
{
    $key = $gross ? 'unit_price_gross' : 'unit_price';

    return ['prices_include_vat' => $gross, 'items' => [
        ['description' => 'Book', 'quantity' => '2', 'unit' => 'ks', $key => '40.00', 'vat_rate' => '10'],
        ['description' => 'Book', 'quantity' => '1', 'unit' => 'ks', $key => '30.00', 'vat_rate' => '23'],
        ['description' => 'Shipping', 'quantity' => '1', 'unit' => 'ks', $key => '5.00', 'vat_rate' => '23'],
        ['description' => 'Discount', 'quantity' => '1', 'unit' => 'ks', $key => '-4.00', 'vat_rate' => '10'],
    ]];
}

function acc13Propose(string $input, int $amount, array $consumed = [], int $sign = 1, ?array $invoice = null): array
{
    $invoice ??= acc13Invoice();

    return LineAllocation::propose(LineAllocation::lines($invoice, 'EUR'), $invoice['prices_include_vat'], LineAllocation::parse($input, 'EUR'), $consumed, $amount, 'EUR', $sign);
}

it('tells two lines of the same name apart by position and rate, and credits each at its own rate', function () {
    $lines = LineAllocation::lines(acc13Invoice(), 'EUR');
    $proposal = acc13Propose('2=30.00', 3000);

    expect(array_map(static fn (array $l) => [$l['line'], $l['description'], $l['rate'], $l['gross_minor']], $lines))
        ->toBe([[1, 'Book', '10', 8000], [2, 'Book', '23', 3000], [3, 'Shipping', '23', 500], [4, 'Discount', '10', -400]])
        ->and($lines[0]['fingerprint'])->not->toBe($lines[1]['fingerprint'])
        ->and($proposal['items'])->toBe([['description' => 'Book', 'quantity' => '1', 'unit' => 'ks', 'unit_price_gross' => '30.00', 'vat_rate' => '23']])
        ->and(acc13Propose('1=30.00', 3000)['items'][0]['vat_rate'])->toBe('10');
});

it('credits part of the shipping and a share of the discount, whole units where they fit', function () {
    $proposal = acc13Propose('1=40.00; 3=2.50; 4=-2.00', 4050);

    expect($proposal['items'])->toBe([
        ['description' => 'Book', 'quantity' => '1', 'unit' => 'ks', 'unit_price_gross' => '40.00', 'vat_rate' => '10'],
        ['description' => 'Shipping', 'quantity' => '1', 'unit' => 'ks', 'unit_price_gross' => '2.50', 'vat_rate' => '23'],
        ['description' => 'Discount', 'quantity' => '1', 'unit' => 'ks', 'unit_price_gross' => '-2.00', 'vat_rate' => '10'],
    ])
        ->and($proposal['allocation'])->toBe([1 => 4000, 3 => 250, 4 => -200])
        ->and($proposal['proposal'])->toMatch('/^[0-9A-F]{10}$/')
        // Both books of line 1 at once are two units; the sign of the prices follows `refunds.amount_sign`.
        ->and(acc13Propose('1=80.00', 8000)['items'][0])->toMatchArray(['quantity' => '2', 'unit_price_gross' => '40.00'])
        ->and(array_column(acc13Propose('1=40.00; 4=-2.00', 3800, sign: -1)['items'], 'unit_price_gross'))->toBe(['-40.00', '2.00']);
});

it('refuses more than is left of a line, the wrong sign, another sum and lines it does not know', function (string $input, int $amount, array $consumed, string $message) {
    expect(fn () => acc13Propose($input, $amount, $consumed))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'more than the line' => ['3=5.01', 501, [], 'Line 3 can give back at most 5.00'],
    'more than is left after another refund' => ['1=50.00', 5000, [1 => 4000], 'Line 1 can give back at most 40.00'],
    'a discount above what it gave' => ['1=40.00; 4=-5.00', 3500, [], 'Line 4 can give back at most -4.00'],
    'a discount given back as goods' => ['4=2.00', 200, [], 'Line 4 can give back'],
    'another sum' => ['1=40.00', 4100, [], 'The lines give back 40.00, the refund is 41.00'],
    'an unknown line' => ['9=1.00', 100, [], 'The invoice has no line 9; it has 4 lines'],
]);

it('refuses input that is no line=amount list', function (string $input, string $message) {
    expect(fn () => LineAllocation::parse($input, 'EUR'))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'empty' => [' ; ', 'line=amount pairs'],
    'no amount' => ['1', 'line=amount pairs'],
    'line zero' => ['0=1.00', 'line=amount pairs'],
    'a line twice' => ['1=1.00; 1=2.00', 'Line 1 is given twice'],
    'more decimals than the currency' => ['1=1.001', 'no exact EUR amount'],
]);

it('refuses an amount that no net price gives, or that efaktura.sk would round to another total', function () {
    $net = acc13Invoice(false);

    // 0.08 with VAT at 23 %: 0.07 gives 0.09, 0.06 gives 0.07.
    expect(fn () => acc13Propose('3=0.08', 8, invoice: $net))->toThrow(InvalidArgumentException::class, 'No price without VAT of line 3')
        // 0.09 + 0.09: each line is 0.07 + 0.02 VAT, but 0.14 at 23 % is 0.03 VAT once per rate.
        ->and(fn () => acc13Propose('2=0.09; 3=0.09', 18, invoice: $net))->toThrow(InvalidArgumentException::class, 'another total once the VAT is rounded')
        ->and(acc13Propose('2=36.90', 3690, invoice: $net)['items'][0])->toMatchArray(['quantity' => '1', 'unit_price' => '30.00', 'vat_rate' => '23'])
        // Both books of line 1 at 40.00 without VAT, 44.00 with it.
        ->and(acc13Propose('1=88.00', 8800, invoice: $net)['items'][0])->toMatchArray(['quantity' => '2', 'unit_price' => '40.00', 'vat_rate' => '10']);
});

// ---- The refund of an invoice of several rates ------------------------------------------------------------------

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = ['invoice' => ['scope' => 'all']]): void {
        $this->s = efakturaExport($this->fake, $package);
        $this->actions = new RefundReviewActions($this->s['reviews'], new RefundAllocations(), $this->s['repo'], $this->s['settings'], $this->s['clock']);
        $this->source = new EfakturaReviewSource($this->s['reviews'], null, fn () => $this->actions);
    };
    ($this->setUp)();
    // Two lines named alike: 100.00 at 23 % (123.00) and 20.00 at 5 % (21.00), priced without VAT.
    $this->mixed = function (): void {
        $this->s['orders']->put(efakturaOrder(['customer' => efakturaPerson(), 'total' => 14400,
            'lines' => [efakturaLine(), efakturaLine(['lineKey' => 'l2', 'sku' => 'FLT-200', 'taxRate' => '5', 'unit' => 2000])]]));
        $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured(['amount' => 14400]));
    };
    $this->refund = fn (array $o = []) => $this->s['delivery']->refund($this->s['connection']->id(), efakturaRefunded($o + ['amount' => 2100]));
    $this->invoice = fn () => array_values(array_filter($this->fake->invoices(), static fn (array $i) => $i['type'] === 'invoice'))[0];
    $this->credits = fn () => array_values(array_filter($this->fake->invoices(), static fn (array $i) => $i['type'] === 'credit_note'));
    $this->item = function (string $fact = 'refund-fact-1'): AfinaReviewItem {
        $id = DB::table('efaktura_reviews')->where('code', 'REFUND_MIXED_RATES')->where('subject_key', 'like', '%' . $fact)->orderByDesc('id')->value('id');

        return $this->source->find((string) $id) ?? throw new RuntimeException('no open review');
    };
    $this->act = fn (string $action, array $inputs, string $fact = 'refund-fact-1') => $this->source->resolveWithInputs(($this->item)($fact)->id, $action, 'manager:4', 'Returned goods.', $inputs);
    $this->code = fn (string $fact = 'refund-fact-1'): string => explode(':', ($this->item)($fact)->details['proposal'])[0];
});

it('shows the invoice\'s lines, proposes the credit note, and issues it at the lines\' own rates once confirmed', function () {
    ($this->mixed)();

    $parked = ($this->refund)();
    $item = ($this->item)();
    $names = array_column(($this->invoice)()['items'], 'description');

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES'])
        ->and($names[0])->toBe($names[1])
        ->and(array_map(static fn ($a) => [$a->key, $a->permission], $item->actions))->toBe([[RefundReviewActions::ALLOCATE, Permissions::REFUND]])
        ->and($item->details)->toMatchArray(['reason' => 'no_lines', 'amount_minor' => 2100])
        ->and($item->details['line_1'])->toContain('VAT 23 · 123.00 · left 123.00')
        ->and($item->details['line_2'])->toContain('VAT 5 · 21.00 · left 21.00')
        ->and($item->remedy)->toContain('Allocate the refund')
        // Refunded on 2026-12-08: 15 days after the end of December (LB-SK-VAT-CREDIT).
        ->and($item->deadline)->toBe('2027-01-15');

    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']);
    $proposed = ($this->item)();

    expect(array_column($proposed->actions, 'key'))->toBe([RefundReviewActions::ALLOCATE, RefundReviewActions::CONFIRM])
        ->and($proposed->details['proposal'])->toEndWith(': line 2: 1 × 20.00, VAT 5, 21.00 with VAT')
        ->and($proposed->details['proposal_vat'])->toBe('VAT 5: base 20.00, VAT 1.00')
        ->and(($this->credits)())->toBe([]);

    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => strtolower(($this->code)())]);
    $outcome = ($this->refund)();
    $credit = ($this->credits)()[0];
    $correction = (new CorrectionQueries())->find($outcome->receipt['correction_id']);

    expect(DB::table('efaktura_reviews')->where('code', 'REFUND_MIXED_RATES')->value('status'))->toBe('resolved')
        ->and($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($credit['items'])->toBe([['description' => $names[1], 'quantity' => '1', 'unit' => ($this->invoice)()['items'][1]['unit'], 'unit_price' => '20.00', 'vat_rate' => '5']])
        ->and($credit['total'])->toBe(21.0)
        ->and(array_map(static fn (CorrectionLine $l) => [$l->rate, $l->baseDeltaMinor, $l->vatDeltaMinor], $correction->lines))->toBe([['5', -2000, -100]])
        ->and(DB::table(RefundAllocations::TABLE)->value('confirmed_by'))->toBe('manager:4');
});

it('keeps a proposal waiting for its confirmation when the refund runs again', function () {
    ($this->mixed)();
    ($this->refund)();
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']);
    $code = ($this->code)();

    $again = ($this->refund)();
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => $code]);

    expect($again->code)->toBe('REFUND_MIXED_RATES')
        ->and(($this->refund)()->receipt)->toHaveKey('credit_note_id');
});

it('confirms once: a second confirmation and a redelivery issue nothing more', function () {
    ($this->mixed)();
    ($this->refund)();
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']);
    $id = ($this->item)()->id;
    $code = ($this->code)();
    $this->source->resolveWithInputs($id, RefundReviewActions::CONFIRM, 'manager:4', 'Returned goods.', ['proposal' => $code]);

    expect(fn () => $this->source->resolveWithInputs($id, RefundReviewActions::CONFIRM, 'manager:4', 'Again.', ['proposal' => $code]))
        ->toThrow(ReviewException::class, 'does not exist or is closed');

    ($this->refund)();
    $again = ($this->refund)();

    expect(($this->credits)())->toHaveCount(1)
        ->and($again->kind)->toBe(DeliveryOutcome::SUCCEEDED);
});

it('confirms the allocation only together with closing its review, which wakes the refund once both are committed', function (bool $manager) {
    ($this->mixed)();
    ($this->refund)();
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']);
    $item = $this->s['reviews']->find((int) ($this->item)()->id);
    $code = ($this->code)();
    $woken = fn (): bool => DB::table('afina_wake_signals')->where('subject_key', ReviewQueue::wakeSubject($item->id)->key())->exists();
    $manager || DB::connection()->unsetTransactionManager();

    // Closing the review fails after the confirmation: a blank reason is refused.
    expect(fn () => $this->actions->act($item, RefundReviewActions::CONFIRM, 'manager:4', ' ', ['proposal' => $code]))->toThrow(InvalidArgumentException::class)
        ->and(DB::table(RefundAllocations::TABLE)->value('status'))->toBe(RefundAllocations::PROPOSED)
        ->and($this->actions->reviewActions($item))->toContain(RefundReviewActions::CONFIRM)
        ->and($woken())->toBeFalse();

    $this->actions->act($item, RefundReviewActions::CONFIRM, 'manager:4', 'Returned goods.', ['proposal' => $code]);
    $manager || DB::connection()->setTransactionManager(new \Illuminate\Database\DatabaseTransactionsManager());

    expect(DB::table(RefundAllocations::TABLE)->value('status'))->toBe(RefundAllocations::CONFIRMED)
        ->and($this->s['reviews']->find($item->id)->status)->toBe('resolved')
        ->and($woken())->toBeTrue()
        ->and(($this->refund)()->receipt)->toHaveKey('credit_note_id');
})->with(['after-commit callbacks' => true, 'no transactions manager' => false]);

it('keeps two refunds of the same amount apart and never lets them take more of a line than it had', function () {
    ($this->mixed)();
    ($this->refund)(['factId' => 'refund-a']);
    ($this->refund)(['factId' => 'refund-b']);

    // Both propose the whole second line; the first to confirm takes it.
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00'], 'refund-a');
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00'], 'refund-b');
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)('refund-a')], 'refund-a');

    expect(fn () => ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)('refund-b')], 'refund-b'))
        ->toThrow(ReviewException::class, 'Line 2 can give back at most 0.00')
        ->and(($this->item)('refund-b')->details['line_2'])->toContain('left 0.00')
        ->and(fn () => ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=1.00; 1=20.00'], 'refund-b'))->toThrow(ReviewException::class, 'Line 2 can give back at most 0.00');

    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '1=21.00'], 'refund-b');
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)('refund-b')], 'refund-b');
    ($this->refund)(['factId' => 'refund-a']);
    ($this->refund)(['factId' => 'refund-b']);

    expect(array_map(static fn (array $c) => [$c['total'], $c['items'][0]['vat_rate']], ($this->credits)()))->toBe([[21.0, '5'], [21.0, '23']]);
});

it('opens the refund again for a credit note made in efaktura.sk after the confirmation, and issues once a person saw it', function () {
    ($this->mixed)();
    ($this->refund)();
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']);
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)()]);
    $external = efakturaFake($this->fake, 'POST', 'invoices', efakturaInvoiceBody(['type' => 'credit_note', 'original_invoice_id' => ($this->invoice)()['id'],
        'items' => [['description' => 'Water filter', 'quantity' => '1', 'unit_price' => '10.00', 'vat_rate' => '23']]]))->data()['data']['id'] ?? null;

    $parked = ($this->refund)();
    $item = ($this->item)();

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES'])
        ->and($item->details)->toMatchArray(['reason' => 'external_credit', 'invoice_ids' => $external])
        ->and(array_column($item->actions, 'key'))->toBe([RefundReviewActions::ALLOCATE])
        ->and(count(($this->credits)()))->toBe(1);

    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']);
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)()]);
    $outcome = ($this->refund)();

    expect($outcome->receipt)->toHaveKey('credit_note_id')
        ->and(count(($this->credits)()))->toBe(2);
});

it('checks the confirmed allocation again right before the request, and opens it again when the package credited the invoice otherwise', function () {
    ($this->mixed)();
    ($this->refund)();
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']);
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)()]);
    // A credit note of the package without lines, as a cancelled order's, held meanwhile.
    DB::table('efaktura_credit_notes')->insert(['connection_id' => $this->s['connection']->id(), 'environment' => 'test', 'refund_ref' => 'cancel/' . ($this->invoice)()['id'],
        'commerce_source' => EFAKTURA_TEST_SOURCE, 'order_local_id' => '1001', 'invoice_id' => ($this->invoice)()['id'], 'amount_minor' => 100, 'currency' => 'EUR',
        'draft' => '{}', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

    $parked = ($this->refund)();

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES'])
        ->and(($this->item)()->details['reason'])->toBe('credited_otherwise')
        ->and(DB::table(RefundAllocations::TABLE)->value('status'))->toBe(RefundAllocations::OPEN)
        ->and(DB::table('efaktura_credit_notes')->where('refund_ref', 'like', '%refund-fact-1')->exists())->toBeFalse()
        ->and(($this->credits)())->toBe([])
        ->and(fn () => ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']))->toThrow(ReviewException::class, 'without lines');
});

it('ends a refund whose review a person closed without an allocation, and leaves an older review without actions', function () {
    ($this->mixed)();
    ($this->refund)();
    $this->source->resolve(($this->item)()->id, 'manager:4', 'Credited by hand.');

    $outcome = ($this->refund)();
    $old = $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'REFUND_MIXED_RATES', 'order:' . rawurlencode(EFAKTURA_TEST_SOURCE) . ':1002', ['order_id' => '1002']);
    $listed = $this->source->find((string) $old->id);

    expect($outcome->receipt)->toMatchArray(['skipped' => 'reviewed'])
        ->and(($this->credits)())->toBe([])
        ->and([$listed->actions, $listed->closableBy])->toBe([[], AfinaReviewItem::CLOSABLE_ANY]);
});

it('opens a confirmed refund again when two lines alike change places, even if their names differ only past the first 60 characters', function () {
    ($this->mixed)();
    ($this->refund)();
    $name = str_repeat('Water filter cartridge, replacement pack for the kitchen tap, ', 2);
    $items = [
        ['description' => $name . 'red', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '20.00', 'vat_rate' => '5'],
        ['description' => $name . 'blue', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '20.00', 'vat_rate' => '5'],
        ['description' => 'Water filter', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '100.00', 'vat_rate' => '23'],
    ];
    $id = ($this->invoice)()['id'];
    $change = fn (array $items) => (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => $items]))->call($this->fake);
    $change($items);
    ($this->refund)();
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '1=21.00']);
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)()]);
    $change([$items[1], $items[0], $items[2]]);

    $parked = ($this->refund)();

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES'])
        ->and(($this->item)()->details['reason'])->toBe('lines_changed')
        ->and(($this->credits)())->toBe([]);
});

it('refuses to allocate a refund by the lines of another refund confirmed before the invoice\'s lines changed places', function () {
    ($this->mixed)();
    ($this->refund)(['factId' => 'refund-a']);
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00'], 'refund-a');
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)('refund-a')], 'refund-a');
    ($this->refund)(['factId' => 'refund-a']);
    $id = ($this->invoice)()['id'];
    $items = ($this->invoice)()['items'];
    // The 5 % line refund-a credited is line 1 now.
    (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => [$items[1], $items[0]]]))->call($this->fake);

    $parked = ($this->refund)(['factId' => 'refund-b']);

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES'])
        ->and(($this->item)('refund-b')->details['line_1'])->toContain('VAT 5 · 21.00 · left ?')
        ->and(fn () => ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '1=21.00'], 'refund-b'))->toThrow(ReviewException::class, 'before they changed in efaktura.sk')
        ->and(($this->credits)())->toHaveCount(1);
});

it('opens a confirmed refund again when another refund of the invoice was confirmed on lines that changed since', function () {
    ($this->mixed)();
    ($this->refund)(['factId' => 'refund-a']);
    ($this->refund)(['factId' => 'refund-b']);
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00'], 'refund-a');
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)('refund-a')], 'refund-a');
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '1=21.00'], 'refund-b');
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)('refund-b')], 'refund-b');
    ($this->refund)(['factId' => 'refund-a']);
    // As if refund-a had been confirmed on another line 2, in a race with an edit of the invoice.
    $row = DB::table(RefundAllocations::TABLE)->where('refund_ref', 'like', '%refund-a')->first();
    $lines = json_decode($row->lines, true);
    $lines[1]['fingerprint'] = str_repeat('0', 16);
    DB::table(RefundAllocations::TABLE)->where('id', $row->id)->update(['lines' => json_encode($lines)]);

    $parked = ($this->refund)(['factId' => 'refund-b']);

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES'])
        ->and(($this->item)('refund-b')->details['reason'])->toBe('lines_edited')
        ->and(($this->credits)())->toHaveCount(1);
});

it('shows the start and the end of a long line name, so two lines that differ only at the end look different', function () {
    $name = str_repeat('Water filter cartridge, replacement pack for the kitchen tap, ', 2);

    expect(LineAllocation::shortName($name . 'red'))->toBe('Water filter cartridge, replacement pack…he kitchen tap, red')
        ->and(LineAllocation::shortName($name . 'blue'))->toBe('Water filter cartridge, replacement pack…e kitchen tap, blue')
        ->and(mb_strlen(LineAllocation::shortName($name . 'blue')))->toBe(60)
        ->and(LineAllocation::shortName(str_repeat('ž', 60)))->toBe(str_repeat('ž', 60))
        ->and(LineAllocation::shortName(str_repeat('ž', 61)))->toBe(str_repeat('ž', 40) . '…' . str_repeat('ž', 19));

    ($this->mixed)();
    $id = ($this->invoice)()['id'];
    (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => [
        ['description' => $name . 'red', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '20.00', 'vat_rate' => '5'],
        ['description' => $name . 'blue', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '20.00', 'vat_rate' => '5'],
        ['description' => 'Water filter', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '100.00', 'vat_rate' => '23'],
    ]]))->call($this->fake);
    ($this->refund)();
    $details = ($this->item)()->details;

    expect($details['line_1'])->toStartWith('Water filter cartridge, replacement pack…he kitchen tap, red · ')
        ->and($details['line_2'])->toStartWith('Water filter cartridge, replacement pack…e kitchen tap, blue · ');
});

it('credits a line under its whole name and shortens it only in the review', function () {
    ($this->mixed)();
    ($this->refund)();
    $name = 'Water filter cartridge, replacement pack for the kitchen tap, model WF-2000-XL';
    $id = ($this->invoice)()['id'];
    (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => [
        ['description' => $name, 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '20.00', 'vat_rate' => '5'],
        ['description' => 'Water filter', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '100.00', 'vat_rate' => '23'],
    ]]))->call($this->fake);
    ($this->refund)();

    expect(($this->item)()->details['line_1'])->toStartWith('Water filter cartridge, replacement pack…p, model WF-2000-XL · ');

    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '1=21.00']);
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)()]);

    expect(($this->refund)()->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->credits)()[0]['items'][0]['description'])->toBe($name);
});

it('drops a confirmed allocation whose invoice lines can no longer be read, so closing the review ends the refund', function () {
    ($this->mixed)();
    ($this->refund)();
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']);
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)()]);
    $id = ($this->invoice)()['id'];
    // A line without a price: nothing can be allocated to the lines any more.
    (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => [
        ['description' => 'Water filter', 'quantity' => '1', 'unit' => 'ks', 'vat_rate' => '5'],
        ['description' => 'Water filter', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '100.00', 'vat_rate' => '23'],
    ]]))->call($this->fake);

    $parked = ($this->refund)();
    $item = ($this->item)();
    $row = (new RefundAllocations())->find($this->s['connection']->id(), DB::table(RefundAllocations::TABLE)->value('refund_ref'));

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES'])
        ->and($item->details['reason'])->toBe('lines_unknown')
        ->and($item->actions)->toBe([])
        ->and([$row->status, $row->lines, $row->allocation, $row->proposal, $row->confirmed_by])->toBe([RefundAllocations::OPEN, [], null, null, null])
        ->and((new RefundAllocations())->consumed($this->s['connection']->id(), $id, 'another'))->toBe([]);

    $this->source->resolve($item->id, 'manager:4', 'Credited by hand.');
    $outcome = ($this->refund)();

    expect($outcome->receipt)->toMatchArray(['skipped' => 'reviewed'])
        ->and(DB::table('efaktura_reviews')->where('code', 'REFUND_MIXED_RATES')->where('status', 'open')->exists())->toBeFalse()
        ->and(($this->credits)())->toBe([]);
});

it('keeps a refund on its review when the invoice becomes single-rate before the confirmation, and issues only what is confirmed', function () {
    ($this->mixed)();
    ($this->refund)();
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']);
    $id = ($this->invoice)()['id'];
    (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => [
        ['description' => 'Water filter', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '100.00', 'vat_rate' => '23'],
        ['description' => 'Filter cartridge', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '20.00', 'vat_rate' => '23'],
    ]]))->call($this->fake);

    $parked = ($this->refund)();
    $item = ($this->item)();

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES'])
        ->and(array_column($item->actions, 'key'))->toBe([RefundReviewActions::ALLOCATE])
        ->and($item->details['line_2'])->toContain('VAT 23 · 24.60')
        ->and(($this->credits)())->toBe([]);

    $this->source->resolve($item->id, 'manager:4', 'Credited by hand.');

    expect(($this->refund)()->receipt)->toMatchArray(['skipped' => 'reviewed'])
        ->and(($this->credits)())->toBe([]);
});

it('keeps a refund on its review when its unreadable invoice becomes single-rate, and ends it once a person closed the review', function () {
    ($this->mixed)();
    $id = ($this->invoice)()['id'];
    (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => [
        ['description' => 'Water filter', 'quantity' => '1', 'unit' => 'ks', 'vat_rate' => '5'],
        ['description' => 'Water filter', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '100.00', 'vat_rate' => '23'],
    ]]))->call($this->fake);
    ($this->refund)();
    $single = [
        ['description' => 'Water filter', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '100.00', 'vat_rate' => '23'],
        ['description' => 'Filter cartridge', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '20.00', 'vat_rate' => '23'],
    ];
    (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => $single]))->call($this->fake);

    $parked = ($this->refund)();

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES'])
        ->and(($this->credits)())->toBe([]);

    $this->source->resolve(($this->item)()->id, 'manager:4', 'Credited by hand.');

    expect(($this->refund)()->receipt)->toMatchArray(['skipped' => 'reviewed'])
        ->and(($this->credits)())->toBe([]);
});

it('opens a confirmed allocation again when the invoice becomes single-rate, and credits the lines confirmed then', function () {
    ($this->mixed)();
    ($this->refund)();
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']);
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)()]);
    $id = ($this->invoice)()['id'];
    (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => [
        ['description' => 'Water filter', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '100.00', 'vat_rate' => '23'],
        ['description' => 'Filter cartridge', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '20.00', 'vat_rate' => '23'],
    ]]))->call($this->fake);

    $parked = ($this->refund)();

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES'])
        ->and(($this->item)()->details['reason'])->toBe('lines_changed')
        ->and(($this->credits)())->toBe([]);

    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '1=21.00']);
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)()]);

    expect(($this->refund)()->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_column(($this->credits)(), 'items'))->toHaveCount(1)
        ->and(($this->credits)()[0]['items'][0]['description'])->toBe('Water filter');
});

it('pages through an invoice of more lines than the details hold, and allocates to any of them', function () {
    ($this->mixed)();
    ($this->refund)();
    $id = ($this->invoice)()['id'];
    $items = array_map(static fn (int $n) => ['description' => "Part {$n}", 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '20.00', 'vat_rate' => $n === 1 ? '23' : '5'], range(1, 30));
    (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => $items]))->call($this->fake);
    ($this->refund)();
    $first = ($this->item)();

    expect(array_map(static fn ($a) => [$a->key, $a->permission], $first->actions))->toBe([[RefundReviewActions::ALLOCATE, Permissions::REFUND], [RefundReviewActions::SHOW_LINES, null]])
        ->and($first->details)->toHaveKey('line_1')->not->toHaveKey('line_30')
        ->and((int) $first->details['lines_more'] + count(preg_grep('/^line_\d+$/', array_keys($first->details))))->toBe(30);

    ($this->act)(RefundReviewActions::SHOW_LINES, ['from' => '25']);
    $page = ($this->item)();

    expect($page->details)->toMatchArray(['lines_from' => 25])
        ->and(array_values(preg_grep('/^line_\d+$/', array_keys($page->details))))->toBe(['line_25', 'line_26', 'line_27', 'line_28', 'line_29', 'line_30'])
        ->and($page->details['line_30'])->toStartWith('Part 30 · ')
        ->and($page->details)->not->toHaveKey('lines_more');

    foreach (['0', '31', 'x', ''] as $from) {
        expect(fn () => ($this->act)(RefundReviewActions::SHOW_LINES, ['from' => $from]))->toThrow(ReviewException::class, 'from 1 to 30');
    }

    // Running again keeps the page; an invoice of fewer lines shows from its last one.
    ($this->refund)();
    expect(($this->item)()->details['lines_from'])->toBe(25);
    (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => array_slice($items, 0, 20)]))->call($this->fake);
    ($this->refund)();
    expect(array_values(preg_grep('/^line_\d+$/', array_keys(($this->item)()->details))))->toBe(['line_20']);

    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '20=21.00']);
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)()]);

    expect(($this->refund)()->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->credits)()[0]['items'][0]['description'])->toBe('Part 20');
});

it('shows an invoice that shrank to lines that all fit from its first line, whatever page was asked before', function () {
    ($this->mixed)();
    ($this->refund)();
    $id = ($this->invoice)()['id'];
    $items = array_map(static fn (int $n) => ['description' => "Part {$n}", 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '20.00', 'vat_rate' => $n === 1 ? '23' : '5'], range(1, 30));
    (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => $items]))->call($this->fake);
    ($this->refund)();
    ($this->act)(RefundReviewActions::SHOW_LINES, ['from' => '25']);
    (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => array_slice($items, 0, RefundReviewActions::LINES_FIT)]))->call($this->fake);
    ($this->refund)();
    $item = ($this->item)();

    expect(array_values(preg_grep('/^line_\d+$/', array_keys($item->details))))->toBe(array_map(static fn (int $n) => 'line_' . $n, range(1, RefundReviewActions::LINES_FIT)))
        ->and(array_column($item->actions, 'key'))->toBe([RefundReviewActions::ALLOCATE]);
});

it('pages through more credit notes made in efaktura.sk than one detail holds before a confirmation', function () {
    ($this->mixed)();
    $invoiceId = ($this->invoice)()['id'];
    $external = [];

    foreach (range(1, 25) as $n) {
        $external[] = (string) efakturaFake($this->fake, 'POST', 'invoices', efakturaInvoiceBody(['type' => 'credit_note', 'original_invoice_id' => $invoiceId,
            'items' => [['description' => "Goodwill {$n}", 'quantity' => '1', 'unit_price' => '0.01', 'vat_rate' => '23']]]))->data()['data']['id'];
    }

    sort($external);
    ($this->refund)();
    $first = ($this->item)();

    expect(array_map(static fn ($a) => [$a->key, $a->permission], $first->actions))->toBe([[RefundReviewActions::ALLOCATE, Permissions::REFUND], [RefundReviewActions::SHOW_CREDITS, null]])
        ->and($first->details['invoice_ids'])->toBe(implode(',', array_slice($external, 0, 20)))
        ->and($first->details['credits_more'])->toBe('5')
        ->and($first->details)->toHaveKeys(['line_1', 'line_2']);

    ($this->act)(RefundReviewActions::SHOW_CREDITS, ['first_credit' => '21']);
    $page = ($this->item)();

    expect($page->details)->toMatchArray(['credits_from' => 21, 'invoice_ids' => implode(',', array_slice($external, 20))])
        ->and($page->details)->not->toHaveKey('credits_more');

    foreach (['0', '26', 'x'] as $from) {
        expect(fn () => ($this->act)(RefundReviewActions::SHOW_CREDITS, ['first_credit' => $from]))->toThrow(ReviewException::class, 'from 1 to 25');
    }

    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']);
    expect(array_column(($this->item)()->actions, 'key'))->toBe([RefundReviewActions::ALLOCATE, RefundReviewActions::CONFIRM, RefundReviewActions::SHOW_CREDITS])
        ->and(count(($this->item)()->details))->toBeLessThanOrEqual(20);
    ($this->act)(RefundReviewActions::CONFIRM, ['proposal' => ($this->code)()]);

    expect(($this->refund)()->kind)->toBe(DeliveryOutcome::SUCCEEDED);
});

it('keeps an invoice of more lines than always fit pageable when the review shows many credit notes and a proposal', function () {
    ($this->mixed)();
    $id = ($this->invoice)()['id'];
    $items = array_map(static fn (int $n) => ['description' => "Part {$n}", 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '20.00', 'vat_rate' => $n === 1 ? '23' : '5'],
        range(1, RefundReviewActions::LINES_FIT));
    (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => $items]))->call($this->fake);

    foreach (range(1, 25) as $n) {
        efakturaFake($this->fake, 'POST', 'invoices', efakturaInvoiceBody(['type' => 'credit_note', 'original_invoice_id' => $id,
            'items' => [['description' => "Goodwill {$n}", 'quantity' => '1', 'unit_price' => '0.01', 'vat_rate' => '23']]]));
    }

    ($this->refund)();
    ($this->act)(RefundReviewActions::SHOW_CREDITS, ['first_credit' => '2']);
    ($this->act)(RefundReviewActions::ALLOCATE, ['lines' => '2=21.00']);
    // As wired in production, the refund's delivery (ACC-13c) takes one more detail.
    $this->actions = new RefundReviewActions($this->s['reviews'], new RefundAllocations(), $this->s['repo'], $this->s['settings'], $this->s['clock'], parks: new \Elcreator\aFinaEfaktura\Refunds\RefundParks());
    $item = ($this->item)();

    expect($item->details)->toHaveKey('delivery')
        ->and(array_column($item->actions, 'key'))->not->toContain(RefundReviewActions::SHOW_LINES)
        ->and($item->details)->not->toHaveKey('lines_more')
        ->and($item->details)->toHaveKey('line_' . RefundReviewActions::LINES_FIT)
        ->and(count($item->details))->toBeLessThanOrEqual(20);
});

// ---- A credit note efaktura.sk did not take ---------------------------------------------------------------------

it('keeps a credit note efaktura.sk refused open until it is recorded by the external route from the review', function () {
    ($this->setUp)(['refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]]);
    $this->s['orders']->put(efakturaOrder());
    $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
    efakturaRunOriginalJob($this->s);
    $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');
    ($this->refund)(['amount' => 12300]);
    $id = (string) DB::table('efaktura_reviews')->where('code', 'CREDIT_NOTE_BLOCKED')->value('id');
    $item = $this->source->find($id);
    $act = fn (string $action, array $inputs = []) => $this->source->resolveWithInputs($id, $action, 'manager:4', 'Issued by hand.', $inputs);

    expect(array_column($item->actions, 'key'))->toBe([RefundReviewActions::RECORD, RefundReviewActions::CHECK])
        ->and($item->closableBy)->toBe(AfinaReviewItem::CLOSABLE_ACTIONS_ONLY)
        ->and(fn () => $this->source->resolve($id, 'manager:4', 'Done.'))->toThrow(ReviewException::class, 'closes once the credit note has an outcome')
        ->and(fn () => $this->source->dismiss($id, 'manager:4', 'Done.'))->toThrow(ReviewException::class, 'closes once the credit note has an outcome')
        ->and(fn () => $act(RefundReviewActions::RECORD, ['evidence' => 'DOB-2026-8', 'issued_on' => '2026-12-09']))->toThrow(ReviewException::class, 'not in the future')
        ->and(fn () => $act(RefundReviewActions::RECORD, ['evidence' => '', 'issued_on' => '2026-12-08']))->toThrow(ReviewException::class, 'number of the credit note');

    $act(RefundReviewActions::CHECK);

    expect($this->s['reviews']->find((int) $id)->status)->toBe('open')
        ->and($this->s['reviews']->find((int) $id)->details['recheck'])->toBe('pending');

    $act(RefundReviewActions::RECORD, ['evidence' => 'DOB-2026-8', 'issued_on' => '2026-12-08']);
    $correction = (new CorrectionQueries())->find($item->details['correction_id']);
    $original = $this->s['orderRefs']->metadataFor($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001')['document_id'];

    expect([$correction->status, $correction->route, $correction->evidence, $correction->actor, $correction->issuedOn])
        ->toBe([CorrectionRecord::ISSUED, Correction::EXTERNAL, 'DOB-2026-8', 'manager:4', '2026-12-08'])
        ->and($this->s['reviews']->find((int) $id)->resolution)->toBe(['action' => RefundReviewActions::RECORD])
        ->and((new CorrectionQueries())->position($original)->duties(CorrectionDuty::ISSUE))->toBe([])
        ->and(fn () => $act(RefundReviewActions::RECORD, ['evidence' => 'DOB-2026-8', 'issued_on' => '2026-12-08']))->toThrow(ReviewException::class, 'does not exist or is closed');
});

it('offers the same actions for a cancelled order\'s credit note efaktura.sk did not take, and only for that reason', function () {
    $raise = fn (array $details) => $this->source->find((string) $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'CANCEL_SENT_INVOICE',
        'order:' . rawurlencode(EFAKTURA_TEST_SOURCE) . ':' . $details['order_id'], $details)->id);
    $blocked = $raise(['order_id' => '1001', 'reason' => 'blocked', 'correction_id' => 'c-1']);
    $unclear = $raise(['order_id' => '1002', 'reason' => 'credit_unclear']);

    expect([array_column($blocked->actions, 'key'), $blocked->closableBy])->toBe([[RefundReviewActions::RECORD, RefundReviewActions::CHECK], AfinaReviewItem::CLOSABLE_ACTIONS_ONLY])
        ->and([$unclear->actions, $unclear->closableBy])->toBe([[], AfinaReviewItem::CLOSABLE_ANY]);
});

it('closes a blocked credit note checked again once it was recorded in aFina directly', function () {
    ($this->setUp)(['refunds' => ['blocked_codes' => ['CREDIT_NOTE_LIMIT']]]);
    $this->s['orders']->put(efakturaOrder());
    $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
    efakturaRunOriginalJob($this->s);
    $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
    $this->fake->inject(Fault::error(422, 'CREDIT_NOTE_LIMIT'), 'POST', 'invoices');
    ($this->refund)(['amount' => 12300]);
    $id = (string) DB::table('efaktura_reviews')->where('code', 'CREDIT_NOTE_BLOCKED')->value('id');
    $named = (new CorrectionQueries())->find($this->source->find($id)->details['correction_id']);
    (new \Elcreator\aFina\Documents\Corrections\CorrectionLedger())->record(new Correction($named->originalId, $named->source, $named->key, 'EUR', $named->lines,
        issuedOn: '2026-12-08', route: Correction::EXTERNAL, evidence: 'DOB-2026-9', actor: 'manager:1'));

    $this->source->resolveWithInputs($id, RefundReviewActions::CHECK, 'manager:4', 'Recorded in aFina.', []);

    expect($this->s['reviews']->find((int) $id)->status)->toBe('resolved');
});
