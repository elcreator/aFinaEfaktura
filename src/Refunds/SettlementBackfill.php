<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryFilter;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryRecord;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaEfaktura\Delivery\RefundsSubscriber;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;

/**
 * Settles the refund credit notes recorded before the package named their refund (ACC-12ef-b), as the redelivery of
 * their `PaymentRefunded` would (CreditNoteIssuer::settleCorrection()), without sending anything to efaktura.sk. The
 * event is found among the refunds consumer's deliveries by the part's ref, the key of the credit note's row.
 */
final class SettlementBackfill
{
    /** aFina holds no readable refund event of the credit note. */
    public const EVENT_MISSING = 'event_missing';
    /** The event names no aFina refund: another source, or a narrower minimisation policy. */
    public const NO_REFUND_ID = 'no_refund_id';
    /** The consumer's view of the event has no `refunded_at`, and a delivery record does not tell when it occurred. */
    public const REFUND_DAY_UNKNOWN = 'refund_day_unknown';

    public function __construct(
        private readonly CreditNotes $notes,
        private readonly CreditNoteIssuer $issuer,
        private readonly DocumentQueries $documents = new DocumentQueries(),
        private readonly DeliveryQueries $deliveries = new DeliveryQueries(),
        private readonly CreditCorrections $corrections = new CreditCorrections(),
    ) {
    }

    public function supported(): bool
    {
        return $this->corrections->settles();
    }

    /**
     * Every refund credit note whose correction is issued and has no settlement; with `$apply` each is settled.
     *
     * @return list<array{credit_note: CreditNote, refund_id: ?string, settlement_id: ?string, reason: ?string}> `reason`:
     *         why it stays `settlement_due`, one of the constants or aFina's refusal (told only when applied)
     */
    public function run(Connection $connection, bool $apply): array
    {
        $open = [];

        foreach ($this->notes->issuedForRefunds($connection) as $row) {
            $correction = $this->correction($connection, $row);

            if ($correction?->status === CorrectionRecord::ISSUED && $correction->settlements === []) {
                $open[$row->refundRef] = [$row, $correction->id];
            }
        }

        $parts = $open === [] ? [] : $this->parts($connection, $open);
        $report = [];

        // Not by key: PHP turns a numeric ref into an int.
        foreach ($open as [$row, $correctionId]) {
            [$part, $dayKnown] = $parts[$row->refundRef] ?? [null, false];
            $reason = match (true) {
                $part === null => self::EVENT_MISSING,
                $part->refundId === null => self::NO_REFUND_ID,
                !$dayKnown => self::REFUND_DAY_UNKNOWN,
                default => null,
            };
            $settled = $apply && $reason === null ? $this->issuer->settleCorrection($connection, $part, $row, $correctionId) : [];
            $report[] = ['credit_note' => $row, 'refund_id' => $part?->refundId, 'settlement_id' => $settled['settlement_id'] ?? null, 'reason' => $reason ?? $settled['settlement'] ?? null];
        }

        return $report;
    }

    /** By the invoice the credit note's document corrects: the order's reference may name a newer invoice by now. */
    private function correction(Connection $connection, CreditNote $row): ?CorrectionRecord
    {
        foreach ($this->documents->find((string) $row->documentId)?->linksOf(DocumentLink::DOCUMENT) ?? [] as $link) {
            if ($link->relation === 'corrects' && ($found = $this->corrections->find($connection, $row, $link->id)) !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The refund parts of the wanted refs. Of the events of one fact, one that names its refund wins, and among those
     * one that tells the refund's day. Reads every refund delivery of the connection.
     *
     * @param array<array-key, mixed> $wanted by ref
     * @return array<array-key, array{0: RefundPart, 1: bool}> by ref, with whether the event tells the refund's day
     */
    public function parts(Connection $connection, array $wanted): array
    {
        $filter = new DeliveryFilter(RefundsSubscriber::consumerId($connection->id()), eventType: 'PaymentRefunded', withPayload: true);
        $found = [];

        for ($offset = 0; ; $offset += DeliveryQueries::MAX_LIMIT) {
            $page = $this->deliveries->list($filter, DeliveryQueries::MAX_LIMIT, $offset);

            foreach ($page as $delivery) {
                foreach (self::partsOf($delivery) as $part) {
                    $candidate = [$part, self::refundedAt($delivery) !== null];

                    if (isset($wanted[$part->ref]) && (!isset($found[$part->ref]) || self::rank(...$candidate) > self::rank(...$found[$part->ref]))) {
                        $found[$part->ref] = $candidate;
                    }
                }
            }

            if (count($page) < DeliveryQueries::MAX_LIMIT) {
                return $found;
            }
        }
    }

    private static function rank(RefundPart $part, bool $dayKnown): int
    {
        return ($part->refundId === null ? 0 : 2) + (int) $dayKnown;
    }

    /** @return list<RefundPart> none when the event cannot be read */
    private static function partsOf(DeliveryRecord $delivery): array
    {
        if ($delivery->payload === null) {
            return [];
        }

        // The record has no envelope times: `refunded_at` is the only one a part may be settled by.
        $at = self::refundedAt($delivery) ?? Timestamp::format($delivery->createdAt ?? new \DateTimeImmutable('@0'));

        try {
            return RefundPart::fromEvent(new IntegrationEvent($delivery->eventId, $delivery->eventType, 1, $delivery->source, $delivery->entityType,
                $delivery->entityId, null, $at, $at, $delivery->eventId, null, $delivery->payload));
        } catch (OrderRefused|InvalidEventException|\InvalidArgumentException) {
            return [];
        }
    }

    private static function refundedAt(DeliveryRecord $delivery): ?string
    {
        $at = $delivery->payload['refunded_at'] ?? null;

        return is_string($at) && Timestamp::parse($at) !== null ? $at : null;
    }
}
