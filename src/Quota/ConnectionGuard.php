<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Quota;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\StatusTransitionException;
use Elcreator\aFinaEfaktura\Auth\KernelTokenProvider;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Exceptions\AccountBlocked;
use Elcreator\aFinaEfaktura\Exceptions\AuthFailed;
use Elcreator\aFinaEfaktura\Exceptions\ConnectionInactive;
use Elcreator\aFinaEfaktura\Exceptions\CreditExhausted;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\PolicyRefused;
use Elcreator\aFinaEfaktura\Exceptions\QuotaExhausted;
use Elcreator\aFinaEfaktura\Exceptions\RateLimited;
use Elcreator\aFinaEfaktura\Http\RequestGuard;
use Elcreator\aFinaEfaktura\Review\ReviewQueue;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The connection around each request of its client (spec §5.5 step 4, §19, §20.1).
 *
 * Before a request:
 * - a paused or disabled connection sends nothing at all (ConnectionInactive);
 * - only a client built for the check (`$checking`) passes its GET health reads (organisations, one organisation,
 *   webhooks) in any other status, past the quota and the throttle, so the check works while the connection waits;
 * - every other request, the same paths from any other client included, needs an active or degraded connection. A
 *   used-up monthly quota under `quota.on_exhausted=defer` throttles the connection until the next month, opens the
 *   review QUOTA_EXHAUSTED once and answers QuotaExhausted; under `continue` it is logged once a day. A throttled
 *   connection answers RateLimited until its window ends.
 *
 * After an answer: one call counted (a failure to count is logged, never thrown, so an accepted write is never
 * reported as failed). After an error:
 * - 429 with a wait longer than 15 minutes throttles; 429 `API_LIMIT_EXCEEDED` counts the month as used up
 *   whatever the local count says, throttles to the next month and opens the review QUOTA_EXHAUSTED;
 * - outside the check: 401 moves the connection to needs_reauth (OAuth: through the kernel, after the client's one
 *   renewal; `connection_revoked` at once); `ORG_READ_ONLY`, a blocked account, `INSUFFICIENT_CREDIT` and an
 *   inactive Peppol account move it to degraded and are recorded as flags, since a degraded connection keeps the
 *   reason it got first. Status moves only from active or degraded: a paused or disabled status stands.
 */
final class ConnectionGuard implements RequestGuard
{
    /** GET reads of the connection check (paths below the base URL). */
    public const HEALTH_PATHS = '~^/v1/agent/(?:organizations(?:/[A-Za-z0-9_-]{1,64})?|webhooks)$~';

    public const SILENT = ['paused', 'disabled'];

    public const USABLE = ['active', 'degraded'];

    /** A 429 asking to wait longer than this throttles the whole connection. */
    public const THROTTLE_AFTER_SECONDS = 900;

    /** Status reasons: short codes without words the kernel's SecretMask masks. */
    public const REASON_UNAUTHORIZED = 'unauthorized';
    public const REASON_REVOKED = 'connection_revoked';
    public const REASON_INVALID = 'invalid_token';
    public const REASON_ACCOUNT_BLOCKED = 'account_blocked';

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly QuotaBudget $quota,
        private readonly Connection $connection,
        private readonly ?KernelTokenProvider $tokens = null,
        ?LoggerInterface $logger = null,
        private readonly bool $checking = false,
        private readonly ?ReviewQueue $reviews = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function before(string $method, string $path): void
    {
        $current = $this->connections->get($this->connection->id());

        if (in_array($current->status(), self::SILENT, true)) {
            throw new ConnectionInactive($current->status());
        }

        if ($this->checking && self::health($method, $path)) {
            return;
        }

        if (!in_array($current->status(), self::USABLE, true)) {
            throw new ConnectionInactive($current->status());
        }

        $now = $this->quota->clock()->now();
        $resume = $this->quota->resumeAt($current);

        if ($this->quota->exhausted($current)) {
            if ($this->quota->onExhausted($current) === 'defer') {
                if ($current->throttledUntil()?->getTimestamp() !== $resume->getTimestamp()) {
                    // The first call held back this month: later ones neither count up nor reopen a resolved item.
                    $this->connections->throttle($current->id(), $resume);
                    $this->reviews?->raise($current->id(), $current->environment(), ReviewQueue::QUOTA_EXHAUSTED, 'month:' . $this->quota->month($current),
                        ['resume_at' => $resume->format('Y-m-d\TH:i:s\Z')]);
                }

                throw new QuotaExhausted(max(1, $resume->getTimestamp() - $now->getTimestamp()),
                    'The monthly efaktura.sk calls of the connection are used up; requests wait until ' . $resume->format('Y-m-d H:i') . ' UTC.');
            }

            if ($this->quota->flags()->claim($current->id(), ConnectionFlags::QUOTA_WARNED, 86400)) {
                $usage = $this->quota->usage($current);
                $this->logger->warning('afinaefaktura.quota_exhausted', ['connection_id' => $current->id(), 'month' => $usage['month'], 'calls' => $usage['calls'], 'limit' => $usage['limit']]);
            }
        }

        if ($current->isThrottled($now) && $current->throttledUntil()->getTimestamp() === $resume->getTimestamp()
            && (!$this->quota->exhausted($current) || $this->quota->onExhausted($current) === 'continue')) {
            // The quota's own throttle, and the quota no longer holds requests back (a higher limit, or continue).
            $current = $this->connections->throttle($current->id(), null);
        }

        if ($current->isThrottled($now)) {
            $until = $current->throttledUntil();

            throw new RateLimited(max(1, $until->getTimestamp() - $now->getTimestamp()), 'The efaktura.sk connection waits until ' . $until->format('Y-m-d H:i:s') . ' UTC; nothing is sent before.', null);
        }
    }

