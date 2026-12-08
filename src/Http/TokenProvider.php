<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Http;

/**
 * The OAuth bearer token of one connection (spec §5, OAuth mode). The client asks for it before every request and,
 * on a 401 that is not a revoked connection, calls invalidate() once and asks again. EF02 adds the connection's
 * refresh-token provider; another grant source plugs in here.
 */
interface TokenProvider
{
    /** A valid access token; may fetch or renew one. */
    public function token(): string;

    /** Forget the current token: the next token() call gets a new one. */
    public function invalidate(): void;
}
