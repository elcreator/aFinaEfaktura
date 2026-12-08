<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Testing;

/**
 * "Connect with eFaktúra" on FakeEfaktura (owner-supplied OAuth docs, A.55–A.60): dynamic client registration,
 * the authorize step (the user's consent and choice of companies, played by approve()), the token endpoint with
 * PKCE S256, `resource` and rotating refresh tokens, the server metadata, and the user revoking the connection.
 * Never the real endpoints: DCR there creates a real client.
 *
 * Access tokens look like JWTs (unsigned) whose payload carries `org_id`, the first company chosen; they last one
 * hour on the fake's clock and act on the Agent API for the chosen companies only. A client registered without the
 * Agent API resource gets tokens the Agent API refuses (MCP-only tokens, A.56).
 */
final class FakeOAuth
{
    public const REGISTER = '/api/auth/oauth2/register';
    public const AUTHORIZE = '/api/auth/oauth2/authorize';
    public const TOKEN = '/api/auth/oauth2/token';
    public const METADATA = '/.well-known/oauth-authorization-server';

    public const RESOURCE = 'https://api.efaktura.sk/v1/agent';

    public const ACCESS_TTL = 3600;
    public const CODE_TTL = 600;

    /** Scopes a consent can grant (A.59: the API key scopes plus OpenID ones). */
    public const SCOPES = ['openid', 'profile', 'email', 'offline_access', ...FakeApi::ALL_SCOPES];

    public function __construct(private readonly FakeEfaktura $fake)
    {
    }

    public static function handles(string $path): bool
    {
        return str_starts_with($path, '/api/auth/oauth2/') || $path === self::METADATA;
    }

    /** @param array<array-key, mixed>|string $params decoded JSON or form body */
    public function handle(string $method, string $path, array $query, array|string $params, array $headers): FakeResponse
    {
        $params = is_array($params) ? $params : [];

        return match ([$method, $path]) {
            ['POST', self::REGISTER] => $this->register($params),
            ['GET', self::AUTHORIZE] => $this->authorizeRedirect($query),
            ['POST', self::TOKEN] => $this->token($params, $headers),
            ['GET', self::METADATA] => $this->metadata(),
            default => FakeResponse::json(404, ['error' => 'not_found']),
        };
    }

    /**
     * The user approves the authorize URL on efaktura.sk and chooses companies (the first becomes the token's
     * `org_id`): the query efaktura.sk sends the browser back with, `code` and `state`, or `error`.
     *
     * @param list<string>|null $organizations the companies chosen; the live demo organisation by default
     * @return array<string, string>
     */
    public function approve(string $authorizeUrl, ?array $organizations = null): array
    {
        parse_str((string) parse_url($authorizeUrl, PHP_URL_QUERY), $query);
        $refusal = $this->authorizeRefusal($query);

        if ($refusal !== null) {
            return $refusal;
        }

        $organizations ??= [FakeEfaktura::ORG_LIVE];
        $state = $this->fake->state();
        $code = 'fake-code-' . bin2hex(random_bytes(12));
        $requested = array_values(array_filter(explode(' ', (string) ($query['scope'] ?? ''))));
        $state->codes[hash('sha256', $code)] = [
            'client_id' => (string) $query['client_id'],
            'redirect_uri' => (string) $query['redirect_uri'],
            'challenge' => (string) $query['code_challenge'],
            'resource' => (string) ($query['resource'] ?? ''),
            'scopes' => array_values(array_intersect($requested, self::SCOPES)),
            'organizations' => array_values($organizations),
            'expires_at' => $this->fake->now()->getTimestamp() + self::CODE_TTL,
        ];

        return ['code' => $code, 'state' => (string) ($query['state'] ?? '')];
    }

    /** The user cancels on efaktura.sk's consent screen. */
    public function deny(string $authorizeUrl): array
    {
        parse_str((string) parse_url($authorizeUrl, PHP_URL_QUERY), $query);

        return ['error' => 'access_denied', 'state' => (string) ($query['state'] ?? '')];
    }

    /** The user revokes the connection (Settings → Integrations → API keys): tokens answer `connection_revoked`. */
    public function revokeConnection(?string $organization = null): void
    {
        $state = $this->fake->state();

        foreach ($state->grants as $id => $grant) {
            if ($organization === null || in_array($organization, $grant['organizations'], true)) {
                $state->grants[$id]['revoked'] = true;
            }
        }

        foreach ($state->tokens as $token => $row) {
            if (isset($row['grant']) && ($state->grants[$row['grant']]['revoked'] ?? false)) {
                $state->tokens[$token]['revoked'] = true;
            }
        }
    }

