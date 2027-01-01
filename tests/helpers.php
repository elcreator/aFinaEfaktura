<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFinaEfaktura\Http\ClientConfig;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Elcreator\aFinaEfaktura\Http\TokenProvider;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Sleeper;
use Elcreator\aFinaEfaktura\Testing\FakeEfaktura;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;

/** Shared setup for the suite. Helpers are prefixed `efaktura`. */

function efakturaPath(string $relative = ''): string
{
    return dirname(__DIR__) . ($relative === '' ? '' : '/' . ltrim($relative, '/'));
}

/** @return list<string> sorted migration files of aFina (kernel) or this package */
function efakturaMigrations(string $package = 'aFinaEfaktura'): array
{
    $dir = $package === 'aFina' ? EFAKTURA_AFINA_PATH . '/database/migrations' : efakturaPath('database/migrations');
    $files = glob($dir . '/*.php') ?: [];
    sort($files);

    return $files;
}

/** A fresh container with in-memory SQLite; `$migrate` runs the kernel's and the package's real migrations. */
function efakturaBoot(bool $migrate = true): Container
{
    $container = new Container();
    Container::setInstance($container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $capsule->setEventDispatcher(new Dispatcher(new Container()));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    // As Laravel's DatabaseServiceProvider does on a site: after-commit callbacks inside a caller's transaction.
    $capsule->getConnection()->setTransactionManager(new \Illuminate\Database\DatabaseTransactionsManager());
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->schema());
    $container->instance('config', new Repository(['app' => ['fallback_locale' => 'en']]));

    EfakturaTestCore::$config = [];
    EfakturaTestCore::$manager = 0;
    EfakturaTestCore::$permissions = [];
    $container->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    $container->singleton(ConnectionRepository::class);
    Carbon::setTestNow();

    if ($migrate) {
        // Each require of a migration compiles a new anonymous class, so the suite reuses one instance per file.
        static $migrations = [];

        foreach ([...efakturaMigrations('aFina'), ...efakturaMigrations()] as $file) {
            ($migrations[$file] ??= require $file)->up();
        }

        // The migration stored the real time; the suites run on frozen ones of December 2026.
        efakturaCancellationStart('2026-12-01 00:00:00');
    }

    return $container;
}

/** Since when (UTC) the package cancels invoices itself; null: nothing stored. */
function efakturaCancellationStart(?string $at): void
{
    $table = \Illuminate\Support\Facades\DB::table(\Elcreator\aFinaEfaktura\Refunds\CancellationStart::TABLE);
    $at === null ? $table->delete() : $table->update(['started_at' => $at]);
}

/** The package defaults, as merged under `cms.settings.aFinaEfaktura`. */
function efakturaPackage(array $override = []): array
{
    return \Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider::mergeConfig(require efakturaPath('config/aFinaEfaktura.php'), $override);
}

/** @return list<string> package files with one of the extensions, relative, outside vendor/tmp/.git */
function efakturaFiles(array $extensions): array
{
    $root = str_replace('\\', '/', efakturaPath());
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);

        if (in_array($file->getExtension(), $extensions, true) && !preg_match('~^(vendor|tmp|\.git|\.phpunit\.cache)/~', $relative)) {
            $files[] = $relative;
        }
    }

    sort($files);

    return $files;
}

function efakturaRemoveTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }

    @rmdir($path);
}

/** A fresh empty directory under the suite's temp root. */
function efakturaTempDir(string $name): string
{
    $dir = EFAKTURA_TEST_ROOT . '/' . $name . '-' . bin2hex(random_bytes(4));
    @mkdir($dir, 0775, true);

    return $dir;
}

/** A PSR-3 logger that keeps its records for assertions. */
function efakturaLogger(): \Psr\Log\AbstractLogger
{
    return new class () extends \Psr\Log\AbstractLogger {
        /** @var list<array{level: string, message: string, context: array}> */
        public array $records = [];

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
        }
    };
}

/** Runs `$call` and returns what it threw (failing the test if it threw nothing). */
function efakturaCatch(callable $call): \Throwable
{
    try {
        $call();
    } catch (\Throwable $e) {
        return $e;
    }

    throw new \RuntimeException('Expected an exception, none was thrown.');
}

// ---- Source guard (spec §3.3) --------------------------------------------------------------------------------

/** Kernel permission names that may appear in src/; any other `afina_*` name is a kernel table. */
const EFAKTURA_ALLOWED_AFINA_NAMES = ['afina_view', 'afina_manage', 'afina_documents_view'];

/**
 * Every guard violation in the PHP files under `$dir`, as "file: rule: match".
 *
 * @return list<string>
 */
function efakturaGuardViolations(string $dir): array
{
    $found = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $name = substr(str_replace('\\', '/', $file->getPathname()), strlen(str_replace('\\', '/', $dir)) + 1);

        foreach (efakturaGuardSource((string) file_get_contents($file->getPathname())) as $violation) {
            $found[] = $name . ': ' . $violation;
        }
    }

    return $found;
}

/** @return list<string> "rule: match" for one PHP source */
function efakturaGuardSource(string $source): array
{
    $found = [];

    if (preg_match_all('/seiger|scommerce/i', $source, $m)) {
        foreach ($m[0] as $match) {
            $found[] = 'shop package: ' . $match;
        }
    }

    if (preg_match_all('/(?<![A-Za-z0-9_])(sOrder|sCart|sCheckout)(?![A-Za-z0-9_])/', $source, $m)) {
        foreach ($m[0] as $match) {
            $found[] = 'shop class: ' . $match;
        }
    }

    // Shop tables count only inside string literals, where a query would name them.
    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
            && preg_match_all('/(?<![\w.])s_[a-z_]+/', $token[1], $m)) {
            foreach ($m[0] as $match) {
                $found[] = 'shop table: ' . $match;
            }
        }
    }

    // A table name stands alone; codes such as AFINA_TOO_OLD or error_afina_x do not count.
    if (preg_match_all('/(?<![\w.])afina_[a-z0-9_]+/', $source, $m)) {
        foreach (array_diff($m[0], EFAKTURA_ALLOWED_AFINA_NAMES) as $match) {
            $found[] = 'kernel table: ' . $match;
        }
    }

    return $found;
}

/**
 * Shop packages in the package lists of a composer.json.
 *
 * @return list<string>
 */
