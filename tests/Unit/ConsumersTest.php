<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Delivery\Consumers;
use Elcreator\aFinaEfaktura\Delivery\OrdersSubscriber;
use Elcreator\aFinaEfaktura\Delivery\PaymentsSubscriber;
use Elcreator\aFinaEfaktura\Delivery\RefundsSubscriber;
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

it('registers payments.v1, refunds.v1 and orders.v1 for each connection that is not disabled, whatever the trigger', function () {
    $ids = $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $id = $this->s['connection']->id();

    expect($ids)->toBe([PaymentsSubscriber::consumerId($id), RefundsSubscriber::consumerId($id), OrdersSubscriber::consumerId($id)])
        ->and(RefundsSubscriber::consumerId($id))->toBe("afinaefaktura/{$id}/refunds.v1")
        ->and($this->s['subscriptions']->subscriber("afinaefaktura/{$id}/refunds.v1"))->toBeInstanceOf(RefundsSubscriber::class)
        ->and($this->config->get('cms.settings.aFina.minimisation.recipients')["afinaefaktura/{$id}/refunds.v1"]['allow'])
        ->toBe([...Consumers::PAYMENTS_ALLOW, '/refund_of', '/lines', '/refunded_at', '/refund_id'])
        ->and(PaymentsSubscriber::consumerId($id))->toBe("afinaefaktura/{$id}/payments.v1")
        ->and($this->s['subscriptions']->subscriber("afinaefaktura/{$id}/payments.v1"))->toBeInstanceOf(PaymentsSubscriber::class)
        ->and($this->config->get('cms.settings.aFina.minimisation.recipients')["afinaefaktura/{$id}/payments.v1"])
        ->toBe(['mode' => Minimiser::ALLOWLIST, 'allow' => Consumers::PAYMENTS_ALLOW, 'mask' => []])
        // An allocation is taken whole: a policy that strips a member must not shorten the list.
        ->and(Consumers::PAYMENTS_ALLOW)->toContain('/allocations');

    ($this->setUp)(['invoice' => ['trigger' => 'on_status']]);
    $ids = $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());

    expect($ids)->toBe([PaymentsSubscriber::consumerId($id), RefundsSubscriber::consumerId($id), OrdersSubscriber::consumerId($id)])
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
    $app->singleton(\Elcreator\aFina\Documents\Issuers\IssuerRegistry::class);
    $app->singleton(\Elcreator\aFina\Documents\Issuers\DocumentIssuers::class, static fn ($app) => new \Elcreator\aFina\Documents\Issuers\DocumentIssuers(
        $app->make(\Elcreator\aFina\Documents\Issuers\IssuerRegistry::class), static fn () => [], $s['queries'], new \Elcreator\aFina\Delivery\DeliveryOperations(),
        new \Elcreator\aFina\Checkpoints\CheckpointRepository()));

    (new aFinaEfakturaServiceProvider($app))->register();

    expect($app->make(\Elcreator\aFina\Documents\Issuers\IssuerRegistry::class)->get('efaktura'))->toBeInstanceOf(\Elcreator\aFinaEfaktura\Issuer\EfakturaIssuer::class);

    foreach ([\Elcreator\aFinaEfaktura\Issuer\AnswerWatch::class,
        \Elcreator\aFinaEfaktura\Delivery\InvoiceDelivery::class, \Elcreator\aFinaEfaktura\Export\InvoiceExporter::class,
        \Elcreator\aFinaEfaktura\Documents\OriginalFetchJob::class, \Elcreator\aFinaEfaktura\Peppol\PeppolSender::class,
        \Elcreator\aFinaEfaktura\Payments\PaymentPoster::class, \Elcreator\aFinaEfaktura\Peppol\Transport::class,
        \Elcreator\aFinaEfaktura\Refunds\InvoiceVoider::class, \Elcreator\aFinaEfaktura\Refunds\OrderCancellations::class,
        \Elcreator\aFinaEfaktura\Refunds\SentInvoiceCredits::class] as $class) {
        expect($app->make($class))->toBeInstanceOf($class)->toBe($app->make($class));
    }

    // ACC-13c: the refund review actions check the refund's delivery before a confirmation.
    $parks = (new ReflectionProperty(\Elcreator\aFinaEfaktura\Refunds\RefundReviewActions::class, 'parks'))->getValue($app->make(\Elcreator\aFinaEfaktura\Refunds\RefundReviewActions::class));
    expect($parks)->toBeInstanceOf(\Elcreator\aFinaEfaktura\Refunds\RefundParks::class);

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

it('parks a payment of two orders on the one held for Peppol, and resumes it when that review is resolved', function () {
    $held = efakturaCustomer(['taxId' => '2099000002', 'vatId' => 'SK2099000002', 'companyId' => '99000002', 'company' => 'Held Buyer s.r.o.']);
    $this->s['orders']->put(efakturaOrder(['localId' => '1001', 'customer' => $held, 'reference' => 'DEMO-1001']));
    $this->s['orders']->put(efakturaOrder(['localId' => '1002', 'reference' => 'DEMO-1002']));
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $minimiser = \Elcreator\aFina\Minimisation\Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));
    $worker = fn () => (new \Elcreator\aFina\Delivery\DeliveryWorker($this->s['subscriptions'], new \Elcreator\aFina\Outbox\EventStore(), \Elcreator\aFina\Delivery\Backoff::fromConfig([]),
        new \Elcreator\aFina\Delivery\Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);
    $allocation = fn (string $id) => new \Elcreator\aFina\Events\Payments\PaymentAllocation(EFAKTURA_TEST_SOURCE, $id, 12300);

    // A direct delivery shows the subjects the event parks on.
    $direct = $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured(['amount' => 24600, 'factId' => 'fact-direct',
        'allocations' => [[EFAKTURA_TEST_SOURCE, '1001', 12300], [EFAKTURA_TEST_SOURCE, '1002', 12300]]]));
    $review = DB::table('efaktura_reviews')->where('code', 'PEPPOL_NO_RECIPIENT')->first();
    $subjects = array_map(fn ($w) => $w->toArray(), $direct->wakeOn);

    $this->s['publisher']->publish(\Elcreator\aFina\Events\Payments\PaymentEvents::captured('afina', '0192a4f0-7c1e-7d3a-9b1e-00000000dddd', '2026-12-08T09:30:00.000Z',
        new \Elcreator\aFina\Events\Money(24600, 'EUR'), 'final', 'card', 'ch_2', 'test', [$allocation('1001'), $allocation('1002')], [], 'card', 'fact-two', [], false,
        ['captured_at' => '2026-12-08T09:30:00.000Z']));
    $worker();
    $parked = DB::table('afina_deliveries')->first();
    $before = count($this->fake->invoices());
    $this->fake->registerParticipant('9915:2099000002');
    $worker();
    $unresolved = DB::table('afina_deliveries')->value('sends');
    $stillOne = count($this->fake->invoices());
    $this->s['reviews']->resolve((int) $review->id, 'operator-1', 'The buyer registered for Peppol.');
    $worker();
    $resumed = DB::table('afina_deliveries')->first();
    $wake = \Elcreator\aFinaEfaktura\Review\ReviewQueue::wakeSubject((int) $review->id)->toArray();

    expect($direct->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($subjects)->toContain(['source' => EFAKTURA_TEST_SOURCE, 'entity_type' => 'order', 'entity_id' => '1001'])
        ->and($subjects)->toContain($wake)
        ->and($parked->status)->toBe('parked')
        ->and(json_decode($parked->wake_on, true))->toContain($wake)
        ->and($before)->toBe(1)
        // Only resolving the review wakes it, not the worker on its own.
        ->and([$unresolved, $stillOne])->toBe([$parked->sends, 1])
        ->and(array_column($this->fake->invoices(), 'order_number'))->toEqualCanonicalizing(['DEMO-1002', 'DEMO-1001'])
        // Resumed: now it waits only for the Peppol sends to be confirmed, before posting the payments.
        ->and($resumed->sends)->toBe($parked->sends + 1)
        ->and($resumed->park_code)->toBe('AWAITING_SENT')
        ->and(json_decode($resumed->wake_on, true))->not->toContain($wake);
});

