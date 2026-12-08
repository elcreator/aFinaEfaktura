<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Http;

use Elcreator\aFinaEfaktura\Exceptions\AuthFailed;
use Elcreator\aFinaEfaktura\Exceptions\ConfigurationError;
use Elcreator\aFinaEfaktura\Exceptions\DownloadTooLarge;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\InDoubt;
use Elcreator\aFinaEfaktura\Exceptions\PaginationLimit;
use Elcreator\aFinaEfaktura\Exceptions\RateLimited;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Sleeper;
use Elcreator\aFinaEfaktura\Support\SystemSleeper;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The efaktura.sk Agent API transport of one connection (`https://api.efaktura.sk/v1/agent/…`, A.1).
 *
 * - Paths: `invoices` is relative to `/v1/agent/`; a leading slash (`/v1/agent/organizations`) is relative to the
 *   base URL.
 * - Every request carries `Accept: application/json` (or the file type), the User-Agent and the credentials: the
 *   API key and the organisation (`X-API-Key`, `X-Organization-Id`), or the OAuth bearer token (see ClientConfig).
 *   With an API key, a request for an organisation's data is not sent without the organisation; only the
 *   organisation list (`/v1/agent/organizations`) works without one. With a token, a 401 that is not a revoked
 *   connection invalidates the token once and sends the request once more.
 * - `Idempotency-Key` is sent as given and logged only as the first 8 hex characters of its SHA-256.
 * - The window limit is read from each answer. When few requests are left, the next request first waits for the
 *   reset (up to 10 s) or is refused with RateLimited; a successful answer is never turned into an error.
 * - No other retries: a write whose answer was lost is InDoubt and never sent again here.
 * - An optional RequestGuard (the connection's throttle, monthly quota and status, EF02) is asked before each request
 *   and told about each answer.
 * - One log line per request: method, path, the query with only safe values, status, duration, the window's
 *   remaining requests and reset, and `X-Request-Id`. Nothing else (no body, key, token or User-Agent).
 */
final class EfakturaClient
{
    public const PREFIX = '/v1/agent/';

    /** limit/offset page size (A.17: `limit` up to 1000 where documented; 100 by default). */
    public const PAGE_SIZE = 100;
    public const MAX_PAGE_SIZE = 1000;

    /** Paths an API key may call without an organisation. */
    public const ORGANIZATION_FREE = ['/v1/agent/organizations'];

    private const ERROR_BODY_BYTES = 65536;

    private readonly Clock $clock;

    private readonly Sleeper $sleeper;

    private readonly LoggerInterface $logger;

    private readonly ErrorMap $errors;

    private ?RateLimitHeaders $lastRate = null;

    public function __construct(
        private readonly ClientConfig $config,
        private readonly Factory $http,
        private readonly ?TokenProvider $tokens = null,
        ?LoggerInterface $logger = null,
        ?Clock $clock = null,
        ?Sleeper $sleeper = null,
        private readonly ?RequestGuard $guard = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->clock = $clock ?? new Clock();
        $this->sleeper = $sleeper ?? new SystemSleeper();
        $this->errors = new ErrorMap($this->clock);

        if ($config->authMode === ClientConfig::OAUTH && $tokens === null) {
            throw new ConfigurationError(ConfigurationError::CREDENTIALS, 'An OAuth connection needs a token provider.');
        }
    }

    public function config(): ClientConfig
    {
        return $this->config;
    }

    /** The limit stated by the last answer, if any. */
    public function lastRateLimit(): ?RateLimitHeaders
    {
        return $this->lastRate;
    }

    /** @param array<string, scalar|null> $query */
    public function get(string $path, array $query = []): EfakturaResponse
    {
        return $this->send('GET', $path, $query);
    }

    /**
     * @param array<string, mixed>|null $body JSON object; null sends no body
     * @param string|null $idempotencyKey sent as `Idempotency-Key` exactly as given
     */
    public function post(string $path, ?array $body = null, array $query = [], ?string $idempotencyKey = null): EfakturaResponse
    {
        return $this->send('POST', $path, $query, $body, $idempotencyKey);
    }

    /** @param array<string, mixed>|null $body */
    public function patch(string $path, ?array $body = null, array $query = []): EfakturaResponse
    {
        return $this->send('PATCH', $path, $query, $body);
    }

    public function delete(string $path, array $query = []): EfakturaResponse
    {
        return $this->send('DELETE', $path, $query);
    }

    /**
     * @param array<string, scalar|null> $query
     * @param array<string, mixed>|null $json
     * @throws EfakturaException
     */
    public function send(string $method, string $path, array $query = [], ?array $json = null, ?string $idempotencyKey = null): EfakturaResponse
    {
        $method = strtoupper($method);
        [$response, $duration] = $this->exchange($method, $path, $query, $json, 'application/json', $idempotencyKey, false);
        $body = $response->body();
        $data = $body === '' ? [] : json_decode($body, true);

        if (!is_array($data)) {
            throw $method === 'GET'
                ? new Transient(Transient::INVALID_RESPONSE, "efaktura.sk answered HTTP {$response->status()} with a body that is not JSON.", $response->status())
                : new InDoubt("efaktura.sk accepted the write with HTTP {$response->status()} but the answer is not readable JSON.", $response->status());
        }

        [$payload, $meta] = EfakturaResponse::unwrap($data);

        $headers = [];

        foreach (EfakturaResponse::KEPT_HEADERS as $name) {
            if ($response->header($name) !== '') {
                $headers[$name] = $response->header($name);
            }
        }

        return new EfakturaResponse($response->status(), $payload, $this->lastRate ?? new RateLimitHeaders(), self::requestIdOf($response), $duration, $meta, $headers);
    }

    /**
     * Every record of a list: `limit`/`offset` pages until a page is shorter than the limit or the answer says there
     * is no more (A.17). Where a list documents no paging the first page is all there is (docs/efaktura-api-notes.md).
     *
     * @param array<string, scalar|null> $query
     * @return list<array<string, mixed>>
     * @throws EfakturaException PaginationLimit beyond `http.max_pages`
     */
    public function paginate(string $path, array $query = [], int $pageSize = self::PAGE_SIZE): array
    {
        $pageSize = max(1, min(self::MAX_PAGE_SIZE, $pageSize));
        $records = [];

        for ($page = 0; ; $page++) {
            if ($page >= $this->config->maxPages) {
                throw new PaginationLimit("The list has more than {$this->config->maxPages} pages.");
            }

            $response = $this->get($path, ['limit' => $pageSize, 'offset' => $page * $pageSize] + $query);
            $rows = $response->data;

            if (!array_is_list($rows)) {
                throw new Transient(Transient::INVALID_RESPONSE, 'efaktura.sk answered a list request with something other than a list.', 200);
            }

            array_push($records, ...$rows);

            if (count($rows) < $pageSize || ($response->meta['has_more'] ?? null) === false) {
                return $records;
            }
        }
    }

    /**
     * An invoice file (`invoices/{id}/pdf` or `invoices/{id}/xml`, A.12) with its type, name and UBL source. A file
     * larger than `maxDownloadBytes` (the kernel's `documents.max_bytes`) is refused from its Content-Length, or as
     * soon as more bytes arrive, without reading it whole.
     */
    public function download(string $path, string $accept = '*/*'): Download
    {
        [$response] = $this->exchange('GET', $path, [], null, $accept, null, true);
        $limit = $this->config->maxDownloadBytes;
        $length = $response->header('Content-Length');

        if ($length !== '' && ctype_digit($length) && (int) $length > $limit) {
            throw new DownloadTooLarge("The efaktura.sk file is larger than {$limit} bytes (documents.max_bytes).");
        }

        $bytes = self::read($response, $limit + 1);

        if (strlen($bytes) > $limit) {
            throw new DownloadTooLarge("The efaktura.sk file is larger than {$limit} bytes (documents.max_bytes).");
        }

        if ($bytes === '') {
            throw new Transient(Transient::INVALID_RESPONSE, "efaktura.sk answered HTTP {$response->status()} without a file.", $response->status());
        }

        return new Download(
            $bytes,
            (string) ($response->header('Content-Type') ?: 'application/octet-stream'),
            Download::filename($response->header('Content-Disposition') ?: null),
            Download::source($response->header('X-Efaktura-Ubl-Source') ?: null),
            self::requestIdOf($response),
        );
    }

    /** A cheap read (`GET /v1/agent/organizations`): false only when efaktura.sk does not answer at all or fails. */
    public function ping(): bool
    {
        try {
            $this->get('/v1/agent/organizations');
        } catch (Transient) {
            return false;
        } catch (EfakturaException) {
            // Any other answer (401, 403, 429, ...) proves the service is up.
        }

        return true;
    }

    /** The absolute URL of a path (see the class comment). */
    public function url(string $path): string
    {
        return $this->config->baseUrl . self::fullPath($path);
    }

    /** `/v1/agent/<path>` for a relative path; an absolute one as it is. */
    public static function fullPath(string $path): string
    {
        $path = (string) parse_url($path, PHP_URL_PATH);

        return str_starts_with($path, '/') ? $path : self::PREFIX . $path;
    }

    /**
     * Sends one request (with the single token renewal) and answers the 2xx response with its duration in ms.
     *
     * @return array{0: Response, 1: int}
     */
    private function exchange(string $method, string $path, array $query, ?array $json, string $accept, ?string $idempotencyKey, bool $stream): array
    {
        $started = hrtime(true);
        $status = null;
        $fullPath = self::fullPath($path);
        $logQuery = Redactor::query($query);
        $requestId = null;

        try {
            $headers = $this->baseHeaders($fullPath, $accept, $idempotencyKey);
            $this->gate();
            $this->guard?->before($method, $fullPath);
            $token = $this->tokens?->token();
            $response = $this->answer($method, $fullPath, $query, $json, $headers, $token, $stream);
            // A streamed body cannot be read twice: whatever is read for the 401 check is kept for the error.
            $errorBody = null;

            if ($response->status() === 401 && $this->tokens !== null) {
                $errorBody = self::read($response, self::ERROR_BODY_BYTES);

                if (!self::revoked($response, $errorBody)) {
                    // The retry is a new request: it counts against the window and passes the guard again.
                    $this->remember($response);
                    $this->tokens->invalidate();
                    $this->gate();
                    $this->guard?->before($method, $fullPath);
                    $token = $this->tokens->token();
                    $response = $this->answer($method, $fullPath, $query, $json, $headers, $token, $stream);
                    $errorBody = null;
                }
            }

            $status = $response->status();
            $requestId = self::requestIdOf($response);
            // Only this answer's headers count for its error: an earlier reset may be stale.
            $rate = $this->remember($response);

            if ($status < 200 || $status >= 300) {
                $headers = ['www-authenticate' => (string) $response->header('WWW-Authenticate'), 'x-request-id' => (string) $requestId];
                $error = $this->errors->failure($status, $errorBody ?? self::read($response, self::ERROR_BODY_BYTES), $rate, $headers, $this->secrets($token));

                throw $this->refused($fullPath, $error);
            }

            $duration = self::elapsedMs($started);
            $this->log('info', $method, $fullPath, $logQuery, $status, $duration, $requestId, $idempotencyKey);

            return [$response, $duration];
        } catch (EfakturaException $e) {
            $this->log('warning', $method, $fullPath, $logQuery, $e->httpStatus ?? $status, self::elapsedMs($started), $requestId ?? $e->requestId, $idempotencyKey);

            throw $e;
        }
    }

    /** @return array<string, string> */
    private function baseHeaders(string $fullPath, string $accept, ?string $idempotencyKey): array
    {
        $headers = ['User-Agent' => $this->config->userAgent, 'Accept' => $accept];

        if ($this->config->authMode === ClientConfig::API_KEY) {
            $headers['X-API-Key'] = (string) $this->config->apiKey;

            if ($this->config->organizationId === null && !in_array($fullPath, self::ORGANIZATION_FREE, true)) {
                throw new ConfigurationError(ConfigurationError::ORGANIZATION, 'The connection has no efaktura.sk organization id; nothing was sent.');
            }
        }

        if ($this->config->organizationId !== null) {
            $headers['X-Organization-Id'] = $this->config->organizationId;
        }

        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return $headers;
    }

    /** Sends once and tells the guard that efaktura.sk answered. */
    private function answer(string $method, string $fullPath, array $query, ?array $json, array $headers, ?string $token, bool $stream): Response
    {
        $response = $this->transmit($method, $this->config->baseUrl . $fullPath, $query, $json, $headers, $token, $stream);
        $this->guard?->answered($fullPath, $response->status());

        return $response;
    }

    /** Hands an error efaktura.sk answered with to the guard, then back to be thrown. */
    private function refused(string $fullPath, EfakturaException $error): EfakturaException
    {
        $this->guard?->failed($fullPath, $error);

        return $error;
    }

    /** Waits for the window reset when the last answer left `reserve` requests or fewer. */
    private function gate(): void
    {
        $rate = $this->lastRate;

        if ($rate === null || !$rate->known() || $rate->remaining > $this->config->reserve) {
            return;
        }

        $wait = (int) $rate->secondsUntilReset($this->clock->now());

        if ($wait > ClientConfig::MAX_WAIT_SECONDS) {
            throw new RateLimited($wait, "Only {$rate->remaining} efaktura.sk requests are left until the window resets in {$wait} s.", null);
        }

        if ($wait > 0) {
            $this->sleeper->sleep($wait);
        }

        $this->lastRate = null;
    }

    private function remember(Response $response): RateLimitHeaders
    {
        // Not `?:`: the header "0" (an exhausted window) is falsy.
        $header = static fn (string $name): ?string => $response->header($name) === '' ? null : $response->header($name);
        $rate = RateLimitHeaders::parse($header('X-RateLimit-Limit'), $header('X-RateLimit-Remaining'), $header('X-RateLimit-Reset'), $header('Retry-After'));

        if ($rate->known()) {
            $this->lastRate = $rate;
        }

        return $rate;
    }

    private function transmit(string $method, string $url, array $query, ?array $json, array $headers, ?string $token, bool $stream): Response
    {
        try {
            $request = $this->http
                ->withHeaders($headers)
                ->timeout($this->config->timeout)
                ->connectTimeout($this->config->connectTimeout)
                ->withoutRedirecting();

            if ($token !== null) {
                $request = $request->withToken($token);
            }

            if ($stream) {
                $request = $request->withOptions(['stream' => true]);
            }

            return $request->send($method, $url, array_filter([
                'query' => $query === [] ? null : $query,
                'json' => $json,
            ], static fn ($v) => $v !== null));
        } catch (ConnectionException|TransferException $e) {
            throw $this->transportFailure($method, $e->getMessage());
        }
    }

    /**
     * Only a failure that provably happened before the request left (DNS, refused connection, TLS handshake,
     * connect timeout) is "not sent". Anything else on a write is in doubt. The transport message is not kept: it
     * can echo the URL.
     */
    private function transportFailure(string $method, string $message): EfakturaException
    {
        $curl = preg_match('~cURL error (\d+)~', $message, $m) === 1 ? (int) $m[1] : null;
        $connectTimeout = preg_match('~connection time(d )?out after|resolving timed out after~i', $message) === 1;
        $beforeSend = $curl !== null
            ? in_array($curl, [6, 7, 35, 51, 58, 60, 77, 83], true) || ($curl === 28 && $connectTimeout)
            : $connectTimeout || preg_match('~could not resolve|failed to connect|connection refused~i', $message) === 1;
        $timeout = $curl !== null ? $curl === 28 : preg_match('~timed out|timeout~i', $message) === 1;
        $suffix = $curl !== null ? " (cURL error {$curl})" : '';

        if ($beforeSend) {
            return new Transient(Transient::NETWORK, "efaktura.sk could not be reached; nothing was sent{$suffix}.", null, false);
        }

        if ($method !== 'GET') {
            return new InDoubt(($timeout
                ? 'efaktura.sk did not answer the write in time; it may have been applied'
                : 'The connection to efaktura.sk broke during the write; it may have been applied') . "{$suffix}.");
        }

        return new Transient($timeout ? Transient::TIMEOUT : Transient::NETWORK, ($timeout ? 'efaktura.sk did not answer in time' : 'The connection to efaktura.sk broke') . "{$suffix}.");
    }

    /** @return list<string> the connection's credential values plus the current token */
    private function secrets(?string $token): array
    {
        return array_values(array_filter([...$this->config->secrets, (string) $this->config->apiKey, (string) $token], static fn (string $s) => $s !== ''));
    }

    /** At most `$limit` bytes of the body, read from the stream so a huge body is never held whole. */
    private static function read(Response $response, int $limit): string
    {
        $body = $response->toPsrResponse()->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $bytes = '';

        while (!$body->eof() && strlen($bytes) < $limit) {
            $chunk = $body->read(min(65536, $limit - strlen($bytes)));

            if ($chunk === '') {
                break;
            }

            $bytes .= $chunk;
        }

        return $bytes;
    }

    private static function revoked(Response $response, string $body): bool
    {
        return str_contains(strtolower($response->header('WWW-Authenticate') . ' ' . $body), 'connection_revoked');
    }

    private static function requestIdOf(Response $response): ?string
    {
        $id = trim((string) $response->header('X-Request-Id'));

        return preg_match('~^[A-Za-z0-9._:-]{1,80}$~', $id) === 1 ? $id : null;
    }

    private function log(string $level, string $method, string $path, array $query, ?int $status, int $duration, ?string $requestId, ?string $idempotencyKey): void
    {
        $this->logger->log($level, 'afinaefaktura.http', array_filter([
            'method' => $method,
            'path' => $path,
            'query' => $query === [] ? null : $query,
            'status' => $status,
            'duration_ms' => $duration,
            'rate_remaining' => $this->lastRate?->remaining,
            'rate_reset' => $this->lastRate?->reset,
            'request_id' => $requestId,
            'idempotency_key' => $idempotencyKey === null ? null : substr(hash('sha256', $idempotencyKey), 0, 8),
        ], static fn ($v) => $v !== null));
    }

    private static function elapsedMs(int $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }
}
