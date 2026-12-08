<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFinaEfaktura\Support\KernelSupport;
use Elcreator\aFinaEfaktura\Support\Settings;
use EvolutionCMS\ServiceProvider;
use Illuminate\Contracts\Container\Container;

/**
 * Registers aFinaEfaktura with Evolution CMS. The package works only through the aFina kernel: it boots without
 * Finance, without eMCP and without an order source, and does no network or database work while registering.
 * The connection kind and the consumers come in later steps (EF02 on).
 */
class aFinaEfakturaServiceProvider extends ServiceProvider
{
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

        $this->whenResolved(SubscriptionRegistry::class, fn (SubscriptionRegistry $registry, Container $app) => $this->subscribe($registry, $app));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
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
     * The consumers of every usable connection (none yet). Safe on a fresh install, on an older aFina and on any
     * kernel error: the site keeps working without the integration and the reason goes to the log.
     */
    private function subscribe(SubscriptionRegistry $registry, Container $app): void
    {
        try {
            if (!self::usable($app)) {
                return;
            }

            // One consumer per active or degraded connection is registered here from EF05 on.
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
        if (!(bool) $app['config']->get('cms.settings.' . self::NAME . '.enabled', true)) {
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