function efakturaComposerViolations(array $composer): array
{
    $found = [];

    foreach (['require', 'require-dev', 'suggest'] as $section) {
        foreach (array_keys((array) ($composer[$section] ?? [])) as $package) {
            if (preg_match('~^seiger/|scommerce~i', (string) $package) === 1) {
                $found[] = $section . ': ' . $package;
            }
        }
    }

    return $found;
}

// ---- Fake efaktura.sk and the client -------------------------------------------------------------------------

/** A client factory whose api.efaktura.sk is served by `$fake`; any other request fails the test. */
function efakturaHttp(FakeEfaktura $fake): Factory
{
    $http = new Factory();
    $fake->install($http);
    $http->preventStrayRequests();

    return $http;
}

/** Client config of the seeded sandbox key and demo organisation; arguments override. */
function efakturaClientConfig(array $connection = [], array $package = [], string $environment = 'test', ?array $secrets = null, ?int $maxBytes = null): ClientConfig
{
    return ClientConfig::fromArray(efakturaPackage($package), $connection + ['organization_id' => FakeEfaktura::ORG], $environment, $secrets ?? ['api_key' => FakeEfaktura::KEY_TEST], $maxBytes);
}

/** A sleeper that records what it was asked and advances the fake's clock instead of sleeping. */
function efakturaSleeper(?FakeEfaktura $fake = null): Sleeper
{
    return new class ($fake) implements Sleeper {
        /** @var list<int> */
        public array $slept = [];

        public function __construct(private readonly ?FakeEfaktura $fake)
        {
        }

        public function sleep(int $seconds): void
        {
            $this->slept[] = $seconds;
            $this->fake?->advance($seconds);
        }
    };
}

/**
 * An EfakturaClient on the fake's clock with a recording sleeper and logger.
 *
 * @return array{client: EfakturaClient, sleeper: object, logger: \Psr\Log\AbstractLogger}
 */
function efakturaClient(FakeEfaktura $fake, ?Factory $http = null, ?ClientConfig $config = null, ?TokenProvider $tokens = null): array
{
    $http ??= efakturaHttp($fake);
    $config ??= efakturaClientConfig();
    $sleeper = efakturaSleeper($fake);
    $logger = efakturaLogger();
    $client = new EfakturaClient($config, $http, $tokens, $logger, new Clock(fn () => $fake->now()), $sleeper);

    return ['client' => $client, 'sleeper' => $sleeper, 'logger' => $logger];
}

/** Headers of a well-formed request to the fake engine with the seeded sandbox key. */
function efakturaFakeHeaders(string $org = FakeEfaktura::ORG, string $key = FakeEfaktura::KEY_TEST): array
{
    return ['User-Agent' => 'aFinaEfaktura/0.1.0', 'X-API-Key' => $key, 'X-Organization-Id' => $org, 'Content-Type' => 'application/json'];
}

/** One request to the engine; JSON bodies are encoded. */
function efakturaFake(FakeEfaktura $fake, string $method, string $path, array|string|null $body = null, array $headers = []): \Elcreator\aFinaEfaktura\Testing\FakeResponse
{
    $headers = array_replace(efakturaFakeHeaders(), $headers);

    return $fake->handle($method, 'https://api.efaktura.sk/v1/agent/' . ltrim($path, '/'), array_filter($headers, static fn ($v) => $v !== null),
        is_array($body) ? (string) json_encode($body) : (string) $body);
}

/** A minimal valid invoice body with invented, sandbox-flagged buyer details. */
function efakturaInvoiceBody(array $override = []): array
{
    return array_replace(\Elcreator\aFinaEfaktura\Testing\FakeApi::sampleInvoice(), $override);
}

// ---- Connections and OAuth (EF02) ----------------------------------------------------------------------------

/** The callback URL the kernel registers and sends the browser back to (nothing listens on it). */
const EFAKTURA_TEST_CALLBACK = 'https://shop.example.test/afina-oauth/callback';

/** The manager user who presses Connect. */
const EFAKTURA_TEST_MANAGER = 7;

/** The DIČ of the seeded organisations. */
const EFAKTURA_DIC = '2099000100';
const EFAKTURA_DIC_LIVE = '2099000400';

/** A second live company of the same efaktura.sk user (invented). */
const EFAKTURA_ORG_OTHER = '7d0f3c1e-0000-4000-8000-000000000009';

/** Freezes the fake's clock and the kernel's (Carbon) at the same instant. */
function efakturaFreeze(FakeEfaktura $fake, string $at): void
{
    $fake->freeze($at);
    Carbon::setTestNow(Carbon::instance($fake->now()));
}

/** Moves both clocks on. */
function efakturaTravel(FakeEfaktura $fake, int $seconds): void
{
    $fake->advance($seconds);
    Carbon::setTestNow(Carbon::instance($fake->now()));
}

/**
 * The package's connection services on the current container (efakturaBoot() first), with `$fake` as efaktura.sk
 * and its clock as the package's, plus the kernel's OAuth connect over the same HTTP factory: repository, sources
 * with the efaktura.sk kind, ConnectionManager, OAuthConnect, clients, quota, flags, snapshots, finder and logger.
 *
 * @return array{repo: ConnectionRepository, sources: \Elcreator\aFina\Connections\ConnectionSources, manager: \Elcreator\aFina\Connections\ConnectionManager, connect: \Elcreator\aFina\Connections\OAuth\OAuthConnect, clients: \Elcreator\aFinaEfaktura\Http\EfakturaClients, quota: \Elcreator\aFinaEfaktura\Quota\QuotaBudget, flags: \Elcreator\aFinaEfaktura\Quota\ConnectionFlags, snapshots: \Elcreator\aFinaEfaktura\Account\OrganizationSnapshots, connections: \Elcreator\aFinaEfaktura\Connections\EfakturaConnections, reviews: \Elcreator\aFinaEfaktura\Review\ReviewQueue, logger: \Psr\Log\AbstractLogger, http: Factory, settings: \Elcreator\aFinaEfaktura\Support\Settings}
 */
