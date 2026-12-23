<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Refunds;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use Elcreator\aFinaEfaktura\Exceptions\OrderRefused;
use Elcreator\aFinaEfaktura\Invoice\Amounts;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Support\Keys;

/**
 * What each credit note of the package changes, told to aFina's correction ledger (ACC-12): reserved right before the
 * request is sent, recorded with its K44 document once issued, abandoned when it was proven not sent, blocked when
 * efaktura.sk takes no more credit notes of the invoice through its API. One correction per row attempt of
 * `efaktura_credit_notes`, keyed by it, as an abandoned key is never used again.
 *
 * The lines are one per VAT rate of the frozen request, amounts as efaktura.sk totals them (per line or per rate,
 * whichever gives the row's amount). The invoice's VAT category is not told: K44 holds the invoice by its totals only,
 * so aFina checks a credit against what is left in total.
 */
final class CreditCorrections
{
    public const SOURCE = aFinaEfakturaServiceProvider::PROVIDER;

    /**
     * @param bool|null $settles whether aFina can record settlements (null: whether it has them), so tests can stand in
     *        for an older aFina
     */
    public function __construct(
        private readonly CorrectionLedger $ledger = new CorrectionLedger(),
        private readonly CorrectionQueries $queries = new CorrectionQueries(),
        private readonly ?bool $settles = null,
    ) {
    }

    public static function key(Connection $connection, CreditNote $row, ?int $attempt = null): string
    {
        return Keys::bounded('credit/' . $connection->id() . '/' . $row->refundRef . '/' . ($attempt ?? $row->attempt));
    }

    /**
     * Reserves the row's correction on the invoice's K44 document before its request is sent. Reporting it again
     * changes nothing.
     *
     * @return CorrectionRecord|null null when the request's lines cannot be told (nothing is reserved; aFina counts the
     *         credit note from its own totals once it is recorded)
     * @throws CorrectionException aFina refuses it: nothing is to be sent
     */
    public function reserve(Connection $connection, CreditNote $row, string $originalId, ?string $reasonCode): ?CorrectionRecord
    {
        $correction = $this->correction($connection, $row, $originalId, $reasonCode);

        if ($correction === null) {
            return null;
        }

        // An earlier attempt was proven not sent; a crash may have left its reservation behind.
        for ($attempt = 1; $attempt < $row->attempt; $attempt++) {
            $this->move($connection, $row, $originalId, fn (string $id) => $this->ledger->abandon($id, 'not_sent'), $attempt);
        }

        return $this->ledger->reserve($correction);
    }

    /**
     * Records the issued credit note as the row's correction, or issues the reserved one. A credit note issued with
     * another total than the row's takes back the reservation (`total_mismatch`): aFina counts it from its own totals.
     * Never throws once the credit note is issued.
     *
     * @return array<string, string> receipt fields: `correction_id`, or `correction` with why none is recorded
     */
    public function record(Connection $connection, CreditNote $row, string $originalId, string $documentId, IssuedInvoice $credit, ?string $reasonCode): array
    {
        if ($credit->totalMinor !== null && abs($credit->totalMinor) !== $row->amountMinor) {
            $this->abandon($connection, $row, $originalId, 'total_mismatch');

            return ['correction' => 'total_mismatch'];
        }

        try {
            $correction = $this->correction($connection, $row, $originalId, $reasonCode, $documentId, $credit->issueDate);
        } catch (\InvalidArgumentException) {
            // aFina 0.1.85 refuses some of these at construction, such as a credit note named as the invoice itself.
            $this->abandon($connection, $row, $originalId, 'not_recorded');

            return ['correction' => 'invalid'];
        }

        if ($correction === null) {
            return ['correction' => 'lines_unknown'];
        }

        try {
            return ['correction_id' => $this->ledger->record($correction)->id];
        } catch (CorrectionException $e) {
            // Issued already: aFina counts the credit note from its own totals and shows it among its duties; nothing is issued again.
            $this->abandon($connection, $row, $originalId, 'not_recorded');

            return ['correction' => $e->reason];
        }
    }

    /**
     * Names the aFina refund that returned the money of an issued correction (Settlement::REFUND), for `$amountMinor`
     * of it. Naming it again changes nothing. Never throws for aFina's refusal (such as `refund_not_related` or
     * `refund_exhausted`): what is not settled stays among aFina's duties (`settlement_due`).
     *
     * @return array<string, string> receipt fields: `settlement_id`, or `settlement` with why none is recorded
     */
    public function settle(string $correctionId, string $refundId, int $amountMinor, string $currency, ?string $settledOn, string $actor = self::SOURCE): array
    {
        if (!$this->settles()) {
            return ['settlement' => 'unsupported'];
        }

        try {
            return ['settlement_id' => $this->ledger->settle($correctionId, new Settlement(Settlement::REFUND, $refundId, abs($amountMinor), $currency, $settledOn, actor: $actor))->id];
        } catch (CorrectionException $e) {
            return ['settlement' => $e->reason];
        } catch (\InvalidArgumentException) {
            return ['settlement' => 'invalid'];
        }
    }

