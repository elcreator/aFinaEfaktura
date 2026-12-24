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
use Elcreator\aFinaEfaktura\Documents\DocumentRecorder;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\NotFound;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Invoice\IssuedInvoice;
use Elcreator\aFinaEfaktura\Support\Lang;

/**
 * Takes a credit note a person issued in efaktura.sk by hand as the package's own, for a row efaktura.sk took no credit
 * note of through its API (`blocked`, ACC-13b).
 *
 * - It is read from efaktura.sk first and taken only when it is exactly the credit note the row waits for; anything else
 *   is refused with a message and nothing is stored.
 * - Its K44 document, the blocked correction (external route) and the row are then stored in one transaction under the
 *   invoice's credit-note lock, so of two rows only one gets it. Run again for the same credit note, it returns the
 *   correction as stored.
 * - It is never sent through Peppol by the package: who issued it sends it.
 */
final class CreditNoteAdoptions
{
    /** The width of `efaktura_credit_notes.credit_note_id`. */
    public const ID_MAX = 64;

    /** Not an issued document: `preview` is what efaktura.sk answers before it stores one. */
    private const NOT_ISSUED = ['', 'draft', 'preview'];

    public function __construct(
        private readonly EfakturaClients $clients,
        private readonly CreditNotes $notes,
        private readonly DocumentRecorder $documents,
        private readonly CorrectionLedger $ledger = new CorrectionLedger(),
        private readonly CorrectionQueries $queries = new CorrectionQueries(),
    ) {
    }