it('wakes a payment parked for the invoice when efaktura:invoice issues it, and posts it with no new order event', function () {
    ($this->setUp)(['invoice' => ['trigger' => 'manual', 'delivery_date' => 'trigger_date']]);
    $this->s['orders']->put(efakturaOrder());
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $minimiser = \Elcreator\aFina\Minimisation\Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));
    $worker = fn () => (new \Elcreator\aFina\Delivery\DeliveryWorker($this->s['subscriptions'], new \Elcreator\aFina\Outbox\EventStore(), \Elcreator\aFina\Delivery\Backoff::fromConfig([]),
        new \Elcreator\aFina\Delivery\Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);
    $paymentId = '0192a4f0-7c1e-7d3a-9b1e-00000000d003';
    $payment = \Elcreator\aFina\Events\Payments\PaymentEvents::captured('afina', $paymentId, '2026-12-08T09:30:00.000Z',
        new \Elcreator\aFina\Events\Money(5000, 'EUR'), 'final', 'card', 'ch-partial', 'test', [new \Elcreator\aFina\Events\Payments\PaymentAllocation(EFAKTURA_TEST_SOURCE, '1001', 5000)],
        [], 'card', 'fact-partial', [], false, ['captured_at' => '2026-12-08T09:30:00.000Z', 'payment_id' => $paymentId]);
    $row = fn () => DB::table('afina_deliveries')->where('event_id', $payment->event_id)->first();

    $this->s['publisher']->publish($payment);
    $worker();
    $waiting = $row();
    [$code] = efakturaRun(new \Elcreator\aFinaEfaktura\Console\InvoiceCommand(), ['order' => '1001', '--reason' => 'Issued at the counter'], $this->s['reader'], $this->s['router'],
        $this->s['repo'], $this->s['clients'], $this->s['exporter'], $this->s['reviews'], $this->s['clock']);
    $worker();
    $woken = $row();
    efakturaRunOriginalJob($this->s);
    $worker();
    $invoice = array_values($this->fake->invoices())[0];

    expect([$waiting->status, $waiting->park_code])->toBe(['parked', 'AWAITING_INVOICE'])
        ->and($code)->toBe(0)
        // The K44 record of the invoice woke it (the kernel wakes the document's linked orders); then the original did.
        ->and($woken->sends)->toBe($waiting->sends + 1)
        ->and([$woken->status, $woken->park_code])->toBe(['parked', 'AWAITING_SENT'])
        ->and($row()->status)->toBe('succeeded')
        ->and(array_column($invoice['payments'], 'amount_minor'))->toBe([5000]);
});

