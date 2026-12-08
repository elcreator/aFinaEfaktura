<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Console;

use Elcreator\aFina\Mappings\MappingException;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Mappings\MappingTransfer;
use Elcreator\aFinaEfaktura\Support\Lang;
use Illuminate\Console\Command;

/**
 * Imports an `efaktura:mappings:export` file into a connection. Every row is checked first; one invalid or repeated
 * row and nothing is written. Rows managed by config or hosting are left as they are and reported (exit code 1).
 */
class MappingsImportCommand extends Command
{
    protected $signature = 'efaktura:mappings:import {connection : Connection id or organisation id} {file : An export file} {--dry-run : Check and report, write nothing}';

    protected $description = 'Import efaktura.sk mappings into a connection from an export file.';

    public function handle(EfakturaConnections $connections, MappingTransfer $transfer): int
    {
        $connection = $connections->resolve((string) $this->argument('connection'));

        if (is_string($connection)) {
            $this->error($connection);

            return self::FAILURE;
        }

        $path = (string) $this->argument('file');
        $file = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        try {
            $plan = $transfer->plan($connection, is_array($file) ? $file : []);
        } catch (\InvalidArgumentException) {
            $this->error(Lang::get('console_mappings_file'));

            return self::FAILURE;
        }

        $this->table(['Domain', 'Key', 'Source', 'Status', 'Message'], array_map(static fn (array $row) => [$row['domain'], $row['key'], $row['source'], $row['status'], $row['message']], $plan));
        foreach ($transfer->unknownSources($connection, $plan) as $source) {
            $this->warn(Lang::get('console_mappings_source_unknown', ['source' => $source]));
        }

        $invalid = count(array_filter($plan, static fn (array $row) => $row['status'] === MappingTransfer::INVALID));
        $conflicts = count(array_filter($plan, static fn (array $row) => $row['status'] === MappingTransfer::CONFLICT));

        if ($invalid > 0) {
            $this->error(Lang::get('console_mappings_invalid', ['count' => $invalid]) . ' ' . Lang::get('console_mappings_import_refused'));

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->info(Lang::get('console_mappings_dry_run'));

            return $conflicts > 0 ? self::FAILURE : self::SUCCESS;
        }

        try {
            $written = $transfer->apply($connection, $plan, 'console');
        } catch (MappingException $e) {
            $this->error(Lang::get('console_mappings_changed', ['reason' => $e->getMessage()]));

            return self::FAILURE;
        }

        $this->info(Lang::get('console_mappings_written', ['count' => $written]));

        return $conflicts > 0 ? self::FAILURE : self::SUCCESS;
    }
}
