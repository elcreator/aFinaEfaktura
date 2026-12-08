<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Testing;

/**
 * HTTP mode of the fake, for the demo stand and black-box tests:
 *
 *     EFAKTURA_FAKE_STATE=/tmp/fake-efaktura.json php -S 0.0.0.0:8099 src/Testing/fake-efaktura-router.php
 *
 * and `http.base_url = http://<host>:8099` on a test connection. `php -S` runs every request as a fresh script, so
 * the state lives in a JSON file and each request holds an exclusive lock while it reads, handles and writes it.
 * Any host is served.
 *
 * `/__fake/...` drives the fake (journal, faults, clock, limits, switches, Peppol
 * participants, reset, records) and is not journaled.
 * Local and demo use only: it has no authentication, so never expose it. Over HTTP both timeout faults look like a
 * lost answer (the stub sleeps past the client's timeout), since a refused connection cannot be simulated from
 * inside the server.
 */
final class FakeHttpServer
{
    public function __construct(private readonly string $stateFile)
    {
    }

    public static function fromEnvironment(): self
    {
        $state = (string) getenv('EFAKTURA_FAKE_STATE');

        return new self($state !== '' ? $state : sys_get_temp_dir() . '/afinaefaktura-fake.json');
    }

    /** Serves the current `php -S` request. */
    public function serve(): void
    {
        $headers = function_exists('getallheaders') ? (array) getallheaders() : [];
        $response = $this->respond(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            (string) ($_SERVER['REQUEST_URI'] ?? '/'),
            $headers,
            (string) file_get_contents('php://input'),
            (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'),
        );

        if ($response->timeout !== null) {
            // Outlive the client's timeout; the state is already saved and unlocked.
            usleep((int) ($response->timeout->delaySeconds * 1_000_000));
        }

        http_response_code($response->status > 0 ? $response->status : 504);

        foreach ($response->headers as $name => $value) {
            header("{$name}: {$value}");
        }

        echo $response->status > 0 ? $response->body : '{"error":{"code":"TIMEOUT","message":"Injected by FakeEfaktura."}}';
    }

    /** @param array<string, string> $headers */
    public function respond(string $method, string $uri, array $headers, string $body, string $host = 'localhost'): FakeResponse
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);

