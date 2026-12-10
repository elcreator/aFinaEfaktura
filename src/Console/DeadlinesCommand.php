<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Console;

use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Deadlines\DeadlineWatcher;
use Elcreator\aFinaEfaktura\Support\Lang;
use Elcreator\aFinaEfaktura\Support\Settings;
use Illuminate\Console\Command;

/**
 * The hourly deadline watch (spec §14.3) of every connection, or of `{connection}`: database only, no efaktura.sk call.
 */
class DeadlinesCommand extends Command
{
    protected $signature = 'efaktura:deadlines {connection? : Connection id or efaktura.sk organisation id}';

    protected $description = 'Raise the efaktura.sk deadline reviews that are due.';

    public function handle(EfakturaConnections $connections, DeadlineWatcher $watcher, Settings $settings): int
    {
        if (!(bool) $settings->get(null, 'enabled', true)) {
            return self::SUCCESS;
        }

        $name = $this->argument('connection');

        if (is_string($name) && $name !== '') {
            $one = $connections->resolve($name);

            if (is_string($one)) {
                $this->error($one);

                return self::FAILURE;
            }

            $list = [$one];
        } else {
            $list = $connections->all();
        }

        $raised = 0;

        foreach ($list as $connection) {
            $report = $watcher->run($connection);
            $raised += array_sum(array_diff_key($report, ['backfilled' => 0, 'met' => 0, 'void' => 0, 'rejected' => 0]));
        }

        $this->line(Lang::get('console_deadlines_done', ['connections' => count($list), 'raised' => $raised]));

        return self::SUCCESS;
    }
}
