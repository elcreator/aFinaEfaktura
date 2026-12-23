<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * ACC-13ef-remap: an earlier refund allocated to an invoice's lines is counted again after the lines were edited or
 * reordered in efaktura.sk, through a mapping a person confirms; only a single line alike is ever proposed.
 */

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem as AfinaReviewItem;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFinaEfaktura\Refunds\LineAllocation;
use Elcreator\aFinaEfaktura\Refunds\LineMappings;
use Elcreator\aFinaEfaktura\Refunds\RefundAllocations;
use Elcreator\aFinaEfaktura\Refunds\RefundReviewActions;
use Elcreator\aFinaEfaktura\Review\EfakturaReviewSource;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Support\Facades\DB;

// ---- Lines alike, without their place ---------------------------------------------------------------------------

/** Goods at 10 % and 23 %, shipping, a discount and a rounding line, priced with VAT. */
function remapItems(): array
{
    return [
        ['description' => 'Book', 'quantity' => '2', 'unit' => 'ks', 'unit_price_gross' => '40.00', 'vat_rate' => '10'],
        ['description' => 'Lamp', 'quantity' => '1', 'unit' => 'ks', 'unit_price_gross' => '30.00', 'vat_rate' => '23', 'tax_treatment' => 'standard'],
        ['description' => 'Shipping', 'quantity' => '1', 'unit' => 'ks', 'unit_price_gross' => '5.00', 'vat_rate' => '23'],
        ['description' => 'Discount', 'quantity' => '1', 'unit' => 'ks', 'unit_price_gross' => '-4.00', 'vat_rate' => '10'],
        ['description' => 'Rounding', 'quantity' => '1', 'unit' => '', 'unit_price_gross' => '0.01', 'vat_rate' => '0'],
    ];
}

function remapLines(array $items, bool $gross = true): array
{
    if (!$gross) {
        $items = array_map(static fn (array $i) => ['unit_price' => $i['unit_price_gross']] + array_diff_key($i, ['unit_price_gross' => 1]), $items);
    }

    return LineAllocation::lines(['prices_include_vat' => $gross, 'items' => $items], 'EUR');
}

/** An earlier confirmed allocation, as RefundAllocations stores it. */
function remapEarlier(int $id, array $allocation, ?array $items = null, bool $gross = true): object
{
    // Stored as JSON, as a row from before ACC-13ef-remap: no content fingerprint, the treatment as null.
    $lines = json_decode(json_encode(remapLines($items ?? remapItems(), $gross)), true);

    return (object) ['id' => $id, 'refund_ref' => "ref-{$id}", 'order_local_id' => (string) (1000 + $id), 'lines' => $lines, 'allocation' => $allocation, 'prices_include_vat' => $gross];
}

/** The stale lines of `$earlier` read against `$items`, and their proposed mapping. */
function remapPropose(array $earlier, array $items, array $maps = [], bool $gross = true): array
{
    $resolved = LineMappings::resolve($earlier, $maps, remapLines($items, $gross));

    return $resolved + ['proposal' => LineMappings::propose($resolved['stale'], remapLines($items, $gross), $gross)];
}

it('fingerprints a line\'s content without its place, the same from a stored row as from efaktura.sk', function () {
    $lines = remapLines(remapItems());
    $moved = remapLines([remapItems()[1], remapItems()[0]]);
    $stored = json_decode(json_encode($lines), true);
    $changed = fn (array $o, bool $gross = true) => LineAllocation::content(remapLines([$o + remapItems()[1]], $gross)[0], $gross);
    $lamp = LineAllocation::content($lines[1], true);

    expect($moved[0]['fingerprint'])->not->toBe($lines[1]['fingerprint'])
        ->and(LineAllocation::content($moved[0], true))->toBe($lamp)
        ->and(LineAllocation::content($stored[1], true))->toBe($lamp)
        ->and(LineAllocation::content($stored[4], true))->toBe(LineAllocation::content($lines[4], true))
        ->and($changed(['quantity' => '2']))->not->toBe($lamp)
        ->and($changed(['unit_price_gross' => '30.01']))->not->toBe($lamp)
        ->and($changed(['vat_rate' => '10']))->not->toBe($lamp)
        ->and($changed(['tax_treatment' => 'reverse_charge']))->not->toBe($lamp)
        ->and($changed(['description' => 'Lamp ']))->toBe($lamp)
        ->and($changed(['description' => 'Lamp, red']))->not->toBe($lamp)
        ->and($changed(['unit' => 'pc']))->not->toBe($lamp)
        // The same figures as prices without VAT are another line.
        ->and(LineAllocation::content(remapLines(remapItems(), false)[1], false))->not->toBe($lamp);
});

