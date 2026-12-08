<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Http;

use Elcreator\aFinaEfaktura\Exceptions\AccountBlocked;
use Elcreator\aFinaEfaktura\Exceptions\AuthFailed;
use Elcreator\aFinaEfaktura\Exceptions\ClientError;
use Elcreator\aFinaEfaktura\Exceptions\Conflict;
use Elcreator\aFinaEfaktura\Exceptions\CreditExhausted;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\NotFound;
use Elcreator\aFinaEfaktura\Exceptions\PolicyRefused;
use Elcreator\aFinaEfaktura\Exceptions\QuotaExhausted;
use Elcreator\aFinaEfaktura\Exceptions\RateLimited;
use Elcreator\aFinaEfaktura\Exceptions\SendDateRefused;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Exceptions\ValidationFailed;
use Elcreator\aFinaEfaktura\Support\Clock;

/**
 * An efaktura.sk error answer → the package's error (spec §20.1, A.25–A.27). Both body formats are read:
 * `{"error": {"code", "message", "details": [{"field", "message"}], "request_id"}}` and the flat `{"error": "…"}`
 * (402 on `peppol/send`, 413, the 422 send-date codes). A body this map cannot read is mapped by its HTTP status
 * alone; an unknown status is Transient, never permanent, so a misread answer never buries a delivery.
 */
final class ErrorMap
{
    /** 403 codes that name a plan or module limit (A.25); kept as the package's code. */
    public const PLAN_CODES = ['PLAN_FEATURE_UNAVAILABLE', 'PLAN_LIMIT_REACHED', 'MODULE_ACCESS_DENIED'];

    /** The 422 send-date codes (A.26) → the package's codes. */
    public const SEND_DATE_CODES = [
        'INVOICE_ISSUE_DATE_NOT_SEND_DATE' => SendDateRefused::SEND_DAY_MISSED,
        'INVOICE_ISSUE_DATE_TOO_OLD' => SendDateRefused::ISSUE_DATE_TOO_OLD,
    ];

    /**
     * Peppol state refusals known only by their message so far (owner-supplied docs, 2026-12-08; status and code
     * unverified): a send without an active Peppol account, and an organisation registered in the other Peppol
     * network than the key. Read from any 4xx; replaced by codes once G4 shows them.
     */
    public const PEPPOL_MESSAGES = [
        'PEPPOL_INACTIVE' => '~peppol\s+účet\s+nie\s+je\s+aktívn~iu',
        'PEPPOL_NETWORK_MISMATCH' => '~v\s+inej\s+peppol\s+siet~iu',
    ];

    /**
     * efaktura.sk does not take prices with VAT for this organisation (A.25; status unverified): permanent, the
     * remedy is `tax.price_mode = net`.
     */
    public const PRICES_INCLUDE_VAT_UNSUPPORTED = 'PRICES_INCLUDE_VAT_UNSUPPORTED';

    /**
     * Refusals of a Peppol send or a payment, kept as the package's code from any 4xx (codes assumed until G4, see
     * docs/efaktura-api-notes.md): a recipient outside Peppol (A.19), an invoice already sent, a paid invoice.
     */
    public const REFUSAL_CODES = ['RECEIVER_NOT_REGISTERED', 'ALREADY_SENT', 'ALREADY_PAID'];

    /** The one 403 text stable enough to read (owner-supplied OAuth docs): "API key does not have scope: …". */
    public const SCOPE_MESSAGE = '~does\s+not\s+have\s+scope~i';

    /** Used for a 429 without Retry-After or a readable reset time. */
    public const DEFAULT_RETRY_SECONDS = 60;

    public function __construct(private readonly Clock $clock = new Clock(), private readonly string $timeZone = 'Europe/Bratislava')
    {
    }

    /**
     * @param array<string, string> $headers lower-case names; `www-authenticate` is read on a 401
     * @param list<string> $secrets
     */
    public function failure(int $status, string $body, RateLimitHeaders $rate, array $headers = [], array $secrets = []): EfakturaException
    {
        $parsed = self::parse($body);
        $code = $parsed['code'];
        $detail = self::detail($parsed);
        $suffix = $detail !== '' ? ": {$detail}" : '';
        $requestId = $parsed['request_id'] ?? (isset($headers['x-request-id']) ? self::requestId($headers['x-request-id']) : null);

        return $this->classify($status, $code, $parsed, $suffix, $rate, $headers, $secrets)->withAnswer($code, $requestId);
    }