    /** Whether this aFina records settlements. */
    public function settles(): bool
    {
        return $this->settles ?? (class_exists(Settlement::class) && method_exists($this->ledger, 'settle'));
    }

    /** Takes back the row's reservation, when it holds one still pending. */
    public function abandon(Connection $connection, CreditNote $row, string $originalId, string $reasonCode): void
    {
        $this->move($connection, $row, $originalId, fn (string $id) => $this->ledger->abandon($id, $reasonCode));
    }

    /**
     * Keeps the row's reservation with `$code`: a person issues the credit note in efaktura.sk and records it in aFina by
     * the external route under the same source and key.
     */
    public function block(Connection $connection, CreditNote $row, string $originalId, string $code): ?string
    {
        $record = $this->find($connection, $row, $originalId);

        if ($record?->status === CorrectionRecord::PENDING && $record->blockedCode === $code) {
            return $record->id; // blocked already, told again on redelivery
        }

        return $this->move($connection, $row, $originalId, fn (string $id) => $this->ledger->block($id, $code));
    }

    /** The row's correction as aFina holds it. */
    public function find(Connection $connection, CreditNote $row, string $originalId, ?int $attempt = null): ?CorrectionRecord
    {
        $key = self::key($connection, $row, $attempt);

        foreach ($this->queries->position($originalId)?->corrections ?? [] as $record) {
            if ($record->source === self::SOURCE && $record->key === $key) {
                return $record;
            }
        }

        return null;
    }

    /**
     * The row's correction: below zero per VAT rate, from its frozen request.
     */
    public function correction(Connection $connection, CreditNote $row, string $originalId, ?string $reasonCode, ?string $documentId = null, ?string $issuedOn = null): ?Correction
    {
        $lines = self::lines($row);

        return $lines === null ? null : new Correction($originalId, self::SOURCE, self::key($connection, $row), $row->currency, $lines,
            documentId: $documentId, issuedOn: $issuedOn, reasonCode: $reasonCode);
    }

    /**
     * One credit line per VAT rate of the row's request whose amounts add up to the row's amount, or null when they
     * cannot be told.
     *
     * @return list<CorrectionLine>|null
     */
    public static function lines(CreditNote $row): ?array
    {
        $items = is_array($row->draft['items'] ?? null) ? array_values(array_filter($row->draft['items'], 'is_array')) : [];
        $gross = ($row->draft['prices_include_vat'] ?? false) === true;

        if ($items === []) {
            return null;
        }

        try {
            $rates = Amounts::byRate($items, $row->currency, $gross);
        } catch (OrderRefused) {
            return null;
        }

        // The credit note's prices may carry either sign (`refunds.amount_sign`): the row's amount tells which.
        $sign = array_sum(array_column($rates, 'sum')) < 0 ? -1 : 1;

        foreach (['line', 'rate'] as $rounding) {
            $lines = [];
            $net = 0;

            foreach ($rates as $rate => $of) {
                $split = $rounding === 'line' ? $of['split'] : ($gross ? Amounts::netOf($of['sum'], (string) $rate) : Amounts::vat($of['sum'], (string) $rate));
                [$base, $vat] = $gross ? [$split, $of['sum'] - $split] : [$of['sum'], $split];
                $net += $sign * ($base + $vat);

                if (preg_match('/^\d{1,3}(\.\d{1,4})?$/D', (string) $rate) !== 1) {
                    return null;
                }

                $lines[] = new CorrectionLine((string) $rate, -$sign * $base, -$sign * $vat);
            }

            if ($net === $row->amountMinor) {
                return $lines;
            }
        }

        return null;
    }

    /** @param \Closure(string): CorrectionRecord $move */
    private function move(Connection $connection, CreditNote $row, string $originalId, \Closure $move, ?int $attempt = null): ?string
    {
        $record = $this->find($connection, $row, $originalId, $attempt);

        if ($record === null || $record->status !== CorrectionRecord::PENDING) {
            return null;
        }

        try {
            return $move($record->id)->id;
        } catch (CorrectionException) {
            return null; // issued or taken back meanwhile
        }
    }
}
