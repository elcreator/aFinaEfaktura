<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Review;

use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem as AfinaReviewItem;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Peppol\NoRecipientActions;
use Elcreator\aFinaEfaktura\Refunds\CreditNoteAdoptions;
use Elcreator\aFinaEfaktura\Refunds\RefundReviewActions;
use Elcreator\aFinaEfaktura\Support\Lang;

/**
 * The open items of {@see ReviewQueue} for aFina's Reviews tab, digest and health. Only ids, codes, amounts in minor
 * units and counts are passed on (the queue stores nothing else), and for a refund being allocated the invoice's lines
 * with the goods' own descriptions, never the buyer's; the subject is the order, and for a refund the refund too
 * (`order:<source>:<id>:refund:<ref>`).
 *
 * A PEPPOL_NO_RECIPIENT hold closes only through an action (NoRecipientActions::reviewActions()), of which
 * `alternative` takes fields (the buyer's consent); a refund's credit note offers actions of its own
 * (RefundReviewActions: allocate and confirm a refund of several VAT rates, adopt or record a credit note efaktura.sk
 * did not take); a blocked one closes only through them. The other codes close through resolve or dismiss.
 */
final class EfakturaReviewSource implements ResolvesWithActionInputs
{
    public const KEY = 'efaktura';

    /**
     * @param (\Closure(): NoRecipientActions)|null $actions built on the first action only
     * @param (\Closure(): RefundReviewActions)|null $refunds built on the first item of a refund's credit note
     */
    public function __construct(private readonly ReviewQueue $queue, private readonly ?\Closure $actions = null, private readonly ?\Closure $refunds = null)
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
        $this->act($id, $action, $actor, $reason, []);
    }

    public function resolveWithInputs(string $id, string $action, string $actor, string $reason, array $inputs): void
    {
        $this->act($id, $action, $actor, $reason, $inputs);
    }

    /** @param array<string, mixed> $inputs checked by the action itself, never trusted as they come */
    private function act(string $id, string $action, string $actor, string $reason, array $inputs): void
    {
        $item = self::validId($id) ? $this->queue->find((int) $id) : null;

        if ($item?->isOpen() !== true) {
            throw new ReviewException(Lang::get('review_not_open', ['id' => substr($id, 0, 20)]));
        }

        $refunds = $this->refunds($item);

        if ($refunds !== null) {
            $reason = trim($reason) === '' && str_starts_with($actor, 'mcp:') ? null : $reason;

            try {
                $refunds->act($item, $action, $actor, $reason, $inputs);
            } catch (\InvalidArgumentException|\LogicException|\RuntimeException $e) {
                throw new ReviewException($e->getMessage(), 0, $e);
            }

            return;
        }

        if (!in_array($action, NoRecipientActions::reviewActions($item), true) || $this->actions === null) {
            throw new ReviewException(Lang::get('review_action_unavailable', ['id' => $id, 'action' => substr($action, 0, 64)]));
        }

        $actions = ($this->actions)();
        // Only an agent (aFina's MCP channel) may omit the reason: kept as NULL, never as filler.
        $reason = trim($reason) === '' && str_starts_with($actor, 'mcp:') ? null : $reason;
        $text = static fn (string $key): string => is_string($inputs[$key] ?? null) ? $inputs[$key] : '';

        try {
            // A recheck that still finds no recipient leaves the review open on purpose.
            match ($action) {
                NoRecipientActions::RECHECK => $actions->recheck($item->id, $actor, $reason),
                NoRecipientActions::SEND_ANYWAY => $actions->sendAnyway($item->id, $actor, $reason),
                NoRecipientActions::ALTERNATIVE => $actions->alternative($item->id, $actor, $reason, $text('channel'), $text('basis'), $text('consent_on')),
            };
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

        // The hold of a buyer outside Peppol needs a decision (and consent) kept on the order: only an action closes it.
        $item = $this->queue->find((int) $id);

        if ($item?->isOpen() === true && $item->code === ReviewRequired::PEPPOL_NO_RECIPIENT) {
            throw new ReviewException(Lang::get('review_needs_hold_action', ['id' => $id]));
        }

        // A credit note efaktura.sk did not take stays a duty until aFina's correction has an outcome.
        if ($item?->isOpen() === true && RefundReviewActions::actionsOnly($item)) {
            throw new ReviewException(Lang::get('review_needs_credit_action', ['id' => $id]));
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
        $refunds = $this->refunds($row);
        $offered = $refunds?->reviewActions($row) ?? NoRecipientActions::reviewActions($row);

        foreach ($row->details as $key => $value) {
            // Only the actions this item offers now.
            $value = $key === 'actions' ? array_values(array_intersect((array) $value, $offered)) : $value;

            if ($value !== []) {
                $details[$key] = is_array($value) ? implode(',', $value) : $value;
            }
        }

        // aFina shows 20 details.
        $details = array_replace($details, $refunds?->details($row, 20 - count($details)) ?? []);

        return new AfinaReviewItem(
            (string) $row->id,
            $row->code,
            $row->subjectKey,
            new \DateTimeImmutable($row->createdAt, new \DateTimeZone('UTC')),
            $title,
            Lang::has('remedy_' . $name) ? Lang::get('remedy_' . $name) : '',
            $details,
            array_map(self::action(...), $offered),
            $row->code === ReviewRequired::PEPPOL_NO_RECIPIENT || RefundReviewActions::actionsOnly($row) ? AfinaReviewItem::CLOSABLE_ACTIONS_ONLY : AfinaReviewItem::CLOSABLE_ANY,
            deadline: $refunds?->deadline($row),
        );
    }

    /** The refund actions of an item of their codes, when wired. */
    private function refunds(ReviewItem $item): ?RefundReviewActions
    {
        return $this->refunds !== null && in_array($item->code, RefundReviewActions::CODES, true) ? ($this->refunds)() : null;
    }

    private static function action(string $key): ReviewAction
    {
        $refund = match ($key) {
            RefundReviewActions::ALLOCATE => [self::input('lines', 'text', [], 500)],
            RefundReviewActions::CONFIRM => [self::input('proposal', 'text', [], 16)],
            RefundReviewActions::ADOPT => [self::input('credit_note', 'text', [], CreditNoteAdoptions::ID_MAX)],
            RefundReviewActions::RECORD => [self::input('evidence', 'text', [], RefundReviewActions::EVIDENCE_MAX), self::input('issued_on', 'date')],
            RefundReviewActions::CHECK => [],
            RefundReviewActions::SHOW_LINES => [self::input('from', 'text', [], 4)],
            RefundReviewActions::SHOW_CREDITS => [self::input('first_credit', 'text', [], 4)],
            // Submitted empty, the action only repeats the mapping and its code.
            RefundReviewActions::REMAP => [new ReviewActionInput('remap_code', 'text', Lang::key('review_input_remap_code'), false, [], Lang::key('review_input_remap_code_help'), 16)],
            default => null,
        };

        if ($key === RefundReviewActions::SHOW_LINES || $key === RefundReviewActions::SHOW_CREDITS) {
            // Only reads what the details show: no refund permission.
            return new ReviewAction($key, Lang::key('review_action_' . $key), inputs: $refund);
        }

        if ($refund !== null) {
            // Allocating, mapping and confirming a refund's credit note decides a financial document: aFina's refund permission.
            return new ReviewAction($key, Lang::key('review_action_' . $key), in_array($key, [RefundReviewActions::CONFIRM, RefundReviewActions::ADOPT, RefundReviewActions::RECORD, RefundReviewActions::REMAP], true)
                ? Lang::key("review_{$key}_confirm") : '', ...['inputs' => $refund, 'permission' => Permissions::REFUND] + ($key === RefundReviewActions::ADOPT ? self::peopleOnly() : []));
        }

        return new ReviewAction(
            $key,
            Lang::key('review_action_' . $key),
            // aFina masks a word of 32 characters or more as a secret, also in a translation key: keep the names short.
            $key === NoRecipientActions::RECHECK ? '' : Lang::key("review_{$key}_confirm"),
            inputs: $key === NoRecipientActions::ALTERNATIVE ? [
                self::input('channel', 'enum', NoRecipientActions::CHANNELS),
                self::input('basis', 'enum', NoRecipientActions::BASES),
                self::input('consent_on', 'date'),
            ] : [],
        );
    }

    /** @return array{peopleOnly?: true} an older aFina does not know the argument: the action itself refuses an agent there */
    private static function peopleOnly(): array
    {
        return defined(ReviewSources::class . '::FEATURES') && in_array('people_only', ReviewSources::FEATURES, true) ? ['peopleOnly' => true] : [];
    }

    /** @param list<string> $options */
    private static function input(string $key, string $type, array $options = [], int $max = ReviewActionInput::DEFAULT_MAX_LENGTH): ReviewActionInput
    {
        return new ReviewActionInput($key, $type, Lang::key('review_input_' . $key), true, $options, Lang::key("review_input_{$key}_help"), $max);
    }
}