it('maps each line of a reordered invoice, a discount and a rounding line too, to its single line alike', function () {
    $items = remapItems();
    $earlier = [remapEarlier(1, [2 => 3000, 4 => -400, 5 => 1]), remapEarlier(2, [2 => 1000])];
    $now = [$items[4], $items[3], $items[2], $items[1], $items[0]];
    $result = remapPropose($earlier, $now);

    expect($result['consumed'])->toBe([])
        ->and(array_map(static fn (array $e) => [$e['allocation_id'], $e['old_line'], $e['new_line'], $e['amount']], $result['proposal']['entries']))
        ->toBe([[1, 2, 4, 3000], [1, 4, 2, -400], [1, 5, 1, 1], [2, 2, 4, 1000]])
        ->and($result['proposal']['blocked'])->toBeNull()
        ->and($result['proposal']['code'])->toMatch('/^[0-9A-F]{10}$/')
        ->and($result['proposal']['entries'][0])->toMatchArray(['old_fingerprint' => remapLines($items)[1]['fingerprint'], 'new_fingerprint' => remapLines($now)[3]['fingerprint'],
            'content_fingerprint' => LineAllocation::content(remapLines($items)[1], true), 'description' => 'Lamp']);
});

it('proposes no mapping when a line has no line alike now, several, or had one alike then', function (array $then, array $now, string $why, int $count) {
    $proposal = remapPropose([remapEarlier(1, [2 => 1000], $then)], $now)['proposal'];

    expect([$proposal['code'], $proposal['entries']])->toBe([null, []])
        ->and($proposal['blocked'])->toMatchArray(['why' => $why, 'line' => 2, 'order' => '1001', 'count' => $count]);
})->with(function () {
    [$book, $lamp, $ship, $discount] = remapItems();

    return [
        'deleted' => [[$book, $lamp], [$ship, $book], LineMappings::NONE, 0],
        'quantity changed' => [[$book, $lamp], [['quantity' => '2'] + $lamp, $book], LineMappings::NONE, 0],
        'price changed' => [[$book, $lamp], [['unit_price_gross' => '29.00'] + $lamp, $book], LineMappings::NONE, 0],
        'VAT rate changed' => [[$book, $lamp], [['vat_rate' => '20'] + $lamp, $book], LineMappings::NONE, 0],
        'treatment changed' => [[$book, $lamp], [['tax_treatment' => 'exempt'] + $lamp, $book], LineMappings::NONE, 0],
        'two alike now' => [[$book, $lamp], [$lamp, $book, $lamp], LineMappings::MANY, 2],
        'two alike then' => [[$lamp, $lamp, $book], [$book, $ship, $lamp], LineMappings::OLD_ALIKE, 2],
        'two alike then and now' => [[$book, $lamp, $lamp], [$lamp, $book, $lamp], LineMappings::OLD_ALIKE, 2],
        'a discount changed' => [[$book, $discount], [['unit_price_gross' => '-5.00'] + $discount, $book], LineMappings::NONE, 0],
    ];
});

it('proposes no mapping after a change of price mode, and none of only part of the stale lines', function () {
    $then = remapEarlier(1, [2 => 3000]);

    expect(remapPropose([$then], [remapItems()[1], remapItems()[0]], gross: false)['proposal']['blocked']['why'])->toBe(LineMappings::NONE)
        // The first allocation maps, the second does not: nothing is proposed.
        ->and(remapPropose([$then, remapEarlier(2, [1 => 1000], [remapItems()[0], remapItems()[1]])], [remapItems()[1], ['quantity' => '1'] + remapItems()[0]])['proposal'])
        ->toMatchArray(['code' => null, 'entries' => []]);
});