        return $this->locked(function (FakeEfaktura $fake) use ($method, $uri, $headers, $body, $host, $path): FakeResponse {
            if (str_starts_with($path, '/__fake/')) {
                return $this->control($fake, strtoupper($method), substr($path, strlen('/__fake/')), $uri, $body);
            }

            return $fake->handle($method, 'http://' . $host . $uri, $headers, $body);
        });
    }

    private function control(FakeEfaktura $fake, string $method, string $action, string $uri, string $body): FakeResponse
    {
        $input = json_decode($body, true);
        $input = is_array($input) ? $input : [];
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        try {
            switch (true) {
                case $method === 'GET' && $action === 'health':
                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'GET' && $action === 'journal':
                    return FakeResponse::json(200, ['calls' => array_map(static fn (FakeCall $c) => $c->toArray(), $fake->calls())]);
                case $method === 'DELETE' && $action === 'journal':
                    $fake->clearJournal();

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'reset':
                    $fake->resetTo(FakeEfaktura::seededState());

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'faults':
                    $fake->inject(Fault::fromArray($input), (string) ($input['method'] ?? '*'), (string) ($input['path'] ?? '**'), (int) ($input['times'] ?? 1));

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'DELETE' && $action === 'faults':
                    $fake->clearFaults();

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'clock':
                    if (isset($input['freeze'])) {
                        $fake->freeze((string) $input['freeze']);
                    }

                    $fake->advance((int) ($input['advance'] ?? 0));

                    return FakeResponse::json(200, ['ok' => true, 'now' => $fake->now()->format(DATE_ATOM)]);
                case $method === 'POST' && $action === 'limits':
                    if (isset($input['key'], $input['per_minute'])) {
                        $fake->keyLimit((string) $input['key'], (int) $input['per_minute']);
                    }

                    if (isset($input['organization']) && array_key_exists('monthly', $input)) {
                        $fake->monthlyLimit((string) $input['organization'], $input['monthly'] === null ? null : (int) $input['monthly']);
                    }

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'switches':
                    foreach ($input as $name => $value) {
                        $fake->switch((string) $name, is_bool($value) || $value === null || (is_string($value) && !is_numeric($value)) ? $value : (int) $value);
                    }

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'mark-sent':
                    $fake->markSent((string) ($input['invoice'] ?? ''), (string) ($input['organization'] ?? FakeEfaktura::ORG));

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'credits':
                    $fake->credits((string) ($input['organization'] ?? FakeEfaktura::ORG), isset($input['credits']) ? (int) $input['credits'] : null);

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'preflight':
                    $fake->preflightRepair((string) ($input['invoice'] ?? ''), array_map('strval', (array) ($input['repair'] ?? [])), (string) ($input['organization'] ?? FakeEfaktura::ORG));

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'peppol-error':
                    $fake->peppolError((string) ($input['invoice'] ?? ''), (string) ($input['message'] ?? 'ERROR'), (string) ($input['organization'] ?? FakeEfaktura::ORG));

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'participants':
                    // {"register": ["9915:2099000002"], "unregister": [...], "unavailable": true}
                    $fake->registerParticipant(...array_map('strval', (array) ($input['register'] ?? [])));
                    $fake->unregisterParticipant(...array_map('strval', (array) ($input['unregister'] ?? [])));

                    if (array_key_exists('unavailable', $input)) {
                        $fake->recipientLookupUnavailable((bool) $input['unavailable']);
                    }

                    return FakeResponse::json(200, ['ok' => true, 'participants' => $fake->state()->participants]);
                case $method === 'GET' && $action === 'records':
                    return FakeResponse::json(200, ['records' => $fake->invoices((string) ($query['organization'] ?? FakeEfaktura::ORG))]);
                case $method === 'GET' && $action === 'deliveries':
                    return FakeResponse::json(200, ['deliveries' => $fake->deliveries()]);
                case $method === 'POST' && $action === 'tick':
                    $fake->tick((string) ($input['organization'] ?? FakeEfaktura::ORG));

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'deliver':
                    $fake->webhooks()->delivered((string) ($input['organization'] ?? FakeEfaktura::ORG), (string) ($input['invoice'] ?? ''));

                    return FakeResponse::json(200, ['ok' => true]);
                case $method === 'POST' && $action === 'report':
                    $fake->webhooks()->reported((string) ($input['organization'] ?? FakeEfaktura::ORG), (string) ($input['invoice'] ?? ''), (string) ($input['status'] ?? 'accepted'));

                    return FakeResponse::json(200, ['ok' => true]);
            }
        } catch (\InvalidArgumentException $e) {
            return FakeResponse::json(400, ['ok' => false, 'error' => $e->getMessage()]);
        } catch (FakeRejection $e) {
            return $e->response;
        }

        return FakeResponse::json(404, ['ok' => false, 'error' => 'unknown control action']);
    }

    /** @param callable(FakeEfaktura): FakeResponse $work */
    private function locked(callable $work): FakeResponse
    {
        $lock = fopen($this->stateFile . '.lock', 'c');

        if ($lock === false || !flock($lock, LOCK_EX)) {
            return FakeResponse::error(500, 'INTERNAL_ERROR', 'FakeEfaktura cannot lock its state file.');
        }

        try {
            $raw = is_file($this->stateFile) ? (string) file_get_contents($this->stateFile) : '';
            $data = $raw !== '' ? json_decode($raw, true) : null;
            $fake = (is_array($data) ? FakeEfaktura::fromArray($data) : FakeEfaktura::seeded())->serveAnyHost();

            $response = $work($fake);
            $encoded = json_encode($fake->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

            // A scoped handler, not @: the test harness and php -S would still surface the warning.
            set_error_handler(static fn (): bool => true);

            try {
                $saved = $encoded !== false && file_put_contents($this->stateFile, $encoded) !== false;
            } finally {
                restore_error_handler();
            }

            if (!$saved) {
                return FakeResponse::error(500, 'INTERNAL_ERROR', 'FakeEfaktura cannot save its state.');
            }

            return $response;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
