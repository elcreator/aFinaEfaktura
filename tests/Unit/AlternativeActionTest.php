<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * EF14: the `alternative` decision of a PEPPOL_NO_RECIPIENT hold as an action with fields in aFina's Reviews tab and
 * MCP (kernel ResolvesWithActionInputs), by the same rules and with the same record as efaktura:hold.
 */

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Console\HoldCommand;
use Elcreator\aFinaEfaktura\Peppol\NoRecipientActions;
use Elcreator\aFinaEfaktura\Review\EfakturaReviewSource;
use Elcreator\aFinaEfaktura\Support\Lang;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

const EF14_CONSENT = ['channel' => 'email', 'basis' => 'written', 'consent_on' => '2026-12-07'];

beforeEach(function () {
    $this->boot = function (): void {
        efakturaBoot();
        $this->fake = FakeEfaktura::seeded();
        efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
        $this->s = efakturaExport($this->fake);
        $this->actions = new NoRecipientActions($this->s['reviews'], $this->s['holds'], $this->s['lookup'], $this->s['repo'], $this->s['queries'],
            $this->s['recorder'], $this->s['orderRefs'], $this->s['settings'], $this->s['clock']);
        $this->source = new EfakturaReviewSource($this->s['reviews'], fn () => $this->actions);
    };
    ($this->boot)();
    $this->deliver = fn () => $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
    $this->last = fn (): string => (string) DB::table('efaktura_reviews')->where('code', 'PEPPOL_NO_RECIPIENT')->orderByDesc('id')->value('id');
    $this->hold = function (): string {
        $this->fake->unregisterParticipant('9915:2099000001', '0245:2099000001');
        $this->s['orders']->put(efakturaOrder());
        $outcome = ($this->deliver)();
        expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'PEPPOL_NO_RECIPIENT']);

        return ($this->last)();
    };
    $this->issuedHold = function (): string {
        $this->source->resolveWith(($this->hold)(), 'send_anyway', 'manager:7', 'Keep the attempt on record.');
        ($this->deliver)();

        return ($this->last)();
    };
    $this->undecided = function (string $id): void {
        $row = $this->s['reviews']->find((int) $id);
        expect([$row->status, $row->resolution, DB::table('efaktura_deadlines')->where('kind', 'issue_by')->value('decision')])->toBe(['open', null, null]);
    };
    // The kernel's own operations over the source as the provider registers it.
    $this->kernel = function (string $channel): Operations {
        $app = Container::getInstance();
        $loader = new FileLoader(new Filesystem(), efakturaPath('lang'));
        $loader->addNamespace('aFinaEfaktura', efakturaPath('lang'));
        $app->instance('translator', new Translator($loader, 'en'));
        $app->instance('log', $this->s['logger']);
        (new aFinaEfakturaServiceProvider($app))->register();
        $app->instance(NoRecipientActions::class, $this->actions);
        EfakturaTestCore::$manager = 7;
        EfakturaTestCore::$permissions = [Permissions::VIEW, Permissions::MANAGE];

        return new Operations($app, new Access(7, $channel));
    };
});

it('offers alternative with three required fields at both stages', function () {
    $check = function (string $id, array $keys): void {
        $item = $this->source->find($id);
        $action = $item->action('alternative');
        $rows = $item->toArray()['actions']; // as aFina's tab and agents get them, its secret mask applied
        $inputs = array_column(array_column($rows, null, 'key')['alternative']['inputs'] ?? [], null, 'key');
        $texts = [];

        foreach ($rows as $row) {
            array_push($texts, $row['label'], $row['confirm'], ...array_column($row['inputs'] ?? [], 'label'), ...array_column($row['inputs'] ?? [], 'help'));
        }

        expect(array_map(static fn ($a) => $a->key, $item->actions))->toBe($keys)
            ->and($item->details['actions'])->toBe(implode(',', $keys))
            ->and($action->needsConfirm)->toBeTrue()
            ->and(array_map(static fn (array $i) => [$i['type'], $i['required'], $i['options']], $inputs))->toBe([
                'channel' => ['enum', true, NoRecipientActions::CHANNELS],
                'basis' => ['enum', true, NoRecipientActions::BASES],
                'consent_on' => ['date', true, []],
            ]);

        foreach (array_filter($texts) as $key) {
            // aFina cuts a translated text at 500 characters.
            expect(Lang::has($key))->toBeTrue($key)->and(mb_strlen(Lang::get($key)))->toBeLessThan(500);
        }
    };

    expect($this->source)->toBeInstanceOf(ResolvesWithActionInputs::class);
    $check(($this->hold)(), ['recheck', 'send_anyway', 'alternative']);
    ($this->boot)();
    $check(($this->issuedHold)(), ['recheck', 'alternative']);
});

