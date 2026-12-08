<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Http;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaEfaktura\Account\OrganizationSnapshots;
use Elcreator\aFinaEfaktura\Auth\KernelTokenProvider;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Exceptions\ConfigurationError;
use Elcreator\aFinaEfaktura\Quota\ConnectionGuard;
use Elcreator\aFinaEfaktura\Quota\QuotaBudget;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Settings;
use Elcreator\aFinaEfaktura\Support\Sleeper;
use Illuminate\Http\Client\Factory;
use Psr\Log\LoggerInterface;

/**
 * Builds the client of a connection: its settings (with the connection's `overrides`), its credentials (the API
 * key) or the kernel's OAuth token, its organisation, and the guard with its status, throttle and quota.
 *
 * A business client of an OAuth connection needs the organisation bound by the first check after Connect: every
 * request then names it in `X-Organization-Id`, so a reconnect that authorised another company cannot make the
 * package act for that company.
 */
final class EfakturaClients
{
    /** Declared secrets kept out of every message (the token is added by the client itself). */
    private const SECRET_KEYS = ['api_key', 'webhook_secret', 'webhook_secret_next'];

    /** @param int|null $maxDownloadBytes the kernel's `documents.max_bytes` */
    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly Factory $http,
        private readonly Settings $settings,
        private readonly QuotaBudget $quota,
        private readonly OrganizationSnapshots $snapshots,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?Sleeper $sleeper = null,
        private readonly ?ReviewQueue $reviews = null,
        private readonly ?int $maxDownloadBytes = null,
    ) {
    }

    /**
     * @param bool $withOrganization false for the organisation list, which needs none
     * @param string|null $organization another organisation than the connection's (the check reads the one it binds)
     */
    public function config(Connection $connection, bool $withOrganization = true, ?string $organization = null): ClientConfig
    {
        $credentials = $connection->hasCredentials() ? $this->connections->credentials($connection->id()) : [];

        return ClientConfig::fromArray(
            $this->settings->forConnection($connection),
            ['auth_mode' => EfakturaConnections::authMode($connection), 'organization_id' => $organization ?? ($withOrganization ? EfakturaConnections::organizationId($connection) : null)],
            $connection->environment(),
            array_intersect_key($credentials, array_flip(self::SECRET_KEYS)),
            $this->maxDownloadBytes,
        );
    }

    /** @param bool $checking true only for the connection check: tokens also while the connection is not in use */
    public function tokens(Connection $connection, bool $checking = false): KernelTokenProvider
    {
        return KernelTokenProvider::for($connection, $checking);
    }

    /**
     * @param bool $checking only for the connection check and the console: health reads in any status but paused
     *        or disabled, and status moves left to the check
     * @param bool $withOrganization false for a client that only lists organisations
     * @param string|null $organization for the check and the console only: the organisation to act for instead
     * @throws ConfigurationError for an OAuth business client without its organisation, or a bad configuration
     */
    public function forConnection(Connection $connection, bool $checking = false, bool $withOrganization = true, ?TokenProvider $tokens = null, ?string $organization = null): EfakturaClient
    {
        $oauth = EfakturaConnections::authMode($connection) === EfakturaConnections::OAUTH;

        if ($oauth && !$checking && EfakturaConnections::organizationId($connection) === null) {
            throw new ConfigurationError(ConfigurationError::ORGANIZATION, 'The OAuth connection has no organisation yet: test it after Connect; nothing was sent.');
        }

        $tokens ??= $oauth ? $this->tokens($connection, $checking) : null;

        return new EfakturaClient(
            $this->config($connection, $withOrganization, $organization),
            $this->http,
            $tokens,
            $this->logger,
            $this->quota->clock(),
            $this->sleeper,
            new ConnectionGuard($this->connections, $this->quota, $connection, $tokens instanceof KernelTokenProvider ? $tokens : null, $this->logger, $checking, $this->reviews),
        );
    }

    public function settings(): Settings
    {
        return $this->settings;
    }

    public function quota(): QuotaBudget
    {
        return $this->quota;
    }

    public function snapshots(): OrganizationSnapshots
    {
        return $this->snapshots;
    }

    public function connections(): ConnectionRepository
    {
        return $this->connections;
    }
}
