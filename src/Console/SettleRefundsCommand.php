<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Console;

use Elcreator\aFina\Events\Money;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Refunds\SettlementBackfill;
use Elcreator\aFinaEfaktura\Support\Lang;
use Illuminate\Console\Command;

/**
 * One-off: settles in aFina the refund credit notes of a connection recorded before the package did so itself
 * (SettlementBackfill). A dry run without `--apply`; never calls efaktura.sk.
 */
class SettleRefundsCommand extends Command
{
    protected $signature = 'efaktura:refunds:settle {connection : Connection id or efaktura.sk organisation id}'
        . ' {--apply : Settle them; without it they are only listed}';

    protected $description = 'Settle in aFina the refund credit notes recorded without their refund (dry run by default).';

    public function handle(EfakturaConnections $connections, SettlementBackfill $backfill): int
    {
        $connection = $connections->resolve((string) $this->argument('connection'));

        if (is_string($connection) || !$backfill->supported()) {
            $this->error(is_string($connection) ? $connection : Lang::get('console_settle_unsupported'));

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $settled = $left = 0;

        foreach ($backfill->run($connection, $apply) as $line) {
            $row = $line['credit_note'];
            $line['reason'] === null ? $settled++ : $left++;
            $this->line(Lang::get($line['reason'] !== null ? 'console_settle_left' : ($apply ? 'console_settle_settled' : 'console_settle_would'), [
                'number' => $row->creditNote?->label() ?? $row->refundRef,
                'amount' => (new Money($row->amountMinor, $row->currency))->toDecimalString() . ' ' . $row->currency,
                'refund' => (string) $line['refund_id'],
                'reason' => (string) $line['reason'],
            ]));
        }

        $this->line(Lang::get($apply ? 'console_settle_done' : 'console_settle_dry', ['settled' => $settled, 'left' => $left]));

        return self::SUCCESS;
    }
}