it('wakes a payment parked on the order by its own wake when the invoice is referenced, without the kernel\'s link wake', function () {
    $order = efakturaOrder();
    $this->s['orders']->put($order);
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $minimiser = \Elcreator\aFina\Minimisation\Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));
    $worker = fn () => (new \Elcreator\aFina\Delivery\DeliveryWorker($this->s['subscriptions'], new \Elcreator\aFina\Outbox\EventStore(), \Elcreator\aFina\Delivery\Backoff::fromConfig([]),
        new \Elcreator\aFina\Delivery\Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);
    $invoice = new \Elcreator\aFinaEfaktura\Invoice\IssuedInvoice('inv-wake', '0001', 'FA', 'issued', 'invoice', 'EUR', 12300, 10000, 2300, '2026-12-08', '2026-12-08', null, null, 'DEMO-1001', null);
    // The K44 document exists before the payment parks, so recording the link again is no kernel link wake.
    $this->s['recorder']->record($this->s['connection'], $order, $invoice, false, new \Elcreator\aFina\Documents\DocumentRecipient('Example Buyer s.r.o.'));
    DB::table('afina_external_refs')->delete();
    $depositId = '0192a4f0-7c1e-7d3a-9b1e-00000000d009';
    $deposit = \Elcreator\aFina\Events\Payments\PaymentEvents::captured('afina', $depositId, '2026-12-08T09:30:00.000Z', new \Elcreator\aFina\Events\Money(5000, 'EUR'), 'deposit',
        'card', 'ch-wake', 'test', [new \Elcreator\aFina\Events\Payments\PaymentAllocation(EFAKTURA_TEST_SOURCE, '1001', 5000)], [], 'card', 'fact-wake', [], false,
        ['captured_at' => '2026-12-08T09:30:00.000Z', 'payment_id' => $depositId]);
    $row = fn () => DB::table('afina_deliveries')->where('event_id', $deposit->event_id)->first();
    $this->s['publisher']->publish($deposit);
    $worker();
    $waiting = $row();
    $worker();
    $idle = $row()->sends;

    $this->s['recorder']->record($this->s['connection'], $order, $invoice, false, null);
    $worker();
    $woken = $row();

    expect([$waiting->status, $waiting->park_code])->toBe(['parked', 'AWAITING_FULL_PAYMENT'])
        ->and($idle)->toBe($waiting->sends)
        ->and($woken->sends)->toBe($waiting->sends + 1)
        ->and($woken->park_code)->not->toBe('AWAITING_FULL_PAYMENT');
});

