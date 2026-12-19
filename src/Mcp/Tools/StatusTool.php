<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Mcp\Tools;

use Elcreator\aFinaEfaktura\Mcp\EfakturaTool;
use Elcreator\aFinaEfaktura\Mcp\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('efaktura.status')]
#[Description('Read-only. aFinaEfaktura at a glance, per efaktura.sk connection: stored status, sign-in mode, organisation id, Peppol readiness, plan, calls of the month against the limit and whether it is used up, orders left (estimate), Peppol sends against the plan, a refused Peppol credit, a throttle, open reviews and deadlines, and the documents by Peppol submission, delivery and response status. Start a diagnosis here, then read the open reviews with afina.review.list. Needs afina_view.')]
#[IsReadOnly]
class StatusTool extends EfakturaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->status($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connection' => $schema->string()->description('Connection id or efaktura.sk organisation id; every connection when left out'),
        ];
    }
}
