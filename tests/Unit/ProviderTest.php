<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Support\KernelSupport;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

beforeEach(function () {
    $this->app = new Container();
    Container::setInstance($this->app);
    $this->app->instance('config', new Repository());
});

it('merges the §21 defaults under cms.settings.aFinaEfaktura in register()', function () {
    (new aFinaEfakturaServiceProvider($this->app))->register();

    expect($this->app['config']->get('cms.settings.aFinaEfaktura'))->toBe(require efakturaPath('config/aFinaEfaktura.php'));
});

it('keeps nested defaults next to a nested site override and replaces lists whole', function () {
    $this->app['config']->set('cms.settings.aFinaEfaktura', [
        'enabled' => false,
        'http' => ['timeout' => 5],
        'tax' => ['allowed_rates' => ['23']],
        'orders' => ['cancelled_statuses' => [5, 6]],
    ]);

    (new aFinaEfakturaServiceProvider($this->app))->register();
    $config = $this->app['config'];

    expect($config->get('cms.settings.aFinaEfaktura.enabled'))->toBeFalse()
        ->and($config->get('cms.settings.aFinaEfaktura.http'))->toBe([
            'timeout' => 5, 'connect_timeout' => 10, 'reserve' => 3, 'base_url' => null,
            'allow_custom_base_url' => false, 'app_name' => 'aFinaEfaktura', 'max_pages' => 100,
        ])
        ->and($config->get('cms.settings.aFinaEfaktura.tax.allowed_rates'))->toBe(['23'])
        ->and($config->get('cms.settings.aFinaEfaktura.orders.cancelled_statuses'))->toBe([5, 6]);
});

it('registers its translations and migrations on boot', function () {
    $paths = [];
    $this->app->instance('translator', new Translator(new FileLoader(new Filesystem(), efakturaPath('lang')), 'en'));
    $this->app->bind('migrator', function () use (&$paths) {
        return new class ($paths) {
            public function __construct(private array &$paths)
            {
            }

            public function path(string $path): void
            {
                $this->paths[] = str_replace('\\', '/', $path);
            }
        };
    });

    $provider = new aFinaEfakturaServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    $this->app->make('migrator');

    expect($this->app['translator']->get('aFinaEfaktura::global.module_name'))->toBe('aFinaEfaktura')
        ->and($paths)->toBe([str_replace('\\', '/', efakturaPath('database/migrations'))]);
});

it('hooks into an already resolved subscription registry as well as a later one', function () {
    $app = efakturaBoot();
    $logger = efakturaLogger();
    $app->instance('log', $logger);
    $app->singleton(SubscriptionRegistry::class);
    $early = $app->make(SubscriptionRegistry::class);

    (new aFinaEfakturaServiceProvider($app))->register();

    expect($app->make(SubscriptionRegistry::class))->toBe($early)
        ->and($logger->records)->toBe([])
        ->and(aFinaEfakturaServiceProvider::usable($app))->toBeTrue();
});

it('registers nothing and logs nothing before the kernel tables exist', function () {
    $app = efakturaBoot(migrate: false);
    $logger = efakturaLogger();
    $app->instance('log', $logger);
    $app->singleton(SubscriptionRegistry::class);

    (new aFinaEfakturaServiceProvider($app))->register();
    $app->make(SubscriptionRegistry::class);

    expect($logger->records)->toBe([])
        ->and(aFinaEfakturaServiceProvider::usable($app))->toBeFalse();
});

it('refuses loudly and registers nothing on an aFina without legal documents', function () {
    $app = efakturaBoot();
    $logger = efakturaLogger();
    $app->instance('log', $logger);
    $app->instance(KernelSupport::class, new KernelSupport([
        ['Elcreator\\aFina\\Connections\\ConnectionRepository', 'installed'],
        ['Elcreator\\aFina\\Documents\\NoSuchRegistry', 'record'],
        ['Elcreator\\aFina\\Connections\\ValidatingConnectionSource', 'noSuchMethod'],
    ]));
    $app->singleton(SubscriptionRegistry::class);

    (new aFinaEfakturaServiceProvider($app))->register();
    $app->make(SubscriptionRegistry::class);

    expect($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['level'])->toBe('error')
        ->and($logger->records[0]['message'])->toContain('aFinaEfaktura needs ' . KernelSupport::MINIMUM)
        ->and($logger->records[0]['message'])->toContain('Elcreator\\aFina\\Documents\\NoSuchRegistry, Elcreator\\aFina\\Connections\\ValidatingConnectionSource::noSuchMethod()')
        ->and(aFinaEfakturaServiceProvider::usable($app))->toBeFalse();
});

