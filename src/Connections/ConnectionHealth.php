<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Connections;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionCheck;
use Elcreator\aFinaEfaktura\Account\OrganizationSnapshots;
use Elcreator\aFinaEfaktura\Account\OrganizationTaken;
use Elcreator\aFinaEfaktura\Auth\KernelTokenProvider;
use Elcreator\aFinaEfaktura\Auth\OAuthProfiles;
use Elcreator\aFinaEfaktura\Delivery\Consumers;
use Elcreator\aFinaEfaktura\Exceptions\AuthFailed;
use Elcreator\aFinaEfaktura\Exceptions\ConfigurationError;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\NotConnected;
use Elcreator\aFinaEfaktura\Exceptions\QuotaExhausted;
use Elcreator\aFinaEfaktura\Exceptions\RateLimited;
use Elcreator\aFinaEfaktura\Exceptions\Transient;
use Elcreator\aFinaEfaktura\Http\ClientConfig;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Quota\ConnectionFlags;
use Elcreator\aFinaEfaktura\Quota\QuotaBudget;
use Elcreator\aFinaEfaktura\Support\Lang;
use Illuminate\Container\Container;

/**
 * The check of an efaktura.sk connection (spec §5.5), read-only at efaktura.sk, in this order:
 *
 * 1. credentials: an API key, or the authorization the owner gave with Connect (`pending_auth` until then);
 * 2. API key only: its prefix fits the environment (`error: KEY_ENVIRONMENT_MISMATCH`, nothing sent);
 * 3. `GET organizations`: the key or token is accepted (401: `needs_reauth`) and the connection's organisation is
 *    listed. An OAuth connection without one takes the `org_id` claim of its token (a field bound after connect),
 *    only when efaktura.sk lists that organisation, and binds it once step 4 finds no other DIČ; one bound already
 *    that the authorization no longer covers is `error: ORG_CHANGED`. An organisation is connected once per
 *    environment;
 * 4. the organisation snapshot (`organizations/{id}`): its DIČ against `seller_dic` (`error: seller_mismatch`;
 *    `degraded: seller_unverified` without one) and its Peppol state;
 * 5. webhooks: none registered is `degraded: no_webhooks` (statuses by polling only); an unknown list is no fault;
 * 6. the month's calls and sends, and the refusals recorded at run time within a day;
 * 7. the Peppol participant as its latest webhook told (EF06): activation failed, reception held elsewhere (send
 *    only), deactivated; kept until a later participant event;
 * 8. the site's minimisation policy: one that hides `/refund_id` is `degraded: refund_id_hidden` and stops nothing.
 *
 * No dry-run invoice is sent to probe scopes: it would spend the per-minute and monthly calls. A missing scope shows
 * up as SCOPE_MISSING on the first refusal. A token is never renewed here just to prove it: the organisation read
 * does that, and a renewal would spend a rotation.
 */
final class ConnectionHealth
{
    public const SELLER_UNVERIFIED = 'seller_unverified';
    public const PEPPOL_INACTIVE = 'peppol_inactive';
    public const PEPPOL_PENDING = 'peppol_pending';
    public const PEPPOL_SEND_ONLY = 'peppol_send_only';
    public const NO_WEBHOOKS = 'no_webhooks';
    public const QUOTA_LOW = 'quota_low';
    public const QUOTA_EXHAUSTED = 'quota_exhausted';
    public const SENDS_OVER_PLAN = 'sends_over_plan';
    public const INSUFFICIENT_CREDIT = 'insufficient_credit';
    public const ORG_READ_ONLY = 'org_read_only';
    public const PARTICIPANT_FAILED = 'participant_failed';
    public const REFUND_ID_HIDDEN = 'refund_id_hidden';

    public const KEY_ENVIRONMENT_MISMATCH = 'KEY_ENVIRONMENT_MISMATCH';
    public const SELLER_MISMATCH = 'seller_mismatch';
    public const ORGANIZATION_MISSING = 'organization_missing';
    public const ORG_CHANGED = 'ORG_CHANGED';
    public const ORGANIZATION_TAKEN = 'organization_taken';

