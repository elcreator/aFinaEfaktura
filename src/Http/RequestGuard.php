<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Http;

use Elcreator\aFinaEfaktura\Exceptions\EfakturaException;

/**
 * What a connection adds around each request of its client (EF02): the throttle and the monthly quota before it,
 * the call count after each answer, and the connection's status after an answer that concerns it. Paths are below
 * the base URL (`/v1/agent/organizations`).
 */
interface RequestGuard
{
    /** @throws EfakturaException RateLimited or QuotaExhausted when the request must not be sent now */
    public function before(string $method, string $path): void;

    /** efaktura.sk answered (any status). */
    public function answered(string $path, int $status): void;

    /** efaktura.sk answered with this error. */
    public function failed(string $path, EfakturaException $error): void;
}
