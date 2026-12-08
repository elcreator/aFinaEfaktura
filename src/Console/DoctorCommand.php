<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Console;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\OAuth\OAuthCredentials;
use Elcreator\aFinaEfaktura\Account\OrganizationSnapshots;
use Elcreator\aFinaEfaktura\Connections\ConnectionHealth;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Quota\ConnectionFlags;
use Elcreator\aFinaEfaktura\Support\Lang;
use Illuminate\Console\Command;

/**
 * Diagnoses efaktura.sk connections (EF02 part; EF10 adds the rest): the sign-in mode, the steps of the check with
 * their codes (run now, read-only at efaktura.sk; the stored status is left to the kernel's check), the environment,
 * the plan, when the access token expires (never the token), the month's calls against the limit with the orders
 * they still hold, Peppol sends against the plan, a refused Peppol credit and the organisation's Peppol state.
 */
class DoctorCommand extends Command
{
    protected $signature = 'efaktura:doctor {connection? : Connection id or organisation id; every efaktura.sk connection when left out}';

    protected $description = 'Check efaktura.sk connections and show their quota, plan and Peppol state.';

    public function handle(EfakturaConnections $connections, EfakturaClients $clients): int
    {
        $name = $this->argument('connection');

        if (is_string($name) && $name !== '') {
            $one = $connections->resolve($name);

            if (is_string($one)) {
                $this->error($one);

                return self::FAILURE;
            }

            $list = [$one];
        } else {
            $list = $connections->all();
        }

        if ($list === []) {
            $this->line('[efaktura:doctor] no efaktura.sk connection; create one in aFina > Connections.');

            return self::FAILURE;
        }

        $healthy = true;

        foreach ($list as $connection) {
            $healthy = $this->diagnose($connection, $clients, $connections) && $healthy;
        }

        return $healthy ? self::SUCCESS : self::FAILURE;
    }

    private function diagnose(Connection $connection, EfakturaClients $clients, EfakturaConnections $connections): bool
    {
        $mode = EfakturaConnections::authMode($connection);
        $this->line(sprintf('[efaktura:doctor] %s (%s, %s), stored status %s', $connection->id(), $connection->environment(), $mode, $connection->status()));

        try {
            $check = (new ConnectionHealth($clients, $connections))->run($connection);
        } catch (\Throwable $e) {
            $this->error('  check failed: ' . (new \ReflectionClass($e))->getShortName());

            return false;
        }

        $current = $connections->get($connection->id()) ?? $connection;
        $usage = $clients->quota()->usage($current);
        $snapshot = OrganizationSnapshots::stored($current);
        $rows = [['check', $check->status . ($check->message !== '' ? ': ' . $check->message : '')]];

        foreach ($check->checks as $key => $value) {
            $rows[] = ['  ' . $key, is_bool($value) ? ($value ? 'yes' : 'no') : (string) ($value ?? '-')];
        }

        foreach (array_filter(explode(',', (string) ($check->checks['codes'] ?? ''))) as $code) {
            $rows[] = ['  ' . $code, Lang::get('degraded_' . $code)];
        }

        $error = strtolower((string) ($check->checks['error'] ?? ''));

        if ($error !== '' && Lang::has('remedy_' . $error)) {
            $rows[] = ['remedy', Lang::get('remedy_' . $error)];
        } elseif ($clients->quota()->exhausted($connection)) {
            $rows[] = ['remedy', Lang::get('remedy_quota_exhausted')];
        }

        $rows[] = ['organization', (string) (EfakturaConnections::organizationId($current) ?? '-')];
        $rows[] = ['peppol', OrganizationSnapshots::peppolState($snapshot)];
        $rows[] = ['plan', $usage['plan'] . ($usage['plan_assumed'] ? ' (assumed)' : '')];
        $rows[] = ['calls ' . $usage['month'], $usage['calls'] . ' / ' . ($usage['limit'] ?? 'no monthly limit')];
        $rows[] = ['orders left (estimate)', (string) ($usage['orders_left'] ?? '-')];
        $rows[] = ['Peppol sends', $usage['sends'] . ' / ' . ($usage['sends_included'] ?? 'not limited this month')];
        $rows[] = ['credit refused', ($at = $clients->quota()->flags()->at($current->id(), ConnectionFlags::INSUFFICIENT_CREDIT)) !== null ? $at->format('Y-m-d H:i') . ' UTC' : 'no'];
        $rows[] = ['throttled until', $current->isThrottled($clients->quota()->clock()->now()) ? $current->throttledUntil()->format('Y-m-d H:i:s') . ' UTC' : 'no'];

        if ($mode === EfakturaConnections::OAUTH) {
            $rows[] = ['access token', $this->expiry($current, $clients)];
        }

        $this->table(['', ''], $rows);

        return in_array($check->status, ['active', 'degraded'], true);
    }

    /** When the stored access token expires, never the token. */
    private function expiry(Connection $connection, EfakturaClients $clients): string
    {
        $credentials = $connection->hasCredentials() ? $clients->connections()->credentials($connection->id()) : [];
        $expires = (string) ($credentials[OAuthCredentials::EXPIRES_AT] ?? '');

        if (($credentials[OAuthCredentials::REFRESH_TOKEN] ?? '') === '' && ($credentials[OAuthCredentials::ACCESS_TOKEN] ?? '') === '') {
            return 'not connected';
        }

        if ($expires === '' || !ctype_digit($expires)) {
            return 'renewed on next use';
        }

        $left = (int) $expires - $clients->quota()->clock()->now()->getTimestamp();

        return $left > 0 ? 'expires in ' . (int) ceil($left / 60) . ' min (renewed automatically)' : 'expired (renewed on next use)';
    }
}