it('finds every kernel API it needs in the aFina under test', function () {
    expect((new KernelSupport())->missing())->toBe([])
        ->and((new KernelSupport())->supported())->toBeTrue();
});

it('needs the review action fields and the legal duties of aFina 0.1.81, so an older aFina registers nothing rather than hiding the reviews', function () {
    expect(KernelSupport::REQUIRED)->toContain(['Elcreator\\aFina\\Review\\ResolvesWithActionInputs', 'resolveWithInputs'])
        ->and(KernelSupport::REQUIRED)->toContain(['Elcreator\\aFina\\Documents\\Issuers\\IssuerAnswer', 'required'])
        ->and(KernelSupport::MINIMUM)->toStartWith('aFina 0.1.81 ')
        ->and(json_decode((string) file_get_contents(efakturaPath('composer.json')), true)['require']['elcreator/afina'])->toBe('^0.1.84 || dev-main');
});

it('logs a kernel failure during registration instead of taking the site down', function () {
    $app = new Container();
    Container::setInstance($app);
    \Illuminate\Support\Facades\Facade::clearResolvedInstances();
    \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
    $app->instance('config', new Repository());
    $logger = efakturaLogger();
    $app->instance('log', $logger);
    $app->singleton(SubscriptionRegistry::class);

    (new aFinaEfakturaServiceProvider($app))->register();
    $app->make(SubscriptionRegistry::class);

    expect($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['level'])->toBe('error')
        ->and($logger->records[0]['message'])->toStartWith('aFinaEfaktura: registration skipped');
});

it('does not touch the kernel when the package is disabled', function () {
    $app = new Container();
    Container::setInstance($app);
    \Illuminate\Support\Facades\Facade::clearResolvedInstances();
    \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
    $app->instance('config', new Repository(['cms' => ['settings' => ['aFinaEfaktura' => ['enabled' => false]]]]));
    $logger = efakturaLogger();
    $app->instance('log', $logger);
    $app->instance(KernelSupport::class, new KernelSupport([['Elcreator\\aFina\\NoSuchClass', null]]));
    $app->singleton(SubscriptionRegistry::class);

    (new aFinaEfakturaServiceProvider($app))->register();
    $app->make(SubscriptionRegistry::class);

    expect($logger->records)->toBe([]);
});

it('boots in a fresh process without a database, Finance, eMCP or an order source', function () {
    $process = proc_open([PHP_BINARY, efakturaPath('tests/Support/boot-bare.php')], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $code = proc_close($process);
    $result = json_decode($out, true);

    expect($code)->toBe(0, $err)
        ->and($result)->toMatchArray(['enabled' => true, 'optional' => []])
        // No database at all: the hook caught the failure and logged it.
        ->and($result['logged'])->toHaveCount(1)
        ->and($result['logged'][0])->toStartWith('error aFinaEfaktura: registration skipped');
});

it('lints every PHP file of the package on this PHP version', function () {
    $failed = [];

    foreach (efakturaFiles(['php']) as $file) {
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg(efakturaPath($file)) . ' 2>&1', $output, $code);

        if ($code !== 0) {
            $failed[] = $file;
        }
    }

    expect($failed)->toBe([]);
});

it('adds the efaktura.sk connection kind to the kernel sources, built before or after it registers', function () {
    $app = efakturaBoot();
    $app->singleton(ConnectionSources::class);
    $early = $app->make(ConnectionSources::class);

    (new aFinaEfakturaServiceProvider($app))->register();

    expect($early->schema('efaktura'))->not->toBeNull();

    $late = efakturaBoot();
    $late->singleton(ConnectionSources::class);
    (new aFinaEfakturaServiceProvider($late))->register();

    expect($late->make(ConnectionSources::class)->schema('efaktura')?->provider)->toBe('efaktura')
        ->and($late->make(EfakturaClients::class))->toBeInstanceOf(EfakturaClients::class);
});

it('adds no connection kind on an aFina without OAuth connect', function () {
    $app = efakturaBoot();
    $app->instance(KernelSupport::class, new KernelSupport([['Elcreator\\aFina\\Connections\\OAuth\\NoSuchSource', 'oauthProfile']]));
    $app->singleton(ConnectionSources::class);

    (new aFinaEfakturaServiceProvider($app))->register();

    expect($app->make(ConnectionSources::class)->schema('efaktura'))->toBeNull();
});

