<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Console;

use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Inbound\InboundQueue;
use Elcreator\aFinaEfaktura\Inbound\Poller;
use Elcreator\aFinaEfaktura\Inbound\PollRequests;
use Elcreator\aFinaEfaktura\Issuer\AnswerWatch;
use Elcreator\aFinaEfaktura\Support\Lang;
use Elcreator\aFinaEfaktura\Support\Settings;
use Illuminate\Console\Command;

/**
 * The scheduler tick (every minute through the CMS scheduler): queues the job `efaktura.poll` for each usable
 * connection polled on this site that has a status read or an event list read due (spec §16.2). `--now` queues it
 * whatever is due; `{connection}` (id or organisation id) limits it to one. It also has aFina decide undecided orders
 * again when what the package answers about them changed (AnswerWatch).
 */
class PollCommand extends Command
{
    protected $signature = 'efaktura:poll {connection? : Connection id or efaktura.sk organisation id} {--now : Poll even when nothing is due}';

    protected $description = 'Queue the efaktura.sk status poll of connections that have something due.';

    public function handle(EfakturaConnections $connections, Poller $poller, InboundQueue $queue, Settings $settings, ?AnswerWatch $answers = null): int
    {
        if (!(bool) $settings->get(null, 'enabled', true)) {
            return self::SUCCESS;
        }

        $name = $this->argument('connection');

        try {
            $queued = (new PollRequests($connections, $poller, $queue))->queue(is_string($name) ? $name : null, (bool) $this->option('now'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line(Lang::get('console_poll_queued', ['count' => $queued]));
        $answers?->refresh();

        return self::SUCCESS;
    }
}
