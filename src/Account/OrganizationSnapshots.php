<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Account;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Exceptions\ClientError;
use Elcreator\aFinaEfaktura\Exceptions\NotFound;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Elcreator\aFinaEfaktura\Quota\ConnectionFlags;
use Illuminate\Support\Facades\DB;

/**
 * The organisation snapshot of a connection (spec §5.4): what `GET /v1/agent/organizations` (a list in `data`,
 * A.72) and `GET /v1/agent/organizations/{id}` (a plain object with `peppol_status`, A.64) say about the
 * organisation, so the check and later cards need not ask again.
 *
 * - Field names are not published (A.38, U): each field is read only when present, under the names listed in
 *   FIELDS; docs/efaktura-api-notes.md records what the fake assumes.
 * - Stored as the undeclared setting `organization`, which the kernel keeps on every owner save and config sync.
 *   It is written under the connection's row lock with the status read there, and only when it changed: each
 *   write raises `config_revision`, which makes a settings form opened before it conflict. The time of the last
 *   read is a connection flag, so a read that changed nothing writes nothing to the connection.
 * - Only company data is kept (ids, name, country, Peppol state, plan): nothing about the user who connected.
 */
final class OrganizationSnapshots
{
    public const SETTING = 'organization';

    /** The lock rows of a bind (environment, organisation). */
    public const LOCKS = 'efaktura_organization_locks';

    /** Snapshot key => names the answer may use for it. */
    public const FIELDS = [
        'id' => ['id', 'org_id', 'organization_id'],
        'name' => ['name', 'company_name'],
        'ico' => ['ico', 'company_id', 'companyId'],
        'dic' => ['dic', 'tax_id', 'taxId'],
        'ic_dph' => ['ic_dph', 'icDph', 'vat_id', 'vatId'],
        'country' => ['country', 'country_code'],
        'plan' => ['plan', 'subscription_plan'],
    ];

    /** Peppol states → what they mean for sending (spec §5.4; values beyond the seed's are U). */
    public const PEPPOL_ACTIVE = 'active';
    public const PEPPOL_SEND_ONLY = 'send_only';
    public const PEPPOL_PENDING = 'pending';
    public const PEPPOL_INACTIVE = 'inactive';
    public const PEPPOL_UNKNOWN = 'unknown';

    private const ACTIVE_STATES = ['enrolled', 'active', 'registered'];
    private const PENDING_STATES = ['pending', 'enrolling', 'in_progress', 'processing'];

    public function __construct(private readonly ConnectionRepository $connections, private readonly ConnectionFlags $flags)
    {
    }

    /** @return array<string, mixed>|null the stored snapshot, null before the first read */
    public static function stored(Connection $connection): ?array
    {
        $organization = $connection->config()[self::SETTING] ?? null;

        return is_array($organization) ? $organization : null;
    }

    /**
     * The organisation's record, from its list row and `organizations/{id}`. A detail endpoint that is not served
     * (404, 405) leaves the list row alone.
     *
     * @param array<string, mixed>|null $listRow the organisation's row of `GET organizations`
     * @return array<string, mixed>
     */
    public function read(EfakturaClient $client, string $organizationId, ?array $listRow = null): array
    {
        $detail = [];

        try {
            $detail = $client->get('/v1/agent/organizations/' . rawurlencode($organizationId))->data;
        } catch (NotFound) {
            // Not served for this organisation: the list row is all there is.
        } catch (ClientError $e) {
            if ($e->httpStatus !== 405) {
                throw $e;
            }
        }

        return self::parse(array_replace($listRow ?? [], is_array($detail) && !array_is_list($detail) ? $detail : []), $organizationId);
    }

    /**
     * The snapshot of an answer: known fields only, scalars only.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function parse(array $row, ?string $organizationId = null): array
    {
        $out = [];

        foreach (self::FIELDS as $key => $names) {
            foreach ($names as $name) {
                $value = $row[$name] ?? null;

                if (is_string($value) && trim($value) !== '' || is_int($value)) {
                    $out[$key] = mb_substr(trim((string) $value), 0, 200);

                    break;
                }
            }
        }

        $out['id'] ??= $organizationId;
        $peppol = self::peppol($row['peppol_status'] ?? $row['peppol'] ?? null);

        if ($peppol !== null) {
            $out['peppol'] = $peppol;
        }

        return array_filter($out, static fn ($v) => $v !== null);
    }

    /**
     * The organisation's Peppol state: a string or an object with `status`, `participant_id` and the provider that
     * holds reception (`held_by`, A.65). Null when the answer has none.
     *
     * @return array{status: string, participant_id?: string, held_by?: string}|null
     */
    public static function peppol(mixed $value): ?array
    {
        if (is_string($value) && trim($value) !== '') {
            return ['status' => strtolower(trim($value))];
        }

        if (!is_array($value) || !is_string($value['status'] ?? null) || trim($value['status']) === '') {
            return null;
        }

        $out = ['status' => strtolower(trim($value['status']))];
        $participant = $value['participant_id'] ?? $value['participantId'] ?? null;
        $held = $value['held_by'] ?? ($value['reception']['held_by'] ?? null);

        if (is_string($participant) && preg_match('~^\d{4}:[A-Za-z0-9]{1,40}$~', $participant) === 1) {
            $out['participant_id'] = $participant;
        }

        if (is_array($held)) {
            $out['held_by'] = is_string($held['provider'] ?? null) ? mb_substr($held['provider'], 0, 64) : 'other';
        }

        return $out;
    }

