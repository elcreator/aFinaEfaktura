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

#[Name('efaktura.poll')]
#[Description('Queue the efaktura.sk status poll now (Peppol delivery states and the event list): for one connection, or for all that are polled on this site. The job runs on the aFina job worker; check the result with efaktura.status. Needs afina_manage; the manager is recorded as mcp:<id>.')]
class PollTool extends EfakturaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->poll($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connection' => $schema->string()->description('Connection id or efaktura.sk organisation id; every connection when left out'),
            'now' => $schema->boolean()->description('Poll even when nothing is due (default true); false queues only the connections that have a read due'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail. Ask the person for a real reason unless they told you to skip it; never invent one')->maxLength(500),
        ];
    }
}
