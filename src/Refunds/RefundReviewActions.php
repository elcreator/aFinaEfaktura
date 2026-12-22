<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Invoice\Amounts;
use Elcreator\aFinaEfaktura\Review\ReviewItem;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Actor;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Lang;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * The operator's actions on the reviews of a refund's credit note (ACC-13). None of them calls efaktura.sk or moves money.
 *
 * REFUND_MIXED_RATES (the refund of an invoice of several VAT rates or treatments):
 * - `allocate`: amounts by line of the invoice (`1=40.00; 3=-4.00`), checked against what is left of each line; the
 *   credit note's lines are proposed under a short code and the review stays open;
 * - `confirm_credit`: confirms the proposal of that code, checked again against the other refunds of the invoice; the
 *   review is resolved and the refund, parked on it, issues the credit note after checking it against the invoice once
 *   more. A second confirmation finds nothing to confirm.
 *
 * CREDIT_NOTE_BLOCKED (efaktura.sk takes no more credit notes of the invoice through its API), and CANCEL_SENT_INVOICE
 * with the reason `blocked` for a cancelled order's, closed only by an action once the correction aFina holds has an
 * outcome:
 * - `record_external`: the credit note issued by hand, recorded in aFina by the external route with its number as
 *   evidence and its issue date; settled by the refund the review names, if any (a cancelled order's has none);
 * - `check_again`: closes the review when the correction was issued or taken back in aFina meanwhile; else it stays open.
 */
final class RefundReviewActions
{
    public const ALLOCATE = 'allocate';
    public const CONFIRM = 'confirm_credit';
    public const RECORD = 'record_external';
    public const CHECK = 'check_again';
    public const SHOW_LINES = 'show_lines';
    public const SHOW_CREDITS = 'show_credits';

    public const CODES = [ReviewRequired::REFUND_MIXED_RATES, ReviewRequired::CREDIT_NOTE_BLOCKED, ReviewRequired::CANCEL_SENT_INVOICE];
    public const EVIDENCE_MAX = 120;
    /** Invoice lines that always fit the 20 details aFina shows next to a refund's own facts; more are paged by SHOW_LINES. */
    public const LINES_FIT = 7;
    /** External credit notes one detail shows (`invoice_ids`, as ReviewQueue keeps at most 20); more are paged by SHOW_CREDITS. */
    public const CREDITS_PAGE = 20;

    public function __construct(
        private readonly ReviewQueue $reviews,
        private readonly RefundAllocations $allocations,
        private readonly ConnectionRepository $connections,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly CorrectionLedger $ledger = new CorrectionLedger(),
        private readonly CorrectionQueries $queries = new CorrectionQueries(),
        private ?CreditCorrections $corrections = null,
    ) {
        $this->corrections ??= new CreditCorrections($this->ledger, $this->queries);
    }

    /**
     * The actions an open item offers now; empty for another code.
     *
     * @return list<string>
     */
    public function reviewActions(ReviewItem $item): array
    {
        if (!$item->isOpen()) {
            return [];
        }

        if (self::actionsOnly($item)) {
            return [self::RECORD, self::CHECK];
        }

        if ($item->code !== ReviewRequired::REFUND_MIXED_RATES) {
            return [];
        }

        $row = $this->allocations->forSubject($item->connectionId, $item->subjectKey);

        $actions = match ($row?->lines === [] ? null : $row?->status) {
            RefundAllocations::OPEN => [self::ALLOCATE],
            RefundAllocations::PROPOSED => [self::ALLOCATE, self::CONFIRM],
            default => [],
        };

        if ($actions !== [] && count($row->lines) > self::LINES_FIT) {
            $actions[] = self::SHOW_LINES;
        }

        // A confirmation counts every credit note stored as seen: each must be reachable before it.
        return $actions !== [] && count($row->credits) > self::CREDITS_PAGE ? [...$actions, self::SHOW_CREDITS] : $actions;
    }

    /**
     * Whether only an action closes the item: a blocked credit note whose correction aFina holds, of a refund or of a
     * cancelled order.
     */
    public static function actionsOnly(ReviewItem $item): bool
    {
        return ($item->code === ReviewRequired::CREDIT_NOTE_BLOCKED || ($item->code === ReviewRequired::CANCEL_SENT_INVOICE && ($item->details['reason'] ?? null) === 'blocked'))
            && self::blockedCorrection($item) !== null;
    }

    /**
     * @param array<string, mixed> $inputs checked here, never trusted as they come
     * @return array<string, string|int> what was done: `action`, `outcome`, `review` (open or resolved)
     * @throws \InvalidArgumentException|\LogicException a message for the operator; nothing was changed
     */
    public function act(ReviewItem $item, string $action, string $actor, ?string $reason, array $inputs): array
    {
        $actor = Actor::check($actor);

        if (!in_array($action, $this->reviewActions($item), true)) {
            throw new \LogicException(Lang::get('review_action_unavailable', ['id' => $item->id, 'action' => substr($action, 0, 64)]));
        }

        $text = static fn (string $key): string => is_string($inputs[$key] ?? null) ? trim($inputs[$key]) : '';

        return match ($action) {
            self::ALLOCATE => $this->allocate($item, $actor, $text('lines')),
            self::CONFIRM => $this->confirm($item, $actor, $reason, $text('proposal')),
            self::RECORD => $this->record($item, $actor, $reason, $text('evidence'), $text('issued_on')),
            self::CHECK => $this->check($item, $actor, $reason),
            self::SHOW_LINES => $this->showLines($item, $text('from')),
            self::SHOW_CREDITS => $this->showCredits($item, $text('first_credit')),
        };
    }

    /**
     * What the operator needs to allocate: each line of the invoice with what is left of it, the credit notes of the
     * invoice the package did not issue, and the proposal waiting for a confirmation. At most `$room` entries.
     *
     * @return array<string, string>
     */
    public function details(ReviewItem $item, int $room): array
    {
        $row = $item->code === ReviewRequired::REFUND_MIXED_RATES ? $this->allocations->forSubject($item->connectionId, $item->subjectKey) : null;

        if ($row === null || $room < 1) {
            return [];
        }

        $details = [];
        // Not known once another refund was allocated to lines that changed since.
        $consumed = $this->allocations->allocatedToOtherLines($row->connection_id, $row->invoice_id, $row->refund_ref, $row->lines)
            ? null : $this->allocations->consumed($row->connection_id, $row->invoice_id, $row->refund_ref);

        if ($row->proposal !== null && $row->status === RefundAllocations::PROPOSED) {
            $details += self::proposal($row);
        }

        if (count($row->credits) > self::CREDITS_PAGE) {
            // Replaces the first page the review was raised with (EfakturaReviewSource).
            $at = min(max(1, (int) ($item->details['credits_from'] ?? 1)), count($row->credits));
            $page = array_slice($row->credits, $at - 1, self::CREDITS_PAGE);
            $details['invoice_ids'] = implode(',', $page);

            if ($at - 1 + count($page) < count($row->credits)) {
                $details['credits_more'] = (string) (count($row->credits) - $at + 1 - count($page));
            }
        }

        $lines = $row->lines;
        // A page asked for by SHOW_LINES, from a line the invoice may no longer have; none once all lines fit.
        $from = count($lines) <= self::LINES_FIT ? 1 : min(max(1, (int) ($item->details['lines_from'] ?? 1)), count($lines));
        $shown = array_slice($lines, $from - 1, max(0, $room - count($details) - 1));

        foreach ($shown as $line) {
            $details['line_' . $line['line']] = Lang::get('allocation_line', [
                'description' => $line['description'] !== '' ? LineAllocation::shortName($line['description']) : '-',
                'quantity' => $line['quantity'],
                'rate' => $line['rate'] . ($line['treatment'] !== null ? ' ' . $line['treatment'] : ''),
                'amount' => LineAllocation::decimal($line['gross_minor'], $row->currency),
                'left' => $consumed === null ? '?' : LineAllocation::decimal($line['gross_minor'] - ($consumed[$line['line']] ?? 0), $row->currency),
            ]);
        }

        if ($from - 1 + count($shown) < count($lines)) {
            $details['lines_more'] = (string) (count($lines) - $from + 1 - count($shown));
        }

        return $details;
    }

    /** The last day to issue the credit note of a refund being allocated (RefundAllocations::deadline()). */
    public function deadline(ReviewItem $item): ?string
    {
        $row = $item->code === ReviewRequired::REFUND_MIXED_RATES ? $this->allocations->forSubject($item->connectionId, $item->subjectKey) : null;

        return $row === null ? null : RefundAllocations::deadline($row);
    }

    /**
     * The proposed credit note as it will be requested: each line with its count, price, VAT rate and amount with VAT,
     * then the tax base and VAT per rate.
     *
     * @return array{proposal: string, proposal_vat?: string}
     */
    private static function proposal(object $row): array
    {
        $items = array_values((array) $row->items);
        $key = $row->prices_include_vat ? Amounts::GROSS : Amounts::NET;
        $lines = [];

        foreach (array_keys((array) $row->allocation) as $i => $line) {
            $item = $items[$i] ?? [];
            $lines[] = Lang::get('allocation_proposed_line', ['line' => $line, 'quantity' => $item['quantity'] ?? '?', 'price' => $item[$key] ?? '?',
                'rate' => ($item['vat_rate'] ?? '?') . (isset($item['tax_treatment']) ? ' ' . $item['tax_treatment'] : ''),
                'amount' => LineAllocation::decimal((int) $row->allocation[$line], $row->currency)]);
        }

        $proposal = ['proposal' => $row->proposal . ': ' . implode('; ', $lines)];

        try {
            $rates = [];

            foreach (Amounts::byRate($items, $row->currency, $row->prices_include_vat) as $rate => $of) {
                [$base, $vat] = $row->prices_include_vat ? [$of['split'], $of['sum'] - $of['split']] : [$of['sum'], $of['split']];
                $rates[] = Lang::get('allocation_proposed_rate', ['rate' => $rate, 'base' => LineAllocation::decimal($base, $row->currency), 'vat' => LineAllocation::decimal($vat, $row->currency)]);
            }

            $proposal['proposal_vat'] = implode('; ', $rates);
        } catch (OrderRefused) {
            // Checked when proposed; nothing more to show.
        }

        return $proposal;
    }

    /** @return array<string, string|int> */
    private function allocate(ReviewItem $item, string $actor, string $lines): array
    {
        $row = $this->allocations->forSubject($item->connectionId, $item->subjectKey) ?? throw new \LogicException(Lang::get('allocation_none'));
        $row = $this->allocations->propose($row, $lines, $actor, $this->sign($item));

        return ['action' => self::ALLOCATE, 'outcome' => 'proposed', 'proposal' => (string) $row->proposal, 'review' => ReviewItem::OPEN, 'review_id' => $item->id];
    }

    /**
     * Shows the invoice's lines from line `$from` in the details: an invoice of more lines than fit them is read page
     * by page. Nothing else changes.
     *
     * @return array<string, string|int>
     */
    private function showLines(ReviewItem $item, string $from): array
    {
        $row = $this->allocations->forSubject($item->connectionId, $item->subjectKey) ?? throw new \LogicException(Lang::get('allocation_none'));
        $count = count($row->lines);

        if (preg_match('/^[1-9]\d{0,3}$/D', $from) !== 1 || (int) $from > $count) {
            throw new \InvalidArgumentException(Lang::get('allocation_from_invalid', ['count' => $count]));
        }

        $this->reviews->note($item->id, ['lines_from' => (int) $from]);

        return ['action' => self::SHOW_LINES, 'outcome' => 'shown', 'review' => ReviewItem::OPEN, 'review_id' => $item->id];
    }

    /**
     * Shows the invoice's external credit notes from the `$from`th in the details. Nothing else changes.
     *
     * @return array<string, string|int>
     */
    private function showCredits(ReviewItem $item, string $from): array
    {
        $row = $this->allocations->forSubject($item->connectionId, $item->subjectKey) ?? throw new \LogicException(Lang::get('allocation_none'));
        $count = count($row->credits);

        if (preg_match('/^[1-9]\d{0,3}$/D', $from) !== 1 || (int) $from > $count) {
            throw new \InvalidArgumentException(Lang::get('allocation_first_credit_invalid', ['count' => $count]));
        }

        $this->reviews->note($item->id, ['credits_from' => (int) $from]);

        return ['action' => self::SHOW_CREDITS, 'outcome' => 'shown', 'review' => ReviewItem::OPEN, 'review_id' => $item->id];
    }

    /** @return array<string, string|int> */
    private function confirm(ReviewItem $item, string $actor, ?string $reason, string $code): array
    {
        $row = $this->allocations->forSubject($item->connectionId, $item->subjectKey) ?? throw new \LogicException(Lang::get('allocation_none'));
        // Closing it, with the confirmation or not at all, wakes the refund parked on it, which issues the credit note.
        $this->allocations->confirm($row, $code, $actor, $this->sign($item), fn () => $this->reviews->resolve($item->id, $actor, $reason, ['action' => self::CONFIRM]));

        return ['action' => self::CONFIRM, 'outcome' => 'confirmed', 'review' => ReviewItem::RESOLVED, 'review_id' => $item->id];
    }

    /** @return array<string, string|int> */
    private function record(ReviewItem $item, string $actor, ?string $reason, string $evidence, string $issuedOn): array
    {
        $correction = $this->blockedOrRecorded($item);

        if ($evidence === '' || mb_strlen($evidence) > self::EVIDENCE_MAX || preg_match('/[\x00-\x1F\x7F]/', $evidence) === 1) {
            throw new \InvalidArgumentException(Lang::get('blocked_evidence_invalid', ['max' => self::EVIDENCE_MAX]));
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $issuedOn);

        if ($date === false || $date->format('Y-m-d') !== $issuedOn || $issuedOn > $this->clock->now()->format('Y-m-d')) {
            throw new \InvalidArgumentException(Lang::get('blocked_issued_on_invalid'));
        }

        // A retry after an interruption finds the same hand record stored: it only completes the settlement.
        $recorded = $correction;

        if ($correction->status === CorrectionRecord::PENDING) {
            try {
                $recorded = $this->ledger->record(new Correction($correction->originalId, $correction->source, $correction->key, $correction->currency, $correction->lines,
                    issuedOn: $issuedOn, route: Correction::EXTERNAL, evidence: $evidence, actor: $actor, reasonCode: $correction->reasonCode));
            } catch (CorrectionException $e) {
                throw new \InvalidArgumentException(Lang::get('blocked_record_refused', ['reason' => $e->reason]));
            }
        } elseif ($correction->issuedOn !== $issuedOn || $correction->evidence !== $evidence) {
            throw new \LogicException(Lang::get('blocked_correction_settled'));
        }

        $refundId = $item->details['refund_id'] ?? null;
        $amount = $item->details['amount_minor'] ?? null;
        $settled = [];

        // Only a refund the review names settles it; a failure leaves aFina's `settlement_due` duty, the record stands.
        if (is_string($refundId) && is_int($amount) && $recorded->status === CorrectionRecord::ISSUED) {
            try {
                $settled = $this->corrections->settle($recorded->id, $refundId, $amount, $recorded->currency, $item->details['refunded_on'] ?? null, $actor);
            } catch (\Throwable) {
                $settled = ['settlement' => 'error'];
            }
        }

        // Resolved last: an interruption before this leaves the review open, and record_external can be run again.
        $this->reviews->resolve($item->id, $actor, $reason, ['action' => self::RECORD]);

        return ['action' => self::RECORD, 'outcome' => $recorded->status, 'correction_id' => $recorded->id, 'review' => ReviewItem::RESOLVED, 'review_id' => $item->id] + $settled;
    }

    /** @return array<string, string|int> */
    private function check(ReviewItem $item, string $actor, ?string $reason): array
    {
        $id = self::blockedCorrection($item) ?? throw new \LogicException(Lang::get('blocked_correction_missing'));
        $correction = $this->queries->find($id) ?? throw new \LogicException(Lang::get('blocked_correction_missing'));

        if ($correction->status === CorrectionRecord::PENDING) {
            $this->reviews->noteRecheck($item->id, ['recheck' => 'pending', 'recheck_at' => $this->clock->now()->format(DATE_ATOM), 'recheck_by' => $actor], $reason);

            return ['action' => self::CHECK, 'outcome' => 'pending', 'review' => ReviewItem::OPEN, 'review_id' => $item->id];
        }

        $this->reviews->resolve($item->id, $actor, $reason, ['action' => self::CHECK]);

        return ['action' => self::CHECK, 'outcome' => $correction->status, 'review' => ReviewItem::RESOLVED, 'review_id' => $item->id];
    }

    /** The item's correction: waiting to be issued, or already recorded by hand (an interrupted record_external). */
    private function blockedOrRecorded(ReviewItem $item): CorrectionRecord
    {
        $id = self::blockedCorrection($item) ?? throw new \LogicException(Lang::get('blocked_correction_missing'));
        $correction = $this->queries->find($id);

        if ($correction !== null && $correction->status === CorrectionRecord::ISSUED && $correction->route === Correction::EXTERNAL) {
            return $correction;
        }

        return $this->pending($item);
    }

    /** The blocked correction of the item, still waiting to be issued. */
    private function pending(ReviewItem $item): CorrectionRecord
    {
        $id = self::blockedCorrection($item) ?? throw new \LogicException(Lang::get('blocked_correction_missing'));
        $correction = $this->queries->find($id);

        if ($correction === null || $correction->status !== CorrectionRecord::PENDING) {
            throw new \LogicException(Lang::get('blocked_correction_settled'));
        }

        return $correction;
    }

    private static function blockedCorrection(ReviewItem $item): ?string
    {
        $id = $item->details['correction_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    private function sign(ReviewItem $item): int
    {
        $connection = $this->connections->get($item->connectionId);

        return $this->settings->get($connection, 'refunds.amount_sign', CreditNoteIssuer::SIGN_POSITIVE) === CreditNoteIssuer::SIGN_NEGATIVE ? -1 : 1;
    }
}
