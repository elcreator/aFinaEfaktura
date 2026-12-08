<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Http;

use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Exceptions\ConfigurationError;

/** The User-Agent of every request: `<app name>/<package version>`, e.g. `aFinaEfaktura/0.1.0`. No contact. */
final class UserAgent
{
    /** @throws ConfigurationError when the app name is empty or malformed */
    public static function build(mixed $appName, string $version = aFinaEfakturaServiceProvider::VERSION): string
    {
        $appName = is_string($appName) ? trim($appName) : '';

        if (preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$~', $appName) !== 1) {
            throw new ConfigurationError(ConfigurationError::APP_NAME, 'The User-Agent application name (http.app_name) is empty or invalid.');
        }

        return $appName . '/' . $version;
    }
}
