<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Export;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\NotTheIssuer;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Http\Redactor;
use Elcreator\aFinaEfaktura\Orders\OrderReader;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Routing\Router;
use Elcreator\aFinaEfaktura\Support\Clock;
use Illuminate\Container\Container;

/**
 * The `manual` trigger (spec §10.1) shared by `efaktura:invoice` and the MCP tool `efaktura.invoice.issue`: issues the
 * invoice of one order in its routed connection and sends it through Peppol when Peppol is expected. Safe to run
 * again: an issued invoice is found by its reference, and a create in doubt is recovered before anything is sent
 * again. The operation keys are the exporter's, so both entry points share one idempotency. An order aFina gave to
 * another service is refused.
 *
 * issue() answers a plain array with a `status`: `issued`, `skipped`, `review`, `failed` or `ambiguous`.
 */
final class ManualInvoice
{
    public const ISSUED = 'issued';
    public const SKIPPED = 'skipped';
    public const REVIEW = 'review';
    public const FAILED = 'failed';
    public const AMBIGUOUS = 'ambiguous';

    public function __construct(
        private readonly OrderReader $orders,
        private readonly Router $router,
        private readonly ConnectionRepository $connections,
        private readonly EfakturaClients $clients,
        private readonly InvoiceExporter $exporter,
        private readonly ReviewQueue $reviews,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param string $actor `console:<id>`, `manager:<id>` or `mcp:<id>`, kept in the log
     * @param string|null $reason why it is issued by hand; null when the person gave none
     * @return array<string, mixed>
     */
    public function issue(string $localId, string $actor, ?string $reason): array
    {
        $connection = null;

        try {
            // A create in doubt is found by the order id before the order is read: an order the source no longer gives
            // is still recovered from its intent (source and connection as stored), as deliveries do.
            $earlier = $this->exporter->earlierCreatesFor($localId);

            if (count($earlier) > 1) {
                return ['status' => self::AMBIGUOUS, 'count' => count($earlier)];
            }

            if ($earlier !== []) {
                $connection = $this->connections->get($earlier[0]->connectionId);
                $this->log($localId, $connection->id(), $actor, $reason);
                $receipt = $this->exporter->exportInvoiced($connection, $this->orders, $earlier[0]->commerceSource, $localId, $this->clients->forConnection($connection),
                    InvoiceExporter::MANUAL, null, $this->clock->now(), $actor);
            } else {
                $snapshot = $this->orders->snapshot($localId);
                $route = $this->router->route($snapshot);
                $connection = $this->connections->get($route->connectionId);
                $client = $this->clients->forConnection($connection);

                // An order with an invoice goes around the order's filters, as deliveries do.
                if ($this->exporter->invoiced($connection, $snapshot->source, $localId)) {
                    $this->log($localId, $connection->id(), $actor, $reason);
                    $receipt = $this->exporter->exportInvoiced($connection, $this->orders, $snapshot->source, $localId, $client, InvoiceExporter::MANUAL, null, $this->clock->now(), $actor);
                } else {
                    $order = $this->orders->read($connection, $localId);
                    $this->log($localId, $connection->id(), $actor, $reason);
                    $receipt = $this->exporter->export($connection, $order, $client, InvoiceExporter::MANUAL, null, $this->clock->now(), actor: $actor);
                }
            }
        } catch (ReviewRequired $e) {
            $connection !== null && $this->reviews->settle($e, $connection);

            return ['status' => self::REVIEW, 'code' => $e->errorCode, 'message' => $e->getMessage()];
        } catch (NotTheIssuer $e) {
            // An operator gives the order to another service in aFina, not here.
            return ['status' => self::FAILED, 'message' => $e->getMessage(), 'remedy' => $e->remedy()];
        } catch (EfakturaException $e) {
            return ['status' => self::FAILED, 'message' => $e->deliveryReason(), 'remedy' => $e->remedy()];
        }

        if (isset($receipt['skipped'])) {
            return ['status' => self::SKIPPED, 'reason' => (string) $receipt['skipped']];
        }

        return ['status' => self::ISSUED, 'number' => $receipt['number'], 'invoice_id' => $receipt['invoice_id'], 'document_id' => $receipt['document_id']];
    }

    private function log(string $order, string $connectionId, string $actor, ?string $reason): void
    {
        $app = Container::getInstance();

        if ($app->bound('log')) {
            $app->make('log')->info('aFinaEfaktura: invoice issued by hand', [
                'order' => $order,
                'connection' => $connectionId,
                'actor_id' => $actor,
                'reason' => $reason === null || trim($reason) === '' ? null : Redactor::text(trim($reason), [], 500),
            ]);
        }
    }
}
