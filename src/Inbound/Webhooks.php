<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\NotFound;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Support\Clock;

/**
 * Installs and rotates the webhook endpoint of a connection at efaktura.sk (spec §16.1, A.22). efaktura.sk makes the
 * signing secret and shows it once, in the answer to the create; so it is stored right then, and an endpoint whose
 * secret the site does not hold (the answer was lost) is never adopted: it is removed and replaced. The secret is
 * never printed or logged. The endpoint's id and URL go to the connection's setting `webhook`.
 *
 * Rotation replaces the endpoint (efaktura.sk documents no secret rotation). It is a state machine kept in the
 * setting `webhook.rotation` = {phase, old_id, next_id, started_at}, each phase written with what it made, so a run
 * that stopped anywhere goes on from its phase:
 *
 * - `creating`: written before the create. A run that finds it (the create's answer may be lost) first removes the
 *   endpoints of the URL other than the old one, so a lost create leaves no second endpoint behind;
 * - `created_next`: a new endpoint for the same URL; its id and its secret (`webhook_secret_next`) stored in one
 *   write. No second endpoint is created while a `next_id` is stored;
 * - `promoted`: in one write the new endpoint becomes the current one (id and `webhook_secret`) and the old secret
 *   moves to `webhook_secret_next`, so the verifier still takes both;
 * - `old_deleted`: the old endpoint deleted (a 404 counts as deleted; another failure stops the run with both
 *   secrets valid);
 * - `done`: endpoints of this URL the site holds no secret for are removed (a failed list stops the run before
 *   `done`), the old secret is dropped.
 *
 * The same replacement brings an endpoint subscribed to an older event list up to WebhookEvents::SUBSCRIBED: install
 * rotates it, and every rotation subscribes the new endpoint to the current list.
 */
final class Webhooks
{
    public const SETTING = 'webhook';

    public const CREATING = 'creating';
    public const CREATED_NEXT = 'created_next';
    public const PROMOTED = 'promoted';
    public const OLD_DELETED = 'old_deleted';
    public const DONE = 'done';

    /** @param (\Closure(string): void)|null $afterPhase called after each phase is stored (tests stop a run there) */
    public function __construct(private readonly ConnectionRepository $connections, private readonly EfakturaClients $clients, private readonly Clock $clock,
        private readonly ?\Closure $afterPhase = null)
    {
    }

    /**
     * The webhook URL of the connection on the site's base URL: the kernel's route `afina/webhooks/<public id>`.
     *
     * @throws \InvalidArgumentException without a usable base, or without https, which efaktura.sk requires (the
     *                                   message is a lang key)
     */
    public static function url(Connection $connection, ?string $base): string
    {
        $base = rtrim(trim((string) $base), '/');

        if ($base === '' || filter_var($base, FILTER_VALIDATE_URL) === false || !preg_match('~^https?://~i', $base)) {
            throw new \InvalidArgumentException('console_webhooks_no_url');
        }

        if (!str_starts_with(strtolower($base), 'https://')) {
            throw new \InvalidArgumentException('console_webhooks_https');
        }

        return $base . '/' . WebhookVerifier::ROUTE . '/' . $connection->publicId();
    }

    /** The site's base URL as the CMS knows it, never from a request's Host. */
    public static function siteUrl(): ?string
    {
        foreach (['EVO_SITE_URL', 'MODX_SITE_URL'] as $constant) {
            if (defined($constant) && is_string(constant($constant)) && constant($constant) !== '') {
                return (string) constant($constant);
            }
        }

        return null;
    }

