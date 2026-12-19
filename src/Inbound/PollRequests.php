<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Inbound;

use Elcreator\aFinaEfaktura\Connections\EfakturaConnections;

/**
 * Queues the job `efaktura.poll` of the connections that have something due: the scheduler tick behind
 * `efaktura:poll` and the MCP tool `efaktura.poll`. Only usable connections that are polled on this site are queued.
 */
final class PollRequests
{
    public function __construct(
        private readonly EfakturaConnections $connections,
        private readonly Poller $poller,
        private readonly InboundQueue $queue,
    ) {
    }

    /**
     * @param string|null $name connection id or organisation id; every efaktura.sk connection when null or empty
     * @param bool $now queue even when nothing is due
     * @return int connections queued
     * @throws \InvalidArgumentException when $name fits no connection (the message says why)
     */
    public function queue(?string $name, bool $now): int
    {
        if ($name !== null && $name !== '') {
            $one = $this->connections->resolve($name);

            if (is_string($one)) {
                throw new \InvalidArgumentException($one);
            }

            $list = [$one];
        } else {
            $list = $this->connections->all();
        }

        $queued = 0;

        foreach ($list as $connection) {
            if (!in_array($connection->status(), ['active', 'degraded'], true) || !$connection->pollsLocally()) {
                continue;
            }

            if ($now || $this->poller->due($connection)) {
                $this->queue->poll($connection, $now);
                $queued++;
            }
        }

        return $queued;
    }
}
