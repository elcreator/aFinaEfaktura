<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Invoice;

use Elcreator\aFina\Documents\DocumentRecipient;
use Elcreator\aFina\Events\Money;
use Elcreator\aFinaEfaktura\Buyers\BuyerFinding;
use Elcreator\aFinaEfaktura\Peppol\ParticipantId;
use Elcreator\aFinaEfaktura\Peppol\PeppolDecision;
use Elcreator\aFinaEfaktura\Tax\TaxTreatment;

/**
 * A built, unsent invoice: the body of `POST /v1/agent/invoices` and what the delivery records next to it.
 */
final readonly class InvoiceDraft
{
    /**
     * @param array<string, mixed> $payload the request body
     * @param Money $total the total efaktura.sk should compute, equal to the order total
     * @param int $roundingMinor the amount of the rounding line, 0 without one
     * @param array{rate: string, source: string, date: string}|null $exchangeRate for the K44 document totals
     * @param ParticipantId|null $participant the buyer's Peppol participant when the DIČ allows one
     * @param list<BuyerFinding> $findings buyer findings the delivery raises as reviews (Eligibility::findings())
     */
    public function __construct(
        public array $payload,
        public Money $total,
        public int $roundingMinor,
        public ?array $exchangeRate,
        public TaxTreatment $treatment,
        public PeppolDecision $peppol,
        public ?ParticipantId $participant,
        public DocumentRecipient $recipient,
        public array $findings = [],
    ) {
    }
}