    public function __construct(private readonly EfakturaClients $clients, private readonly EfakturaConnections $connections)
    {
    }

    public function run(Connection $connection): ConnectionCheck
    {
        if (in_array($connection->status(), ['paused', 'disabled'], true)) {
            // The kernel keeps a paused or disabled status whatever a check says; nothing is sent for it.
            return new ConnectionCheck('degraded', Lang::get('check_not_called', ['status' => $connection->status()]), [], false);
        }

        $mode = EfakturaConnections::authMode($connection);
        $checks = ['auth_mode' => $mode];
        $tokens = null;

        if ($mode === EfakturaConnections::OAUTH) {
            if ($connection->environment() === 'test') {
                return ConnectionCheck::failed(Lang::get('check_oauth_on_test'), $checks);
            }

            try {
                // A bad OAuth host (custom on live without the opt-in) leaves the source without a profile.
                OAuthProfiles::baseUrl($this->clients->settings()->forConnection($connection), $connection->environment());
            } catch (ConfigurationError $e) {
                return ConnectionCheck::failed($e->deliveryReason() . (($remedy = $e->remedy()) !== null ? ' ' . Lang::get($remedy) : ''), $checks + ['error' => $e->errorCode]);
            }

            $tokens = $this->clients->tokens($connection, true);

            if (!$tokens->connected()) {
                return new ConnectionCheck('pending_auth', Lang::get('check_not_connected'), $checks + ['missing' => 'authorization']);
            }
        } else {
            $credentials = $connection->hasCredentials() ? $this->clients->connections()->credentials($connection->id()) : [];
            $key = trim((string) ($credentials['api_key'] ?? ''));

            if ($key === '') {
                return new ConnectionCheck('pending_auth', Lang::get('check_missing_key'), $checks + ['missing' => 'api_key']);
            }

            if (!ClientConfig::keyFits($key, $connection->environment())) {
                return ConnectionCheck::failed(self::KEY_ENVIRONMENT_MISMATCH . ': ' . Lang::get('error_key_environment_mismatch') . ' ' . Lang::get('remedy_key_environment_mismatch'),
                    $checks + ['error' => self::KEY_ENVIRONMENT_MISMATCH]);
            }
        }

        // Step 3: the organisation list needs no organisation, so none is sent with it.
        try {
            $list = $this->clients->forConnection($connection, checking: true, withOrganization: false, tokens: $tokens);
            $rows = $list->get('/v1/agent/organizations')->data;
        } catch (EfakturaException $e) {
            return $this->refused($connection, $e, $checks);
        }

        $visible = [];

        foreach (is_array($rows) && array_is_list($rows) ? $rows : [] as $row) {
            $id = is_array($row) ? ($row['id'] ?? null) : null;

            if (is_string($id) && preg_match(EfakturaConnections::ORGANIZATION, $id) === 1) {
                $visible[$id] = $row;
            }
        }

        $checks['organizations'] = count($visible);
        $organization = EfakturaConnections::organizationId($connection);
        $bind = null;

        if ($tokens === null) {
            if ($organization === null) {
                return new ConnectionCheck('pending_auth', Lang::get('check_missing_organization'), $checks + ['missing' => 'organization_id']);
            }

            if (!isset($visible[$organization])) {
                return ConnectionCheck::failed(self::ORGANIZATION_MISSING . ': ' . Lang::get('check_organization_missing', ['id' => $organization]), $checks + ['error' => self::ORGANIZATION_MISSING]);
            }
        } elseif ($organization !== null) {
            if (!isset($visible[$organization])) {
                return ConnectionCheck::failed(self::ORG_CHANGED . ': ' . Lang::get('check_org_changed', ['organization' => $organization]), $checks + ['error' => self::ORG_CHANGED]);
            }
        } else {
            $claim = $tokens->organizationClaim();
            $candidate = $claim !== null && preg_match(EfakturaConnections::ORGANIZATION, $claim) === 1 ? $claim : (count($visible) === 1 ? (string) array_key_first($visible) : null);

            if ($candidate === null || !isset($visible[$candidate])) {
                return ConnectionCheck::failed(self::ORGANIZATION_MISSING . ': ' . Lang::get('check_no_organization'), $checks + ['error' => self::ORGANIZATION_MISSING]);
            }

            $organization = $bind = $candidate;
        }

        $checks['organization'] = $organization;
        $others = $this->connections->sharing($connection, $organization);

        if ($others !== []) {
            return $this->taken($others[0]->id(), $checks);
        }

        // Step 4: the snapshot, read for that organisation; a detail read that fails keeps what the list said.
        try {
            $detail = $this->clients->forConnection($connection, checking: true, tokens: $tokens, organization: $organization);
            $snapshot = $this->clients->snapshots()->read($detail, $organization, $visible[$organization]);
        } catch (AuthFailed $e) {
            return $this->refused($connection, $e, $checks);
        } catch (EfakturaException) {
            $snapshot = OrganizationSnapshots::parse($visible[$organization], $organization);
            $checks['organization_detail'] = false;
        }

        $seller = (string) preg_replace('~\s+~', '', (string) ($connection->config()['seller_dic'] ?? ''));
        $dic = OrganizationSnapshots::dic($snapshot);

        if ($dic !== null && $seller !== '' && $dic !== $seller) {
            // Never bound to a company whose DIČ is not the seller's: a Connect with the right company still works.
            if ($bind === null) {
                try {
                    $this->clients->snapshots()->store($connection, $snapshot);
                } catch (OrganizationTaken $e) {
                    return $this->taken($e->connectionId, $checks);
                }
            }

            return ConnectionCheck::failed(self::SELLER_MISMATCH . ': ' . Lang::get('check_seller_mismatch', ['dic' => $dic, 'seller' => $seller]), $checks + ['error' => self::SELLER_MISMATCH]);
        }

        try {
            $current = $this->clients->snapshots()->store($connection, $snapshot, $bind);
        } catch (OrganizationTaken $e) {
            // Another connection's check bound it since the look above.
            return $this->taken($e->connectionId, $checks);
        }

        $codes = [];

        if ($dic === null) {
            $codes[] = self::SELLER_UNVERIFIED;
        }

        $flags = $this->clients->quota()->flags();
        $peppol = OrganizationSnapshots::peppolState($snapshot);
        $checks['peppol'] = $peppol;

        if ($peppol === OrganizationSnapshots::PEPPOL_ACTIVE) {
            $flags->clear($current->id(), ConnectionFlags::PEPPOL_INACTIVE);
        }

        $codes = [...$codes, ...match ($peppol) {
            OrganizationSnapshots::PEPPOL_SEND_ONLY => [self::PEPPOL_SEND_ONLY],
            OrganizationSnapshots::PEPPOL_PENDING => [self::PEPPOL_PENDING],
            OrganizationSnapshots::PEPPOL_INACTIVE => [self::PEPPOL_INACTIVE],
            default => [],
        }];

        // Step 5.
        $checks['webhooks'] = $this->webhooks($current, $tokens);

        if ($checks['webhooks'] === false) {
            $codes[] = self::NO_WEBHOOKS;
        }

        // Step 6.
        $quota = $this->clients->quota();
        $usage = $quota->usage($current);

        if ($quota->refusedThisMonth($current)) {
            $codes[] = self::QUOTA_EXHAUSTED;
        } elseif ($usage['share'] !== null && $usage['share'] >= QuotaBudget::LOW_SHARE) {
            $codes[] = $usage['share'] >= 1 ? self::QUOTA_EXHAUSTED : self::QUOTA_LOW;
        }

        if ($quota->sendsOverPlan($current)) {
            $codes[] = self::SENDS_OVER_PLAN;
        }

        foreach ([ConnectionFlags::INSUFFICIENT_CREDIT => self::INSUFFICIENT_CREDIT, ConnectionFlags::ORG_READ_ONLY => self::ORG_READ_ONLY, ConnectionFlags::PEPPOL_INACTIVE => self::PEPPOL_INACTIVE] as $flag => $code) {
            if ($flags->recent($current->id(), $flag)) {
                $codes[] = $code;
            } else {
                $flags->clear($current->id(), $flag);
            }
        }

        // Step 7.
        foreach ([ConnectionFlags::PARTICIPANT_FAILED => self::PARTICIPANT_FAILED, ConnectionFlags::PARTICIPANT_SEND_ONLY => self::PEPPOL_SEND_ONLY,
            ConnectionFlags::PARTICIPANT_DEACTIVATED => self::PEPPOL_INACTIVE] as $flag => $code) {
            if ($flags->at($current->id(), $flag) !== null) {
                $codes[] = $code;
            }
        }

        // Step 8.
        $container = Container::getInstance();

        if ($container->bound('config') && Consumers::refundIdHidden($container->make('config'), $current->id())) {
            $codes[] = self::REFUND_ID_HIDDEN;
        }

        $codes = array_values(array_unique($codes));
        $replace = ['name' => (string) ($snapshot['name'] ?? $organization), 'codes' => implode(', ', $codes)];
        $message = Lang::get($codes === [] ? 'check_ok' : 'check_degraded', $replace) . ($usage['plan_assumed'] ? ' ' . Lang::get('check_plan_assumed') : '');

        return new ConnectionCheck($codes === [] ? 'active' : 'degraded', $message, $checks + [
            'plan' => $usage['plan'],
            'plan_assumed' => $usage['plan_assumed'],
            'calls' => $usage['calls'],
            'calls_limit' => $usage['limit'],
            'orders_left' => $usage['orders_left'],
            'sends' => $usage['sends'],
            'sends_included' => $usage['sends_included'],
            'codes' => implode(',', $codes),
        ]);
    }

