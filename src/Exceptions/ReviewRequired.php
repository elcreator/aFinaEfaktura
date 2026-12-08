<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Exceptions;

/**
 * Nothing more can happen automatically: a person decides (spec §20.3). ReviewQueue::settle() records it and ends
 * the delivery, or parks it when `parks` is set and a known event (`wakeOn`) can settle it. `subjectKey` names what
 * it is about (`order:<source>:<id>`); `details` holds ids and field names only, never personal data.
 */
final class ReviewRequired extends EfakturaException
{
    public const BUYER_IDS_MISMATCH = 'BUYER_IDS_MISMATCH';
    public const BUYER_ICO_INVALID = 'BUYER_ICO_INVALID';
    public const TOTAL_MISMATCH = 'TOTAL_MISMATCH';
    public const PEPPOL_ELIGIBILITY_UNKNOWN = 'PEPPOL_ELIGIBILITY_UNKNOWN';
    public const PEPPOL_LOOKUP_UNAVAILABLE = 'PEPPOL_LOOKUP_UNAVAILABLE';

    /**
     * @param array<string, mixed> $details
     * @param list<array{source: string, entity_type: string, entity_id: string}> $wakeOn
     */
    public function __construct(
        string $errorCode,
        string $message,
        public readonly string $subjectKey,
        public readonly array $details = [],
        public readonly bool $parks = false,
        public readonly array $wakeOn = [],
    ) {
        parent::__construct($errorCode, $message);
    }

    public function retryable(): bool
    {
        return false;
    }
}