it('records the same decision as efaktura:hold', function () {
    $state = function (string $id): array {
        // The connection id is random in each setup, and the row times are the real clock's.
        $varies = ['connection_id' => 1, 'created_at' => 1, 'updated_at' => 1];
        $review = array_diff_key((array) DB::table('efaktura_reviews')->where('id', $id)->first(), $varies);
        $hold = array_diff_key((array) DB::table('efaktura_deadlines')->where('kind', 'issue_by')->first(), $varies);
        $after = ($this->deliver)();
        $document = $this->s['queries']->find((string) $this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()));
        $meta = $this->s['orderRefs']->metadataFor($this->s['connection'], EFAKTURA_TEST_SOURCE, '1001');

        return [$review, $hold, $after->code, $meta['delivery_path'], $meta['alternative'], $document->status(DocumentStatus::DELIVERY)];
    };
    $id = ($this->hold)();
    [$code] = efakturaRun(new HoldCommand(), ['review' => $id, 'action' => 'alternative', '--reason' => 'Agreed.', '--actor' => 'manager:7', '--channel' => 'email',
        '--basis' => 'written', '--consent-on' => '2026-12-07'], $this->actions);
    $console = $state($id);

    ($this->boot)();
    $id = ($this->hold)();
    $this->source->resolveWithInputs($id, 'alternative', 'manager:7', 'Agreed.', EF14_CONSENT);
    $button = $state($id);

    expect($code)->toBe(0)
        ->and($button)->toEqual($console)
        ->and($button[0]['status'])->toBe('resolved')
        ->and(json_decode($button[0]['resolution'], true))->toBe(['action' => 'alternative', 'path' => 'email', 'basis' => 'written', 'consent_on' => '2026-12-07'])
        ->and($button[1]['decision'])->toBe('alternative')
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toBe([]);
});

it('records the alternative path on an issued invoice, with no second invoice or send', function () {
    $id = ($this->issuedHold)();

    $this->source->resolveWithInputs($id, 'alternative', 'manager:7', 'Agreed.', ['channel' => 'post', 'basis' => 'contract', 'consent_on' => '2026-12-01']);
    $document = $this->s['queries']->find((string) $this->s['orderRefs']->documentId($this->s['connection'], efakturaOrder()));

    expect($this->s['reviews']->find((int) $id)->resolution)->toMatchArray(['action' => 'alternative', 'path' => 'post', 'basis' => 'contract', 'consent_on' => '2026-12-01'])
        ->and($document->status(DocumentStatus::DELIVERY))->toBe(DocumentStatus::SENT)
        ->and($this->fake->invoices())->toHaveCount(1)
        ->and($this->fake->calls('POST', 'peppol/send/*'))->toHaveCount(1);
});

it('checks the fields itself and writes nothing when one is wrong', function (array $inputs) {
    $id = ($this->hold)();

    expect(fn () => $this->source->resolveWithInputs($id, 'alternative', 'manager:7', 'Agreed.', $inputs))
        ->toThrow(ReviewException::class, 'The alternative path needs the channel');
    ($this->undecided)($id);
})->with([
    'unknown channel' => [['channel' => 'fax'] + EF14_CONSENT],
    'unknown basis' => [['basis' => 'nod'] + EF14_CONSENT],
    'future date' => [['consent_on' => '2026-12-09'] + EF14_CONSENT],
    'no such date' => [['consent_on' => '2026-02-30'] + EF14_CONSENT],
    'no channel' => [array_diff_key(EF14_CONSENT, ['channel' => 1])],
    'no basis' => [array_diff_key(EF14_CONSENT, ['basis' => 1])],
    'no date' => [array_diff_key(EF14_CONSENT, ['consent_on' => 1])],
    'not text' => [['channel' => true] + EF14_CONSENT],
]);

it('refuses alternative once the transitional regime has ended, writing nothing', function () {
    $id = ($this->hold)();
    efakturaFreeze($this->fake, '2030-07-01T08:00:00Z');

    expect(fn () => $this->source->resolveWithInputs($id, 'alternative', 'manager:7', 'Agreed.', ['consent_on' => '2030-06-30'] + EF14_CONSENT))
        ->toThrow(ReviewException::class, '2030-06-30');
    ($this->undecided)($id);
});