function efakturaServices(FakeEfaktura $fake, array $package = [], ?Factory $http = null, string $siteName = 'Demo Shop'): array
{
    $app = Container::getInstance();
    $http ??= efakturaHttp($fake);
    $settings = new \Elcreator\aFinaEfaktura\Support\Settings(efakturaPackage($package));
    $repo = $app->make(ConnectionRepository::class);
    $flags = new \Elcreator\aFinaEfaktura\Quota\ConnectionFlags(new Clock(fn () => $fake->now()));
    $quota = new \Elcreator\aFinaEfaktura\Quota\QuotaBudget($settings, $flags);
    $snapshots = new \Elcreator\aFinaEfaktura\Account\OrganizationSnapshots($repo, $flags);
    $reviews = new \Elcreator\aFinaEfaktura\Review\ReviewQueue();
    $logger = efakturaLogger();
    $clients = new \Elcreator\aFinaEfaktura\Http\EfakturaClients($repo, $http, $settings, $quota, $snapshots, $logger, efakturaSleeper($fake), $reviews);
    $sources = new \Elcreator\aFina\Connections\ConnectionSources();
    $sources->add(new \Elcreator\aFinaEfaktura\Connections\EfakturaConnectionSource(static fn () => $clients, static fn () => $siteName));
    $manager = new \Elcreator\aFina\Connections\ConnectionManager($repo, $sources);
    $connections = new \Elcreator\aFinaEfaktura\Connections\EfakturaConnections($repo);
    $oauthClient = new \Elcreator\aFina\Connections\OAuth\Hybrid\HybridOAuthClient($http);
    $states = new \Elcreator\aFina\Connections\OAuth\OAuthStates($app->make(Crypt::class));
    $connect = new \Elcreator\aFina\Connections\OAuth\OAuthConnect($repo, $manager, $states, $oauthClient, $logger);

    $app->instance(\Elcreator\aFina\Connections\ConnectionSources::class, $sources);
    $app->instance(\Elcreator\aFina\Connections\ConnectionManager::class, $manager);
    $app->instance(\Elcreator\aFina\Connections\OAuth\OAuthClient::class, $oauthClient);
    $app->instance(\Elcreator\aFina\Connections\OAuth\OAuthStates::class, $states);
    $app->instance(\Elcreator\aFina\Connections\OAuth\OAuthConnect::class, $connect);
    $app->instance(\Elcreator\aFinaEfaktura\Http\EfakturaClients::class, $clients);
    $app->instance(\Elcreator\aFinaEfaktura\Connections\EfakturaConnections::class, $connections);

    return compact('repo', 'sources', 'manager', 'connect', 'clients', 'quota', 'flags', 'snapshots', 'connections', 'reviews', 'logger', 'http', 'settings');
}

/**
 * An API key connection created through the kernel's ConnectionManager (checked once on create when it has a key):
 * the sandbox key and demo organisation by default.
 */
function efakturaKeyConnection(array $services, array $config = [], ?array $credentials = null, string $environment = 'test', ?string $account = null): \Elcreator\aFina\Connections\Connection
{
    $live = $environment === 'live';
    $config += [
        'label' => 'Demo shop',
        'auth_mode' => 'api_key',
        'organization_id' => $live ? FakeEfaktura::ORG_LIVE : FakeEfaktura::ORG,
        'seller_dic' => $live ? EFAKTURA_DIC_LIVE : EFAKTURA_DIC,
        'vat_payer' => 'yes',
    ];
    $credentials ??= ['api_key' => $live ? FakeEfaktura::KEY_LIVE : FakeEfaktura::KEY_TEST];

    return $services['manager']->create('efaktura', '', $environment, $account ?? (string) ($config['organization_id'] ?? ''), $config, $credentials)->connection;
}

/** An OAuth connection as saved before Connect (live, no organisation, pending_auth). */
function efakturaOAuthConnection(array $services, array $config = [], string $account = 'live-shop'): \Elcreator\aFina\Connections\Connection
{
    $config += ['label' => 'Live shop', 'auth_mode' => 'oauth', 'seller_dic' => EFAKTURA_DIC_LIVE, 'vat_payer' => 'yes'];

    return $services['manager']->create('efaktura', '', 'live', $account, $config)->connection;
}

/**
 * Connect as the kernel runs it: start (DCR on the first one, PKCE), the user approves on efaktura.sk choosing
 * `$organizations`, the callback stores the grant and runs the check. Answers the kernel's outcome.
 *
 * @param list<string>|null $organizations
 */
function efakturaConnect(array $services, FakeEfaktura $fake, \Elcreator\aFina\Connections\Connection $connection, ?array $organizations = null): \Elcreator\aFina\Connections\OAuth\OAuthOutcome
{
    $started = $services['connect']->start($connection->id(), EFAKTURA_TEST_MANAGER, EFAKTURA_TEST_CALLBACK);

    if ($started->outcome !== \Elcreator\aFina\Connections\OAuth\OAuthConnect::REDIRECT) {
        return $started;
    }

    return $services['connect']->complete($fake->oauth()->approve((string) $started->url, $organizations), EFAKTURA_TEST_MANAGER, EFAKTURA_TEST_CALLBACK);
}

/** The connection as stored now. */
function efakturaFresh(array $services, \Elcreator\aFina\Connections\Connection|string $connection): \Elcreator\aFina\Connections\Connection
{
    return $services['repo']->get($connection instanceof \Elcreator\aFina\Connections\Connection ? $connection->id() : $connection);
}

/** Runs a console command with its services and answers [exit code, output]. */
function efakturaRun(\Illuminate\Console\Command $command, array $input, object ...$services): array
{
    $output = new \Symfony\Component\Console\Output\BufferedOutput();
    $args = new \Symfony\Component\Console\Input\ArrayInput($input, $command->getDefinition());
    $command->setInput($args);
    $command->setOutput(new \Illuminate\Console\OutputStyle($args, $output));

    return [$command->handle(...$services), trim($output->fetch())];
}

/** The fake's journal of Agent API calls only (no OAuth endpoints). */
function efakturaAgentCalls(FakeEfaktura $fake): array
{
    return array_values(array_filter($fake->calls(), static fn ($call) => str_starts_with($call->path, FakeEfaktura::PREFIX . '/')));
}

// ---- Orders, buyers and mappings (EF03) -----------------------------------------------------------------------

/** The order source of the suite. */
const EFAKTURA_TEST_SOURCE = 'demo-shop';

/** Invented Slovak company ids of a buyer (never a real company). */
const EFAKTURA_BUYER_ICO = '99000001';
const EFAKTURA_BUYER_DIC = '2099000001';
const EFAKTURA_BUYER_VAT = 'SK2099000001';

