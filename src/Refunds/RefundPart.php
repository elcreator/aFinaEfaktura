<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFact;
use Elcreator\aFina\Events\Payments\PaymentLine;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Export\Capture;

/**
 * The part of one `PaymentRefunded` that returns money of one order (spec §13.1):
 *
 * - `ref`: what the credit note is keyed by: the refund's fact id, else the event id; several orders of one refund
 *   get one part each, the ref extended by the order (as Capture does). Two refunds of the same amount on the same day
 *   have their own facts, so two credit notes; a redelivery has the same ref, so none more;
 * - `paymentId`: the Finance payment the refund returns money of (the K44 `refund` link), else the provider reference;
 * - `lines`: the order lines the refund names (aFina sends none yet: KR-50);
 * - `cancellation`: no refund at all but the whole invoice of a cancelled order nobody paid (SentInvoiceCredits), keyed
 *   by that invoice; no payment is named;
 * - `refundId`: aFina's refund row (`refund_id` of a Finance refund), which settles the credit note in aFina's
 *   correction ledger; null when the event does not name one (another source, a narrower minimisation policy).
 */
final readonly class RefundPart
{
    /** @param list<PaymentLine> $lines */
    public function __construct(
        public string $commerceSource,
        public string $orderLocalId,
        public Money $money,
        public \DateTimeImmutable $refundedAt,
        public string $ref,
        public ?string $paymentId,
        public string $eventId,
        public array $lines = [],
        public bool $cancellation = false,
        public ?string $refundId = null,
    ) {
    }

    /**
     * @return list<self>
     * @throws OrderRefused MINIMISATION_POLICY_MISSING, PAYMENT_ALLOCATION_UNKNOWN
     */
    public static function fromEvent(IntegrationEvent $event): array
    {
        foreach (['currency', 'amount_minor', 'allocations'] as $member) {
            if (!array_key_exists($member, $event->payload)) {
                throw new OrderRefused(OrderRefused::MINIMISATION_POLICY_MISSING, "The consumer's view of the refund lacks {$member}; its minimisation policy is narrower than the package needs.");
            }
        }

        $fact = PaymentFact::fromEvent($event, lenient: true);
        $raw = is_array($event->payload['allocations']) ? count($event->payload['allocations']) : -1;

        if ($raw !== count($fact->allocations)) {
            throw new OrderRefused(OrderRefused::MINIMISATION_POLICY_MISSING, "The consumer's view of the refund has {$raw} allocations, " . count($fact->allocations)
                . ' of them complete; its minimisation policy is narrower than the package needs.');
        }

        $finance = $event->source === 'afina' && $event->source_entity_type === 'payment' ? $event->source_entity_id : null;
        $ref = $fact->factId ?? 'event-' . $event->event_id;
        $at = is_string($fact->details['refunded_at'] ?? null) ? $fact->details['refunded_at'] : $event->occurred_at;
        $refundedAt = Timestamp::parse($at) ?? Timestamp::parse($event->occurred_at) ?? new \DateTimeImmutable($event->occurred_at);
        $count = count($fact->allocations);
        $refundId = $fact->details['refund_id'] ?? null;
        $refundId = $finance !== null && is_string($refundId) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:\-]{0,190}$/D', $refundId) === 1 ? $refundId : null;
        $parts = [];

        foreach ($fact->allocations as $allocation) {
            $amount = $allocation->amountMinor ?? ($count === 1 ? $fact->amountMinor : null);

            if ($amount === null || $amount <= 0) {
                throw new OrderRefused(OrderRefused::PAYMENT_ALLOCATION_UNKNOWN, "The refund returns money of {$count} orders without saying how much each; the amount of order {$allocation->orderLocalId} is unknown.");
            }

            $parts[] = new self(
                $allocation->commerceSource,
                $allocation->orderLocalId,
                new Money($amount, $fact->currency),
                \DateTimeImmutable::createFromInterface($refundedAt),
                Capture::ref($count === 1 ? rawurlencode($ref)
                    : rawurlencode($ref) . ':' . rawurlencode($allocation->commerceSource) . ':' . rawurlencode($allocation->orderLocalId)),
                $finance ?? (is_string($fact->details['payment_id'] ?? null) ? $fact->details['payment_id'] : null) ?? $fact->providerRef,
                $event->event_id,
                // Lines name order lines, not orders: only a refund of one order can use them.
                $count === 1 ? $fact->lines : [],
                refundId: $refundId,
            );
        }

        return $parts;
    }
}