    /** True with a webhook registered, false with none, null when the list cannot be read (path U, scope). */
    private function webhooks(Connection $connection, ?KernelTokenProvider $tokens): ?bool
    {
        try {
            $rows = $this->clients->forConnection($connection, checking: true, tokens: $tokens)->get('/v1/agent/webhooks')->data;
        } catch (EfakturaException) {
            return null;
        }

        return is_array($rows) && array_is_list($rows) ? $rows !== [] : null;
    }

    /** @param array<string, scalar|null> $checks */
    private function taken(string $other, array $checks): ConnectionCheck
    {
        return ConnectionCheck::failed(self::ORGANIZATION_TAKEN . ': ' . Lang::get('check_organization_taken', ['id' => $other]), $checks + ['error' => self::ORGANIZATION_TAKEN]);
    }

    /** @param array<string, scalar|null> $checks */
    private function refused(Connection $connection, EfakturaException $e, array $checks): ConnectionCheck
    {
        $checks['error'] = $e->errorCode;

        return match (true) {
            $e instanceof NotConnected => new ConnectionCheck('pending_auth', Lang::get('check_not_connected'), $checks + ['missing' => 'authorization']),
            $e instanceof AuthFailed => new ConnectionCheck('needs_reauth', Lang::get($e->revoked ? 'check_revoked' : 'check_refused'), $checks),
            // Unverified: a usable connection stays usable, and an outage makes no other connection usable.
            $e instanceof RateLimited, $e instanceof QuotaExhausted, $e instanceof Transient => match ($connection->status()) {
                'active', 'degraded' => new ConnectionCheck('degraded', Lang::get('check_unreachable', ['error' => $e->getMessage()]), $checks),
                'needs_reauth' => new ConnectionCheck('needs_reauth', Lang::get('check_reauth_unverified', ['error' => $e->getMessage()]), $checks),
                default => ConnectionCheck::failed(Lang::get('check_unreachable', ['error' => $e->getMessage()]), $checks),
            },
            default => ConnectionCheck::failed($e->deliveryReason() . (($remedy = $e->remedy()) !== null ? ' ' . Lang::get($remedy) : ''), $checks),
        };
    }
}
