<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Delivery\DeliveryException;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryRecord;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFinaEfaktura\Delivery\RefundsSubscriber;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;

/**
 * How long a refund's delivery has waited for its invoice, read from the kernel's delivery: the package ends the wait
 * with a review (REFUND_NO_INVOICE) before the kernel's park deadline buries it as `parked_expired`.
 */
final class RefundParks
{
    /** Hours after a confirmation in which rerunConfirmed() looks at its delivery: far longer than any worker run. */
    public const RERUN_HOURS = 48;

    public function __construct(private readonly ?DeliveryQueries $deliveries = null, private readonly ?Parking $parking = null,
        private readonly ?DeliveryOperations $operations = null)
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

    /** Whether the kernel can hold a delivery while a decision about it is stored (aFina 0.1.86). */
    public static function canHold(): bool
    {
        return method_exists(Parking::class, 'hold') && method_exists(Parking::class, 'wakeHeld');
    }

    /**
     * The refund's delivery, locked until the caller's transaction ends; null when the kernel has none. Only with
     * canHold(), and as the transaction's last lock: every row of the package is written before it (ACC-13h).
     */
    public function hold(string $connectionId, string $eventId): ?DeliveryRecord
    {
        return ($this->parking ?? new Parking())->hold(RefundsSubscriber::consumerId($connectionId), $eventId);
    }

    /** Runs the held delivery again; one that is queued or waits for a retry comes back by itself and is left alone. */
    public function wakeHeld(DeliveryRecord $delivery): void
    {
        ($this->parking ?? new Parking())->wakeHeld($delivery);
    }

    /**
     * Queues the delivery again when the kernel's worker buried it as `parked_expired` after the confirmation's check
     * but before the review closed: nothing else would wake it (ACC-13c). Only for a kernel without canHold(), and for
     * deliveries buried before the kernel had it (rerunConfirmed()).
     */
    public function rerunIfExpired(string $connectionId, string $eventId, string $actor, string $reason): bool
    {
        $delivery = $this->delivery($connectionId, $eventId);

        if ($delivery === null || $delivery->status !== DeliveryStatus::DEAD || $delivery->errorCode !== 'PARKED_EXPIRED') {
            return false;
        }

        try {
            return ($this->operations ?? new DeliveryOperations())->retryNow($delivery->id, $actor, $reason);
        } catch (DeliveryException) {
            // Run or closed by someone else in between: not ours to undo.
            return false;
        }
    }

    /**
     * Queues again each refund delivery the kernel buried as `PARKED_EXPIRED` while parked on its REFUND_MIXED_RATES
     * review that was then closed with a confirmation: the worker held it `running` when the review closed, and finished
     * its earlier park past the deadline (ACC-13c). efaktura:poll runs it every minute over the confirmations of the
     * last RERUN_HOURS. A delivery that expired waiting for anything else, or that someone cancelled, is left alone.
     * With canHold() it only finds those confirmed before the kernel's update: a held delivery gets its run.
     *
     * @return int deliveries queued again
     */
    public function rerunConfirmed(RefundAllocations $allocations, \DateTimeImmutable $now, string $actor, string $reason): int
    {
        $queued = 0;

        foreach ($allocations->confirmedSince($now->modify('-' . self::RERUN_HOURS . ' hours')) as $row) {
            $delivery = $this->delivery($row->connection_id, $row->event_id);

            if ($delivery?->park?->code === ReviewRequired::REFUND_MIXED_RATES
                && $this->rerunIfExpired($row->connection_id, $row->event_id, $actor, $reason)) {
                $queued++;
            }
        }

        return $queued;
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