    /**
     * @return array{id: string, url: string, created: bool, removed: list<string>, resubscribed?: bool}
     * @throws EfakturaException a refusal (scope `settings:update`, a plan without webhooks) or a failure
     * @throws \UnexpectedValueException when efaktura.sk answers without an id or a secret (a lang key)
     */
    public function install(Connection $connection, string $url): array
    {
        $client = $this->clients->forConnection($connection);
        $hooks = $this->list($client);
        $stored = $this->stored($connection);
        $secret = (string) ($this->connections->credentials($connection->id())['webhook_secret'] ?? '');

        if ($stored !== null && self::rotating($stored)) {
            // A rotation that stopped: it is finished first.
            $rotated = $this->rotate($connection);
            $stored = $this->stored($this->connections->get($connection->id()));
            $hooks = $this->list($client);

            if ($stored !== null && ($stored['url'] ?? null) === $url && self::current($stored)) {
                return ['id' => $rotated['id'], 'url' => $url, 'created' => false, 'removed' => [$rotated['previous']]];
            }
        }

        if ($stored !== null && ($stored['url'] ?? null) === $url && $secret !== ''
            && ($hooks === null || array_filter($hooks, static fn (array $h) => (string) ($h['id'] ?? '') === $stored['id'] && ($h['url'] ?? null) === $url) !== [])) {
            if (self::current($stored)) {
                return ['id' => $stored['id'], 'url' => $url, 'created' => false, 'removed' => []];
            }

            // Subscribed to an older list: replaced by a rotation, the secret of either endpoint valid in between.
            $rotated = $this->rotate($connection);

            return ['id' => $rotated['id'], 'url' => $url, 'created' => true, 'removed' => [$rotated['previous']], 'resubscribed' => true];
        }

        [$id, $new] = $this->create($client, $connection, $url);
        $this->credentials($connection, ['webhook_secret' => $new, 'webhook_secret_next' => null]);
        $this->remember($connection, ['id' => $id, 'url' => $url, 'events' => WebhookEvents::SUBSCRIBED, 'test' => $connection->environment() === 'test',
            'installed_at' => $this->clock->now()->format(DATE_ATOM)]);
        $removed = [];

        // Endpoints of this URL the site holds no secret for (a lost answer, the one replaced): they could only fail.
        foreach ($hooks ?? [] as $hook) {
            $other = (string) ($hook['id'] ?? '');

            if ($other !== '' && $other !== $id && (($hook['url'] ?? null) === $url || $other === ($stored['id'] ?? null)) && $this->delete($client, $other)) {
                $removed[] = $other;
            }
        }

        return ['id' => $id, 'url' => $url, 'created' => true, 'removed' => $removed];
    }

    /**
     * @return array{id: string, previous: string}
     * @throws \LogicException when no webhook was installed (a lang key)
     * @throws EfakturaException a refusal or failure; after the new endpoint exists, both secrets stay valid
     */
    public function rotate(Connection $connection): array
    {
        $stored = $this->stored($this->connections->get($connection->id()));

        if ($stored === null) {
            throw new \LogicException('console_webhooks_not_installed');
        }

        $client = $this->clients->forConnection($connection);
        $rotation = self::rotating($stored) ? $stored['rotation'] : null;

        if ($rotation === null || ($rotation['next_id'] ?? null) === null) {
            if ($rotation === null) {
                $rotation = ['phase' => self::CREATING, 'old_id' => $stored['id'], 'next_id' => null, 'started_at' => $this->clock->now()->format(DATE_ATOM)];
                $this->persist($connection, [], ['rotation' => $rotation] + $stored);
                $this->phase(self::CREATING);
            } else {
                // A create whose answer was lost: its endpoint holds a secret this site never got.
                $this->sweep($client, (string) $stored['url'], [(string) $rotation['old_id']]);
            }

            [$next, $secret] = $this->create($client, $connection, (string) $stored['url']);
            $this->phase('answered');
            $rotation = ['phase' => self::CREATED_NEXT, 'next_id' => $next] + $rotation;
            $this->persist($connection, ['webhook_secret_next' => $secret], ['rotation' => $rotation] + $stored);
            $this->phase(self::CREATED_NEXT);
        }

        if ($rotation['phase'] === self::CREATED_NEXT) {
            $credentials = $this->connections->credentials($connection->id());

            if (!is_string($credentials['webhook_secret_next'] ?? null) || $credentials['webhook_secret_next'] === '') {
                throw new \UnexpectedValueException('console_webhooks_no_secret');
            }

            $rotation['phase'] = self::PROMOTED;
            // One write: the new endpoint and secret become current, the old secret stays valid as the next one.
            $this->persist($connection, ['webhook_secret' => (string) ($credentials['webhook_secret_next'] ?? ''), 'webhook_secret_next' => (string) ($credentials['webhook_secret'] ?? '')],
                ['id' => $rotation['next_id'], 'events' => WebhookEvents::SUBSCRIBED, 'rotation' => $rotation] + $stored);
            $this->phase(self::PROMOTED);
        }

        if ($rotation['phase'] === self::PROMOTED) {
            // A 404 counts as deleted; another failure is thrown with both secrets valid, and the next run deletes again.
            $this->delete($client, (string) $rotation['old_id'], true);
            $rotation['phase'] = self::OLD_DELETED;
            $this->persist($connection, [], ['rotation' => $rotation] + $this->stored($this->connections->get($connection->id())));
            $this->phase(self::OLD_DELETED);
        }

        // Endpoints of this URL besides the current one hold no secret here.
        $current = $this->stored($this->connections->get($connection->id())) ?? $stored;
        $this->sweep($client, (string) ($current['url'] ?? ''), [(string) $rotation['next_id']]);

        $rotation['phase'] = self::DONE;
        $this->persist($connection, ['webhook_secret_next' => null], ['rotation' => $rotation, 'rotated_at' => $this->clock->now()->format(DATE_ATOM)] + $current);
        $this->phase(self::DONE);

        return ['id' => (string) $rotation['next_id'], 'previous' => (string) $rotation['old_id']];
    }

