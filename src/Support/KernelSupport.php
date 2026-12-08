<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Support;

use Illuminate\Contracts\Container\Container;

/**
 * Whether the installed aFina has the kernel APIs aFinaEfaktura calls: legal documents (K44) and validating
 * connection sources (K43). An older aFina is found here and said so in the log, instead of failing on the first
 * missing call; the package then registers nothing and the site keeps working.
 */
final class KernelSupport
{
    /** The oldest aFina the package works with. */
    public const MINIMUM = 'aFina 0.1.4 (K43 validating connection sources, K44 legal documents)';

    /** Class or interface, and a method it must have (null: the type alone). Strings, so nothing loads early. */
    public const REQUIRED = [
        ['Elcreator\\aFina\\Connections\\ConnectionRepository', 'installed'],
        ['Elcreator\\aFina\\Connections\\ValidatingConnectionSource', 'validate'],
        ['Elcreator\\aFina\\Documents\\DocumentRegistry', 'record'],
        ['Elcreator\\aFina\\Documents\\DocumentRegistry', 'attach'],
        ['Elcreator\\aFina\\Documents\\DocumentFiles', 'put'],
        ['Elcreator\\aFina\\Delivery\\DeliveryOutcome', 'park'],
    ];

    /** @param list<array{0: string, 1: ?string}> $required */
    public function __construct(private readonly array $required = self::REQUIRED)
    {
    }

    /** The bound instance, so tests can stand in for an older aFina. */
    public static function of(Container $app): self
    {
        return $app->bound(self::class) ? $app->make(self::class) : new self();
    }

    /** @return list<string> what this aFina lacks, such as `Class` or `Class::method()` */
    public function missing(): array
    {
        $missing = [];

        foreach ($this->required as [$class, $method]) {
            if (!class_exists($class) && !interface_exists($class)) {
                $missing[] = $class;
            } elseif ($method !== null && !method_exists($class, $method)) {
                $missing[] = "{$class}::{$method}()";
            }
        }

        return array_values(array_unique($missing));
    }

    public function supported(): bool
    {
        return $this->missing() === [];
    }

    /** One line for the log: what is missing and the aFina that has it. */
    public function message(): string
    {
        return 'aFinaEfaktura needs ' . self::MINIMUM . '; the installed aFina lacks ' . implode(', ', $this->missing())
            . '. Nothing of aFinaEfaktura is registered until aFina is updated.';
    }
}
