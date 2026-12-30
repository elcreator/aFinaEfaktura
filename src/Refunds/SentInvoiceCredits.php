<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Documents\DocumentRecorder;
use Elcreator\aFinaEfaktura\Exceptions\ClientError;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\NotFound;
use Elcreator\aFinaEfaktura\Exceptions\PaginationLimit;
use Elcreator\aFinaEfaktura\Exceptions\PolicyRefused;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Exceptions\ValidationFailed;
use Elcreator\aFinaEfaktura\Exceptions\WaitingFor;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Orders\OrderReader;
use Elcreator\aFinaEfaktura\Peppol\PeppolSender;
use Elcreator\aFinaEfaktura\Peppol\SendWindow;
use Elcreator\aFinaEfaktura\Peppol\Transport;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * `credit.cancel` (owner decision 2026-12-19): the credit note that takes back the whole invoice of a cancelled order
 * nobody paid, once efaktura.sk confirmed the invoice as `SENT` (a sent invoice cannot be cancelled, A.10). One per
 * invoice, keyed by it; no payment and no refund is made up. Anything unclear is the review CANCEL_SENT_INVOICE with its
 * `reason` (docs/invoicing.md), and nothing is written.
 *
 * - A send whose outcome is not known is settled first; one still on its way is waited for.
 * - Against a payment or a refund at the same moment: the order's reference holds the claim `void` (by `credit_note`)
 *   before the order and its payments are read. A payment and a refund store their row first and look for the claim
 *   after, so at least one side sees the other and stops. The credit note reserves the invoice's whole total in the
 *   refunds' own ledger, so the two never add up past the invoice.
 * - The claim carries the token of the run that took it. A run that finds its token gone, or a reserved request that
 *   was never sent (a crash), sends nothing: every check runs again.
 * - An order that may have been cancelled before the package did this itself is a person's (CancellationStart): one of
 *   those checks, as a credit note sent through Peppol cannot be taken back. It stops a new credit note only.
 * - Once the request may have landed it is brought to its end whatever becomes of the order: the same request under the
 *   same `Idempotency-Key`, then a look at the invoice's credit notes (CreditNoteIssuer).
 * - The claim stays for good: the credited invoice is never paid, sent or credited again.
 */
final class SentInvoiceCredits
{
    /** What tells a cancelled order's `refund_ref` from a refund's. */
    public const REF_PREFIX = 'cancel/';

    public function __construct(
        private readonly CreditNoteIssuer $issuer,
        private readonly CreditNotes $notes,
        private readonly OrderReferences $references,
        private readonly InvoiceVoider $voider,
        private readonly DocumentRecorder $documents,
        private readonly PeppolSender $sender,
        private readonly Transport $transport,
        private readonly SendWindow $window,
        private readonly OrderReader $orders,
        private readonly Settings $settings,
        private readonly Clock $clock,
        private readonly ?ReviewQueue $reviews = null,
    ) {
    }

    /** The ledger's `refund_ref` of the invoice's full credit note; a refund's ref is URL-encoded, so it never starts so. */
    public static function ref(string $invoiceId): string
    {
        return self::REF_PREFIX . rawurlencode($invoiceId);
    }

    /**
     * @return array<string, mixed> `credited: true` with the credit note, or `skipped`: `paid` (the refund flow decides),
     *         `invoice_cancelled`
     * @throws WaitingFor AWAITING_SENT
     * @throws ReviewRequired CANCEL_SENT_INVOICE, and the reviews of the issued credit note's record and send
     * @throws EfakturaException Transient, InDoubt, SendDeferred and the like: run again later
     */
    public function credit(Connection $connection, string $source, string $localId, IssuedInvoice $invoice, EfakturaClient $client): array
    {
        $row = $this->notes->find($connection, self::ref($invoice->id));
        $fresh = $row === null || $row->status === CreditNotes::FAILED;

        if ($fresh) {
            $token = bin2hex(random_bytes(8));
            $row = $this->open($connection, $source, $localId, $invoice, $client, $token);

            if (!$row instanceof CreditNote) {
                return $row;
            }
        } else {
            $token = $this->references->metadataFor($connection, $source, $localId)['void']['token'] ?? null;
        }

        if ($row->creditNote !== null && $row->adoptedBy !== null) {
            // Issued by hand and adopted (CreditNoteAdoptions) before blockedTold(): the invoice closes, nothing is sent.
            $this->references->credited($connection, $source, $localId, $this->clock->now(), ['credit_note' => $row->creditNote->id, 'settled' => true]);

            return ['credited' => true, 'credit_note_id' => $row->creditNote->id, 'number' => $row->creditNote->label(), 'document_id' => $row->documentId];
        }

        if ($row->creditNote === null && $row->status === CreditNotes::BLOCKED) {
            if ($row->blockedCode === null) {
                return ['skipped' => 'blocked']; // its review is raised; a person issues it in efaktura.sk
            }

            // The worker stopped before the ledger block or the review: done now.
            throw $this->blocked($source, $localId, $invoice,
                $this->issuer->blockedReview($connection, $this->part($source, $localId, $invoice, new Money($row->amountMinor, $row->currency)), $row));
        }

        $credit = $row->creditNote ?? $this->issue($connection, $source, $localId, $invoice, $client, $row, $fresh, $token);

        return $this->finish($connection, $source, $localId, $invoice, $row, $credit);
    }

