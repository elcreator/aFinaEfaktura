<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * Nothing more can happen automatically: a person decides (spec §20.3). ReviewQueue::settle() records it and ends
 * the delivery, or parks it when `parks` is set and a known event (`wakeOn`) can settle it. `subjectKey` names what
 * it is about (`order:<source>:<id>`); `details` holds ids and field names only, never personal data.
 */
final class ReviewRequired extends EfakturaException
{
    public const BUYER_IDS_MISMATCH = 'BUYER_IDS_MISMATCH';
    public const BUYER_ICO_INVALID = 'BUYER_ICO_INVALID';
    public const TOTAL_MISMATCH = 'TOTAL_MISMATCH';
    public const PEPPOL_ELIGIBILITY_UNKNOWN = 'PEPPOL_ELIGIBILITY_UNKNOWN';
    public const PEPPOL_LOOKUP_UNAVAILABLE = 'PEPPOL_LOOKUP_UNAVAILABLE';
    /** A person gave efaktura.sk an order it does not issue under `invoice.scope = peppol_only` (EF17). */
    public const CHOSEN_NOT_PEPPOL = 'CHOSEN_NOT_PEPPOL';

    // Issuing, sending and payments (EF05).
    public const IN_DOUBT_AMBIGUOUS = 'IN_DOUBT_AMBIGUOUS';
    public const IN_DOUBT_PAYLOAD_CHANGED = 'IN_DOUBT_PAYLOAD_CHANGED';
    public const ORDER_CHANGED_AFTER_ISSUE = 'ORDER_CHANGED_AFTER_ISSUE';
    public const LEGAL_DOCUMENT_MISSING = 'LEGAL_DOCUMENT_MISSING';
    public const ISSUED_RECIPIENT_UNKNOWN = 'ISSUED_RECIPIENT_UNKNOWN';
    public const INVOICE_DATE_UNKNOWN = 'INVOICE_DATE_UNKNOWN';
    public const ROUTE_PIN_CONFLICT = 'ROUTE_PIN_CONFLICT';
    public const PEPPOL_NO_RECIPIENT = 'PEPPOL_NO_RECIPIENT';
    public const PEPPOL_PREFLIGHT_FAILED = 'PEPPOL_PREFLIGHT_FAILED';
    public const PEPPOL_NO_CREDIT = 'PEPPOL_NO_CREDIT';
    public const PEPPOL_SEND_FAILED = 'PEPPOL_SEND_FAILED';
    public const SEND_DAY_MISSED = 'SEND_DAY_MISSED';
    public const ISSUE_DATE_TOO_OLD = 'ISSUE_DATE_TOO_OLD';
    public const ORIGINAL_MISSING = 'ORIGINAL_MISSING';
    public const ALREADY_PAID = 'ALREADY_PAID';
    /** One Finance payment stands for two efaktura.sk payments: the package's own and one aFina linked to it meanwhile. */
    public const PAYMENT_LANDED_TWICE = 'PAYMENT_LANDED_TWICE';
    public const DOCUMENT_CHANGED_AFTER_ISSUE = 'DOCUMENT_CHANGED_AFTER_ISSUE';

    // Inbound: webhooks and polling (EF06).
    public const PEPPOL_STATUS_UNKNOWN = 'PEPPOL_STATUS_UNKNOWN';
    // The tax authority refused the invoice report (LB-SK-EINV-REPORT).
    public const REPORT_REJECTED = 'REPORT_REJECTED';
    public const PEPPOL_DELIVERY_FAILED = 'PEPPOL_DELIVERY_FAILED';
    public const PEPPOL_EVENTS_STUCK = 'PEPPOL_EVENTS_STUCK';

    // Exceptions and deadlines (EF07). The issue deadline is LB-SK-EINV-ISSUE; the report deadline is the seller's
    // own setting (LB-SK-EINV-DEADLINE).
    public const ISSUE_DEADLINE_NEAR = 'ISSUE_DEADLINE_NEAR';
    public const ISSUE_DEADLINE_MISSED = 'ISSUE_DEADLINE_MISSED';
    public const REPORT_STATUS_UNKNOWN = 'REPORT_STATUS_UNKNOWN';
    // An invoice delivered on the alternative path is never confirmed SENT, so its payment is not posted (owner decision 8).
    public const PAYMENT_WITHOUT_SENT = 'PAYMENT_WITHOUT_SENT';
    // EF08: refunds and cancelled orders (spec §13).
    public const REFUND_MIXED_RATES = 'REFUND_MIXED_RATES';
    public const REFUND_EXCEEDS_INVOICE = 'REFUND_EXCEEDS_INVOICE';
    public const REFUND_CURRENCY_MISMATCH = 'REFUND_CURRENCY_MISMATCH';
    public const REFUND_TOTAL_MISMATCH = 'REFUND_TOTAL_MISMATCH';
    // ACC-12: aFina's correction ledger refused a credit note before it was sent; efaktura.sk refused one with a code of `refunds.blocked_codes`.
    public const REFUND_CORRECTION_REFUSED = 'REFUND_CORRECTION_REFUSED';
    public const CREDIT_NOTE_BLOCKED = 'CREDIT_NOTE_BLOCKED';
    // EF08c: a refund that waited for its invoice up to `refunds.no_invoice_review_days`.
    public const REFUND_NO_INVOICE = 'REFUND_NO_INVOICE';
    // EF09: the invoice of such a refund appeared later; it still gets no automatic credit note, the operator is told once.
    public const REFUND_INVOICE_APPEARED = 'REFUND_INVOICE_APPEARED';
    public const CANCEL_UNSENT_INVOICE = 'CANCEL_UNSENT_INVOICE';
    public const CANCEL_SENT_INVOICE = 'CANCEL_SENT_INVOICE';
    /** The invoice was cancelled with its order, and the order is active again or money came for it. */
    public const CANCELLED_INVOICE_NEEDED = 'CANCELLED_INVOICE_NEEDED';

    /**
     * @param array<string, mixed> $details
     * @param list<array{source: string, entity_type: string, entity_id: string}> $wakeOn
     */
    /**
     * efaktura.sk did not give a legal date of the invoice (`$fields`: issue_date, delivery_date): the invoice is not
     * recorded, sent or paid on a guessed date; parked on the order.
     *
     * @param array{source: string, entity_type: string, entity_id: string} $orderSubject
     * @param list<string> $fields
     */
    public static function invoiceDateUnknown(string $subjectKey, array $orderSubject, string $invoiceId, string $label, array $fields): self
    {
        return new self(self::INVOICE_DATE_UNKNOWN, "efaktura.sk gives no " . implode(', ', $fields) . " of invoice {$label}; it is not recorded, sent or paid on a guessed date.",
            $subjectKey, ['order_id' => $orderSubject['entity_id'], 'invoice_id' => $invoiceId, 'fields' => $fields], true, [$orderSubject]);
    }

    public function __construct(
        string $errorCode,
        string $message,
        public readonly string $subjectKey,
        public readonly array $details = [],
        public readonly bool $parks = false,
        public readonly array $wakeOn = [],
    ) {
        parent::__construct($errorCode, $message);
    }

    public function retryable(): bool
    {
        return false;
    }
}
