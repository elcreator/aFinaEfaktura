<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaEfaktura\Inbound;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobId;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\RetryPolicy;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFinaEfaktura\aFinaEfakturaServiceProvider;

/**
 * Queues `efaktura.inbound`. Webhooks and the poller go through here with the same context and deduplication key
 * (`doc:<invoice id>` per connection, `org` for the organisation's Peppol participant), so the kernel folds an
 * overlap into one job, and an event that comes while that job runs becomes its pending generation: it reads again
 * once the job is done. The payload holds ids only; what the job does comes from efaktura.sk and the recorded facts.
 */
final class InboundQueue
{
    public function __construct(private readonly TaskQueue $jobs)
    {
    }

    /** @return JobId the queued job, or the active one it was folded into */
    /** @param bool $evidence the poller's evidence read again: made even before its time */
    public function document(Connection $connection, string $invoiceId, bool $evidence = false): JobId
    {
        return $this->jobs->enqueue(new JobRequest(
            InboundJob::TYPE,
            1,
            ['kind' => InboundJob::KIND_DOCUMENT, 'connection_id' => $connection->id(), 'invoice_id' => $invoiceId] + ($evidence ? ['evidence' => true] : []),
            self::context($connection),
            'doc:' . $invoiceId,
            '',
            new RetryPolicy(InboundJob::ATTEMPTS, 60, 3600),
        ));
    }

    public function organization(Connection $connection): JobId
    {
        return $this->jobs->enqueue(new JobRequest(
            InboundJob::TYPE,
            1,
            ['kind' => InboundJob::KIND_ORGANIZATION, 'connection_id' => $connection->id()],
            self::context($connection),
            'org',
            '',
            new RetryPolicy(InboundJob::ATTEMPTS, 60, 3600),
        ));
    }

    /** @param bool $force poll even when nothing is due (`efaktura:poll --now`) */
    public function poll(Connection $connection, bool $force = false): JobId
    {
        return $this->jobs->enqueue(new JobRequest(PollJob::TYPE, 1, ['connection_id' => $connection->id(), 'force' => $force], self::context($connection), 'poll', '',
            new RetryPolicy(3, 60, 900)));
    }

    private static function context(Connection $connection): ExecutionContext
    {
        return new ExecutionContext(aFinaEfakturaServiceProvider::SOURCE, $connection->id(), $connection->environment());
    }
}
