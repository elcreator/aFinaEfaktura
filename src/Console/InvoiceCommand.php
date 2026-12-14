<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Console;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaEfaktura\Export\InvoiceExporter;
use Elcreator\aFinaEfaktura\Export\ManualInvoice;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Orders\OrderReader;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Routing\Router;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Lang;
use Illuminate\Console\Command;

/**
 * The `manual` trigger (spec §10.1): issues the invoice of one order in its routed connection, records it in K44 and
 * sends it through Peppol when Peppol is expected. Safe to run again: an issued invoice is found by its reference,
 * and a create in doubt is recovered before anything is sent again.
 */
class InvoiceCommand extends Command
{
    protected $signature = 'efaktura:invoice {order : Local id of the order} {--reason= : Why the invoice is issued by hand (logged)}';

    protected $description = 'Issue the efaktura.sk invoice of an order now (the manual trigger).';

    public function handle(OrderReader $orders, Router $router, ConnectionRepository $connections, EfakturaClients $clients, InvoiceExporter $exporter, ReviewQueue $reviews, Clock $clock): int
    {
        $reason = trim((string) $this->option('reason'));

        if ($reason === '') {
            $this->error(Lang::get('console_invoice_reason'));

            return self::FAILURE;
        }

        $localId = (string) $this->argument('order');
        $result = (new ManualInvoice($orders, $router, $connections, $clients, $exporter, $reviews, $clock))->issue($localId, 'console:cli', $reason);

        switch ($result['status']) {
            case ManualInvoice::AMBIGUOUS:
                $this->error(Lang::get('console_invoice_ambiguous', ['order' => $localId, 'count' => $result['count']]));

                return self::FAILURE;
            case ManualInvoice::REVIEW:
                $this->error(Lang::get('console_invoice_review', ['code' => $result['code'], 'message' => $result['message']]));

                return self::FAILURE;
            case ManualInvoice::FAILED:
                $this->error($result['message']);

                if ($result['remedy'] !== null) {
                    $this->line(Lang::get($result['remedy']));
                }

                return self::FAILURE;
            case ManualInvoice::SKIPPED:
                $this->warn(Lang::get('console_invoice_skipped', ['reason' => $result['reason']]));

                return self::FAILURE;
        }

        $this->info(Lang::get('console_invoice_issued', ['number' => $result['number'], 'id' => $result['invoice_id'], 'document' => $result['document_id']]));

        return self::SUCCESS;
    }
}
