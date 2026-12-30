<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Review\ReviewItem;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Locks;
use Illuminate\Support\Facades\DB;

/**
 * Splits the CREDIT_NOTE_BLOCKED reviews raised before ACC-13b2 on the whole order, which its blocked refunds shared and
 * which named only the last of them. efaktura:poll runs it every minute: a blocked refund is not delivered again, and a
 * worker still on the earlier version may raise one after the migrations ran.
 *
 * - Each such item, open or closed, moves to the refund it names, with its id. A closed one answers for that refund; when
 *   nothing tells which of several it named, it stays on the order and answers for none.
 * - Every other blocked refund of the order whose credit note is still awaited gets a review of its own, once.
 *
 * Once all are moved, an order has no such item left and is not looked at again. One order is one transaction under its lock:
 * stopped, it is done whole at the next run; two runs ask once.
 */
final class BlockedReviews
{
    private const CODE = ReviewRequired::CREDIT_NOTE_BLOCKED;

    public function __construct(
        private readonly ReviewQueue $reviews,
        private readonly CreditNotes $notes,
        private readonly CreditNoteIssuer $issuer,
        private readonly SettlementBackfill $refunds,
        private readonly ConnectionRepository $connections,
        private readonly DocumentQueries $documents = new DocumentQueries(),
        private readonly CorrectionQueries $queries = new CorrectionQueries(),
        private readonly CreditCorrections $corrections = new CreditCorrections(),
    ) {
    }

    /** @return int the reviews raised */
    public function split(): int
    {
        $items = $this->reviews->onOrders(self::CODE);

        if ($items === []) {
            return 0;
        }

        $connections = [];
        $raised = 0;

        foreach ($this->connections->list(aFinaEfakturaServiceProvider::PROVIDER) as $connection) {
            $connections[$connection->id()] = $connection;
        }

        foreach ($items as $item) {
            $connection = $connections[$item->connectionId] ?? null;

            if ($connection === null) {
                continue;
            }

            try {
                $raised += $this->order($connection, $item);
            } catch (\Throwable $e) {
                // One order never stops the poll or the others; the next run tries it again.
                try {
                    report($e);
                } catch (\Throwable) {
                }
            }
        }

        return $raised;
    }

    private function order(Connection $connection, ReviewItem $item): int
    {
        foreach ($this->notes->rows($connection, (string) ($item->details['invoice_id'] ?? '')) as $row) {
            if (BuyerPayload::subjectKeyFor($row->commerceSource, $row->orderLocalId) === $item->subjectKey) {
                return DB::connection()->transaction(function () use ($connection, $item, $row): int {
                    Locks::hold(DB::connection(), 'blocked-reviews/' . $connection->id() . '/' . $item->subjectKey);

                    return $this->locked($connection, $item->subjectKey, $this->notes->rows($connection, $row->invoiceId, [$row->commerceSource, $row->orderLocalId]));
                });
            }
        }

        return 0;
    }

    /** @param list<CreditNote> $rows the order's */
    private function locked(Connection $connection, string $subject, array $rows): int
    {
        // Read again under the lock: another run may have moved them.
        $items = $this->reviews->history($connection->id(), self::CODE, $subject);

        if ($items === []) {
            return 0;
        }

        $rows = array_filter($rows, static fn (CreditNote $row): bool => !str_starts_with($row->refundRef, SentInvoiceCredits::REF_PREFIX)
            && BuyerPayload::subjectKeyFor($row->commerceSource, $row->orderLocalId) === $subject);

        foreach ($items as $item) {
            $row = $this->named($connection, $item, $rows);

            if ($row === null) {
                continue;
            }

            $own = CreditNoteIssuer::rowSubject($row);

            // Its delivery stopped before told() and raised the refund's own review since: that one is the question.
            if ($item->isOpen() && $this->reviews->raised($connection->id(), self::CODE, $own)) {
                $this->supersede($item);
            }

            if (!$this->reviews->rekey($item, $own)) {
                // A worker still on the earlier version raised it for another refund: undone, and read again at the next run.
                throw new \RuntimeException("Review item {$item->id} was raised again while it was moved to its refund.");
            }
        }

        return $this->ask($connection, $rows);
    }

