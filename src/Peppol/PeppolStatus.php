<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Peppol;

/**
 * The state of a Peppol send (A.15): `not_sent`, `SCHEDULED`, `QUEUED`, `SENDING`, `SENT` (the AS4 receipt),
 * `DEFERRED`, `ERROR` with its message; anything else is `unknown`. DELIVERED is not one: efaktura.sk does not
 * report the buyer's receipt (A.15).
 */
final readonly class PeppolStatus
{
    public const NOT_SENT = 'not_sent';
    public const SENT = 'SENT';
    public const ERROR = 'ERROR';
    public const UNKNOWN = 'unknown';
    public const STATES = [self::NOT_SENT, 'SCHEDULED', 'QUEUED', 'SENDING', self::SENT, 'DEFERRED', self::ERROR];

    /** An ERROR message naming a recipient outside Peppol (A.19). */
    public const NOT_REGISTERED = '~RECEIVER_NOT_REGISTERED|nie\s+je\s+registrovan~iu';

    public function __construct(public string $state, public ?string $message = null, public ?string $at = null)
    {
    }

    /** @param array<array-key, mixed> $data */
    public static function fromApi(array $data): self
    {
        $raw = is_string($data['status'] ?? null) ? trim($data['status']) : '';
        $state = $raw === '' ? self::UNKNOWN : (in_array($raw, self::STATES, true) ? $raw : (in_array(strtoupper($raw), self::STATES, true) ? strtoupper($raw) : (strtolower($raw) === self::NOT_SENT ? self::NOT_SENT : self::UNKNOWN)));
        $message = is_string($data['error_message'] ?? null) ? mb_substr($data['error_message'], 0, 300) : null;

        return new self($state, $message, is_string($data['updated_at'] ?? null) ? $data['updated_at'] : null);
    }

    public function sent(): bool
    {
        return $this->state === self::SENT;
    }

    /** Whether efaktura.sk has the send at all (anything but `not_sent`). */
    public function dispatched(): bool
    {
        return $this->state !== self::NOT_SENT && $this->state !== self::UNKNOWN;
    }

    public function failed(): bool
    {
        return $this->state === self::ERROR;
    }

    public function notRegistered(): bool
    {
        return $this->failed() && $this->message !== null && preg_match(self::NOT_REGISTERED, $this->message) === 1;
    }
}
