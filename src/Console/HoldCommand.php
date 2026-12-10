<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Console;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Peppol\NoRecipientActions;
use Elcreator\aFinaEfaktura\Support\Lang;
use Illuminate\Console\Command;

/**
 * The operator's action on a buyer outside Peppol (spec §14.4): re-check the buyer, issue and send anyway, or deliver
 * on an alternative path with the buyer's consent. The parked delivery runs again once the review is closed; an order
 * without one (manual trigger) is issued by `efaktura:invoice`, which follows the decision.
 */
class HoldCommand extends Command
{
    protected $signature = 'efaktura:hold {review : Id of the open PEPPOL_NO_RECIPIENT review}'
        . ' {action : recheck, send_anyway or alternative}'
        . ' {--reason= : Why (kept with the review)}'
        . ' {--actor=console:cli : Who decides (manager:<id>, mcp:<id> or console:<id>)}'
        . ' {--channel= : alternative: email, post, portal, in_person or other}'
        . ' {--basis= : alternative: how the buyer consented: written, email, contract, terms, implied or other}'
        . ' {--consent-on= : alternative: the day the buyer consented, YYYY-MM-DD}';

    protected $description = 'Decide on an efaktura.sk invoice held because the buyer is not registered in Peppol.';

    public function handle(NoRecipientActions $actions): int
    {
        try {
            $done = $actions->act((int) $this->argument('review'), (string) $this->argument('action'), (string) $this->option('actor'), (string) $this->option('reason'), [
                'channel' => (string) $this->option('channel'),
                'basis' => (string) $this->option('basis'),
                'consent_on' => (string) $this->option('consent-on'),
            ]);
        } catch (\InvalidArgumentException|\LogicException|ConnectionException|EfakturaException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line(Lang::get('console_hold_' . $done['action'] . '_' . $done['outcome'], ['review' => $done['review_id']]));

        return self::SUCCESS;
    }
}
