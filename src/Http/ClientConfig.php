<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Http;

use Elcreator\aFinaEfaktura\Exceptions\ConfigurationError;

/**
 * Everything the client needs for one connection, validated before any request (spec §5.3): base URL, User-Agent,
 * the way it authenticates, the organisation, timeouts, the rate-limit reserve and the credential values to keep
 * out of messages.
 *
 * Two ways to authenticate:
 * - `api_key`: a company or sandbox key in `X-API-Key`, the organisation in `X-Organization-Id`. The key's prefix
 *   must fit the environment: `efk_live_` or `efk_pk_live_` on `live`, `efk_pk_test_` on `test`
 *   (KEY_ENVIRONMENT_MISMATCH otherwise). This is the last check before the network; EF02's `check()` repeats it.
 * - `oauth`: a bearer token from a TokenProvider. The token names its organisation (`org_id` claim), so
 *   `X-Organization-Id` is sent only when the connection sets one.
 */
final class ClientConfig
{
    public const DEFAULT_BASE_URL = 'https://api.efaktura.sk';

    public const API_KEY = 'api_key';
    public const OAUTH = 'oauth';

    public const LIVE = 'live';
    public const TEST = 'test';

    /** Key prefixes per environment (spec §5.3, A.3, A.4). */
    public const KEY_PREFIXES = [
        self::LIVE => ['efk_live_', 'efk_pk_live_'],
        self::TEST => ['efk_pk_test_'],
    ];

    /** The longest the client sleeps for a window reset before it defers instead (spec §19.1). */
    public const MAX_WAIT_SECONDS = 10;

    public const DEFAULT_MAX_PAGES = 100;

    /** The kernel's default `documents.max_bytes` (10 MiB). */
    public const DEFAULT_MAX_DOWNLOAD_BYTES = 10485760;

    /** @param list<string> $secrets */
    public function __construct(
        public readonly string $baseUrl,
        public readonly string $userAgent,
        public readonly string $authMode,
        public readonly ?string $apiKey,
        public readonly ?string $organizationId,
        public readonly string $environment = self::LIVE,
        public readonly int $timeout = 30,
        public readonly int $connectTimeout = 10,
        public readonly int $reserve = 3,
        public readonly int $maxPages = self::DEFAULT_MAX_PAGES,
        public readonly int $maxDownloadBytes = self::DEFAULT_MAX_DOWNLOAD_BYTES,
        public readonly array $secrets = [],
    ) {
    }

    /**
     * @param array<string, mixed> $package `cms.settings.aFinaEfaktura`
     * @param array<string, mixed> $connection connection settings: `organization_id`, `auth_mode`
     * @param array<string, mixed> $secrets credentials of the connection: `api_key` (API key mode); every string value
     *        is kept out of messages
     * @param int|null $maxDownloadBytes the kernel's `documents.max_bytes`
     * @throws ConfigurationError
     */
    public static function fromArray(array $package, array $connection, string $environment, array $secrets = [], ?int $maxDownloadBytes = null): self
    {
        $http = is_array($package['http'] ?? null) ? $package['http'] : [];

        if (!in_array($environment, [self::LIVE, self::TEST], true)) {
            throw new ConfigurationError(ConfigurationError::ENVIRONMENT, 'An efaktura.sk connection is either live or test.');
        }

        $mode = $connection['auth_mode'] ?? self::API_KEY;

        if (!in_array($mode, [self::API_KEY, self::OAUTH], true)) {
            throw new ConfigurationError(ConfigurationError::AUTH_MODE, 'The connection sign-in mode is neither api_key nor oauth.');
        }

        $values = array_values(array_filter($secrets, static fn ($s) => is_string($s) && $s !== ''));
        $apiKey = null;

        if ($mode === self::API_KEY) {
            $apiKey = is_string($secrets['api_key'] ?? null) ? trim($secrets['api_key']) : '';

            if ($apiKey === '') {
                throw new ConfigurationError(ConfigurationError::CREDENTIALS, 'The connection has no efaktura.sk API key.');
            }

            if (!self::keyFits($apiKey, $environment)) {
                throw new ConfigurationError(ConfigurationError::KEY_ENVIRONMENT_MISMATCH, $environment === self::LIVE
                    ? 'The key is not a live efaktura.sk key (efk_live_ or efk_pk_live_); a sandbox key never works on a live connection.'
                    : 'The key is not an efaktura.sk sandbox key (efk_pk_test_); a live key never works on a test connection.', null, $values);
            }
        }

        return new self(
            self::baseUrl($http, $environment),
            UserAgent::build($http['app_name'] ?? 'aFinaEfaktura'),
            $mode,
            $apiKey,
            self::organization($connection['organization_id'] ?? null),
            $environment,
            max(1, (int) ($http['timeout'] ?? 30)),
            max(1, (int) ($http['connect_timeout'] ?? 10)),
            max(0, (int) ($http['reserve'] ?? 3)),
            max(1, (int) ($http['max_pages'] ?? self::DEFAULT_MAX_PAGES)),
            max(1, $maxDownloadBytes ?? self::DEFAULT_MAX_DOWNLOAD_BYTES),
            $values,
        );
    }

    /** Whether a key's prefix belongs to the environment. */
    public static function keyFits(string $key, string $environment): bool
    {
        foreach (self::KEY_PREFIXES[$environment] ?? [] as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** The only way off api.efaktura.sk is the fake server; a live connection needs an explicit opt-in. */
    private static function baseUrl(array $http, string $environment): string
    {
        $url = is_string($http['base_url'] ?? null) && trim($http['base_url']) !== '' ? rtrim(trim($http['base_url']), '/') : self::DEFAULT_BASE_URL;

        if ($url === self::DEFAULT_BASE_URL) {
            return $url;
        }

        if (preg_match('~^https?://[^\s/?#]+(/[^\s?#]*)?$~i', $url) !== 1) {
            throw new ConfigurationError(ConfigurationError::BASE_URL, 'The configured efaktura.sk base URL is not an http(s) URL.');
        }

        if ($environment === self::LIVE && ($http['allow_custom_base_url'] ?? false) !== true) {
            throw new ConfigurationError(ConfigurationError::BASE_URL, 'A custom efaktura.sk base URL is refused on a live connection.');
        }

        return $url;
    }

    private static function organization(mixed $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }

        if (!is_string($id) || preg_match('~^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$~', $id) !== 1) {
            throw new ConfigurationError(ConfigurationError::ORGANIZATION, 'The efaktura.sk organization id is invalid.');
        }

        return $id;
    }
}
