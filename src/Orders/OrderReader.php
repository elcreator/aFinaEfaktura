<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Orders;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * Reads the order of a delivery through the kernel's order port, never from the event (spec §10.3 step 1, §26.2),
 * and refuses what must not be invoiced: a deleted or cancelled order (`orders.cancelled_statuses`, the shop's own
 * codes) or one of another environment than the connection.
 */
final class OrderReader
{
    /**
     * The order type within its shop of every order the K45 order port gives (the kernel's own: `DocumentLink::order`,
     * Finance's checkout payments): Finance records and K44 links of other types with the same local id are not this order.
     */
    public const TYPE = 'order';

    /** @param \Closure(): ?OrderProviderInterface $port the bound order port, null without an order source */
    public function __construct(private readonly \Closure $port, private readonly Settings $settings)
    {
    }

    /**
     * The order as the port gives it, unchecked (for routing before the connection is known).
     *
     * @throws OrderRefused ORDER_SOURCE_MISSING, ORDER_NOT_FOUND
     */
    public function snapshot(string $localId): OrderSnapshot
    {
        $port = ($this->port)() ?? throw new OrderRefused(OrderRefused::ORDER_SOURCE_MISSING, 'No order source is bound to the aFina order port; the order cannot be read.');

        try {
            return $port->get($localId);
        } catch (NotFoundException) {
            throw new OrderRefused(OrderRefused::ORDER_NOT_FOUND, "The order source does not know order {$localId}.");
        }
    }

    /** @throws OrderRefused */
    public function read(Connection $connection, string $localId): OrderSnapshot
    {
        $order = $this->snapshot($localId);

        if ($order->deleted) {
            throw new OrderRefused(OrderRefused::ORDER_DELETED, "Order {$localId} is deleted in the shop; no invoice is issued.");
        }

        if ($this->cancelled($connection, $order)) {
            throw new OrderRefused(OrderRefused::ORDER_CANCELLED, "Order {$localId} has a cancelled status ({$order->status}); no invoice is issued.");
        }

        if ($order->environment !== $connection->environment()) {
            throw new OrderRefused(OrderRefused::ORDER_ENVIRONMENT_MISMATCH, "Order {$localId} is a {$order->environment} order and the efaktura.sk connection is {$connection->environment()}.");
        }

        return $order;
    }

    /**
     * The order for the recovery of a create that may have landed: deleted and cancelled orders too, as their invoice
     * may exist (state() says why it is held); only an order of another environment is refused.
     *
     * @throws OrderRefused ORDER_SOURCE_MISSING, ORDER_NOT_FOUND, ORDER_ENVIRONMENT_MISMATCH
     */
    public function readAny(Connection $connection, string $localId): OrderSnapshot
    {
        $order = $this->snapshot($localId);

        if ($order->environment !== $connection->environment()) {
            throw new OrderRefused(OrderRefused::ORDER_ENVIRONMENT_MISMATCH, "Order {$localId} is a {$order->environment} order and the efaktura.sk connection is {$connection->environment()}.");
        }

        return $order;
    }

    /** @return list<string> `deleted` or `cancelled` when the order may no longer be invoiced, else none */
    public function state(Connection $connection, OrderSnapshot $order): array
    {
        return $order->deleted ? ['deleted'] : ($this->cancelled($connection, $order) ? ['cancelled'] : []);
    }

    /** Whether the order's status is one of the connection's `invoice.supply_statuses`, compared as text. */
    public function supplied(Connection $connection, OrderSnapshot $order): bool
    {
        return self::listed((array) $this->settings->get($connection, 'invoice.supply_statuses', []), $order->status);
    }

    private function cancelled(Connection $connection, OrderSnapshot $order): bool
    {
        return $this->cancelledStatus($connection, $order->source, $order->status);
    }

    /** Whether a status of an order source means a cancelled order, by the settings as they are now. */
    public function cancelledStatus(Connection $connection, string $source, int $status): bool
    {
        return self::listed($this->codes($connection, 'orders.cancelled_statuses', $source), $status);
    }

    /**
     * Whether the shop itself says that money came for the order, or is on its way (`orders.paid_statuses`): a payment
     * a manager marked by hand need not be in Finance.
     */
    public function paid(Connection $connection, OrderSnapshot $order): bool
    {
        return self::listed($this->codes($connection, 'orders.paid_statuses', $order->source), $order->paymentStatus);
    }

    /**
     * The codes of a setting that is a list for every order source, or a map of order source => list: the same number
     * means something else in another shop, so the defaults name their source.
     *
     * @return array<array-key, mixed>
     */
    private function codes(Connection $connection, string $key, string $source): array
    {
        $codes = (array) $this->settings->get($connection, $key, []);

        return array_is_list($codes) ? $codes : (array) ($codes[$source] ?? []);
    }

    /** @param array<array-key, mixed> $codes */
    private static function listed(array $codes, int $status): bool
    {
        return in_array((string) $status, array_map(static fn ($c) => is_scalar($c) ? trim((string) $c) : '', $codes), true);
    }
}
