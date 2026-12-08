<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Auth;

use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Elcreator\aFina\Connections\OAuth\OAuthRegistration;
use Elcreator\aFinaEfaktura\Http\ClientConfig;
use Elcreator\aFinaEfaktura\Http\UserAgent;

/**
 * How efaktura.sk speaks OAuth ("Connect with eFaktúra", spec §5.3, A.55–A.60), as aFina's OAuth connect needs it.
 * The kernel runs the flow: client registration (DCR, once per connection and callback URL), the authorize
 * redirect with state and PKCE S256, the code exchange, the refresh and the callback. Nothing here calls anything.
 *
 * - Registration: `client_name` and `resources: [Agent API]`; without the resource efaktura.sk issues tokens for
 *   its MCP only (A.56). aFina adds `redirect_uris`, the grant and response types and `client_secret_basic`.
 * - Authorize and token requests carry `resource` (A.57, A.58); the access token is a JWT whose `org_id` claim names
 *   the company the user chose; refreshing needs `offline_access`.
 * - Refresh tokens are treated as rotating (OAuth 2.1 server, A.59; rotation itself is not documented: U), so the
 *   kernel never refreshes inside an open database transaction and keeps a new refresh token when one comes.
 * - No revocation endpoint is documented (U): disconnecting drops the grant in aFina only; the owner removes the
 *   connection in efaktura.sk (Settings → Integrations).
 */
final class OAuthProfiles
{
    /** The Agent API as an RFC 8707 resource (A.56). */
    public const RESOURCE = 'https://api.efaktura.sk/v1/agent';

    public const AUTHORIZE_PATH = '/api/auth/oauth2/authorize';
    public const TOKEN_PATH = '/api/auth/oauth2/token';
    public const REGISTER_PATH = '/api/auth/oauth2/register';
    public const METADATA_PATH = '/.well-known/oauth-authorization-server';

    /** `openid offline_access` plus the scopes of an API key the package needs (A.5, A.57). */
    public const DEFAULT_SCOPES = ['openid', 'offline_access', 'invoice:read', 'invoice:create', 'invoice:update', 'invoice:send', 'invoice:download'];

    /** The claim that names the connected organisation (A.58). */
    public const ORGANIZATION_CLAIM = 'org_id';

    /**
     * @param array<string, mixed> $package `cms.settings.aFinaEfaktura` merged with the connection's overrides
     * @param string $siteName the shop's name, for the client name the owner sees on efaktura.sk's consent screen
     */
    public static function build(array $package, string $environment, string $siteName = ''): OAuthProfile
    {
        $base = self::baseUrl($package, $environment);
        $oauth = is_array($package['oauth'] ?? null) ? $package['oauth'] : [];
        $http = is_array($package['http'] ?? null) ? $package['http'] : [];
        $scopes = array_values(array_filter(is_array($oauth['scopes'] ?? null) ? $oauth['scopes'] : self::DEFAULT_SCOPES, 'is_string'));

        return new OAuthProfile(
            authorizeUrl: $base . self::AUTHORIZE_PATH,
            tokenUrl: $base . self::TOKEN_PATH,
            scopes: array_values(array_unique(['openid', 'offline_access', ...$scopes])),
            resource: self::RESOURCE,
            pkce: OAuthProfile::PKCE_REQUIRED,
            clientAuth: OAuthProfile::CLIENT_BASIC,
            rotatesRefreshToken: true,
            registration: new OAuthRegistration($base . self::REGISTER_PATH, [
                'client_name' => self::clientName($oauth['client_name'] ?? null, $siteName),
                'resources' => [self::RESOURCE],
            ]),
            claims: [self::ORGANIZATION_CLAIM],
            headers: ['User-Agent' => UserAgent::build($http['app_name'] ?? 'aFinaEfaktura')],
        );
    }

    /** `oauth.base_url`, else `http.base_url`: another host than api.efaktura.sk is the fake's, refused on live without the opt-in. */
    public static function baseUrl(array $package, string $environment): string
    {
        $http = is_array($package['http'] ?? null) ? $package['http'] : [];
        $oauth = is_array($package['oauth'] ?? null) ? $package['oauth'] : [];
        $override = is_string($oauth['base_url'] ?? null) && trim($oauth['base_url']) !== '' ? $oauth['base_url'] : ($http['base_url'] ?? null);

        return ClientConfig::baseUrl(['base_url' => $override] + $http, $environment);
    }

    /** The configured name, else "aFinaEfaktura · <site name>": plain text, at most 100 characters. */
    public static function clientName(mixed $configured, string $siteName): string
    {
        $name = is_string($configured) && trim($configured) !== '' ? $configured : trim('aFinaEfaktura · ' . $siteName, ' ·');
        $name = trim((string) preg_replace('~[\x00-\x1F\x7F]+~u', ' ', $name));

        return mb_substr($name === '' ? 'aFinaEfaktura' : $name, 0, 100);
    }
}