/** A buyer: an invented Slovak company by default. Keys: type, name, company, vatId, email, phone, companyId, taxId. */
function efakturaCustomer(array $o = []): \Elcreator\aFina\Commerce\OrderCustomer
{
    $o += ['company' => 'Example Buyer s.r.o.', 'companyId' => EFAKTURA_BUYER_ICO, 'taxId' => EFAKTURA_BUYER_DIC, 'vatId' => EFAKTURA_BUYER_VAT];
    $company = $o['company'] !== null || $o['companyId'] !== null || $o['vatId'] !== null;

    return new \Elcreator\aFina\Commerce\OrderCustomer(
        $o['type'] ?? ($company ? 'company' : 'person'),
        array_key_exists('name', $o) ? $o['name'] : 'Jana Example',
        $o['company'],
        $o['vatId'],
        null,
        array_key_exists('email', $o) ? $o['email'] : 'buyer@example.test',
        array_key_exists('phone', $o) ? $o['phone'] : '+421 900 000 001',
        $o['companyId'],
        $o['taxId'],
    );
}

/** A private person as the buyer, without company ids. */
function efakturaPerson(array $o = []): \Elcreator\aFina\Commerce\OrderCustomer
{
    return efakturaCustomer($o + ['company' => null, 'companyId' => null, 'taxId' => null, 'vatId' => null]);
}

/** A billing address in Bratislava; `country` null leaves only `countryText`. */
function efakturaAddress(array $o = []): \Elcreator\aFina\Commerce\PostalAddress
{
    return new \Elcreator\aFina\Commerce\PostalAddress(
        $o['name'] ?? null,
        $o['company'] ?? null,
        array_key_exists('line1', $o) ? $o['line1'] : 'Testová 1',
        $o['line2'] ?? null,
        array_key_exists('city', $o) ? $o['city'] : 'Bratislava',
        array_key_exists('postcode', $o) ? $o['postcode'] : '81101',
        $o['region'] ?? null,
        array_key_exists('country', $o) ? $o['country'] : 'SK',
        $o['countryText'] ?? null,
    );
}

/**
 * One order line: 1 × 100.00 EUR at 23 %, price without VAT. Keys: lineKey, sku, variantSku, name, quantity, taxRate,
 * taxCode, currency, ships, pricesIncludeTax (null allowed); money in minor units: unit (the price), net, gross, discount.
 */
function efakturaLine(array $o = []): \Elcreator\aFina\Commerce\OrderLine
{
    $currency = $o['currency'] ?? 'EUR';
    $money = static fn (?int $minor) => $minor === null ? null : new \Elcreator\aFina\Events\Money($minor, $currency);
    $unit = $money($o['unit'] ?? 10000);

    return new \Elcreator\aFina\Commerce\OrderLine(
        $o['lineKey'] ?? 'l1', 1, 0, $o['sku'] ?? 'FLT-100', $o['sku'] ?? 'FLT-100', $o['name'] ?? 'Water filter', $o['quantity'] ?? '1',
        $unit, $unit, $o['ships'] ?? true, true, array_key_exists('taxRate', $o) ? $o['taxRate'] : '23', $o['taxCode'] ?? null, null,
        array_key_exists('pricesIncludeTax', $o) ? $o['pricesIncludeTax'] : false, $money($o['discount'] ?? null), $o['variantSku'] ?? null,
        $money($o['net'] ?? null), $money($o['gross'] ?? null),
    );
}

/**
 * An order snapshot of the suite's source. Keys: source, localId, revision, status, paymentStatus, deleted, environment, currency, lang, domain, customer
 * (OrderCustomer|null), billing (PostalAddress|null), lines, paymentMethod, total (minor units), totals
 * (OrderTotals|null), deliveryRequired, reference, shipping (by default to the billing country), createdAt.
 */
function efakturaOrder(array $o = []): \Elcreator\aFina\Commerce\OrderSnapshot
{
    $currency = $o['currency'] ?? 'EUR';

    return new \Elcreator\aFina\Commerce\OrderSnapshot(
        $o['source'] ?? EFAKTURA_TEST_SOURCE,
        (string) ($o['localId'] ?? '1001'),
        null,
        $o['revision'] ?? 1,
        $o['environment'] ?? 'test',
        '42',
        null,
        [],
        $o['shipping'] ?? ['country' => (array_key_exists('billing', $o) ? $o['billing'] : null)?->country ?? 'SK'],
        $o['status'] ?? 1,
        $o['paymentStatus'] ?? 1,
        $o['createdAt'] ?? '2026-12-08T09:00:00Z',
        '2026-12-08T09:00:00Z',
        $currency,
        new \Elcreator\aFina\Events\Money($o['total'] ?? 12300, $currency),
        $o['lines'] ?? [efakturaLine()],
        $o['deleted'] ?? false,
        array_key_exists('reference', $o) ? $o['reference'] : 'DEMO-1001',
        $o['totals'] ?? null,
        array_key_exists('customer', $o) ? $o['customer'] : efakturaCustomer(),
        array_key_exists('billing', $o) ? $o['billing'] : efakturaAddress(),
        array_key_exists('deliveryRequired', $o) ? $o['deliveryRequired'] : true,
        null,
        null,
        $o['lang'] ?? null,
        $o['domain'] ?? null,
        $o['paymentMethod'] ?? null,
    );
}

/** Saves a mapping of `$connection` as the operator would (unchecked: the kernel stores values as typed). */
function efakturaMapping(\Elcreator\aFina\Connections\Connection $connection, string $domain, string $key, mixed $value, string $source = '', string $managedBy = 'local'): \Elcreator\aFina\Mappings\MappingValue
{
    $repo = new \Elcreator\aFina\Mappings\MappingRepository();
    $current = $repo->getExact(new \Elcreator\aFina\Mappings\MappingQuery($domain, $key, $connection->id(), $connection->environment(), $source));

    return $repo->put(new \Elcreator\aFina\Mappings\MappingChange($domain, $key, $value, $connection->id(), $connection->environment(), $source, $current?->revision, $managedBy));
}

/**
 * A connection row straight in the kernel's repository, without a check or efaktura.sk: for routing and mappings,
 * which never call efaktura.sk.
 */
function efakturaBareConnection(string $organization, string $environment = 'test', string $status = 'active', ?string $account = null, array $config = [], ?string $configKey = null): \Elcreator\aFina\Connections\Connection
{
    $repo = Container::getInstance()->make(ConnectionRepository::class);

    return $repo->upsert(new \Elcreator\aFina\Connections\ConnectionChange('efaktura', 'invoicing', $environment, $account ?? $organization, $status,
        $config + ['label' => 'Shop ' . $organization, 'auth_mode' => 'api_key', 'organization_id' => $organization, 'seller_dic' => EFAKTURA_DIC, 'vat_payer' => 'yes'],
        configKey: $configKey));
}

