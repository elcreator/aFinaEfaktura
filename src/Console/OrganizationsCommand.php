<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Console;

use Elcreator\aFinaEfaktura\Account\OrganizationSnapshots;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;
use Elcreator\aFinaEfaktura\Http\EfakturaClients;
use Illuminate\Console\Command;

/**
 * Lists the efaktura.sk organisations the key or the OAuth authorization of a connection can use
 * (`GET /v1/agent/organizations`, A.38, A.72): id, name, DIČ and Peppol state, to find the organisation id an API
 * key connection needs. Works without an organisation set. Nothing about the user of the credentials is shown.
 */
class OrganizationsCommand extends Command
{
    protected $signature = 'efaktura:organizations
        {connection : Connection id or organisation id}
        {--details : Also read each organisation for its Peppol state (one API call each)}';

    protected $description = 'List the efaktura.sk organisations (id, name, DIČ, Peppol state) the credentials of a connection can use.';

    public function handle(EfakturaConnections $connections, EfakturaClients $clients): int
    {
        $connection = $connections->resolve((string) $this->argument('connection'));

        if (is_string($connection)) {
            $this->error($connection);

            return self::FAILURE;
        }

        try {
            // The organisation may be the very thing that is missing or wrong: the list needs none.
            $client = $clients->forConnection($connection, checking: true, withOrganization: false);
            $rows = $client->get('/v1/agent/organizations')->data;
            $table = [];

            foreach (is_array($rows) && array_is_list($rows) ? $rows : [] as $row) {
                if (!is_array($row) || !is_string($row['id'] ?? null)) {
                    continue;
                }

                $snapshot = $this->option('details')
                    ? $clients->snapshots()->read($clients->forConnection($connection, checking: true, organization: $row['id']), $row['id'], $row)
                    : OrganizationSnapshots::parse($row, $row['id']);
                $table[] = [
                    $row['id'],
                    (string) ($snapshot['name'] ?? ''),
                    (string) ($snapshot['dic'] ?? ''),
                    (string) ($snapshot['peppol']['status'] ?? ''),
                    $row['id'] === EfakturaConnections::organizationId($connection) ? 'this connection' : '',
                ];
            }
        } catch (EfakturaException $e) {
            $this->error($e->deliveryReason());

            return self::FAILURE;
        }

        if ($table === []) {
            $this->line('[efaktura:organizations] the credentials can use no organisation.');

            return self::FAILURE;
        }

        $this->table(['Id', 'Name', 'DIČ', 'Peppol', ''], $table);

        return self::SUCCESS;
    }
}
