<?php

// SPDX-License-Identifier: GPL-3.0-or-later

require_once __DIR__ . '/../Support/McpStubs.php';

/*
 * EF12: the efaktura.* MCP tools (spec §25) over the shared admin layer: permissions, the optional reason, the
 * confirmation of an issue, the actor `mcp:<id>`, the switches and that no secret reaches an answer.
 */

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Documents\ManualStatus;
use Elcreator\aFinaEfaktura\Export\ManualInvoice;
use Elcreator\aFinaEfaktura\Inbound\PollRequests;
use Elcreator\aFinaEfaktura\Mcp\EfakturaTool;
use Elcreator\aFinaEfaktura\Mcp\Operations;
use Elcreator\aFinaEfaktura\Mcp\ToolProvider;
use Elcreator\aFinaEfaktura\Mcp\Tools\InvoiceIssueTool;
use Elcreator\aFinaEfaktura\Mcp\Tools\PeppolRecordTool;
use Elcreator\aFinaEfaktura\Mcp\Tools\PollTool;
use Elcreator\aFinaEfaktura\Mcp\Tools\StatusTool;
use Elcreator\aFinaEfaktura\Quota\QuotaBudget;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use EvolutionCMS\eMCP\Services\ToolRegistry;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;

const EF12_MANAGER = 7;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->s = efakturaInbound($this->fake, ['invoice' => ['trigger' => 'manual', 'delivery_date' => 'trigger_date']]);
    $app = Container::getInstance();
    $app->instance(EfakturaConnections::class, $this->s['connections']);
    $app->instance(QuotaBudget::class, $this->s['quota']);
    $app->instance(DocumentQueries::class, $this->s['queries']);
    $app->instance(ConnectionRepository::class, $this->s['repo']);
    $app->instance(ManualStatus::class, new ManualStatus($this->s['queries'], $this->s['registry'], $this->s['clock']));
    $app->instance(PollRequests::class, new PollRequests($this->s['connections'], $this->s['poller'], $this->s['inboundQueue']));
    $app->instance(ManualInvoice::class, new ManualInvoice($this->s['reader'], $this->s['router'], $this->s['repo'], $this->s['clients'], $this->s['exporter'], $this->s['reviews'], $this->s['clock']));
    $app->instance('log', $this->s['logger']);
    $this->as = function (array $permissions = [Permissions::VIEW, Permissions::MANAGE], int $id = EF12_MANAGER): Operations {
        EfakturaTestCore::$manager = $id;
        EfakturaTestCore::$permissions = $permissions;

        return new Operations(Container::getInstance(), new Access($id, Access::MCP));
    };
    $this->order = fn () => $this->s['orders']->put(efakturaOrder());
    $this->issue = function (array $args = []): array {
        ($this->order)();

        return ($this->as)()->invoiceIssue($args + ['order' => '1001', 'confirm' => true]);
    };
    $this->refused = fn (callable $call): AdminFailure => efakturaCatch($call);
    $this->secretFree = function (array $answer): void {
        $json = json_encode($answer);

        foreach ($this->fake->knownSecrets() as $secret) {
            expect($json)->not->toContain($secret);
        }
    };
});

// ---- efaktura.status -----------------------------------------------------------------------------------------

it('reports connections, quota, reviews, deadlines and Peppol statuses to a manager who may view', function () {
    ($this->issue)();
    $this->s['reviews']->raise($this->s['connection']->id(), 'test', 'PEPPOL_NO_RECIPIENT', 'order:1', ['order_id' => '1']);

    $answer = ($this->as)([Permissions::VIEW])->status([]);
    $row = $answer['connections'][0];

    expect($answer['open_reviews_total'])->toBe(1)
        ->and($row)->toMatchArray(['connection' => $this->s['connection']->id(), 'environment' => 'test', 'auth_mode' => 'api_key', 'organization_id' => FakeEfaktura::ORG,
            'open_reviews' => 1, 'open_deadlines' => 1])
        ->and($row['quota']['calls'])->toBeGreaterThan(0)
        ->and($row['peppol_statuses'])->toHaveKeys(['send_state', 'reporting', 'awaiting_status'])
        ->and(array_keys($row))->toContain('plan', 'peppol', 'throttled_until', 'credit_refused_at');
    ($this->secretFree)($answer);
});

