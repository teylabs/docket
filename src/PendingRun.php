<?php

namespace Tey\Docket;

use Closure;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Laravel\SerializableClosure\SerializableClosure;
use Symfony\Component\Console\Output\OutputInterface;
use Tey\Docket\Dispatch\Dispatcher;
use Tey\Docket\Dispatch\Transactions;
use Tey\Docket\Protection\Fingerprint;
use Tey\Docket\Protection\Guard;
use Tey\Docket\Trees\RollUp;
use Throwable;

/** @api */
class PendingRun
{
    public string $name;

    public ?Model $subject = null;

    public ?Authenticatable $initiator;

    /** @var list<object|array<object>> */
    public array $jobs;

    private bool $isUnique = false;

    /** @var list<string> */
    private array $uniqueScope = [];

    private bool $isShared = false;

    private bool $isSystem = false;

    private bool $isDetached = false;

    private bool $isRequired = false;

    private string|bool|null $notifyAs = null;

    private ?string $linkedFrom = null;

    private bool $repeatsAllowed = false;

    private ?string $key = null;

    protected ?int $units = null;

    private ?int $staleSeconds = null;

    private ?DateTimeInterface $expiry = null;

    private ?Run $retryOf = null;

    private ?OutputInterface $progressOutput = null;

    /** @var array<string, list<SerializableClosure>> */
    private array $callbacks = [];

    /**
     * @internal
     *
     * @param  list<object|array<object>>  $jobs
     */
    public function __construct(protected string $source, array $jobs)
    {
        $this->jobs = $jobs;
        $first = $jobs[0] ?? null;
        $this->name = match (true) {
            $source === 'options', $source === 'job' && $first instanceof Closure => 'closure',
            $source === 'job' && is_object($first) => $first::class,
            default => $source,
        };
        $this->initiator = auth()->user();
    }

    public function about(Model $subject): static
    {
        $this->subject = $subject;

        return $this;
    }

    public function by(?Authenticatable $user): static
    {
        $this->initiator = $user;

        return $this;
    }

    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function unique(): static
    {
        $this->isUnique = true;

        return $this;
    }

    /**
     * Lets `unique()`, `uniqueBy()` and `idempotencyKey()` reuse a run someone else started. Without it, start-or-reuse is per
     * initiator: each user gets their own run. A shared run must have a `view` policy that admits everyone it is reused for
     * (`SubjectRunPolicy`, say); a viewer it doesn't admit gets an `AuthorizationException` instead of someone else's run.
     * During an HTTP request with nobody signed in, the guest must pass the policy too (a `?User` policy can admit guests). A
     * console or queue process has no viewer and skips the check; so does a webhook that passes `system: true`. Implies `unique()`.
     *
     * @api
     */
    public function shared(bool $shared = true, bool $system = false): static
    {
        $this->isShared = $shared;
        $this->isSystem = $shared && $system;
        $this->isUnique = $this->isUnique || $shared;

        return $this;
    }

    /**
     * Starts the run or reuses the active one with the same name, subject and these extra values (a format, a period), so a
     * repeat click, a refresh or a concurrent request gets the run already in flight. Implies `unique()`; the guard is a unique
     * database key, so two racing starts never create two runs. Values are hashed, never stored.
     *
     * @api
     */
    public function uniqueBy(string|int ...$scope): static
    {
        $this->isUnique = true;
        $this->uniqueScope = array_map('strval', array_values($scope));

        return $this;
    }

    public function idempotencyKey(?string $key): static
    {
        $this->key = $key;

        return $this;
    }

    /**
     * The unexpired run this run's name and an idempotency key started, under the same rule as starting it: per initiator (`by()`,
     * or the signed-in user) unless `shared()`. Nobody to attribute it to and not shared finds nothing, as starting never reuses then.
     *
     * @api
     */
    public function findByKey(string $key): ?Run
    {
        return $this->findByKeys([$key])->get($key);
    }

