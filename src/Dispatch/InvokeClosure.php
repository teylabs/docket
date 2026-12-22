<?php

namespace Tey\Docket\Dispatch;

use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Laravel\SerializableClosure\SerializableClosure;
use Tey\Docket\CurrentRun;
use Tey\Docket\Run;

/** @internal */
class InvokeClosure implements ShouldQueue
{
    use Batchable, Queueable;

    public function __construct(private string $runId, private SerializableClosure $callback) {}

    public function handle(): void
    {
        $current = app(CurrentRun::class)->current();

        ($this->callback)($current?->id === $this->runId ? $current : app(QueueContext::class)->within(QueueContext::of($this), fn (): Run => Run::findOrFail($this->runId)));
    }
}
