<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Console;

use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Inbound\Webhooks;
use Elcreator\aFinaEfaktura\Support\Lang;
use Illuminate\Console\Command;

/**
 * Replaces the webhook signing secret (spec §16.1) by replacing the endpoint; both secrets are accepted until the old
 * endpoint is deleted. Run again after a failure: it goes on where it stopped.
 */
class WebhooksRotateCommand extends Command
{
    protected $signature = 'efaktura:webhooks:rotate {connection : Connection id or efaktura.sk organisation id}';

    protected $description = 'Replace the signing secret of the efaktura.sk webhook of a connection.';

    public function handle(EfakturaConnections $connections, Webhooks $webhooks): int
    {
        $connection = $connections->resolve((string) $this->argument('connection'));

        if (is_string($connection)) {
            $this->error($connection);

            return self::FAILURE;
        }

        try {
            $result = $webhooks->rotate($connection);
        } catch (\LogicException|\UnexpectedValueException $e) {
            $this->error(Lang::get($e->getMessage()));

            return self::FAILURE;
        } catch (EfakturaException $e) {
            $this->error($e->deliveryReason());
            $this->line(Lang::get('console_webhooks_rotate_again'));

            return self::FAILURE;
        }

        $this->info(Lang::get('console_webhooks_rotated', ['id' => $result['id']]));

        return self::SUCCESS;
    }
}