    /**
     * As `findByKey()`, for several keys at once, keyed by the key you passed (a key with no run is left out).
     *
     * @param  iterable<string>  $keys
     * @return Collection<string, Run>
     *
     * @api
     */
    public function findByKeys(iterable $keys): Collection
    {
        if ($this->name === '') {
            throw new InvalidArgumentException('Name the run (name()) before finding it by idempotency key.');
        }

        $initiator = $this->initiatorIdentity();
        if (! $this->isShared && $initiator === [null, null]) {
            return collect();
        }

        $hashes = [];
        foreach ($keys as $key) {
            $hashes[hash('sha256', serialize($this->isShared ? [$this->name, $key] : [$this->name, $key, ['initiator', ...$initiator]]))] = $key;
            // A key stored before 0.6.6 has no initiator in it: honoured only for the user who used it, as when starting.
            if (! $this->isShared) {
                $hashes[hash('sha256', serialize([$this->name, $key]))] ??= $key;
            }
        }
        if ($hashes === []) {
            return collect();
        }

        $legacy = $this->isShared ? [] : array_map(fn ($key) => hash('sha256', serialize([$this->name, $key])), array_values(array_unique($hashes)));

        $runs = Run::query()->whereIn('idempotency_key', array_map('strval', array_keys($hashes)))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get();

        $found = [];
        foreach ($runs as $run) {
            $key = $hashes[$run->idempotency_key] ?? null;
            if ($key === null) {
                continue;
            }
            $isLegacy = in_array($run->idempotency_key, $legacy, true);
            if ($isLegacy && ($run->initiator_type !== $initiator[0] || $run->initiator_id !== $initiator[1])) {
                continue;
            }
            // A current key wins over a legacy one for the same key.
            if (! isset($found[$key]) || ! $isLegacy) {
                $found[$key] = $run;
            }
        }

        return collect($found);
    }

    public function total(int $units): static
    {
        if ($units < 0) {
            throw new InvalidArgumentException('The total must not be negative.');
        }

        $this->units = $units;

        return $this;
    }

    public function staleAfter(int $seconds): static
    {
        if ($seconds <= 0) {
            throw new InvalidArgumentException('The stale interval must be positive.');
        }

        $this->staleSeconds = $seconds;

        return $this;
    }

    public function expiresAt(DateTimeInterface $time): static
    {
        $this->expiry = $time;

        return $this;
    }

    public function then(Closure $callback): static
    {
        $this->callbacks['then'][] = new SerializableClosure($callback);

        return $this;
    }

    public function catch(Closure $callback): static
    {
        $this->callbacks['catch'][] = new SerializableClosure($callback);

        return $this;
    }

    public function finally(Closure $callback): static
    {
        $this->callbacks['finally'][] = new SerializableClosure($callback);

        return $this;
    }

    public function dispatch(): Ticket
    {
        if ($this->progressOutput !== null) {
            throw new InvalidArgumentException('A progress bar needs the work in this process: use run() or dispatchSync().');
        }

        return $this->start(false);
    }

    /** The inbox category to notify under, or null for none; the config default applies to top-level runs only. */
    private function notifyCategory(bool $topLevel): ?string
    {
        $as = $this->notifyAs ?? ($topLevel && config()->boolean('docket.notifications.default', false));

        return match (true) {
            is_string($as) => $as,
            $as === true => config()->string('docket.notifications.category', 'runs'),
            default => null,
        };
    }

    /** @internal */
    public function retrying(Run $run): static
    {
        $this->retryOf = $run;
        $this->name = $run->name;
        $this->subject = $run->subject;
        $this->initiator = $run->initiator instanceof Authenticatable ? $run->initiator : null;
        $this->units = $run->total;
        $this->staleSeconds = $run->stale_after;
        $this->notifyAs = $run->notify ?? false;
        $serialized = $run->getAttribute('callbacks');
        if (is_string($serialized)) {
            /** @var array<string, list<SerializableClosure>> $callbacks */
            $callbacks = unserialize(base64_decode($serialized));
            $this->callbacks = $callbacks;
        }

        return $this;
    }

    public function detached(): static
    {
        $this->isDetached = true;

        return $this;
    }

    /**
     * Makes this child run required by its parent: if it fails, the parent fails too, with this child's error code and params
     * (plus `child`, the trail back to it). A child that isn't required (the default) leaves the parent to finish `partial`,
     * listing it under `failed_children`. Has no effect on a run without a parent, or a detached one.
     *
     * @api
     */
    public function required(bool $required = true): static
    {
        $this->isRequired = $required;

        return $this;
    }

    /**
     * Notifies the initiator in inertiaui/notifications' inbox when the run finishes: a success row (with Download when the
     * run has an output), or an error row with the reason and Retry. A cancelled run sends nothing. Pass a category to file
     * it under, `true` for the configured one, or `false` to opt out of `docket.notifications.default`. Without
     * inertiaui/notifications installed, it does nothing.
     *
     * @api
     */
    public function notify(string|bool $category = true): static
    {
        $this->notifyAs = $category;

        return $this;
    }

    /**
     * Draws a progress bar and the outcome counts in a console during `run()` or `dispatchSync()`.
     *
     * @api
     */
    public function withProgressBar(OutputInterface $output): static
    {
        $this->progressOutput = $output;

        return $this;
    }

    public function dispatchSync(): Ticket
    {
        return $this->start(true);
    }

    public function linkedTo(Run|Ticket|null $run): static
    {
        if ($run !== null) {
            $this->linkedFrom = $run->id;
        }

        return $this;
    }

