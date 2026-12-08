<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Delivery\Consumers;
use Elcreator\aFinaEfaktura\Delivery\OrdersSubscriber;
use Elcreator\aFinaEfaktura\Delivery\PaymentsSubscriber;
use Elcreator\aFinaEfaktura\Documents\DocumentRecorder;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    efakturaBoot();
    $this->fake = FakeEfaktura::seeded();
    efakturaFreeze($this->fake, '2026-12-08T10:00:00Z');
    $this->setUp = function (array $package = []): void {
        $this->s = efakturaExport($this->fake, $package);
        $this->config = Container::getInstance()['config'];
        $this->consumers = new Consumers($this->s['settings'], fn () => $this->s['delivery']);
    };
    ($this->setUp)();
});

it('registers payments.v1 for each connection that is not disabled, and orders.v1 only under on_status', function () {
    $ids = $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $id = $this->s['connection']->id();

    expect($ids)->toBe([PaymentsSubscriber::consumerId($id)])
        ->and(PaymentsSubscriber::consumerId($id))->toBe("afinaefaktura/{$id}/payments.v1")
        ->and($this->s['subscriptions']->subscriber("afinaefaktura/{$id}/payments.v1"))->toBeInstanceOf(PaymentsSubscriber::class)
        ->and($this->config->get('cms.settings.aFina.minimisation.recipients')["afinaefaktura/{$id}/payments.v1"])
        ->toBe(['mode' => Minimiser::ALLOWLIST, 'allow' => Consumers::PAYMENTS_ALLOW, 'mask' => []])
        // An allocation is taken whole: a policy that strips a member must not shorten the list.
        ->and(Consumers::PAYMENTS_ALLOW)->toContain('/allocations');

    ($this->setUp)(['invoice' => ['trigger' => 'on_status']]);
    $ids = $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());

    expect($ids)->toBe([PaymentsSubscriber::consumerId($id), OrdersSubscriber::consumerId($id)])
        ->and(strlen(OrdersSubscriber::consumerId($id)))->toBeLessThanOrEqual(128);

    $this->s['repo']->transitionStatus($id, 'disabled');

    expect($this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all()))->toBe([]);
});

it('keeps a minimisation policy the site configured for the consumer', function () {
    $id = PaymentsSubscriber::consumerId($this->s['connection']->id());
    $this->config->set('cms.settings.aFina.minimisation.recipients', [$id => ['mode' => Minimiser::FULL]]);

    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());

    expect($this->config->get('cms.settings.aFina.minimisation.recipients')[$id])->toBe(['mode' => Minimiser::FULL]);
});

it('hands a captured payment to the delivery through the subscriber', function () {
    $this->s['orders']->put(efakturaOrder());
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $subscriber = $this->s['subscriptions']->subscriber(PaymentsSubscriber::consumerId($this->s['connection']->id()));

    $outcome = $subscriber->handle(efakturaCaptured());

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($outcome->code)->toBe('AWAITING_SENT')
        ->and($this->fake->invoices())->toHaveCount(1);
});

it('wires the package\'s consumers, the original job and the invoice command through the provider', function () {
    $app = Container::getInstance();
    $s = $this->s;
    $app->instance(\Elcreator\aFina\Connections\ConnectionRepository::class, $s['repo']);
    $app->instance(\Elcreator\aFina\Mappings\MappingRepository::class, new \Elcreator\aFina\Mappings\MappingRepository());
    $app->instance(\Elcreator\aFina\References\ExternalReferenceRepository::class, $s['references']);
    $app->instance(\Elcreator\aFina\Operations\OperationRunner::class, $s['runner']);
    $app->instance(\Elcreator\aFina\Documents\DocumentRegistry::class, $s['registry']);
    $app->instance(\Elcreator\aFina\Documents\DocumentQueries::class, $s['queries']);
    $app->instance(\Elcreator\aFina\Documents\DocumentFiles::class, $s['files']);
    $app->instance(\Elcreator\aFina\Jobs\TaskQueue::class, $s['queue']);
    $app->instance(\Elcreator\aFina\Delivery\Parking::class, new \Elcreator\aFina\Delivery\Parking());
    $app->instance(\Illuminate\Http\Client\Factory::class, $s['http']);
    $app->singleton(\Elcreator\aFina\Events\SubscriptionRegistry::class);
    $app->singleton(\Elcreator\aFina\Jobs\JobHandlerRegistry::class);

    (new aFinaEfakturaServiceProvider($app))->register();

    foreach ([\Elcreator\aFinaEfaktura\Delivery\InvoiceDelivery::class, \Elcreator\aFinaEfaktura\Export\InvoiceExporter::class,
        \Elcreator\aFinaEfaktura\Documents\OriginalFetchJob::class, \Elcreator\aFinaEfaktura\Peppol\PeppolSender::class,
        \Elcreator\aFinaEfaktura\Payments\PaymentPoster::class, \Elcreator\aFinaEfaktura\Peppol\Transport::class] as $class) {
        expect($app->make($class))->toBeInstanceOf($class)->toBe($app->make($class));
    }

    $registry = $app->make(\Elcreator\aFina\Events\SubscriptionRegistry::class);

    expect($registry->subscriber(PaymentsSubscriber::consumerId($s['connection']->id())))->toBeInstanceOf(PaymentsSubscriber::class)
        ->and($app->make(\Elcreator\aFina\Jobs\JobHandlerRegistry::class)->has(DocumentRecorder::JOB))->toBeTrue()
        ->and((string) file_get_contents(efakturaPath('src/aFinaEfakturaServiceProvider.php')))->toContain('InvoiceCommand::class');
});


it('parks a capture on AWAITING_SENT through the outbox and the worker, and posts it once the original job wakes it', function () {
    $this->s['orders']->put(efakturaOrder());
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $minimiser = \Elcreator\aFina\Minimisation\Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));
    $worker = fn () => (new \Elcreator\aFina\Delivery\DeliveryWorker($this->s['subscriptions'], new \Elcreator\aFina\Outbox\EventStore(), \Elcreator\aFina\Delivery\Backoff::fromConfig([]),
        new \Elcreator\aFina\Delivery\Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);
    $entity = '0192a4f0-7c1e-7d3a-9b1e-00000000bbbb';

    $this->s['publisher']->publish(\Elcreator\aFina\Events\Payments\PaymentEvents::captured('afina', $entity, '2026-12-08T09:30:00.000Z', new \Elcreator\aFina\Events\Money(12300, 'EUR'),
        'final', 'card', 'ch_1', 'test', [new \Elcreator\aFina\Events\Payments\PaymentAllocation(EFAKTURA_TEST_SOURCE, '1001', 12300)], [], 'card', 'fact-1', [], false,
        ['captured_at' => '2026-12-08T09:30:00.000Z', 'payment_id' => $entity]));
    $worker();
    $parked = DB::table('afina_deliveries')->value('status');
    $job = efakturaRunOriginalJob($this->s);
    $worker();
    $invoice = array_values($this->fake->invoices())[0];

    expect($parked)->toBe('parked')
        ->and($job->kind)->toBe('succeeded')
        ->and(DB::table('afina_deliveries')->value('status'))->toBe('succeeded')
        ->and($invoice['peppol_status'])->toBe('SENT')
        ->and($invoice['payments'])->toHaveCount(1)
        ->and($invoice['status'])->toBe('paid');
});
