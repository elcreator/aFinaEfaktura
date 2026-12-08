<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Console;

use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Mappings\MappingTransfer;
use Elcreator\aFinaEfaktura\Support\Lang;
use Illuminate\Console\Command;

/**
 * Checks every `efaktura.*` mapping of a connection. The kernel stores mapping values of a package connection
 * unchecked (EKR-14), so this is where broken ones show up before a delivery meets them.
 */
class MappingsCheckCommand extends Command
{
    protected $signature = 'efaktura:mappings:check {connection : Connection id or organisation id}';

    protected $description = 'Check the efaktura.sk mappings of a connection; exits with 1 when one is not valid.';

    public function handle(EfakturaConnections $connections, MappingTransfer $transfer): int
    {
        $connection = $connections->resolve((string) $this->argument('connection'));

        if (is_string($connection)) {
            $this->error($connection);

            return self::FAILURE;
        }

        $rows = $transfer->check($connection);
        $invalid = array_values(array_filter($rows, static fn (array $row) => $row['status'] === MappingTransfer::INVALID));

        if ($invalid === []) {
            $this->info(Lang::get('console_mappings_valid', ['count' => count($rows)]));

            return self::SUCCESS;
        }

        $this->table(['Domain', 'Key', 'Source', 'Problem'], array_map(static fn (array $row) => [$row['domain'], $row['key'], $row['source'], $row['message']], $invalid));
        $this->error(Lang::get('console_mappings_invalid', ['count' => count($invalid)]));

        return self::FAILURE;
    }
}
