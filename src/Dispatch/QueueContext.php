<?php

namespace Tey\Docket\Dispatch;

use Closure;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Log\Context\Repository;
use Illuminate\Queue\Jobs\SyncJob;

/**
 * Runs Docket's own reads and writes on a queue worker inside the host's `queueContextUsing()` wrap: starting the run, the job
 * middleware's checks and failure handling, and finishing it. A sync job keeps the dispatcher's context, which is still current.
 * Each wrap sees the job's Context as it was before the handler ran, so a hook can read the dispatching tenant from it even after
 * the handler left its tenant and forgot the id there; the Context is put back as it was afterwards.
 *
 * @internal
 */
class QueueContext
{
    /** @var (Closure(Closure(): mixed, Job): mixed)|null */
    private ?Closure $wrap = null;

    /** @var \WeakMap<Job, array{array<string, mixed>, array<string, mixed>}>|null The Context each job had when Docket first wrapped it. */
    private ?\WeakMap $snapshots = null;

    /** @param (Closure(Closure(): mixed, Job): mixed)|null $wrap */
    public function using(?Closure $wrap): void
    {
        $this->wrap = $wrap;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function within(?Job $job, Closure $callback): mixed
    {
        if ($this->wrap === null || $job === null || $job instanceof SyncJob) {
            return $callback();
        }

        $context = app(Repository::class);
        [$data, $hidden] = [$context->all(), $context->allHidden()];
        $this->snapshots ??= new \WeakMap;
        $this->snapshots[$job] ??= [$data, $hidden];
        [$jobData, $jobHidden] = $this->snapshots[$job];
        $context->flush()->add($jobData)->addHidden($jobHidden);

        try {
            /** @var T */
            return ($this->wrap)($callback, $job);
        } finally {
            $context->flush()->add($data)->addHidden($hidden);
        }
    }

    /** The queue job a job object is running as, when it uses InteractsWithQueue. */
    public static function of(object $job): ?Job
    {
        $queued = property_exists($job, 'job') ? $job->job : null;

        return $queued instanceof Job ? $queued : null;
    }
}
