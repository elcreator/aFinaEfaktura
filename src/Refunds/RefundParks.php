<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryRecord;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFinaEfaktura\Delivery\RefundsSubscriber;

/**
 * How long a refund's delivery has waited for its invoice, read from the kernel's delivery: the package ends the wait
 * with a review (REFUND_NO_INVOICE) before the kernel's park deadline buries it as `parked_expired`.
 */
final class RefundParks
{
    public function __construct(private readonly ?DeliveryQueries $deliveries = null, private readonly ?Parking $parking = null)
    {
    }

    /** When the refund's delivery was parked in its current wait; null when it is not parked (or not run by the kernel). */
    public function since(string $connectionId, string $eventId): ?\DateTimeImmutable
    {
        return ($this->deliveries ?? new DeliveryQueries())->find(RefundsSubscriber::consumerId($connectionId), $eventId)?->park?->since;
    }

    /** The refund's delivery to the package's refunds consumer; null when the kernel has none. */
    public function delivery(string $connectionId, string $eventId): ?DeliveryRecord
    {
        return ($this->deliveries ?? new DeliveryQueries())->find(RefundsSubscriber::consumerId($connectionId), $eventId);
    }

    /**
     * Whether the delivery comes back to the refund by itself: parked, or due to run. A dead one (`PARKED_EXPIRED` after
     * the kernel's park limit), a cancelled, ignored or finished one, or none, runs only when a person runs it again.
     */
    public static function waits(?DeliveryRecord $delivery): bool
    {
        return in_array($delivery?->status, [DeliveryStatus::PARKED, DeliveryStatus::QUEUED, DeliveryStatus::RETRY, DeliveryStatus::RUNNING], true);
    }

    /**
     * Hours a refund may wait for its invoice: the setting, but never past the kernel's park limit of the consumer less
     * a day (the recheck runs at least every few hours), or half of a one-day limit.
     */
    public function limitHours(string $connectionId, int $reviewDays): int
    {
        $max = ($this->parking ?? new Parking())->maxDays(RefundsSubscriber::consumerId($connectionId));

        return max(1, min($reviewDays * 24, max($max * 24 - 24, $max * 12)));
    }
}
