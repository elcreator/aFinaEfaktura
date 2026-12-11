<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Review;

use Elcreator\aFina\Review\ResolvesWithAction;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem as AfinaReviewItem;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Peppol\NoRecipientActions;
use Elcreator\aFinaEfaktura\Support\Lang;

/**
 * The open items of {@see ReviewQueue} for aFina's Reviews tab, digest and health. Only ids, codes, amounts in minor
 * units and counts are passed on (the queue stores nothing else); the subject is the order, and for a refund the
 * refund too (`order:<source>:<id>:refund:<ref>`).
 *
 * A PEPPOL_NO_RECIPIENT hold closes only through an action (NoRecipientActions::reviewActions()); the other codes
 * through resolve or dismiss.
 */
final class EfakturaReviewSource implements ResolvesWithAction
{
    public const KEY = 'efaktura';

    /** @param (\Closure(): NoRecipientActions)|null $actions built on the first action only */
    public function __construct(private readonly ReviewQueue $queue, private readonly ?\Closure $actions = null)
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

    public function find(string $id): ?AfinaReviewItem
    {
        $item = self::validId($id) ? $this->queue->find((int) $id) : null;

        return $item?->isOpen() === true ? $this->item($item) : null;
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        $item = self::validId($id) ? $this->queue->find((int) $id) : null;

        if ($item?->isOpen() !== true) {
            throw new ReviewException(Lang::get('review_not_open', ['id' => substr($id, 0, 20)]));
        }

        if (!in_array($action, NoRecipientActions::reviewActions($item), true) || $this->actions === null) {
            throw new ReviewException(Lang::get('review_action_unavailable', ['id' => $id, 'action' => substr($action, 0, 64)]));
        }

        $actions = ($this->actions)();
        // Only an agent (aFina's MCP channel) may omit the reason: kept as NULL, never as filler.
        $reason = trim($reason) === '' && str_starts_with($actor, 'mcp:') ? null : $reason;

        try {
            // A recheck that still finds no recipient leaves the review open on purpose.
            $action === NoRecipientActions::SEND_ANYWAY
                ? $actions->sendAnyway($item->id, $actor, $reason)
                : $actions->recheck($item->id, $actor, $reason);
        } catch (\InvalidArgumentException|\LogicException|\RuntimeException $e) {
            throw new ReviewException($e->getMessage(), 0, $e);
        }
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
        if (!self::validId($id)) {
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

    private static function validId(string $id): bool
    {
        return preg_match('~^[1-9][0-9]{0,18}$~', $id) === 1;
    }

    private function item(ReviewItem $row): AfinaReviewItem
    {
        $name = strtolower($row->code);
        $title = Lang::has('review_title_' . $name)
            ? Lang::get('review_title_' . $name, ['amount' => $row->details['amount_minor'] ?? '?', 'order' => $row->details['order_id'] ?? '?'])
            : (Lang::has('error_' . $name) ? Lang::get('error_' . $name) : $row->code);
        $details = ['count' => $row->count, 'environment' => $row->environment];
        $offered = NoRecipientActions::reviewActions($row);

        foreach ($row->details as $key => $value) {
            // Only the actions offered as buttons; `alternative` stays a console command (it needs input fields).
            $value = $key === 'actions' ? array_values(array_intersect((array) $value, $offered)) : $value;

            if ($value !== []) {
                $details[$key] = is_array($value) ? implode(',', $value) : $value;
            }
        }

        return new AfinaReviewItem(
            (string) $row->id,
            $row->code,
            $row->subjectKey,
            new \DateTimeImmutable($row->createdAt, new \DateTimeZone('UTC')),
            $title,
            Lang::has('remedy_' . $name) ? Lang::get('remedy_' . $name) : '',
            $details,
            array_map(self::action(...), $offered),
            $row->code === ReviewRequired::PEPPOL_NO_RECIPIENT ? AfinaReviewItem::CLOSABLE_ACTIONS_ONLY : AfinaReviewItem::CLOSABLE_ANY,
        );
    }

    private static function action(string $key): ReviewAction
    {
        return new ReviewAction(
            $key,
            Lang::key('review_action_' . $key),
            $key === NoRecipientActions::SEND_ANYWAY ? Lang::key('review_action_send_anyway_confirm') : '',
        );
    }
}