// ---- Issuing, sending and payments (EF05) ---------------------------------------------------------------------

/** An order port over an array of snapshots, keyed by local id. */
final class EfakturaTestOrders implements \Elcreator\aFina\Commerce\OrderProviderInterface
{
    /** @var array<string, \Elcreator\aFina\Commerce\OrderSnapshot> */
    public array $orders = [];

    public function put(\Elcreator\aFina\Commerce\OrderSnapshot $order): \Elcreator\aFina\Commerce\OrderSnapshot
    {
        return $this->orders[$order->localId] = $order;
    }

    public function get(string $localId): \Elcreator\aFina\Commerce\OrderSnapshot
    {
        return $this->orders[$localId] ?? throw new \Elcreator\aFina\Commerce\NotFoundException("Order {$localId} not found.");
    }
}

/**
 * Everything EF05 needs on the current container (efakturaBoot() first): the connection services, the kernel's
 * documents on temporary disks, its outbox, task queue and operations, an order port, and the package's exporter,
 * delivery and original job with the fake's clock. `financeHolder['finance']` replaces the order's Finance payments
 * (null: more than could be read).
 *
 * @return array<string, mixed>
 */
function efakturaExport(FakeEfaktura $fake, array $package = [], array $connectionConfig = [], string $environment = 'test',
    ?\Elcreator\aFina\Operations\OperationRunner $runner = null): array
{
    $app = Container::getInstance();
    $s = efakturaServices($fake, $package);
    $account = $environment === 'live' ? FakeEfaktura::ORG_LIVE : FakeEfaktura::ORG;
    $s['connection'] = $s['repo']->find('efaktura', $account, $environment) ?? efakturaKeyConnection($s, $connectionConfig, null, $environment);
    $s['client'] = $s['clients']->forConnection($s['connection']);

    $root = efakturaTempDir('disks');
    $app['config']->set('filesystems.disks', [
        'storage' => ['driver' => 'local', 'root' => $root . '/storage'],
        'public' => ['driver' => 'local', 'root' => $root . '/public', 'visibility' => 'public', 'url' => '/assets'],
    ]);
    $app->instance('filesystem', new \Illuminate\Filesystem\FilesystemManager($app));
    $documents = (require EFAKTURA_AFINA_PATH . '/config/aFina.php')['documents'];
    $s['subscriptions'] = new \Elcreator\aFina\Events\SubscriptionRegistry();
    $s['publisher'] = new \Elcreator\aFina\Outbox\OutboxPublisher($s['subscriptions'], 'local');
    $s['files'] = \Elcreator\aFina\Documents\DocumentFiles::fromSettings($documents);
    $s['queries'] = new \Elcreator\aFina\Documents\DocumentQueries();
    $s['registry'] = new \Elcreator\aFina\Documents\DocumentRegistry($s['publisher'], \Elcreator\aFina\Documents\DocumentRetention::fromSettings($documents), $s['queries']);
    $s['jobs'] = new \Elcreator\aFina\Jobs\JobHandlerRegistry();
    $s['queue'] = new \Elcreator\aFina\Jobs\DatabaseTaskQueue($s['jobs']);
    $s['orders'] = new EfakturaTestOrders();
    $s['clock'] = $s['quota']->clock();
    $s['references'] = new \Elcreator\aFina\References\ExternalReferenceRepository();
    $s['runner'] = $runner ?? new \Elcreator\aFina\Operations\DatabaseOperationRunner();
    $s['reviews'] = new \Elcreator\aFinaEfaktura\Review\ReviewQueue(null, new \Elcreator\aFina\Delivery\Parking());
    $s['intents'] = new \Elcreator\aFinaEfaktura\Payments\PaymentIntents();
    $s['createIntents'] = new \Elcreator\aFinaEfaktura\Invoice\CreateIntents();
    $s['holds'] = new \Elcreator\aFinaEfaktura\Documents\HoldDeadlines();
    $s['firstTries'] = new \Elcreator\aFinaEfaktura\Peppol\FirstTries();
    $s['orderRefs'] = new \Elcreator\aFinaEfaktura\Export\OrderReferences($s['references']);
    $s['transport'] = new \Elcreator\aFinaEfaktura\Peppol\EfakturaTransport($s['clients']);
    $s['window'] = new \Elcreator\aFinaEfaktura\Peppol\SendWindow($s['settings'], $s['clock']);
    $mappings = new \Elcreator\aFinaEfaktura\Mappings\EfakturaMappings(new \Elcreator\aFina\Mappings\MappingRepository(), $s['settings']);
    $tax = new \Elcreator\aFinaEfaktura\Tax\TaxResolver($mappings, $s['settings']);
    $s['buyers'] = new \Elcreator\aFinaEfaktura\Buyers\BuyerPayload($s['settings']);
    $s['eligibility'] = new \Elcreator\aFinaEfaktura\Peppol\Eligibility($s['settings'], $s['buyers'], $tax);
    $s['builder'] = new \Elcreator\aFinaEfaktura\Invoice\InvoiceBuilder($tax, $mappings, $s['buyers'], new \Elcreator\aFinaEfaktura\Items\LineItems($mappings, $s['settings']), $s['eligibility'], $s['settings']);
    $s['lookup'] = new \Elcreator\aFinaEfaktura\Peppol\RecipientLookup($s['clients'], $s['settings'], null, $s['clock']);
    $s['router'] = new \Elcreator\aFinaEfaktura\Routing\Router($s['connections'], $s['references'], $s['settings']);
    $s['sent'] = new \Elcreator\aFinaEfaktura\Inbound\SentDocuments(null, new \Elcreator\aFinaEfaktura\Inbound\EventSchedule(new \Elcreator\aFina\Checkpoints\CheckpointRepository(), $s['settings'], $s['clock']));
    $s['recorder'] = new \Elcreator\aFinaEfaktura\Documents\DocumentRecorder($s['registry'], $s['queries'], $s['files'], $s['queue'], $s['orderRefs'], $s['transport'], $s['holds'], $s['settings'], $s['clock'],
        $s['sent'], new \Elcreator\aFinaEfaktura\Inbound\InboundQueue($s['queue']), $s['reviews']);
    // efakturaInbound() registers the real handler; until then the inbound job the recorder queues does nothing.
    $s['jobs']->register(\Elcreator\aFinaEfaktura\Inbound\InboundJob::TYPE, new class () implements \Elcreator\aFina\Jobs\JobHandlerInterface {
        public function execute(\Elcreator\aFina\Jobs\JobRequest $request, \Elcreator\aFina\Jobs\JobRuntime $runtime): \Elcreator\aFina\Jobs\JobOutcome
        {
            return \Elcreator\aFina\Jobs\JobOutcome::succeeded(['skipped' => 'not_wired']);
        }
    });
    $s['issuer'] = new \Elcreator\aFinaEfaktura\Invoice\InvoiceIssuer($s['runner'], $s['createIntents'], $s['settings'], $s['clock'], $s['reviews']);
    $s['sender'] = new \Elcreator\aFinaEfaktura\Peppol\PeppolSender($s['runner'], $s['transport'], $s['window'], $s['recorder'], $s['quota'], $s['reviews'], $s['settings'], $s['clock'], $s['orderRefs']);
    $s['poster'] = new \Elcreator\aFinaEfaktura\Payments\PaymentPoster($s['runner'], $s['intents'], $s['references'], $s['settings'], $s['clock'], $s['orderRefs'],
        new \Elcreator\aFinaEfaktura\Payments\PaymentOrigins($s['intents'], static fn () => $app->make(\Elcreator\aFina\Finance\External\ExternalMoneyLedger::class,
            ['payments' => new \Elcreator\aFina\Finance\Internal\InternalPayments($app->make(\Elcreator\aFina\Finance\ProviderRegistry::class), $s['publisher'])])), $s['reviews']);
    $s['reader'] = new \Elcreator\aFinaEfaktura\Orders\OrderReader(static fn () => $s['orders'], $s['settings']);
    $holder = new \ArrayObject(['finance' => []]);
    $s['financeHolder'] = $holder;
    $s['cancellationStart'] = new \Elcreator\aFinaEfaktura\Refunds\CancellationStart($s['orderRefs'], $s['reader'], $s['issuer'], $s['clock'],
        $s['statusStarts'] = new \Elcreator\aFinaEfaktura\Refunds\CancelledStatusStarts(new \Elcreator\aFina\Checkpoints\CheckpointRepository(), $s['settings'], $s['clock']));
    // aFina's real choice of the issuing service; `issuerRules->rules` are the document_issuers.rules of the site.
    $s['issuerRules'] = new \ArrayObject(['rules' => []]);
    $s['issuerRegistry'] = new \Elcreator\aFina\Documents\Issuers\IssuerRegistry();
    $s['documentIssuer'] = new \Elcreator\aFinaEfaktura\Issuer\EfakturaIssuer($s['connections'], $s['router'], $s['eligibility'], $s['orderRefs'], $s['issuer'], $s['queries'], $s['settings'], $s['clock']);
    $s['issuerRegistry']->register($s['documentIssuer']);
    $rules = $s['issuerRules'];
    $s['issuers'] = new \Elcreator\aFina\Documents\Issuers\DocumentIssuers($s['issuerRegistry'], static fn () => $rules['rules'], $s['queries'],
        new \Elcreator\aFina\Delivery\DeliveryOperations(), new \Elcreator\aFina\Checkpoints\CheckpointRepository());
    $s['exporter'] = new \Elcreator\aFinaEfaktura\Export\InvoiceExporter($s['router'], $s['orderRefs'], $s['buyers'], $s['eligibility'], $s['lookup'], $s['firstTries'],
        $s['window'], $s['builder'], $s['issuer'], $s['recorder'], $s['holds'], $s['sender'], $s['poster'], $s['settings'], $s['clock'],
        static fn (\Elcreator\aFina\Commerce\OrderSnapshot $order): ?array => $holder['finance'], $s['cancellationStart'], $s['issuers'], $s['reviews']);
    $s['creditNotes'] = new \Elcreator\aFinaEfaktura\Refunds\CreditNotes();
    $s['credits'] = new \Elcreator\aFinaEfaktura\Refunds\CreditNoteIssuer($s['runner'], $s['creditNotes'], $s['orderRefs'], $s['issuer'], $s['recorder'], $s['sender'], $s['reader'],
        $s['reviews'], $s['settings'], $s['clock'], $s['window'], $s['exporter']);
    $s['voider'] = new \Elcreator\aFinaEfaktura\Refunds\InvoiceVoider($s['runner'], $s['orderRefs'], $s['reader'], $s['issuer'], $s['recorder'], $s['transport'], $s['intents'], $s['creditNotes'],
        $s['reviews'], $s['settings'], $s['clock'], static fn (\Elcreator\aFina\Commerce\OrderSnapshot $order): ?array => $holder['finance'], $s['cancellationStart']);
    $s['sentCredits'] = new \Elcreator\aFinaEfaktura\Refunds\SentInvoiceCredits($s['credits'], $s['creditNotes'], $s['orderRefs'], $s['voider'], $s['recorder'], $s['sender'], $s['transport'],
        $s['window'], $s['reader'], $s['settings'], $s['clock'], $s['reviews']);
    $s['delivery'] = new \Elcreator\aFinaEfaktura\Delivery\InvoiceDelivery($s['repo'], $s['clients'], $s['reader'], $s['exporter'],
        new \Elcreator\aFinaEfaktura\Http\OutcomeMapper(), $s['reviews'], $s['settings'], $s['credits'],
        new \Elcreator\aFinaEfaktura\Refunds\OrderCancellations($s['orderRefs'], $s['reviews'], $s['voider'], $s['sentCredits'], $s['settings'], $s['cancellationStart']));
    $s['originalJob'] = new \Elcreator\aFinaEfaktura\Documents\OriginalFetchJob($s['repo'], $s['queries'], $s['registry'], $s['recorder'], $s['orderRefs'],
        $s['transport'], $s['reviews'], $s['settings'], $s['clock']);
    $s['jobs']->register(\Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB, $s['originalJob']);

    return $s;
}