it('builds the routing, buyer, line and mapping services on first use and lists the mapping commands', function () {
    $app = efakturaBoot();
    (new aFinaEfakturaServiceProvider($app))->register();
    $source = (string) file_get_contents(efakturaPath('src/aFinaEfakturaServiceProvider.php'));

    foreach ([\Elcreator\aFinaEfaktura\Routing\Router::class, \Elcreator\aFinaEfaktura\Buyers\BuyerPayload::class, \Elcreator\aFinaEfaktura\Items\LineItems::class,
        \Elcreator\aFinaEfaktura\Mappings\EfakturaMappings::class, \Elcreator\aFinaEfaktura\Mappings\EfakturaMappingValidator::class,
        \Elcreator\aFinaEfaktura\Mappings\MappingTransfer::class, \Elcreator\aFinaEfaktura\Tax\TaxResolver::class, \Elcreator\aFinaEfaktura\Invoice\InvoiceBuilder::class,
        \Elcreator\aFinaEfaktura\Peppol\Eligibility::class, \Elcreator\aFinaEfaktura\Peppol\RecipientLookup::class] as $class) {
        expect($app->make($class))->toBeInstanceOf($class)->toBe($app->make($class));
    }

    foreach (['MappingsExportCommand', 'MappingsImportCommand', 'MappingsCheckCommand'] as $command) {
        expect($source)->toContain($command . '::class');
    }
});

it('registers nothing in the kernel registries when enabled is false, and everything when it is true', function (bool $enabled) {
    $app = efakturaBoot();
    $app['config']->set('cms.settings.aFinaEfaktura.enabled', $enabled);
    $app->singleton(ConnectionSources::class);
    $app->singleton(\Elcreator\aFina\Events\SubscriptionRegistry::class);
    $app->singleton(\Elcreator\aFina\Jobs\JobHandlerRegistry::class);
    $app->singleton(\Elcreator\aFina\Webhooks\WebhookRegistry::class);
    $app->singleton(\Elcreator\aFina\Review\ReviewSources::class);
    (new aFinaEfakturaServiceProvider($app))->register();

    $jobs = $app->make(\Elcreator\aFina\Jobs\JobHandlerRegistry::class);
    $app->instance(\Elcreator\aFina\Jobs\TaskQueue::class, new \Elcreator\aFina\Jobs\DatabaseTaskQueue($jobs));
    $reviews = $app->make(\Elcreator\aFina\Review\ReviewSources::class);
    $present = [
        'source' => $app->make(ConnectionSources::class)->schema('efaktura') !== null,
        'jobs' => $jobs->has(\Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB) || $jobs->has(\Elcreator\aFinaEfaktura\Inbound\PollJob::TYPE),
        'webhook' => $app->make(\Elcreator\aFina\Webhooks\WebhookRegistry::class)->verifier('efaktura') !== null,
        'reviews' => count($reviews->all()) > 0,
    ];

    expect($present)->toBe(array_fill_keys(array_keys($present), $enabled));
})->with([[false], [true]]);

it('reads the package switch from AFINAEFAKTURA_ENABLED', function () {
    $source = (string) file_get_contents(efakturaPath('config/aFinaEfaktura.php'));

    expect($source)->toContain("'enabled' => (bool) env('AFINAEFAKTURA_ENABLED', true)");
});

it('registers its console commands only while the package is enabled', function (bool $enabled) {
    $app = efakturaBoot();
    $app['config']->set('cms.settings.aFinaEfaktura.enabled', $enabled);
    $provider = new class ($app) extends aFinaEfakturaServiceProvider {
        public array $registered = [];

        public function commands($commands)
        {
            $this->registered = is_array($commands) ? $commands : func_get_args();
        }
    };

    $provider->boot();

    expect($provider->registered !== [])->toBe($enabled);
})->with([[false], [true]]);

it('binds every optional class a console command asks for: Laravel 13 passes null for one it does not know', function () {
    (new aFinaEfakturaServiceProvider($this->app))->register();
    $missing = [];

    foreach (glob(dirname(__DIR__, 2) . '/src/Console/*Command.php') as $file) {
        $class = 'Elcreator\\aFinaEfaktura\\Console\\' . basename($file, '.php');

        foreach ((new ReflectionMethod($class, 'handle'))->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($parameter->isOptional() && $type instanceof ReflectionNamedType && !$type->isBuiltin() && !$this->app->bound($type->getName())) {
                $missing[] = $class . ' $' . $parameter->getName();
            }
        }
    }

    expect($missing)->toBe([]);
});