    /**
     * @param array{code: ?string, message: ?string, fields: array<string, list<string>>, request_id: ?string} $parsed
     * @param array<string, string> $headers
     * @param list<string> $secrets
     */
    private function classify(int $status, ?string $code, array $parsed, string $suffix, RateLimitHeaders $rate, array $headers, array $secrets): EfakturaException
    {
        $message = (string) ($parsed['message'] ?? '');

        if ($status >= 400 && $status < 500 && !in_array($status, [401, 429], true)) {
            if (in_array($code, self::REFUSAL_CODES, true)) {
                return new PolicyRefused($code, "efaktura.sk refused the request (HTTP {$status}){$suffix}.", $status, $secrets);
            }

            if ($code === self::PRICES_INCLUDE_VAT_UNSUPPORTED) {
                return new PolicyRefused($code, "efaktura.sk does not take prices with VAT (HTTP {$status}){$suffix}.", $status, $secrets);
            }

            foreach (self::PEPPOL_MESSAGES as $packageCode => $pattern) {
                if ($message !== '' && preg_match($pattern, $message) === 1) {
                    return new PolicyRefused($packageCode, "efaktura.sk refused the Peppol send (HTTP {$status}){$suffix}.", $status, $secrets);
                }
            }
        }

        return match (true) {
            $status === 400 => new ValidationFailed($parsed['fields'], "efaktura.sk refused the data (HTTP 400){$suffix}.", 400, $secrets),
            $status === 401 => $this->unauthorized($parsed, $headers, $suffix, $secrets),
            $status === 402 => $code === 'INSUFFICIENT_CREDIT' || ($code === null && stripos($message, 'credit') !== false)
                ? new CreditExhausted("efaktura.sk has no Peppol credit left for the send (HTTP 402){$suffix}.", $secrets)
                : new AccountBlocked(AccountBlocked::ACCOUNT_BLOCKED, "The efaktura.sk account cannot work (HTTP 402){$suffix}.", 402, $secrets),
            $status === 403 => $this->forbidden($code, $message, $suffix, $secrets),
            $status === 404 => new NotFound("efaktura.sk does not know the record (HTTP 404){$suffix}.", $secrets),
            $status === 409 && $code === 'IDENTITY_MISMATCH' => new ValidationFailed($parsed['fields'], "The buyer's ids do not match the register (HTTP 409){$suffix}.", 409, $secrets, ValidationFailed::BUYER_IDENTITY_MISMATCH),
            $status === 409 => new Conflict("efaktura.sk reports a conflict (HTTP 409){$suffix}.", $secrets),
            $status === 422 && isset(self::SEND_DATE_CODES[(string) $code]) => new SendDateRefused(self::SEND_DATE_CODES[$code], "efaktura.sk refused the send because of the issue date (HTTP 422){$suffix}.", $secrets),
            $status === 422 => new ValidationFailed($parsed['fields'], "efaktura.sk refused the data (HTTP 422){$suffix}.", 422, $secrets),
            $status === 429 && $code === 'API_LIMIT_EXCEEDED' => new QuotaExhausted($this->secondsToNextMonth(), "The organisation's monthly efaktura.sk calls are used up (HTTP 429)."),
            $status === 429 => new RateLimited(max(1, $rate->retryAfter ?? $rate->secondsUntilReset($this->clock->now()) ?? self::DEFAULT_RETRY_SECONDS), "efaktura.sk's request limit is reached (HTTP 429)."),
            $status >= 400 && $status < 500 => new ClientError($status, "efaktura.sk refused the request (HTTP {$status}){$suffix}.", $secrets),
            $status >= 500 => new Transient(Transient::SERVER, "efaktura.sk failed (HTTP {$status}){$suffix}.", $status, true, $secrets),
            default => new Transient(Transient::UNKNOWN, "efaktura.sk answered with an error the package does not know (HTTP {$status}){$suffix}.", $status, true, $secrets),
        };
    }