/**
 * A PaymentCaptured as aFina delivers it to `payments.v1` (the package's allowlist applied). Keys: source,
 * entityId, orderId, orderSource, amount (minor), currency, ledgerKind, provider, providerRef, factId, methodCode,
 * capturedAt, occurredAt, allocations (list of [source, id, amount|null]), environment, eventId.
 */
function efakturaCaptured(array $o = []): \Elcreator\aFina\Events\IntegrationEvent
{
    $amount = $o['amount'] ?? 12300;
    $allocations = array_map(static fn (array $a) => array_filter(['commerce_source' => $a[0], 'order_local_id' => $a[1], 'amount_minor' => $a[2] ?? null], static fn ($v) => $v !== null),
        $o['allocations'] ?? [[$o['orderSource'] ?? EFAKTURA_TEST_SOURCE, $o['orderId'] ?? '1001', $amount]]);
    $payload = array_filter([
        'amount_minor' => $amount,
        'currency' => $o['currency'] ?? 'EUR',
        'ledger_kind' => $o['ledgerKind'] ?? 'final',
        'provider' => $o['provider'] ?? 'card',
        'provider_ref' => array_key_exists('providerRef', $o) ? $o['providerRef'] : 'ch_' . substr(md5((string) ($o['factId'] ?? $o['eventId'] ?? $amount)), 0, 10),
        'fact_id' => array_key_exists('factId', $o) ? $o['factId'] : 'fact-' . substr(md5((string) ($o['eventId'] ?? $amount)), 0, 12),
        'method_code' => $o['methodCode'] ?? 'card',
        'captured_at' => $o['capturedAt'] ?? '2026-12-08T09:30:00.000Z',
        'environment' => $o['environment'] ?? 'test',
        'allocations' => $allocations,
    ], static fn ($v) => $v !== null);

    return new \Elcreator\aFina\Events\IntegrationEvent(
        $o['eventId'] ?? \Illuminate\Support\Str::uuid()->toString(),
        'PaymentCaptured',
        1,
        $o['source'] ?? 'afina',
        'payment',
        $o['entityId'] ?? '0192a4f0-7c1e-7d3a-9b1e-' . str_pad(substr(md5((string) ($o['factId'] ?? $amount)), 0, 12), 12, '0'),
        null,
        $o['occurredAt'] ?? '2026-12-08T09:30:00.000Z',
        '2026-12-08T09:30:00.000Z',
        \Illuminate\Support\Str::uuid()->toString(),
        null,
        $o['payload'] ?? $payload,
    );
}

