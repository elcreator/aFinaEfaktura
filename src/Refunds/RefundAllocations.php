<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Support\Lang;
use Elcreator\aFinaEfaktura\Support\Locks;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The refunds of invoices of several VAT rates or treatments, allocated by a person to the invoice's lines (ACC-13,
 * table `efaktura_refund_allocations`, LineAllocation). A refund is `open` until a person proposes an allocation,
 * `proposed` until the same person or another confirms exactly that proposal, then `confirmed`: only then does
 * CreditNoteIssuer issue its credit note from it, after checking it again against the invoice as it is then.
 *
 * Proposals and confirmations are checked under the invoice's credit-note lock, so two refunds never take more of one
 * line between them than it had.
 */
final class RefundAllocations
{
    public const TABLE = 'efaktura_refund_allocations';

    public const OPEN = 'open';
    public const PROPOSED = 'proposed';
    public const CONFIRMED = 'confirmed';

    public function __construct(private readonly ?string $db = null)
    {
    }

    public function find(string $connectionId, string $refundRef): ?object
    {
        return self::hydrate($this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('refund_ref', $refundRef)->first());
    }

    public function forSubject(string $connectionId, string $subject): ?object
    {
        return self::hydrate($this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('review_subject', $subject)->first());
    }

    /**
     * Opens the refund for a person, or opens it again: lines that changed since a proposal drop it, and a confirmed
     * refund found stale goes back to `open` with its last allocation kept to start from. A proposal waiting for its
     * confirmation on the same lines and credit notes is kept (the refund runs again whenever its order changes).
     *
     * @param list<array<string, mixed>> $lines as LineAllocation::lines() gives them
     * @param list<string> $credits the invoice's credit notes in efaktura.sk the package did not issue
     */
    public function open(Connection $connection, RefundPart $part, string $refundedOn, string $invoiceId, bool $gross, array $lines, array $credits, string $reason, string $subject): object
    {
        return $this->db()->transaction(function () use ($connection, $part, $refundedOn, $invoiceId, $gross, $lines, $credits, $reason, $subject): object {
            $this->lock($connection->id(), $invoiceId);
            $row = $this->find($connection->id(), $part->ref);
            $now = Carbon::now();
            $values = ['invoice_id' => $invoiceId, 'prices_include_vat' => $gross, 'lines' => self::json($lines), 'credits' => self::json($credits), 'reason' => $reason,
                'review_subject' => $subject, 'updated_at' => $now];

            if ($row === null) {
                $this->db()->table(self::TABLE)->insert($values + [
                    'connection_id' => $connection->id(), 'environment' => $connection->environment(), 'refund_ref' => $part->ref,
                    'commerce_source' => $part->commerceSource, 'order_local_id' => $part->orderLocalId,
                    'amount_minor' => $part->money->amount_minor, 'currency' => $part->money->currency, 'refunded_on' => $refundedOn, 'status' => self::OPEN, 'created_at' => $now,
                ]);
            } else {
                $same = array_column($row->lines, 'fingerprint') === array_column($lines, 'fingerprint') && $row->invoice_id === $invoiceId;

                if ($same && $row->status === self::PROPOSED && $row->credits === $credits) {
                    return $row;
                }

                $this->db()->table(self::TABLE)->where('id', $row->id)->update($values + ['status' => self::OPEN, 'proposal' => null, 'items' => null,
                    'confirmed_by' => null, 'confirmed_at' => null] + ($same ? [] : ['allocation' => null, 'proposed_by' => null]));
            }

            return $this->find($connection->id(), $part->ref);
        });
    }

