<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Invoice;

/**
 * What the delivery knows and the invoice builder does not look up itself, so that building stays free of clocks and
 * requests: the moment of issue, the capture and the trigger.
 */
final readonly class InvoiceContext
{
    /**
     * @param \DateTimeImmutable $now the moment of issue; `issue_date` is its date in Bratislava (setting `timezone`)
     * @param \DateTimeImmutable|null $paymentDate when the capture that paid the order happened (`payment_date`)
     * @param \DateTimeImmutable|null $triggerDate when the trigger fired (`trigger_date`)
     * @param string|null $trigger `on_payment`, `on_status` or `manual`; null reads `invoice.trigger`
     * @param string|null $paymentMethodCode the capture's `method_code`, mapped before the order's own method
     * @param string $documentType efaktura.sk's `type`
     */
    public function __construct(
        public \DateTimeImmutable $now,
        public ?\DateTimeImmutable $paymentDate = null,
        public ?\DateTimeImmutable $triggerDate = null,
        public ?string $trigger = null,
        public ?string $paymentMethodCode = null,
        public string $documentType = 'invoice',
    ) {
    }
}