it('limits the status to one connection and says when none fits', function () {
    $one = ($this->as)([Permissions::VIEW])->status(['connection' => FakeEfaktura::ORG]);
    $none = ($this->refused)(fn () => ($this->as)([Permissions::VIEW])->status(['connection' => 'nothing-here']));

    expect($one['connections'])->toHaveCount(1)
        ->and($none->error)->toBe('not_found');
});

it('refuses the status without the view permission', function () {
    $failure = ($this->refused)(fn () => ($this->as)([])->status([]));

    expect($failure->error)->toBe('forbidden');
});

// ---- efaktura.invoice.issue ----------------------------------------------------------------------------------

it('issues the invoice of an order with no reason: the reason is NULL in the audit, the actor is mcp:<id>', function () {
    $answer = ($this->issue)();

    expect($answer)->toMatchArray(['order' => '1001', 'status' => 'issued'])
        ->and(array_values($this->fake->invoices()))->toHaveCount(1)
        ->and($answer['number'])->not->toBe('');
    $audit = array_values(array_filter($this->s['logger']->records, static fn ($r) => str_contains(json_encode($r), 'invoice issued by hand')));
    expect($audit)->toHaveCount(1)
        ->and(json_encode($audit[0]))->toContain('"actor_id":"mcp:' . EF12_MANAGER . '"')->toContain('"reason":null');
    ($this->secretFree)($answer);
});

it('keeps the reason the agent gives, with an e-mail address masked', function () {
    ($this->issue)(['reason' => 'Counter sale for buyer@example.test']);

    $audit = json_encode(array_values(array_filter($this->s['logger']->records, static fn ($r) => str_contains(json_encode($r), 'invoice issued by hand'))));

    expect($audit)->toContain('Counter sale')->not->toContain('buyer@example.test');
});

it('shares the console idempotency: a second issue finds the invoice and creates no second one', function () {
    $first = ($this->issue)();
    $second = ($this->issue)();

    expect($second['invoice_id'])->toBe($first['invoice_id'])
        ->and(array_values($this->fake->invoices()))->toHaveCount(1);
});

it('refuses to issue without confirm=true, and issues nothing', function () {
    ($this->order)();

    $failure = ($this->refused)(fn () => ($this->as)()->invoiceIssue(['order' => '1001']));

    expect($failure->error)->toBe('invalid')
        ->and($failure->getMessage())->toContain('confirm=true')
        ->and($this->fake->invoices())->toBe([]);
});

it('refuses to issue without the manage permission', function () {
    ($this->order)();

    $failure = ($this->refused)(fn () => ($this->as)([Permissions::VIEW])->invoiceIssue(['order' => '1001', 'confirm' => true]));

    expect($failure->error)->toBe('forbidden')
        ->and($this->fake->invoices())->toBe([]);
});

it('answers a review as a conflict when the order is held for a buyer outside Peppol', function () {
    $this->fake->unregisterParticipant('9915:2099000001', '0245:2099000001');

    $failure = ($this->refused)(fn () => ($this->issue)());

    expect($failure->error)->toBe('afina.conflict')
        ->and($failure->extra)->toMatchArray(['review_code' => 'PEPPOL_NO_RECIPIENT'])
        ->and($this->fake->invoices())->toBe([]);
});

// ---- efaktura.poll -------------------------------------------------------------------------------------------

it('queues the poll of the connections with no reason, and only the due ones when now is false', function () {
    $now = ($this->as)()->poll([]);
    $due = ($this->as)()->poll(['now' => false]);
    $one = ($this->as)()->poll(['connection' => $this->s['connection']->id(), 'reason' => 'Checking before the call with the accountant']);

    expect($now)->toBe(['queued' => 1, 'now' => true])
        ->and($due['queued'])->toBe(0)
        ->and($one['queued'])->toBe(1)
        ->and(DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaEfaktura\Inbound\PollJob::TYPE)->count())->toBeGreaterThan(0);
    $audit = json_encode(array_values(array_filter($this->s['logger']->records, static fn ($r) => str_contains(json_encode($r), 'poll queued'))));
    expect($audit)->toContain('"actor_id":"mcp:' . EF12_MANAGER . '"')->toContain('"reason":null')->toContain('Checking before the call');
});

