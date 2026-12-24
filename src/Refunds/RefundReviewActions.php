<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\DeliveryRecord;
use Elcreator\aFina\Delivery\DeliveryStatus;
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
 * The operator's actions on the reviews of a refund's credit note (ACC-13). None of them moves money or writes to
 * efaktura.sk; only `adopt` reads there.
 *
 * REFUND_MIXED_RATES (the refund of an invoice of several VAT rates or treatments):
 * - `allocate`: amounts by line of the invoice (`1=40.00; 3=-4.00`), checked against what is left of each line; the
 *   credit note's lines are proposed under a short code and the review stays open;
 * - `confirm_credit`: confirms the proposal of that code, checked again against the other refunds of the invoice; the
 *   review is resolved and the refund, parked on it, issues the credit note after checking it against the invoice once
 *   more. A second confirmation finds nothing to confirm. It is refused while the refund's delivery no longer waits
 *   (ended `PARKED_EXPIRED`, cancelled, missing): it must be run again in aFina first, and parks on the review again.
 * - `remap_lines` (ACC-13ef-remap): another refund of the invoice was confirmed on lines edited or reordered since; the
 *   details show where each of its lines is now, under a short code, when every one has a single line alike. Without a
 *   code it only shows that code; with it the mapping is stored, beside the earlier allocation, and the review stays
 *   open for the allocation.
 *
 * CREDIT_NOTE_BLOCKED (efaktura.sk takes no more credit notes of the invoice through its API), and CANCEL_SENT_INVOICE
 * with the reason `blocked` for a cancelled order's, closed only by an action once the correction aFina holds has an
 * outcome:
 * - `adopt` (ACC-13b): the credit note issued by hand in efaktura.sk, read there by its id, checked and taken as the
 *   package's own, with its K44 document (CreditNoteAdoptions); settled as `record_external` does. For people only;
 * - `record_external`: a credit note made outside efaktura.sk, or one that cannot be adopted, recorded in aFina by the external route with its number as
 *   evidence and its issue date; settled by the refund the review names, if any (a cancelled order's has none);
 * - `check_again`: closes the review when the correction was issued or taken back in aFina meanwhile; else it stays open.
 */
final class RefundReviewActions
{
    public const ALLOCATE = 'allocate';
    public const CONFIRM = 'confirm_credit';
    public const ADOPT = 'adopt';
    public const RECORD = 'record_external';
    public const CHECK = 'check_again';
    public const SHOW_LINES = 'show_lines';
    public const SHOW_CREDITS = 'show_credits';
    public const REMAP = 'remap_lines';

    public const CODES = [ReviewRequired::REFUND_MIXED_RATES, ReviewRequired::CREDIT_NOTE_BLOCKED, ReviewRequired::CANCEL_SENT_INVOICE];
    public const EVIDENCE_MAX = 120;
    /** Invoice lines that always fit the 20 details aFina shows next to a refund's own facts and its delivery; more are paged by SHOW_LINES. */
    public const LINES_FIT = 6;
    /** External credit notes one detail shows (`invoice_ids`, as ReviewQueue keeps at most 20); more are paged by SHOW_CREDITS. */
    public const CREDITS_PAGE = 20;
    /** aFina shows a detail up to this many bytes: a mapping is offered only when it shows whole. */
    public const DETAIL_MAX = 300;
    /** A line's name in a mapping: whole up to REMAP_NAME, else its start and end, as lines alike differ at either. */
    public const REMAP_NAME = 24;
    public const REMAP_HEAD = 15;
    public const REMAP_TAIL = 8;

    public function __construct(
        private readonly ReviewQueue $reviews,
        private readonly RefundAllocations $allocations,
        private readonly ConnectionRepository $connections,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly CorrectionLedger $ledger = new CorrectionLedger(),
        private readonly CorrectionQueries $queries = new CorrectionQueries(),
        private ?CreditCorrections $corrections = null,
        // Null: the refund's delivery is not checked before a confirmation (refunds run outside the kernel's worker).
        private readonly ?RefundParks $parks = null,
        // Null: `adopt` is not offered.
        private readonly ?CreditNoteAdoptions $adoptions = null,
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
            return $this->adoptions === null ? [self::RECORD, self::CHECK] : [self::ADOPT, self::RECORD, self::CHECK];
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

        if ($actions !== [] && self::remapText($row, $this->allocations->remapping($row))[1]) {
            $actions[] = self::REMAP;
        }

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
            self::ADOPT => $this->adopt($item, $actor, $reason, $text('credit_note')),
            self::RECORD => $this->record($item, $actor, $reason, $text('evidence'), $text('issued_on')),
            self::CHECK => $this->check($item, $actor, $reason),
            self::SHOW_LINES => $this->showLines($item, $text('from')),
            self::SHOW_CREDITS => $this->showCredits($item, $text('first_credit')),
            self::REMAP => $this->remap($item, $actor, $reason, $text('remap_code')),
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
        $delivery = $this->deliveryText($row);

        if ($delivery !== null) {
            $details['delivery'] = $delivery;
        }

        // Not known while another refund counts on lines that changed since, or a credit note of the package has no lines.
        $consumed = $this->allocations->takenByOthers($row);

        $remap = self::remapText($row, $this->allocations->remapping($row))[0];

        // A proposal cannot be confirmed while another refund's lines are not mapped: the mapping takes its place.
        if ($remap !== null) {
            $details['remap'] = $remap;
        } elseif ($row->proposal !== null && $row->status === RefundAllocations::PROPOSED) {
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

    /**
     * The mapping of an earlier refund's lines to the lines now, as the details show it, and whether it can be confirmed:
     * only one shown whole, else why not.
     *
     * @param array{code: ?string, entries: list<array<string, mixed>>, blocked: ?array<string, mixed>}|null $remap
     * @return array{0: ?string, 1: bool}
     */
    private static function remapText(object $row, ?array $remap): array
    {
        if ($remap === null) {
            return [null, false];
        }

        if ($remap['code'] === null) {
            $blocked = $remap['blocked'];

            return [Lang::get('remap_blocked_' . $blocked['why'], ['line' => $blocked['line'], 'order' => $blocked['order'], 'count' => $blocked['count'],
                'description' => $blocked['description'] !== '' ? LineAllocation::shortName($blocked['description']) : '-']), false];
        }

        $pairs = [];

        // Several earlier refunds of one line show once, with what they took together.
        foreach ($remap['entries'] as $entry) {
            $pair = $entry['old_line'] . '>' . $entry['new_line'];
            $pairs[$pair] ??= $entry + ['taken' => 0];
            $pairs[$pair]['taken'] += $entry['amount'];
        }

        $text = Lang::get('remap_proposed', ['code' => $remap['code'], 'pairs' => implode('; ', array_map(static fn (array $p) => Lang::get('remap_pair', [
            'old' => $p['old_line'], 'new' => $p['new_line'], 'amount' => LineAllocation::decimal($p['taken'], $row->currency),
            'description' => $p['description'] === '' ? '-' : (mb_strlen($p['description']) > self::REMAP_NAME
                ? mb_substr($p['description'], 0, self::REMAP_HEAD) . '…' . mb_substr($p['description'], -self::REMAP_TAIL) : $p['description']),
        ]), array_values($pairs)))]);

        return strlen($text) <= self::DETAIL_MAX ? [$text, true] : [Lang::get('remap_blocked_long', ['count' => count($pairs)]), false];
    }

    /**
     * Without a code, repeats the mapping and its code in the refusal (aFina returns no action result to show); with the
     * code shown, stores the mapping. The review stays open.
     *
     * @return array<string, string|int>
     */
    private function remap(ReviewItem $item, string $actor, ?string $reason, string $code): array
    {
        $row = $this->allocations->forSubject($item->connectionId, $item->subjectKey) ?? throw new \LogicException(Lang::get('allocation_none'));

        if ($code === '') {
            throw new \InvalidArgumentException(Lang::get('remap_code_needed', ['mapping' => (string) self::remapText($row, $this->allocations->remapping($row))[0]]));
        }

        $mapped = $this->allocations->confirmRemap($row, $code, $actor, $reason);

        return ['action' => self::REMAP, 'outcome' => 'remapped', 'lines' => $mapped, 'review' => ReviewItem::OPEN, 'review_id' => $item->id];
    }

    /** @return array<string, string|int> */
    private function confirm(ReviewItem $item, string $actor, ?string $reason, string $code): array
    {
        $row = $this->allocations->forSubject($item->connectionId, $item->subjectKey) ?? throw new \LogicException(Lang::get('allocation_none'));
        $holds = $this->parks !== null && RefundParks::canHold();
        $holds || $this->assertDeliveryWaits($row, fn () => $this->parks?->delivery($row->connection_id, $row->event_id));
        // Closing it, with the confirmation or not at all, wakes the refund parked on it, which issues the credit note.
        $this->allocations->confirm($row, $code, $actor, $this->sign($item), function (object $row) use ($item, $actor, $reason, $holds): void {
            $this->reviews->resolve($item->id, $actor, $reason, ['action' => self::CONFIRM]);

            if ($holds) {
                // The transaction's last lock, so after every write of the package; a refusal undoes them all.
                $delivery = $this->assertDeliveryWaits($row, fn () => $this->parks->hold($row->connection_id, $row->event_id));
                $delivery === null || $this->parks->wakeHeld($delivery);
            }
        });

        // An older kernel's worker may have ended the delivery after the check above: bring it back. One still running
        // is caught by efaktura:poll once it ends (RefundParks::rerunConfirmed()).
        if (!$holds && ($row->event_id ?? null) !== null) {
            $this->parks?->rerunIfExpired($row->connection_id, $row->event_id, $actor, Lang::get('allocation_delivery_rerun_reason'));
        }

        return ['action' => self::CONFIRM, 'outcome' => 'confirmed', 'review' => ReviewItem::RESOLVED, 'review_id' => $item->id];
    }

    /**
     * Refuses a confirmation that would issue nothing: the refund's delivery no longer waits for the review, so closing
     * it wakes nothing (ACC-13c). A row without its event (opened before the update, not run since) is not checked.
     *
     * @param \Closure(): ?DeliveryRecord $read
     * @return DeliveryRecord|null the waiting delivery; null when it is not checked
     * @throws \InvalidArgumentException naming the delivery to run again in aFina
     */
    private function assertDeliveryWaits(object $row, \Closure $read): ?DeliveryRecord
    {
        if ($this->parks === null || ($row->event_id ?? null) === null) {
            return null;
        }

        $delivery = $read();

        if (!RefundParks::waits($delivery)) {
            throw new \InvalidArgumentException($delivery === null ? Lang::get('allocation_delivery_missing', ['event' => $row->event_id])
                : Lang::get('allocation_delivery_stopped', ['delivery' => $delivery->id, 'status' => self::deliveryStatus($delivery)]));
        }

        return $delivery;
    }

    /** The refund's delivery as the details show it beside the deadline; null when deliveries are not checked. */
    private function deliveryText(object $row): ?string
    {
        if ($this->parks === null) {
            return null;
        }

        if (($row->event_id ?? null) === null) {
            return Lang::get('allocation_delivery_unchecked');
        }

        $delivery = $this->parks->delivery($row->connection_id, $row->event_id);

        return match (true) {
            $delivery === null => Lang::get('allocation_delivery_none', ['event' => $row->event_id]),
            $delivery->status === DeliveryStatus::PARKED => Lang::get('allocation_delivery_parked', ['delivery' => $delivery->id,
                'since' => $delivery->park?->since?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i') ?? '?']),
            RefundParks::waits($delivery) => Lang::get('allocation_delivery_due', ['delivery' => $delivery->id]),
            default => Lang::get('allocation_delivery_ended', ['delivery' => $delivery->id, 'status' => self::deliveryStatus($delivery)]),
        };
    }

    /** `parked_expired` for a delivery the kernel's park limit ended, else its status. */
    private static function deliveryStatus(DeliveryRecord $delivery): string
    {
        return $delivery->status === DeliveryStatus::DEAD && $delivery->errorCode === 'PARKED_EXPIRED' ? 'parked_expired' : $delivery->status;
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

        $settled = $this->settleByReview($item, $recorded, $actor);

        // Resolved last: an interruption before this leaves the review open, and record_external can be run again.
        $this->reviews->resolve($item->id, $actor, $reason, ['action' => self::RECORD]);

        return ['action' => self::RECORD, 'outcome' => $recorded->status, 'correction_id' => $recorded->id, 'review' => ReviewItem::RESOLVED, 'review_id' => $item->id] + $settled;
    }

    /**
     * Run again after an interruption it finishes what is left: the adoption is stored whole or not at all, the refund
     * settles once, the review closes last.
     *
     * @return array<string, string|int>
     */
    private function adopt(ReviewItem $item, string $actor, ?string $reason, string $creditNoteId): array
    {
        // aFina keeps agents off it from 0.1.86 on; an older one does not know actions for people only.
        if ($this->adoptions === null || str_starts_with($actor, 'mcp:')) {
            throw new \LogicException(Lang::get('adopt_people_only'));
        }

        $correction = $this->blockedOrRecorded($item);
        $recorded = $this->adoptions->adopt($this->connections->get($item->connectionId), $correction, (string) ($item->details['invoice_id'] ?? ''),
            $creditNoteId, $item->details['payment_id'] ?? null, $this->sign($item), $actor);
        $settled = $this->settleByReview($item, $recorded, $actor);
        $this->reviews->resolve($item->id, $actor, $reason, ['action' => self::ADOPT, 'document_id' => $recorded->documentId]);

        return ['action' => self::ADOPT, 'outcome' => $recorded->status, 'correction_id' => $recorded->id, 'document_id' => (string) $recorded->documentId,
            'review' => ReviewItem::RESOLVED, 'review_id' => $item->id] + $settled;
    }

    /**
     * Only a refund the review names settles the correction; a failure leaves aFina's `settlement_due` duty, the record stands.
     *
     * @return array<string, string>
     */
    private function settleByReview(ReviewItem $item, CorrectionRecord $recorded, string $actor): array
    {
        $refundId = $item->details['refund_id'] ?? null;
        $amount = $item->details['amount_minor'] ?? null;

        if (!is_string($refundId) || !is_int($amount) || $recorded->status !== CorrectionRecord::ISSUED) {
            return [];
        }

        try {
            return $this->corrections->settle($recorded->id, $refundId, $amount, $recorded->currency, $item->details['refunded_on'] ?? null, $actor);
        } catch (\Throwable) {
            return ['settlement' => 'error'];
        }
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

    /** The item's correction: waiting to be issued, or already recorded by hand (an interrupted record_external or adopt). */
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
