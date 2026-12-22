<?php

namespace Tey\Docket;

use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InertiaUI\Notifications\InboxMessage;
use Symfony\Component\Console\Output\OutputInterface;

/** @api */
class Docket
{
    public function run(string|Closure $name, ?Closure $callback = null): Ticket
    {
        return $this->pending()->run($name, $callback);
    }

    public function current(): ?Run
    {
        return app(CurrentRun::class)->current();
    }

    /** The runs-in-progress list: its rows, payload and the app's `scopeUsing()` and `describeUsing()` hooks. */
    public function runs(): Listing\RunList
    {
        return app(Listing\RunList::class);
    }

    /**
     * Wraps every request to Docket's routes and each stream tick in the host's context, given the run (null on the runs list).
     *
     * @param  Closure(Closure(): mixed, Request, ?Run): mixed  $wrap
     */
    public function contextUsing(Closure $wrap): Listing\RunList
    {
        return $this->runs()->contextUsing($wrap);
    }

    /**
     * Wraps Docket's own work on a queue worker in the host's context, given the queue job: starting a queued run before the job's
     * handler, the job middleware's checks and failure handling, and finishing the run afterwards. Docket looks the run up only inside
     * the wrap, so an app whose runs are tenant-scoped (row-level security) enters the run's tenant from what the job carries, such as
     * the tenant id spatie/laravel-multitenancy puts in the job's Context. The job's own handler runs outside it and enters its tenant
     * as it already does. `sync` jobs skip it. Return `$next()`'s value, and leave the context when it returns or throws.
     *
     * @param  Closure(Closure(): mixed, Job): mixed  $wrap
     */
    public function queueContextUsing(Closure $wrap): void
    {
        app(Dispatch\QueueContext::class)->using($wrap);
    }

    /**
     * Adjusts the inbox notification a run sends its initiator when it finishes (see `PendingRun::notify()`): return the
     * message with your changes, such as `->url()` to the run's subject or `->for()` its tenant.
     *
     * @param  Closure(InboxMessage, Run): InboxMessage  $describe
     */
    public function notifyUsing(Closure $describe): void
    {
        app(Notifications\Notifier::class)->describeUsing($describe);
    }

    /**
     * A run's full snapshot for a page or modal prop: `$ticket->snapshot()`, or the stored run's.
     *
     * @return array<string, mixed>
     */
    public function snapshot(Run|Ticket $run): array
    {
        return ($run instanceof Ticket ? $run : $run->ticket())->snapshot();
    }

    public function find(string $token): ?Run
    {
        $run = Run::where('token', $token)->first();

        // A run whose worker died is failed on read, so an app without a frequent `docket:prune --stale` still answers it.
        return $run !== null && Dispatch\Staleness::reap($run) ? $run->refresh() : $run;
    }

    public function job(object $job): PendingRun
    {
        return $this->pending('job', [$job]);
    }

    /** @param iterable<object|array<object>> $jobs */
    public function batch(iterable $jobs): PendingRun
    {
        return $this->pending('batch', array_values(is_array($jobs) ? $jobs : iterator_to_array($jobs)));
    }

    /** @param array<object> $jobs */
    public function chain(array $jobs): PendingRun
    {
        return $this->pending('chain', array_values($jobs));
    }

    public function dispatch(object $job): Ticket
    {
        return $this->job($job)->dispatch();
    }

    public function dispatchSync(object $job): Ticket
    {
        return $this->job($job)->dispatchSync();
    }

    public function required(bool $required = true): PendingRun
    {
        return $this->pending()->required($required);
    }

    public function about(Model $subject): PendingRun
    {
        return $this->pending()->about($subject);
    }

    public function by(?Authenticatable $user): PendingRun
    {
        return $this->pending()->by($user);
    }

    public function name(string $name): PendingRun
    {
        return $this->pending()->name($name);
    }

    public function linkedTo(Run|Ticket|null $run): PendingRun
    {
        return $this->pending()->linkedTo($run);
    }

    public function allowRepeat(): PendingRun
    {
        return $this->pending()->allowRepeat();
    }

    public function shared(bool $shared = true, bool $system = false): PendingRun
    {
        return $this->pending()->shared($shared, $system);
    }

    public function unique(): PendingRun
    {
        return $this->pending()->unique();
    }

    public function idempotencyKey(?string $key): PendingRun
    {
        return $this->pending()->idempotencyKey($key);
    }

    public function total(int $units): PendingRun
    {
        return $this->pending()->total($units);
    }

    public function staleAfter(int $seconds): PendingRun
    {
        return $this->pending()->staleAfter($seconds);
    }

    public function expiresAt(DateTimeInterface $time): PendingRun
    {
        return $this->pending()->expiresAt($time);
    }

    public function withProgressBar(OutputInterface $output): PendingRun
    {
        return $this->pending()->withProgressBar($output);
    }

    public function then(Closure $callback): PendingRun
    {
        return $this->pending()->then($callback);
    }

    public function catch(Closure $callback): PendingRun
    {
        return $this->pending()->catch($callback);
    }

    public function finally(Closure $callback): PendingRun
    {
        return $this->pending()->finally($callback);
    }

    /** @param list<object|array<object>> $jobs */
    protected function pending(string $source = 'options', array $jobs = []): PendingRun
    {
        return new PendingRun($source, $jobs);
    }
}