it('never takes alternative without its fields for another action', function () {
    $id = ($this->hold)();
    $this->fake->registerParticipant('9915:2099000001', '0245:2099000001'); // a recheck would resolve the hold

    expect(fn () => $this->source->resolveWith($id, 'alternative', 'manager:7', 'Agreed.'))->toThrow(ReviewException::class);
    ($this->undecided)($id);
});

it('refuses alternative on a closed review, an unknown one or another code', function () {
    $id = ($this->hold)();
    $this->source->resolveWithInputs($id, 'alternative', 'manager:7', 'Agreed.', EF14_CONSENT);
    $other = $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'REFUND_NO_INVOICE', 'order:demo-shop:5', ['order_id' => '5']);
    $act = fn (string $review) => fn () => $this->source->resolveWithInputs($review, 'alternative', 'manager:8', 'Again.', ['channel' => 'post'] + EF14_CONSENT);

    expect($act($id))->toThrow(ReviewException::class, 'closed already')
        ->and($act('999'))->toThrow(ReviewException::class, 'closed already')
        ->and($act((string) $other->id))->toThrow(ReviewException::class, 'does not offer')
        ->and($this->s['reviews']->find((int) $id)->resolution['path'])->toBe('email')
        ->and($this->s['reviews']->find((int) $id)->resolvedBy)->toBe('manager:7');
});

it('needs a reason from a manager or the console, and keeps NULL for an agent that gave none', function () {
    $id = ($this->hold)();

    foreach (['manager:7', 'console:ops'] as $actor) {
        expect(fn () => $this->source->resolveWithInputs($id, 'alternative', $actor, ' ', EF14_CONSENT))->toThrow(ReviewException::class, 'Give the reason');
    }

    ($this->undecided)($id);
    $this->source->resolveWithInputs($id, 'alternative', 'mcp:3', '', EF14_CONSENT);
    $row = DB::table('efaktura_reviews')->where('id', $id)->first();

    expect([$row->status, $row->resolved_by, $row->reason])->toBe(['resolved', 'mcp:3', null])
        ->and(DB::table('efaktura_deadlines')->where('kind', 'issue_by')->value('decided_by'))->toBe('mcp:3');
});

it('shows an agent the fields in plain text and takes them through afina.review.act', function () {
    $id = ($this->hold)();
    $agent = ($this->kernel)(Access::MCP);
    $listed = $agent->reviewsForAgent(['source' => 'efaktura'])['sources'][0]['items'][0];
    $action = array_column($listed['actions'], null, 'key')['alternative'];
    $act = fn (array $inputs, array $more = ['confirm' => true]) => $agent->reviewAct(['source' => 'efaktura', 'id' => $id, 'action' => 'alternative', 'inputs' => $inputs] + $more, true);

    expect($action['label'])->toBe(Lang::get('review_action_alternative'))
        ->and($action['confirm'])->toContain('not sent through Peppol')->toContain('never make them up')
        ->and($action['inputs'][2]['help'])->toContain('never today by default')
        ->and($listed['remedy'])->toContain('alternative path')->toContain('efaktura:hold')
        ->and(fn () => $act(EF14_CONSENT, []))->toThrow(AdminFailure::class)
        ->and(fn () => $act(['channel' => 'email', 'basis' => 'written']))->toThrow(AdminFailure::class, 'consent_on is required')
        ->and(fn () => $act(['consent_on' => '2026-12-09'] + EF14_CONSENT))->toThrow(AdminFailure::class, 'not in the future');
    ($this->undecided)($id);

    $act(EF14_CONSENT);
    $row = $this->s['reviews']->find((int) $id);

    expect([$row->status, $row->resolvedBy, $row->reason])->toBe(['resolved', 'mcp:7', null])
        ->and($row->resolution)->toBe(['action' => 'alternative', 'path' => 'email', 'basis' => 'written', 'consent_on' => '2026-12-07']);
});

it('takes the button of the Reviews tab only with a reason and a confirmation', function () {
    $id = ($this->hold)();
    $manager = ($this->kernel)(Access::MANAGER);
    $act = fn (array $more) => $manager->reviewAct(['source' => 'efaktura', 'id' => $id, 'action' => 'alternative', 'inputs' => EF14_CONSENT] + $more);

    expect(fn () => $act(['confirm' => true]))->toThrow(AdminFailure::class, 'A reason is required')
        ->and(fn () => $act(['reason' => 'Agreed.']))->toThrow(AdminFailure::class, 'confirm');
    ($this->undecided)($id);

    $act(['confirm' => true, 'reason' => 'Agreed.']);
    $row = $this->s['reviews']->find((int) $id);

    expect([$row->status, $row->resolvedBy, $row->reason])->toBe(['resolved', 'manager:7', 'Agreed.']);
});