    public function allowRepeat(): static
    {
        $this->repeatsAllowed = true;

        return $this;
    }

    public function run(string|Closure $name, ?Closure $callback = null): Ticket
    {
        if ($this->source !== 'options') {
            throw new InvalidArgumentException('Use dispatchSync() for a pending job, batch or chain.');
        }

        if ($name instanceof Closure) {
            $callback = $name;
            $name = $this->name;
        }

        if ($callback === null) {
            throw new InvalidArgumentException('An inline run requires a closure.');
        }

        $this->name = $name;

        return $this->start(true, $callback);
    }

    private function start(bool $sync, ?Closure $callback = null): Ticket
    {
        if ($callback === null && ($this->jobs === [] || in_array([], $this->jobs, true))) {
            throw new InvalidArgumentException('Dispatch requires at least one job.');
        }

        return $this->execute($sync, $callback);
    }

    protected function execute(bool $sync, ?Closure $callback): Ticket
    {
        $subjectKey = $this->subject?->getKey();
        $identity = [$this->name, $this->subject?->getMorphClass(), is_int($subjectKey) ? (string) $subjectKey : $subjectKey];
        // Fail closed: unless the run is shared, it belongs to its initiator, so one user never reuses another's run.
        if (! $this->isShared) {
            $identity[] = ['initiator', ...$this->initiatorIdentity()];
        }
        // A shared run without a scope keeps the key 0.1 stored, so runs started before an upgrade are still found.
        $unique = $this->isUnique ? hash('sha256', serialize($this->uniqueScope === [] ? $identity : [...$identity, $this->uniqueScope])) : null;
        // The same initiator rule as for unique(): an idempotency key is per user unless the run is shared.
        $key = $this->key === null ? null : hash('sha256', serialize($this->isShared ? [$this->name, $this->key] : [$this->name, $this->key, ['initiator', ...$this->initiatorIdentity()]]));

        // Nobody to attribute the run to (a guest, a command, a job, a webhook) and not shared: never reuse, start a fresh run.
        if (! $this->isShared && $this->initiatorIdentity() === [null, null]) {
            $unique = null;
            $key = null;
        }

        if ($existing = $this->existing($unique, $key)) {
            return $this->reuse($existing)->ticket();
        }

        $fingerprints = [];
        if ($callback !== null) {
            $fingerprints[app(Fingerprint::class)->inline($this->name, $callback)] = Closure::class;
        } else {
            foreach ($this->jobs as $group) {
                foreach (is_array($group) ? $group : [$group] as $job) {
                    $fingerprints[app(Fingerprint::class)->job($job)] = $job::class;
                }
            }
        }

        try {
            $run = (new Run)->getConnection()->transaction(function () use ($unique, $key, $callback, $sync, $fingerprints): Run {
                if ($key !== null) {
                    Run::query()->where('idempotency_key', $key)->where('expires_at', '<=', now())->update(['idempotency_key' => null]);
                }

                $run = new Run([
                    'name' => $this->name,
                    'status' => $callback === null ? RunStatus::Queued : RunStatus::Running,
                    'total' => $this->units ?? $this->declaredTotal(),
                    'total_explicit' => $this->units !== null,
                    'dispatch_sync' => $callback === null && $sync,
                    'detached' => $this->isDetached,
                    'required' => $this->isRequired,
                    'stale_after' => $this->staleSeconds ?? ($this->source === 'job' ? ($this->jobs[0]->timeout ?? null) : null) ?? config('docket.stale_after'),
                    'expires_at' => $this->expiry,
                    'unique_key' => $unique,
                    'idempotency_key' => $key,
                    'callbacks' => $this->callbacks === [] ? null : base64_encode(serialize($this->callbacks)),
                    'replay' => app(Dispatch\Replay::class)->encode($callback === null ? $this->source : 'job', $callback === null ? $this->jobs : [$callback]),
                    'retry_of_run_id' => $this->retryOf?->id,
                    'checkpoint' => $this->retryOf?->checkpoint,
                ]);
                $run->subject()->associate($this->subject);

                if ($this->initiator !== null && ! $this->initiator instanceof Model) {
                    throw new InvalidArgumentException('A run initiator must be an Eloquent model.');
                }

                $run->initiator()->associate($this->initiator);
                $parent = $this->linkedFrom === null && $this->retryOf === null ? app(CurrentRun::class)->current() : null;
                $run->parent_run_id = $parent?->id;
                $run->root_run_id = $parent === null ? null : ($parent->root_run_id ?? $parent->id);
                $run->linked_from_run_id = $this->linkedFrom;
                // Only an opted-in run writes the column, so an app that hasn't run its migration keeps working until it uses notify().
                if (($category = $this->notifyCategory($parent === null)) !== null) {
                    $run->notify = $category;
                }
                $run->save();
                if ($this->retryOf !== null) {
                    foreach ($this->retryOf->items()->succeeded()->lazyById() as $item) {
                        app(Reporting\Reporter::class)->settle($run, $item->key, ItemStatus::Succeeded, $item->result, $item->code, $item->params ?? [], $item->count);
                    }
                }
                foreach ($fingerprints as $fingerprint => $job) {
                    $run->getConnection()->table('docket_fingerprints')->insert([
                        'run_id' => $run->id, 'fingerprint' => $fingerprint,
                    ]);
                }
                app(RollUp::class)->changed(null, $run);

                return $run;
            }, 5);
        } catch (QueryException $exception) {
            $run = $this->existing($unique, $key);

            if ($run === null) {
                throw $exception;
            }

            return $this->reuse($run)->ticket();
        }

        $bar = $this->progressOutput === null ? null : app(Console\ProgressBars::class)->start($run, $this->progressOutput);

        try {
            app(Guard::class)->starting($run, $fingerprints, $this->repeatsAllowed);

            if ($callback !== null) {
                return app(InlineRunner::class)->execute($run, $callback);
            }

            $jobs = $this->jobs;
            $source = $this->source;
            app(Transactions::class)->dispatch($run->id, static fn () => app(Dispatcher::class)->enqueue($run, $source, $jobs, $sync));
        } catch (Throwable $exception) {
            app(CurrentRun::class)->failedChild($exception, $run);

            throw $exception;
        } finally {
            if ($bar !== null) {
                app(Console\ProgressBars::class)->finish($bar);
            }
        }

        return $run->refresh()->ticket();
    }