    // ---- Endpoints ------------------------------------------------------------------------------------------

    /** RFC 7591 registration (A.56): a client per call, never checked against anything but its shape. */
    private function register(array $params): FakeResponse
    {
        $uris = $params['redirect_uris'] ?? null;

        if (!is_array($uris) || $uris === [] || array_filter($uris, static fn ($u) => !is_string($u) || preg_match('~^https?://[^\s/?#]+~i', $u) !== 1) !== []) {
            return FakeResponse::json(400, ['error' => 'invalid_redirect_uri']);
        }

        if (($params['token_endpoint_auth_method'] ?? 'client_secret_basic') !== 'client_secret_basic') {
            return FakeResponse::json(400, ['error' => 'invalid_client_metadata']);
        }

        $state = $this->fake->state();
        $id = 'fake-client-' . (count($state->clients) + 1) . '-' . bin2hex(random_bytes(4));
        $secret = 'fake-client-secret-' . bin2hex(random_bytes(16));
        $resources = array_values(array_filter(is_array($params['resources'] ?? null) ? $params['resources'] : [], 'is_string'));
        $state->clients[$id] = [
            'secret' => $secret,
            'redirect_uris' => array_values($uris),
            'resources' => $resources,
            'name' => is_string($params['client_name'] ?? null) ? mb_substr($params['client_name'], 0, 100) : '',
        ];

        return FakeResponse::json(201, [
            'client_id' => $id,
            'client_secret' => $secret,
            'client_name' => $state->clients[$id]['name'],
            'redirect_uris' => array_values($uris),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'client_secret_basic',
        ]);
    }

    /** The browser's GET of the authorize URL (HTTP mode): consent at once for the demo organisation. */
    private function authorizeRedirect(array $query): FakeResponse
    {
        $client = $this->fake->state()->clients[(string) ($query['client_id'] ?? '')] ?? null;

        if ($client === null || !in_array($query['redirect_uri'] ?? null, $client['redirect_uris'], true)) {
            return FakeResponse::json(400, ['error' => 'invalid_request', 'error_description' => 'unknown_client_or_redirect_uri']);
        }

        $answer = $this->approve('https://' . FakeEfaktura::HOST . self::AUTHORIZE . '?' . http_build_query($query));
        $uri = (string) $query['redirect_uri'];

        return new FakeResponse(302, '', ['Location' => $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($answer)]);
    }

    /** @return array<string, string>|null the error query for a bad authorize request, as the browser would get it */
    private function authorizeRefusal(array $query): ?array
    {
        $state = (string) ($query['state'] ?? '');
        $client = $this->fake->state()->clients[(string) ($query['client_id'] ?? '')] ?? null;

        if ($client === null || !in_array($query['redirect_uri'] ?? null, $client['redirect_uris'], true)) {
            return ['error' => 'invalid_request', 'state' => $state];
        }

        if (($query['response_type'] ?? null) !== 'code') {
            return ['error' => 'unsupported_response_type', 'state' => $state];
        }

        // PKCE S256 is required (A.57).
        if (($query['code_challenge_method'] ?? null) !== 'S256' || preg_match('~^[A-Za-z0-9_-]{43}$~', (string) ($query['code_challenge'] ?? '')) !== 1) {
            return ['error' => 'invalid_request', 'state' => $state];
        }

        if (($query['resource'] ?? null) !== null && $query['resource'] !== self::RESOURCE) {
            return ['error' => 'invalid_target', 'state' => $state];
        }

        return null;
    }

    private function token(array $params, array $headers): FakeResponse
    {
        $client = $this->client($headers['authorization'] ?? '');

        if ($client === null) {
            return FakeResponse::json(401, ['error' => 'invalid_client']);
        }

        return match ($params['grant_type'] ?? null) {
            'authorization_code' => $this->exchange($client, $params),
            'refresh_token' => $this->refresh($client, $params),
            default => FakeResponse::json(400, ['error' => 'unsupported_grant_type']),
        };
    }

