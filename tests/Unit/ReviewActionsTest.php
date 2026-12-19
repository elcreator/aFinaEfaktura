<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * A PEPPOL_NO_RECIPIENT hold in aFina's Reviews tab (kernel ResolvesWithAction): closed only through its actions,
 * which run the same NoRecipientActions code as efaktura:hold.
 */

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Review\ResolvesWithAction;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFinaEfaktura\Peppol\NoRecipientActions;
use Elcreator\aFinaEfaktura\Review\EfakturaReviewSource;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = efakturaExport($this->fake);
    $this->built = 0;
    $this->source = new EfakturaReviewSource($this->s['reviews'], function () {
        $this->built++;

        return new NoRecipientActions($this->s['reviews'], $this->s['holds'], $this->s['lookup'], $this->s['repo'], $this->s['queries'],
            $this->s['recorder'], $this->s['orderRefs'], $this->s['settings'], $this->s['clock']);
    });
    $this->participants = ['9915:2099000001', '0245:2099000001'];
    $this->deliver = fn () => $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
    $this->hold = function (): string {
        $this->fake->unregisterParticipant(...$this->participants);
        $this->s['orders']->put(efakturaOrder());
        $outcome = ($this->deliver)();
        expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'PEPPOL_NO_RECIPIENT']);

        return (string) DB::table('efaktura_reviews')->where('code', 'PEPPOL_NO_RECIPIENT')->orderByDesc('id')->value('id');
    };
    $this->keys = fn (?ReviewItem $item) => array_map(static fn ($a) => $a->key, $item?->actions ?? []);
});

it('offers recheck and a confirmed send_anyway on a held invoice, closable only through them, in find() and open()', function () {
    $id = ($this->hold)();
    $found = $this->source->find($id);
    $listed = $this->source->open(1, ['code' => 'PEPPOL_NO_RECIPIENT'])[0];

    expect($this->source)->toBeInstanceOf(ResolvesWithAction::class)
        ->and(($this->keys)($found))->toBe(['recheck', 'send_anyway', 'alternative'])
        ->and(($this->keys)($listed))->toBe(['recheck', 'send_anyway', 'alternative'])
        ->and($found->closableBy)->toBe(ReviewItem::CLOSABLE_ACTIONS_ONLY)
        ->and($found->action('recheck')->needsConfirm)->toBeFalse()
        ->and($found->action('send_anyway')->needsConfirm)->toBeTrue()
        ->and($found->action('send_anyway')->confirm)->toBe('aFinaEfaktura::global.review_send_anyway_confirm')
        ->and($found->details['actions'])->toBe('recheck,send_anyway,alternative')
        ->and($listed->details['actions'])->toBe('recheck,send_anyway,alternative')
        ->and($found->remedy)->toContain('alternative path')->toContain('efaktura:hold')
        ->and($this->built)->toBe(0);
});

it('offers no second send once the invoice is issued', function () {
    $id = ($this->hold)();
    $this->source->resolveWith($id, 'send_anyway', 'manager:7', 'Keep the attempt on record.');
    ($this->deliver)();
    $issued = (string) DB::table('efaktura_reviews')->where('code', 'PEPPOL_NO_RECIPIENT')->orderByDesc('id')->value('id');

    expect($issued)->not->toBe($id)
        ->and(($this->keys)($this->source->find($issued)))->toBe(['recheck', 'alternative'])
        ->and($this->source->find($issued)->details['actions'])->toBe('recheck,alternative')
        ->and($this->source->find($issued)->closableBy)->toBe(ReviewItem::CLOSABLE_ACTIONS_ONLY)
        ->and(fn () => $this->source->resolveWith($issued, 'send_anyway', 'manager:7', 'Again'))->toThrow(ReviewException::class, 'does not offer')
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1);
});

it('resolves the hold when a recheck finds the buyer, and the woken delivery sends the invoice', function () {
    $id = ($this->hold)();
    $this->fake->registerParticipant(...$this->participants);

    $this->source->resolveWith($id, 'recheck', 'manager:7', 'The buyer registered today.');
    $after = ($this->deliver)();
    $row = $this->s['reviews']->find((int) $id);

    expect($row->status)->toBe('resolved')
        ->and($row->resolvedBy)->toBe('manager:7')
        ->and($row->resolution)->toBe(['action' => 'recheck'])
        ->and($this->source->find($id))->toBeNull()
        ->and($after->code)->toBe('AWAITING_SENT');
});

