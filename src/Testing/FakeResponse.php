<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Testing;

/** What the fake answers. A timeout carries no answer the client may see. */
final class FakeResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
        public readonly ?Fault $timeout = null,
    ) {
    }

    /** @param array<array-key, mixed> $body */
    public static function json(int $status, array $body, array $headers = []): self
    {
        return new self(
            $status,
            (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            $headers + ['Content-Type' => 'application/json; charset=utf-8'],
        );
    }

    /**
     * efaktura.sk's error body (A.25): `{error: {code, message, details[], request_id}}`; the request id is added
     * by the engine.
     *
     * @param list<array{field: string, message: string}> $details
     */
    public static function error(int $status, string $code, string $message, array $details = []): self
    {
        return self::json($status, ['error' => ['code' => $code, 'message' => $message] + ($details !== [] ? ['details' => $details] : [])]);
    }

    /** The flat body some answers use (A.26, A.27): `{error: "<message>", code: "<code>"}`. */
    public static function flat(int $status, string $code, string $message): self
    {
        return self::json($status, ['error' => $message, 'code' => $code]);
    }

    /** @param array<string, string> $headers */
    public function withHeaders(array $headers): self
    {
        return new self($this->status, $this->body, $headers + $this->headers, $this->timeout);
    }

    public function withBody(string $body): self
    {
        return new self($this->status, $body, $this->headers, $this->timeout);
    }

    public function withTimeout(Fault $fault): self
    {
        return new self($this->status, $this->body, $this->headers, $fault);
    }

    /** @return array<array-key, mixed> */
    public function data(): array
    {
        $data = json_decode($this->body, true);

        return is_array($data) ? $data : [];
    }
}