    private function exchange(string $client, array $params): FakeResponse
    {
        $state = $this->fake->state();
        $key = hash('sha256', (string) ($params['code'] ?? ''));
        $code = $state->codes[$key] ?? null;
        unset($state->codes[$key]);
        $verifier = (string) ($params['code_verifier'] ?? '');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        if ($code === null || $code['client_id'] !== $client || $code['expires_at'] <= $this->fake->now()->getTimestamp()
            || ($params['redirect_uri'] ?? null) !== $code['redirect_uri'] || $verifier === '' || !hash_equals($code['challenge'], $challenge)
            || ($params['resource'] ?? $code['resource']) !== $code['resource']) {
            return FakeResponse::json(400, ['error' => 'invalid_grant']);
        }

        $grant = 'grant-' . bin2hex(random_bytes(6));
        $resources = $state->clients[$client]['resources'];
        $state->grants[$grant] = [
            'client' => $client,
            'organizations' => $code['organizations'],
            'scopes' => $code['scopes'],
            // A client registered without the Agent API gets MCP-only tokens (A.56).
            'resource' => in_array(self::RESOURCE, $resources, true) && $code['resource'] === self::RESOURCE ? self::RESOURCE : 'mcp',
            'environment' => (string) ($state->organizations[$code['organizations'][0] ?? '']['environment'] ?? 'live'),
            'revoked' => false,
        ];

        return $this->issue($grant);
    }

    private function refresh(string $client, array $params): FakeResponse
    {
        $state = $this->fake->state();
        $token = (string) ($params['refresh_token'] ?? '');
        $row = $state->refreshTokens[$token] ?? null;
        $grant = $row === null ? null : ($state->grants[$row['grant']] ?? null);

        if ($row === null || $grant === null || $row['client'] !== $client) {
            return FakeResponse::json(400, ['error' => 'invalid_grant']);
        }

        if ($grant['revoked']) {
            return FakeResponse::json(400, ['error' => 'invalid_grant', 'error_description' => 'connection_revoked']);
        }

        if ($row['used']) {
            // A rotated refresh token used again: the whole grant is revoked (OAuth 2.1 reuse detection).
            $this->revokeGrant($row['grant']);

            return FakeResponse::json(400, ['error' => 'invalid_grant']);
        }

        $state->refreshTokens[$token]['used'] = true;

        return $this->issue($row['grant']);
    }

    /** A new access token (and, with offline_access, a new refresh token) for the grant. */
    private function issue(string $grantId): FakeResponse
    {
        $state = $this->fake->state();
        $grant = $state->grants[$grantId];
        $now = $this->fake->now()->getTimestamp();
        $payload = [
            'iss' => 'https://' . FakeEfaktura::HOST,
            'sub' => 'fake-user-1',
            'aud' => $grant['resource'],
            'org_id' => $grant['organizations'][0] ?? null,
            'scope' => implode(' ', $grant['scopes']),
            'iat' => $now,
            'exp' => $now + self::ACCESS_TTL,
        ];
        $access = self::segment(['alg' => 'none', 'typ' => 'JWT']) . '.' . self::segment($payload) . '.' . bin2hex(random_bytes(8));
        $state->tokens[$access] = [
            'environment' => $grant['environment'],
            'organizations' => $grant['organizations'],
            'scopes' => $grant['scopes'],
            'per_minute' => 40,
            'expires_at' => $now + self::ACCESS_TTL,
            'revoked' => false,
            'grant' => $grantId,
            'resource' => $grant['resource'],
        ];
        $answer = ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_TTL, 'scope' => implode(' ', $grant['scopes'])];

        if (in_array('offline_access', $grant['scopes'], true)) {
            $refresh = 'fake-refresh-' . bin2hex(random_bytes(16));
            $state->refreshTokens[$refresh] = ['grant' => $grantId, 'client' => $grant['client'], 'used' => false];
            $answer['refresh_token'] = $refresh;
        }

        return FakeResponse::json(200, $answer);
    }

    private function metadata(): FakeResponse
    {
        $base = 'https://' . FakeEfaktura::HOST;

        return FakeResponse::json(200, [
            'issuer' => $base,
            'authorization_endpoint' => $base . self::AUTHORIZE,
            'token_endpoint' => $base . self::TOKEN,
            'registration_endpoint' => $base . self::REGISTER,
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic'],
            'scopes_supported' => self::SCOPES,
        ]);
    }

    private function revokeGrant(string $grantId): void
    {
        $state = $this->fake->state();
        $state->grants[$grantId]['revoked'] = true;

        foreach ($state->tokens as $token => $row) {
            if (($row['grant'] ?? null) === $grantId) {
                $state->tokens[$token]['revoked'] = true;
            }
        }
    }

    /** The client of an HTTP Basic header, when its secret matches. */
    private function client(string $header): ?string
    {
        if (preg_match('~^Basic\s+(\S+)$~i', $header, $m) !== 1) {
            return null;
        }

        [$id, $secret] = array_map('urldecode', explode(':', (string) base64_decode($m[1], true), 2) + [1 => '']);
        $client = $this->fake->state()->clients[$id] ?? null;

        return $client !== null && hash_equals($client['secret'], $secret) ? $id : null;
    }

    private static function segment(array $data): string
    {
        return rtrim(strtr(base64_encode((string) json_encode($data, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    }
}