it('wakes a parked deposit when the final payment records the invoice, and posts both once the send is confirmed', function () {
    $this->s['orders']->put(efakturaOrder());
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $minimiser = \Elcreator\aFina\Minimisation\Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));
    $worker = fn () => (new \Elcreator\aFina\Delivery\DeliveryWorker($this->s['subscriptions'], new \Elcreator\aFina\Outbox\EventStore(), \Elcreator\aFina\Delivery\Backoff::fromConfig([]),
        new \Elcreator\aFina\Delivery\Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);
    [$depositId, $finalId] = ['0192a4f0-7c1e-7d3a-9b1e-00000000d001', '0192a4f0-7c1e-7d3a-9b1e-00000000d002'];
    $this->s['financeHolder']['finance'] = [efakturaFinancePayment(5000, $depositId), efakturaFinancePayment(7300, $finalId)];
    $captured = fn (string $id, int $amount, string $kind, string $fact) => \Elcreator\aFina\Events\Payments\PaymentEvents::captured('afina', $id, '2026-12-08T09:30:00.000Z',
        new \Elcreator\aFina\Events\Money($amount, 'EUR'), $kind, 'card', 'ch-' . $fact, 'test', [new \Elcreator\aFina\Events\Payments\PaymentAllocation(EFAKTURA_TEST_SOURCE, '1001', $amount)],
        [], 'card', $fact, [], false, ['captured_at' => '2026-12-08T09:30:00.000Z', 'payment_id' => $id]);
    $deposit = $captured($depositId, 5000, 'deposit', 'fact-deposit');
    $row = fn (string $eventId) => DB::table('afina_deliveries')->where('event_id', $eventId)->first();

    $this->s['publisher']->publish($deposit);
    $worker();
    $waiting = $row($deposit->event_id);
    $worker();
    $idle = $row($deposit->event_id)->sends;
    $final = $captured($finalId, 7300, 'final', 'fact-final');
    $this->s['publisher']->publish($final);
    $worker();
    $woken = $row($deposit->event_id);
    $job = efakturaRunOriginalJob($this->s);
    $worker();
    $invoice = array_values($this->fake->invoices())[0];

    expect([$waiting->status, $waiting->park_code])->toBe(['parked', 'AWAITING_FULL_PAYMENT'])
        ->and(json_decode($waiting->wake_on, true))->toContain(['source' => EFAKTURA_TEST_SOURCE, 'entity_type' => 'order', 'entity_id' => '1001'])
        ->and($idle)->toBe($waiting->sends)
        // Recording the invoice in K44 woke it (the kernel wakes the document's linked orders); now it waits for SENT.
        ->and($woken->sends)->toBe($waiting->sends + 1)
        ->and([$woken->status, $woken->park_code])->toBe(['parked', 'AWAITING_SENT'])
        ->and($job->kind)->toBe('succeeded')
        ->and([$row($deposit->event_id)->status, $row($final->event_id)->status])->toBe(['succeeded', 'succeeded'])
        ->and(array_column($invoice['payments'], 'amount_minor'))->toEqualCanonicalizing([5000, 7300])
        ->and($invoice['status'])->toBe('paid');
});