it('counts a line at its place first, through a mapping only while the mapped line is the same at its place, and never two lines on one', function () {
    $items = remapItems();
    $earlier = [remapEarlier(1, [1 => 4000, 2 => 3000])];
    $swapped = [$items[1], $items[0]];
    $map = fn (int $old, int $new, array $now) => (object) ['allocation_id' => 1, 'old_line' => $old, 'new_line' => $new,
        'old_fingerprint' => remapLines($items)[$old - 1]['fingerprint'], 'new_fingerprint' => remapLines($now)[$new - 1]['fingerprint']];
    $maps = [$map(1, 2, $swapped), $map(2, 1, $swapped)];

    expect(remapPropose($earlier, $items, $maps)['consumed'])->toBe([1 => 4000, 2 => 3000])
        ->and(remapPropose($earlier, $swapped, $maps))->toMatchArray(['consumed' => [2 => 4000, 1 => 3000], 'stale' => []])
        // Another edit since: the mapping no longer holds, and a new one is proposed from the allocation's own lines.
        ->and(array_map(static fn (array $e) => [$e['old_line'], $e['new_line']], remapPropose($earlier, [$items[2], $items[3], $items[0], $items[1]], $maps)['proposal']['entries']))
        ->toBe([[1, 3], [2, 4]]);

    // Two lines of one allocation mapped onto one line now: the second counts nowhere.
    $collide = [$map(1, 2, $swapped), (object) ['allocation_id' => 1, 'old_line' => 2, 'new_line' => 2, 'old_fingerprint' => remapLines($items)[1]['fingerprint'],
        'new_fingerprint' => remapLines($swapped)[1]['fingerprint']]];

    expect(remapPropose($earlier, $swapped, $collide))->toMatchArray(['consumed' => [2 => 4000]])
        ->and(array_column(remapPropose($earlier, $swapped, $collide)['stale'], 'old'))->toBe([2]);
});

// ---- From the review ---------------------------------------------------------------------------------------------

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = efakturaExport($this->fake, ['invoice' => ['scope' => 'all']]);
    $this->allocations = new RefundAllocations();
    $this->actions = new RefundReviewActions($this->s['reviews'], $this->allocations, $this->s['repo'], $this->s['settings'], $this->s['clock']);
    $this->source = new EfakturaReviewSource($this->s['reviews'], null, fn () => $this->actions);
    // 100.00 at 23 % (123.00) and 20.00 at 5 % (21.00), priced without VAT.
    $this->s['orders']->put(efakturaOrder(['customer' => efakturaPerson(), 'total' => 14400,
        'lines' => [efakturaLine(), efakturaLine(['lineKey' => 'l2', 'sku' => 'FLT-200', 'taxRate' => '5', 'unit' => 2000])]]));
    $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured(['amount' => 14400]));
    $this->refund = fn (string $fact, int $amount) => $this->s['delivery']->refund($this->s['connection']->id(), efakturaRefunded(['factId' => $fact, 'amount' => $amount]));
    $this->invoice = fn () => array_values(array_filter($this->fake->invoices(), static fn (array $i) => $i['type'] === 'invoice'))[0];
    $this->credits = fn () => array_values(array_filter($this->fake->invoices(), static fn (array $i) => $i['type'] === 'credit_note'));
    $this->items = function (array $items): void {
        $id = ($this->invoice)()['id'];
        (fn () => $this->changeInvoice($id, FakeEfaktura::ORG, ['items' => $items]))->call($this->fake);
    };
    $this->item = function (string $fact): AfinaReviewItem {
        $id = DB::table('efaktura_reviews')->where('code', 'REFUND_MIXED_RATES')->where('subject_key', 'like', '%' . $fact)->orderByDesc('id')->value('id');

        return $this->source->find((string) $id) ?? throw new RuntimeException('no open review');
    };
    $this->act = fn (string $fact, string $action, array $inputs) => $this->source->resolveWithInputs(($this->item)($fact)->id, $action, 'manager:4', 'Lines reordered.', $inputs);
    $this->code = fn (string $fact, string $detail = 'proposal'): string => explode(':', ($this->item)($fact)->details[$detail])[0];
    // A refund allocated to `$lines`, confirmed and credited.
    $this->credited = function (string $fact, int $amount, string $lines): void {
        ($this->refund)($fact, $amount);
        ($this->act)($fact, RefundReviewActions::ALLOCATE, ['lines' => $lines]);
        ($this->act)($fact, RefundReviewActions::CONFIRM, ['proposal' => ($this->code)($fact)]);
        expect(($this->refund)($fact, $amount)->kind)->toBe(DeliveryOutcome::SUCCEEDED);
    };
    $this->ref = fn (string $fact): string => (string) DB::table(RefundAllocations::TABLE)->where('refund_ref', 'like', '%' . $fact)->value('refund_ref');
});

