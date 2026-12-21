<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Support;

use Illuminate\Contracts\Container\Container;

/**
 * Whether the installed aFina has the kernel APIs aFinaEfaktura calls: validating connection sources (K43), legal
 * documents (K44), OAuth connect (K47), review actions with fields (K71) and one issuing service per order with legal
 * duties (K82, K84, aFina 0.1.81). An older aFina is found here
 * and said so in the log, instead of failing on the first missing call; the package then registers nothing (not even its
 * connection kind, which implements a K47 interface) and the site keeps working.
 */
final class KernelSupport
{
    /** The oldest aFina the package works with. */
    public const MINIMUM = 'aFina 0.1.81 (K43 validating connection sources, K44 legal documents, K47 OAuth connect, K71 review action fields, K84 document issuers with legal duties)';

    /** Class or interface, and a method it must have (null: the type alone). Strings, so nothing loads early. */
    public const REQUIRED = [
        ['Elcreator\\aFina\\Connections\\ConnectionRepository', 'installed'],
        ['Elcreator\\aFina\\Connections\\ValidatingConnectionSource', 'validate'],
        ['Elcreator\\aFina\\Documents\\DocumentRegistry', 'record'],
        ['Elcreator\\aFina\\Documents\\DocumentRegistry', 'attach'],
        ['Elcreator\\aFina\\Documents\\DocumentFiles', 'put'],
        ['Elcreator\\aFina\\Documents\\DocumentRegistry', 'transition'],
        ['Elcreator\\aFina\\Documents\\DocumentQueries', 'findByExternal'],
        ['Elcreator\\aFina\\Operations\\OperationRunner', 'run'],
        ['Elcreator\\aFina\\Events\\Payments\\PaymentFact', 'fromEvent'],
        ['Elcreator\\aFina\\Delivery\\DeliveryOutcome', 'park'],
        ['Elcreator\\aFina\\Connections\\OAuth\\OAuthConnectionSource', 'oauthProfile'],
        ['Elcreator\\aFina\\Connections\\OAuth\\OAuthTokens', 'forCheck'],
        ['Elcreator\\aFina\\Connections\\OAuth\\OAuthTokens', 'reportRevoked'],
        ['Elcreator\\aFina\\Webhooks\\WebhookRegistry', 'register'],
        ['Elcreator\\aFina\\Checkpoints\\CheckpointRepository', 'locked'],
        // Without it the reviews would vanish from the Reviews tab, digest and health while invoicing went on.
        ['Elcreator\\aFina\\Review\\ResolvesWithActionInputs', 'resolveWithInputs'],
        ['Elcreator\\aFina\\Documents\\Issuers\\DocumentIssuers', 'claim'],
        ['Elcreator\\aFina\\Documents\\Issuers\\IssuerRegistry', 'register'],
        // Without the duties an order could go to a service that must not issue it.
        ['Elcreator\\aFina\\Documents\\Issuers\\IssuerAnswer', 'required'],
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
