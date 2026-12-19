<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Test bootstrap: stubs what the CMS would define at boot instead of booting it. The database is in-memory SQLite
 * built by the real aFina and aFinaEfaktura migrations (see efakturaBoot()).
 */

require __DIR__ . '/autoload.php';

$root = str_replace('\\', '/', sys_get_temp_dir()) . '/afinaefaktura-tests-' . getmypid();
@mkdir($root . '/core/custom', 0775, true);
@mkdir($root . '/storage', 0775, true);

define('EFAKTURA_TEST_ROOT', $root);
define('EVO_BASE_PATH', $root . '/');
define('EVO_CORE_PATH', $root . '/core/');
define('EVO_STORAGE_PATH', $root . '/storage');

define('IN_MANAGER_MODE', false);
define('IN_INSTALL_MODE', false);
define('EVO_API_MODE', false);

/** Stands in for `EvolutionCMS\Core` so `evo()` resolves (`EVO_CLASS` is the documented seam). */
final class EfakturaTestCore
{
    public static ?EfakturaTestCore $instance = null;

    public static array $config = [];

    /** The manager eMCP runs a tool call as, and that manager's permissions (tests set them). */
    public static int $manager = 0;

    /** @var list<string> */
    public static array $permissions = [];

    public function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function bound(string $abstract): bool
    {
        return \Illuminate\Container\Container::getInstance()->bound($abstract);
    }

    public function make(string $abstract, array $parameters = [])
    {
        return \Illuminate\Container\Container::getInstance()->make($abstract, $parameters);
    }

    public function getConfig(string $key, $default = null)
    {
        return self::$config[$key] ?? $default;
    }

    public function getLoginUserID(string $context = ''): int
    {
        return $context === 'mgr' ? self::$manager : 0;
    }

    public function hasPermission($pm, $context = ''): int
    {
        return (int) in_array($pm, self::$permissions, true);
    }
}

define('EVO_CLASS', EfakturaTestCore::class);

require __DIR__ . '/helpers.php';

register_shutdown_function(static function () use ($root) {
    efakturaRemoveTree($root);
});
