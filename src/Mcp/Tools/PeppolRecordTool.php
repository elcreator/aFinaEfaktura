<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Mcp\Tools;

use Elcreator\aFinaEfaktura\Mcp\EfakturaTool;
use Elcreator\aFinaEfaktura\Mcp\Operations;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('efaktura.peppol.record')]
#[Description('Record a Peppol delivery state or the buyer\'s answer that you know of but efaktura.sk does not report (its API gives no buyer response), on the K44 document of an efaktura.sk invoice. Only delivery: delivered or failed, and response: accepted or rejected, with the operator as the source. A buyer\'s rejection changes nothing on the invoice: a correction is a credit note, the seller\'s decision. A time older than the document\'s current state is kept in its history only. Needs afina_manage; the manager is recorded as mcp:<id>.')]
class PeppolRecordTool extends EfakturaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->peppolRecord($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'document' => $schema->string()->description('Document id (uuid) from aFina documents')->required(),
            'dimension' => $schema->string()->enum(['delivery', 'response'])->description('delivery or response')->required(),
            'status' => $schema->string()->enum(['delivered', 'failed', 'accepted', 'rejected'])->description('delivery: delivered or failed; response: accepted or rejected')->required(),
            'at' => $schema->string()->description('When it happened, as efaktura.sk shows it (ISO 8601); now when left out, never in the future'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail. Ask the person for a real reason unless they told you to skip it; never invent one')->maxLength(500),
        ];
    }
}
