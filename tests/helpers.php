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
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->schema());
    $container->instance('config', new Repository(['app' => ['fallback_locale' => 'en']]));

    EfakturaTestCore::$config = [];
    $container->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    $container->singleton(ConnectionRepository::class);
    Carbon::setTestNow();

    if ($migrate) {
        foreach ([...efakturaMigrations('aFina'), ...efakturaMigrations()] as $file) {
            (require $file)->up();
        }
    }

    return $container;
}

/** The package defaults, as merged under `cms.settings.aFinaEfaktura`. */
function efakturaPackage(array $override = []): array
{
    return array_replace_recursive(require efakturaPath('config/aFinaEfaktura.php'), $override);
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

/** A minimal valid invoice body with invented, sandbox-flagged buyer details. */
function efakturaInvoiceBody(array $override = []): array
{
    return array_replace(\Elcreator\aFinaEfaktura\Testing\FakeApi::sampleInvoice(), $override);
}
