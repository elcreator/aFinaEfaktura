<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * A cancelled (or deleted) order with an invoice (spec §13.3), decided on the invoice as efaktura.sk shows it now:
 *
 * | invoice                              | action                                                  |
 * |--------------------------------------|---------------------------------------------------------|
 * | none                                 | nothing (null: the order goes the usual way)            |
 * | cancelled or credited in full        | nothing                                                 |
 * | paid                                 | nothing; the refund flow decides                        |
 * | unpaid, not sent through Peppol      | cancelled (InvoiceVoider), or CANCEL_UNSENT_INVOICE     |
 * | unpaid, sent through Peppol          | credited (SentInvoiceCredits), or CANCEL_SENT_INVOICE   |
 *
 * The package does so only with `orders.cancel_mode = auto` (owner decision, 2026-12-19, in place of decision 8), only
 * for an order the shop shows as cancelled (one deleted or gone is a review) since the package does this
 * (CancellationStart: an older cancellation is a review), and only when nothing speaks against it;
 * with `review` a person decides always. A review is raised once per cancellation: the reference keeps which one
 * (`cancel_review`), so a later update of the order does not raise it again after it was closed, nor cancels what a
 * person decided to keep.
 */
final class OrderCancellations
{
    public const AUTO = 'auto';

    public function __construct(
        private readonly OrderReferences $references,
        private readonly ReviewQueue $reviews,
        private readonly InvoiceVoider $voider,
        private readonly SentInvoiceCredits $credits,
        private readonly Settings $settings,
        private readonly CancellationStart $start,
    ) {
    }

    /** Whether the package may cancel an invoice itself; any other value of `orders.cancel_mode` asks a person. */
    public function auto(Connection $connection): bool
    {
        return $this->settings->get($connection, 'orders.cancel_mode', self::AUTO) === self::AUTO;
    }

    /** Whether the order's invoice is recorded here (its K44 document), so no create is left to settle. */
    public function recorded(Connection $connection, string $source, string $localId): bool
    {
        return is_string($this->references->metadataFor($connection, $source, $localId)['document_id'] ?? null);
    }

    /**
     * @param bool $present the order is there and cancelled, not deleted or gone
     * @return array<string, mixed>|null the receipt; null when the order has no invoice reference (a create that may
     *         have landed is recovered by the export, as before)
     * @throws EfakturaException
     */
    public function cancelled(Connection $connection, string $source, string $localId, EfakturaClient $client, bool $present = false): ?array
    {
        $meta = $this->references->metadataFor($connection, $source, $localId);
        $invoice = IssuedInvoice::fromArray((array) ($meta['invoice'] ?? []));

        if ($invoice->id === '') {
            return null;
        }

        $receipt = ['order_local_id' => $localId, 'invoice_id' => $invoice->id];
        $void = $this->references->voidState($connection, $source, $localId);

        if (self::crediting($meta)) {
            return $this->credit($connection, $source, $localId, $invoice, $client);
        }

        if ($void === OrderReferences::VOID_DONE) {
            if (isset($meta['void']['restored'])) {
                $this->references->update($connection, $source, $localId, ['void' => array_diff_key($meta['void'], ['restored' => true])]);
            }

            return $receipt + ['skipped' => OrderReferences::voidedAs($meta)];
        }

        // A storno that began is always brought to its end first.
        if ($void === OrderReferences::VOID_PENDING) {
            return $this->void($connection, $source, $localId, $invoice, $client);
        }

        if (is_string($meta['cancel_review'] ?? null)) {
            return $receipt + ['skipped' => 'decided', 'code' => $meta['cancel_review']];
        }

        if ($present && $this->auto($connection)) {
            return $this->void($connection, $source, $localId, $invoice, $client);
        }

        $current = (array) $client->get('invoices/' . rawurlencode($invoice->id))->data;
        $this->reviews->paymentsRead($connection->id(), $invoice->id, $current);
        $status = (string) ($current['status'] ?? '');

        if ($status === 'cancelled') {
            return $receipt + ['skipped' => 'invoice_cancelled'];
        }

        if (in_array($status, ['paid', 'partially_paid'], true)) {
            return $receipt + ['skipped' => 'paid'];
        }

        $sent = ($meta['sent'] ?? false) === true || !in_array((string) ($current['peppol_status'] ?? 'not_sent'), ['', 'not_sent'], true);

        return $receipt + $this->review($connection, $source, $localId, $invoice, $sent ? ReviewRequired::CANCEL_SENT_INVOICE : ReviewRequired::CANCEL_UNSENT_INVOICE,
            is_string($meta['document_id'] ?? null) ? ['document_id' => $meta['document_id']] : []);
    }

