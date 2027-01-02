<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Invoice;

/** One row of `efaktura_create_intents`. */
final readonly class CreateIntent
{
    public function __construct(
        public int $id,
        public string $operationKey,
        public string $issueDate,
        public ?string $orderRevision,
        public string $payloadHash,
        public string $status,
        public int $attempt,
        public ?\DateTimeImmutable $attemptAt,
        public ?string $invoiceId,
        public ?string $orderNumber = null,
        /** @var list<string> */
        public array $changedFields = [],
        public ?bool $peppolExpected = null,
        public string $commerceSource = '',
        public string $orderLocalId = '',
        public string $documentType = 'invoice',
        /** @var array{paid_at?: ?string, trigger_at?: ?string, trigger?: string, method?: ?string, delivery_country_assumed?: string} the attempt's build context */
        public array $buildContext = [],
        public ?string $heldFingerprint = null,
        public ?string $acceptedFingerprint = null,
        public ?int $holdReviewId = null,
        /** @var array<string, ?string>|null DocumentRecipient::toArray() of the buyer the attempt was issued to */
        public ?array $recipient = null,
        public string $connectionId = '',
        /** When the attempt's create (not its dry run) was handed to efaktura.sk; null: it cannot have landed */
        public ?\DateTimeImmutable $createSentAt = null,
    ) {
    }

    /** Whether a difference of the order is held and not accepted by a closed review. */
    public function held(): bool
    {
        return $this->heldFingerprint !== null && $this->heldFingerprint !== $this->acceptedFingerprint;
    }

    public static function fromRow(object $row): self
    {
        $at = $row->attempt_at ?? $row->created_at ?? null;

        return new self((int) $row->id, (string) $row->operation_key, substr((string) $row->issue_date, 0, 10), $row->order_revision === null ? null : (string) $row->order_revision,
            (string) $row->payload_hash, (string) $row->status, max(1, (int) ($row->attempt ?? 1)),
            $at === null ? null : new \DateTimeImmutable((string) $at, new \DateTimeZone('UTC')), $row->invoice_id === null ? null : (string) $row->invoice_id,
            ($row->order_number ?? null) === null ? null : (string) $row->order_number,
            array_values(array_filter(explode(',', (string) ($row->changed_fields ?? '')), static fn (string $f) => $f !== '')),
            ($row->peppol_expected ?? null) === null ? null : (bool) $row->peppol_expected,
            (string) ($row->commerce_source ?? ''), (string) ($row->order_local_id ?? ''), (string) ($row->document_type ?? 'invoice'),
            is_string($row->build_context ?? null) ? (array) json_decode($row->build_context, true) : [],
            ($row->held_fingerprint ?? null) === null ? null : (string) $row->held_fingerprint,
            ($row->accepted_fingerprint ?? null) === null ? null : (string) $row->accepted_fingerprint,
            ($row->hold_review_id ?? null) === null ? null : (int) $row->hold_review_id,
            is_string($row->recipient ?? null) ? (array) json_decode($row->recipient, true) : null, (string) ($row->connection_id ?? ''),
            ($row->create_sent_at ?? null) === null ? null : new \DateTimeImmutable((string) $row->create_sent_at, new \DateTimeZone('UTC')));
    }

    /** The `Idempotency-Key` of the attempt: the operation key for the first, `/a<n>` after it (efaktura.sk takes 255). */
    public function idempotencyKey(): string
    {
        return $this->attempt === 1 ? $this->operationKey : $this->operationKey . '/a' . $this->attempt;
    }
}
