<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Delivery;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Exceptions\WaitingFor;
use Elcreator\aFinaEfaktura\Export\Capture;
use Elcreator\aFinaEfaktura\Export\InvoiceExporter;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Http\OutcomeMapper;
use Elcreator\aFinaEfaktura\Orders\OrderReader;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * What the two consumers of a connection do with an event (spec §4.1, §4.2, §10.3):
 *
 * - rule 1: an event the package published itself is acknowledged and nothing else;
 * - rule 2: a capture efaktura.sk is the provider of (an incoming payment efaktura.sk recorded, a later card) issues
 *   nothing and posts nothing back;
 * - the order is read through the order port, never from the event, and only an order of the configured
 *   `orders.commerce_source` (when set) is handled;
 * - a review is raised and the delivery acknowledged; every other error goes through OutcomeMapper.
 */
final class InvoiceDelivery
{
    public const SOURCE = 'afinaefaktura';

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly EfakturaClients $clients,
        private readonly OrderReader $orders,
        private readonly InvoiceExporter $exporter,
        private readonly OutcomeMapper $mapper,
        private readonly ReviewQueue $reviews,
        private readonly Settings $settings,
    ) {
    }

    /** `payments.v1`: a capture issues the invoice (`on_payment`) and is posted as a payment on it. */
    public function payment(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        if ($event->source === self::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'own_event']);
        }

        $connection = $this->connections->get($connectionId);

        try {
            $captures = Capture::fromEvent($event);

            if (($captures[0] ?? null)?->provider === 'efaktura') {
                return DeliveryOutcome::succeeded(['skipped' => 'efaktura_capture']);
            }

            if ($captures === []) {
                return DeliveryOutcome::succeeded(['skipped' => 'no_order']);
            }

            if (count($captures) === 1) {
                return DeliveryOutcome::succeeded($this->capture($connection, $captures[0]));
            }

            return $this->several($connection, $captures);
        } catch (\Throwable $e) {
            return $this->fail($connection, $e);
        }
    }

    /**
     * A payment of several orders: each order on its own, so one that waits or fails holds back none of the others.
     * An order that fails permanently gets a review on its own subject with the failure's code (durable and visible),
     * and the event still parks on the subjects of the waiting orders, including those parked on a review (held for
     * Peppol), so resolving that review resumes them; it fails permanently only when none is left waiting. A failure
     * that may pass retries the whole event. When it runs again, the orders already done are found by their references
     * and payments, without a write to efaktura.sk.
     *
     * @param list<Capture> $captures
     */
    private function several(Connection $connection, array $captures): DeliveryOutcome
    {
        $receipts = [];
        $waits = [];
        $retry = null;
        $permanent = null;

        foreach ($captures as $capture) {
            try {
                $receipts[] = $this->capture($connection, $capture);
            } catch (WaitingFor $e) {
                $waits[] = $e;
                $receipts[] = ['order_local_id' => $capture->orderLocalId, 'waiting' => $e->errorCode];
            } catch (ReviewRequired $e) {
                $settled = $this->reviews->settle($e, $connection);

                if ($settled->kind === DeliveryOutcome::PARKED) {
                    $order = ['source' => $capture->commerceSource, 'entity_type' => 'order', 'entity_id' => $capture->orderLocalId];
                    $waits[] = new WaitingFor($e->errorCode, $e->getMessage(),
                        [$order, ...array_map(static fn ($w) => is_array($w) ? $w : $w->toArray(), $settled->wakeOn)]);
                    $receipts[] = ['order_local_id' => $capture->orderLocalId, 'waiting' => $e->errorCode];

                    continue;
                }

                $receipts[] = ['order_local_id' => $capture->orderLocalId] + (array) $settled->receipt;
            } catch (\Throwable $e) {
                $outcome = $this->fail($connection, $e);

                if ($outcome->kind !== DeliveryOutcome::PERMANENT) {
                    $retry ??= $outcome;

                    continue;
                }

                $permanent ??= $outcome;
                $code = strtoupper((string) $outcome->code);
                $code = preg_match('~^[A-Z][A-Z0-9_]{2,63}$~', $code) === 1 ? $code : 'DELIVERY_FAILED';
                $item = $this->reviews->raise($connection->id(), $connection->environment(), $code,
                    ReviewQueue::subject('order:' . rawurlencode($capture->commerceSource) . ':' . rawurlencode($capture->orderLocalId)), ['order_id' => $capture->orderLocalId]);
                $receipts[] = ['order_local_id' => $capture->orderLocalId, 'failed' => $code, 'review_id' => $item->id];
            }
        }

        if ($retry !== null) {
            return $retry;
        }

        if ($waits !== []) {
            $wakeOn = array_values(array_unique(array_merge(...array_map(static fn (WaitingFor $w) => $w->wakeOn, $waits)), SORT_REGULAR));

            return $this->mapper->map(new WaitingFor($waits[0]->errorCode, implode(' ', array_map(static fn (WaitingFor $w) => $w->getMessage(), $waits)), $wakeOn));
        }

        return $permanent ?? DeliveryOutcome::succeeded(['orders' => $receipts]);
    }

    /** `orders.v1` (only under `on_status`): an order reaching one of `invoice.supply_statuses` issues its invoice. */
    public function order(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        if ($event->source === self::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'own_event']);
        }

        $connection = $this->connections->get($connectionId);

        if ((string) $this->settings->get($connection, 'invoice.trigger', InvoiceExporter::ON_PAYMENT) !== InvoiceExporter::ON_STATUS) {
            return DeliveryOutcome::succeeded(['skipped' => 'trigger']);
        }

        if ($event->source_entity_type !== 'order' || !$this->ourSource($connection, $event->source)) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_source']);
        }

        try {
            try {
                $triggerAt = Timestamp::parse($event->occurred_at);
                $triggerAt = $triggerAt === null ? null : \DateTimeImmutable::createFromInterface($triggerAt);
                if ($this->exporter->invoiced($connection, $event->source, $event->source_entity_id)) {
                    return DeliveryOutcome::succeeded($this->invoicedOrder($connection, $event->source, $event->source_entity_id, InvoiceExporter::ON_STATUS, null, $triggerAt));
                }

                $order = $this->orders->read($connection, $event->source_entity_id);
            } catch (OrderRefused $e) {
                // Most updates of a cancelled, deleted or unknown order are no invoice trigger at all.
                if (in_array($e->errorCode, [OrderRefused::ORDER_CANCELLED, OrderRefused::ORDER_DELETED, OrderRefused::ORDER_NOT_FOUND], true)) {
                    return DeliveryOutcome::succeeded(['skipped' => strtolower($e->errorCode)]);
                }

                throw $e;
            }

            if ($order->source !== $event->source) {
                return DeliveryOutcome::succeeded(['skipped' => 'other_source']);
            }

            if (!$this->orders->supplied($connection, $order)) {
                return DeliveryOutcome::succeeded(['skipped' => 'status']);
            }

            return DeliveryOutcome::succeeded($this->exporter->export($connection, $order, $this->clients->forConnection($connection), InvoiceExporter::ON_STATUS, null, $triggerAt));
        } catch (\Throwable $e) {
            return $this->fail($connection, $e);
        }
    }

    /** @return array<string, mixed> */
    private function capture(Connection $connection, Capture $capture): array
    {
        if (!$this->ourSource($connection, $capture->commerceSource)) {
            return ['skipped' => 'other_source', 'order_local_id' => $capture->orderLocalId];
        }

        if ($this->exporter->invoiced($connection, $capture->commerceSource, $capture->orderLocalId)) {
            return $this->invoicedOrder($connection, $capture->commerceSource, $capture->orderLocalId, InvoiceExporter::ON_PAYMENT, $capture, null);
        }

        $order = $this->orders->read($connection, $capture->orderLocalId);

        // The order port takes no source: an order of another shop with the same id is not this order.
        if ($order->source !== $capture->commerceSource) {
            return ['skipped' => 'other_source', 'order_local_id' => $capture->orderLocalId];
        }

        return $this->exporter->export($connection, $order, $this->clients->forConnection($connection), InvoiceExporter::ON_PAYMENT, $capture);
    }

    /**
     * An order that has an invoice, or a create that may have landed, goes around the order's filters: read whatever
     * its state, and the exporter's hold gate holds a cancelled or deleted order before any send or payment. An order
     * that cannot be read is recovered from its create intent alone.
     *
     * @return array<string, mixed>
     * @throws OrderRefused the order's own refusal, when there is no invoice to keep
     */
    private function invoicedOrder(Connection $connection, string $source, string $localId, string $trigger, ?Capture $capture, ?\DateTimeImmutable $triggerAt): array
    {
        $client = $this->clients->forConnection($connection);
        $earlier = $this->exporter->earlierCreate($connection, $source, $localId);

        // Any refusal of the order (unknown, no source, another environment) is recovered from the intent alone.
        try {
            $order = $this->orders->readAny($connection, $localId);
        } catch (OrderRefused $e) {
            if ($earlier !== null) {
                $this->exporter->recoverFromIntent($connection, $earlier, $client, 'unreadable', $e->errorCode); // returns only when proven absent
            }

            throw $e;
        }

        if ($order->source !== $source) {
            if ($earlier !== null) {
                $this->exporter->recoverFromIntent($connection, $earlier, $client, 'unreadable', OrderRefused::ORDER_NOT_FOUND);
            }

            return ['skipped' => 'other_source', 'order_local_id' => $localId];
        }

        return $this->exporter->export($connection, $order, $client, $trigger, $capture, $triggerAt, $this->orders->state($connection, $order));
    }

    private function ourSource(Connection $connection, string $source): bool
    {
        $configured = trim((string) $this->settings->get($connection, 'orders.commerce_source', ''));

        return $configured === '' || $configured === $source;
    }

    private function fail(Connection $connection, \Throwable $e): DeliveryOutcome
    {
        if ($e instanceof ReviewRequired) {
            return $this->reviews->settle($e, $connection);
        }

        return $this->mapper->map($e, fn (): bool => $this->clients->forConnection($connection)->ping());
    }
}
