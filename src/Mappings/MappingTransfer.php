<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Mappings;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mappings\MappingValue;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Support\Lang;
use Elcreator\aFinaEfaktura\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Export, import and check of a connection's `efaktura.*` mappings (spec §8.2). Mapping values hold no secrets.
 *
 * - export(): every live mapping, through the kernel's pages to the last cursor;
 * - plan(): each row of an export file checked (domain, key, value) and compared with what is stored: create,
 *   update, unchanged, conflict (managed by config or hosting) or invalid; a repeated row is invalid;
 * - apply(): writes the create and update rows in one transaction, only when no row is invalid, with the stored
 *   revision, so a mapping changed since plan() rolls everything back;
 * - check(): every stored mapping checked like an imported one.
 */
final class MappingTransfer
{
    public const FORMAT = 'afinaefaktura.mappings';
    public const VERSION = 1;

    public const CREATE = 'create';
    public const UPDATE = 'update';
    public const UNCHANGED = 'unchanged';
    public const CONFLICT = 'conflict';
    public const INVALID = 'invalid';
    public const VALID = 'valid';

    public function __construct(private readonly MappingRepository $mappings, private readonly Settings $settings, private readonly int $pageSize = 500)
    {
    }

    /**
     * @param list<string>|null $domains null: every efaktura.sk domain
     * @return array{format: string, version: int, environment: string, organization_id: ?string, mappings: list<array<string, mixed>>}
     */
    public function export(Connection $connection, ?array $domains = null): array
    {
        $rows = [];

        foreach ($this->stored($connection, $domains) as $mapping) {
            $rows[] = ['domain' => $mapping->domain, 'key' => $mapping->sourceKey, 'value' => $mapping->value] + ($mapping->source === '' ? [] : ['source' => $mapping->source]);
        }

        return ['format' => self::FORMAT, 'version' => self::VERSION, 'environment' => $connection->environment(),
            'organization_id' => EfakturaConnections::organizationId($connection), 'mappings' => $rows];
    }

    /**
     * @param array<string, mixed> $file a decoded export
     * @return list<array{domain: string, key: string, source: string, value: mixed, status: string, message: string, revision: ?int}>
     * @throws \InvalidArgumentException when the file is not an export of this package
     */
    public function plan(Connection $connection, array $file): array
    {
        if (($file['format'] ?? null) !== self::FORMAT || ($file['version'] ?? null) !== self::VERSION || !is_array($file['mappings'] ?? null) || !array_is_list($file['mappings'])) {
            throw new \InvalidArgumentException('Not a mapping export of aFinaEfaktura.');
        }

        $domains = MappingDomains::forConnection($connection, $this->settings);
        $plan = [];
        $seen = [];

        foreach ($file['mappings'] as $i => $row) {
            $domain = is_array($row) && is_string($row['domain'] ?? null) ? $row['domain'] : '';
            $key = is_array($row) && is_string($row['key'] ?? null) ? $row['key'] : '';
            $rawSource = is_array($row) ? ($row['source'] ?? null) : null;
            $source = is_string($rawSource) ? $rawSource : '';
            $value = is_array($row) ? ($row['value'] ?? null) : null;
            $entry = ['domain' => $domain, 'key' => $key, 'source' => $source, 'value' => $value, 'status' => self::INVALID, 'message' => '', 'revision' => null];

            // A malformed source must not fall back to the connection-wide scope.
            if (!self::validSource($rawSource)) {
                $plan[] = ['message' => Lang::get('console_mappings_source_invalid', ['row' => $i])] + $entry;

                continue;
            }

            if (isset($seen["{$domain}\n{$key}\n{$source}"])) {
                $plan[] = ['message' => Lang::get('console_mappings_repeated', ['row' => $i, 'mapping' => "{$domain} {$key}"])] + $entry;

                continue;
            }

            $seen["{$domain}\n{$key}\n{$source}"] = true;
            $check = $domains->check($domain, $key, $value);

            if (!$check->ok) {
                $plan[] = ['message' => $check->message] + $entry;

                continue;
            }

            $accepted = MappingDomains::accepted($check, $value);
            $current = $this->mappings->getExact(new MappingQuery($domain, $key, $connection->id(), $connection->environment(), $source));
            $entry['value'] = $accepted;
            $entry['revision'] = $current?->revision;
            $entry['status'] = match (true) {
                $current === null => self::CREATE,
                $current->managedBy !== 'local' => self::CONFLICT,
                $current->tombstone => self::CREATE,
                $current->value == $accepted => self::UNCHANGED,
                default => self::UPDATE,
            };
            $entry['message'] = $entry['status'] === self::CONFLICT ? Lang::get('console_mappings_managed', ['by' => $current->managedBy]) : '';
            $plan[] = $entry;
        }

        return $plan;
    }

