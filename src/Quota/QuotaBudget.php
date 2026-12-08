<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Quota;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFinaEfaktura\Account\OrganizationSnapshots;
use Elcreator\aFinaEfaktura\Account\Plans;
use Elcreator\aFinaEfaktura\Support\Clock;
use Elcreator\aFinaEfaktura\Support\Settings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The monthly budget of each connection (spec §19.2–19.4) in `efaktura_quota`: one row per connection and month
 * of efaktura.sk's calendar (`timezone`, Europe/Bratislava). Every write is one statement (the row is created
 * with insert-or-ignore on its unique key, then `calls = calls + 1`), so processes never lose a count.
 *
 * - `calls`: every answer of the Agent API (the OAuth endpoints are the kernel's and are not counted).
 * - `sends`: every successful Peppol send (EF05 calls countSend()).
 *
 * The limit is `quota.monthly`: a number, or `auto` for the plan's (Pro 1 000, Ultra 4 000, Max 12 000; partner
 * and sandbox have none). Since 2026-12-01 efaktura.sk splits the quota between the active companies of an
 * account (A.24); the package cannot see that, so such accounts set `quota.monthly` by hand.
 */
final class QuotaBudget
{
    public const TABLE = 'efaktura_quota';

    /** At or above this share the check is `degraded: quota_low`. */
    public const LOW_SHARE = 0.75;

    /** Calls one order costs (spec §19.4), upper bounds: B2B through Peppol 8–11, B2C (scope all) about 3. */
    public const CALLS_PER_PEPPOL_ORDER = 11;
    public const CALLS_PER_PLAIN_ORDER = 3;

    /** Share of the calls left that status polling (EF06) may spend. */
    public const POLL_SHARE = 0.2;

    /** With `defer`, requests resume at this local time on the first day of the next month. */
    public const RESUME_TIME = '00:05';

    public function __construct(
        private readonly Settings $settings,
        private readonly ConnectionFlags $flags,
        private readonly ?string $db = null,
    ) {
    }

    public function clock(): Clock
    {
        return $this->flags->clock();
    }

    public function flags(): ConnectionFlags
    {
        return $this->flags;
    }

    /** YYYY-MM of the connection's efaktura.sk calendar. */
    public function month(Connection $connection): string
    {
        return $this->clock()->now()->setTimezone($this->settings->timeZone($connection))->format('Y-m');
    }

    /** Counts one answered API call. */
    public function countCall(Connection $connection): void
    {
        $this->table()->where($this->key($connection, $this->open($connection)))->update(['calls' => DB::raw('calls + 1')]);
    }

    /** Counts one successful Peppol send; a send proves the credit is back. */
    public function countSend(Connection $connection): void
    {
        $this->table()->where($this->key($connection, $this->open($connection)))->update(['sends' => DB::raw('sends + 1')]);
        $this->flags->clear($connection->id(), ConnectionFlags::INSUFFICIENT_CREDIT);
    }

    public function calls(Connection $connection): int
    {
        return (int) $this->table()->where($this->key($connection, $this->month($connection)))->value('calls');
    }

    public function sends(Connection $connection): int
    {
        return (int) $this->table()->where($this->key($connection, $this->month($connection)))->value('sends');
    }

    /** The plan in effect (Plans::resolve); `$assumed` when it is Pro only because nothing says otherwise. */
    public function plan(Connection $connection, ?bool &$assumed = null): string
    {
        return Plans::resolve($connection->config()['plan'] ?? Plans::AUTO, OrganizationSnapshots::stored($connection), $connection->environment(), $assumed);
    }

    /** Calls a month, or null for no monthly quota. */
    public function limit(Connection $connection): ?int
    {
        $setting = $this->settings->get($connection, 'quota.monthly', 'auto');

        if (is_int($setting) || (is_string($setting) && ctype_digit($setting))) {
            return max(1, (int) $setting);
        }

        return Plans::monthlyCalls($this->plan($connection));
    }