it('refuses to poll without the manage permission or for an unknown connection', function () {
    $denied = ($this->refused)(fn () => ($this->as)([Permissions::VIEW])->poll([]));
    $unknown = ($this->refused)(fn () => ($this->as)()->poll(['connection' => 'nothing-here']));

    expect($denied->error)->toBe('forbidden')
        ->and($unknown->error)->toBe('not_found')
        ->and(DB::table('afina_jobs')->count())->toBe(0);
});

it('shows a manually recorded delivery and response in the status of the connection', function () {
    $document = ($this->issue)()['document'];
    ($this->as)()->peppolRecord(['document' => $document, 'dimension' => 'delivery', 'status' => 'delivered']);
    ($this->as)()->peppolRecord(['document' => $document, 'dimension' => 'response', 'status' => 'accepted']);

    $row = ($this->as)([Permissions::VIEW])->status([])['connections'][0]['peppol_statuses'];

    expect($row['document_states']['delivery'])->toBe(['delivered' => 1])
        ->and($row['document_states']['response'])->toBe(['accepted' => 1])
        ->and($row['documents_sampled'])->toBe(1)
        ->and($row['documents_total'])->toBe(1);
});

// ---- efaktura.peppol.record ----------------------------------------------------------------------------------

it('records a delivery state with no reason: NULL reason and the actor mcp:<id> in the document history', function () {
    $document = ($this->issue)()['document'];

    $done = ($this->as)()->peppolRecord(['document' => $document, 'dimension' => 'delivery', 'status' => 'delivered']);
    $history = $this->s['queries']->history($document, 'delivery');
    $last = end($history);

    expect($done)->toMatchArray(['document' => $document, 'dimension' => 'delivery', 'status' => 'delivered', 'applied' => true])
        ->and($this->s['queries']->find($document)->statuses['delivery'])->toBe('delivered')
        ->and($last->actor)->toBe('mcp:' . EF12_MANAGER)
        ->and($last->reason)->toBeNull()
        ->and($last->source)->toBe('operator');
});

it('keeps the reason of a record, and an operator who is not an agent still has to give one', function () {
    $document = ($this->issue)()['document'];

    ($this->as)()->peppolRecord(['document' => $document, 'dimension' => 'response', 'status' => 'accepted', 'reason' => 'Buyer confirmed by phone']);
    $history = $this->s['queries']->history($document, 'response');
    $manual = new ManualStatus($this->s['queries'], $this->s['registry'], $this->s['clock']);

    expect(end($history)->reason)->toBe('Buyer confirmed by phone')
        ->and(efakturaCatch(fn () => $manual->record($this->s['connection'], $document, 'response', 'rejected', 'manager:7', '  ')))->toBeInstanceOf(InvalidArgumentException::class);
});

it('refuses to record without the manage permission, for a status that cannot be recorded or an unknown document', function () {
    $document = ($this->issue)()['document'];

    $denied = ($this->refused)(fn () => ($this->as)([Permissions::VIEW])->peppolRecord(['document' => $document, 'dimension' => 'delivery', 'status' => 'delivered']));
    $status = ($this->refused)(fn () => ($this->as)()->peppolRecord(['document' => $document, 'dimension' => 'delivery', 'status' => 'sent']));
    $unknown = ($this->refused)(fn () => ($this->as)()->peppolRecord(['document' => '00000000-0000-4000-8000-000000000000', 'dimension' => 'delivery', 'status' => 'delivered']));

    expect($denied->error)->toBe('forbidden')
        ->and($status->error)->toBe('invalid')
        ->and($unknown->error)->toBe('not_found')
        ->and($this->s['queries']->find($document)->statuses['delivery'] ?? null)->not->toBe('delivered');
});

// ---- the tools -----------------------------------------------------------------------------------------------

