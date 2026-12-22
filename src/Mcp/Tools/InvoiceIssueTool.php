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
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('efaktura.invoice.issue')]
#[Description('Issue the efaktura.sk invoice of one order now (the manual trigger), keep it in aFina and send it through Peppol when Peppol is expected. The invoice is a legal document and cannot be taken back: only on the owner\'s explicit decision, tell them the order and what follows, then call with confirm=true. Safe to call again: an issued invoice is found by its reference and a create in doubt is recovered before anything is sent again. An order held for a buyer outside Peppol answers with a review; decide it in afina.review.list. Needs afina_manage; the manager is recorded as mcp:<id>. Give the owner\'s reason unless they said to skip it.')]
#[IsDestructive(false)]
#[IsIdempotent]
class InvoiceIssueTool extends EfakturaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->invoiceIssue($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order' => $schema->string()->description('Local id of the order in the shop')->required(),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail. Ask the person for a real reason unless they told you to skip it; never invent one')->max(500),
            'confirm' => $schema->boolean()->description('Must be true, set only after the owner agreed to exactly this')->required(),
        ];
    }
}
