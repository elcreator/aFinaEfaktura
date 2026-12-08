<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Inbound;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFinaEfaktura\Support\Settings;

/**
 * The job `efaktura.poll`: one Poller run for a connection, queued by the scheduler tick (`efaktura:poll`) with the
 * deduplication key `poll`, so ticks that overlap a run fold into it. A tick folded into a running poll comes back
 * at once (the kernel runs a pending generation without delay), so the run checks again that something is due.
 */
final class PollJob implements JobHandlerInterface
{
    public const TYPE = 'efaktura.poll';

    public function __construct(private readonly ConnectionRepository $connections, private readonly Poller $poller, private readonly Settings $settings)
    {
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        if (!(bool) $this->settings->get(null, 'enabled', true)) {
            return JobOutcome::succeeded(['skipped' => 'disabled']);
        }

        try {
            $connection = $this->connections->get((string) ($request->payload['connection_id'] ?? $request->context->connectionId));
        } catch (ConnectionException) {
            return JobOutcome::permanent('The efaktura.sk connection to poll is gone.');
        }

        if (!in_array($connection->status(), ['active', 'degraded'], true)) {
            return JobOutcome::succeeded(['skipped' => 'connection_' . $connection->status()]);
        }

        $force = ($request->payload['force'] ?? false) === true;

        if (!$force && !$this->poller->due($connection)) {
            return JobOutcome::succeeded(['skipped' => 'not_due']);
        }

        return JobOutcome::succeeded($this->poller->run($connection, $force));
    }
}