    public function answered(string $path, int $status): void
    {
        if (str_starts_with($path, '/__fake')) {
            return;
        }

        try {
            $this->quota->countCall($this->connection);
        } catch (\Throwable $e) {
            // Best effort: the answer (maybe an accepted write) must reach the caller, or a retry duplicates it.
            $this->logger->error('afinaefaktura.quota_count_failed', ['connection_id' => $this->connection->id(), 'path' => $path, 'status' => $status, 'error' => (new \ReflectionClass($e))->getShortName()]);
        }
    }

    public function failed(string $path, EfakturaException $error): void
    {
        $now = $this->quota->clock()->now();

        if ($error instanceof RateLimited && $error->retryAfterSeconds > self::THROTTLE_AFTER_SECONDS) {
            $this->connections->throttle($this->connection->id(), $now->modify('+' . $error->retryAfterSeconds . ' seconds'));
        }

        if ($error instanceof QuotaExhausted) {
            $this->quota->markRefused($this->connection);
            $until = $this->quota->resumeAt($this->connection);
            $this->connections->throttle($this->connection->id(), $until);
            $this->reviews?->raise($this->connection->id(), $this->connection->environment(), ReviewQueue::QUOTA_EXHAUSTED, 'month:' . $this->quota->month($this->connection),
                ['resume_at' => $until->format('Y-m-d\TH:i:s\Z')]);
        }

        if ($this->checking) {
            // The check's own outcome sets the status.
            return;
        }

        $flags = $this->quota->flags();

        match (true) {
            $error instanceof AuthFailed => $this->refused($error),
            $error instanceof AccountBlocked && $error->errorCode === AccountBlocked::ORG_READ_ONLY => $this->degrade(ConnectionFlags::ORG_READ_ONLY, $flags),
            $error instanceof AccountBlocked => $this->transition('degraded', self::REASON_ACCOUNT_BLOCKED),
            $error instanceof CreditExhausted => $this->degrade(ConnectionFlags::INSUFFICIENT_CREDIT, $flags),
            $error instanceof PolicyRefused && $error->errorCode === 'PEPPOL_INACTIVE' => $this->degrade(ConnectionFlags::PEPPOL_INACTIVE, $flags),
            default => null,
        };
    }

    public static function health(string $method, string $path): bool
    {
        return strtoupper($method) === 'GET' && preg_match(self::HEALTH_PATHS, $path) === 1;
    }

    private function refused(AuthFailed $error): void
    {
        if (EfakturaConnections::authMode($this->connection) === EfakturaConnections::OAUTH) {
            $this->tokens?->reportRevoked($error->revoked ? self::REASON_REVOKED : self::REASON_INVALID);

            return;
        }

        $this->transition('needs_reauth', self::REASON_UNAUTHORIZED);
    }

    private function degrade(string $flag, ConnectionFlags $flags): void
    {
        $flags->set($this->connection->id(), $flag);
        $this->transition('degraded', $flag);
    }

    private function transition(string $to, string $reason): void
    {
        try {
            $this->connections->transitionStatus($this->connection->id(), $to, $reason, ['active', 'degraded']);
        } catch (StatusTransitionException) {
            // Paused, disabled, pending or failing: that status stands.
        }
    }
}
