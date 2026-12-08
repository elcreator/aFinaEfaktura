<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Mappings;

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connectors\MappingCheck;
use Elcreator\aFina\Connectors\MappingValueValidator;
use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * Checks a mapping value of an efaktura.sk connection with MappingDomains and the connection's settings. It
 * implements the kernel's MappingValueValidator, but the kernel asks only connector classes for one (EKR-14): until
 * it asks a package ConnectionSource too, the package runs it on use, on import and in `efaktura:mappings:check`.
 */
final class EfakturaMappingValidator implements MappingValueValidator
{
    public function __construct(private readonly EfakturaConnections $connections, private readonly Settings $settings)
    {
    }

    public function validateMapping(ConnectionInterface $connection, string $domain, string $siteValue, mixed $serviceValue): MappingCheck
    {
        return MappingDomains::forConnection($this->connections->get($connection->id()), $this->settings)->check($domain, $siteValue, $serviceValue);
    }
}