    /**
     * The sources of the plan that no stored mapping of the connection uses yet. aFina does not list the order sources
     * a site has (EKR-36), so a well-formed source cannot be checked; such a source is only worth a warning.
     *
     * @param list<array<string, mixed>> $plan
     * @return list<string>
     */
    public function unknownSources(Connection $connection, array $plan): array
    {
        $known = [];

        foreach ($this->stored($connection, null) as $mapping) {
            $known[$mapping->source] = true;
        }

        $sources = array_unique(array_map(static fn (array $row) => (string) ($row['source'] ?? ''), $plan));

        return array_values(array_filter($sources, static fn (string $source) => $source !== '' && !isset($known[$source])));
    }

    /** Absent or empty for connection-wide; else an order source as aFina keeps it (up to 64 characters, no spaces). */
    public static function validSource(mixed $source): bool
    {
        return $source === null || $source === '' || (is_string($source) && preg_match('~^[A-Za-z0-9][A-Za-z0-9_.:\-]{0,63}$~', $source) === 1);
    }

    /**
     * Writes the plan's create and update rows; nothing at all when a row is invalid or one write fails.
     *
     * @param list<array<string, mixed>> $plan
     * @return int rows written
     * @throws \Elcreator\aFina\Mappings\MappingException when a mapping changed since plan(); nothing is written
     */
    public function apply(Connection $connection, array $plan, string $actorId): int
    {
        if (array_filter($plan, static fn (array $row) => $row['status'] === self::INVALID) !== []) {
            return 0;
        }

        return DB::connection()->transaction(function () use ($connection, $plan, $actorId) {
            $written = 0;

            foreach ($plan as $row) {
                if (!in_array($row['status'], [self::CREATE, self::UPDATE], true)) {
                    continue;
                }

                $this->mappings->put(new MappingChange($row['domain'], $row['key'], $row['value'], $connection->id(), $connection->environment(), $row['source'], $row['revision'],
                    metadata: ['saved_by' => $actorId, 'reason' => 'efaktura:mappings:import']));
                $written++;
            }

            return $written;
        });
    }

    /** @return list<array{domain: string, key: string, source: string, status: string, message: string}> every stored mapping with its verdict */
    public function check(Connection $connection): array
    {
        $domains = MappingDomains::forConnection($connection, $this->settings);
        $rows = [];

        foreach ($this->stored($connection, null) as $mapping) {
            $check = $domains->check($mapping->domain, $mapping->sourceKey, $mapping->value);
            $rows[] = ['domain' => $mapping->domain, 'key' => $mapping->sourceKey, 'source' => $mapping->source, 'status' => $check->ok ? self::VALID : self::INVALID, 'message' => $check->message];
        }

        return $rows;
    }

    /**
     * @param list<string>|null $domains
     * @return \Generator<int, MappingValue>
     */
    private function stored(Connection $connection, ?array $domains): \Generator
    {
        $cursor = null;

        do {
            $page = $this->mappings->page($connection->id(), $connection->environment(), $this->pageSize, $domains ?? MappingDomains::ALL, $cursor);

            yield from $page->items;

            $cursor = $page->nextCursor;
        } while ($cursor !== null);
    }
}