    /**
     * @return array{month: string, plan: string, plan_assumed: bool, calls: int, limit: ?int, share: ?float, orders_left: ?int,
     *     sends: int, sends_included: ?int}
     */
    public function usage(Connection $connection): array
    {
        $calls = $this->calls($connection);
        $limit = $this->limit($connection);
        $month = $this->month($connection);
        $plan = $this->plan($connection, $assumed);

        return [
            'month' => $month,
            'plan' => $plan,
            'plan_assumed' => (bool) $assumed,
            'calls' => $calls,
            'limit' => $limit,
            'share' => $limit === null ? null : round($calls / $limit, 4),
            'orders_left' => $this->estimateOrdersLeft($connection),
            'sends' => $this->sends($connection),
            'sends_included' => Plans::sendsIncluded($plan, $month),
        ];
    }

    /** The local count reached the limit, or efaktura.sk refused a call for the used-up month this month. */
    public function exhausted(Connection $connection): bool
    {
        $limit = $this->limit($connection);

        return ($limit !== null && $this->calls($connection) >= $limit) || $this->refusedThisMonth($connection);
    }

    /** Records efaktura.sk's 429 API_LIMIT_EXCEEDED: the month is used up until it ends (an account's companies share it). */
    public function markRefused(Connection $connection): void
    {
        $this->flags->set($connection->id(), ConnectionFlags::QUOTA_REFUSED);
    }

    public function refusedThisMonth(Connection $connection): bool
    {
        $at = $this->flags->at($connection->id(), ConnectionFlags::QUOTA_REFUSED);

        return $at !== null && $at->setTimezone($this->settings->timeZone($connection))->format('Y-m') === $this->month($connection);
    }

    /** `defer` (the default: wait for the next month) or `continue` (the owner agreed to pay for more, A.24). */
    public function onExhausted(Connection $connection): string
    {
        return $this->settings->get($connection, 'quota.on_exhausted') === 'continue' ? 'continue' : 'defer';
    }

    /** UTC time requests resume under `defer`: the first day of the next month, 00:05 local. */
    public function resumeAt(Connection $connection): \DateTimeImmutable
    {
        $local = $this->clock()->now()->setTimezone($this->settings->timeZone($connection));

        return $local->modify('first day of next month')->modify(self::RESUME_TIME)->setTimezone(new \DateTimeZone('UTC'));
    }

    /** Whether more Peppol sends than the plan includes went out this month (from 2027: credits are spent). */
    public function sendsOverPlan(Connection $connection): bool
    {
        $included = Plans::sendsIncluded($this->plan($connection), $this->month($connection));

        return $included !== null && $this->sends($connection) > $included;
    }

    /**
     * About how many more orders the month's calls hold (null: no monthly quota). Peppol orders by default; plain
     * ones only matter with `invoice.scope=all`.
     */
    public function estimateOrdersLeft(Connection $connection, bool $peppol = true): ?int
    {
        $limit = $this->limit($connection);

        return $limit === null ? null : intdiv(max(0, $limit - $this->calls($connection)), $peppol ? self::CALLS_PER_PEPPOL_ORDER : self::CALLS_PER_PLAIN_ORDER);
    }

    /** Calls status polling may still spend this month (null: no monthly quota). */
    public function pollAllowance(Connection $connection): ?int
    {
        $limit = $this->limit($connection);

        return $limit === null ? null : (int) floor(max(0, $limit - $this->calls($connection)) * self::POLL_SHARE);
    }

    /** Creates the month's row if missing; answers the month. */
    private function open(Connection $connection): string
    {
        $month = $this->month($connection);
        $this->table()->insertOrIgnore($this->key($connection, $month) + ['calls' => 0, 'sends' => 0]);

        return $month;
    }

    /** @return array{connection_id: string, month: string} */
    private function key(Connection $connection, string $month): array
    {
        return ['connection_id' => $connection->id(), 'month' => $month];
    }

    private function table(): \Illuminate\Database\Query\Builder
    {
        return $this->connection()->table(self::TABLE);
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
