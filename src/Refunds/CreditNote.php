<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;

/** A row of `efaktura_credit_notes` (CreditNotes). */
final readonly class CreditNote
{
    /** @param array<string, mixed> $draft */
    public function __construct(
        public int $id,
        public string $refundRef,
        public string $invoiceId,
        public int $amountMinor,
        public string $currency,
        public int $attempt,
        public array $draft,
        public string $status,
        public ?IssuedInvoice $creditNote,
        public ?string $documentId,
        public bool $sent,
        /** The row attempt reserves its correction in aFina's ledger before any send (false: reserved by an earlier version). */
        public bool $ledger = false,
        /** The `refunds.blocked_codes` code of a blocked row until its ledger block and review are done (null after, and before ACC-12). */
        public ?string $blockedCode = null,
        /** Who adopted a credit note issued by hand in efaktura.sk as this row's (CreditNoteAdoptions): the package never sends it. */
        public ?string $adoptedBy = null,
        public string $commerceSource = '',
        public string $orderLocalId = '',
    ) {
    }

    public static function hydrate(object $row): self
    {
        $credit = is_string($row->credit_note) ? json_decode($row->credit_note, true) : null;

        return new self((int) $row->id, (string) $row->refund_ref, (string) $row->invoice_id, (int) $row->amount_minor, (string) $row->currency, (int) $row->attempt,
            (array) json_decode((string) $row->draft, true), (string) $row->status, is_array($credit) ? IssuedInvoice::fromArray($credit) : null,
            $row->document_id === null ? null : (string) $row->document_id, $row->sent_at !== null, (bool) ($row->ledger ?? false),
            isset($row->blocked_code) ? (string) $row->blocked_code : null, isset($row->adopted_by) ? (string) $row->adopted_by : null,
            (string) ($row->commerce_source ?? ''), (string) ($row->order_local_id ?? ''));
    }
}
