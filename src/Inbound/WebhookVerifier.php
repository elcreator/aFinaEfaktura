<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\Webhooks\ConnectorWebhookVerifierInterface;
use Elcreator\aFina\Webhooks\VerifiedWebhook;
use Elcreator\aFina\Webhooks\WebhookRejectedException;
use Elcreator\aFina\Webhooks\WebhookRequest;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * Authenticates an efaktura.sk webhook (spec §16.1, A.22, A.51) before anything reads its body:
 *
 * - `X-Webhook-Signature: t=<unix>,v1=<hex>[,v1=<hex>…]`, HMAC-SHA256 over `"<t>.<raw body>"`; any `v1` against the
 *   connection's `webhook_secret` or, during a rotation, `webhook_secret_next`. Every pair is compared in constant
 *   time, so the time tells nothing about which one matched;
 * - `t` within `webhooks.max_age_hours` (efaktura.sk retries for about 2.7 days and may not sign a retry again) and
 *   at most `webhooks.future_seconds` ahead. Only with `webhooks.trust_signed_at` does the kernel get `t` and apply
 *   its own, shorter replay window;
 * - then the body: `data.orgId` must be the connection's organisation, and `data.mode` (`test`, anything else is
 *   live) its environment.
 *
 * A refusal fires `aFinaEfaktura.WebhookRejected` (no body, header or secret; the IP from `request()->ip()` only)
 * and lets the kernel answer 401. `X-Webhook-Id` is the event id the kernel deduplicates by.
 */
final class WebhookVerifier implements ConnectorWebhookVerifierInterface
{
    public const EVENT_REJECTED = 'aFinaEfaktura.WebhookRejected';
    public const ROUTE = 'afina/webhooks';
    public const ROUTE_TEMPLATE = 'afina/webhooks/{publicId}';
    public const SECRETS = ['webhook_secret', 'webhook_secret_next'];
    private const MAX_SIGNATURES = 5;

    public function __construct(private readonly ConnectionRepository $connections, private readonly Settings $settings, private readonly Clock $clock)
    {
    }

    public function verify(WebhookRequest $request, Connection $connection): VerifiedWebhook
    {
        $credentials = $connection->hasCredentials() ? $this->connections->credentials($connection->id()) : [];
        $secrets = [];

        foreach (self::SECRETS as $key) {
            if (is_string($credentials[$key] ?? null) && $credentials[$key] !== '') {
                $secrets[] = $credentials[$key];
            }
        }

        if ($secrets === []) {
            $this->reject($connection, 'no_secret');
        }

        $signature = self::parse((string) $request->header('X-Webhook-Signature'));

        if ($signature === null) {
            $this->reject($connection, 'malformed');
        }

        [$t, $signatures] = $signature;
        $match = false;

        foreach ($secrets as $secret) {
            $expected = hash_hmac('sha256', $t . '.' . $request->rawBody, $secret);

            foreach ($signatures as $given) {
                $match = hash_equals($expected, $given) || $match;
            }
        }

        if (!$match) {
            $this->reject($connection, 'signature');
        }

        $now = $this->clock->now()->getTimestamp();
        $maxAge = max(1, (int) $this->settings->get($connection, 'webhooks.max_age_hours', 72)) * 3600;
        $ahead = max(0, (int) $this->settings->get($connection, 'webhooks.future_seconds', 300));

        if ($now - (int) $t > $maxAge || (int) $t - $now > $ahead) {
            $this->reject($connection, 'stale');
        }

        $body = json_decode($request->rawBody, true);
        $data = is_array($body) && is_array($body['data'] ?? null) ? $body['data'] : [];
        $organization = EfakturaConnections::organizationId($connection);

        // Fail closed: an event naming no organisation is never taken for this one.
        if ($organization === null || !is_string($data['orgId'] ?? null) || !hash_equals($organization, $data['orgId'])) {
            $this->reject($connection, 'organization');
        }

        if (self::environment($data, (string) $this->settings->get($connection, 'webhooks.missing_mode', 'live')) !== $connection->environment()) {
            $this->reject($connection, 'environment');
        }

        $event = is_string($request->header('X-Webhook-Event')) && $request->header('X-Webhook-Event') !== '' ? (string) $request->header('X-Webhook-Event')
            : (is_array($body) && is_string($body['event'] ?? null) ? $body['event'] : '');
        $signedAt = (bool) $this->settings->get($connection, 'webhooks.trust_signed_at', false) ? (new \DateTimeImmutable())->setTimestamp((int) $t) : null;

        return new VerifiedWebhook($connection->environment(), mb_substr($event, 0, 128), self::eventId($request->header('X-Webhook-Id')), $signedAt);
    }

    /**
     * The signed time and the `v1` signatures of the header; null when it is not exactly one `t` and 1 to 5 hex
     * SHA-256 signatures (other schemes are skipped).
     *
     * @return array{0: string, 1: list<string>}|null
     */
    public static function parse(string $header): ?array
    {
        $t = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($name === 't') {
                if ($t !== null || preg_match('~^\d{1,12}$~D', $value) !== 1) {
                    return null;
                }

                $t = $value;
            } elseif ($name === 'v1') {
                if (preg_match('~^[0-9a-f]{64}$~D', strtolower($value)) !== 1) {
                    return null;
                }

                $signatures[] = strtolower($value);
            }
        }

        return $t === null || $signatures === [] || count($signatures) > self::MAX_SIGNATURES ? null : [$t, $signatures];
    }

    /** `test` for sandbox events; anything else is live (A.22 describes only `test`), a missing mode `$missing`. */
    public static function environment(array $data, string $missing = 'live'): string
    {
        $mode = $data['mode'] ?? null;

        if (!is_string($mode) || trim($mode) === '') {
            return $missing === 'test' ? 'test' : 'live';
        }

        return strtolower(trim($mode)) === 'test' ? 'test' : 'live';
    }

    /** The delivery id as the event id: a plain id as is, anything else bounded and told apart by its hash. */
    public static function eventId(?string $id): ?string
    {
        $id = trim((string) $id);

        if ($id === '') {
            return null;
        }

        return preg_match('~^[0-9A-Za-z_-]{1,64}$~D', $id) === 1 ? $id : 'k-' . hash('sha256', $id);
    }

    private function reject(Connection $connection, string $reason): never
    {
        SoftEvents::fire(self::EVENT_REJECTED, [
            'route' => self::ROUTE_TEMPLATE,
            'provider' => $connection->provider(),
            'connection_public_id' => $connection->publicId(),
            'reason' => $reason,
            'ip' => SoftEvents::ip(),
            'at' => SoftEvents::now(),
        ]);

        throw new WebhookRejectedException('The webhook is not authentic.');
    }
}
