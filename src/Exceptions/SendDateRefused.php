<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * HTTP 422 on a Peppol send because of the issue date (A.26): `SEND_DAY_MISSED` for
 * `INVOICE_ISSUE_DATE_NOT_SEND_DATE` (from 2027 the issue date must be today in Bratislava) and
 * `ISSUE_DATE_TOO_OLD` for `INVOICE_ISSUE_DATE_TOO_OLD` (until 2026-12-31). Permanent: the package never retries it
 * blindly; the review is raised on top of this outcome (EF05).
 */
final class SendDateRefused extends EfakturaException
{
    public const SEND_DAY_MISSED = 'SEND_DAY_MISSED';
    public const ISSUE_DATE_TOO_OLD = 'ISSUE_DATE_TOO_OLD';

    public function __construct(string $errorCode, string $message, array $secrets = [])
    {
        parent::__construct($errorCode, $message, 422, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }
}
