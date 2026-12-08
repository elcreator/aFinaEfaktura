<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Auth;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\OAuth\OAuthException;
use Elcreator\aFina\Connections\OAuth\OAuthTokens;
use Elcreator\aFinaEfaktura\Exceptions\AuthFailed;
use Elcreator\aFinaEfaktura\Exceptions\ConfigurationError;
use Elcreator\aFinaEfaktura\Exceptions\ConnectionInactive;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\NotConnected;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Http\TokenProvider;

/**
 * The bearer token of an OAuth connection, from the kernel (aFina `OAuthTokens`): the kernel connects the
 * connection, keeps the grant and refreshes it once for every process; this class only hands it to EF01's client.
 *
 * - token(): the stored access token, refreshed by the kernel before it expires; after invalidate() a renewed one
 *   (the client's single retry on a 401).
 * - reportRevoked(): efaktura.sk refused the renewed token or said the connection was revoked; the kernel clears
 *   the token and moves the connection to needs_reauth. It passes the token handed out last, so a report from
 *   before a reconnect or a refresh is ignored.
 * - Every kernel failure becomes a package error that names no token: a refused grant is AuthFailed (the kernel
 *   moved the connection to needs_reauth already), an unreachable token endpoint is Transient that was not sent.
 */
final class KernelTokenProvider implements TokenProvider
{
    private bool $renew = false;

    private ?string $last = null;

    public function __construct(private readonly OAuthTokens $tokens)
    {
    }

    /** @param bool $checking true for the connection check: tokens also for pending, failing and needs_reauth connections */
    public static function for(Connection $connection, bool $checking = false): self
    {
        return new self($checking ? OAuthTokens::forCheck($connection) : OAuthTokens::for($connection));
    }

    public function token(): string
    {
        try {
            $token = $this->renew ? $this->tokens->renew() : $this->tokens->accessToken();
        } catch (OAuthException $e) {
            throw self::map($e);
        }

        $this->renew = false;

        return $this->last = $token;
    }

    public function invalidate(): void
    {
        $this->renew = true;
    }

    /** @param string $reason a short code: `connection_revoked` or `invalid_token` */
    public function reportRevoked(string $reason): void
    {
        try {
            $this->tokens->reportRevoked($reason, $this->last);
        } catch (OAuthException $e) {
            throw self::map($e);
        }
    }

    /** Whether the connection holds an authorization of its current client. */
    public function connected(): bool
    {
        return $this->tokens->connected();
    }

    /**
     * The `org_id` claim of the last token answer: an unverified hint (the token came straight from efaktura.sk over
     * TLS), checked against the organisations efaktura.sk lists before it is used.
     */
    public function organizationClaim(): ?string
    {
        $claim = $this->tokens->claims()['org_id'] ?? null;

        return is_string($claim) && $claim !== '' ? $claim : null;
    }

    public static function map(OAuthException $e): EfakturaException
    {
        return match ($e->reason) {
            OAuthException::NOT_CONNECTED => new NotConnected(),
            OAuthException::INACTIVE => new ConnectionInactive('not in use'),
            OAuthException::REFUSED => new AuthFailed('efaktura.sk refused the authorization of the connection: connect it again.', $e->oauthError === 'connection_revoked'),
            OAuthException::UNREACHABLE => new Transient(Transient::NETWORK, 'The efaktura.sk token endpoint could not be reached; nothing was sent.', $e->httpStatus, false),
            OAuthException::INVALID_RESPONSE => new Transient(Transient::INVALID_RESPONSE, 'The efaktura.sk token endpoint answered nothing usable; nothing was sent.', $e->httpStatus, false),
            OAuthException::REJECTED => new Transient(Transient::SERVER, 'The efaktura.sk token endpoint rejected the request; nothing was sent.', $e->httpStatus, false),
            OAuthException::IN_TRANSACTION => new ConfigurationError(ConfigurationError::REFRESH_IN_TRANSACTION,
                'The access token was asked for inside an open database transaction; efaktura.sk rotates refresh tokens, so it is refused there. Get it before the transaction.'),
            default => new ConfigurationError(ConfigurationError::CREDENTIALS, 'The connection has no OAuth client or is not set to OAuth; nothing was sent.'),
        };
    }
}
