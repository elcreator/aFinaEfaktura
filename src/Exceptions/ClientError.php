<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/** Another 4xx, such as 413 (body over 32 MB) or 405: the request itself is wrong (a package bug). Permanent. */
final class ClientError extends EfakturaException
{
    public function __construct(int $status, string $message, array $secrets = [])
    {
        parent::__construct('HTTP_' . $status, $message, $status, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }

    public function messageKey(): string
    {
        return \Elcreator\aFinaEfaktura\Support\Lang::has('error_' . strtolower($this->errorCode)) ? parent::messageKey() : \Elcreator\aFinaEfaktura\Support\Lang::key('error_client_error');
    }

    public function remedy(): ?string
    {
        return parent::remedy() ?? \Elcreator\aFinaEfaktura\Support\Lang::key('remedy_client_error');
    }
}