it('leaves the hold open when a recheck still finds no recipient, without an error', function () {
    $id = ($this->hold)();

    $this->source->resolveWith($id, 'recheck', 'manager:7', 'Called Jana Novakova on +421 900 123 456.');

    expect($this->s['reviews']->find((int) $id)->isOpen())->toBeTrue()
        ->and(($this->keys)($this->source->find($id)))->toBe(['recheck', 'send_anyway', 'alternative'])
        ->and(array_values($this->fake->invoices()))->toBe([])
        ->and($this->source->find($id)->details)->toMatchArray(['recheck' => 'not_registered', 'recheck_at' => '2026-12-08T10:00:00Z',
            'recheck_by' => 'manager:7']);

    // EF10b: the free-text reason may name the buyer, so only the audit column keeps it, never what the tab or an agent sees.
    $listed = array_values(array_filter($this->source->open(1), static fn ($i) => (string) $i->id === $id))[0];
    expect($this->source->find($id)->details)->not->toHaveKey('recheck_reason')
        ->and($listed->details)->not->toHaveKey('recheck_reason')
        ->and(json_encode([$this->source->find($id), $listed]))->not->toContain('Novakova')
        ->and($this->s['reviews']->recheckReason((int) $id))->toBe('Called Jana Novakova on +421 900 123 456.');
});

it('shows the outcome of an informational recheck on an issued invoice in the review details', function () {
    $id = ($this->hold)();
    $this->source->resolveWith($id, 'send_anyway', 'manager:7', 'Keep the attempt on record.');
    ($this->deliver)();
    $issued = (string) DB::table('efaktura_reviews')->where('code', 'PEPPOL_NO_RECIPIENT')->orderByDesc('id')->value('id');
    $this->fake->registerParticipant(...$this->participants);

    $this->source->resolveWith($issued, 'recheck', 'manager:7', 'Did they register?');
    $details = $this->source->find($issued)->details;

    expect($details)->toMatchArray(['recheck' => 'found', 'recheck_at' => '2026-12-08T10:00:00Z',
        'recheck_by' => 'manager:7'])
        ->and($details)->not->toHaveKey('recheck_reason')
        ->and($this->s['reviews']->recheckReason((int) $issued))->toBe('Did they register?')
        ->and($details['invoice_id'])->not->toBe('')
        ->and($this->s['reviews']->find((int) $issued)->details['actions'])->toBe(NoRecipientActions::AFTER_ISSUE);
});

it('decides send_anyway on the order\'s hold and resolves the review', function () {
    $id = ($this->hold)();

    $this->source->resolveWith($id, 'send_anyway', 'manager:7', 'Send it; keep the attempt on record.');

    expect($this->s['reviews']->find((int) $id)->resolution)->toBe(['action' => 'send_anyway'])
        ->and(DB::table('efaktura_deadlines')->where('kind', 'issue_by')->value('decision'))->toBe('send_anyway');
});

it('refuses alternative without its fields, unknown actions, closed or unknown reviews and passes on the package\'s own checks', function () {
    $id = ($this->hold)();

    expect(fn () => $this->source->resolveWith($id, 'alternative', 'manager:7', 'By e-mail'))->toThrow(ReviewException::class, 'needs the channel')
        ->and(fn () => $this->source->resolveWith($id, 'cancel', 'manager:7', 'x'))->toThrow(ReviewException::class, 'does not offer')
        ->and(fn () => $this->source->resolveWith($id, 'recheck', 'Jana Novak', 'x'))->toThrow(ReviewException::class, 'manager:<id>')
        ->and(fn () => $this->source->resolveWith('999', 'recheck', 'manager:7', 'x'))->toThrow(ReviewException::class, 'closed already')
        ->and(fn () => $this->source->resolveWith('abc', 'recheck', 'manager:7', 'x'))->toThrow(ReviewException::class, 'closed already')
        ->and($this->s['reviews']->find((int) $id)->isOpen())->toBeTrue();

    $this->source->resolveWith($id, 'send_anyway', 'manager:7', 'Decided.');

    expect($this->source->find($id))->toBeNull()
        ->and(fn () => $this->source->resolveWith($id, 'recheck', 'manager:7', 'Again'))->toThrow(ReviewException::class, 'closed already');
});

it('lets an agent act without a reason: NULL is stored, never filler, and the actor is recorded', function () {
    $held = ($this->hold)();
    $this->source->resolveWith($held, 'send_anyway', 'mcp:3', '');
    $sent = $this->s['reviews']->find((int) $held);

    expect([$sent->status, $sent->resolvedBy, $sent->reason])->toBe(['resolved', 'mcp:3', null])
        ->and(DB::table('efaktura_reviews')->where('id', $held)->value('reason'))->toBeNull()
        ->and(DB::table('efaktura_deadlines')->where('kind', 'issue_by')->value('decided_by'))->toBe('mcp:3');

    ($this->deliver)();
    $issued = (string) DB::table('efaktura_reviews')->where('code', 'PEPPOL_NO_RECIPIENT')->orderByDesc('id')->value('id');
    $this->source->resolveWith($issued, 'recheck', 'manager:7', 'Earlier check.');
    $this->source->resolveWith($issued, 'recheck', 'mcp:3', '  ');
    $details = $this->s['reviews']->find((int) $issued)->details;

    expect($details)->toMatchArray(['recheck' => 'not_registered', 'recheck_by' => 'mcp:3'])
        ->and($details)->not->toHaveKey('recheck_reason');
});

