<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Peppol;

use Elcreator\aFina\Documents\RecipientCheck;

/**
 * What efaktura.sk's Peppol directory said about a participant (A.18): `found`, `not_registered` or `unknown` (the
 * lookup was unavailable or failed). The provider that holds the participant's reception (`held_by`) and the SML and
 * directory states are kept for the record; they never change the outcome.
 */
final readonly class RecipientResult
{
    public const FOUND = 'found';
    public const NOT_REGISTERED = 'not_registered';
    public const UNKNOWN = 'unknown';

    /** The source K44 records for the check. */
    public const SOURCE = 'efaktura';

    public function __construct(
        public string $outcome,
        public ParticipantId $participant,
        public \DateTimeImmutable $checkedAt,
        public ?string $heldBy = null,
        public ?string $smlState = null,
        public ?string $pdState = null,
        public bool $cached = false,
        public ?string $reason = null,
    ) {
        if (!in_array($outcome, [self::FOUND, self::NOT_REGISTERED, self::UNKNOWN], true)) {
            throw new \InvalidArgumentException('A recipient outcome is found, not_registered or unknown.');
        }
    }

    public function found(): bool
    {
        return $this->outcome === self::FOUND;
    }

    public function notRegistered(): bool
    {
        return $this->outcome === self::NOT_REGISTERED;
    }

    public function unknown(): bool
    {
        return $this->outcome === self::UNKNOWN;
    }

    /** The discovery check of the K44 document. */
    public function toRecipientCheck(): RecipientCheck
    {
        return RecipientCheck::discovery($this->outcome, self::SOURCE, $this->checkedAt, (string) $this->participant);
    }

    /** @return array<string, mixed> for metadata and receipts: the participant id, never other buyer data */
    public function toArray(): array
    {
        return array_filter([
            'outcome' => $this->outcome,
            'participant' => (string) $this->participant,
            'checked_at' => $this->checkedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
            'held_by' => $this->heldBy,
            'sml_state' => $this->smlState,
            'pd_state' => $this->pdState,
            'cached' => $this->cached,
        ], static fn ($v) => $v !== null);
    }
}
