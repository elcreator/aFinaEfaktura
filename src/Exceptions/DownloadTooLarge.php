<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/** A PDF or XML larger than the kernel stores (`documents.max_bytes`): refused before the body is read whole. */
final class DownloadTooLarge extends EfakturaException
{
    public const CODE = 'DOWNLOAD_TOO_LARGE';

    public function __construct(string $message, array $secrets = [])
    {
        parent::__construct(self::CODE, $message, null, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }
}