it('still needs a reason from the manager, on the console and for a generic close', function () {
    $id = ($this->hold)();
    $actions = new NoRecipientActions($this->s['reviews'], $this->s['holds'], $this->s['lookup'], $this->s['repo'], $this->s['queries'],
        $this->s['recorder'], $this->s['orderRefs'], $this->s['settings'], $this->s['clock']);
    $other = $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'REFUND_NO_INVOICE', 'order:demo-shop:5', ['order_id' => '5']);

    expect(fn () => $this->source->resolveWith($id, 'recheck', 'manager:7', ' '))->toThrow(ReviewException::class, 'Give the reason')
        ->and(fn () => $this->source->resolveWith($id, 'send_anyway', 'manager:7', ''))->toThrow(ReviewException::class, 'Give the reason')
        ->and(fn () => $actions->act((int) $id, 'recheck', 'console:ops', ' '))->toThrow(\InvalidArgumentException::class, 'Give the reason')
        ->and(fn () => $actions->sendAnyway((int) $id, 'console:ops', ''))->toThrow(\InvalidArgumentException::class, 'Give the reason')
        ->and(fn () => $this->s['reviews']->resolve((int) $id, 'mcp:3', ''))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => $this->source->resolve((string) $other->id, 'mcp:3', ' '))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => $this->source->dismiss((string) $other->id, 'mcp:3', ''))->toThrow(\InvalidArgumentException::class)
        ->and($this->s['reviews']->find((int) $id)->isOpen())->toBeTrue()
        ->and($this->s['reviews']->find($other->id)->isOpen())->toBeTrue();
});

it('keeps the other codes closable by resolve or dismiss, with no actions', function () {
    $other = $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'REFUND_NO_INVOICE', 'order:demo-shop:5', ['order_id' => '5']);
    $item = $this->source->find((string) $other->id);

    expect($item->actions)->toBe([])
        ->and($item->details)->not->toHaveKey('actions')
        ->and($item->closableBy)->toBe(ReviewItem::CLOSABLE_ANY)
        ->and(fn () => $this->source->resolveWith((string) $other->id, 'recheck', 'manager:7', 'x'))->toThrow(ReviewException::class, 'does not offer');

    $this->source->resolve((string) $other->id, 'manager:7', 'Credited by hand.');

    expect($this->source->find((string) $other->id))->toBeNull()
        ->and($this->built)->toBe(0);
});

it('refuses actions when built without NoRecipientActions', function () {
    $id = ($this->hold)();

    expect(fn () => (new EfakturaReviewSource($this->s['reviews']))->resolveWith($id, 'recheck', 'manager:7', 'x'))
        ->toThrow(ReviewException::class, 'does not offer');
});

it('registers the review source with NoRecipientActions, built only on the first action', function () {
    $app = \Illuminate\Container\Container::getInstance(); // booted in beforeEach, with this test's database
    (new \Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider($app))->register();
    $source = $app->make(\Elcreator\aFina\Review\ReviewSources::class)->get(EfakturaReviewSource::KEY);

    expect($source)->toBeInstanceOf(EfakturaReviewSource::class)
        ->and($app->resolved(NoRecipientActions::class))->toBeFalse()
        ->and(fn () => $source->resolveWith('999', 'recheck', 'manager:7', 'x'))->toThrow(ReviewException::class, 'closed already')
        ->and($app->resolved(NoRecipientActions::class))->toBeFalse();

    // The container's own NoRecipientActions needs a full site; this test's one stands in for it.
    $app->instance(NoRecipientActions::class, new NoRecipientActions($this->s['reviews'], $this->s['holds'], $this->s['lookup'], $this->s['repo'],
        $this->s['queries'], $this->s['recorder'], $this->s['orderRefs'], $this->s['settings'], $this->s['clock']));
    $id = ($this->hold)();
    $source->resolveWith($id, 'send_anyway', 'manager:7', 'Decided in the Reviews tab.');

    expect($this->s['reviews']->find((int) $id)->resolution)->toBe(['action' => 'send_anyway']);
});
