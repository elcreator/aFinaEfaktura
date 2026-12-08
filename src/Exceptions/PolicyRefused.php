<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

use Elcreator\aFinaEfaktura\Support\Lang;

/**
 * efaktura.sk refuses the request for its key, plan or organisation: 403 `FORBIDDEN` (`SCOPE_MISSING`,
 * `ORG_FORBIDDEN` or plain `FORBIDDEN`), `PLAN_FEATURE_UNAVAILABLE`, `PLAN_LIMIT_REACHED`, `MODULE_ACCESS_DENIED`,
 * and the Peppol state refusals `PEPPOL_INACTIVE` and `PEPPOL_NETWORK_MISMATCH`. Permanent with a remedy.
 */
final class PolicyRefused extends EfakturaException
{
    public function __construct(string $errorCode, string $message, ?int $httpStatus = 403, array $secrets = [])
    {
        parent::__construct($errorCode, $message, $httpStatus, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }

    public function remedy(): ?string
    {
        return parent::remedy() ?? Lang::key('remedy_policy_refused');
    }
}
