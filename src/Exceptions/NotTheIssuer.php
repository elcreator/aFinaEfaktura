<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Issuers\IssuerDecision;

/**
 * aFina gave the order to another service, or to none yet (DocumentIssuers::claim()): nothing is issued here. The delivery
 * ends with outcome() as it is; aFina keeps the review of an undecided order.
 */
final class NotTheIssuer extends EfakturaException
{
    public const OTHER_ISSUER = 'OTHER_ISSUER';

    public function __construct(public readonly IssuerDecision $decision)
    {
        parent::__construct($decision->code !== '' ? $decision->code : self::OTHER_ISSUER, $decision->message);
    }

    /** Another service's order for good, as far as is known now; false: nobody's yet. */
    public function other(): bool
    {
        return $this->decision->status === IssuerDecision::OTHER;
    }

    public function outcome(): DeliveryOutcome
    {
        return $this->decision->outcome() ?? throw new \LogicException('The order is efaktura.sk\'s own.');
    }

    public function retryable(): bool
    {
        return !$this->other();
    }

    public function remedy(): ?string
    {
        return $this->other() ? null : 'aFina::global.remedy_' . strtolower($this->errorCode);
    }
}