    /**
     * @param CorrectionRecord $correction the row's correction: pending, or issued by the external route
     * @param string $invoiceId the invoice in efaktura.sk the review names
     * @param int $sign the sign of a credit note's amounts (`refunds.amount_sign`): 1 or -1
     * @return CorrectionRecord the issued correction with its document
     * @throws \InvalidArgumentException|\LogicException a message for the operator; nothing was changed
     */
    public function adopt(Connection $connection, CorrectionRecord $correction, string $invoiceId, string $creditNoteId, ?string $paymentId, int $sign, string $actor): CorrectionRecord
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_\-]{0,' . (self::ID_MAX - 1) . '}$/D', $creditNoteId) !== 1) {
            throw new \InvalidArgumentException(Lang::get('adopt_id_invalid', ['max' => self::ID_MAX]));
        }

        $row = $correction->source === CreditCorrections::SOURCE ? $this->notes->byCorrectionKey($connection, $invoiceId, $correction->key) : null;

        if ($row === null) {
            throw new \LogicException(Lang::get('adopt_row_missing'));
        }

        $credit = $this->read($connection, $row, $correction, $creditNoteId, $sign);

        return $this->notes->locked($connection, $row->invoiceId, function () use ($connection, $row, $correction, $credit, $paymentId, $actor): CorrectionRecord {
            $this->assertFree($connection, $this->notes->reload($row), $credit);

            $names = [$credit->label(), $credit->number, $credit->id];

            // Another correction of the invoice was recorded by this credit note's number (record_external, or in aFina).
            foreach ($this->queries->position($correction->originalId)?->corrections ?? [] as $other) {
                if ($other->id !== $correction->id && $other->status === CorrectionRecord::ISSUED && $other->route === Correction::EXTERNAL && in_array($other->evidence, $names, true)) {
                    throw new \InvalidArgumentException(Lang::get('adopt_recorded'));
                }
            }

            // Recorded by hand already (an interrupted record_external): only the same credit note gets its document.
            if ($correction->status === CorrectionRecord::ISSUED
                && ($correction->issuedOn !== $credit->issueDate || !in_array($correction->evidence, $names, true))) {
                throw new \LogicException(Lang::get('blocked_correction_settled'));
            }

            try {
                // The credit note takes the format of the invoice's document; `peppol` counts only where that has none.
                $documentId = $this->documents->recordCreditNote($connection, $row->commerceSource, $row->orderLocalId, $credit, $correction->originalId, false, $paymentId);
                $recorded = $this->ledger->record(new Correction($correction->originalId, $correction->source, $correction->key, $correction->currency, $correction->lines,
                    documentId: $documentId, issuedOn: $credit->issueDate, route: Correction::EXTERNAL, evidence: $credit->label(), actor: $actor, reasonCode: $correction->reasonCode));
            } catch (CorrectionException $e) {
                throw new \InvalidArgumentException(Lang::get('blocked_record_refused', ['reason' => $e->reason]));
            } catch (ReviewRequired $e) {
                throw new \InvalidArgumentException(Lang::get('blocked_record_refused', ['reason' => strtolower($e->errorCode)]));
            }

            $this->notes->adopted($row, $credit, $documentId, $actor);

            return $recorded;
        });
    }

    /** Under the invoice's lock: the row still waits (or holds this very credit note), and no other row has a claim to it. */
    private function assertFree(Connection $connection, CreditNote $row, IssuedInvoice $credit): void
    {
        $holder = $this->notes->holding($connection, $credit->id);

        if ($holder !== null && $holder->id !== $row->id) {
            throw new \InvalidArgumentException(Lang::get('adopt_held', ['order' => $holder->orderLocalId]));
        }

        if ($row->adoptedBy !== null && $row->creditNote?->id === $credit->id) {
            return;
        }

        if ($row->status !== CreditNotes::BLOCKED || $row->creditNote !== null) {
            throw new \LogicException(Lang::get('adopt_row_missing'));
        }

        // The answer of another refund's request was lost: the credit note may be the one it made.
        if ($this->notes->rivals($connection, $row) > 0) {
            throw new \LogicException(Lang::get('adopt_rival'));
        }
    }

    /**
     * The credit note as efaktura.sk shows it now, when it is the one the row waits for. What efaktura.sk leaves out
     * counts as different, except its tax base and VAT, which are compared when shown.
     */
    private function read(Connection $connection, CreditNote $row, CorrectionRecord $correction, string $id, int $sign): IssuedInvoice
    {
        try {
            $data = (array) $this->clients->forConnection($connection)->get('invoices/' . rawurlencode($id))->data;
        } catch (NotFound) {
            throw new \InvalidArgumentException(Lang::get('adopt_not_found'));
        } catch (EfakturaException $e) {
            throw new \LogicException(Lang::get('adopt_unread', ['code' => $e->apiCode ?? $e->errorCode]));
        }

        $credit = IssuedInvoice::fromApi($data, $row->currency);
        $sum = static fn (string $delta): int => -$sign * array_sum(array_map(static fn (CorrectionLine $line): int => $line->{$delta}, $correction->lines));
        $refused = match (true) {
            $credit->id !== $id, $credit->type !== 'credit_note' => 'adopt_not_credit_note',
            ($data['original_invoice_id'] ?? null) !== $row->invoiceId => 'adopt_other_invoice',
            $credit->status === 'cancelled' => 'adopt_cancelled',
            in_array($credit->status, self::NOT_ISSUED, true), $credit->number === '' => 'adopt_not_issued',
            // An empty currency is unknown: fromApi() would read it as the row's.
            !is_string($data['currency'] ?? null), $data['currency'] === '', $credit->currency !== $row->currency => 'adopt_other_currency',
            $credit->totalMinor !== $sign * $row->amountMinor => 'adopt_other_amount',
            // The correction states the refund's tax base and VAT, so a credit note of others is not its document.
            ($credit->baseMinor ?? $sum('baseDeltaMinor')) !== $sum('baseDeltaMinor'), ($credit->vatMinor ?? $sum('vatDeltaMinor')) !== $sum('vatDeltaMinor') => 'adopt_other_vat',
            $credit->issueDate === null, $credit->deliveryDate === null => 'adopt_no_dates',
            default => null,
        };

        if ($refused !== null) {
            throw new \InvalidArgumentException(Lang::get($refused, ['invoice' => $row->invoiceId, 'currency' => $row->currency,
                'amount' => LineAllocation::decimal($sign * $row->amountMinor, $row->currency), 'base' => LineAllocation::decimal($sum('baseDeltaMinor'), $row->currency),
                'vat' => LineAllocation::decimal($sum('vatDeltaMinor'), $row->currency),
                'found' => $credit->totalMinor === null ? '?' : LineAllocation::decimal($credit->totalMinor, $credit->currency)]));
        }

        return $credit;
    }
}
