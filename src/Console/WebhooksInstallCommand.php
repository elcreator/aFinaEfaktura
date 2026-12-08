<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Console;

use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Exceptions\AuthFailed;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Exceptions\PolicyRefused;
use Elcreator\aFinaEfaktura\Inbound\Webhooks;
use Elcreator\aFinaEfaktura\Support\Lang;
use Illuminate\Console\Command;

/**
 * Creates the connection's webhook endpoint at efaktura.sk (spec §16.1): https only; the signing secret comes in the
 * answer and is stored at once, never shown. Without webhooks (scope, plan) it explains why; sends are polled anyway.
 */
class WebhooksInstallCommand extends Command
{
    protected $signature = 'efaktura:webhooks:install {connection : Connection id or efaktura.sk organisation id} {--url= : Base URL of the site (default: the CMS site URL)}';

    protected $description = 'Create the efaktura.sk webhook endpoint of a connection.';

    public function handle(EfakturaConnections $connections, Webhooks $webhooks): int
    {
        $connection = $connections->resolve((string) $this->argument('connection'));

        if (is_string($connection)) {
            $this->error($connection);

            return self::FAILURE;
        }

        try {
            $url = Webhooks::url($connection, $this->option('url') ?: Webhooks::siteUrl());
            $result = $webhooks->install($connection, $url);
        } catch (\LogicException|\UnexpectedValueException $e) {
            $this->error(Lang::get($e->getMessage()));

            return self::FAILURE;
        } catch (AuthFailed|PolicyRefused $e) {
            $this->error($e->deliveryReason());
            $this->line(Lang::get('console_webhooks_refused'));
            $this->line(Lang::get('console_webhooks_polling'));

            return self::FAILURE;
        } catch (EfakturaException $e) {
            $this->error($e->deliveryReason());

            if (($remedy = $e->remedy()) !== null) {
                $this->line(Lang::get($remedy));
            }

            return self::FAILURE;
        }

        $message = ($result['resubscribed'] ?? false) ? 'console_webhooks_resubscribed' : ($result['created'] ? 'console_webhooks_created' : 'console_webhooks_kept');
        $this->info(Lang::get($message, ['id' => $result['id'], 'url' => $result['url']]));

        if ($result['removed'] !== []) {
            $this->line(Lang::get('console_webhooks_removed', ['ids' => implode(', ', $result['removed'])]));
        }

        if ($result['cleanup_pending'] ?? false) {
            $this->warn(Lang::get('console_webhooks_cleanup_pending'));
        }

        return self::SUCCESS;
    }
}
