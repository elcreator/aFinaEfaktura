<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Connections;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;

/**
 * efaktura.sk connections in the kernel (spec §5.2). One connection is one efaktura.sk organisation in one
 * environment, named by the `organization_id` setting:
 *
 * - API key: the owner enters the organisation (`efaktura:organizations` lists those of the key); the account key
 *   of the binding is best set to the same id.
 * - OAuth: the organisation comes from the `org_id` claim after Connect (bound after connect). The binding's
 *   account key is fixed at create time, before Connect, so it cannot carry the organisation; the finder reads the
 *   setting instead (tmp/kernel-gaps.md).
 */
final class EfakturaConnections
{
    public const PROVIDER = 'efaktura';
    public const TYPE = 'invoicing';
    public const ENVIRONMENTS = ['live', 'test'];

    public const OAUTH = 'oauth';
    public const API_KEY = 'api_key';
    public const AUTH_MODES = [self::OAUTH, self::API_KEY];

    /** An efaktura.sk organisation id as the client sends it in `X-Organization-Id` (format not published: U). */
    public const ORGANIZATION = '~^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$~';

    public function __construct(private readonly ConnectionRepository $connections)
    {
    }

    /**
     * The sign-in mode of a connection. The kernel drops an empty setting, so a connection created with the
     * default stores none: it is OAuth.
     */
    public static function authMode(Connection $connection): string
    {
        $mode = $connection->config()['auth_mode'] ?? null;

        return in_array($mode, self::AUTH_MODES, true) ? $mode : self::OAUTH;
    }

    /** The organisation of a connection, or null before it is set (OAuth: before the first check after Connect). */
    public static function organizationId(Connection $connection): ?string
    {
        $id = $connection->config()['organization_id'] ?? null;

        return is_string($id) && preg_match(self::ORGANIZATION, $id) === 1 ? $id : null;
    }

    /** The connection of an organisation and environment (EKR-17): the binding first, then the setting. */
    public function find(string $organizationId, string $environment = 'live'): ?Connection
    {
        $bound = $this->connections->find(self::PROVIDER, $organizationId, $environment);

        if ($bound !== null && self::organizationId($bound) === $organizationId) {
            return $bound;
        }

        foreach ($this->all() as $connection) {
            if ($connection->environment() === $environment && self::organizationId($connection) === $organizationId) {
                return $connection;
            }
        }

        return null;
    }

    /** An efaktura.sk connection by id, or null (also for a connection of another provider). */
    public function get(string $id): ?Connection
    {
        try {
            $connection = $this->connections->get($id);
        } catch (ConnectionException) {
            return null;
        }

        return $connection->provider() === self::PROVIDER ? $connection : null;
    }

    public function repository(): ConnectionRepository
    {
        return $this->connections;
    }

    /** @return list<Connection> sorted by environment, then organisation */
    public function all(): array
    {
        $all = $this->connections->list(self::PROVIDER);
        usort($all, static fn (Connection $a, Connection $b) => [$a->environment(), (string) self::organizationId($a), $a->id()]
            <=> [$b->environment(), (string) self::organizationId($b), $b->id()]);

        return $all;
    }

    /**
     * Other connections of the same organisation and environment: an organisation is connected once per
     * environment, or webhooks (EF06) could not tell which connection they are for.
     *
     * @return list<Connection>
     */
    public function sharing(Connection $connection, string $organizationId): array
    {
        return array_values(array_filter($this->all(), static fn (Connection $other) => $other->id() !== $connection->id()
            && $other->environment() === $connection->environment() && self::organizationId($other) === $organizationId));
    }

    /**
     * A connection named on the console: its id, or an organisation id that only one connection has.
     *
     * @return Connection|string the connection, or why none fits
     */
    public function resolve(string $idOrOrganization): Connection|string
    {
        if (($connection = $this->get($idOrOrganization)) !== null) {
            return $connection;
        }

        $matches = array_values(array_filter($this->all(), static fn (Connection $c) => self::organizationId($c) === $idOrOrganization));

        return match (count($matches)) {
            1 => $matches[0],
            0 => 'No efaktura.sk connection has this id or organisation id.',
            default => 'Several efaktura.sk connections have this organisation id; name one by its id.',
        };
    }
}