it('lists four tools named efaktura.*, with the permission, the write marker and the read-only hint of each', function () {
    $names = array_map(static fn (string $class) => (new $class())->name(), ToolProvider::TOOLS);

    expect($names)->toBe(['efaktura.status', 'efaktura.invoice.issue', 'efaktura.poll', 'efaktura.peppol.record'])
        ->and(StatusTool::permission())->toBe(Permissions::VIEW)
        ->and([InvoiceIssueTool::permission(), PollTool::permission(), PeppolRecordTool::permission()])->toBe([Permissions::MANAGE, Permissions::MANAGE, Permissions::MANAGE])
        ->and((new StatusTool())->annotations())->toBe(['readOnlyHint' => true])
        ->and((new InvoiceIssueTool())->annotations())->toBe(['destructiveHint' => false, 'idempotentHint' => true])
        ->and((new StatusTool()) instanceof \EvolutionCMS\eMCP\Contracts\WritesSite)->toBeFalse()
        ->and(array_map(static fn (string $c) => is_subclass_of($c, \EvolutionCMS\eMCP\Contracts\WritesSite::class), [InvoiceIssueTool::class, PollTool::class, PeppolRecordTool::class]))->toBe([true, true, true])
        ->and((new PollTool())->definitionRevision())->toBe('afinaefaktura-' . aFinaEfakturaServiceProvider::VERSION);
});

it('asks for a real reason but never requires one, and requires the confirmation of an issue', function () {
    $schema = new \EfakturaTests\Mcp\SchemaRecorder();
    $fields = fn (EfakturaTool $tool) => array_map(static fn ($f) => $f->spec, $tool->schema($schema));

    foreach ([new InvoiceIssueTool(), new PollTool(), new PeppolRecordTool()] as $tool) {
        $reason = $fields($tool)['reason'];

        expect($reason['required'])->toBeFalse()
            ->and($reason['max'])->toBe(500)
            ->and($reason['description'])->toContain('real reason');
    }

    expect($fields(new InvoiceIssueTool())['confirm']['required'])->toBeTrue()
        ->and($fields(new InvoiceIssueTool())['order']['required'])->toBeTrue()
        ->and($fields(new PeppolRecordTool())['dimension']['enum'])->toBe(['delivery', 'response']);
});

it('runs a call end to end as the signed-in manager: structured answer, and a ToolError for a refusal', function () {
    EfakturaTestCore::$manager = EF12_MANAGER;
    EfakturaTestCore::$permissions = [Permissions::VIEW];

    $ok = (new StatusTool())->handle(new Request([]));
    $denied = (new PollTool())->handle(new Request([]));

    expect($ok->getStructuredContent()['connections'])->toHaveCount(1)
        ->and($denied->isError())->toBeTrue()
        ->and($denied->text)->toContain('forbidden');
});

// ---- switches ------------------------------------------------------------------------------------------------

it('registers the tools on aFina\'s server when the package and mcp.enabled are on, and not otherwise', function (array $config, bool $registered) {
    $app = efakturaBoot();
    $app->instance('config', new \Illuminate\Config\Repository(['app' => ['fallback_locale' => 'en'], 'cms' => ['settings' => ['aFinaEfaktura' => $config]]]));
    $registry = new ToolRegistry();
    $app->instance(ToolRegistry::class, $registry);
    $app->instance('log', efakturaLogger());
    $provider = new aFinaEfakturaServiceProvider($app);
    $provider->register();
    $provider->boot();

    expect(array_merge(...array_values($registry->tools ?: [[]])))->toBe($registered ? ToolProvider::TOOLS : []);
})->with([
    'default' => [[], true],
    'mcp on' => [['mcp' => ['enabled' => true]], true],
    'mcp off' => [['mcp' => ['enabled' => false]], false],
    'package off' => [['enabled' => false], false],
    'package off, mcp on' => [['enabled' => false, 'mcp' => ['enabled' => true]], false],
]);

it('lists the tools on the server named by mcp.server, else on the server of aFina', function () {
    $app = Container::getInstance();
    $app->instance('config', new \Illuminate\Config\Repository(['cms' => ['settings' => ['aFinaEfaktura' => ['mcp' => ['server' => null]], 'aFina' => ['mcp' => ['server' => 'billing']]]]]));
    $null = (new ToolProvider())->server();
    $app['config']->set('cms.settings.aFinaEfaktura.mcp.server', 'finance');

    expect($null)->toBe('billing')
        ->and((new ToolProvider())->server())->toBe('finance')
        ->and((require efakturaPath('config/aFinaEfaktura.php'))['mcp'])->toBe(['enabled' => true, 'server' => null]);
});
