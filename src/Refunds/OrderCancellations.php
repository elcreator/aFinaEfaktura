<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Buyers\BuyerPayload;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Export\OrderReferences;
use Elcreator\aFinaEfaktura\Http\EfakturaClient;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;

/**
 * A cancelled (or deleted) order with an invoice (spec §13.3), decided on the invoice as efaktura.sk shows it now:
 *
 * | invoice                              | action                                                  |
 * |--------------------------------------|---------------------------------------------------------|
 * | none                                 | nothing (null: the order goes the usual way)            |
 * | cancelled in efaktura.sk             | nothing                                                 |
 * | paid or partially paid               | nothing; the refund flow decides                        |
 * | unpaid, not sent                     | review CANCEL_UNSENT_INVOICE (storno only by a person)  |
 * | unpaid, sent through Peppol          | review CANCEL_SENT_INVOICE (a credit note is needed)    |
 *
 * The package never cancels or credits on its own here (owner decision 8). A review is raised once per invoice: the
 * reference keeps which one, so a later update of the order does not raise it again after it was closed.
 */
final class OrderCancellations
{
    public function __construct(private readonly OrderReferences $references, private readonly ReviewQueue $reviews)
    {
    }

    /**
     * @return array<string, mixed>|null the receipt; null when the order has no invoice reference (a create that may
     *         have landed is recovered by the export, as before)
     * @throws EfakturaException
     */
    public function cancelled(Connection $connection, string $source, string $localId, EfakturaClient $client): ?array
    {
        $meta = $this->references->metadataFor($connection, $source, $localId);
        $invoice = IssuedInvoice::fromArray((array) ($meta['invoice'] ?? []));

        if ($invoice->id === '') {
            return null;
        }

        $receipt = ['order_local_id' => $localId, 'invoice_id' => $invoice->id];

        if (is_string($meta['cancel_review'] ?? null)) {
            return $receipt + ['skipped' => 'decided', 'code' => $meta['cancel_review']];
        }

        $current = (array) $client->get('invoices/' . rawurlencode($invoice->id))->data;
        $status = (string) ($current['status'] ?? '');

        if ($status === 'cancelled') {
            return $receipt + ['skipped' => 'invoice_cancelled'];
        }

        if (in_array($status, ['paid', 'partially_paid'], true)) {
            return $receipt + ['skipped' => 'paid'];
        }

        $sent = ($meta['sent'] ?? false) === true || !in_array((string) ($current['peppol_status'] ?? 'not_sent'), ['', 'not_sent'], true);
        $code = $sent ? ReviewRequired::CANCEL_SENT_INVOICE : ReviewRequired::CANCEL_UNSENT_INVOICE;
        $item = $this->reviews->raise($connection->id(), $connection->environment(), $code, BuyerPayload::subjectKeyFor($source, $localId),
            ['order_id' => $localId, 'invoice_id' => $invoice->id] + (is_string($meta['document_id'] ?? null) ? ['document_id' => $meta['document_id']] : []));
        $this->references->update($connection, $source, $localId, ['cancel_review' => $code]);

        return $receipt + ['review' => $code, 'review_id' => $item->id];
    }
}