    /**
     * An order that is not cancelled (any more). Null when nothing was cancelled, so it goes the usual way; else the
     * receipt: its cancelled or credited invoice is never sent, and a person is told once that the order needs another one.
     *
     * @return array<string, mixed>|null
     * @throws EfakturaException
     */
    public function active(Connection $connection, OrderSnapshot $order, EfakturaClient $client): ?array
    {
        // In every mode: `orders.cancel_mode` may become `auto` later.
        $this->start->seenOpen($connection, $order);
        $source = $order->source;
        $localId = $order->localId;
        $meta = $this->references->metadataFor($connection, $source, $localId);
        $invoice = IssuedInvoice::fromArray((array) ($meta['invoice'] ?? []));
        $void = $this->references->voidState($connection, $source, $localId);

        if ($void === OrderReferences::VOID_PENDING || self::crediting($meta)) {
            $settled = self::crediting($meta) ? $this->credit($connection, $source, $localId, $invoice, $client) : $this->void($connection, $source, $localId, $invoice, $client);
            $meta = $this->references->metadataFor($connection, $source, $localId);

            if ($this->references->voidState($connection, $source, $localId) !== OrderReferences::VOID_DONE) {
                return $settled; // nothing was cancelled
            }
        } elseif ($void === null) {
            // The next cancellation is another one and is decided anew.
            if (isset($meta['cancel_review']) && $this->auto($connection)) {
                $this->references->update($connection, $source, $localId, ['cancel_review' => null]);
            }

            return null;
        }

        $receipt = ['order_local_id' => $localId, 'invoice_id' => $invoice->id, 'skipped' => OrderReferences::voidedAs($meta)];

        if (isset($meta['void']['restored'])) {
            return $receipt;
        }

        $item = $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::CANCELLED_INVOICE_NEEDED, BuyerPayload::subjectKeyFor($source, $localId),
            ['order_id' => $localId, 'invoice_id' => $invoice->id, 'reason' => 'order_restored']);
        $this->references->update($connection, $source, $localId, ['void' => $meta['void'] + ['restored' => true]]);

        return $receipt + ['review' => ReviewRequired::CANCELLED_INVOICE_NEEDED, 'review_id' => $item->id];
    }

    /**
     * Money came for an order whose invoice is cancelled or credited in full: nothing is posted, and a person decides.
     *
     * @param array<string, mixed> $receipt the exporter's
     * @return array<string, mixed>
     */
    public function paidAfter(Connection $connection, string $source, string $localId, array $receipt, int $amountMinor): array
    {
        $item = $this->reviews->raise($connection->id(), $connection->environment(), ReviewRequired::CANCELLED_INVOICE_NEEDED, BuyerPayload::subjectKeyFor($source, $localId),
            ['order_id' => $localId, 'invoice_id' => $receipt['invoice_id'] ?? null, 'reason' => 'payment', 'amount_minor' => $amountMinor]);

        return $receipt + ['review' => ReviewRequired::CANCELLED_INVOICE_NEEDED, 'review_id' => $item->id];
    }

    /**
     * @return array<string, mixed>
     * @throws EfakturaException
     */
    private function void(Connection $connection, string $source, string $localId, IssuedInvoice $invoice, EfakturaClient $client): array
    {
        $receipt = ['order_local_id' => $localId, 'invoice_id' => $invoice->id];

        try {
            return $receipt + $this->voider->void($connection, $source, $localId, $invoice, $client);
        } catch (ReviewRequired $e) {
            if ($e->errorCode === ReviewRequired::CANCEL_SENT_INVOICE && $this->auto($connection)) {
                return $this->credit($connection, $source, $localId, $invoice, $client);
            }

            return $receipt + $this->review($connection, $source, $localId, $invoice, $e->errorCode, $e->details);
        }
    }

    /**
     * A credit note that began (or may have) is always brought to its end: issued, recorded and sent.
     *
     * @param array<string, mixed> $meta
     */
    private static function crediting(array $meta): bool
    {
        return OrderReferences::byCreditNote($meta) && ($meta['void']['settled'] ?? false) !== true;
    }

    /**
     * @return array<string, mixed>
     * @throws EfakturaException also the reviews of an issued credit note's record and send
     */
    private function credit(Connection $connection, string $source, string $localId, IssuedInvoice $invoice, EfakturaClient $client): array
    {
        $receipt = ['order_local_id' => $localId, 'invoice_id' => $invoice->id];

        try {
            return $receipt + $this->credits->credit($connection, $source, $localId, $invoice, $client);
        } catch (ReviewRequired $e) {
            if ($e->errorCode !== ReviewRequired::CANCEL_SENT_INVOICE) {
                throw $e;
            }

            $review = $this->review($connection, $source, $localId, $invoice, $e->errorCode, $e->details);

            if (($e->details['reason'] ?? null) === 'blocked') {
                $this->credits->blockedTold($connection, $source, $localId, $invoice);
            }

            return $receipt + $review;
        }
    }

    /**
     * @param array<string, mixed> $details
     * @return array<string, mixed>
     */
    private function review(Connection $connection, string $source, string $localId, IssuedInvoice $invoice, string $code, array $details): array
    {
        $item = $this->reviews->raise($connection->id(), $connection->environment(), $code, BuyerPayload::subjectKeyFor($source, $localId),
            ['order_id' => $localId, 'invoice_id' => $invoice->id] + $details);
        $reason = $details['reason'] ?? null;

        // An order taken back is cancelled no more: the next cancellation is decided anew.
        if ($reason !== 'order_restored') {
            $this->references->update($connection, $source, $localId, ['cancel_review' => $code]);
        }

        return ['review' => $code, 'review_id' => $item->id] + ($reason === null ? [] : ['reason' => $reason]);
    }
}
