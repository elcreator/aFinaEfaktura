<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Support;

/** Waits; injected so tests never really sleep. */
interface Sleeper
{
    public function sleep(int $seconds): void;
}