    /**
     * Reads both body formats.
     *
     * @return array{code: ?string, message: ?string, fields: array<string, list<string>>, request_id: ?string}
     */
    public static function parse(string $body): array
    {
        $data = json_decode($body, true);
        $data = is_array($data) ? $data : [];
        $error = $data['error'] ?? null;
        $code = null;
        $message = null;
        $fields = [];
        $requestId = null;

        if (is_array($error)) {
            $code = self::code($error['code'] ?? null);
            $message = is_string($error['message'] ?? null) ? $error['message'] : null;
            $requestId = self::requestId($error['request_id'] ?? null);

            foreach (is_array($error['details'] ?? null) ? $error['details'] : [] as $detail) {
                if (!is_array($detail)) {
                    continue;
                }

                $field = substr((string) preg_replace('~[^A-Za-z0-9_.\[\]]~', '', (string) ($detail['field'] ?? '')), 0, 64);
                $text = is_scalar($detail['message'] ?? null) ? mb_substr((string) $detail['message'], 0, 200) : '';

                if ($field !== '' && count($fields) < 20 && count($fields[$field] ?? []) < 5) {
                    $fields[$field][] = $text;
                }
            }
        } elseif (is_string($error)) {
            // The flat format: either a code or a message, sometimes with the code next to it.
            $code = self::code($data['code'] ?? null) ?? self::code($error);
            $message = self::code($error) === null ? $error : (is_string($data['message'] ?? null) ? $data['message'] : null);

            if ($code === null) {
                foreach ([...array_keys(self::SEND_DATE_CODES), 'INSUFFICIENT_CREDIT'] as $known) {
                    if (str_contains($error, $known)) {
                        $code = $known;
                    }
                }
            }
        }

        $requestId ??= self::requestId($data['request_id'] ?? null);

        return [
            'code' => $code,
            'message' => $message !== null ? mb_substr($message, 0, 300) : null,
            'fields' => $fields,
            'request_id' => $requestId,
        ];
    }

    /**
     * @param array<string, string> $headers
     * @param list<string> $secrets
     */
    private function unauthorized(array $parsed, array $headers, string $suffix, array $secrets): AuthFailed
    {
        // A revoked OAuth connection says so in the body or in WWW-Authenticate (owner-supplied docs).
        $revoked = str_contains(strtolower(($headers['www-authenticate'] ?? '') . ' ' . ($parsed['message'] ?? '') . ' ' . ($parsed['code'] ?? '')), 'connection_revoked');

        return new AuthFailed($revoked
            ? "The efaktura.sk connection was revoked in efaktura.sk (HTTP 401){$suffix}."
            : "efaktura.sk refused the credentials (HTTP 401){$suffix}.", $revoked, $secrets);
    }

    /** @param list<string> $secrets */
    private function forbidden(?string $code, string $message, string $suffix, array $secrets): EfakturaException
    {
        if ($code === 'ORG_READ_ONLY') {
            return new AccountBlocked(AccountBlocked::ORG_READ_ONLY, "The efaktura.sk organisation is read-only (HTTP 403){$suffix}.", 403, $secrets);
        }

        if (in_array($code, self::PLAN_CODES, true)) {
            return new PolicyRefused($code, "efaktura.sk's plan refuses the request (HTTP 403){$suffix}.", 403, $secrets);
        }

        // Only the scope text is read; every other 403 (missing or foreign organisation, Slovak texts) is FORBIDDEN.
        return new PolicyRefused(preg_match(self::SCOPE_MESSAGE, $message) === 1 ? 'SCOPE_MISSING' : 'FORBIDDEN', "efaktura.sk refused the request (HTTP 403){$suffix}.", 403, $secrets);
    }

    /** Seconds until the 1st of the next month, 00:05 in Bratislava (the monthly quota restarts). */
    public function secondsToNextMonth(): int
    {
        $zone = new \DateTimeZone($this->timeZone);
        $now = $this->clock->now()->setTimezone($zone);
        $next = $now->modify('first day of next month')->setTime(0, 5);

        return max(1, $next->getTimestamp() - $now->getTimestamp());
    }

    private static function code(mixed $value): ?string
    {
        return is_string($value) && preg_match('~^[A-Z][A-Z0-9_]{1,63}$~', $value) === 1 ? $value : null;
    }

    private static function requestId(mixed $value): ?string
    {
        return is_string($value) && preg_match('~^[A-Za-z0-9._:-]{1,80}$~', $value) === 1 ? $value : null;
    }

    /** `CODE (message)` and `field: message; field: message`, short. */
    private static function detail(array $parsed): string
    {
        $parts = [];
        $head = trim(($parsed['code'] ?? '') . ($parsed['message'] !== null ? ' (' . $parsed['message'] . ')' : ''));

        if ($head !== '') {
            $parts[] = $head;
        }

        foreach ($parsed['fields'] as $field => $messages) {
            $parts[] = $field . ': ' . implode(', ', $messages);
        }

        return mb_substr(implode('; ', $parts), 0, 400);
    }
}
