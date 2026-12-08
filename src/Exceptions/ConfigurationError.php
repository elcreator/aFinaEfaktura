<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * The client cannot be configured (no API key, no organisation for an organisation call, a key of the other
 * environment, a refused base URL, a bad app name, a token asked for inside a transaction): nothing was sent.
 */
final class ConfigurationError extends EfakturaException
{
    public const CREDENTIALS = 'CONFIG_KEY_MISSING';
    public const ORGANIZATION = 'CONFIG_ORGANIZATION';
    public const KEY_ENVIRONMENT_MISMATCH = 'KEY_ENVIRONMENT_MISMATCH';
    public const BASE_URL = 'CONFIG_BASE_URL';
    public const APP_NAME = 'CONFIG_APP_NAME';
    public const AUTH_MODE = 'CONFIG_MODE';
    public const ENVIRONMENT = 'CONFIG_ENVIRONMENT';
    /** A rotating refresh token is never used inside an open database transaction (aFina OAuthTokens). */
    public const REFRESH_IN_TRANSACTION = 'REFRESH_IN_TRANSACTION';

    public function retryable(): bool
    {
        return false;
    }
}
