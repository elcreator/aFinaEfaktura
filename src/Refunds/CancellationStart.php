<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Invoice\InvoiceIssuer;
use Elcreator\aFinaEfaktura\Orders\OrderReader;
use Elcreator\aFinaEfaktura\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * Whether an order was cancelled after the package began to act on cancellations itself, by storno or credit note (the
 * time its migration stored in `efaktura_starts`). An older cancellation is a person's: aFina does not tell when an order was cancelled,
 * and an order event proves nothing, as an order cancelled long ago can be edited today. So it is new only when
 *
 * - the order itself was created after the start, or
 * - the package saw it not cancelled after the start (`seen_open` on its reference: when, and in which status).
 *
 * A status added to `orders.cancelled_statuses` later counts from when that was noticed (CancelledStatusStarts): in the two
 * proofs the later of the two times stands for the start. Until it is noticed nothing is proven.
 *
 * Anything else, also a start that is not stored, is not known to be new: ask, never act.
 */
final class CancellationStart
{
    public const TABLE = 'efaktura_starts';
    public const NAME = 'order_cancellations';

    /** The review reason of a cancellation that is not known to be new. */
    public const REASON = 'cancelled_before_update';

    public function __construct(
        private readonly OrderReferences $references,
        private readonly OrderReader $orders,
        private readonly InvoiceIssuer $issuer,
        private readonly Clock $clock,
        private readonly CancelledStatusStarts $statuses,
        private readonly ?string $db = null,
    ) {
    }

    /** Whether the cancellation of the order (as just read) is proven to be newer than the start of its status. */
    public function isNew(Connection $connection, OrderSnapshot $order): bool
    {
        $start = $this->at();
        $start = $start === null ? null : $this->statuses->of($connection, $order->source, $order->status, $start);

        return $start !== null && $this->after($connection, $order, $start);
    }

    /**
     * Keeps on the order's reference that it is not cancelled now. Nothing for a cancelled or deleted order, one
     * without an invoice, or when a later cancellation in any status is proven to be new already.
     */
    public function seenOpen(Connection $connection, OrderSnapshot $order): void
    {
        if ($this->orders->state($connection, $order) !== [] || ($start = $this->at()) === null
            || $this->after($connection, $order, $this->statuses->latest($connection, $order->source, $start))) {
            return;
        }

        $this->references->update($connection, $order->source, $order->localId,
            ['seen_open' => ['at' => $this->clock->now()->format(DATE_ATOM), 'status' => $order->status]]);
    }

    /** The start in UTC, null when none is stored. */
    public function at(): ?\DateTimeImmutable
    {
        $at = DB::connection($this->db)->table(self::TABLE)->where('name', self::NAME)->value('started_at');

        return is_string($at) && $at !== '' ? new \DateTimeImmutable($at, new \DateTimeZone('UTC')) : null;
    }

    private function after(Connection $connection, OrderSnapshot $order, \DateTimeImmutable $start): bool
    {
        return $this->createdAfter($connection, $order, $start) || $this->seenOpenAfter($connection, $order, $start);
    }

    private function createdAfter(Connection $connection, OrderSnapshot $order, \DateTimeImmutable $start): bool
    {
        $created = self::time($order->createdAt);

        if ($created === null || $created <= $start->getTimestamp()) {
            return false;
        }

        // aFina gives an order stored without a creation time the current one: it cannot be younger than its invoice.
        $invoiced = $this->issuer->intent($connection, $order)?->attemptAt;

        return $invoiced !== null && $created <= $invoiced->getTimestamp();
    }

    private function seenOpenAfter(Connection $connection, OrderSnapshot $order, \DateTimeImmutable $start): bool
    {
        $seen = $this->references->metadata($connection, $order)['seen_open'] ?? null;
        $at = is_array($seen) ? self::time($seen['at'] ?? null) : null;

        // The status then must be no cancelled one by today's settings: `orders.cancelled_statuses` may have been set since.
        return $at !== null && $at > $start->getTimestamp() && is_int($seen['status'] ?? null)
            && !$this->orders->cancelledStatus($connection, $order->source, $seen['status']);
    }

    /** Unix time of a timestamp that names its zone; without one it may be hours off and proves nothing. */
    private static function time(mixed $value): ?int
    {
        if (!is_string($value) || preg_match('~^\d{4}-\d\d-\d\d[T ]\d\d:\d\d.*(?:Z|[+-]\d\d:?\d\d)$~', $value) !== 1) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }
}