    /**
     * Every check of a new credit note, then the reserved row; or the receipt when there is nothing to credit.
     *
     * @return CreditNote|array<string, mixed>
     * @throws EfakturaException
     */
    private function open(Connection $connection, string $source, string $localId, IssuedInvoice $invoice, EfakturaClient $client, string $token): CreditNote|array
    {
        $this->confirmSent($connection, $source, $localId, $invoice);
        $this->window->beforeCreate($connection);
        $now = $this->clock->now();
        $this->references->claimCredit($connection, $source, $localId, $token, $now, $now->modify('-' . $this->staleSeconds($connection) . ' seconds'));
        $opened = null;

        try {
            $original = (array) $client->get('invoices/' . rawurlencode($invoice->id))->data;
            $this->reviews?->paymentsRead($connection->id(), $invoice->id, $original);
            $current = IssuedInvoice::fromApi($original, $invoice->currency);

            if ($current->status === 'cancelled' || $current->status === 'paid') {
                return ['skipped' => $current->status === 'paid' ? 'paid' : 'invoice_cancelled'];
            }

            $items = $this->reversal($connection, $source, $localId, $invoice, $original, $current);
            $this->assertNoCredits($connection, $source, $localId, $invoice, $client);
            $blocked = $this->voider->blocked($connection, $source, $localId, $invoice); // last: right before the write

            if ($blocked !== null) {
                throw $this->review($source, $localId, $invoice, $blocked);
            }

            $reserved = false;
            [$row] = $this->notes->reserve($connection, $this->part($source, $localId, $invoice, new Money($current->totalMinor, $current->currency)), $invoice->id, $current->totalMinor,
                function () use ($connection, $original, $items, $invoice, &$reserved): array {
                    $reserved = true;

                    return $this->issuer->request($connection, $original, $items, $invoice->deliveryDate ?? $this->window->today($connection));
                });

            if ($row === null) {
                throw $this->review($source, $localId, $invoice, 'credit_note');
            }

            if (!$reserved) {
                throw new Transient(Transient::UNKNOWN, 'Another worker is crediting this invoice right now.', null, false);
            }

            return $opened = $row;
        } finally {
            if ($opened === null) {
                $this->references->releaseVoid($connection, $source, $localId, $token);
            }
        }
    }

    /**
     * The invoice's own send comes first: one whose answer was lost is looked up by its operation and recorded as any
     * other, one on its way is waited for. Only `SENT`, read now, goes on.
     *
     * @throws EfakturaException
     */
    private function confirmSent(Connection $connection, string $source, string $localId, IssuedInvoice $invoice): void
    {
        $meta = $this->references->metadataFor($connection, $source, $localId);
        $documentId = is_string($meta['document_id'] ?? null) ? $meta['document_id'] : '';

        if ($documentId === '' || !$this->documents->has($documentId)) {
            throw $this->review($source, $localId, $invoice, 'not_recorded');
        }

        $status = $this->transport->status($connection, $invoice->id);

        if (($meta['sent'] ?? false) !== true && $status->dispatched()) {
            // Not a send of the package (sent by hand in efaktura.sk): that person decides.
            if (!isset($meta['sending'])) {
                throw $this->review($source, $localId, $invoice, 'sent_elsewhere');
            }

            $this->sender->send($connection, $this->orders->readAny($connection, $localId), $invoice, $documentId);
        }

        if ($status->sent()) {
            return;
        }

        if ($status->dispatched() && !$status->failed()) {
            throw new WaitingFor(WaitingFor::AWAITING_SENT, "The Peppol send of invoice {$invoice->label()} is not settled yet; the invoice of the cancelled order {$localId} is credited once it is.",
                [['source' => $source, 'entity_type' => 'order', 'entity_id' => $localId], DocumentRecorder::originalSubject($connection->id(), $invoice->id)]);
        }

        throw $this->review($source, $localId, $invoice, $status->failed() ? 'send_failed' : 'send_unclear');
    }

