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
use Elcreator\aFinaEfaktura\Support\Leases;

/**
 * Installs and rotates the webhook endpoint of a connection at efaktura.sk (spec §16.1, A.22). efaktura.sk makes the
 * signing secret and shows it once, in the answer to the create; so it is stored right then, and an endpoint whose
 * secret the site does not hold (the answer was lost) is never adopted: it is removed and replaced. The secret is
 * never printed or logged. The endpoint's id and URL go to the connection's setting `webhook`, in the same write as
 * the secret, with `secret_endpoint_id` naming the endpoint the secret belongs to; install takes an endpoint as
 * installed only while the two agree.
 *
 * Rotation replaces the endpoint (efaktura.sk documents no secret rotation). It is a state machine kept in the
 * setting `webhook.rotation` = {phase, old_id, next_id, url, started_at}, each phase written with what it made, so a
 * run that stopped anywhere goes on from its phase:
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
 * Install replaces a working endpoint the same way, for another URL or an older event list (every rotation subscribes
 * the new endpoint to WebhookEvents::SUBSCRIBED), and finishes a stopped one first: one recovery path.
 *
 * Install, rotation and cleanup of a connection run one at a time, provider calls included: each holds the lease
 * `webhooks:<connection id>` (Support\Leases, LEASE_SECONDS, longer than a run's HTTP timeouts). A second run is
 * refused at once and changes nothing; an expired lease is taken over and the run goes on from the stored phase. Every
 * write confirms the lease first, so a run whose lease was taken over never writes.
 *
 * Install also reconciles: endpoints of the URL other than the paired one are removed. One it cannot remove (a list or
 * a delete that failed) leaves `webhook.cleanup_pending`, retried by the next install or rotation, and by the poll at
 * most hourly (CLEANUP_MINUTES).
 */
final class Webhooks
{
    public const SETTING = 'webhook';

    public const CREATING = 'creating';
    public const CREATED_NEXT = 'created_next';
    public const PROMOTED = 'promoted';
    public const OLD_DELETED = 'old_deleted';
    public const DONE = 'done';

    // Longer than a run's calls with their timeouts and retries (http.timeout 30 s); every write extends it.
    public const LEASE_SECONDS = 600;
    public const CLEANUP_MINUTES = 60;

    private readonly Leases $leases;

