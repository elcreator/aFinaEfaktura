<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Testing;

/**
 * A failure the fake answers with instead of (or after) handling a request.
 *
 * - `rate_limited`: 429 `RATE_LIMITED` with `Retry-After`;
 * - `api_limit_exceeded`: 429 `API_LIMIT_EXCEEDED` (the monthly calls are used up);
 * - `server_error`: a 5xx `INTERNAL_ERROR`;
 * - `error`: any status with an efaktura.sk code, nested or flat (401 `UNAUTHORIZED`, 403 `PLAN_LIMIT_REACHED`,
 *   402 `INSUFFICIENT_CREDIT` flat, ...);
 * - `timeout`: the request never reaches efaktura.sk (in-process: a connect timeout);
 * - `timeout_after_write`: efaktura.sk applies the request, then the answer is lost. In-process the client gets a
 *   read timeout; over HTTP the fake sleeps `delaySeconds` before answering, past the client's timeout;
 * - `preview_ubl`: an XML download says `X-Efaktura-Ubl-Source: preview` even after the Peppol send.
 */
final class Fault
{
    public const RATE_LIMITED = 'rate_limited';
    public const API_LIMIT_EXCEEDED = 'api_limit_exceeded';
    public const SERVER_ERROR = 'server_error';
    public const ERROR = 'error';
    public const TIMEOUT = 'timeout';
    public const TIMEOUT_AFTER_WRITE = 'timeout_after_write';
    public const PREVIEW_UBL = 'preview_ubl';

    /** Kinds that let the request through to the handler. */
    public const APPLYING = [self::TIMEOUT_AFTER_WRITE, self::PREVIEW_UBL];

    private function __construct(
        public readonly string $kind,
        public readonly int $status = 0,
        public readonly int $retryAfter = 0,
        public readonly float $delaySeconds = 0.0,
        public readonly string $code = '',
        public readonly string $message = '',
        public readonly bool $flat = false,
    ) {
    }

    public static function rateLimited(int $retryAfter = 30): self
    {
        return new self(self::RATE_LIMITED, 429, max(0, $retryAfter), 0.0, 'RATE_LIMITED', 'Príliš veľa požiadaviek.');
    }

    public static function apiLimitExceeded(): self
    {
        return new self(self::API_LIMIT_EXCEEDED, 429, 0, 0.0, 'API_LIMIT_EXCEEDED', 'Mesačný limit API volaní bol prekročený.');
    }

    public static function serverError(int $status = 500, string $code = 'INTERNAL_ERROR'): self
    {
        if ($status < 500 || $status > 599) {
            throw new \InvalidArgumentException('A server error needs a 5xx status.');
        }

        return new self(self::SERVER_ERROR, $status, 0, 0.0, $code, 'Injected by FakeEfaktura.');
    }

    /** Any error answer: `$flat` sends `{"error": "<message>", "code": "<code>"}` instead of the nested body. */
    public static function error(int $status, string $code, string $message = 'Injected by FakeEfaktura.', bool $flat = false): self
    {
        if ($status < 400 || $status > 599) {
            throw new \InvalidArgumentException('An error needs a 4xx or 5xx status.');
        }

        return new self(self::ERROR, $status, 0, 0.0, $code, $message, $flat);
    }

    public static function unauthorized(): self
    {
        return self::error(401, 'UNAUTHORIZED', 'Neplatný API kľúč.');
    }

    public static function forbidden(string $code = 'FORBIDDEN', string $message = 'Injected by FakeEfaktura.'): self
    {
        return self::error(403, $code, $message);
    }

    /** 402: `INSUFFICIENT_CREDIT` comes flat (A.27). */
    public static function paymentRequired(string $code = 'INSUFFICIENT_CREDIT'): self
    {
        return self::error(402, $code, $code === 'INSUFFICIENT_CREDIT' ? 'Nedostatok kreditov na odoslanie cez Peppol.' : 'Platba za účet zlyhala.', $code === 'INSUFFICIENT_CREDIT');
    }

    public static function timeout(float $delaySeconds = 31.0): self
    {
        return new self(self::TIMEOUT, 0, 0, $delaySeconds);
    }

    public static function timeoutAfterWrite(float $delaySeconds = 31.0): self
    {
        return new self(self::TIMEOUT_AFTER_WRITE, 0, 0, $delaySeconds);
    }

    public static function previewUbl(): self
    {
        return new self(self::PREVIEW_UBL);
    }

    public function appliesRequest(): bool
    {
        return in_array($this->kind, self::APPLYING, true);
    }

    public function isTimeout(): bool
    {
        return $this->kind === self::TIMEOUT || $this->kind === self::TIMEOUT_AFTER_WRITE;
    }

    public function toArray(): array
    {
        return ['kind' => $this->kind, 'status' => $this->status, 'retry_after' => $this->retryAfter, 'delay' => $this->delaySeconds,
            'code' => $this->code, 'message' => $this->message, 'flat' => $this->flat];
    }

    public static function fromArray(array $data): self
    {
        $delay = isset($data['delay']) ? (float) $data['delay'] : 31.0;

        return match ($data['kind'] ?? null) {
            self::RATE_LIMITED => self::rateLimited((int) ($data['retry_after'] ?? 30)),
            self::API_LIMIT_EXCEEDED => self::apiLimitExceeded(),
            self::SERVER_ERROR => self::serverError((int) ($data['status'] ?? 500), (string) ($data['code'] ?? 'INTERNAL_ERROR')),
            self::ERROR => self::error((int) ($data['status'] ?? 400), (string) ($data['code'] ?? 'BAD_REQUEST'), (string) ($data['message'] ?? 'Injected by FakeEfaktura.'), (bool) ($data['flat'] ?? false)),
            self::TIMEOUT => self::timeout($delay),
            self::TIMEOUT_AFTER_WRITE => self::timeoutAfterWrite($delay),
            self::PREVIEW_UBL => self::previewUbl(),
            default => throw new \InvalidArgumentException('Unknown fault kind.'),
        };
    }
}
