<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Mcp;

use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;
use EvolutionCMS\eMCP\Contracts\ToolProvider as Contract;
use Illuminate\Container\Container;

/**
 * Offers aFinaEfaktura to AI agents through eMCP (evolution-cms/emcp), a soft dependency: the service provider
 * registers this class only when eMCP is installed, so nothing under Mcp is loaded on a site without it. The review
 * queue needs no tool of its own: aFina's review tools list and resolve it.
 */
final class ToolProvider implements Contract
{
    public const TOOLS = [Tools\StatusTool::class, Tools\InvoiceIssueTool::class, Tools\PollTool::class, Tools\PeppolRecordTool::class];

    /** `mcp.server` of the package; unset: the server aFina's own tools are on. */
    public function server(): string
    {
        $app = Container::getInstance();
        $server = $app->bound('config') ? $app['config']->get('cms.settings.' . aFinaEfakturaServiceProvider::NAME . '.mcp.server') : null;

        return is_string($server) && $server !== '' ? $server : (new \Elcreator\aFina\Mcp\ToolProvider())->server();
    }

    public function tools(): array
    {
        return self::TOOLS;
    }
}