it('ends a refund that waited for its invoice up to refunds.no_invoice_review_days as REFUND_NO_INVOICE, before the kernel\'s park deadline', function () {
    ($this->setUp)(['refunds' => ['no_invoice_review_days' => 10]]);
    $this->s['orders']->put(efakturaOrder(['customer' => efakturaPerson()]));
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $minimiser = \Elcreator\aFina\Minimisation\Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));
    $worker = fn () => (new \Elcreator\aFina\Delivery\DeliveryWorker($this->s['subscriptions'], new \Elcreator\aFina\Outbox\EventStore(), \Elcreator\aFina\Delivery\Backoff::fromConfig([]),
        new \Elcreator\aFina\Delivery\Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);
    $refund = \Elcreator\aFina\Events\Payments\PaymentEvents::refunded('afina', '0192a4f0-7c1e-7d3a-9b1e-00000000beef', '2026-12-08T09:45:00.000Z',
        new \Elcreator\aFina\Events\Money(12300, 'EUR'), 'final', 'card', 're_1', 'test', null,
        [new \Elcreator\aFina\Events\Payments\PaymentAllocation(EFAKTURA_TEST_SOURCE, '1001', 12300)], [], [], 'card', 'refund-fact-1');
    $row = fn () => DB::table('afina_deliveries')->where('event_id', $refund->event_id)->where('consumer_id', 'like', '%/refunds.v1')->first();

    $this->s['publisher']->publish($refund);
    $worker();
    $parked = $row();
    efakturaTravel($this->fake, 9 * 86400);
    $worker();
    $still = $row();
    efakturaTravel($this->fake, 86400 + 60);
    $worker();
    $review = DB::table('efaktura_reviews')->where('code', 'REFUND_NO_INVOICE')->first();

    expect([$parked->status, $parked->park_code])->toBe(['parked', 'AWAITING_INVOICE'])
        ->and([$still->status, $still->park_code])->toBe(['parked', 'AWAITING_INVOICE'])
        ->and($row()->status)->toBe('succeeded')
        ->and(json_decode((string) $row()->remote_receipt, true))->toMatchArray(['review' => 'REFUND_NO_INVOICE'])
        ->and(json_decode((string) $review->details, true))->toMatchArray(['order_id' => '1001', 'reason' => 'not_peppol', 'amount_minor' => 12300]);
});