    /**
     * The invoice's lines can no longer be read: an allocation of the refund, proposed or confirmed, is dropped with
     * them and nothing can be allocated until they can be, so a person closing the review ends the refund.
     *
     * @param list<string> $credits
     */
    public function unreadable(string $connectionId, string $refundRef, string $invoiceId, array $credits, string $reason): void
    {
        $this->db()->transaction(function () use ($connectionId, $refundRef, $invoiceId, $credits, $reason): void {
            $this->lock($connectionId, $invoiceId);
            $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('refund_ref', $refundRef)->update(['invoice_id' => $invoiceId,
                'lines' => self::json([]), 'credits' => self::json($credits), 'reason' => $reason, 'status' => self::OPEN, 'allocation' => null, 'items' => null,
                'proposal' => null, 'proposed_by' => null, 'confirmed_by' => null, 'confirmed_at' => null, 'updated_at' => Carbon::now()]);
        });
    }

    /**
     * Proposes the credit note's lines for `$input`, checked against what the package's confirmed refunds of the invoice
     * take of each line. The refund stays open for a confirmation.
     *
     * @throws \InvalidArgumentException a message for the operator; nothing is stored
     */
    public function propose(object $row, string $input, string $actor, int $sign): object
    {
        return $this->db()->transaction(function () use ($row, $input, $actor, $sign): object {
            $this->lock($row->connection_id, $row->invoice_id);
            $row = $this->live($row);

            if ($row->status === self::CONFIRMED) {
                throw new \InvalidArgumentException(Lang::get('allocation_confirmed_already'));
            }

            $this->assertNotCredited($row);
            $proposal = LineAllocation::propose($row->lines, $row->prices_include_vat, LineAllocation::parse($input, $row->currency),
                $this->consumed($row->connection_id, $row->invoice_id, $row->refund_ref), $row->amount_minor, $row->currency, $sign);
            $this->db()->table(self::TABLE)->where('id', $row->id)->update(['status' => self::PROPOSED, 'allocation' => self::json($proposal['allocation']),
                'items' => self::json($proposal['items']), 'proposal' => $proposal['proposal'], 'proposed_by' => $actor, 'updated_at' => Carbon::now()]);

            return $this->live($row);
        });
    }