    /** @param array<string, mixed> $stored whether a rotation is under way (stopped before `done`) */
    public static function rotating(array $stored): bool
    {
        $rotation = $stored['rotation'] ?? null;

        return is_array($rotation) && in_array($rotation['phase'] ?? null, [self::CREATING, self::CREATED_NEXT, self::PROMOTED, self::OLD_DELETED], true);
    }

    /**
     * Deletes the endpoints of `$url` other than `$keep`; a list or a delete that fails is thrown.
     *
     * @param list<string> $keep
     */
    private function sweep(EfakturaClient $client, string $url, array $keep): void
    {
        foreach ($client->get('webhooks')->data as $hook) {
            $id = is_array($hook) && is_scalar($hook['id'] ?? null) ? (string) $hook['id'] : '';

            if ($id !== '' && !in_array($id, $keep, true) && ($hook['url'] ?? null) === $url) {
                $this->delete($client, $id, true);
            }
        }
    }

    /** @param array<string, mixed> $stored whether the endpoint is subscribed to the current event list */
    public static function current(array $stored): bool
    {
        $events = is_array($stored['events'] ?? null) ? $stored['events'] : [];
        sort($events);
        $current = WebhookEvents::SUBSCRIBED;
        sort($current);

        return $events === $current;
    }

    /** @return array<string, mixed>|null the setting `webhook` with an id and a URL */
    public function stored(Connection $connection): ?array
    {
        $hook = $connection->config()[self::SETTING] ?? null;

        return is_array($hook) && is_string($hook['id'] ?? null) && $hook['id'] !== '' && is_string($hook['url'] ?? null) ? $hook : null;
    }

    /** @return array{0: string, 1: string} the new endpoint's id and secret */
    private function create(EfakturaClient $client, Connection $connection, string $url): array
    {
        $body = ['url' => $url, 'events' => WebhookEvents::SUBSCRIBED];

        // The sandbox's events go to endpoints marked as test endpoints (A.51; the field name is assumed).
        if ($connection->environment() === 'test') {
            $body['test'] = true;
        }

        $hook = $client->post('webhooks', $body)->data;
        $id = is_scalar($hook['id'] ?? null) ? (string) $hook['id'] : '';
        $secret = is_string($hook['secret'] ?? null) ? $hook['secret'] : '';

        if ($id === '' || $secret === '') {
            throw new \UnexpectedValueException('console_webhooks_no_secret');
        }

        return [$id, $secret];
    }

    /** @return list<array<string, mixed>>|null the endpoints, or null when the list cannot be read */
    private function list(EfakturaClient $client): ?array
    {
        try {
            $rows = $client->get('webhooks')->data;
        } catch (EfakturaException) {
            return null;
        }

        return array_is_list($rows) ? array_values(array_filter($rows, 'is_array')) : null;
    }

    /** @param bool $strict a failure other than 404 is thrown (rotation), else it is only reported as false */
    private function delete(EfakturaClient $client, string $id, bool $strict = false): bool
    {
        try {
            $client->delete('webhooks/' . rawurlencode($id));
        } catch (NotFound) {
            return true;
        } catch (EfakturaException $e) {
            if ($strict) {
                throw $e;
            }

            return false;
        }

        return true;
    }

    /**
     * The credentials and the setting `webhook` in one write (the connection's lock is one transaction).
     *
     * @param array<string, ?string> $credentials
     * @param array<string, mixed> $hook
     */
    private function persist(Connection $connection, array $credentials, array $hook): void
    {
        $this->connections->withLock($connection->id(), function (Connection $current) use ($credentials, $hook): void {
            if ($credentials !== []) {
                $this->connections->replaceCredentials($current->id(), $current->credentialsRevision(), $credentials);
                $current = $this->connections->get($current->id());
            }

            $this->connections->upsert(new ConnectionChange($current->provider(), $current->type(), $current->environment(), $current->accountKey(),
                $current->status(), array_replace($current->config(), [self::SETTING => $hook]), $current->configRevision(), $current->configKey()));
        });
    }

    private function phase(string $phase): void
    {
        if ($this->afterPhase !== null) {
            ($this->afterPhase)($phase);
        }
    }

    /** @param array<string, ?string> $update */
    private function credentials(Connection $connection, array $update): void
    {
        $this->connections->withLock($connection->id(), fn (Connection $current) => $this->connections->replaceCredentials($current->id(), $current->credentialsRevision(), $update));
    }

    /** @param array<string, mixed> $hook */
    private function remember(Connection $connection, array $hook): void
    {
        $this->connections->withLock($connection->id(), function (Connection $current) use ($hook): void {
            $this->connections->upsert(new ConnectionChange($current->provider(), $current->type(), $current->environment(), $current->accountKey(),
                $current->status(), array_replace($current->config(), [self::SETTING => $hook]), $current->configRevision(), $current->configKey()));
        });
    }
}
