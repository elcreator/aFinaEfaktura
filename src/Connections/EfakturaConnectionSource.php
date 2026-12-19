<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Connections;

use Elcreator\aFina\Connections\AbstractConnectionSource;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionCheck;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\OAuth\OAuthConnectionSource;
use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Elcreator\aFinaEfaktura\Account\Plans;
use Elcreator\aFinaEfaktura\Auth\OAuthProfiles;
use Elcreator\aFinaEfaktura\Exceptions\ConfigurationError;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Elcreator\aFinaEfaktura\Support\Lang;

/**
 * The efaktura.sk connection kind in the aFina kernel (spec §5): its form in aFina's Connections tab, console and
 * agent tools, the validation of its settings before they are stored, its OAuth profile and its check.
 *
 * - A package ConnectionSource rather than a connector manifest: only a source gets `pending_auth`, `validate()`,
 *   fields bound after connect and OAuth connect. No manifest of the same id is registered, as the kernel's own
 *   source answers first and would shadow this one. The price: mapping values are not checked in the manager
 *   (EKR-14), they are checked when used.
 * - OAuth ("Connect with eFaktúra", the default): the kernel shows Connect on the connection's card, registers the
 *   client, runs the authorization and keeps and refreshes the tokens; this source only declares the profile
 *   (OAuthProfiles). The organisation is bound by the first check after Connect from the token's `org_id`.
 * - API key (the fallback, and the sandbox): `X-API-Key` plus the organisation entered in the form.
 */
final class EfakturaConnectionSource extends AbstractConnectionSource implements OAuthConnectionSource
{
    public const SECRETS = ['api_key', 'webhook_secret'];

    public const VAT_PAYER = ['yes', 'no'];

    /** @var \Closure(): EfakturaClients */
    private \Closure $clients;

    /** The organisation id, or the owner's own name for a connection made by Connect. */
    private const ACCOUNT_PATTERN = '[A-Za-z0-9][A-Za-z0-9_.\-]{0,63}';

    /** @var \Closure(): string */
    private \Closure $siteName;

    /**
     * @param callable(): EfakturaClients $clients resolved when a check or a profile needs them
     * @param (callable(): string)|null $siteName the shop's name for the OAuth client name
     */
    public function __construct(callable $clients, ?callable $siteName = null)
    {
        $this->clients = \Closure::fromCallable($clients);
        $this->siteName = $siteName !== null ? \Closure::fromCallable($siteName) : static fn (): string => '';
    }

    public function schemas(): array
    {
        $t = static fn (string $key) => Lang::key($key);

        return [new ConnectionSchema(EfakturaConnections::PROVIDER, EfakturaConnections::TYPE, EfakturaConnections::ENVIRONMENTS, [
            new ConnectionField('label', label: $t('field_label'), help: $t('field_label_help')),
            new ConnectionField('auth_mode', 'enum', options: EfakturaConnections::AUTH_MODES, label: $t('field_auth_mode'), help: $t('field_auth_mode_help')),
            new ConnectionField('organization_id', required: true, label: $t('field_organization_id'), help: $t('field_organization_id_help'), boundAfterConnect: true),
            new ConnectionField('seller_dic', required: true, label: $t('field_seller_dic'), help: $t('field_seller_dic_help')),
            new ConnectionField('vat_payer', 'enum', required: true, options: self::VAT_PAYER, label: $t('field_vat_payer'), help: $t('field_vat_payer_help')),
            new ConnectionField('plan', 'enum', options: Plans::OPTIONS, label: $t('field_plan'), help: $t('field_plan_help')),
            new ConnectionField(...(property_exists(ConnectionField::class, 'pattern') ? ['pattern' => 'efk_\S+'] : []),
                key: 'api_key', secret: true, label: $t('field_api_key'), help: $t('field_api_key_help')),
            new ConnectionField(...(property_exists(ConnectionField::class, 'afterCreate') ? ['afterCreate' => true] : []),
                key: 'webhook_secret', secret: true, label: $t('field_webhook_secret'), help: $t('field_webhook_secret_help')),
        ], $t('connection_efaktura'), ...(property_exists(ConnectionSchema::class, 'accountPattern')
            ? ['accountPattern' => self::ACCOUNT_PATTERN, 'accountHelp' => $t('field_account_help')] : []))];
    }

    /**
     * Local checks before anything is stored (the kernel never passes secrets here, so the key's prefix is checked
     * before the first request instead: ClientConfig and check()).
     */
    public function validate(array $fields, ConnectionSchema $schema, string $environment, ?Connection $current = null): array
    {
        $errors = [];
        $mode = in_array($fields['auth_mode'] ?? null, EfakturaConnections::AUTH_MODES, true) ? $fields['auth_mode'] : EfakturaConnections::OAUTH;
        $organization = $fields['organization_id'] ?? null;
        $organization = is_string($organization) && trim($organization) !== '' ? trim($organization) : null;

        if ($mode === EfakturaConnections::API_KEY) {
            if ($organization === null) {
                $errors['organization_id'] = Lang::get('validate_organization_required');
            } elseif (preg_match(EfakturaConnections::ORGANIZATION, $organization) !== 1) {
                $errors['organization_id'] = Lang::get('validate_organization_format');
            }
        } else {
            if ($environment === 'test') {
                $errors['auth_mode'] = Lang::get('validate_oauth_on_test');
            }

            $bound = $current !== null ? EfakturaConnections::organizationId($current) : null;

            if ($bound !== null && $organization !== $bound) {
                $errors['organization_id'] = Lang::get('validate_organization_bound', ['organization' => $bound]);
            } elseif ($bound === null && $organization !== null) {
                $errors['organization_id'] = Lang::get('validate_organization_by_connect');
            }
        }

        $dic = (string) preg_replace('~\s+~', '', (string) ($fields['seller_dic'] ?? ''));

        if (preg_match('~^SK~i', $dic) === 1) {
            $errors['seller_dic'] = Lang::get('validate_seller_dic_vat_id');
        } elseif (preg_match('~^\d{10}$~', $dic) !== 1) {
            $errors['seller_dic'] = Lang::get('validate_seller_dic');
        }

        $plan = $fields['plan'] ?? Plans::AUTO;

        if ($environment === 'live' && $plan === Plans::TEST) {
            $errors['plan'] = Lang::get('validate_plan_test_live');
        } elseif ($environment === 'test' && in_array($plan, [Plans::PRO, Plans::ULTRA, Plans::MAX], true)) {
            $errors['plan'] = Lang::get('validate_plan_live_test');
        }

        return $errors;
    }

    /** The OAuth profile of an OAuth connection on live; null for an API key connection (no Connect button). */
    public function oauthProfile(Connection $connection): ?OAuthProfile
    {
        if ($connection->provider() !== EfakturaConnections::PROVIDER || $connection->environment() !== 'live'
            || EfakturaConnections::authMode($connection) !== EfakturaConnections::OAUTH) {
            return null;
        }

        try {
            return OAuthProfiles::build(($this->clients)()->settings()->forConnection($connection), $connection->environment(), ($this->siteName)());
        } catch (ConfigurationError) {
            // The kernel asks for the profile while it renders and saves; the check names the bad OAuth host.
            return null;
        }
    }

    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        if ($connection->provider() !== EfakturaConnections::PROVIDER) {
            return null;
        }

        $clients = ($this->clients)();

        return (new ConnectionHealth($clients, new EfakturaConnections($clients->connections())))->run($connection);
    }

    public function deleteBlockers(Connection $connection): array
    {
        // The kernel refuses itself while references, operations or waiting deliveries remain.
        return [];
    }
}
