<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * HTTP 401: the API key or the OAuth token is refused (with a token: after one renewal). `revoked` is set when the
 * user revoked the OAuth connection in efaktura.sk. The connection needs new credentials. The code avoids `auth`,
 * which the kernel's SecretMask reads as a secret name and masks the word after.
 */
final class AuthFailed extends EfakturaException
{
    public const CODE = 'ACCESS_REFUSED';

    public function __construct(string $message, public readonly bool $revoked = false, array $secrets = [])
    {
        parent::__construct(self::CODE, $message, 401, $secrets);
    }

    public function retryable(): bool
    {
        return false;
    }
}