it('offers the mapping of a reordered invoice, stores it under its code beside the earlier allocation, and credits what is left', function () {
    ($this->credited)('refund-a', 1050, '2=10.50');
    $items = ($this->invoice)()['items'];
    $before = (array) DB::table(RefundAllocations::TABLE)->where('refund_ref', ($this->ref)('refund-a'))->first();
    ($this->items)([$items[1], $items[0]]);

    $parked = ($this->refund)('refund-b', 1000);
    $item = ($this->item)('refund-b');
    $remap = array_values(array_filter($item->actions, static fn ($a) => $a->key === RefundReviewActions::REMAP))[0];
    $code = ($this->code)('refund-b', 'remap');

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES'])
        ->and(array_column($item->actions, 'key'))->toBe([RefundReviewActions::ALLOCATE, RefundReviewActions::REMAP])
        ->and([$remap->permission, $remap->confirm !== '', $remap->inputs[0]->key, $remap->inputs[0]->required])->toBe([Permissions::REFUND, true, 'remap_code', false])
        ->and($item->details['remap'])->toBe("{$code}: line 2 → line 1 Water filter (10.50 taken)")
        ->and($item->toArray()['details']['remap'])->toBe($item->details['remap'])
        ->and($item->details['line_1'])->toContain('VAT 5 · 21.00 · left ?')
        ->and(fn () => ($this->act)('refund-b', RefundReviewActions::ALLOCATE, ['lines' => '1=10.00']))->toThrow(ReviewException::class, 'map its lines again');

    // Without a code it only repeats the mapping; a wrong code stores nothing.
    expect(fn () => ($this->act)('refund-b', RefundReviewActions::REMAP, ['remap_code' => '']))
        ->toThrow(ReviewException::class, "Nothing is stored yet. To map the lines so, submit the code shown first: {$code}: line 2 → line 1")
        ->and(fn () => ($this->act)('refund-b', RefundReviewActions::REMAP, ['remap_code' => 'ABCDEF0123']))->toThrow(ReviewException::class, 'does not match the mapping')
        ->and(DB::table(RefundAllocations::MAPS)->count())->toBe(0);

    ($this->act)('refund-b', RefundReviewActions::REMAP, ['remap_code' => strtolower($code)]);
    $map = DB::table(RefundAllocations::MAPS)->first();
    $lines = (new RefundAllocations())->find($this->s['connection']->id(), ($this->ref)('refund-b'))->lines;
    $item = ($this->item)('refund-b');

    expect([$map->allocation_id, $map->invoice_id, $map->old_line, $map->new_line, $map->code, $map->confirmed_for, $map->confirmed_by, $map->reason])
        ->toBe([$before['id'], ($this->invoice)()['id'], 1 * 2, 1, $code, ($this->ref)('refund-b'), 'manager:4', 'Lines reordered.'])
        ->and([$map->old_fingerprint, $map->new_fingerprint])->toBe([json_decode($before['lines'], true)[1]['fingerprint'], $lines[0]['fingerprint']])
        ->and((array) DB::table(RefundAllocations::TABLE)->where('refund_ref', ($this->ref)('refund-a'))->first())->toBe($before)
        ->and(array_column($item->actions, 'key'))->toBe([RefundReviewActions::ALLOCATE])
        ->and($item->details)->not->toHaveKey('remap')
        ->and($item->details['line_1'])->toContain('VAT 5 · 21.00 · left 10.50')
        ->and($item->details['line_2'])->toContain('VAT 23 · 123.00 · left 123.00')
        ->and(fn () => ($this->act)('refund-b', RefundReviewActions::ALLOCATE, ['lines' => '1=10.51']))->toThrow(ReviewException::class, 'Line 1 can give back at most 10.50');

    ($this->act)('refund-b', RefundReviewActions::ALLOCATE, ['lines' => '1=10.00']);
    ($this->act)('refund-b', RefundReviewActions::CONFIRM, ['proposal' => ($this->code)('refund-b')]);

    expect(($this->refund)('refund-b', 1000)->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_column(($this->credits)(), 'items'))->toHaveCount(2)
        ->and(($this->credits)()[1]['items'][0])->toMatchArray(['vat_rate' => '5'])
        ->and($this->allocations->consumed($this->s['connection']->id(), ($this->invoice)()['id'], 'another', ($this->allocations->find($this->s['connection']->id(), ($this->ref)('refund-b')))->lines))
        ->toBe([1 => 2050]);
});