    /**
     * Raises the review of each blocked row that has none, open or closed, and whose credit note is still awaited.
     *
     * @param array<CreditNote> $rows
     */
    private function ask(Connection $connection, array $rows): int
    {
        $asked = [];

        foreach ($rows as $row) {
            // One with its code kept is told by its delivery.
            if ($row->status !== CreditNotes::BLOCKED || $row->creditNote !== null || $row->blockedCode !== null
                || $this->reviews->raised($connection->id(), self::CODE, CreditNoteIssuer::rowSubject($row))) {
                continue;
            }

            $correction = $this->correction($connection, $row);

            if ($correction === null || $correction->status === CorrectionRecord::PENDING) {
                $asked[$row->refundRef] = [$row, $correction];
            }
        }

        $parts = $asked === [] ? [] : $this->refunds->parts($connection, $asked);

        foreach ($asked as [$row, $correction]) {
            [$part, $dayKnown] = $parts[$row->refundRef] ?? [null, false];
            // The row's code is cleared once told; aFina keeps it in lower case.
            $code = $correction?->blockedCode === null ? null : strtoupper($correction->blockedCode);
            $this->reviews->raise($connection->id(), $connection->environment(), self::CODE, CreditNoteIssuer::rowSubject($row),
                $this->issuer->blockedDetails($connection, $row, $code, $correction?->id, $part, $dayKnown));
        }

        return count($asked);
    }

    /**
     * The refund the item names: by its correction, else (aFina held none) the blocked row of its invoice and amount
     * without one, of several the one of the item's refund or payment. When several stay, a closed item names none: it
     * would take a refund for answered that may not be, so each is asked about. An open item is a question in any case: it
     * goes to the last one without a review, and the others get theirs.
     *
     * @param array<CreditNote> $rows
     */
    private function named(Connection $connection, ReviewItem $item, array $rows): ?CreditNote
    {
        $id = $item->details['correction_id'] ?? null;
        $correction = is_string($id) ? $this->queries->find($id) : null;

        if ($correction !== null) {
            foreach ($rows as $row) {
                if ($correction->source === CreditCorrections::SOURCE && $correction->key === CreditCorrections::key($connection, $row)) {
                    return $row;
                }
            }

            return null;
        }

        $alike = [];

        foreach ($rows as $row) {
            if ($row->status === CreditNotes::BLOCKED && $row->invoiceId === ($item->details['invoice_id'] ?? null) && $row->amountMinor === ($item->details['amount_minor'] ?? null)
                && $this->correction($connection, $row) === null) {
                $alike[$row->refundRef] = $row;
            }
        }

        if (count($alike) > 1) {
            $parts = $this->refunds->parts($connection, $alike);

            foreach (['refund_id' => 'refundId', 'payment_id' => 'paymentId'] as $detail => $property) {
                $same = array_filter($alike, static fn (CreditNote $row): bool => isset($item->details[$detail]) && ($parts[$row->refundRef][0] ?? null)?->{$property} === $item->details[$detail]);
                $alike = $same === [] ? $alike : $same;
            }
        }

        if (count($alike) > 1 && !$item->isOpen()) {
            return null;
        }

        $unasked = array_filter($alike, fn (CreditNote $row): bool => !$this->reviews->raised($connection->id(), self::CODE, CreditNoteIssuer::rowSubject($row)));
        $alike = $unasked === [] ? $alike : $unasked;

        return $alike === [] ? null : end($alike);
    }

    /** The row's correction, on the K44 document of its own invoice. */
    private function correction(Connection $connection, CreditNote $row): ?CorrectionRecord
    {
        $document = $this->documents->findByExternal(aFinaEfakturaServiceProvider::PROVIDER, $connection->id(), $connection->environment(), $row->invoiceId);

        return $document === null ? null : $this->corrections->find($connection, $row, $document->id);
    }

    private function supersede(ReviewItem $item): void
    {
        try {
            $this->reviews->resolve($item->id, aFinaEfakturaServiceProvider::SOURCE, 'The refund has a review of its own.', ['action' => 'superseded']);
        } catch (\PDOException $e) {
            throw $e;
        } catch (\RuntimeException) {
            // Closed by a person meanwhile.
        }
    }
}
