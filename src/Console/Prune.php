<?php

namespace Tey\Docket\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Event;
use Tey\Docket\Dispatch\Staleness;
use Tey\Docket\Events\RunExpiring;
use Tey\Docket\Run;

/** @internal */
class Prune extends Command
{
    protected $signature = 'docket:prune
                            {--stale : Fail stale runs}
                            {--expired : Delete expired runs}';

    protected $description = 'Fail stale runs and delete expired runs';

    public function handle(): int
    {
        if ($this->option('stale') || ! $this->option('expired')) {
            $this->pruneStale();
        }

        if ($this->option('expired') || ! $this->option('stale')) {
            $this->pruneExpired();
        }

        return self::SUCCESS;
    }

    private function pruneStale(): void
    {
        do {
            $reaped = 0;
            foreach (Run::query()->unfinished()->where('pending_children', 0)->lazyById() as $candidate) {
                $reaped += Staleness::reap($candidate) ? 1 : 0;
            }
        } while ($reaped > 0);
    }

    private function pruneExpired(): void
    {
        foreach (Run::query()->finished()->where('expires_at', '<=', now())->lazyById() as $run) {
            // Synchronous listeners finish before deletion, outside a transaction.
            // A listener failure leaves the run available for the next invocation.
            Event::dispatch(new RunExpiring($run));
            Run::query()->whereKey($run->id)->finished()->where('expires_at', '<=', now())->delete();
        }
    }
}