it('offers no mapping of an invoice with two identical lines, and leaves the refund by hand with the reason', function () {
    ($this->items)([
        ['description' => 'Filter cartridge', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '10.00', 'vat_rate' => '5'],
        ['description' => 'Filter cartridge', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '10.00', 'vat_rate' => '5'],
        ['description' => 'Water filter', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '100.00', 'vat_rate' => '23'],
    ]);
    ($this->credited)('refund-a', 1050, '2=10.50');
    $items = ($this->invoice)()['items'];
    // Line 2 is the other cartridge or the filter now; a cartridge at its own place would count there.
    ($this->items)([$items[0], $items[2], $items[1]]);

    ($this->refund)('refund-b', 1000);
    $item = ($this->item)('refund-b');

    expect(array_column($item->actions, 'key'))->toBe([RefundReviewActions::ALLOCATE])
        ->and($item->details['remap'])->toBe('Line 2, which the refund of order 1001 took, (Filter cartridge) had a line alike then, so which one it was is not known: credit this refund in efaktura.sk by hand.')
        ->and(fn () => ($this->act)('refund-b', RefundReviewActions::REMAP, ['remap_code' => 'ABCDEF0123']))->toThrow(ReviewException::class, 'does not offer the action')
        ->and(fn () => ($this->act)('refund-b', RefundReviewActions::ALLOCATE, ['lines' => '2=10.00']))->toThrow(ReviewException::class, 'credit this refund in efaktura.sk by hand')
        ->and(DB::table(RefundAllocations::MAPS)->count())->toBe(0);
});

it('offers no mapping when the credited line changed or was deleted', function (string $edit, string $shown) {
    ($this->credited)('refund-a', 1050, '2=10.50');
    [$big, $small] = ($this->invoice)()['items'];
    ($this->items)(match ($edit) {
        'quantity' => [$big, ['quantity' => '2'] + $small],
        'price' => [['unit_price' => '19.00'] + $small, $big],
        'VAT rate' => [['vat_rate' => '10'] + $small, $big],
        'deleted' => [$big, ['description' => 'Spare seal', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '5.00', 'vat_rate' => '5']],
        'duplicated' => [$small, $big, $small],
    });

    ($this->refund)('refund-b', 1000);

    expect(($this->item)('refund-b')->details['remap'])->toContain($shown)
        ->and(array_column(($this->item)('refund-b')->actions, 'key'))->not->toContain(RefundReviewActions::REMAP);
})->with([
    'quantity' => ['quantity', 'has no line alike now'],
    'price' => ['price', 'has no line alike now'],
    'VAT rate' => ['VAT rate', 'has no line alike now'],
    'deleted' => ['deleted', 'has no line alike now'],
    'duplicated' => ['duplicated', 'has 2 lines alike now'],
]);

