<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Peppol;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Documents\DocumentRecorder;
use Elcreator\aFinaEfaktura\Documents\HoldDeadlines;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Review\ReviewItem;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Actor;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Lang;
use Elcreator\aFinaEfaktura\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * The operator's actions on an open PEPPOL_NO_RECIPIENT review (spec §14.4, owner decision 3). Each needs an actor
 * and a reason (only an agent's may be missing, kept as NULL); nothing here e-mails
 * anything or issues a second invoice.
 *
 * Before the invoice is issued (the hold):
 * - `recheck`: a fresh recipient lookup now. Found: the review is resolved and the parked delivery issues and sends
 *   the invoice. Still not found, or unknown: the review stays open.
 * - `send_anyway`: issue the invoice and send it through Peppol all the same. efaktura.sk will likely refuse it
 *   (RECEIVER_NOT_REGISTERED): the same document then fails its delivery and the review opens again, issued; the
 *   attempt is on record.
 * - `alternative`: issue it and deliver it outside Peppol with the buyer's consent (§ 85o ods. 2, LB-SK-EINV-CONSENT):
 *   the channel, how the buyer consented and the day are required. The invoice is never sent through Peppol.
 *
 * The decision is kept on the order's hold row (HoldDeadlines::decide()), so the delivery woken by the close, a
 * later redelivery or `efaktura:invoice` all issue by it.
 *
 * After the invoice is issued (its delivery failed): only `alternative`, applied to the issued document at once;
 * `recheck` only tells (an issued invoice is never sent again, A.19). An issued invoice never sent (reason `alternative_ended`: its
 * alternative decision ended before it was carried out) is resolved by a `recheck` that finds the buyer, unless
 * efaktura.sk refused its send; the woken delivery looks the buyer up again before it sends.
 */
final class NoRecipientActions
{
    public const RECHECK = 'recheck';
    public const SEND_ANYWAY = 'send_anyway';
    public const ALTERNATIVE = 'alternative';

    public const BEFORE_ISSUE = [self::RECHECK, self::SEND_ANYWAY, self::ALTERNATIVE];
    public const AFTER_ISSUE = [self::RECHECK, self::ALTERNATIVE];

    /** How the invoice reaches the buyer on the alternative path. */
    public const CHANNELS = ['email', 'post', 'portal', 'in_person', 'other'];

    /**
     * How the buyer consented to it (the correspondence itself is never stored). The law prescribes no form; FS FAQ
     * example 75 names written, contract, electronic and implied consent (LB-SK-EINV-CONSENT).
     */
    public const BASES = ['written', 'email', 'contract', 'terms', 'implied', 'other'];

    public function __construct(
        private readonly ReviewQueue $reviews,
        private readonly HoldDeadlines $holds,
        private readonly RecipientLookup $lookup,
        private readonly ConnectionRepository $connections,
        private readonly DocumentQueries $queries,
        private readonly DocumentRecorder $recorder,
        private readonly OrderReferences $references,
        private readonly Settings $settings,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array{channel?: string, basis?: string, consent_on?: string} $consent for `alternative`
     * @return array<string, string|int> what was done: `action`, `outcome`, `review` (open or resolved)
     */
    public function act(int $reviewId, string $action, string $actor, string $reason, array $consent = []): array
    {
        return match ($action) {
            self::RECHECK => $this->recheck($reviewId, $actor, $reason),
            self::SEND_ANYWAY => $this->sendAnyway($reviewId, $actor, $reason),
            self::ALTERNATIVE => $this->alternative($reviewId, $actor, $reason, (string) ($consent['channel'] ?? ''), (string) ($consent['basis'] ?? ''), (string) ($consent['consent_on'] ?? '')),
            default => throw new \InvalidArgumentException(Lang::get('hold_action_unknown', ['actions' => implode(', ', self::BEFORE_ISSUE)])),
        };
    }

    /** @return array<string, string|int> */
    public function recheck(int $reviewId, string $actor, ?string $reason): array
    {
        [$item, $connection, $actor, $reason] = $this->open($reviewId, $actor, $reason);
        $participant = ParticipantId::parse((string) ($item->details['peppol_id'] ?? ''))
            ?? throw new \LogicException(Lang::get('hold_no_participant'));
        $result = $this->lookup->lookup($connection, $participant, true);

        if (self::issued($item) && !($result->found() && ($item->details['reason'] ?? null) === 'alternative_ended'
            && !$this->recorder->sendRefused($connection, (string) ($item->details['document_id'] ?? '')))) {
            // Information only: an issued invoice is not sent again (A.19).
            return $this->stillOpen($item, $result->outcome, $actor, $reason);
        }

        if (!$result->found()) {
            return $this->stillOpen($item, $result->outcome, $actor, $reason);
        }

        $this->reviews->resolve($item->id, $actor, $reason, ['action' => self::RECHECK]);

        return ['action' => self::RECHECK, 'outcome' => $result->outcome, 'review' => ReviewItem::RESOLVED, 'review_id' => $item->id];
    }

    /**
     * Issue and try the Peppol send once. The tax authority's guidance (FS FAQ example 42, Part II technical example 9;
     * LB-SK-EINV-SENDFAIL) counts a send refused for an unregistered buyer as the sending duty met; it is still no
     * delivery to the buyer, so K44 records `delivery: failed`.
     *
     * @return array<string, string|int>
     */
    public function sendAnyway(int $reviewId, string $actor, ?string $reason): array
    {
        [$item, $connection, $actor, $reason] = $this->open($reviewId, $actor, $reason);

        if (self::issued($item)) {
            throw new \LogicException(Lang::get('hold_send_after_issue'));
        }

        $row = $this->holdRow($connection, $item);

        DB::connection()->transaction(function () use ($connection, $item, $row, $actor, $reason): void {
            $this->holds->decide($connection, (string) $row->commerce_source, (string) $row->order_local_id, HoldDeadlines::SEND_ANYWAY, $item->id, $actor, [], $this->clock->now());
            $this->reviews->resolve($item->id, $actor, $reason, ['action' => self::SEND_ANYWAY]);
        });

        return ['action' => self::SEND_ANYWAY, 'outcome' => 'decided', 'review' => ReviewItem::RESOLVED, 'review_id' => $item->id];
    }

    /** @return array<string, string|int> */
    public function alternative(int $reviewId, string $actor, ?string $reason, string $channel, string $basis, string $consentOn): array
    {
        [$item, $connection, $actor, $reason] = $this->open($reviewId, $actor, $reason);
        $consent = $this->consent($connection, $channel, $basis, $consentOn);
        $resolution = ['action' => self::ALTERNATIVE, 'path' => $consent['channel'], 'basis' => $consent['basis'], 'consent_on' => $consent['consent_on']];

        if (!self::issued($item)) {
            $row = $this->holdRow($connection, $item);

            DB::connection()->transaction(function () use ($connection, $item, $row, $actor, $reason, $consent, $resolution): void {
                $this->holds->decide($connection, (string) $row->commerce_source, (string) $row->order_local_id, HoldDeadlines::ALTERNATIVE, $item->id, $actor, $consent, $this->clock->now());
                $this->reviews->resolve($item->id, $actor, $reason, $resolution);
            });

            return ['action' => self::ALTERNATIVE, 'outcome' => 'decided', 'review' => ReviewItem::RESOLVED, 'review_id' => $item->id];
        }

        $document = $this->queries->find((string) ($item->details['document_id'] ?? '')) ?? throw new \LogicException(Lang::get('hold_document_missing'));
        $order = null;

        foreach ($document->links as $link) {
            if ($link instanceof DocumentLink && $link->type === DocumentLink::ORDER) {
                $order = $link;
                break;
            }
        }

        $meta = $order === null ? [] : $this->references->metadataFor($connection, $order->source, $order->id);
        $invoice = IssuedInvoice::fromArray((array) ($meta['invoice'] ?? []));

        if ($order === null || $invoice->id === '' || $invoice->id !== $document->externalId) {
            throw new \LogicException(Lang::get('hold_document_missing'));
        }

        if (isset($meta['void'])) {
            throw new \LogicException(Lang::get('hold_invoice_cancelled'));
        }

        // One commit: a review closed meanwhile (resolve() closes only an open one) rolls the decision back.
        DB::connection()->transaction(function () use ($connection, $order, $invoice, $document, $item, $actor, $reason, $consent, $resolution): void {
            try {
                $this->recorder->alternativeDelivery($connection, $order->source, $order->id, $invoice, $document->id,
                    ['actor' => $actor, 'at' => $this->clock->now()->format(DATE_ATOM)] + $consent, BuyerPayload::subjectKeyFor($order->source, $order->id));
            } catch (Transient $e) {
                throw new \LogicException(Lang::get('hold_invoice_cancelled'), 0, $e);
            }

            try {
                $this->reviews->resolve($item->id, $actor, $reason, $resolution + ['invoice_id' => $invoice->id, 'document_id' => $document->id]);
            } catch (\PDOException $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                throw $this->reviews->find($item->id)?->isOpen() === true ? $e : new \LogicException(Lang::get('hold_review_not_open', ['id' => $item->id]), 0, $e);
            }
        });

        return ['action' => self::ALTERNATIVE, 'outcome' => 'delivered', 'review' => ReviewItem::RESOLVED, 'review_id' => $item->id];
    }

    /**
     * The consent the alternative path needs, checked before anything is written (a value the review's resolution
     * would drop silently is refused here instead).
     *
     * @return array{channel: string, basis: string, consent_on: string}
     */
    private function consent(Connection $connection, string $channel, string $basis, string $consentOn): array
    {
        $zone = $this->settings->timeZone($connection);
        $today = $this->clock->now()->setTimezone($zone)->format('Y-m-d');
        $until = self::alternativeEnded($this->settings, $connection, $this->clock->now());

        if ($until !== null) {
            throw new \LogicException(Lang::get('hold_alternative_ended', ['date' => $until]));
        }

        $channel = trim($channel);
        $basis = trim($basis);
        $consentOn = trim($consentOn);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $consentOn, $zone);

        if (!in_array($channel, self::CHANNELS, true) || !in_array($basis, self::BASES, true)
            || $date === false || $date->format('Y-m-d') !== $consentOn || $consentOn > $today) {
            throw new \InvalidArgumentException(Lang::get('hold_consent_invalid', ['channels' => implode(', ', self::CHANNELS), 'bases' => implode(', ', self::BASES)]));
        }

        return ['channel' => $channel, 'basis' => $basis, 'consent_on' => $consentOn];
    }

    /**
     * The last day of the alternative path once it has passed, else null: the transitional regime of § 85o ods. 1
     * ends on `peppol.alternative_until` (LB-SK-EINV-CONSENT).
     */
    public static function alternativeEnded(Settings $settings, Connection $connection, \DateTimeImmutable $now): ?string
    {
        $until = (string) $settings->get($connection, 'peppol.alternative_until', '2030-06-30');

        return $until !== '' && $now->setTimezone($settings->timeZone($connection))->format('Y-m-d') > $until ? $until : null;
    }

    /**
     * A recheck that leaves the review open: its outcome and actor are kept in the review's details, the only place
     * the Reviews tab and an agent see it; the free-text reason (it may name the buyer) only in the review's audit
     * column. A NULL reason (an agent that gave none) drops the previous one.
     *
     * @return array<string, string|int>
     */
    private function stillOpen(ReviewItem $item, string $outcome, string $actor, ?string $reason): array
    {
        $this->reviews->noteRecheck($item->id, ['recheck' => $outcome, 'recheck_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'),
            'recheck_by' => $actor], $reason);

        return ['action' => self::RECHECK, 'outcome' => $outcome, 'review' => ReviewItem::OPEN, 'review_id' => $item->id];
    }

    /**
     * @param string|null $reason null only from an agent that gave none (owner decision: kept as NULL); blank is refused
     * @return array{0: ReviewItem, 1: Connection, 2: string, 3: ?string}
     */
    private function open(int $reviewId, string $actor, ?string $reason): array
    {
        $actor = Actor::check($actor);
        $reason = $reason === null ? null : trim($reason);

        if ($reason === '') {
            throw new \InvalidArgumentException(Lang::get('operator_reason_missing'));
        }

        $item = $this->reviews->find($reviewId);

        if ($item === null || !$item->isOpen() || $item->code !== ReviewRequired::PEPPOL_NO_RECIPIENT) {
            throw new \LogicException(Lang::get('hold_review_not_open', ['id' => $reviewId]));
        }

        return [$item, $this->connections->get($item->connectionId), $actor, $reason];
    }

    /** The order's hold row, the one this review is about (same order id and subject). */
    private function holdRow(Connection $connection, ReviewItem $item): object
    {
        foreach ($this->holds->forOrderId($connection, (string) ($item->details['order_id'] ?? '')) as $row) {
            if (BuyerPayload::subjectKeyFor((string) $row->commerce_source, (string) $row->order_local_id) === $item->subjectKey) {
                return $row;
            }
        }

        throw new \LogicException(Lang::get('hold_row_missing'));
    }

    /**
     * The actions offered as buttons in aFina's Reviews tab and to agents. Empty for a closed item or another code.
     *
     * @return list<string>
     */
    public static function reviewActions(ReviewItem $item): array
    {
        if (!$item->isOpen() || $item->code !== ReviewRequired::PEPPOL_NO_RECIPIENT) {
            return [];
        }

        return self::issued($item) ? self::AFTER_ISSUE : self::BEFORE_ISSUE;
    }

    private static function issued(ReviewItem $item): bool
    {
        return is_string($item->details['invoice_id'] ?? null) && $item->details['invoice_id'] !== '';
    }
}