    /**
     * Confirms the proposal shown as `$code`, after checking it again against the other refunds of the invoice now: a
     * proposal that changed meanwhile is stored anew and refused, so a person confirms only what they saw. `$then` runs in
     * the same transaction (closing the review), so the confirmation stands only with it.
     *
     * @throws \InvalidArgumentException a message for the operator
     */
    public function confirm(object $row, string $code, string $actor, int $sign, ?\Closure $then = null): object
    {
        return $this->db()->transaction(function () use ($row, $code, $actor, $sign, $then): object {
            $this->lock($row->connection_id, $row->invoice_id);
            $row = $this->live($row);

            if ($row->status !== self::PROPOSED || $row->proposal === null) {
                throw new \InvalidArgumentException(Lang::get($row->status === self::CONFIRMED ? 'allocation_confirmed_already' : 'allocation_none_proposed'));
            }

            if (strtoupper(trim($code)) !== $row->proposal) {
                throw new \InvalidArgumentException(Lang::get('allocation_code_differs'));
            }

            $this->assertNotCredited($row);
            $now = LineAllocation::propose($row->lines, $row->prices_include_vat, (array) $row->allocation, $this->consumed($row->connection_id, $row->invoice_id, $row->refund_ref),
                $row->amount_minor, $row->currency, $sign);

            if ($now['proposal'] !== $row->proposal) {
                $this->db()->table(self::TABLE)->where('id', $row->id)->update(['items' => self::json($now['items']), 'proposal' => $now['proposal'], 'updated_at' => Carbon::now()]);

                throw new \InvalidArgumentException(Lang::get('allocation_changed'));
            }

            $this->db()->table(self::TABLE)->where('id', $row->id)->update(['status' => self::CONFIRMED, 'confirmed_by' => $actor, 'confirmed_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            $then === null || $then();

            return $this->live($row);
        });
    }

    /**
     * What the package's other confirmed refunds of the invoice take of each line.
     *
     * @return array<int, int>
     */
    public function consumed(string $connectionId, string $invoiceId, string $exceptRef): array
    {
        $consumed = [];

        foreach ($this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('invoice_id', $invoiceId)->where('status', self::CONFIRMED)
            ->where('refund_ref', '!=', $exceptRef)->pluck('allocation') as $allocation) {
            $consumed = LineAllocation::add($consumed, (array) json_decode((string) $allocation, true));
        }

        return $consumed;
    }

    /**
     * A credit note of the package on the invoice that no confirmed allocation accounts for (a cancelled order's, or
     * one issued before allocations): what it took of each line is not known, so nothing more is allocated.
     */
    public function creditedOtherwise(string $connectionId, string $invoiceId, string $exceptRef): bool
    {
        $allocated = $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('invoice_id', $invoiceId)->where('status', self::CONFIRMED)->pluck('refund_ref')->all();

        return $this->db()->table(CreditNotes::TABLE)->where('connection_id', $connectionId)->where('invoice_id', $invoiceId)->where('status', '!=', CreditNotes::FAILED)
            ->where('refund_ref', '!=', $exceptRef)->whereNotIn('refund_ref', $allocated)->exists();
    }

    /**
     * Another confirmed refund of the invoice was allocated to lines that are no longer the same at their place (the
     * invoice was edited or its lines reordered since): what it took of each line now is not known.
     *
     * @param list<array<string, mixed>> $lines the invoice's lines now, as LineAllocation::lines() gives them
     */
    public function allocatedToOtherLines(string $connectionId, string $invoiceId, string $exceptRef, array $lines): bool
    {
        $now = array_column($lines, 'fingerprint', 'line');

        foreach ($this->db()->table(self::TABLE)->where('connection_id', $connectionId)->where('invoice_id', $invoiceId)->where('status', self::CONFIRMED)
            ->where('refund_ref', '!=', $exceptRef)->get(['lines', 'allocation']) as $other) {
            $then = array_column((array) json_decode((string) $other->lines, true), 'fingerprint', 'line');

            foreach (array_keys((array) json_decode((string) $other->allocation, true)) as $line) {
                if (!isset($then[$line]) || $then[$line] !== ($now[$line] ?? null)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The last day to issue the refund's credit note: 15 days after the end of the month of the refund, the fact that
     * changes the tax base (LB-SK-VAT-CREDIT, § 73 ods. 1 písm. e), § 85o ods. 6 písm. c)).
     */
    public static function deadline(object $row): ?string
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) ($row->refunded_on ?? ''), 0, 10));

        return $day === false ? null : $day->modify('last day of this month')->modify('+15 days')->format('Y-m-d');
    }

    /** Holds the invoice's credit-note lock (CreditNotes::reserve()) in the caller's transaction. */
    public function lock(string $connectionId, string $invoiceId): void
    {
        Locks::hold($this->db(), 'credit-notes/' . $connectionId . '/' . rawurlencode($invoiceId));
    }

    private function assertNotCredited(object $row): void
    {
        if ($this->creditedOtherwise($row->connection_id, $row->invoice_id, $row->refund_ref)) {
            throw new \InvalidArgumentException(Lang::get('allocation_credited_otherwise'));
        }

        if ($this->allocatedToOtherLines($row->connection_id, $row->invoice_id, $row->refund_ref, $row->lines)) {
            throw new \InvalidArgumentException(Lang::get('allocation_lines_edited'));
        }
    }

    private function live(object $row): object
    {
        return self::hydrate($this->db()->table(self::TABLE)->where('id', $row->id)->first()) ?? throw new \LogicException('The allocation is gone.');
    }

    private static function hydrate(?object $row): ?object
    {
        if ($row === null) {
            return null;
        }

        $row = clone $row;

        foreach (['lines', 'credits', 'allocation', 'items'] as $column) {
            $row->{$column} = $row->{$column} === null ? null : (array) json_decode((string) $row->{$column}, true);
        }

        $row->lines ??= [];
        $row->credits ??= [];
        $row->amount_minor = (int) $row->amount_minor;
        $row->prices_include_vat = (bool) $row->prices_include_vat;

        if ($row->allocation !== null) {
            $row->allocation = array_map('intval', $row->allocation);
        }

        return $row;
    }

    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
