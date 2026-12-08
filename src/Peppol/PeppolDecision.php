<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Peppol;

/**
 * Whether a document is expected to go through Peppol (spec §14.1), why, when it was decided and under which rules.
 * Kept in the K44 document metadata as `peppol: {expected: true|false|"unknown", reasons[], decided_at, rules_version}`.
 */
final readonly class PeppolDecision
{
    public const UNKNOWN = 'unknown';

    /**
     * @param bool|null $expected null when the order does not tell
     * @param list<string> $reasons
     */
    public function __construct(
        public ?bool $expected,
        public array $reasons,
        public \DateTimeImmutable $decidedAt,
        public string $rulesVersion = Eligibility::RULES_VERSION,
    ) {
    }

    public function expected(): bool
    {
        return $this->expected === true;
    }

    public function unknown(): bool
    {
        return $this->expected === null;
    }

    /** @return array{expected: bool|string, reasons: list<string>, decided_at: string, rules_version: string} */
    public function toArray(): array
    {
        return [
            'expected' => $this->expected ?? self::UNKNOWN,
            'reasons' => $this->reasons,
            'decided_at' => $this->decidedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
            'rules_version' => $this->rulesVersion,
        ];
    }
}
