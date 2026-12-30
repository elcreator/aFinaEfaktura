<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * The delivery waits for a known condition (a usable connection for the order, valid routing rules, the invoice, the
 * full payment, the confirmed Peppol send or the legal original before a payment is posted): a park of the
 * kernel, which costs no attempt. `wakeOn` lists the event subjects that wake it (`source`, `entity_type`,
 * `entity_id`); an empty list leaves it to the kernel's recheck and to `wakeParked` after a connection change.
 */
final class WaitingFor extends EfakturaException
{
    public const ROUTING_NO_CONNECTION = 'ROUTING_NO_CONNECTION';
    public const ROUTING_RULES_INVALID = 'ROUTING_RULES_INVALID';

    // EF05: a capture waits for the invoice, the full payment, the Peppol send or the original (spec §12.1).
    public const AWAITING_INVOICE = 'AWAITING_INVOICE';
    /** aFina 0.1.96 or newer is installed and its migrations have not run. */
    public const AWAITING_AFINA_MIGRATION = 'AWAITING_AFINA_MIGRATION';
    public const AWAITING_FULL_PAYMENT = 'AWAITING_FULL_PAYMENT';
    public const AWAITING_SENT = 'AWAITING_SENT';
    public const AWAITING_ORIGINAL = 'AWAITING_ORIGINAL';

    /**
     * @param list<array{source: string, entity_type: string, entity_id: string}> $wakeOn
     * @param string|null $remedyKey the translation key of the remedy, for a code of aFina's own
     * @param \DateTimeInterface|null $wakeAt when to try again; null leaves it to the subjects and the kernel's recheck
     */
    public function __construct(string $errorCode, string $message, public readonly array $wakeOn = [], private readonly ?string $remedyKey = null,
        public readonly ?\DateTimeInterface $wakeAt = null)
    {
        parent::__construct($errorCode, $message);
    }

    public function remedy(): ?string
    {
        return $this->remedyKey ?? parent::remedy();
    }

    public function retryable(): bool
    {
        return true;
    }
}
