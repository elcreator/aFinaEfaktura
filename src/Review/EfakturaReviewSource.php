<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Review;

use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem as AfinaReviewItem;
use Elcreator\aFina\Review\ReviewSource;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Support\Lang;

/**
 * The open items of {@see ReviewQueue} for aFina's Reviews tab, digest and health. Only ids, codes, amounts in minor
 * units and counts are passed on (the queue stores nothing else); the subject is the order, and for a refund the
 * refund too (`order:<source>:<id>:refund:<ref>`).
 */
final class EfakturaReviewSource implements ReviewSource
{
    public const KEY = 'efaktura';

    public function __construct(private readonly ReviewQueue $queue)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return Lang::key('reviews');
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return $this->queue->openCount($since);
    }

    public function open(int $page, array $filters = []): array
    {
        $code = isset($filters['code']) && $filters['code'] !== '' ? $filters['code'] : null;

        return array_map($this->item(...), $this->queue->openPage($page, self::PAGE_SIZE, $code));
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        $this->close($id, fn (int $n) => $this->queue->resolve($n, $actor, $reason));
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->close($id, fn (int $n) => $this->queue->dismiss($n, $actor, $reason));
    }

    private function close(string $id, \Closure $close): void
    {
        if (preg_match('~^[1-9][0-9]{0,18}$~', $id) !== 1) {
            throw new ReviewException(Lang::get('review_not_open', ['id' => substr($id, 0, 20)]));
        }

        // The hold of a buyer outside Peppol needs a decision (and consent) kept on the order: only efaktura:hold closes it.
        $item = $this->queue->find((int) $id);

        if ($item?->isOpen() === true && $item->code === ReviewRequired::PEPPOL_NO_RECIPIENT) {
            throw new ReviewException(Lang::get('review_needs_hold_action', ['id' => $id]));
        }

        try {
            $close((int) $id);
        } catch (\RuntimeException) {
            throw new ReviewException(Lang::get('review_not_open', ['id' => $id]));
        }
    }

    private function item(ReviewItem $row): AfinaReviewItem
    {
        $name = strtolower($row->code);
        $title = Lang::has('review_title_' . $name)
            ? Lang::get('review_title_' . $name, ['amount' => $row->details['amount_minor'] ?? '?', 'order' => $row->details['order_id'] ?? '?'])
            : (Lang::has('error_' . $name) ? Lang::get('error_' . $name) : $row->code);
        $details = ['count' => $row->count, 'environment' => $row->environment];

        foreach ($row->details as $key => $value) {
            $details[$key] = is_array($value) ? implode(',', $value) : $value;
        }

        return new AfinaReviewItem(
            (string) $row->id,
            $row->code,
            $row->subjectKey,
            new \DateTimeImmutable($row->createdAt, new \DateTimeZone('UTC')),
            $title,
            Lang::has('remedy_' . $name) ? Lang::get('remedy_' . $name) : '',
            $details,
        );
    }
}