    /** @param (\Closure(string): void)|null $afterPhase called after each phase is stored (tests stop a run there) */
    public function __construct(private readonly ConnectionRepository $connections, private readonly EfakturaClients $clients, private readonly Clock $clock,
        private readonly ?\Closure $afterPhase = null, ?Leases $leases = null)
    {
        $this->leases = $leases ?? new Leases($clock);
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
     * @return array{id: string, url: string, created: bool, removed: list<string>, resubscribed?: bool, cleanup_pending?: bool}
     * @throws EfakturaException a refusal (scope `settings:update`, a plan without webhooks) or a failure
     * @throws \UnexpectedValueException when efaktura.sk answers without an id or a secret (a lang key)
     * @throws \LogicException `console_webhooks_busy` while another run holds the lease, `console_webhooks_lease_lost`
     */
    public function install(Connection $connection, string $url): array
    {
        return $this->leased($connection, fn (string $owner) => $this->installLeased($connection, $url, $owner));
    }

    /**
     * @return array{id: string, previous: string}
     * @throws \LogicException when no webhook was installed, or another run holds the lease (a lang key)
     * @throws EfakturaException a refusal or failure; after the new endpoint exists, both secrets stay valid
     */
    public function rotate(Connection $connection, ?string $url = null): array
    {
        return $this->leased($connection, fn (string $owner) => $this->rotateLeased($connection, $url, $owner));
    }

    /**
     * Retries a pending cleanup (`webhook.cleanup_pending`).
     *
     * @return string `none`, `done` or `pending`
     * @throws \LogicException `console_webhooks_busy` while another run holds the lease
     */
    public function cleanup(Connection $connection): string
    {
        return $this->leased($connection, function (string $owner) use ($connection): string {
            $stored = $this->stored($this->connections->get($connection->id()));

            if ($stored === null || ($stored['cleanup_pending'] ?? false) !== true) {
                return 'none';
            }

            if (self::rotating($stored)) {
                // The new endpoint of a stopped rotation is no orphan: the rotation sweeps when it finishes.
                $this->tried($connection, $owner, $stored);

                return 'pending';
            }

            try {
                $client = $this->clients->forConnection($connection);
            } catch (\Throwable $e) {
                $this->tried($connection, $owner, $stored);

                throw $e;
            }

            return $this->reconcile($client, $connection, $owner, (string) $stored['url'], (string) $stored['id'])[1] ? 'pending' : 'done';
        });
    }

    /**
     * Stamps a cleanup attempt, so the poll tries again only after CLEANUP_MINUTES.
     *
     * @param array<string, mixed> $stored
     */
    private function tried(Connection $connection, string $owner, array $stored): void
    {
        $this->persist($connection, $owner, [], ['cleanup_tried_at' => $this->clock->now()->format(DATE_ATOM)] + $stored);
    }

    /** Whether a pending cleanup is due for the poll (at most every CLEANUP_MINUTES). */
    public function cleanupDue(Connection $connection): bool
    {
        $stored = $this->stored($connection);
        $tried = is_string($stored['cleanup_tried_at'] ?? null) ? new \DateTimeImmutable($stored['cleanup_tried_at']) : null;

        return $stored !== null && ($stored['cleanup_pending'] ?? false) === true && !$this->leases->held('webhooks:' . $connection->id())
            && ($tried === null || $tried->modify('+' . self::CLEANUP_MINUTES . ' minutes') <= $this->clock->now());
    }

    /**
     * @template T
     * @param \Closure(string): T $run
     * @return T
     */
    private function leased(Connection $connection, \Closure $run): mixed
    {
        $name = 'webhooks:' . $connection->id();
        $owner = $this->leases->acquire($name, self::LEASE_SECONDS);

        if ($owner === null) {
            throw new \LogicException('console_webhooks_busy');
        }

        try {
            return $run($owner);
        } finally {
            $this->leases->release($name, $owner);
        }
    }

    /** @return array{id: string, url: string, created: bool, removed: list<string>, resubscribed?: bool, cleanup_pending?: bool} */
    private function installLeased(Connection $connection, string $url, string $owner): array
    {
        $client = $this->clients->forConnection($connection);
        $stored = $this->stored($this->connections->get($connection->id()));

        if ($stored !== null && self::rotating($stored)) {
            // A rotation or replacement that stopped: it is finished first.
            $this->rotateLeased($connection, null, $owner);
            $stored = $this->stored($this->connections->get($connection->id()));
        }

        $hooks = $this->list($client);
        $secret = (string) ($this->connections->credentials($connection->id())['webhook_secret'] ?? '');

        if ($stored !== null && self::paired($stored, $secret)
            && ($hooks === null || array_filter($hooks, static fn (array $h) => (string) ($h['id'] ?? '') === $stored['id']) !== [])) {
            if (($stored['url'] ?? null) === $url && self::current($stored)) {
                [$removed, $pending] = $this->reconcile($client, $connection, $owner, $url, (string) $stored['id']);

                return ['id' => $stored['id'], 'url' => $url, 'created' => false, 'removed' => $removed] + ($pending ? ['cleanup_pending' => true] : []);
            }

            // Another URL or an older event list: replaced through the rotation, the old secret valid until it is done.
            $rotated = $this->rotateLeased($connection, $url, $owner);

            return ['id' => $rotated['id'], 'url' => $url, 'created' => true, 'removed' => [$rotated['previous']]] + (self::current($stored) ? [] : ['resubscribed' => true]);
        }

        // Nothing usable installed: no endpoint, its secret lost, or the secret stored for another endpoint.
        $this->guard($connection, $owner);
        [$id, $new] = $this->create($client, $connection, $url);
        $this->phase('answered');
        $this->persist($connection, $owner, ['webhook_secret' => $new, 'webhook_secret_next' => null], ['id' => $id, 'url' => $url, 'events' => WebhookEvents::SUBSCRIBED,
            'test' => $connection->environment() === 'test', 'secret_endpoint_id' => $id, 'installed_at' => $this->clock->now()->format(DATE_ATOM)]);
        // Endpoints of this URL the site holds no secret for (a lost answer, the one replaced): they could only fail.
        [$removed, $pending] = $this->reconcile($client, $connection, $owner, $url, $id, array_filter([(string) ($stored['id'] ?? '')]));

        return ['id' => $id, 'url' => $url, 'created' => true, 'removed' => $removed] + ($pending ? ['cleanup_pending' => true] : []);
    }

    /**
     * Removes the endpoints of `$url` (and `$also`) other than `$keep`, and stores whether any is left
     * (`cleanup_pending`, with the time it was tried).
     *
     * @param list<string> $also
     * @return array{0: list<string>, 1: bool} the removed ids, and whether a cleanup is still pending
     */
    private function reconcile(EfakturaClient $client, Connection $connection, string $owner, string $url, string $keep, array $also = []): array
    {
        $this->guard($connection, $owner);
        // Ids left by an earlier failed cleanup (another URL included) stay owed until deleted.
        $owed = $this->stored($this->connections->get($connection->id()))['cleanup_ids'] ?? [];
        $also = array_values(array_diff(array_unique(array_merge($also, is_array($owed) ? array_map('strval', $owed) : [])), [$keep]));
        $rows = $this->list($client);
        $pending = $rows === null;
        $left = $pending ? $also : [];
        $removed = [];

        foreach ($rows ?? [] as $hook) {
            $id = is_scalar($hook['id'] ?? null) ? (string) $hook['id'] : '';

            if ($id !== '' && $id !== $keep && (($hook['url'] ?? null) === $url || in_array($id, $also, true))) {
                $this->guard($connection, $owner);

                if ($this->delete($client, $id)) {
                    $removed[] = $id;
                } else {
                    $pending = true;
                    $left[] = $id;
                }
            }
        }

        $stored = $this->stored($this->connections->get($connection->id()));

        if ($stored !== null && ($pending || ($stored['cleanup_pending'] ?? false) === true)) {
            $clean = array_diff_key($stored, ['cleanup_pending' => true, 'cleanup_tried_at' => true, 'cleanup_ids' => true]);
            $this->persist($connection, $owner, [], $pending ? ['cleanup_pending' => true, 'cleanup_tried_at' => $this->clock->now()->format(DATE_ATOM)]
                + ($left !== [] ? ['cleanup_ids' => array_values(array_unique($left))] : []) + $clean : $clean);
        }

        return [$removed, $pending];
    }

    /**
     * Whether the stored endpoint and the stored secret belong together: `secret_endpoint_id` is written with the
     * secret, in the same write.
     *
     * @param array<string, mixed> $stored
     */
    public static function paired(array $stored, string $secret): bool
    {
        return $secret !== '' && is_string($stored['secret_endpoint_id'] ?? null) && $stored['secret_endpoint_id'] === (string) $stored['id'];
    }

    /** @return array{id: string, previous: string} */
    private function rotateLeased(Connection $connection, ?string $url, string $owner): array
    {
        $stored = $this->stored($this->connections->get($connection->id()));

        if ($stored === null) {
            throw new \LogicException('console_webhooks_not_installed');
        }

        $client = $this->clients->forConnection($connection);
        $rotation = self::rotating($stored) ? $stored['rotation'] : null;
        // A stopped run keeps the URL it started for.
        $target = (string) ($rotation['url'] ?? ($url ?? $stored['url']));

        if ($rotation === null || ($rotation['next_id'] ?? null) === null) {
            if ($rotation === null) {
                $rotation = ['phase' => self::CREATING, 'old_id' => $stored['id'], 'next_id' => null, 'url' => $target, 'started_at' => $this->clock->now()->format(DATE_ATOM)];
                $this->persist($connection, $owner, [], ['rotation' => $rotation] + $stored);
                $this->phase(self::CREATING);
            } else {
                // A create whose answer was lost: its endpoint holds a secret this site never got.
                $this->sweep($client, $connection, $owner, $target, [(string) $rotation['old_id']]);
            }

            $this->guard($connection, $owner);
            [$next, $secret] = $this->create($client, $connection, $target);
            $this->phase('answered');
            $rotation = ['phase' => self::CREATED_NEXT, 'next_id' => $next] + $rotation;
            $this->persist($connection, $owner, ['webhook_secret_next' => $secret], ['rotation' => $rotation] + $stored);
            $this->phase(self::CREATED_NEXT);
        }

        if ($rotation['phase'] === self::CREATED_NEXT) {
            $this->guard($connection, $owner);
            $credentials = $this->connections->credentials($connection->id());

            if (!is_string($credentials['webhook_secret_next'] ?? null) || $credentials['webhook_secret_next'] === '') {
                throw new \UnexpectedValueException('console_webhooks_no_secret');
            }

            $rotation['phase'] = self::PROMOTED;
            // One write: the new endpoint and secret become current, the old secret stays valid as the next one.
            $this->persist($connection, $owner, ['webhook_secret' => (string) ($credentials['webhook_secret_next'] ?? ''), 'webhook_secret_next' => (string) ($credentials['webhook_secret'] ?? '')],
                ['id' => $rotation['next_id'], 'url' => $target, 'events' => WebhookEvents::SUBSCRIBED, 'secret_endpoint_id' => $rotation['next_id'], 'rotation' => $rotation] + $stored);
            $this->phase(self::PROMOTED);
        }

        if ($rotation['phase'] === self::PROMOTED) {
            // A 404 counts as deleted; another failure is thrown with both secrets valid, and the next run deletes again.
            $this->guard($connection, $owner);
            $this->delete($client, (string) $rotation['old_id'], true);
            $rotation['phase'] = self::OLD_DELETED;
            $this->persist($connection, $owner, [], ['rotation' => $rotation] + $this->stored($this->connections->get($connection->id())));
            $this->phase(self::OLD_DELETED);
        }

        // Endpoints of this URL besides the current one hold no secret here; once swept, no cleanup is pending.
        $this->guard($connection, $owner);
        $current = $this->stored($this->connections->get($connection->id())) ?? $stored;
        $this->sweep($client, $connection, $owner, $target, [(string) $rotation['next_id']]);

        foreach (is_array($current['cleanup_ids'] ?? null) ? $current['cleanup_ids'] : [] as $owedId) {
            if ((string) $owedId !== (string) $rotation['next_id']) {
                $this->guard($connection, $owner);
                $this->delete($client, (string) $owedId, true);
            }
        }

        $rotation['phase'] = self::DONE;
        $this->persist($connection, $owner, ['webhook_secret_next' => null], ['rotation' => $rotation, 'rotated_at' => $this->clock->now()->format(DATE_ATOM)]
            + array_diff_key($current, ['cleanup_pending' => true, 'cleanup_tried_at' => true, 'cleanup_ids' => true]));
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
    private function sweep(EfakturaClient $client, Connection $connection, string $owner, string $url, array $keep): void
    {
        foreach ($client->get('webhooks')->data as $hook) {
            $id = is_array($hook) && is_scalar($hook['id'] ?? null) ? (string) $hook['id'] : '';

            if ($id !== '' && !in_array($id, $keep, true) && ($hook['url'] ?? null) === $url) {
                $this->guard($connection, $owner);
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
     * The credentials and the setting `webhook` in one write (the connection's lock is one transaction), only while
     * `$owner` still holds the lease.
     *
     * @param array<string, ?string> $credentials
     * @param array<string, mixed> $hook
     * @throws \LogicException `console_webhooks_lease_lost` when another run took the lease over; nothing is written
     */
    private function persist(Connection $connection, string $owner, array $credentials, array $hook): void
    {
        $this->connections->withLock($connection->id(), function (Connection $current) use ($owner, $credentials, $hook): void {
            $this->guard($current, $owner);

            if ($credentials !== []) {
                $this->connections->replaceCredentials($current->id(), $current->credentialsRevision(), $credentials);
                $current = $this->connections->get($current->id());
            }

            $this->connections->upsert(new ConnectionChange($current->provider(), $current->type(), $current->environment(), $current->accountKey(),
                $current->status(), array_replace($current->config(), [self::SETTING => $hook]), $current->configRevision(), $current->configKey()));
        });
    }

    /**
     * Confirms (and extends) the lease before a step, so a run whose lease was taken over neither calls efaktura.sk
     * nor writes again.
     *
     * @throws \LogicException `console_webhooks_lease_lost`
     */
    private function guard(Connection $connection, string $owner): void
    {
        if (!$this->leases->confirm('webhooks:' . $connection->id(), $owner, self::LEASE_SECONDS)) {
            throw new \LogicException('console_webhooks_lease_lost');
        }
    }

    private function phase(string $phase): void
    {
        if ($this->afterPhase !== null) {
            ($this->afterPhase)($phase);
        }
    }
}