it('tells the operator the invoice appeared when it is recorded while the refund turns into REFUND_NO_INVOICE', function () {
    ($this->setUp)(['refunds' => ['no_invoice_review_days' => 10]]);
    $this->s['orders']->put(efakturaOrder(['customer' => efakturaPerson()]));
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $minimiser = \Elcreator\aFina\Minimisation\Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));
    $worker = fn () => (new \Elcreator\aFina\Delivery\DeliveryWorker($this->s['subscriptions'], new \Elcreator\aFina\Outbox\EventStore(), \Elcreator\aFina\Delivery\Backoff::fromConfig([]),
        new \Elcreator\aFina\Delivery\Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);
    $refund = \Elcreator\aFina\Events\Payments\PaymentEvents::refunded('afina', '0192a4f0-7c1e-7d3a-9b1e-00000000beef', '2026-12-08T09:45:00.000Z',
        new \Elcreator\aFina\Events\Money(12300, 'EUR'), 'final', 'card', 're_1', 'test', null,
        [new \Elcreator\aFina\Events\Payments\PaymentAllocation(EFAKTURA_TEST_SOURCE, '1001', 12300)], [], [], 'card', 'refund-fact-1');
    $recorded = false;
    // The invoice recorder scanned the reviews before this one was inserted, and its reference lands right after the insert.
    DB::listen(function ($query) use (&$recorded): void {
        if (!$recorded && str_starts_with(strtolower($query->sql), 'insert') && str_contains($query->sql, 'efaktura_reviews') && in_array('REFUND_NO_INVOICE', $query->bindings, true)) {
            $recorded = true;
            $this->s['orderRefs']->attach($this->s['connection'], $this->s['reader']->readAny($this->s['connection'], '1001'),
                \Elcreator\aFinaEfaktura\Invoice\IssuedInvoice::fromArray(['id' => 'inv-late', 'number' => '2026001', 'status' => 'sent', 'type' => 'invoice', 'currency' => 'EUR']));
        }
    });

    $this->s['publisher']->publish($refund);
    $worker();
    efakturaTravel($this->fake, 10 * 86400 + 60);
    $worker();
    $subject = 'order:' . EFAKTURA_TEST_SOURCE . ':1001:refund:';
    $appeared = DB::table('efaktura_reviews')->where('code', 'REFUND_INVOICE_APPEARED')->get();

    expect($recorded)->toBeTrue()
        ->and(DB::table('efaktura_reviews')->where('code', 'REFUND_NO_INVOICE')->count())->toBe(1)
        ->and($appeared)->toHaveCount(1)
        ->and($appeared[0]->subject_key)->toStartWith($subject)
        ->and(json_decode((string) $appeared[0]->details, true))->toMatchArray(['order_id' => '1001', 'invoice_id' => 'inv-late', 'amount_minor' => 12300]);
});

it('keeps the refund review limit a day short of the kernel\'s park limit of the refunds consumer', function () {
    $parks = fn (\Elcreator\aFina\Delivery\Parking $parking) => new \Elcreator\aFinaEfaktura\Refunds\RefundParks(null, $parking);

    expect($parks(new \Elcreator\aFina\Delivery\Parking(90))->limitHours('c1', 30))->toBe(720)
        ->and($parks(new \Elcreator\aFina\Delivery\Parking(10))->limitHours('c1', 30))->toBe(216)
        ->and($parks(new \Elcreator\aFina\Delivery\Parking(90, 21600, ['afinaefaktura/c1/refunds.v1' => 5]))->limitHours('c1', 30))->toBe(96)
        ->and($parks(new \Elcreator\aFina\Delivery\Parking(1))->limitHours('c1', 30))->toBe(12);
});

it('keeps one REFUND_NO_INVOICE review per refund of an order, with the refund named in it', function () {
    ($this->setUp)(['refunds' => ['no_invoice_review_days' => 10]]);
    $this->s['orders']->put(efakturaOrder(['customer' => efakturaPerson()]));
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $minimiser = \Elcreator\aFina\Minimisation\Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));
    $worker = fn () => (new \Elcreator\aFina\Delivery\DeliveryWorker($this->s['subscriptions'], new \Elcreator\aFina\Outbox\EventStore(), \Elcreator\aFina\Delivery\Backoff::fromConfig([]),
        new \Elcreator\aFina\Delivery\Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);

    foreach ([[12300, 'refund-fact-1'], [4500, 'refund-fact-2']] as [$amount, $fact]) {
        $this->s['publisher']->publish(\Elcreator\aFina\Events\Payments\PaymentEvents::refunded('afina', \Illuminate\Support\Str::uuid()->toString(), '2026-12-08T09:45:00.000Z',
            new \Elcreator\aFina\Events\Money($amount, 'EUR'), 'final', 'card', 're_' . $fact, 'test', null,
            [new \Elcreator\aFina\Events\Payments\PaymentAllocation(EFAKTURA_TEST_SOURCE, '1001', $amount)], [], [], 'card', $fact));
    }

    $worker();
    efakturaTravel($this->fake, 10 * 86400 + 60);
    $worker();
    $reviews = DB::table('efaktura_reviews')->where('code', 'REFUND_NO_INVOICE')->orderBy('id')->get();

    expect($reviews)->toHaveCount(2)
        ->and($reviews->pluck('subject_key')->unique())->toHaveCount(2)
        ->and($reviews->map(fn ($r) => json_decode((string) $r->details, true)['amount_minor'])->all())->toEqualCanonicalizing([12300, 4500]);
});

