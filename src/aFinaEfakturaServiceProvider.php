<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura;

use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Console\Schedules;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Documents\DocumentFiles;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFinaEfaktura\Account\OrganizationSnapshots;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnectionSource;
use Elcreator\aFinaEfaktura\Console\DeadlinesCommand;
use Elcreator\aFinaEfaktura\Console\DoctorCommand;
use Elcreator\aFinaEfaktura\Console\HoldCommand;
use Elcreator\aFinaEfaktura\Console\InvoiceCommand;
use Elcreator\aFinaEfaktura\Console\MappingsCheckCommand;
use Elcreator\aFinaEfaktura\Console\MappingsExportCommand;
use Elcreator\aFinaEfaktura\Console\MappingsImportCommand;
use Elcreator\aFinaEfaktura\Console\OrganizationsCommand;
use Elcreator\aFinaEfaktura\Console\PollCommand;
use Elcreator\aFinaEfaktura\Console\RecordCommand;
use Elcreator\aFinaEfaktura\Console\SettleRefundsCommand;
use Elcreator\aFinaEfaktura\Console\WebhooksInstallCommand;
use Elcreator\aFinaEfaktura\Console\WebhooksRotateCommand;
use Elcreator\aFinaEfaktura\Deadlines\DeadlineWatcher;
use Elcreator\aFinaEfaktura\Delivery\Consumers;
use Elcreator\aFinaEfaktura\Delivery\InvoiceDelivery;
use Elcreator\aFinaEfaktura\Documents\DocumentRecorder;
use Elcreator\aFinaEfaktura\Documents\HoldDeadlines;
use Elcreator\aFinaEfaktura\Documents\ManualStatus;
use Elcreator\aFinaEfaktura\Documents\OriginalFetchJob;
use Elcreator\aFinaEfaktura\Export\InvoiceExporter;
use Elcreator\aFinaEfaktura\Export\OrderPayments;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Http\OutcomeMapper;
use Elcreator\aFinaEfaktura\Inbound\EventSchedule;
use Elcreator\aFinaEfaktura\Inbound\InboundFacts;
use Elcreator\aFinaEfaktura\Inbound\InboundJob;
use Elcreator\aFinaEfaktura\Inbound\InboundQueue;
use Elcreator\aFinaEfaktura\Inbound\Poller;
use Elcreator\aFinaEfaktura\Inbound\PollJob;
use Elcreator\aFinaEfaktura\Inbound\SentDocuments;
use Elcreator\aFinaEfaktura\Inbound\WebhookProcessor;
use Elcreator\aFinaEfaktura\Inbound\Webhooks;
use Elcreator\aFinaEfaktura\Inbound\WebhookVerifier;
use Elcreator\aFinaEfaktura\Invoice\CreateIntents;
use Elcreator\aFinaEfaktura\Invoice\InvoiceBuilder;
use Elcreator\aFinaEfaktura\Invoice\InvoiceIssuer;
use Elcreator\aFinaEfaktura\Issuer\AnswerWatch;
use Elcreator\aFinaEfaktura\Issuer\EfakturaIssuer;
use Elcreator\aFinaEfaktura\Items\LineItems;
use Elcreator\aFinaEfaktura\Mappings\EfakturaMappings;
use Elcreator\aFinaEfaktura\Mappings\EfakturaMappingValidator;
use Elcreator\aFinaEfaktura\Mappings\MappingTransfer;
use Elcreator\aFinaEfaktura\Orders\OrderReader;
use Elcreator\aFinaEfaktura\Payments\PaymentIntents;
use Elcreator\aFinaEfaktura\Payments\PaymentOrigins;
use Elcreator\aFinaEfaktura\Payments\PaymentPoster;
use Elcreator\aFinaEfaktura\Peppol\EfakturaTransport;
use Elcreator\aFinaEfaktura\Peppol\Eligibility;
use Elcreator\aFinaEfaktura\Peppol\FirstTries;
use Elcreator\aFinaEfaktura\Peppol\NoRecipientActions;
use Elcreator\aFinaEfaktura\Refunds\RefundAllocations;
use Elcreator\aFinaEfaktura\Refunds\RefundReviewActions;
use Elcreator\aFinaEfaktura\Peppol\PeppolSender;
use Elcreator\aFinaEfaktura\Refunds\CreditNoteAdoptions;
use Elcreator\aFinaEfaktura\Refunds\BlockedReviews;
use Elcreator\aFinaEfaktura\Refunds\CreditNoteIssuer;
use Elcreator\aFinaEfaktura\Refunds\RefundParks;
use Elcreator\aFinaEfaktura\Refunds\SentInvoiceCredits;
use Elcreator\aFinaEfaktura\Refunds\SettlementBackfill;
use Elcreator\aFinaEfaktura\Refunds\CreditNotes;
use Elcreator\aFinaEfaktura\Refunds\CancellationStart;
use Elcreator\aFinaEfaktura\Refunds\CancelledStatusStarts;
use Elcreator\aFinaEfaktura\Refunds\InvoiceVoider;
use Elcreator\aFinaEfaktura\Refunds\OrderCancellations;
use Elcreator\aFinaEfaktura\Peppol\RecipientLookup;
use Elcreator\aFinaEfaktura\Peppol\SendWindow;
use Elcreator\aFinaEfaktura\Peppol\Transport;
use Elcreator\aFinaEfaktura\Quota\ConnectionFlags;
use Elcreator\aFinaEfaktura\Quota\QuotaBudget;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Routing\Router;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\KernelSupport;
use Elcreator\aFinaEfaktura\Support\Settings;
use Elcreator\aFinaEfaktura\Tax\TaxResolver;
use EvolutionCMS\ServiceProvider;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Factory;

