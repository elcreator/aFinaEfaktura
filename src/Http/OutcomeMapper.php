<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Http;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFinaEfaktura\Exceptions\AccountBlocked;
use Elcreator\aFinaEfaktura\Exceptions\AuthFailed;
use Elcreator\aFinaEfaktura\Exceptions\Conflict;
use Elcreator\aFinaEfaktura\Exceptions\ConnectionInactive;
use Elcreator\aFinaEfaktura\Exceptions\CreditExhausted;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\InDoubt;
use Elcreator\aFinaEfaktura\Exceptions\LookupDeferred;
use Elcreator\aFinaEfaktura\Exceptions\NotConnected;
use Elcreator\aFinaEfaktura\Exceptions\QuotaExhausted;
use Elcreator\aFinaEfaktura\Exceptions\RateLimited;
use Elcreator\aFinaEfaktura\Exceptions\SendDeferred;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Exceptions\WaitingFor;

/**
 * A package error → the kernel's DeliveryOutcome (spec §20.1, aFina docs/integration.md §4):
 *
 * - RateLimited: a deferred wait until the window resets (no attempt spent);
 * - QuotaExhausted: a deferred wait until the 1st of the next month, 00:05 in Bratislava;
 * - LookupDeferred: a deferred wait of five minutes before the Peppol recipient is looked up again;
 * - SendDeferred: a deferred wait until 00:05 in Bratislava for a Peppol invoice after `send.cutoff_local`;
 * - AuthFailed, AccountBlocked, CreditExhausted, ConnectionInactive, NotConnected: an inactive wait (no attempt
 *   spent; the consumer pauses until the connection or the account is fixed);
 * - Transient: a plain retry. Only when it looks like an outage and the probe (a cheap `GET /v1/agent/organizations`)
 *   fails too is the service treated as unavailable: an inactive wait, what the kernel makes of a
 *   ServiceUnavailableException. One bad answer never pauses the consumer;
 * - InDoubt: a retry; the next attempt goes through the OperationRunner, which recovers first;
 * - Conflict: a retry after a pause (spec §18.2: a parallel request with the same `Idempotency-Key`);
 * - WaitingFor: a park until one of its subjects has news (or the kernel's recheck, or `wakeParked`), with its remedy;
 * - everything else (validation, policy, send date, not found, client and configuration errors, an order refused,
 *   a review without a queue): permanent with a remedy. A review such as SEND_DAY_MISSED is raised on top of this
 *   outcome by the caller (EF05), never here.
 */
final class OutcomeMapper
{
    public const SERVICE_UNAVAILABLE = 'SERVICE_UNAVAILABLE';

    /** Seconds before a conflicting create is tried again. */
    public const CONFLICT_RETRY_SECONDS = 60;

    /** @param (callable(): bool)|null $probe true when efaktura.sk answers, e.g. EfakturaClient::ping() */
    public function map(\Throwable $error, ?callable $probe = null): DeliveryOutcome
    {
        if (!$error instanceof EfakturaException) {
            return DeliveryOutcome::retry(SecretMask::redact($error->getMessage()));
        }

        $reason = $error->deliveryReason();

        return match (true) {
            $error instanceof RateLimited => DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, $reason, max(1, $error->retryAfterSeconds)),
            $error instanceof QuotaExhausted => DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, $reason, max(1, $error->retryAfterSeconds)),
            $error instanceof LookupDeferred => DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, $reason, max(1, $error->retryAfterSeconds)),
            $error instanceof SendDeferred => DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, $reason, max(1, $error->retryAfterSeconds)),
            $error instanceof AuthFailed, $error instanceof AccountBlocked, $error instanceof CreditExhausted,
            $error instanceof ConnectionInactive, $error instanceof NotConnected => DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, $reason),
            $error instanceof Transient => $error->suggestsOutage() && $probe !== null && !self::answers($probe)
                ? DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, self::SERVICE_UNAVAILABLE . ': efaktura.sk does not answer even a cheap read. ' . $reason)
                : DeliveryOutcome::retry($reason),
            $error instanceof InDoubt => DeliveryOutcome::retry($reason),
            $error instanceof Conflict => DeliveryOutcome::retry($reason, self::CONFLICT_RETRY_SECONDS),
            $error instanceof WaitingFor => DeliveryOutcome::park($error->errorCode, $reason, $error->wakeOn, null, $error->remedy(), ...($error->wakeAt === null ? [] : [$error->wakeAt])),
            default => DeliveryOutcome::permanent($reason, $error->remedy() ?? '', strtolower($error->errorCode)),
        };
    }

    private static function answers(callable $probe): bool
    {
        try {
            return (bool) $probe();
        } catch (\Throwable) {
            return false;
        }
    }
}
