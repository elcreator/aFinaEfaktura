<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/** A list has more pages than the client reads in one call (`http.max_pages`). */
final class PaginationLimit extends EfakturaException
{
    public const CODE = 'PAGINATION_LIMIT';

    public function __construct(string $message, array $secrets = [])
    {
        parent::__construct(self::CODE, $message, null, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }
}