/**
 * Registers aFinaEfaktura with Evolution CMS. The package works only through the aFina kernel: it boots without
 * Finance, without eMCP and without an order source, and does no network or database work while registering.
 * The connection kind is added to the kernel's sources when they are built (only on an aFina that has the APIs it
 * implements); the consumers of every connection that is not disabled when the subscription registry is built, and
 * the job `efaktura.original` when the job registry is.
 */
class aFinaEfakturaServiceProvider extends ServiceProvider
{
    /**
     * Manager icon: a Tabler name for 3.6 (check the installed blade-tabler-icons has it: `svg()` throws on one it
     * lacks) and Font Awesome 5 for 3.5. No menu entry uses it yet.
     */
    public const MODULE_ICON = 'tabler-file-euro';
    public const MODULE_ICON_FALLBACK = 'fa fa-file-export';

    /** Translation namespace, and the config key under `cms.settings`. */
    public const NAME = 'aFinaEfaktura';
    public const VERSION = '0.1.0';

    /** Connection provider and K44 document provider id. */
    public const PROVIDER = 'efaktura';

    /** `source` of the package's own events. */
    public const SOURCE = 'afinaefaktura';

    public function register(): void
    {
        $this->mergePackageConfig();

        // Built lazily: nothing here touches the network or the database while the site boots.
        $this->app->singleton(Settings::class, static fn ($app) => Settings::fromConfig($app));
        $this->app->singleton(ConnectionFlags::class, static fn () => new ConnectionFlags());
        $this->app->singleton(QuotaBudget::class, static fn ($app) => new QuotaBudget($app->make(Settings::class), $app->make(ConnectionFlags::class)));
        $this->app->singleton(OrganizationSnapshots::class, static fn ($app) => new OrganizationSnapshots($app->make(ConnectionRepository::class), $app->make(ConnectionFlags::class)));
        $this->app->singleton(ReviewQueue::class, static fn ($app) => new ReviewQueue(null, $app->make(Parking::class)));
        $this->app->singleton(EfakturaConnections::class, static fn ($app) => new EfakturaConnections($app->make(ConnectionRepository::class)));
        $this->app->singleton(EfakturaClients::class, static fn ($app) => new EfakturaClients(
            $app->make(ConnectionRepository::class),
            $app->make(Factory::class),
            $app->make(Settings::class),
            $app->make(QuotaBudget::class),
            $app->make(OrganizationSnapshots::class),
            $app->bound('log') ? $app->make('log') : null,
            null,
            $app->make(ReviewQueue::class),
            is_numeric($max = $app['config']->get('cms.settings.aFina.documents.max_bytes')) ? (int) $max : null,
        ));

        // Routing, buyer, lines and mappings (EF03), built on first use.
        $this->app->singleton(Router::class, static fn ($app) => new Router($app->make(EfakturaConnections::class), $app->make(ExternalReferenceRepository::class), $app->make(Settings::class)));
        $this->app->singleton(BuyerPayload::class, static fn ($app) => new BuyerPayload($app->make(Settings::class)));
        $this->app->singleton(EfakturaMappings::class, static fn ($app) => new EfakturaMappings($app->make(MappingRepository::class), $app->make(Settings::class)));
        $this->app->singleton(EfakturaMappingValidator::class, static fn ($app) => new EfakturaMappingValidator($app->make(EfakturaConnections::class), $app->make(Settings::class)));
        $this->app->singleton(MappingTransfer::class, static fn ($app) => new MappingTransfer($app->make(MappingRepository::class), $app->make(Settings::class)));
        $this->app->singleton(LineItems::class, static fn ($app) => new LineItems($app->make(EfakturaMappings::class), $app->make(Settings::class)));

        // Tax, the invoice payload, Peppol eligibility and the recipient lookup (EF04), built on first use.
        $this->app->singleton(TaxResolver::class, static fn ($app) => new TaxResolver($app->make(EfakturaMappings::class), $app->make(Settings::class)));
        $this->app->singleton(Eligibility::class, static fn ($app) => new Eligibility($app->make(Settings::class), $app->make(BuyerPayload::class), $app->make(TaxResolver::class)));
        $this->app->singleton(InvoiceBuilder::class, static fn ($app) => new InvoiceBuilder(
            $app->make(TaxResolver::class),
            $app->make(EfakturaMappings::class),
            $app->make(BuyerPayload::class),
            $app->make(LineItems::class),
            $app->make(Eligibility::class),
            $app->make(Settings::class),
            $app->bound('events') ? $app->make('events') : null,
        ));
        $this->app->singleton(RecipientLookup::class, static fn ($app) => new RecipientLookup(
            $app->make(EfakturaClients::class),
            $app->make(Settings::class),
            $app->bound('cache.store') ? $app->make('cache.store') : null,
        ));

        $this->registerExport();
        $this->registerInbound();
        $this->registerExceptions();

        // Disabled (`enabled` = false): nothing is registered in the kernel. The package keeps no data-subject
        // listener of its own: its data lives in aFina's tables, which the kernel erases and exports.
        if (!self::enabled($this->app)) {
            return;
        }

            // The efaktura.sk kind in aFina's Connections tab (with Connect), `afina:connection:*` commands and agent tools.
            $this->whenResolved(ConnectionSources::class, static function (ConnectionSources $sources, Container $app): void {
                if (KernelSupport::of($app)->supported()) {
                    $sources->add(new EfakturaConnectionSource(static fn () => $app->make(EfakturaClients::class), static fn (): string => self::siteName()));
                }
            });
            // One of the services aFina chooses from for each order.
            $this->whenResolved(IssuerRegistry::class, static function (IssuerRegistry $issuers, Container $app): void {
                if (KernelSupport::of($app)->supported()) {
                    $issuers->register($app->make(EfakturaIssuer::class));
                }
            });
            // Open reviews in aFina's Reviews tab, digest and health (kernel K52, review actions K62: KernelSupport needs both).
            if (class_exists(\Elcreator\aFina\Review\ReviewSources::class)) {
                $this->whenResolved(\Elcreator\aFina\Review\ReviewSources::class, static function (\Elcreator\aFina\Review\ReviewSources $sources, Container $app): void {
                    if (KernelSupport::of($app)->supported()) {
                        $sources->add(new \Elcreator\aFinaEfaktura\Review\EfakturaReviewSource($app->make(ReviewQueue::class), static fn () => $app->make(NoRecipientActions::class),
                            static fn () => $app->make(RefundReviewActions::class)));
                    }
                });
            }
            $this->whenResolved(SubscriptionRegistry::class, fn (SubscriptionRegistry $registry, Container $app) => $this->subscribe($registry, $app));
            $this->whenResolved(JobHandlerRegistry::class, static function (JobHandlerRegistry $jobs, Container $app): void {
                if (!KernelSupport::of($app)->supported()) {
                    return;
                }

                foreach ([DocumentRecorder::JOB => OriginalFetchJob::class, InboundJob::TYPE => InboundJob::class, PollJob::TYPE => PollJob::class] as $type => $handler) {
                    if (!$jobs->has($type)) {
                        $jobs->register($type, $handler);
                    }
                }
            });
            $this->whenResolved(WebhookRegistry::class, static function (WebhookRegistry $webhooks, Container $app): void {
                if (!KernelSupport::of($app)->supported()) {
                    return;
                }

                $webhooks->register(self::PROVIDER, $app->make(WebhookVerifier::class), $app->make(WebhookProcessor::class));
            });
    }