/**
 * A PaymentRefunded as aFina delivers it to `refunds.v1` (the package's allowlist applied). Keys: amount (minor),
 * factId, orderId, allocations (list of [source, id, amount|null]), refundedAt, currency, lines, payload.
 */
function efakturaRefunded(array $o = []): \Elcreator\aFina\Events\IntegrationEvent
{
    $amount = $o['amount'] ?? 12300;
    $allocations = array_map(static fn (array $a) => array_filter(['commerce_source' => $a[0], 'order_local_id' => $a[1], 'amount_minor' => $a[2] ?? null], static fn ($v) => $v !== null),
        $o['allocations'] ?? [[EFAKTURA_TEST_SOURCE, $o['orderId'] ?? '1001', $amount]]);
    $payload = [
        'amount_minor' => $amount,
        'currency' => $o['currency'] ?? 'EUR',
        'ledger_kind' => 'final',
        'provider' => 'card',
        'provider_ref' => 're_' . substr(md5((string) ($o['factId'] ?? 'r1')), 0, 10),
        'fact_id' => $o['factId'] ?? 'refund-fact-1',
        'method_code' => 'card',
        'environment' => 'test',
        'allocations' => $allocations,
        'refund_of' => ['fact_id' => 'fact-capture-1', 'provider_ref' => 'ch_1'],
        'lines' => $o['lines'] ?? [],
        'refunded_at' => $o['refundedAt'] ?? '2026-12-08T09:45:00.000Z',
    ] + (isset($o['refundId']) ? ['refund_id' => $o['refundId']] : []);

    return new \Elcreator\aFina\Events\IntegrationEvent(\Illuminate\Support\Str::uuid()->toString(), 'PaymentRefunded', 1, 'afina', 'payment', '0192a4f0-7c1e-7d3a-9b1e-00000000beef', null,
        '2026-12-08T09:45:00.000Z', '2026-12-08T09:45:00.000Z', \Illuminate\Support\Str::uuid()->toString(), null, $o['payload'] ?? $payload);
}

/**
 * An aFina refund row (`afina_refunds`) of the Finance payment of the suite's order, the payment written first when it
 * is missing; returns the refund's uuid.
 */
function efakturaFinanceRefund(string $refundId, int $amount = 12300, string $status = 'confirmed', string $orderId = '1001', string $currency = 'EUR',
    string $paymentId = '0192a4f0-7c1e-7d3a-9b1e-00000000beef', string $environment = 'test'): string
{
    $payments = \Illuminate\Support\Facades\DB::table('afina_payments');
    $payment = $payments->where('uuid', $paymentId)->value('id') ?? $payments->insertGetId([
        'uuid' => $paymentId, 'connection_id' => '', 'provider' => 'card', 'environment' => $environment, 'commerce_source' => EFAKTURA_TEST_SOURCE,
        'order_local_type' => 'order', 'order_local_id' => $orderId, 'context' => '{}', 'amount_minor' => 12300, 'currency' => $currency, 'ledger_kind' => 'final',
        'status' => 'captured', 'captured_minor' => 12300, 'create_operation_key' => 'op-' . $paymentId,
    ]);
    \Illuminate\Support\Facades\DB::table('afina_refunds')->insert([
        'uuid' => $refundId, 'payment_id' => $payment, 'parent_fact_id' => 'fact-capture-1', 'amount_minor' => $amount, 'currency' => $currency, 'status' => $status,
        'reason' => '', 'created_at' => '2026-12-08 09:45:00', 'updated_at' => '2026-12-08 09:45:00',
    ]);

    return $refundId;
}

/** A Finance payment record of the suite's order. */
function efakturaFinancePayment(int $captured, string $id, string $provider = 'card', string $currency = 'EUR', string $orderId = '1001', int $refunded = 0,
    string $type = 'order'): \Elcreator\aFina\Finance\Payments\PaymentRecord
{
    return new \Elcreator\aFina\Finance\Payments\PaymentRecord($id, '', $provider, 'test', EFAKTURA_TEST_SOURCE, $type, $orderId, $captured, $currency,
        $refunded > 0 ? 'partially_refunded' : 'captured', $captured, $refunded, null);
}

