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
    ) {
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
            (string) ($row->commerce_source ?? ''), (string) ($row->order_local_id ?? ''), (string) ($row->document_type ?? 'invoice'));
    }

    /** The `Idempotency-Key` of the attempt: the operation key for the first, `/a<n>` after it (efaktura.sk takes 255). */
    public function idempotencyKey(): string
    {
        return $this->attempt === 1 ? $this->operationKey : $this->operationKey . '/a' . $this->attempt;
    }
}
