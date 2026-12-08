<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Account;

/**
 * efaktura.sk plans and their limits (spec §19, A.24, A.28, A.29; prices and limits read on efaktura.sk/cennik on
 * 2026-12-08, recheck before a release). The `plan` setting names one; `auto` takes the plan from the organisation
 * snapshot when efaktura.sk reports one (field not published: U), else Pro on live and the sandbox on test.
 */
final class Plans
{
    public const AUTO = 'auto';
    public const PRO = 'pro';
    public const ULTRA = 'ultra';
    public const MAX = 'max';
    public const PARTNER = 'partner';
    public const TEST = 'test';

    public const OPTIONS = [self::AUTO, self::PRO, self::ULTRA, self::MAX, self::PARTNER, self::TEST];

    /** API calls a month per organisation (A.24); null: no monthly quota (partner fair use, sandbox per day). */
    public const MONTHLY_CALLS = [self::PRO => 1000, self::ULTRA => 4000, self::MAX => 12000, self::PARTNER => null, self::TEST => null];

    /** Requests a minute per key (A.24); the client reads the live window from the headers, this is for the doctor. */
    public const PER_MINUTE = [self::PRO => 40, self::ULTRA => 80, self::MAX => 200, self::PARTNER => 100, self::TEST => 100];

    /** Peppol sends a month included in the plan from 2027 (A.28); more cost credits. */
    public const SENDS_FROM_2027 = [self::PRO => 80, self::ULTRA => 200, self::MAX => 500, self::PARTNER => null, self::TEST => null];

    /** Until the end of this day (Bratislava) sending is free on every plan (A.29). */
    public const FREE_SENDS_UNTIL = '2026-12-31';

    /**
     * The plan in effect: the setting, or for `auto` the snapshot's plan when it is a known one, else the
     * environment's default. `$assumed` says whether the plan was assumed rather than known.
     *
     * @param array<string, mixed>|null $snapshot the stored organisation snapshot
     */
    public static function resolve(mixed $setting, ?array $snapshot, string $environment, ?bool &$assumed = null): string
    {
        $assumed = false;

        if (is_string($setting) && $setting !== self::AUTO && in_array($setting, self::OPTIONS, true)) {
            return $setting;
        }

        $reported = is_string($snapshot['plan'] ?? null) ? strtolower(trim($snapshot['plan'])) : null;

        if ($reported !== null && array_key_exists($reported, self::MONTHLY_CALLS)) {
            return $reported;
        }

        if ($environment === 'test') {
            return self::TEST;
        }

        $assumed = true;

        return self::PRO;
    }

    public static function monthlyCalls(string $plan): ?int
    {
        return self::MONTHLY_CALLS[$plan] ?? null;
    }

    /** Peppol sends included in the plan for a local month (YYYY-MM); null: no limit then. */
    public static function sendsIncluded(string $plan, string $month): ?int
    {
        if ($month <= substr(self::FREE_SENDS_UNTIL, 0, 7)) {
            return null;
        }

        return self::SENDS_FROM_2027[$plan] ?? null;
    }
}