    /**
     * @param array<string, mixed> $original
     * @return list<array<string, mixed>> the credit note's lines
     * @throws ReviewRequired
     */
    private function reversal(Connection $connection, string $source, string $localId, IssuedInvoice $invoice, array $original, IssuedInvoice $current): array
    {
        if ($current->status === 'partially_paid' || (is_array($original['payments'] ?? null) && $original['payments'] !== [])) {
            throw $this->review($source, $localId, $invoice, 'payment');
        }

        if ($current->status !== InvoiceVoider::UNPAID) {
            throw $this->review($source, $localId, $invoice, 'status_unknown');
        }

        $changed = $invoice->changedSince($current);

        if ($changed !== []) {
            throw $this->review($source, $localId, $invoice, 'changed', ['fields' => $changed]);
        }

        return InvoiceReversal::items($original, $current, $this->issuer->sign($connection)) ?? throw $this->review($source, $localId, $invoice, 'lines');
    }

    /**
     * A credit note of the invoice: the package's for a refund (also one refused, as it is tried again) or one made in
     * efaktura.sk. That list is read whole, as a credit note made by hand need not carry the order number.
     *
     * @throws EfakturaException
     */
    private function assertNoCredits(Connection $connection, string $source, string $localId, IssuedInvoice $invoice, EfakturaClient $client): void
    {
        if ($this->notes->others($connection, $invoice->id, self::ref($invoice->id))) {
            throw $this->review($source, $localId, $invoice, 'credit_note');
        }

        try {
            $rows = $client->paginate('invoices', ['type' => 'credit_note']);
        } catch (PaginationLimit) {
            throw $this->review($source, $localId, $invoice, 'credit_notes_unread');
        }

        $number = $invoice->orderNumber ?? '';
        $ids = [];

        foreach ($rows as $row) {
            if (!is_array($row) || ($row['type'] ?? null) !== 'credit_note' || ($row['status'] ?? null) === 'cancelled') {
                continue;
            }

            $of = $row['original_invoice_id'] ?? null;

            // One that does not name its invoice is told by the order number.
            if ($of === $invoice->id || (!is_string($of) && $number !== '' && (string) ($row['order_number'] ?? '') === $number)) {
                $ids[] = (string) ($row['id'] ?? '');
            }
        }

        if ($ids !== []) {
            throw $this->review($source, $localId, $invoice, 'credit_note', ['invoice_ids' => array_slice($ids, 0, 20)]);
        }
    }

    /**
     * @param bool $fresh the row was reserved by this run, after every check
     * @throws EfakturaException
     */
    private function issue(Connection $connection, string $source, string $localId, IssuedInvoice $invoice, EfakturaClient $client, CreditNote $row, bool $fresh, ?string $token): IssuedInvoice
    {
        $guard = function (OperationContext $context) use ($connection, $source, $localId, $row, $fresh, $token): ?EfakturaException {
            if ($fresh) {
                $now = $this->notes->reload($row);
                $ours = ($this->references->metadataFor($connection, $source, $localId)['void']['token'] ?? null) === $token
                    && $now->status === CreditNotes::PENDING && $now->attempt === $row->attempt;
            } else {
                $ours = $context->attempt > 1; // else it was never sent, and its checks may be out of date
            }

            return $ours ? null : new Transient(Transient::UNKNOWN, 'The credit note of the cancelled order was not sent; its checks run again.', null, false);
        };

        try {
            return $this->issuer->create($connection, $this->part($source, $localId, $invoice, new Money($row->amountMinor, $row->currency)), $row, $client, $guard);
        } catch (ReviewRequired $e) {
            if ($e->errorCode === ReviewRequired::REFUND_CORRECTION_REFUSED) {
                $this->references->releaseVoid($connection, $source, $localId, $token);

                throw $this->review($source, $localId, $invoice, 'correction_refused', ['correction_reason' => $e->details['correction_reason'] ?? null]);
            }

            if ($e->errorCode === ReviewRequired::CREDIT_NOTE_BLOCKED) {
                throw $this->blocked($source, $localId, $invoice, $e);
            }

            // It may be there and nothing more can be found out: the invoice stays closed.
            $this->references->credited($connection, $source, $localId, $this->clock->now(), ['settled' => true]);

            throw $this->review($source, $localId, $invoice, 'credit_unclear', ['invoice_ids' => $e->details['invoice_ids'] ?? []]);
        } catch (EfakturaException $e) {
            if ($this->notes->reload($row)->status === CreditNotes::FAILED) {
                $this->references->releaseVoid($connection, $source, $localId, $token);

                if ($e instanceof ValidationFailed || $e instanceof PolicyRefused || $e instanceof NotFound || $e instanceof ClientError) {
                    throw $this->review($source, $localId, $invoice, 'refused', ['code' => $e->apiCode ?? $e->errorCode]);
                }
            }

            throw $e;
        }
    }

