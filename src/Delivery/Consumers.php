<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Delivery;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFinaEfaktura\Support\Settings;
use Illuminate\Contracts\Config\Repository;

/**
 * Registers the consumers of every efaktura.sk connection that is not disabled, in every process, with the
 * connection's environment (aFina delivers a test event to test consumers only):
 *
 * - `payments.v1` and `refunds.v1` always;
 * - `orders.v1` always: the trigger `on_status` (§10.1) and cancelled orders (§13.3).
 *
 * A connection that is not usable yet keeps its events: the delivery waits (inactive) until it is fixed. Each
 * consumer gets the allowlist of spec §26.2 unless the site configured a policy for its id.
 */
final class Consumers
{
    public const PAYMENTS_ALLOW = [
        // Whole, so an empty list (a payment of no order) stays in the view; its members name no person.
        '/allocations', '/amount_minor', '/currency',
        '/ledger_kind', '/method_code', '/provider', '/provider_ref', '/fact_id', '/captured_at', '/payment_id', '/environment',
    ];
    // `refund_id`: aFina's refund row, which settles the refund's credit note in aFina's correction ledger (ACC-12).
    public const REFUNDS_ALLOW = [...self::PAYMENTS_ALLOW, '/refund_of', '/lines', '/refunded_at', '/refund_id'];
    public const ORDERS_ALLOW = ['/status', '/payment_status', '/environment', '/deleted'];

    /** @param \Closure(): InvoiceDelivery $delivery */
    public function __construct(private readonly Settings $settings, private readonly \Closure $delivery)
    {
    }

    /**
     * @param list<Connection> $connections the package's connections
     * @return list<string> the consumer ids registered
     */
    public function register(SubscriptionRegistry $registry, Repository $config, array $connections): array
    {
        $ids = [];

        foreach ($connections as $connection) {
            if ($connection->status() === 'disabled') {
                continue;
            }

            $payments = new PaymentsSubscriber($connection->id(), $this->delivery);
            self::allow($config, $payments->id(), self::PAYMENTS_ALLOW);
            $registry->register($payments, $connection->id(), $connection->environment());
            $ids[] = $payments->id();

            $refunds = new RefundsSubscriber($connection->id(), $this->delivery);
            self::allow($config, $refunds->id(), self::REFUNDS_ALLOW);
            $registry->register($refunds, $connection->id(), $connection->environment());
            $ids[] = $refunds->id();

            $orders = new OrdersSubscriber($connection->id(), $this->delivery);
            self::allow($config, $orders->id(), self::ORDERS_ALLOW);
            $registry->register($orders, $connection->id(), $connection->environment());
            $ids[] = $orders->id();
        }

        return $ids;
    }

    /**
     * Whether the site's own policy keeps `/refund_id` from the refunds consumer, or masks it: no credit note of a refund
     * is then settled in aFina. Read as aFina's Minimiser applies it; false while the site has none (allow() installs ours).
     */
    public static function refundIdHidden(Repository $config, string $connectionId): bool
    {
        $policy = ((array) $config->get('cms.settings.aFina.minimisation.recipients', []))[RefundsSubscriber::consumerId($connectionId)] ?? null;

        if (!is_array($policy) || ($policy['mode'] ?? null) === Minimiser::FULL) {
            return false;
        }

        $names = static fn (string $list): bool => array_intersect(['/refund_id', '/*'], (array) ($policy[$list] ?? [])) !== [];

        return ($policy['mode'] ?? null) !== Minimiser::ALLOWLIST || !$names('allow') || $names('mask');
    }

    /**
     * Installs the allowlist for the consumer unless the site has one. The whole map is written: consumer ids hold
     * slashes and dots, which config keys would split.
     *
     * @param list<string> $allow
     */
    private static function allow(Repository $config, string $consumerId, array $allow): void
    {
        $recipients = (array) $config->get('cms.settings.aFina.minimisation.recipients', []);

        if (!isset($recipients[$consumerId])) {
            $recipients[$consumerId] = ['mode' => Minimiser::ALLOWLIST, 'allow' => $allow, 'mask' => []];
            $config->set('cms.settings.aFina.minimisation.recipients', $recipients);
        }
    }
}
