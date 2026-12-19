<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Mcp;

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Mcp\CompatWriteGate;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\HasDefinitionRevision;
use EvolutionCMS\eMCP\Contracts\RequiresPermission;
use Illuminate\Container\Container;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * An aFinaEfaktura MCP tool: one method of {@see Operations} for the manager eMCP runs the call as.
 *
 * RequiresPermission is eMCP's entry gate (aFina's afina_view / afina_manage); Operations checks the same permission
 * again, and aFina's CompatWriteGate refuses writes an old eMCP cannot gate. Tools that change anything also implement
 * WritesSite. A refusal is a ToolError result, as aFina's tools answer. Loaded only when eMCP is installed.
 */
abstract class EfakturaTool extends Tool implements RequiresPermission, HasDefinitionRevision
{
    protected const PERMISSION = Permissions::VIEW;

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws \Elcreator\aFina\Admin\AdminFailure
     */
    abstract protected function run(Operations $operations, array $args): array;

    public function handle(Request $request): Response|ResponseFactory
    {
        return AfinaTool::respond(fn () => $this->run(self::operations(), $request->all()));
    }

    /** The operations as the manager eMCP runs the call as, behind aFina's eMCP write gate. */
    public static function operations(): Operations
    {
        return new Operations(Container::getInstance(), Access::current(Access::MCP), new CompatWriteGate());
    }

    public static function permission(): string|array
    {
        return static::PERMISSION;
    }

    public function definitionRevision(): string
    {
        return Operations::revision();
    }
}
