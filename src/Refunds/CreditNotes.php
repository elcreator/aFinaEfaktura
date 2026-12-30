<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Support\Locks;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The credit notes the package issues (table `efaktura_credit_notes`), one per refund part, and one for the whole invoice
 * of a cancelled order (SentInvoiceCredits; `refund_ref` is then `cancel/<invoice id>`). A row is reserved under the
 * invoice's lock before anything is sent, so the credit notes of one invoice never add up past its total; a refusal proven not sent (`failed`) releases its amount until the part is tried again.
 */
final class CreditNotes
{
    public const TABLE = 'efaktura_credit_notes';

    public const PENDING = 'pending';
    public const CREATED = 'created';
    public const FAILED = 'failed';
    /** efaktura.sk takes no more credit notes of the invoice through its API: the amount stays held, a person issues it. */
    public const BLOCKED = 'blocked';

    public function __construct(private readonly ?string $db = null)
    {
    }

    public function find(Connection $connection, string $refundRef): ?CreditNote
    {
        $row = $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('refund_ref', $refundRef)->first();

        return $row === null ? null : CreditNote::hydrate($row);
    }

    /**
     * Reserves the part's amount on the invoice, or answers why not: `exceeds` with what is refunded already when the
     * invoice's total would be passed. A failed row of the same ref is reserved again with the next attempt and the
     * new draft. Runs in its own transaction, outside any other, so the reservation is committed before the send.
     *
     * @param \Closure(): array<string, mixed> $draft built only when a reservation is made
     * @return array{0: ?CreditNote, 1: int} the row (null when refused) and the amount refunded before this part
     */
    public function reserve(Connection $connection, RefundPart $part, string $invoiceId, int $invoiceTotal, \Closure $draft): array
    {
        return $this->locked($connection, $invoiceId, function () use ($connection, $part, $invoiceId, $invoiceTotal, $draft): array {
            $existing = $this->find($connection, $part->ref);

            if ($existing !== null && $existing->status !== self::FAILED) {
                return [$existing, 0];
            }

            $refunded = (int) $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('invoice_id', $invoiceId)
                ->where('status', '!=', self::FAILED)->sum('amount_minor');

            if ($refunded + $part->money->amount_minor > $invoiceTotal) {
                return [null, $refunded];
            }

            $now = Carbon::now();
            $values = ['invoice_id' => $invoiceId, 'amount_minor' => $part->money->amount_minor, 'currency' => $part->money->currency,
                'draft' => json_encode($draft(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'status' => self::PENDING, 'ledger' => true, 'updated_at' => $now];

            if ($existing !== null) {
                $this->db()->table(self::TABLE)->where('id', $existing->id)->update($values + ['attempt' => $existing->attempt + 1]);
            } else {
                $this->db()->table(self::TABLE)->insert($values + [
                    'connection_id' => $connection->id(),
                    'environment' => $connection->environment(),
                    'refund_ref' => $part->ref,
                    'commerce_source' => $part->commerceSource,
                    'order_local_id' => $part->orderLocalId,
                    'created_at' => $now,
                ]);
            }

            return [$this->find($connection, $part->ref), $refunded];
        });
    }

    /**
     * Runs `$do` in a transaction that holds the invoice's credit-note lock.
     *
     * @template T
     * @param \Closure(): T $do
     * @return T
     */
    public function locked(Connection $connection, string $invoiceId, \Closure $do): mixed
    {
        return $this->db()->transaction(function () use ($connection, $invoiceId, $do): mixed {
            Locks::hold($this->db(), 'credit-notes/' . $connection->id() . '/' . rawurlencode($invoiceId));

            return $do();
        });
    }

    /** The row of the invoice whose correction in aFina has this key (CreditCorrections::key()). */
    public function byCorrectionKey(Connection $connection, string $invoiceId, string $key): ?CreditNote
    {
        foreach ($this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('invoice_id', $invoiceId)->orderBy('id')->get() as $found) {
            $row = CreditNote::hydrate($found);

            if (CreditCorrections::key($connection, $row) === $key) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Every row of the invoice, or of the order when given, oldest first.
     *
     * @param array{0: string, 1: string}|null $order commerce source and local id
     * @return list<CreditNote>
     */
    public function rows(Connection $connection, string $invoiceId, ?array $order = null): array
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connection->id())
            ->where($order === null ? ['invoice_id' => $invoiceId] : ['commerce_source' => $order[0], 'order_local_id' => $order[1]])
            ->orderBy('id')->get()->map(static fn (object $row) => CreditNote::hydrate($row))->all();
    }

    /** The row that holds the credit note of efaktura.sk, whatever its invoice. */
    public function holding(Connection $connection, string $creditNoteId): ?CreditNote
    {
        $row = $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('credit_note_id', $creditNoteId)->first();

        return $row === null ? null : CreditNote::hydrate($row);
    }

    /** A blocked row's credit note, issued by hand in efaktura.sk and recorded in aFina; inside locked(). */
    public function adopted(CreditNote $row, IssuedInvoice $credit, string $documentId, string $actor): void
    {
        $this->created($row, $credit);
        $this->update($row, ['document_id' => $documentId, 'adopted_by' => $actor, 'blocked_code' => null]);
    }

    /**
     * The issued credit notes of refunds that are recorded in aFina, oldest first; none of a cancelled order.
     *
     * @return \Generator<int, CreditNote>
     */
    public function issuedForRefunds(Connection $connection): \Generator
    {
        $rows = $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('status', self::CREATED)
            ->whereNotNull('document_id')->where('refund_ref', 'not like', SentInvoiceCredits::REF_PREFIX . '%')->lazyById(200);

        foreach ($rows as $row) {
            yield CreditNote::hydrate($row);
        }
    }

    public function created(CreditNote $row, IssuedInvoice $credit): void
    {
        $this->update($row, ['status' => self::CREATED, 'credit_note_id' => $credit->id, 'credit_note' => json_encode($credit->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'draft' => self::withoutBuyer($row)]);
    }

    /** A refusal proven not sent: the amount is released until the part is tried again. */
    public function failed(CreditNote $row): void
    {
        $this->db()->table(self::TABLE)->where('id', $row->id)->where('attempt', $row->attempt)->where('status', self::PENDING)->update(['status' => self::FAILED, 'draft' => self::withoutBuyer($row), 'updated_at' => Carbon::now()]);
    }

    /**
     * A refusal that `refunds.blocked_codes` names: never tried again, its amount stays held. The code is kept until
     * told() so a redelivery finishes what a stop left undone.
     */
    public function blocked(CreditNote $row, string $code): bool
    {
        return $this->db()->table(self::TABLE)->where('id', $row->id)->where('attempt', $row->attempt)->where('status', self::PENDING)
            ->update(['status' => self::BLOCKED, 'blocked_code' => mb_substr($code, 0, 191), 'draft' => self::withoutBuyer($row), 'updated_at' => Carbon::now()]) > 0;
    }

    /** The blocked row's ledger block and review are done. */
    public function told(CreditNote $row): void
    {
        $this->update($row, ['blocked_code' => null]);
    }

    public function documented(CreditNote $row, string $documentId): void
    {
        $this->update($row, ['document_id' => $documentId]);
    }

    public function sent(CreditNote $row): void
    {
        $this->update($row, ['sent_at' => Carbon::now()]);
    }

    /** Whether a credit note of the invoice was issued, or may still be. */
    public function live(Connection $connection, string $invoiceId): bool
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('invoice_id', $invoiceId)
            ->where('status', '!=', self::FAILED)->exists();
    }

    /** Whether the invoice has any other row than `$ref`, also a refused one: its refund is tried again. */
    public function others(Connection $connection, string $invoiceId, string $ref): bool
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('invoice_id', $invoiceId)->where('refund_ref', '!=', $ref)->exists();
    }

    /** @return list<string> the credit notes of the invoice the package holds already */
    public function creditNoteIds(Connection $connection, string $invoiceId): array
    {
        return array_map('strval', $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('invoice_id', $invoiceId)
            ->whereNotNull('credit_note_id')->pluck('credit_note_id')->all());
    }

    /** The other parts of the invoice of the same amount whose create is still unsettled: each could own a found credit note. */
    public function rivals(Connection $connection, CreditNote $row): int
    {
        return $this->db()->table(self::TABLE)->where('connection_id', $connection->id())->where('invoice_id', $row->invoiceId)->where('id', '!=', $row->id)
            ->where('amount_minor', $row->amountMinor)->where('status', self::PENDING)->whereNull('credit_note_id')->count();
    }

    public function reload(CreditNote $row): CreditNote
    {
        return CreditNote::hydrate($this->db()->table(self::TABLE)->where('id', $row->id)->first());
    }

    /** @param array<string, mixed> $values */
    private function update(CreditNote $row, array $values): void
    {
        $this->db()->table(self::TABLE)->where('id', $row->id)->update($values + ['updated_at' => Carbon::now()]);
    }

    /** The buyer is kept only while the same request may be sent again. */
    private static function withoutBuyer(CreditNote $row): string
    {
        return json_encode(array_diff_key($row->draft, ['customer' => true, 'customer_id' => true]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