it('maps several partial refunds of one line at once, and shows what they took together', function () {
    ($this->credited)('refund-a', 500, '2=5.00');
    ($this->credited)('refund-b', 600, '2=6.00');
    $items = ($this->invoice)()['items'];
    ($this->items)([$items[1], $items[0]]);

    ($this->refund)('refund-c', 1000);
    $code = ($this->code)('refund-c', 'remap');

    expect(($this->item)('refund-c')->details['remap'])->toBe("{$code}: line 2 → line 1 Water filter (11.00 taken)");

    // From an agent without a reason: none is stored, never an empty one.
    $this->allocations->confirmRemap($this->allocations->find($this->s['connection']->id(), ($this->ref)('refund-c')), $code, 'mcp:agent', '  ');

    expect(DB::table(RefundAllocations::MAPS)->orderBy('id')->pluck('refund_ref')->all())->toBe([($this->ref)('refund-a'), ($this->ref)('refund-b')])
        ->and(DB::table(RefundAllocations::MAPS)->pluck('reason')->all())->toBe([null, null])
        ->and(($this->item)('refund-c')->details['line_1'])->toContain('left 10.00');
});

it('maps from the allocation\'s own lines again after a second edit, never through the first mapping', function () {
    ($this->credited)('refund-a', 1050, '2=10.50');
    [$big, $small] = ($this->invoice)()['items'];
    ($this->items)([$small, $big]);
    ($this->refund)('refund-b', 1000);
    ($this->act)('refund-b', RefundReviewActions::REMAP, ['remap_code' => ($this->code)('refund-b', 'remap')]);
    // Back as it was: the line counts at its own place, the mapping is not needed.
    ($this->items)([$big, $small]);
    ($this->refund)('refund-b', 1000);

    expect(($this->item)('refund-b')->details)->not->toHaveKey('remap')
        ->and(($this->item)('refund-b')->details['line_2'])->toContain('left 10.50');

    ($this->items)([$big, ['description' => 'Spare seal', 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '5.00', 'vat_rate' => '10'], $small]);
    ($this->refund)('refund-b', 1000);
    $code = ($this->code)('refund-b', 'remap');

    expect(($this->item)('refund-b')->details['remap'])->toBe("{$code}: line 2 → line 3 Water filter (10.50 taken)");

    ($this->act)('refund-b', RefundReviewActions::REMAP, ['remap_code' => $code]);

    expect(DB::table(RefundAllocations::MAPS)->orderBy('id')->get(['old_line', 'new_line'])->map(fn ($m) => [$m->old_line, $m->new_line])->all())->toBe([[2, 1], [2, 3]])
        ->and(($this->item)('refund-b')->details['line_3'])->toContain('left 10.50');
});

it('refuses a mapping shown before the lines changed again, and a second confirmation of the same mapping', function () {
    ($this->credited)('refund-a', 1050, '2=10.50');
    [$big, $small] = ($this->invoice)()['items'];
    ($this->items)([$small, $big]);
    ($this->refund)('refund-b', 1000);
    $shown = ($this->code)('refund-b', 'remap');
    // Edited again before the confirmation: the refund reads the invoice again, the mapping gets a new code.
    ($this->items)([$small, ['description' => 'Water filter XL'] + $big]);
    ($this->refund)('refund-b', 1000);
    $code = ($this->code)('refund-b', 'remap');

    expect($code)->not->toBe($shown)
        ->and(fn () => ($this->act)('refund-b', RefundReviewActions::REMAP, ['remap_code' => $shown]))->toThrow(ReviewException::class, 'does not match the mapping')
        ->and(DB::table(RefundAllocations::MAPS)->count())->toBe(0);

    $row = $this->allocations->find($this->s['connection']->id(), ($this->ref)('refund-b'));
    ($this->act)('refund-b', RefundReviewActions::REMAP, ['remap_code' => $code]);

    // A retry after a lost answer, or a second person with the same code, finds nothing more to map.
    expect(fn () => $this->allocations->confirmRemap($row, $code, 'manager:5', null))->toThrow(InvalidArgumentException::class, 'needs its lines mapped again')
        ->and(fn () => ($this->act)('refund-b', RefundReviewActions::REMAP, ['remap_code' => $code]))->toThrow(ReviewException::class, 'does not offer the action')
        ->and(DB::table(RefundAllocations::MAPS)->count())->toBe(1);
});