it('does not raise a REFUND_NO_INVOICE review again, or reopen a resolved one, while another order of the refund still waits', function () {
    ($this->setUp)(['refunds' => ['no_invoice_review_days' => 1]]);
    $this->s['orders']->put(efakturaOrder(['localId' => '1001', 'customer' => efakturaPerson(), 'reference' => 'DEMO-1001']));
    $this->s['orders']->put(efakturaOrder(['localId' => '1002', 'reference' => 'DEMO-1002']));
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $minimiser = \Elcreator\aFina\Minimisation\Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));
    $worker = fn () => (new \Elcreator\aFina\Delivery\DeliveryWorker($this->s['subscriptions'], new \Elcreator\aFina\Outbox\EventStore(), \Elcreator\aFina\Delivery\Backoff::fromConfig([]),
        new \Elcreator\aFina\Delivery\Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);
    $allocation = fn (string $id) => new \Elcreator\aFina\Events\Payments\PaymentAllocation(EFAKTURA_TEST_SOURCE, $id, 12300);
    $refunds = fn () => DB::table('afina_deliveries')->where('consumer_id', 'like', '%/refunds.v1')->first();

    // Order 1002 is invoiced and its Peppol send not settled: its part of the refund keeps waiting.
    $this->fake->inject(\Elcreator\aFinaEfaktura\Testing\Fault::rateLimited(), 'POST', 'peppol/send/*');
    $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured(['allocations' => [[EFAKTURA_TEST_SOURCE, '1002', 12300]]]));
    $this->s['publisher']->publish(\Elcreator\aFina\Events\Payments\PaymentEvents::refunded('afina', '0192a4f0-7c1e-7d3a-9b1e-00000000beef', '2026-12-08T09:45:00.000Z',
        new \Elcreator\aFina\Events\Money(24600, 'EUR'), 'final', 'card', 're_1', 'test', null, [$allocation('1001'), $allocation('1002')], [], [], 'card', 'refund-fact-1'));
    $worker();
    $first = $refunds();
    efakturaTravel($this->fake, 86400 + 60);
    $worker();
    $review = DB::table('efaktura_reviews')->where('code', 'REFUND_NO_INVOICE')->first();
    $this->s['reviews']->resolve((int) $review->id, 'operator-1', 'Credited by hand.');
    $sends = $refunds()->sends;
    efakturaTravel($this->fake, 3600);
    $worker();

    expect($first->status)->toBe('parked')
        ->and($refunds()->sends)->toBeGreaterThan($sends)
        ->and($refunds()->status)->toBe('parked')
        ->and(DB::table('efaktura_reviews')->where('code', 'REFUND_NO_INVOICE')->get()->map(fn ($r) => $r->status)->all())->toBe(['resolved']);
});

