<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Peppol;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Exceptions\LookupDeferred;
use Elcreator\aFinaEfaktura\Exceptions\ReviewRequired;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;
use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * Is the buyer registered on Peppol, before anything is issued (spec §11.2): `GET /v1/agent/peppol/recipient
 * ?peppolId=<scheme>:<DIČ>` (A.18). `found=false` is `not_registered`; `lookup_unavailable` or a failure of
 * efaktura.sk (5xx, network) is `unknown`. Every other error (credentials, limits, quota, a refused request) is
 * thrown as it is, so the delivery waits or stops for its real cause.
 *
 * Answers that decide something (`found`, `not_registered`) are kept up to 24 hours in the site cache, per
 * connection, so a delivery that runs again costs no call. The cache holds the outcome and its time only, under a
 * hash of the participant: no DIČ. `unknown` is never kept. The operator's "check again" passes `fresh`.
 */
final class RecipientLookup
{
    public const PATH = '/v1/agent/peppol/recipient';

    public const TTL_SECONDS = 86400;

    private const PREFIX = 'afinaefaktura:recipient:';

    private readonly Clock $clock;

    public function __construct(
        private readonly EfakturaClients $clients,
        private readonly Settings $settings,
        private readonly ?Cache $cache = null,
        ?Clock $clock = null,
    ) {
        $this->clock = $clock ?? $clients->quota()->clock();
    }

    public function lookup(Connection $connection, ParticipantId $participant, bool $fresh = false): RecipientResult
    {
        $key = $this->key($connection, $participant);

        if (!$fresh && ($cached = $this->cached($key, $participant)) !== null) {
            return $cached;
        }

        try {
            $data = $this->clients->forConnection($connection)->get(self::PATH, ['peppolId' => (string) $participant])->data;
        } catch (Transient $e) {
            return new RecipientResult(RecipientResult::UNKNOWN, $participant, $this->clock->now(), reason: $e->errorCode);
        }

        $result = $this->parse($data, $participant);

        if (!$result->unknown()) {
            $this->cache?->put($key, array_filter([
                'outcome' => $result->outcome,
                'at' => $result->checkedAt->getTimestamp(),
                'held_by' => $result->heldBy,
                'sml_state' => $result->smlState,
                'pd_state' => $result->pdState,
            ], static fn ($v) => $v !== null), self::TTL_SECONDS);
        }

        return $result;
    }

    /**
     * lookup(), and what an unknown answer means for the delivery: wait five minutes and ask again, within
     * `peppol.lookup_retry_minutes` of the first failure, then a person decides. `found` and `not_registered` are
     * returned; the hold of a buyer not on Peppol is the delivery's (EF05).
     *
     * @param \DateTimeImmutable|null $firstTriedAt the first failed lookup of this delivery, when the caller keeps it
     * @throws LookupDeferred within the window
     * @throws ReviewRequired PEPPOL_LOOKUP_UNAVAILABLE after it
     */
    public function decide(Connection $connection, ParticipantId $participant, string $subjectKey, ?\DateTimeImmutable $firstTriedAt = null, bool $fresh = false): RecipientResult
    {
        $result = $this->lookup($connection, $participant, $fresh);
        $mark = $this->key($connection, $participant) . ':unavailable';
        $window = max(0, (int) $this->settings->get($connection, 'peppol.lookup_retry_minutes', 60)) * 60;

        if (!$result->unknown()) {
            $this->cache?->forget($mark);

            return $result;
        }

        $now = $this->clock->now();
        $stored = $this->cache?->get($mark);
        $since = $firstTriedAt?->getTimestamp() ?? (is_int($stored) ? $stored : null);

        if ($since === null) {
            $since = $now->getTimestamp();
            // Outlives the window a little, so the review is reached; cleared by a decided answer or the review.
            $this->cache?->put($mark, $since, $window + 3600);
        }

        if ($now->getTimestamp() - $since < $window) {
            throw new LookupDeferred('efaktura.sk could not look up the Peppol recipient (' . ($result->reason ?? 'lookup_unavailable') . '); asking again in five minutes.');
        }

        $this->cache?->forget($mark);

        throw new ReviewRequired(ReviewRequired::PEPPOL_LOOKUP_UNAVAILABLE, 'efaktura.sk could not look up the Peppol recipient for ' . intdiv($window, 60) . ' minutes; nothing is issued until a person decides.',
            $subjectKey, ['scheme' => $participant->scheme, 'reason' => $result->reason ?? 'lookup_unavailable']);
    }

    /** Forgets the kept answer for a participant (the next lookup asks efaktura.sk). */
    public function forget(Connection $connection, ParticipantId $participant): void
    {
        $this->cache?->forget($this->key($connection, $participant));
    }

    /** @param array<array-key, mixed> $data */
    private function parse(array $data, ParticipantId $participant): RecipientResult
    {
        $now = $this->clock->now();
        $held = $data['held_by'] ?? null;
        $heldBy = is_array($held) ? (is_string($held['provider'] ?? null) && $held['provider'] !== '' ? mb_substr($held['provider'], 0, 64) : 'other') : null;
        $sml = is_string($data['sml_state'] ?? null) ? mb_substr($data['sml_state'], 0, 64) : null;
        $pd = is_string($data['pd_state'] ?? null) ? mb_substr($data['pd_state'], 0, 64) : null;

        $outcome = match (true) {
            ($data['lookup_unavailable'] ?? false) === true => RecipientResult::UNKNOWN,
            ($data['found'] ?? null) === true => RecipientResult::FOUND,
            ($data['found'] ?? null) === false => RecipientResult::NOT_REGISTERED,
            default => RecipientResult::UNKNOWN,
        };

        return new RecipientResult($outcome, $participant, $now, $heldBy, $sml, $pd, false, $outcome === RecipientResult::UNKNOWN ? 'lookup_unavailable' : null);
    }

    private function cached(string $key, ParticipantId $participant): ?RecipientResult
    {
        $row = $this->cache?->get($key);

        if (!is_array($row) || !is_int($row['at'] ?? null) || !in_array($row['outcome'] ?? null, [RecipientResult::FOUND, RecipientResult::NOT_REGISTERED], true)) {
            return null;
        }

        // The package's clock decides the age, whatever clock the cache store runs on.
        if ($this->clock->now()->getTimestamp() - $row['at'] >= self::TTL_SECONDS) {
            return null;
        }

        return new RecipientResult($row['outcome'], $participant, (new \DateTimeImmutable('@' . $row['at']))->setTimezone(new \DateTimeZone('UTC')),
            $row['held_by'] ?? null, $row['sml_state'] ?? null, $row['pd_state'] ?? null, true);
    }

    private function key(Connection $connection, ParticipantId $participant): string
    {
        return self::PREFIX . $connection->id() . ':' . hash('sha256', (string) $participant);
    }
}
