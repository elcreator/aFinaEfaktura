<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Console;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFinaEfaktura\Documents\ManualStatus;
use Elcreator\aFinaEfaktura\Support\Lang;
use Illuminate\Console\Command;

/**
 * `efaktura.peppol.record` from the console (spec §14.5): a delivery state or the buyer's answer the operator knows,
 * recorded on the K44 document with the operator as its source.
 */
class RecordCommand extends Command
{
    protected $signature = 'efaktura:peppol:record {document : K44 document id}'
        . ' {dimension : delivery or response}'
        . ' {status : delivery: delivered or failed; response: accepted or rejected}'
        . ' {--reason= : Why, or the buyer\'s reason (kept with the status)}'
        . ' {--actor=console:cli : Who records it (manager:<id>, mcp:<id> or console:<id>)}'
        . ' {--at= : When it happened, as efaktura.sk shows it (ISO 8601); now by default}';

    protected $description = 'Record a Peppol delivery state or the buyer\'s answer on an efaktura.sk invoice by hand.';

    public function handle(ManualStatus $status, DocumentQueries $queries, ConnectionRepository $connections): int
    {
        $documentId = (string) $this->argument('document');
        $at = trim((string) $this->option('at'));

        try {
            $time = $at === '' ? null : (strtotime($at) !== false ? new \DateTimeImmutable($at) : throw new \InvalidArgumentException(Lang::get('record_time_invalid')));
            $document = $queries->find($documentId) ?? throw new \InvalidArgumentException(Lang::get('record_document_unknown', ['id' => $documentId]));
            $done = $status->record($connections->get($document->connectionId), $documentId, (string) $this->argument('dimension'), (string) $this->argument('status'),
                (string) $this->option('actor'), (string) $this->option('reason'), $time);
        } catch (\InvalidArgumentException|ConnectionException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line(Lang::get($done['applied'] ? 'console_record_applied' : 'console_record_stale', ['dimension' => $done['dimension'], 'status' => $done['status'], 'document' => $done['document_id'], 'at' => $done['at']]));

        return self::SUCCESS;
    }
}