it('settles a refund\'s credit note through the outbox with the refund id the default view keeps, and not with a site view without it', function (bool $sitePolicy) {
    $this->s['orders']->put(efakturaOrder());
    $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
    efakturaRunOriginalJob($this->s);
    $this->s['delivery']->payment($this->s['connection']->id(), efakturaCaptured());
    $this->s['orders']->put(efakturaOrder(['status' => 5]));
    $refundId = efakturaFinanceRefund('0192a4f0-7c1e-7d3a-9b1e-0000000r00e1');
    $id = RefundsSubscriber::consumerId($this->s['connection']->id());

    if ($sitePolicy) {
        // A site policy written before refund_id was allowed.
        $old = array_values(array_diff(Consumers::REFUNDS_ALLOW, ['/refund_id']));
        $this->config->set('cms.settings.aFina.minimisation.recipients', [$id => ['mode' => Minimiser::ALLOWLIST, 'allow' => $old, 'mask' => []]]);
    }

    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $minimiser = Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation', []));
    $entity = '0192a4f0-7c1e-7d3a-9b1e-00000000beef';
    $this->s['publisher']->publish(\Elcreator\aFina\Events\Payments\PaymentEvents::refunded('afina', $entity, '2026-12-08T09:45:00.000Z',
        new \Elcreator\aFina\Events\Money(12300, 'EUR'), 'final', 'card', 're_1', 'test', new \Elcreator\aFina\Events\Payments\PaymentReference('fact-capture-1', 'ch_1'),
        [new \Elcreator\aFina\Events\Payments\PaymentAllocation(EFAKTURA_TEST_SOURCE, '1001', 12300)], [], [], 'card', 'refund-fact-e1', [], false,
        ['refunded_at' => '2026-12-08T09:45:00.000Z', 'payment_id' => $entity, 'refund_id' => $refundId]));
    (new \Elcreator\aFina\Delivery\DeliveryWorker($this->s['subscriptions'], new \Elcreator\aFina\Outbox\EventStore(), \Elcreator\aFina\Delivery\Backoff::fromConfig([]),
        new \Elcreator\aFina\Delivery\Heartbeat(), 60, 50, minimiser: $minimiser))->run(100);

    expect(DB::table('afina_deliveries')->where('consumer_id', $id)->value('status'))->toBe('succeeded')
        ->and(DB::table('afina_document_correction_settlements')->pluck('ref')->all())->toBe($sitePolicy ? [] : [$refundId]);
})->with(['default view' => false, 'site view without refund_id' => true]);

it('tells a policy that hides the refund id as aFina applies it', function (?array $policy, bool $hidden) {
    $connection = $this->s['connection']->id();
    $id = RefundsSubscriber::consumerId($connection);
    $this->config->set('cms.settings.aFina.minimisation.recipients', $policy === null ? [] : [$id => $policy]);
    $told = Consumers::refundIdHidden($this->config, $connection);
    $this->consumers->register($this->s['subscriptions'], $this->config, $this->s['connections']->all());
    $record = \Elcreator\aFina\Events\EventRecord::class;
    $event = efakturaRefunded(['refundId' => '0192a4f0-7c1e-7d3a-9b1e-0000000000f1']);
    $seen = Minimiser::fromConfig((array) $this->config->get('cms.settings.aFina.minimisation'))->project(new $record($event, 1, $event->aggregateKey(), 1, \Elcreator\aFina\Events\EventValidator::payloadHash($event->payload), 'local'), $id)->event->payload;

    expect($told)->toBe($hidden)
        ->and(($seen['refund_id'] ?? null) !== $event->payload['refund_id'])->toBe($hidden)
        ->and(Consumers::refundIdHidden($this->config, $connection))->toBe($hidden);
})->with([
    'none of the site' => [null, false],
    'everything' => [['mode' => Minimiser::FULL], false],
    'named' => [['mode' => Minimiser::ALLOWLIST, 'allow' => ['/amount_minor', '/refund_id']], false],
    'a wildcard' => [['mode' => Minimiser::ALLOWLIST, 'allow' => ['/*']], false],
    'left out' => [['mode' => Minimiser::ALLOWLIST, 'allow' => Consumers::PAYMENTS_ALLOW], true],
    'a deeper wildcard' => [['mode' => Minimiser::ALLOWLIST, 'allow' => ['/refund_id/*', '/*/*']], true],
    'masked' => [['mode' => Minimiser::ALLOWLIST, 'allow' => ['/*'], 'mask' => ['/refund_id']], true],
    'observe' => [['mode' => Minimiser::OBSERVE], true],
    'no mode' => [[], true],
]);
