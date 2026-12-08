<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

use Elcreator\aFinaEfaktura\Http\Redactor;
use Elcreator\aFinaEfaktura\Support\Lang;

/**
 * efaktura.sk refused the data: 400 `VALIDATION_ERROR` or `BAD_REQUEST`, or 409 `IDENTITY_MISMATCH` (the buyer's
 * ids do not match the register: code `BUYER_IDENTITY_MISMATCH`). `fields` holds field => messages from `details`,
 * bounded and redacted (credentials and email addresses masked); field values are never kept. The code is
 * `VALIDATION_<FIRST FIELD>`, cut below 32 characters: the kernel's SecretMask takes a longer run of word characters
 * for a token.
 */
final class ValidationFailed extends EfakturaException
{
    public const BUYER_IDENTITY_MISMATCH = 'BUYER_IDENTITY_MISMATCH';

    /** @var array<string, list<string>> */
    public readonly array $fields;

    /** @param array<string, list<string>> $fields */
    public function __construct(array $fields, string $message, int $httpStatus = 400, array $secrets = [], ?string $errorCode = null)
    {
        $first = array_key_first($fields);
        $suffix = $first === null ? '' : strtoupper(trim((string) preg_replace('~[^A-Za-z0-9]+~', '_', (string) $first), '_'));
        $this->fields = array_map(static fn (array $messages) => array_map(static fn (string $m) => Redactor::text($m, $secrets, 200), $messages), $fields);

        parent::__construct($errorCode ?? ($suffix === '' ? 'VALIDATION' : rtrim(substr('VALIDATION_' . $suffix, 0, 31), '_')), $message, $httpStatus, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }

    public function messageKey(): string
    {
        return Lang::has('error_' . strtolower($this->errorCode)) ? parent::messageKey() : Lang::key('error_validation');
    }

    public function remedy(): ?string
    {
        return parent::remedy() ?? Lang::key('remedy_validation');
    }
}
