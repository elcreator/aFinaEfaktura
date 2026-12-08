<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Account;

/** Another connection holds the organisation in the same environment: nothing of this connection was stored. */
final class OrganizationTaken extends \RuntimeException
{
    public function __construct(public readonly string $organizationId, public readonly string $connectionId)
    {
        parent::__construct("The efaktura.sk organisation {$organizationId} is connected already (connection {$connectionId}).");
    }
}