    /** What the stored Peppol state means for sending: one of the PEPPOL_* constants. */
    public static function peppolState(?array $snapshot): string
    {
        $status = $snapshot['peppol']['status'] ?? null;

        return match (true) {
            !is_string($status) => self::PEPPOL_UNKNOWN,
            $status === 'send_only' || isset($snapshot['peppol']['held_by']) => self::PEPPOL_SEND_ONLY,
            in_array($status, self::ACTIVE_STATES, true) => self::PEPPOL_ACTIVE,
            in_array($status, self::PENDING_STATES, true) => self::PEPPOL_PENDING,
            default => self::PEPPOL_INACTIVE,
        };
    }

    /** DIČ without spaces, or null. */
    public static function dic(?array $snapshot): ?string
    {
        $dic = $snapshot['dic'] ?? null;

        return is_string($dic) && $dic !== '' ? (string) preg_replace('~\s+~', '', $dic) : null;
    }

    /**
     * Stores the snapshot and, for an OAuth connection that has no organisation yet, binds the organisation (a
     * field bound after connect). One write under the row lock, and none when nothing changed. An organisation
     * stored already is never replaced here.
     *
     * The organisation's lock row is held first, and the other connections are looked at again under it: of two
     * checks at once, the second finds the first's organisation and stores nothing.
     *
     * @param array<string, mixed> $snapshot
     *
     * @throws OrganizationTaken when another connection of the environment has the organisation
     */
    public function store(Connection $connection, array $snapshot, ?string $bind = null): Connection
    {
        $organization = EfakturaConnections::organizationId($this->connections->get($connection->id())) ?? $bind;
        $write = fn (): Connection => $this->write($connection, $snapshot, $bind);

        $stored = $organization === null ? $write() : DB::connection()->transaction(function () use ($connection, $organization, $write): Connection {
            // Locking reads only before the look at the others: under REPEATABLE READ a plain read would fix the snapshot.
            // The row is locked before any insert, since on InnoDB an insert that finds it takes a shared lock first and
            // two such checks deadlock on the upgrade.
            $key = ['environment' => $connection->environment(), 'organization_id' => $organization];
            $lock = static fn () => DB::table(self::LOCKS)->where($key)->lockForUpdate()->first();

            if ($lock() === null) {
                DB::table(self::LOCKS)->insertOrIgnore($key);
                $lock();
            }

            return $write();
        }, 3);

        $this->flags->set($connection->id(), ConnectionFlags::ORGANIZATION_SYNCED);

        return $stored;
    }

    /** @param array<string, mixed> $snapshot */
    private function write(Connection $connection, array $snapshot, ?string $bind): Connection
    {
        return $this->connections->withLock($connection->id(), function (Connection $current) use ($snapshot, $bind): Connection {
            $organization = EfakturaConnections::organizationId($current) ?? $bind;
            $others = $organization === null ? [] : (new EfakturaConnections($this->connections))->sharing($current, $organization);

            if ($others !== []) {
                throw new OrganizationTaken($organization, $others[0]->id());
            }

            $config = $current->config();

            if (($config[self::SETTING] ?? null) !== $snapshot) {
                $config[self::SETTING] = $snapshot;
            }

            if ($bind !== null && EfakturaConnections::organizationId($current) === null) {
                $config['organization_id'] = $bind;
            }

            if ($config === $current->config()) {
                return $current;
            }

            return $this->connections->upsert(new ConnectionChange(
                $current->provider(),
                $current->type(),
                $current->environment(),
                $current->accountKey(),
                $current->status(),
                $config,
                $current->configRevision(),
                $current->configKey(),
            ));
        });
    }

    public function syncedAt(Connection $connection): ?\DateTimeImmutable
    {
        return $this->flags->at($connection->id(), ConnectionFlags::ORGANIZATION_SYNCED);
    }
}
