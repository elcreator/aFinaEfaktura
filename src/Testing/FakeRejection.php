<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Testing;

/** @internal an efaktura.sk error answer, thrown from deep inside a fake handler */
final class FakeRejection extends \RuntimeException
{
    public function __construct(public readonly FakeResponse $response)
    {
        parent::__construct('efaktura.sk rejected the request.');
    }
}