    private function existing(?string $unique, ?string $key): ?Run
    {
        if ($key !== null) {
            $run = Run::query()->where('idempotency_key', $key)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->first();

            if ($run !== null) {
                return $run;
            }

            // A key stored before 0.6.6 has no initiator in it: still honour it, but only for the user who used it.
            if (! $this->isShared && $this->key !== null) {
                [$type, $id] = $this->initiatorIdentity();
                $run = Run::query()->where('idempotency_key', hash('sha256', serialize([$this->name, $this->key])))
                    ->where('initiator_type', $type)->where('initiator_id', $id === null ? null : (string) $id)
                    ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->first();

                if ($run !== null) {
                    return $run;
                }
            }
        }

        if ($unique === null) {
            return null;
        }

        if ($this->uniqueScope !== []) {
            return Run::query()->unfinished()->where('unique_key', $unique)->first();
        }

        $query = Run::query()->unfinished()->named($this->name)
            ->where('subject_type', $this->subject?->getMorphClass())
            // subject_id is a string column: compare it as one, or PostgreSQL refuses `varchar = integer` for integer-keyed subjects.
            ->where('subject_id', $this->subjectKey());

        if (! $this->isShared) {
            [$type, $id] = $this->initiatorIdentity();
            $query->where('initiator_type', $type)->where('initiator_id', $id === null ? null : (string) $id);
        }

        return $query->first();
    }

    /** @return array{0: string|null, 1: string|null} */
    private function initiatorIdentity(): array
    {
        $id = $this->initiator?->getAuthIdentifier();

        return $this->initiator instanceof Model && (is_string($id) || is_int($id))
            ? [$this->initiator->getMorphClass(), (string) $id]
            : [null, null];
    }

    /** A shared run is handed over only to a viewer its `view` policy admits; anyone else gets an AuthorizationException. */
    private function reuse(Run $run): Run
    {
        // Fail closed: a signed-in initiator, or a guest during an HTTP request, must pass the policy. Only a console or queue process,
        // or a dispatch that declares itself system work, has no viewer to check.
        $unattended = $this->initiator === null && ($this->isSystem || app()->runningInConsole());

        if ($this->isShared && ! $unattended && Gate::forUser($this->initiator)->denies('view', $run)) {
            throw new AuthorizationException('This run belongs to someone else.');
        }

        return $run;
    }

    private function declaredTotal(): ?int
    {
        if ($this->source !== 'batch') {
            return null;
        }

        $keys = [];

        foreach ($this->jobs as $job) {
            $first = is_array($job) ? reset($job) : $job;

            if (is_object($first) && method_exists($first, 'docketKey')) {
                $keys[] = $first->docketKey();
            }
        }

        return $keys === [] ? null : count(array_unique($keys));
    }

    /** The subject's key as stored: subject_id is a string column, so an integer key is compared as its string. */
    private function subjectKey(): ?string
    {
        $key = $this->subject?->getKey();

        return is_int($key) || is_string($key) ? (string) $key : null;
    }
}