/** A job runtime at attempt `$attempt`. */
function efakturaRuntime(int $attempt = 1): \Elcreator\aFina\Jobs\JobRuntime
{
    return new class ($attempt) implements \Elcreator\aFina\Jobs\JobRuntime {
        public function __construct(private readonly int $attempt)
        {
        }

        public function jobId(): \Elcreator\aFina\Jobs\JobId
        {
            return new \Elcreator\aFina\Jobs\JobId(1);
        }

        public function attempt(): int
        {
            return $this->attempt;
        }

        public function cancellationRequested(): bool
        {
            return false;
        }

        public function heartbeat(): bool
        {
            return true;
        }

        public function progress(string $message, ?int $percent = null): bool
        {
            return true;
        }
    };
}

/** Runs the queued `efaktura.original` job of the suite's connection once, as attempt `$attempt`; null when none is queued. */
function efakturaRunOriginalJob(array $s, int $attempt = 1): ?\Elcreator\aFina\Jobs\JobOutcome
{
    $row = \Illuminate\Support\Facades\DB::table('afina_jobs')->where('job_type', \Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB)->orderByDesc('created_at')->orderByDesc('id')->first();

    if ($row === null) {
        return null;
    }

    $request = new \Elcreator\aFina\Jobs\JobRequest(\Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB, 1, json_decode($row->payload, true),
        new \Elcreator\aFina\Jobs\ExecutionContext('afinaefaktura', $s['connection']->id(), $s['connection']->environment()), '', '',
        new \Elcreator\aFina\Jobs\RetryPolicy(\Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB_ATTEMPTS, \Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB_DELAY_SECONDS, \Elcreator\aFinaEfaktura\Documents\DocumentRecorder::JOB_MAX_DELAY_SECONDS));

    return $s['originalJob']->execute($request, efakturaRuntime($attempt));
}

/**
 * efakturaExport() plus EF06: the inbound facts, the jobs `efaktura.inbound` and `efaktura.poll`, the webhook
 * verifier and processor behind the kernel's intake (synchronous handoff), the webhook installer and a job worker.
 *
 * @return array<string, mixed>
 */
function efakturaInbound(FakeEfaktura $fake, array $package = [], array $connectionConfig = [], string $environment = 'test'): array
{
    $s = efakturaExport($fake, $package, $connectionConfig, $environment);
    $s['facts'] = new \Elcreator\aFinaEfaktura\Inbound\InboundFacts();
    $s['inboundQueue'] = new \Elcreator\aFinaEfaktura\Inbound\InboundQueue($s['queue']);
    $s['checks'] = new \ArrayObject();
    $checks = $s['checks'];
    $manager = $s['manager'];
    $s['inboundJob'] = new \Elcreator\aFinaEfaktura\Inbound\InboundJob($s['repo'], $s['queries'], $s['registry'], $s['files'], $s['recorder'], $s['orderRefs'], $s['transport'],
        $s['sent'], $s['facts'], $s['reviews'], $s['flags'], $s['settings'], $s['clock'], static function ($connection) use ($checks, $manager): void {
            $checks[] = $connection->id();
            $manager->test($connection->id());
        });
    $s['checkpoints'] = new \Elcreator\aFina\Checkpoints\CheckpointRepository();
    $s['webhooks'] = new \Elcreator\aFinaEfaktura\Inbound\Webhooks($s['repo'], $s['clients'], $s['clock']);
    $s['poller'] = new \Elcreator\aFinaEfaktura\Inbound\Poller($s['clients'], $s['checkpoints'], $s['queries'], $s['sent'], $s['facts'], $s['inboundQueue'], $s['reviews'], $s['settings'], $s['clock'],
        $s['webhooks']);
    $s['pollJob'] = new \Elcreator\aFinaEfaktura\Inbound\PollJob($s['repo'], $s['poller'], $s['settings']);
    $s['jobs']->register(\Elcreator\aFinaEfaktura\Inbound\InboundJob::TYPE, $s['inboundJob']);
    $s['jobs']->register(\Elcreator\aFinaEfaktura\Inbound\PollJob::TYPE, $s['pollJob']);
    $s['verifier'] = new \Elcreator\aFinaEfaktura\Inbound\WebhookVerifier($s['repo'], $s['settings'], $s['clock']);
    $s['processor'] = new \Elcreator\aFinaEfaktura\Inbound\WebhookProcessor($s['queries'], $s['facts'], $s['inboundQueue']);
    $s['webhookRegistry'] = new \Elcreator\aFina\Webhooks\WebhookRegistry();
    $s['webhookRegistry']->register('efaktura', $s['verifier'], $s['processor']);
    $s['receipts'] = new \Elcreator\aFina\Webhooks\WebhookReceipts();
    $s['intake'] = new \Elcreator\aFina\Webhooks\ConnectorWebhookIntake($s['repo'], $s['webhookRegistry'], $s['receipts'],
        new \Elcreator\aFina\Webhooks\SynchronousWebhookHandoff($s['webhookRegistry'], $s['receipts']));
    $s['worker'] = new \Elcreator\aFina\Jobs\JobWorker($s['jobs'], new \Elcreator\aFina\Delivery\Heartbeat(), random: static fn (int $min, int $max) => $min);

    return $s;
}

/** Installs the connection's webhook at the fake (the secret stored as efaktura.sk answers it). */
function efakturaInstallWebhook(array $s, string $base = 'https://shop.example.test'): array
{
    $result = $s['webhooks']->install($s['connection'], \Elcreator\aFinaEfaktura\Inbound\Webhooks::url($s['connection'], $base));
    $s['connection'] = efakturaFresh($s, $s['connection']);

    return $result;
}

/** Sends one fake delivery to the kernel's intake, as efaktura.sk would POST it. */
function efakturaPost(array $s, array $delivery): \Elcreator\aFina\Webhooks\WebhookResponse
{
    $headers = array_change_key_case((array) $delivery['headers'], CASE_LOWER);

    return $s['intake']->handle(basename((string) $delivery['url']), new \Elcreator\aFina\Webhooks\WebhookRequest((string) $delivery['body'], $headers));
}

/** @return list<\Elcreator\aFina\Webhooks\WebhookResponse> every delivery of the fake not sent before, sent */
function efakturaPump(FakeEfaktura $fake, array $s): array
{
    return array_map(static fn (array $d) => efakturaPost($s, $d), $fake->webhooks()->take());
}

/** Runs due jobs of the kernel queue until none is left (bounded). */
function efakturaWork(array $s, int $rounds = 6): void
{
    for ($i = 0; $i < $rounds && $s['worker']->run(50)->claimed > 0; $i++) {
    }
}
