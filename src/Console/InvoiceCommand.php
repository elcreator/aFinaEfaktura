<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Console;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Export\InvoiceExporter;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Orders\OrderReader;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Routing\Router;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Lang;
use Illuminate\Console\Command;
use Illuminate\Container\Container;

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
        $connection = null;

        try {
            // A create in doubt is found by the order id before the order is read: an order the source no longer gives
            // is still recovered from its intent (source and connection as stored), as deliveries do.
            $earlier = $exporter->earlierCreatesFor($localId);

            if (count($earlier) > 1) {
                $this->error(Lang::get('console_invoice_ambiguous', ['order' => $localId, 'count' => count($earlier)]));

                return self::FAILURE;
            }

            if ($earlier !== []) {
                $connection = $connections->get($earlier[0]->connectionId);
                $this->log($localId, $connection->id(), $reason);
                $receipt = $exporter->exportInvoiced($connection, $orders, $earlier[0]->commerceSource, $localId, $clients->forConnection($connection),
                    InvoiceExporter::MANUAL, null, $clock->now());
            } else {
                $snapshot = $orders->snapshot($localId);
                $route = $router->route($snapshot);
                $connection = $connections->get($route->connectionId);
                $client = $clients->forConnection($connection);

                // An order with an invoice goes around the order's filters, as deliveries do.
                if ($exporter->invoiced($connection, $snapshot->source, $localId)) {
                    $this->log($localId, $connection->id(), $reason);
                    $receipt = $exporter->exportInvoiced($connection, $orders, $snapshot->source, $localId, $client, InvoiceExporter::MANUAL, null, $clock->now());
                } else {
                    $order = $orders->read($connection, $localId);
                    $this->log($localId, $connection->id(), $reason);
                    $receipt = $exporter->export($connection, $order, $client, InvoiceExporter::MANUAL, null, $clock->now());
                }
            }
        } catch (ReviewRequired $e) {
            $connection !== null && $reviews->settle($e, $connection);
            $this->error(Lang::get('console_invoice_review', ['code' => $e->errorCode, 'message' => $e->getMessage()]));

            return self::FAILURE;
        } catch (EfakturaException $e) {
            $this->error($e->deliveryReason());
            $remedy = $e->remedy();

            if ($remedy !== null) {
                $this->line(Lang::get($remedy));
            }

            return self::FAILURE;
        }

        if (isset($receipt['skipped'])) {
            $this->warn(Lang::get('console_invoice_skipped', ['reason' => (string) $receipt['skipped']]));

            return self::FAILURE;
        }

        $this->info(Lang::get('console_invoice_issued', ['number' => $receipt['number'], 'id' => $receipt['invoice_id'], 'document' => $receipt['document_id']]));

        return self::SUCCESS;
    }

    private function log(string $order, string $connectionId, string $reason): void
    {
        $app = Container::getInstance();

        if ($app->bound('log')) {
            $app->make('log')->info('aFinaEfaktura: invoice issued by hand', ['order' => $order, 'connection' => $connectionId, 'reason' => $reason]);
        }
    }
}