    /** The package switch: `enabled` in the config, `AFINAEFAKTURA_ENABLED` in the environment. */
    public static function enabled(Container $app): bool
    {
        return (bool) $app['config']->get('cms.settings.' . self::NAME . '.enabled', true);
    }

    /** Operator actions, manual records and the deadline watch (EF07): all lazy. */
    private function registerExceptions(): void
    {
        $this->app->singleton(NoRecipientActions::class, static fn ($app) => new NoRecipientActions(
            $app->make(ReviewQueue::class),
            $app->make(HoldDeadlines::class),
            $app->make(RecipientLookup::class),
            $app->make(ConnectionRepository::class),
            $app->make(DocumentQueries::class),
            $app->make(DocumentRecorder::class),
            $app->make(OrderReferences::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
        ));
        $this->app->singleton(RefundReviewActions::class, static fn ($app) => new RefundReviewActions(
            $app->make(ReviewQueue::class),
            new RefundAllocations(),
            $app->make(ConnectionRepository::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            parks: new RefundParks($app->make(DeliveryQueries::class), $app->make(Parking::class)),
            adoptions: new CreditNoteAdoptions($app->make(EfakturaClients::class), $app->make(CreditNotes::class), $app->make(DocumentRecorder::class)),
        ));
        $this->app->singleton(ManualStatus::class, static fn ($app) => new ManualStatus($app->make(DocumentQueries::class), $app->make(DocumentRegistry::class), $app->make(Clock::class)));
        $this->app->singleton(DeadlineWatcher::class, static fn ($app) => new DeadlineWatcher(
            $app->make(HoldDeadlines::class),
            $app->make(DocumentQueries::class),
            $app->make(OrderReferences::class),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            $app->make(CheckpointRepository::class),
        ));
    }

    /** Webhooks, polling and delivery states (EF06): all lazy. */
    private function registerInbound(): void
    {
        $this->app->singleton(SentDocuments::class, static fn ($app) => new SentDocuments(null, new EventSchedule($app->make(CheckpointRepository::class), $app->make(Settings::class), $app->make(Clock::class))));
        $this->app->singleton(InboundFacts::class, static fn ($app) => new InboundFacts(null, (bool) $app->make(Settings::class)->get(null, 'webhooks.event_identity', false)));
        $this->app->singleton(InboundQueue::class, static fn ($app) => new InboundQueue($app->make(TaskQueue::class)));
        $this->app->singleton(WebhookVerifier::class, static fn ($app) => new WebhookVerifier($app->make(ConnectionRepository::class), $app->make(Settings::class), $app->make(Clock::class)));
        $this->app->singleton(WebhookProcessor::class, static fn ($app) => new WebhookProcessor($app->make(DocumentQueries::class), $app->make(InboundFacts::class), $app->make(InboundQueue::class)));
        $this->app->singleton(Webhooks::class, static fn ($app) => new Webhooks($app->make(ConnectionRepository::class), $app->make(EfakturaClients::class), $app->make(Clock::class)));
        $this->app->singleton(InboundJob::class, static fn ($app) => new InboundJob(
            $app->make(ConnectionRepository::class),
            $app->make(DocumentQueries::class),
            $app->make(DocumentRegistry::class),
            $app->make(DocumentFiles::class),
            $app->make(DocumentRecorder::class),
            $app->make(OrderReferences::class),
            $app->make(Transport::class),
            $app->make(SentDocuments::class),
            $app->make(InboundFacts::class),
            $app->make(ReviewQueue::class),
            $app->make(ConnectionFlags::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            // The organisation snapshot and health after a participant event: the kernel's check, recorded.
            static function ($connection) use ($app): void {
                $app->make(ConnectionManager::class)->test($connection->id());
            },
        ));
        $this->app->singleton(Poller::class, static fn ($app) => new Poller(
            $app->make(EfakturaClients::class),
            $app->make(CheckpointRepository::class),
            $app->make(DocumentQueries::class),
            $app->make(SentDocuments::class),
            $app->make(InboundFacts::class),
            $app->make(InboundQueue::class),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            $app->make(Webhooks::class),
        ));
        $this->app->singleton(PollJob::class, static fn ($app) => new PollJob($app->make(ConnectionRepository::class), $app->make(Poller::class), $app->make(Settings::class)));
    }

    /** Issuing, sending and payments (EF05): all lazy, nothing runs while the site boots. */
    private function registerExport(): void
    {
        $this->app->singleton(Clock::class, static fn ($app) => $app->make(QuotaBudget::class)->clock());
        $this->app->singleton(Transport::class, static fn ($app) => new EfakturaTransport($app->make(EfakturaClients::class)));
        $this->app->singleton(FirstTries::class, static fn () => new FirstTries());
        $this->app->singleton(CreateIntents::class, static fn () => new CreateIntents());
        $this->app->singleton(HoldDeadlines::class, static fn () => new HoldDeadlines());
        $this->app->singleton(PaymentIntents::class, static fn () => new PaymentIntents());
        $this->app->singleton(SendWindow::class, static fn ($app) => new SendWindow($app->make(Settings::class), $app->make(Clock::class)));
        $this->app->singleton(OrderReferences::class, static fn ($app) => new OrderReferences($app->make(ExternalReferenceRepository::class)));
        $this->app->singleton(OrderReader::class, static fn ($app) => new OrderReader(
            static fn (): ?OrderProviderInterface => $app->bound(OrderProviderInterface::class) ? $app->make(OrderProviderInterface::class) : null,
            $app->make(Settings::class),
        ));
        $this->app->singleton(InvoiceIssuer::class, static fn ($app) => new InvoiceIssuer($app->make(OperationRunner::class), $app->make(CreateIntents::class), $app->make(Settings::class), $app->make(Clock::class),
            $app->make(ReviewQueue::class)));
        $this->app->singleton(DocumentRecorder::class, static fn ($app) => new DocumentRecorder(
            $app->make(DocumentRegistry::class),
            $app->make(DocumentQueries::class),
            $app->make(DocumentFiles::class),
            $app->make(TaskQueue::class),
            $app->make(OrderReferences::class),
            $app->make(Transport::class),
            $app->make(HoldDeadlines::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            $app->make(SentDocuments::class),
            $app->make(InboundQueue::class),
            $app->make(ReviewQueue::class),
        ));
        $this->app->singleton(PeppolSender::class, static fn ($app) => new PeppolSender(
            $app->make(OperationRunner::class),
            $app->make(Transport::class),
            $app->make(SendWindow::class),
            $app->make(DocumentRecorder::class),
            $app->make(QuotaBudget::class),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            $app->make(OrderReferences::class),
        ));
        $this->app->singleton(PaymentPoster::class, static fn ($app) => new PaymentPoster(
            $app->make(OperationRunner::class),
            $app->make(PaymentIntents::class),
            $app->make(ExternalReferenceRepository::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            $app->make(OrderReferences::class),
            new PaymentOrigins($app->make(PaymentIntents::class), static fn (): ?ExternalMoneyLedger => $app->bound(ExternalMoneyLedger::class) ? $app->make(ExternalMoneyLedger::class) : null),
            $app->make(ReviewQueue::class),
        ));
        $this->app->singleton(CancelledStatusStarts::class, static fn ($app) => new CancelledStatusStarts(
            $app->make(CheckpointRepository::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
        ));
        $this->app->singleton(CancellationStart::class, static fn ($app) => new CancellationStart(
            $app->make(OrderReferences::class),
            $app->make(OrderReader::class),
            $app->make(InvoiceIssuer::class),
            $app->make(Clock::class),
            $app->make(CancelledStatusStarts::class),
        ));
        $this->app->singleton(InvoiceExporter::class, static fn ($app) => new InvoiceExporter(
            $app->make(Router::class),
            $app->make(OrderReferences::class),
            $app->make(BuyerPayload::class),
            $app->make(Eligibility::class),
            $app->make(RecipientLookup::class),
            $app->make(FirstTries::class),
            $app->make(SendWindow::class),
            $app->make(InvoiceBuilder::class),
            $app->make(InvoiceIssuer::class),
            $app->make(DocumentRecorder::class),
            $app->make(HoldDeadlines::class),
            $app->make(PeppolSender::class),
            $app->make(PaymentPoster::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            // Finance pages by limit and offset; without Finance the query answers no records.
            OrderPayments::fromQueries(static fn (): PaymentQueries => $app->make(PaymentQueries::class))(...),
            $app->make(CancellationStart::class),
            $app->make(DocumentIssuers::class),
            $app->make(ReviewQueue::class),
        ));
        $this->app->singleton(EfakturaIssuer::class, static fn ($app) => new EfakturaIssuer(
            $app->make(EfakturaConnections::class),
            $app->make(Router::class),
            $app->make(Eligibility::class),
            $app->make(OrderReferences::class),
            $app->make(InvoiceIssuer::class),
            $app->make(DocumentQueries::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
        ));
        $this->app->singleton(AnswerWatch::class, static fn ($app) => new AnswerWatch(
            $app->make(DocumentIssuers::class),
            $app->make(EfakturaConnections::class),
            $app->make(Eligibility::class),
            $app->make(MappingRepository::class),
            $app->make(CheckpointRepository::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
        ));
        $this->app->singleton(InvoiceDelivery::class, static fn ($app) => new InvoiceDelivery(
            $app->make(ConnectionRepository::class),
            $app->make(EfakturaClients::class),
            $app->make(OrderReader::class),
            $app->make(InvoiceExporter::class),
            new OutcomeMapper(),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            $app->make(CreditNoteIssuer::class),
            $app->make(OrderCancellations::class),
        ));
        $this->app->singleton(InvoiceVoider::class, static fn ($app) => new InvoiceVoider(
            $app->make(OperationRunner::class),
            $app->make(OrderReferences::class),
            $app->make(OrderReader::class),
            $app->make(InvoiceIssuer::class),
            $app->make(DocumentRecorder::class),
            $app->make(Transport::class),
            $app->make(PaymentIntents::class),
            $app->make(CreditNotes::class),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            OrderPayments::fromQueries(static fn (): PaymentQueries => $app->make(PaymentQueries::class))(...),
            $app->make(CancellationStart::class),
        ));
        $this->app->singleton(OrderCancellations::class, static fn ($app) => new OrderCancellations(
            $app->make(OrderReferences::class),
            $app->make(ReviewQueue::class),
            $app->make(InvoiceVoider::class),
            $app->make(SentInvoiceCredits::class),
            $app->make(Settings::class),
            $app->make(CancellationStart::class),
        ));
        $this->app->singleton(SentInvoiceCredits::class, static fn ($app) => new SentInvoiceCredits(
            $app->make(CreditNoteIssuer::class),
            $app->make(CreditNotes::class),
            $app->make(OrderReferences::class),
            $app->make(InvoiceVoider::class),
            $app->make(DocumentRecorder::class),
            $app->make(PeppolSender::class),
            $app->make(Transport::class),
            $app->make(SendWindow::class),
            $app->make(OrderReader::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            $app->make(ReviewQueue::class),
        ));
        $this->app->singleton(CreditNotes::class, static fn () => new CreditNotes());
        $this->app->singleton(CreditNoteIssuer::class, static fn ($app) => new CreditNoteIssuer(
            $app->make(OperationRunner::class),
            $app->make(CreditNotes::class),
            $app->make(OrderReferences::class),
            $app->make(InvoiceIssuer::class),
            $app->make(DocumentRecorder::class),
            $app->make(PeppolSender::class),
            $app->make(OrderReader::class),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            $app->make(SendWindow::class),
            $app->make(InvoiceExporter::class),
            new RefundParks($app->make(DeliveryQueries::class), $app->make(Parking::class)),
        ));
        $this->app->singleton(SettlementBackfill::class, static fn ($app) => new SettlementBackfill(
            $app->make(CreditNotes::class),
            $app->make(CreditNoteIssuer::class),
            $app->make(DocumentQueries::class),
            $app->make(DeliveryQueries::class),
        ));
        // Bound by name: since Laravel 13 a command gets null for an optional class the container does not know.
        $this->app->singleton(RefundParks::class, static fn ($app) => new RefundParks($app->make(DeliveryQueries::class), $app->make(Parking::class)));
        $this->app->singleton(BlockedReviews::class, static fn ($app) => new BlockedReviews(
            $app->make(ReviewQueue::class),
            $app->make(CreditNotes::class),
            $app->make(CreditNoteIssuer::class),
            $app->make(SettlementBackfill::class),
            $app->make(ConnectionRepository::class),
            $app->make(DocumentQueries::class),
        ));
        $this->app->singleton(OriginalFetchJob::class, static fn ($app) => new OriginalFetchJob(
            $app->make(ConnectionRepository::class),
            $app->make(DocumentQueries::class),
            $app->make(DocumentRegistry::class),
            $app->make(DocumentRecorder::class),
            $app->make(OrderReferences::class),
            $app->make(Transport::class),
            $app->make(ReviewQueue::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
        ));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        // Off, the commands go too, so a staging copy cannot reach efaktura.sk by hand either.
        if (!self::enabled($this->app)) {
            return;
        }

        $this->commands([OrganizationsCommand::class, DoctorCommand::class, MappingsExportCommand::class, MappingsImportCommand::class, MappingsCheckCommand::class, InvoiceCommand::class,
            WebhooksInstallCommand::class, WebhooksRotateCommand::class, PollCommand::class, HoldCommand::class, RecordCommand::class, DeadlinesCommand::class, SettleRefundsCommand::class]);

        if (class_exists(Schedules::class) && KernelSupport::of($this->app)->supported()) {
            Schedules::everyMinute($this->app, 'efaktura:poll');

            // Hourly: the hold deadlines are days, the Peppol status alert is `peppol.status_alert_hours`.
            if (method_exists(Schedules::class, 'every')) {
                Schedules::every($this->app, 'efaktura:deadlines', 60);
            }
        }

        $this->registerMcpTools();
    }

    /**
     * Offers the package to AI agents when eMCP (evolution-cms/emcp) is installed, on aFina's shared admin and MCP
     * layer. A soft dependency: the tool classes extend Laravel MCP's Tool, which exists only alongside eMCP, so
     * without it, with `mcp.enabled` off or on a kernel without that layer, nothing under Mcp is loaded.
     */
    private function registerMcpTools(): void
    {
        $registry = 'EvolutionCMS\\eMCP\\Services\\ToolRegistry';

        if (!(bool) $this->app['config']->get('cms.settings.' . self::NAME . '.mcp.enabled', true)
            || !interface_exists('EvolutionCMS\\eMCP\\Contracts\\ToolProvider') || !class_exists($registry)
            || !class_exists('Elcreator\\aFina\\Mcp\\CompatWriteGate') || !class_exists(\Elcreator\aFina\Admin\Access::class)
            || !KernelSupport::of($this->app)->supported()) {
            return;
        }

        \Elcreator\aFina\Mcp\Compat::ensure();
        $this->app->make($registry)->register(new Mcp\ToolProvider());
    }

    /** The shop's name for the OAuth client name; empty when the CMS cannot tell. */
    public static function siteName(): string
    {
        try {
            return function_exists('evo') ? trim((string) evo()->getConfig('site_name', '')) : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /** Runs $callback on the kernel singleton now if it exists, else as soon as it is first built. */
    private function whenResolved(string $abstract, callable $callback): void
    {
        if ($this->app->resolved($abstract)) {
            $callback($this->app->make($abstract), $this->app);
        } else {
            $this->app->afterResolving($abstract, $callback);
        }
    }

    /**
     * The consumers of every connection that is not disabled (Consumers): a connection that is not usable yet keeps
     * its events, which wait until it is. Safe on a fresh install, on an older aFina and on any kernel error: the
     * site keeps working without the integration and the reason goes to the log.
     */
    private function subscribe(SubscriptionRegistry $registry, Container $app): void
    {
        try {
            if (!self::usable($app)) {
                return;
            }

            $consumers = new Consumers($app->make(Settings::class), static fn (): InvoiceDelivery => $app->make(InvoiceDelivery::class));
            $consumers->register($registry, $app['config'], $app->make(EfakturaConnections::class)->all());
        } catch (\Throwable $e) {
            self::report($app, 'aFinaEfaktura: registration skipped: ' . get_class($e), $e);
        }
    }

    /**
     * Whether anything may be registered: the package is enabled, the kernel has the APIs it needs (an error in the
     * log otherwise) and the kernel tables exist.
     */
    public static function usable(Container $app): bool
    {
        if (!self::enabled($app)) {
            return false;
        }

        $kernel = KernelSupport::of($app);

        if (!$kernel->supported()) {
            self::report($app, $kernel->message());

            return false;
        }

        return ConnectionRepository::installed();
    }

    private static function report(Container $app, string $message, ?\Throwable $e = null): void
    {
        try {
            if ($app->bound('log')) {
                $app->make('log')->error($message, $e !== null ? ['exception' => $e] : []);
            } elseif ($e !== null && function_exists('report')) {
                report($e);
            }
        } catch (\Throwable) {
            // Reporting must not take the site down either.
        }
    }

    /**
     * Site overrides win key by key at every depth (overriding `http.timeout` keeps `http.reserve`); lists and
     * scalars from the site replace the default whole.
     */
    private function mergePackageConfig(): void
    {
        $config = $this->app->make('config');
        $key = 'cms.settings.' . self::NAME;
        $site = $config->get($key, []);

        $config->set($key, self::mergeConfig(require dirname(__DIR__) . '/config/aFinaEfaktura.php', is_array($site) ? $site : []));
    }

    /**
     * @param array<array-key, mixed> $defaults
     * @param array<array-key, mixed> $site
     * @return array<array-key, mixed>
     */
    public static function mergeConfig(array $defaults, array $site): array
    {
        foreach ($site as $name => $value) {
            $default = $defaults[$name] ?? null;
            $defaults[$name] = is_array($value) && is_array($default) && $value !== [] && !array_is_list($value) && !array_is_list($default)
                ? self::mergeConfig($default, $value)
                : $value;
        }

        return $defaults;
    }
}
