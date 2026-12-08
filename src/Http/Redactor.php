<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Http;

use Elcreator\aFina\Security\SecretMask;

/**
 * Redaction for everything the package logs, throws or stores (spec §26.1), on top of the kernel's SecretMask: the
 * `X-API-Key`, `Authorization` and `X-Webhook-Signature` headers, `api_key`, `webhook_secret`, the OAuth keys, any
 * credential value of the connection the caller names (raw, URL-encoded and base64) and email addresses in text.
 */
final class Redactor
{
    public const MASK = SecretMask::MASK;

    /** Keys and header names masked at any depth, compared case-insensitively. */
    public const KEYS = [
        'x-api-key', 'api_key', 'apikey', 'authorization', 'x-webhook-signature', 'webhook_secret', 'webhook_secret_next', 'secret',
        'access_token', 'refresh_token', 'id_token', 'client_secret', 'client_id', 'token', 'code_verifier',
        'password', 'signature',
    ];

    /** Query parameters whose values may be logged; any other value is masked (it may name a buyer). */
    public const SAFE_QUERY = ['limit', 'offset', 'page', 'dry_run', 'type', 'status', 'direction', 'format', 'from', 'to', 'after', 'module'];

    private const EMAIL = '~[\w.+\-]+(?:@|%40)[\w\-]+(?:\.[\w\-]+)+~i';

    /**
     * Free text such as an exception message or an efaktura.sk error message.
     *
     * @param list<string> $secrets credential values to remove
     */
    public static function text(string $text, array $secrets = [], int $limit = 1000): string
    {
        $text = SecretMask::scrub($text, self::variants($secrets));
        $text = (string) preg_replace_callback('~\bhttps?://\S+~i', static fn (array $m) => self::url($m[0]), $text);
        $text = (string) preg_replace(self::EMAIL, self::MASK, $text);

        return SecretMask::redact($text, $limit);
    }

    /** A URL with secret query values masked. */
    public static function url(string $url): string
    {
        return (string) preg_replace_callback('~([?&])([^=&#]+)=([^&#]*)~', static function (array $m): string {
            return in_array(strtolower(urldecode($m[2])), self::KEYS, true) ? $m[1] . $m[2] . '=' . self::MASK : $m[0];
        }, $url);
    }

    /**
     * A query for the request log: the values of SAFE_QUERY kept, every other value masked.
     *
     * @param array<string, mixed> $query
     * @return array<string, string>
     */
    public static function query(array $query): array
    {
        $out = [];

        foreach ($query as $name => $value) {
            $out[(string) $name] = in_array(strtolower((string) $name), self::SAFE_QUERY, true) && is_scalar($value)
                ? mb_substr((string) $value, 0, 64)
                : self::MASK;
        }

        return $out;
    }

    /**
     * A nested structure such as a request body.
     *
     * @param array<array-key, mixed> $values
     * @param list<string> $secrets
     * @return array<array-key, mixed>
     */
    public static function tree(array $values, array $secrets = []): array
    {
        $variants = self::variants($secrets);

        array_walk_recursive($values, static function (mixed &$value) use ($variants): void {
            if (is_string($value)) {
                $value = SecretMask::scrub($value, $variants);
            }
        });

        return SecretMask::tree($values, self::KEYS);
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @return array<string, string|list<string>>
     */
    public static function headers(array $headers): array
    {
        foreach ($headers as $name => $value) {
            if (in_array(strtolower((string) $name), self::KEYS, true)) {
                $headers[$name] = self::MASK;
            }
        }

        return $headers;
    }

    /**
     * Each secret as it may appear: raw, URL-encoded and base64 (HTTP Basic on the OAuth token endpoint).
     *
     * @param list<string> $secrets
     * @return list<string>
     */
    private static function variants(array $secrets): array
    {
        $out = [];

        foreach ($secrets as $secret) {
            if (!is_string($secret) || strlen($secret) < 4) {
                continue;
            }

            array_push($out, $secret, rawurlencode($secret), base64_encode($secret));
        }

        // Longest first, so a secret that contains another is masked whole.
        $out = array_values(array_unique($out));
        usort($out, static fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return $out;
    }
}