    /**
     * The issued credit note: the claim first, so no payment passes any more, then K44 and the Peppol send.
     *
     * @return array<string, mixed>
     * @throws EfakturaException
     */
    private function finish(Connection $connection, string $source, string $localId, IssuedInvoice $invoice, CreditNote $row, IssuedInvoice $credit): array
    {
        $done = fn (array $changes) => $this->references->credited($connection, $source, $localId, $this->clock->now(), $changes);
        $done(['credit_note' => $credit->id]);
        $row = $this->notes->reload($row);

        try {
            $documentId = $row->documentId ?? $this->documents->recordCreditNote($connection, $source, $localId, $credit,
                (string) ($this->references->metadataFor($connection, $source, $localId)['document_id'] ?? ''), true, null);

            if ($row->documentId === null) {
                $this->notes->documented($row, $documentId);
            }

            $receipt = ['credit_note_id' => $credit->id, 'number' => $credit->label(), 'document_id' => $documentId]
                + $this->issuer->recordCorrection($connection, $this->part($source, $localId, $invoice, new Money($row->amountMinor, $row->currency)), $row, $documentId, $credit);

            if (!self::reverses($credit, $invoice, $row->amountMinor)) {
                throw $this->review($source, $localId, $invoice, 'total_mismatch', ['credit_note_id' => $credit->id, 'document_id' => $documentId]);
            }

            if (!$row->sent && !$this->documents->sendRefused($connection, $documentId)) {
                $receipt['sent'] = $this->sender->send($connection, $this->orders->readAny($connection, $localId), $credit, $documentId, function () use ($documentId, $row): void {
                    $this->documents->creditSubmitted($documentId);
                    $this->notes->sent($row);
                })['status'];
            }
        } catch (ReviewRequired $e) {
            if (!$e->parks) {
                $done(['settled' => true]); // a person has it: a later order event starts nothing again
            }

            throw $e;
        }

        $done(['settled' => true]);

        return ['credited' => true] + $receipt;
    }

    /** Whether the issued credit note takes back exactly the invoice's total, tax base and VAT. */
    private static function reverses(IssuedInvoice $credit, IssuedInvoice $invoice, int $totalMinor): bool
    {
        $same = static fn (?int $a, ?int $b): bool => $a === null || $b === null || abs($a) === abs($b);

        return $credit->totalMinor !== null && abs($credit->totalMinor) === $totalMinor && $same($credit->baseMinor, $invoice->baseMinor) && $same($credit->vatMinor, $invoice->vatMinor);
    }

    private function part(string $source, string $localId, IssuedInvoice $invoice, Money $total): RefundPart
    {
        return new RefundPart($source, $localId, $total, $this->clock->now(), self::ref($invoice->id), null, '', cancellation: true);
    }

    /** @param array<string, mixed> $details */
    /** A person issues the credit note in efaktura.sk: once the review exists, blockedTold() closes the invoice. */
    private function blocked(string $source, string $localId, IssuedInvoice $invoice, ReviewRequired $e): ReviewRequired
    {
        return $this->review($source, $localId, $invoice, 'blocked', array_diff_key($e->details, ['order_id' => true, 'order_hash' => true, 'invoice_id' => true]));
    }

    /**
     * The `blocked` review is raised: the invoice stays closed, and the row's code is cleared, as the cancellation is not
     * credited again after that. Until then a redelivery raises the review again.
     */
    public function blockedTold(Connection $connection, string $source, string $localId, IssuedInvoice $invoice): void
    {
        $this->references->credited($connection, $source, $localId, $this->clock->now(), ['settled' => true]);
        $row = $this->notes->find($connection, self::ref($invoice->id));

        if ($row !== null) {
            $this->notes->told($row);
        }
    }

    private function review(string $source, string $localId, IssuedInvoice $invoice, string $reason, array $details = []): ReviewRequired
    {
        return new ReviewRequired(ReviewRequired::CANCEL_SENT_INVOICE, "The sent invoice {$invoice->label()} of the cancelled order {$localId} was not credited automatically ({$reason}).",
            BuyerPayload::subjectKeyFor($source, $localId), ['order_id' => $localId, 'invoice_id' => $invoice->id, 'reason' => $reason] + $details);
    }

    /** Age after which a claim without a reserved row is a crashed run's: longer than its few requests take. */
    private function staleSeconds(Connection $connection): int
    {
        return 5 * (int) $this->settings->get($connection, 'http.timeout', 30) + (int) $this->settings->get($connection, 'operations.absent_margin_seconds', 120);
    }
}