it('refuses a mapping whose earlier allocation lost its single line alike before the confirmation', function () {
    ($this->credited)('refund-a', 1050, '2=10.50');
    [$big, $small] = ($this->invoice)()['items'];
    ($this->items)([$small, $big]);
    ($this->refund)('refund-b', 1000);
    $row = $this->allocations->find($this->s['connection']->id(), ($this->ref)('refund-b'));
    $code = ($this->code)('refund-b', 'remap');
    // As if the refund had read the invoice with the line twice meanwhile.
    $lines = $row->lines;
    $lines[] = ['line' => 3, 'fingerprint' => 'ffffffffffffffff'] + $lines[0];
    DB::table(RefundAllocations::TABLE)->where('id', $row->id)->update(['lines' => json_encode($lines)]);

    expect(fn () => $this->allocations->confirmRemap($row, $code, 'manager:4', null))->toThrow(InvalidArgumentException::class, 'no mapping can be offered now')
        ->and(DB::table(RefundAllocations::MAPS)->count())->toBe(0);
});

it('still stops at a credit note of the package without lines after a mapping, and counts credit notes made in efaktura.sk as before', function () {
    ($this->credited)('refund-a', 1050, '2=10.50');
    [$big, $small] = ($this->invoice)()['items'];
    ($this->items)([$small, $big]);
    $external = efakturaFake($this->fake, 'POST', 'invoices', efakturaInvoiceBody(['type' => 'credit_note', 'original_invoice_id' => ($this->invoice)()['id'],
        'items' => [['description' => 'Goodwill', 'quantity' => '1', 'unit_price' => '1.00', 'vat_rate' => '23']]]))->data()['data']['id'] ?? null;
    ($this->refund)('refund-b', 1000);

    expect(($this->item)('refund-b')->details)->toMatchArray(['invoice_ids' => $external])
        ->and(array_column(($this->item)('refund-b')->actions, 'key'))->toContain(RefundReviewActions::REMAP);

    ($this->act)('refund-b', RefundReviewActions::REMAP, ['remap_code' => ($this->code)('refund-b', 'remap')]);
    DB::table('efaktura_credit_notes')->insert(['connection_id' => $this->s['connection']->id(), 'environment' => 'test', 'refund_ref' => 'cancel/' . ($this->invoice)()['id'],
        'commerce_source' => EFAKTURA_TEST_SOURCE, 'order_local_id' => '1001', 'invoice_id' => ($this->invoice)()['id'], 'amount_minor' => 100, 'currency' => 'EUR',
        'draft' => '{}', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

    expect(($this->item)('refund-b')->details['line_1'])->toContain('left ?')
        ->and(fn () => ($this->act)('refund-b', RefundReviewActions::ALLOCATE, ['lines' => '1=10.00']))->toThrow(ReviewException::class, 'without lines');

    DB::table('efaktura_credit_notes')->where('refund_ref', 'like', 'cancel/%')->delete();
    ($this->act)('refund-b', RefundReviewActions::ALLOCATE, ['lines' => '1=10.00']);
    ($this->act)('refund-b', RefundReviewActions::CONFIRM, ['proposal' => ($this->code)('refund-b')]);

    expect(($this->refund)('refund-b', 1000)->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->credits)())->toHaveCount(3);
});

it('refuses the request of a confirmed refund when the invoice changed again after the mapping', function () {
    ($this->credited)('refund-a', 1050, '2=10.50');
    [$big, $small] = ($this->invoice)()['items'];
    ($this->items)([$small, $big]);
    ($this->refund)('refund-b', 1000);
    ($this->act)('refund-b', RefundReviewActions::REMAP, ['remap_code' => ($this->code)('refund-b', 'remap')]);
    ($this->act)('refund-b', RefundReviewActions::ALLOCATE, ['lines' => '1=10.00']);
    ($this->act)('refund-b', RefundReviewActions::CONFIRM, ['proposal' => ($this->code)('refund-b')]);
    ($this->items)([$big, $small]);

    $parked = ($this->refund)('refund-b', 1000);

    expect([$parked->kind, $parked->code])->toBe([DeliveryOutcome::PARKED, 'REFUND_MIXED_RATES'])
        ->and(($this->item)('refund-b')->details['reason'])->toBe('lines_changed')
        ->and(($this->credits)())->toHaveCount(1);
});

it('offers no mapping that the review cannot show whole, and keeps every line reachable beside many credit notes', function () {
    $name = fn (int $n) => "Replacement cartridge, model {$n}";
    $items = array_map(fn (int $n) => ['description' => $name($n), 'quantity' => '1', 'unit' => 'ks', 'unit_price' => '1.00', 'vat_rate' => $n === 1 ? '23' : '5'],
        range(1, RefundReviewActions::LINES_FIT));
    ($this->items)($items);
    ($this->credited)('refund-a', 648, '1=1.23; 2=1.05; 3=1.05; 4=1.05; 5=1.05; 6=1.05');
    // Reversed, every line is elsewhere.
    ($this->items)(array_reverse($items));

    ($this->refund)('refund-b', 100);
    $item = ($this->item)('refund-b');

    expect($item->details['remap'])->toBe('The mapping of 6 lines of earlier refunds does not fit the review: credit this refund in efaktura.sk by hand.')
        ->and(array_column($item->actions, 'key'))->toBe([RefundReviewActions::ALLOCATE])
        ->and(fn () => ($this->act)('refund-b', RefundReviewActions::ALLOCATE, ['lines' => '1=1.00']))->toThrow(ReviewException::class, 'credit this refund in efaktura.sk by hand');

    // Two lines moved, beside more credit notes made in efaktura.sk than one detail holds: the mapping and every line show.
    ($this->items)([$items[0], $items[2], $items[1], ...array_slice($items, 3)]);

    foreach (range(1, 25) as $n) {
        efakturaFake($this->fake, 'POST', 'invoices', efakturaInvoiceBody(['type' => 'credit_note', 'original_invoice_id' => ($this->invoice)()['id'],
            'items' => [['description' => "Goodwill {$n}", 'quantity' => '1', 'unit_price' => '0.01', 'vat_rate' => '23']]]));
    }

    ($this->refund)('refund-b', 100);
    // As wired in production, the refund's delivery (ACC-13c) takes one more detail.
    $this->actions = new RefundReviewActions($this->s['reviews'], $this->allocations, $this->s['repo'], $this->s['settings'], $this->s['clock'], parks: new \Elcreator\aFinaEfaktura\Refunds\RefundParks());
    $item = ($this->item)('refund-b');
    $code = ($this->code)('refund-b', 'remap');

    expect($item->details)->toHaveKey('delivery')
        ->and($item->details['remap'])->toBe("{$code}: line 2 → line 3 Replacement car… model 2 (1.05 taken); line 3 → line 2 Replacement car… model 3 (1.05 taken)")
        ->and($item->details)->toHaveKeys(['credits_more', 'line_' . RefundReviewActions::LINES_FIT])
        ->and($item->details)->not->toHaveKey('lines_more')
        ->and(count($item->details))->toBeLessThanOrEqual(20)
        ->and(array_column($item->actions, 'key'))->toBe([RefundReviewActions::ALLOCATE, RefundReviewActions::REMAP, RefundReviewActions::SHOW_CREDITS]);
});
