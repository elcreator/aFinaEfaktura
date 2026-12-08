<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Export;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFinaEfaktura\Orders\OrderReader;

/**
 * All Finance payment records of an order, read page by page (`PaymentQueries::forOrder` pages by limit and
 * offset). An order with more than `maxPages` full pages gives null: its sum is not known, and nothing is guessed.
 */
final readonly class OrderPayments
{
    public const PAGE = 500;
    public const MAX_PAGES = 10;

    /** @param \Closure(OrderSnapshot, int, int): list<PaymentRecord> $page one page: the order, the limit and the offset */
    public function __construct(private \Closure $page, private int $pageSize = self::PAGE, private int $maxPages = self::MAX_PAGES)
    {
    }

    /**
     * Pages of Finance's payment records of the order: its source, its type (the order port's) and its id, never any
     * type with the same id.
     *
     * @param \Closure(): PaymentQueries $queries
     */
    public static function fromQueries(\Closure $queries): self
    {
        return new self(static fn (OrderSnapshot $order, int $limit, int $offset): array => $queries()
            ->forOrder($order->localId, $order->environment, $order->source, OrderReader::TYPE, $limit, $offset));
    }

    /** @return list<PaymentRecord>|null */
    public function __invoke(OrderSnapshot $order): ?array
    {
        $all = [];

        for ($i = 0; $i < $this->maxPages; $i++) {
            $rows = ($this->page)($order, $this->pageSize, $i * $this->pageSize);

            // Keyed by id: a payment recorded meanwhile shifts the newest-first pages and repeats a row.
            foreach ($rows as $row) {
                $all[$row->id] = $row;
            }

            if (count($rows) < $this->pageSize) {
                return array_values($all);
            }
        }

        return ($this->page)($order, 1, $this->maxPages * $this->pageSize) === [] ? array_values($all) : null;
    }
}
