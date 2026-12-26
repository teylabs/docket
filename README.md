# Docket: Run Anything, Keep the Record

[![Tests](https://img.shields.io/github/actions/workflow/status/teylabs/docket/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/teylabs/docket/actions/workflows/run-tests.yml)
[![Code Style](https://img.shields.io/github/actions/workflow/status/teylabs/docket/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/teylabs/docket/actions/workflows/fix-php-code-style-issues.yml)

> [!NOTE]
> Docket is released as 0.x, so its API can still change between minor versions; [docs/reference.md](docs/reference.md) tags every entry with the version it landed in.
> Released: runs, items and logs, queued and inline runs, JSON tickets, reporting from the work, run trees, loop protection, cancel and retry, pruning, testing fakes, the package JSON routes with tenant-scoped access, run outputs, a streamed mode over Server-Sent Events, and the Vue components (`useDocketRun`, `<DocketProgress>`, `<DocketRunModal>`, `<DocketRunDialog>`, `<DocketTree>`, the runs list), the console surfaces (`docket:watch` and `withProgressBar()`), and inbox notifications when a run finishes (`notify()`).

Docket wraps any piece of work in your Laravel app, from one statement to a queued import of a million rows, in a run: a durable record that it happened, with a ticket you can hand to a page, a console or an API client. Code running inside the work, down to a model observer, can report to the run as it goes. Long work usually means a spinner, a status column, a progress table and a polling endpoint written for each feature. With Docket, each one reads the same status, even after a reload, and can retry only the rows that failed.

```php
// app/Http/Controllers/ProfileController.php
use Tey\Docket\Facades\Docket;

public function update(UpdateProfileRequest $request, Profile $profile)
{
    Docket::run('profile.update', fn () => $profile->update($request->validated()));

    return back();
}
```

That one call leaves a run behind (who started it, when, how long it took and how it ended) and returns a ticket for it. Queue the work instead, and the same kind of ticket comes back at once while the work carries on:

```php
// app/Http/Controllers/ReportController.php
use App\Jobs\BuildReport;
use Tey\Docket\Facades\Docket;

public function store(Report $report)
{
    return Docket::job(new BuildReport($report))->about($report)->dispatch();
}
```

```json
HTTP/1.1 202 Accepted

{
  "schema_version": 1,
  "id": "01JA8Z3K6M2X9QH7T4V5B0N1CD",
  "token": "7hQ2mV9xL4pR8sT1wY6zB3nC5fG0jK2aDq",
  "name": "App\\Jobs\\BuildReport",
  "status": "queued",
  "revision": 1,
  "poll_after_ms": 2000,
  "links": {
    "poll": "https://example.test/docket/runs/7hQ2mV9xL4pR8sT1wY6zB3nC5fG0jK2aDq",
    "cancel": "https://example.test/docket/runs/7hQ2mV9xL4pR8sT1wY6zB3nC5fG0jK2aDq/cancel"
  }
}
```

> [!NOTE]
> Docket is pre-1.0. Minor releases may change the API until 1.0.

- **Wrap anything:** a closure run inline, a job, batch or chain on the queue, or a console command. [Sources and Watchers](#sources-and-watchers)
- **Report from anywhere inside:** `Docket::current()` reaches the active run from observers, services and listeners. [The Current Run](#the-current-run)
- **Track queued work** with the `Bus` calls you already know. [Dispatching Work](#dispatching-work)
- **One ticket, wherever it goes:** return it from a controller for a JSON response, or pass it as a prop to a page. [Where a Ticket Goes](#where-a-ticket-goes)
- **Report row-level outcomes** from inside the work, including failures, skips and a resumable checkpoint. [Reporting From the Work](#reporting-from-the-work)
- **Retry only what failed** in a new linked run that skips rows which already succeeded. [Cancelling and Retrying](#cancelling-and-retrying)
- **Show progress** in Vue or in the console, from one status format. [Showing Progress](#showing-progress)
- **Keep it private and tidy:** policy-checked reads, references instead of content, and runs that expire. [Authorization](#authorization), [Retention](#retention)

## Contents

- [Installation](#installation)
- [In 30 Seconds](#in-30-seconds)
- [Concepts](#concepts)
- [Sources and Watchers](#sources-and-watchers)
- [Nested Runs](#nested-runs)
- [Watching a Tree](#watching-a-tree)
- [Running Code Inline](#running-code-inline)
- [Dispatching Work](#dispatching-work)
- [Where a Ticket Goes](#where-a-ticket-goes)
- [Reporting From the Work](#reporting-from-the-work)
- [Reading Runs](#reading-runs)
- [Cancelling and Retrying](#cancelling-and-retrying)
- [Showing Progress](#showing-progress)
- [Console](#console)
- [Authorization](#authorization)
- [Retention](#retention)
- [Testing](#testing)
- [Before Production](#before-production)
- [Configuration](#configuration)
- [FAQ](#faq)

## Installation

Docket requires PHP 8.3+ and Laravel 12 or 13.

```bash
composer require tey/docket

php artisan vendor:publish --tag=docket-migrations
php artisan migrate
# -> creates docket_runs, docket_items, docket_logs, docket_work and docket_fingerprints
```

After upgrading Docket, run the same two commands to add any new migrations. Publishing copies only the migrations your app doesn't already have (it compares names without their dates), so it's safe to repeat. It reads only the top level of `database/migrations`, so keep Docket's copies there; copies moved into a subfolder or removed by `schema:dump --prune` are published again.

Inline runs need no queue. Queued runs work with any queue driver that runs jobs in the background, including `database`. See [Before Production](#before-production) for the scheduled command Docket needs.

## In 30 Seconds

Wrap any code in `Docket::run()`. It runs the closure right away, records the run and returns a ticket, just like a queued dispatch :

```php
// app/Http/Controllers/ProfileController.php
use Tey\Docket\Facades\Docket;
use Tey\Docket\Run;

public function update(UpdateProfileRequest $request, Profile $profile)
{
    Docket::about($profile)->run('profile.update', function (Run $run) use ($request, $profile) {
        $profile->update($request->validated());
        $run->log('profile.updated', ['fields' => count($request->validated())]);
    });

    return back();
}
```

With `HasRuns` on the model (shown next), `$profile->latestRun` is now a record of that update: its status, who started it, when it ran, its log, and a ticket you can show. If the closure throws, the run is recorded as failed and the exception carries on as usual.

Long work goes on the queue. Add `HasRuns` to the model the work is about:

```php
// app/Models/Upload.php
use Tey\Docket\HasRuns;

class Upload extends Model
{
    use HasRuns;
}
```

Dispatch the job with Docket instead of `dispatch()`:

```php
// app/Http/Controllers/UploadController.php
use App\Jobs\ImportRows;
use Tey\Docket\Facades\Docket;

public function store(StoreUploadRequest $request)
{
    $upload = $request->user()->uploads()->create([
        'path' => $request->file('file')->store('uploads'),
    ]);

    Docket::job(new ImportRows($upload))->about($upload)->dispatch();

    return to_route('uploads.show', $upload);
}
```

Report from the job with the `Docketable` trait:

```php
<?php

namespace App\Jobs;

use App\Models\Upload;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Tey\Docket\Docketable;

class ImportRows implements ShouldQueue
{
    use Docketable, Queueable;

    public function __construct(public Upload $upload) {}

    public function handle(): void
    {
        $run = $this->docket()->step('import');

        foreach ($run->track($this->upload->rows(), key: fn ($row) => "row:{$row->line}") as $key => $row) {
            if (! $row->isValid()) {
                $run->itemFailed($key, code: 'row.invalid');

                continue;
            }

            $this->upload->records()->create($row->attributes());
            // No call needed: a row the loop moves past without an outcome counts as succeeded.
        }
    }
}
```

Show it on the page:

```php
// app/Http/Controllers/UploadController.php
use Inertia\Inertia;

public function show(Upload $upload)
{
    return Inertia::render('Uploads/Show', [
        'upload' => $upload,
        'run' => $upload->latestRun?->ticket(),
    ]);
}
```

```vue
<!-- resources/js/pages/Uploads/Show.vue -->
<script setup lang="ts">
import { DocketProgress, useDocketRun, type DocketRun } from '@/docket'

const props = defineProps<{ run: DocketRun | null }>()
const { run } = useDocketRun(() => props.run)
</script>

<template>
  <DocketProgress :run="run" />
</template>
```

```text
import · 340 of 1,200 · 3 failed
```

The bar keeps updating until the run finishes, and it picks up where it was after a reload.

## Concepts

| Term | Meaning |
| --- | --- |
| Run | One tracked piece of work: a closure run inline, a queued job, batch, chain or closure, or a console command. A run is an Eloquent model, `Tey\Docket\Run`, and it stays after the work ends as the record that it happened. |
| Source | Where a run starts: `Docket::run()` or `Docket::job()`/`batch()`/`chain()`/`dispatch()`. |
| Current run | The run whose work is executing right now, from `Docket::current()`. Code deep inside the work reports to it without being passed the run. |
| Ticket | What `run()` and every dispatch return, and what `$run->ticket()` gives for any run: the run's id, token, name, status and links. Return it from a controller and it answers as JSON; pass it as a prop and a page gets the same fields (see [Where a Ticket Goes](#where-a-ticket-goes)). |
| Item | One unit of work inside a run, such as a row, page or record, with a stable key like `row:8`. Each item finishes as `succeeded`, `failed` or `skipped`. |
| Step | A label for the stage the run is in, such as `validate`. |
| Child run | A run started inside another run: a nested `Docket::run()`, or `Docket::job()` dispatched inside a run. It has its own status, logs and ticket, and rolls up into its parent. |
| Subject | The model the run is about, set with `->about($model)`. |
| Token | An unguessable string that finds a run again. It locates the run; it doesn't grant access. |

A run's status is one of `queued`, `running`, `succeeded`, `partial`, `failed` or `cancelled`. An inline run starts at `running`. A run that finishes with any failed or skipped items is `partial`. Progress counts work attempted, not work that succeeded, so `partial` at 100% is accurate.

## Sources and Watchers

Work enters Docket from any of these sources. Each one makes the same kind of run, so everything that reads runs works with all of them.

**Inline code.** `Docket::run()` runs a closure now, in this process, and returns a ticket. See [Running Code Inline](#running-code-inline).

```php
$ticket = Docket::run('report.build', fn (Run $run) => $builder->build($run));
```

**The queue.** `Docket::job()`, `batch()`, `chain()` and `dispatch()` mirror `Bus` and return a ticket at once. See [Dispatching Work](#dispatching-work).

```php
$ticket = Docket::job(new ImportRows($upload))->about($upload)->dispatch();
```

**Console commands.** Wrap a command's `handle()` in `Docket::run()`, with an optional progress bar. See [Console](#console).

```php
Docket::withProgressBar($this->output)->run('legacy.import', fn (Run $run) => $this->import($run));
```

Every run, from any source, can be followed by any of these **watchers**:

| Watcher | How | See |
| --- | --- | --- |
| A page | `<DocketProgress>`, `<DocketRunModal>` or `<DocketRunDialog>` in Vue, or `<DocketTree>` | [Showing Progress](#showing-progress) |
| An API client or agent | The ticket's JSON, then its `poll` link | [The Status Snapshot](#the-status-snapshot) |
| A terminal | `php artisan docket:watch {token or name}`, which shows the run's children too | [Console](#console), [Watching a Tree](#watching-a-tree) |
| Your code | `RunDispatched`, `ItemFinished` and `RunFinished` events, or Eloquent queries | [Events](#events), [Reading Runs](#reading-runs) |

## Nested Runs

A `Docket::run()` inside another run starts a **child run**. Runs form a tree: each child knows its parent and its root, has its own status, logs and ticket, and rolls up into its parent.

```php
Docket::run('catalog.sync', function (Run $run) {
    Docket::run('catalog.fetch', fn () => $this->fetch());         // a child run
    Docket::run('catalog.reconcile', fn () => $this->reconcile()); // another child run
});
```

A service that wraps its own work in `Docket::run()` is a run of its own when called directly, and a child when called from inside another run, without knowing its caller. Inside a queued job dispatched through Docket, a `Docket::run()` is a child of the job's run. A queued job dispatched with `Docket::job()` inside a run is a child too (see [From Inside a Run](#from-inside-a-run)). A plain `dispatch()` stays untracked.

`Docket::current()` is always the innermost run. Walk the tree with `$run->parent()`, `$run->root()` and `$run->children()`. Nesting is capped at 10 levels by default (`docket.max_depth`; `null` turns the cap off). See [Depth, Links and Continuation](#depth-links-and-continuation).

### Steps, Items and Child Runs

A **step** is a label for the phase one run is in. **Items** are many units of the same work inside one run, such as rows. A **child run** is a distinct piece of nested work, with its own status, logs and ticket. Use a step to say where a run is, items to count its rows, and child runs for work that should stand on its own.

### Roll-Up

- **Progress.** A parent's `done` and `total` are its own items plus each child's `done` and `total`. A child with no total counts as one unit: 0 of 1 while it runs, 1 of 1 once it finishes.
- **Running.** A parent stays `running` while any child is running, including queued children it dispatched, so `then`, `finally` and `RunFinished` wait for the whole tree. 
- **Partial.** A parent ends `partial` if any of its own items failed or were skipped, if a child ended `partial`, or if a child failed and the parent's code caught the exception.
- **Queued children.** A queued child's failure can't reach the parent's code, so it counts as handled: the parent ends `partial`, not `failed`.
- **Failed.** A parent ends `failed` if a child's exception went uncaught out of the parent's closure. Its error is `run.child_failed`, with the child's id in `error.params.child`.

### When a Child Fails

A child that throws is recorded as `failed`, and the exception is rethrown, like any run (see [Exceptions](#exceptions)). Catch it and the parent carries on, showing that child as failed; leave it and the parent fails too:

```php
Docket::run('catalog.sync', function (Run $run) {
    try {
        Docket::run('catalog.fetch', fn () => $this->fetch());
    } catch (FeedUnavailable) {
        // The child is failed; the parent carries on and will end partial.
    }

    Docket::run('catalog.reconcile', fn () => $this->reconcile()); // uncaught: the parent fails with run.child_failed
});
```

### Required Children

The parent decides whether a child's failure is fatal. Mark a child `required()` and its failure fails the parent, with the child's own error code and params plus `child` (the trail back to it), level by level:

```php
Docket::run('intake.email', function () use ($message) {
    Docket::required()->run('intake.read', fn () => $this->read($message));   // fatal: intake.email fails with its code
    Docket::job(new AttachFiles($message))->name('intake.attach')->dispatch(); // optional: intake.email ends partial
});
```

A child that isn't required (the default) leaves the parent to finish `partial`. `required` defaults to `false`, so children started before upgrading to 0.6.2, including ones in flight at deploy, count as optional. Either way the snapshot and the runs list carry `failed_children` (`id`, `name`, `label`, `required`, `code`, `reason`), and the `checklist` adds each failed optional child as a `skipped`, `required: false` item with its reason, so a checklist shows "done with problems" and stays complete. An uncaught exception from an inline child still fails the parent as before (`run.child_failed`), since the parent's own code stopped; mark the child required to roll its code up instead.

### Depth, Links and Continuation

A `Docket::run()` or `Docket::job()` that would go deeper than `docket.max_depth` throws `Tey\Docket\Exceptions\DepthExceeded` instead of starting. The attempt is recorded as a failed child with the code `run.depth_exceeded`, and it rolls up like any child failure: handled if you catch it, and otherwise the parent fails with `run.child_failed`. The cap fails fast; it never leaves anything waiting.

When nested work genuinely needs to start fresh, link it rather than nest it. `->linkedTo($run)` starts a new top-level run at depth 0 that points back at the original:

```php
Docket::job(new ReconcileArchive($archive))
    ->linkedTo(Docket::current())
    ->dispatch();
```

The original lists it under `$run->linked()`, and its snapshot links to it, but a linked run never holds the original open and never counts in its roll-up. The new run has its own tree, its own depth and its own ticket. `$linked->linkedFrom()` leads back.

Continuing the same work is not nesting. A job that pages through an external API, or works through a long list in slices, should add the next slice to its own run, which keeps the same run and the same depth:

```php
public function handle(Client $client): void
{
    $run = $this->docket();
    $page = $client->profiles(page: $this->page);

    foreach ($run->track($page->items, key: fn ($p) => "profile:{$p->id}") as $profile) {
        $this->sync($profile);
    }

    if ($page->hasMore()) {
        $run->add(new SyncProfiles($this->page + 1)); // same run, same depth: never a child
    }
}
```

The rule: **continuing the same work → `$run->add()`; distinct nested work → a child; unrelated follow-up work → `->linkedTo()`.**

### Repeated Work

The depth cap can't catch a loop that never nests. A paged sync stuck on the same cursor keeps adding "the next page" to its own run, at depth 1, forever. So Docket fingerprints every unit of work it starts inside a run and fails a branch the moment it repeats exactly.

A unit's fingerprint is its `docketKey()` when the job defines one. Otherwise it is the job class plus a stable hash of its serialized input: models hash by class and key, associative arrays hash with their keys sorted, and lists keep their order. A `Docket::run()` child is fingerprinted by its name and the file and line of its closure.

- **Continuation.** If `$run->add($job)` adds a fingerprint the run has already added, the add throws `Tey\Docket\Exceptions\LoopDetected`, the run fails with `run.loop_detected`, and nothing more is queued.
- **Recursion.** If a child (a nested `run()` or a `Docket::job()` inside a run) has the same fingerprint as any of its ancestors, the child is recorded failed with `run.loop_detected` and rolls up like any child failure: handled if caught, and otherwise the parent fails with `run.child_failed`.
- `error.params` names the job class and the run or continuation it repeats. Docket fires `LoopDetected` and reports the exception to your exception handler, so your error tracker alerts.

```text
 profiles.sync    failed   loop detected: SyncProfiles repeats continuation #2 (same input)
```

`docket:watch` and `<DocketTree>` flag the failed branch in red.

When identical work really should run again inside the same run, such as a deliberate second pass over the same input, say so: `$run->add($job, allowRepeat: true)` or `Docket::job($job)->allowRepeat()->dispatch()`. Prefer giving the work a distinguishing input, such as a pass number or cursor, so that real loops are still caught. A `retry()` is never a repeat: it is a new top-level run (`retry_of_run_id`) with its own history. Neither is `$this->release()`, which is another attempt of the same job.

Warn-only signals for loops that aren't exact repeats (many continuations without `done` moving, or runaway growth in a run's children or items) are on the backlog and not scheduled ([#15](https://github.com/teylabs/docket/issues/15)).

### Dockets Never Hang

- A parent waits only for its own non-detached children, never for linked runs.
- A child that dies silently (a killed worker, a lost job) is failed as `run.stalled` once `staleAfter` passes, so its parent finishes. Reading the parent (its poll routes, `Docket::find()`) checks its children, at most once a minute; `docket:prune` catches the rest.
- The depth cap fails fast with `run.depth_exceeded` instead of creating more runs.
- An exact repeat of work, by continuation or recursion, fails fast with `run.loop_detected`.
- Linked and detached runs never hold anything open.

Schedule `docket:prune` weekly as a backstop for runs nobody reads (see [Retention](#retention) and [Before Production](#before-production)).

### Tickets in a Tree

Every run in the tree has its own ticket: `run()` returns the child's ticket, and `$child->ticket()` works for any stored child. The root's snapshot summarizes its children (`children.total`, `running`, `succeeded`, `partial`, `failed`) and links to a page of their tickets. It never includes a child's content. So one ticket at the top is enough to show the whole tree's progress.

## Watching a Tree

A root run can start many children that each go at their own pace. Here, a root dispatches 10 queued jobs, and each one becomes a child run with its own progress:

```php
// app/Console/Commands/RebuildShards.php, handle()
$ticket = Docket::run('shards.rebuild', function (Run $run) {
    foreach (range(1, 10) as $shard) {
        Docket::job(new RebuildShard($shard))->name("shard.{$shard}")->dispatch();
    }
});
```

The closure returns at once, and the root stays `running` until all 10 children finish (see [Roll-Up](#roll-up)). The same works from a queued root job.

### A Generic Loop

Every run has the same shape, so one loop reports on any tree with no code per job type:

```php
$root = $ticket->run();

foreach ($root->children as $child) {
    echo "{$child->name}  {$child->status->value}  {$child->progress}\n";

    foreach ($child->logs()->latest()->limit(5)->get() as $entry) {
        echo "  {$entry->code}\n";
    }
}
```

`$run->progress` prints as `620 of 1,000 (62%)`. `logs()` reads the activity log; `log()` writes to it. For deeper trees, `$root->descendants()` returns every run below the root, and `$root->tree($user)` returns the whole tree as nested arrays, keeping only the runs `$user` may view.

### In the Console

`docket:watch` prints the tree live: the root line with its roll-up, then one line per child with its status, progress and latest log entry:

```bash
php artisan docket:watch shards.rebuild
```

```text
 shards.rebuild  running    5,720 of 10,000 (57%)     children 10 · 6 running · 3 succeeded · 1 failed
 ├ shard.1       succeeded  1,000 of 1,000 (100%)     shard.indexed
 ├ shard.2       succeeded  1,000 of 1,000 (100%)     shard.indexed
 ├ shard.3       succeeded  1,000 of 1,000 (100%)     shard.indexed
 ├ shard.4       failed     410 of 1,000 (41%)        run.failed
 ├ shard.5       running    820 of 1,000 (82%)        rows.staged
 ├ shard.6       running    640 of 1,000 (64%)        rows.staged
 ├ shard.7       running    500 of 1,000 (50%)        rows.staged
 ├ shard.8       running    300 of 1,000 (30%)        rows.staged
 ├ shard.9       running    50 of 1,000 (5%)          shard.started
 └ shard.10      queued     0 of 1,000 (0%)
```

It redraws in place every second (`--interval`) until the root finishes, and leaves the final tree on screen. Pass `--depth=2` to show grandchildren, or `--depth=0` for the root alone. Without a terminal, as in a deploy log, it prints a new frame only when something changed. It exits with `1` when the run failed or was cancelled, so a script can stop on it. The console is the operator's own, so it shows every child, without a viewer's policy.

### In Vue

`<DocketTree>` shows the root's progress bar with a live list of its children underneath, in Vue:

```vue
<!-- resources/js/pages/Shards/Show.vue -->
<script setup lang="ts">
import { DocketTree, useDocketRun, type DocketRun } from '@/docket'

const props = defineProps<{ run: DocketRun | null }>()
const { run } = useDocketRun(() => props.run)
</script>

<template>
  <DocketTree :run="run" />
</template>
```

```text
shards.rebuild · 5,720 of 10,000 · 1 failed
[▓▓▓▓▓▓▓▓▓▓▓▓▓▓░░░░░░░░░░] 57%

  ✓ shard.1    done                     shard.indexed
  ✓ shard.2    done                     shard.indexed
  ✓ shard.3    done                     shard.indexed
  ✕ shard.4    failed at 41%            run.failed
  ● shard.5    [▓▓▓▓▓▓▓▓░░] 82%         rows.staged
  ● shard.6    [▓▓▓▓▓▓░░░░] 64%         rows.staged
  ● shard.7    [▓▓▓▓▓░░░░░] 50%         rows.staged
  ● shard.8    [▓▓▓░░░░░░░] 30%         rows.staged
  ● shard.9    [░░░░░░░░░░] 5%          shard.started
  ○ shard.10   queued
```

It reads the root's `links.children` page, which lists each child's status, progress and latest log entry in one request, and reads it again whenever the root's revision changes. A child's status or progress bumps its parent's revision, so following the root with `useDocketRun` keeps the rows live with no timer of their own. A detached child's progress doesn't roll up, so its row moves only when its status changes. The tree shows the first 100 children the viewer may view, then "First 100 of N". Pass `names` and `logs` to word child names and log codes, or replace each row through the `child` slot. `useDocketChildren` and `childState` are exported for your own layout. `<DocketTree>` is its own component rather than a `children` option on `<DocketProgress>`: `<DocketProgress>` stays one bar and one request that is safe on any page, while the tree makes the extra children request only where you place it, and its row list is a separate file you can restyle or delete.

### What Watchers Can See

Every read is policy-checked: the children page and `tree()` include only the children the viewer may `view`, and the root's `children` counts are the only trace of the rest. Child logs are never part of a ticket's serialized form. Watchers fetch them, paginated, through `links.children` and each child's `links.logs`.

## Running Code Inline

`Docket::run()` takes a name and a closure. The closure receives the `Run` and runs at once, and `run()` returns the run's ticket:

```php
use Tey\Docket\Facades\Docket;
use Tey\Docket\Run;

$ticket = Docket::run('cache.warm', function (Run $run) {
    $run->step('products');

    return Cache::warmProducts();
});

$count = $ticket->result(); // what the closure returned
```

The name is optional: `Docket::run(fn () => ...)` is named `closure`, like a queued closure. To set options, start from the facade and finish with `run()`. Every option from [Options](#options) applies, plus `withProgressBar()`:

```php
Docket::about($profile)->by($user)->expiresAt(now()->addYear())->run('profile.update', fn () => $profile->update($attributes));
```

The run's records are written on Docket's own database connection, so they are there even if your code's transaction rolls back (see [Inline Runs Inside a Transaction](#inline-runs-inside-a-transaction)).

### What `run()` Returns

`run()` returns a `Ticket`, the same as `dispatch()`, so every source hands back one type. By the time `run()` returns, the work is done, so the ticket's status is final (or `running` inside an open transaction, see below). Return it from an API controller and the client gets `200` with the ticket JSON:

```php
// app/Http/Controllers/Api/ExportController.php
public function store(Export $export)
{
    return Docket::about($export)->run('export.build', fn () => $export->build());
}
```

The closure's return value is one call away with `$ticket->result()`:

```php
$path = Docket::run('export.build', fn () => $export->build())->result();
```

`result()` exists only in the process that ran the work. It is held on that ticket object and is never serialized or stored: it isn't in the ticket's JSON, a page prop or a queued payload. On a queued dispatch's ticket, `result()` throws `ResultNotAvailable`, because queued work finishes later; read `$ticket->run()->result` once it has finished. To keep a result with the run, record a reference with `$run->result($fileId)` as usual, never the content itself.

### Exceptions

Any exception thrown by the closure marks the run `failed` with the code `run.exception`, logs the exception's class name (never its message, which may hold content), and is then rethrown unchanged. Your exception handler sees it exactly as it would without Docket.

To fail with a code your users can read, call `$run->fail('area.reason')`. Inside `run()`, `fail()` throws `Tey\Docket\Exceptions\RunFailed`, which `run()` records with your code and rethrows:

```php
Docket::run('file.convert', function (Run $run) use ($file) {
    if (! $converter->supports($file)) {
        $run->fail('file.unsupported');
    }

    $converter->convert($file);
});
```

### Inline Runs Inside a Transaction

When `run()` finishes inside an open database transaction, the run stays `running` until the transaction commits, then becomes `succeeded`. If the transaction rolls back, the run is marked `failed` with `run.rolled_back`. Either way the record survives, because Docket writes on its own connection (`docket.connection`).

SQLite permits only one writer: reporting through the default separate connection while an application write transaction is open can deadlock or fail with `database is locked`. Commit application writes before reporting, or use a separate Docket database. See the [transaction-coupled queue recipe](docs/reference.md#transaction-coupled-database-queues).

### The Current Run

`Docket::current()` returns the innermost run whose work is executing right now, or `null` when there is none. It is set while a `Docket::run()` closure executes and while a `Docketable` job handles. Code deep inside the work can report without being passed the run:

```php
// app/Observers/ProfileObserver.php
use App\Models\Profile;
use Tey\Docket\Facades\Docket;

class ProfileObserver
{
    public function saved(Profile $profile): void
    {
        Docket::current()?->log('record.saved', ['id' => $profile->id]);
    }
}
```

Saved inside a run, the profile adds a log entry to that run. Saved anywhere else, `current()` is `null` and nothing happens, so the observer is safe everywhere.

The current run never leaks. It is scoped to the work: it is cleared when the closure returns or throws, and when the job finishes or fails, and it is reset between requests and between jobs, including under Octane and in long-running queue workers. Docket keeps a stack: a child run pushes onto it and pops when it finishes, even when it throws, so the parent is current again. The current run never crosses the queue by itself either (see [From Inside a Run](#from-inside-a-run)).

### Long-Running Processes

Docket is built to stay flat in queue workers, Horizon and Octane:

- **The stack always unwinds.** `run()` pops its run in a `finally`, on every exit path, exceptions included.
- **Nothing carries over between jobs or requests.** The stack is reset on `JobProcessed`, `JobFailed` and `JobExceptionOccurred`, and on Octane's request, task and tick boundaries, so no run is current in the next unit of work.
- **No static per-run state.** Runs, tickets and in-process results are never cached in static properties or singletons that outlive their work. A ticket's `result()` lives on that ticket object only, and is freed with it.
- **Roll-up is bounded.** A progress update writes the run itself plus one counter update per ancestor, so its cost is O(depth). The depth cap (`docket.max_depth`, 10 by default) bounds it. Ancestor counters change with atomic increments, without holding row locks across children.

The 0.1 hygiene suite covers these boundaries, 1,000 jobs on one worker after warm-up, and query counts at depths 1, 5 and 10. Tree reads batch-load the latest logs; ancestor recursion checks use one fingerprint lookup for all ancestors.

## Dispatching Work

`Docket` mirrors `Bus`. Each call returns a pending run; `dispatch()` saves the run, queues the work and returns a ticket.

```php
use Tey\Docket\Facades\Docket;

$ticket = Docket::job(new ImportRows($upload))->dispatch();

$ticket = Docket::batch($units->map(fn ($unit) => new BuildUnit($unit)))->name('units.build')->dispatch();

$ticket = Docket::chain([new BuildFile($export), new UploadFile($export)])->name('export.deliver')->dispatch();

$ticket = Docket::dispatch(new ImportRows($upload)); // shortcut for job(...)->dispatch()
```

A batch can hold chains as well as jobs. A chain inside a batch counts as one item, keyed by its first job (see [Jobs That Are Items](#jobs-that-are-items)).

### Closures

```php
$ticket = Docket::job(function (Run $run) {
    $run->step('warm')->result(Cache::warm());
})->name('cache.warm')->dispatch();
```

A closure run is named `closure` unless you name it. Every run has its own token whatever its name, so the ticket always finds it. Name closures you'll want to query again.

### Naming

A job's run is named after the job class, such as `App\Jobs\ImportRows`. Use `->name()` for a stable name that survives a class rename, or for runs you query by name:

```php
Docket::job(new ExportList($filters))->name('list.export')->dispatch();
```

The name appears in the ticket's JSON. Set one for runs you return to API clients if you'd rather not expose a class name.

### Options

```php
$ticket = Docket::job(new ImportRows($upload))
    ->about($upload)                       // the subject: $upload->runs, $upload->latestRun
    ->by($user)                            // who started it; defaults to the signed-in user, null in the scheduler
    ->name('rows.import')
    ->unique()                             // an unfinished run with the same name and subject is returned instead
    ->idempotencyKey($request->header('Idempotency-Key')) // the same name and key return the same run until it expires
    ->total(500)                           // expected units, when known up front
    ->staleAfter(300)                      // fail as run.stalled after 300 seconds without a report
    ->expiresAt(now()->addDay())           // delete the run and its items after this time
    ->dispatch();
```

| Option | Default |
| --- | --- |
| `about($model)` | none |
| `by($user)` | the authenticated user; `null` in queues and the scheduler |
| `name($name)` | the job class, or `closure` for a closure |
| `unique()` | off. It matches on name and subject, so name any closure you make unique. |
| `idempotencyKey($key)` | none |
| `total($units)` | the number of items declared up front |
| `staleAfter($seconds)` | the job's `$timeout`, else `docket.stale_after` |
| `expiresAt($time)` | `docket.ttl` after the run finishes |

### Callbacks

```php
Docket::job(new ExportList($filters))
    ->then(fn (Run $run) => $run->initiator->notify(new ExportReady($run)))      // succeeded
    ->catch(fn (Run $run) => $run->initiator->notify(new ExportFailed($run)))    // failed
    ->finally(fn (Run $run) => Storage::delete($run->checkpoint()))              // any finish
    ->dispatch();
```

`then` runs when the run succeeds. `catch` runs once, when the run ends as failed (including `run.stalled`). `finally` runs on any finish: succeeded, partial, failed or cancelled.

Synchronize your application's failed status in `catch()`, not only in the job's `failed()` hook. If `$run->add()` cannot enqueue work, Docket fails the run and skips later deliveries; those skipped jobs do not run their `failed()` hooks. See the [database queue recipe](docs/reference.md#transaction-coupled-database-queues) for cleanup.

> [!NOTE]
> `catch` differs from `Bus::batch()->catch()`, which runs on the first failed job. Docket's `catch` runs only when the whole run has failed.

### Returning a Ticket

A ticket is a response. Return it from a controller, and the request gets `202 Accepted` with the ticket's JSON (`200` once the run has finished) and a `Location` header pointing at the poll link. A ticket always answers with JSON, including for a form post:

```php
// app/Http/Controllers/Api/ImportController.php
public function store(Request $request)
{
    $upload = $request->user()->uploads()->create(['path' => $request->file('file')->store('uploads')]);

    return Docket::job(new ImportRows($upload))
        ->about($upload)
        ->idempotencyKey($request->header('Idempotency-Key'))
        ->dispatch();
}
```

The JSON is shown at the top of this README. A ticket carries the status at the moment it was made. Read the poll link for current progress.

Docket accepts no job class from the request: each route that dispatches is your own controller, so your routes are the allowlist of work a client or agent can start.

### Inside a Transaction

`dispatch()` inside `DB::transaction()` writes the run at once, on Docket's own connection, and queues the job after commit. If the transaction rolls back, the job is never queued and the run is marked `failed` with `run.rolled_back`, so the ticket still finds a record of what happened.

### From Inside a Run

A queued job dispatched with `Docket::job()` inside a run is a child run: linked to the current run, counted in its roll-up, and listed in its children:

```php
Docket::run('nightly.sync', function (Run $run) {
    $this->pullChanges();

    Docket::job(new RebuildSearchIndex)->dispatch(); // a child run
});
```

To make a queued job part of the current run instead, add it: `$run->add(new RebuildSearchIndex)`. An inline run with added jobs or queued children stays `running` after the closure returns, until they finish. To start a queued child the parent shouldn't wait for, dispatch it with `->detached()`: it is still linked and listed, but it doesn't hold the parent open or count in its status. A plain `dispatch()` stays untracked, as everywhere else: the current run never crosses the queue by itself.

## Where a Ticket Goes

The same ticket works wherever you put it:

| Where you put it | Interface | What you get |
| --- | --- | --- |
| Returned from a controller (API, agent or form post) | `Responsable` | `202` with the ticket JSON (`200` once finished) and a `Location` header pointing at the poll link. |
| An Inertia prop | `JsonSerializable`, `Arrayable` | The ticket fields: exactly what `useDocketRun()` and `<DocketProgress>` take. |
| Arrays, logs, queued jobs and events | `Arrayable` | The ticket fields, with the read token only. |

```php
// app/Http/Controllers/UploadController.php
public function show(Upload $upload)
{
    return Inertia::render('Uploads/Show', ['run' => $upload->latestRun?->ticket()]);
}
```

Every form carries the read token only. See [What a Ticket Contains](#what-a-ticket-contains).

## Reporting From the Work

Every reporting call below works the same in any source. Reach the run in whichever way is closest:

- inside `Docket::run()`, the closure's `Run $run` argument;
- in a queued job, the `Docketable` trait's `$this->docket()`. Like `$this->batch()`, it returns `null` when the job wasn't dispatched through Docket;
- anywhere else inside the work, `Docket::current()` (see [The Current Run](#the-current-run)).

### Tracking Items

`track()` declares items, gives each a key, and handles the loop's bookkeeping:

```php
// app/Jobs/ImportRows.php, handle()
$run = $this->docket()->step('validate');

foreach ($run->track($this->upload->rows(), key: fn ($row) => "row:{$row->line}") as $key => $row) {
    if ($row->isDuplicate()) {
        $run->itemSkipped($key, code: 'row.duplicate');

        continue;
    }

    $this->upload->records()->create($row->attributes());
}
```

For each item, `track()`:

- skips it if it already succeeded, in this run or in the run this one retries;
- checks for cancellation before yielding it;
- records success when the loop moves on, unless the body recorded an outcome.

A `break` leaves the current item unsettled.

To declare items you'll settle later, pass their keys: `$run->track(['step:build', 'step:deploy'])`.

### Recording Outcomes

```php
$run->itemSucceeded('row:9', code: 'created');           // a code on success groups summaries: created, updated
$run->itemFailed('row:10', code: 'row.invalid');
$run->itemSkipped('row:11', code: 'row.duplicate');
$run->itemSucceeded('part:3', result: $partId, count: 50); // count: how many units of the total this item stands for
```

Each item counts once, however often it is reported. Codes are short machine strings like `row.invalid`. Your UI turns them into words.

### Jobs That Are Items

In a batch, a job that defines `docketKey()` is itself an item. It succeeds when the job completes and fails when the job fails for the last time:

```php
// app/Jobs/BuildUnit.php
public function docketKey(): string
{
    return "unit:{$this->unit->id}";
}

public function handle(Builder $builder): void
{
    if ($this->unit->isLocked()) {
        $this->docket()->itemSkipped(code: 'unit.locked'); // the key defaults to this job's

        return;
    }

    $builder->build($this->unit);
}
```

A keyed job's failure fails only its item. Any other job's final failure fails the whole run: remaining work is cancelled, and finished items keep their results.

### Total, Step, Log and Result

```php
$run->total($count);                       // set or correct the expected units
$run->step('stitch');                      // the label the UI shows
$run->log('rows.staged', ['count' => 500]); // a code and scalar params, for the run's activity log
$run->result($fileId);                     // the run's output, as a reference
```

Declare named steps up front when the UI should list them before they start:

```php
$run->steps(['prepare' => 'Preparing data', 'render' => 'Rendering PDF', 'save' => 'Saving']);
$run->step('prepare');                     // active; later steps are pending
$run->step('render');                      // prepare is now done
```

The snapshot then carries `steps: [{key, label, status}]`, each `pending`, `active`, `done` or `failed`, in both polling and streamed mode. Advancing a step marks every step before it done; a run that succeeds marks them all done; a run that fails, finishes partial or is cancelled marks its current step `failed` with the error code as `error`. Runs that declare no steps have `steps: []`. Run `php artisan vendor:publish --tag=docket-migrations` and migrate to add the `steps` column when upgrading from 0.4.

Without `total()`, the total is the number of items declared up front: keyed jobs in a batch, and items passed to `track()` as an array or collection. A lazy collection declares items as it reaches them, so call `total()` when you know the count. Until there is a total, progress is indeterminate rather than 0%.

> [!WARNING]
> Codes, log params and results are stored as given, and anyone who can view the run can read them. Record row numbers and ids, never row values, file text, personal data, secrets or exception messages.

### Checkpoints

A checkpoint is a small resumable position. A retry inherits it:

```php
// app/Jobs/ExportRange.php, handle()
$run = $this->docket()->step('export');
$from = $run->checkpoint() ?? 0;

foreach ($this->range->query()->where('id', '>', $from)->lazyById(500)->chunk(500) as $chunk) {
    $run->itemSucceeded("part:{$chunk->last()->id}", result: $this->writePart($chunk), count: $chunk->count());
    $run->checkpoint($chunk->last()->id);
}
```

### Adding Work

A running job can add more jobs to its own run. Keys that already succeeded are skipped:

```php
// app/Jobs/ExtractRows.php, handle()
$run = $this->docket()->step('extract');
$count = $this->upload->stageRows();

$run->step('validate')->total($count);
$run->add($this->upload->stagedIds()->chunk(100)->map(fn ($ids) => new ValidateRows($this->upload, $ids)));
```

### Failing a Run

`fail()` ends the run as `failed` with a code your users can read:

```php
if (! $reader->supports($this->upload)) {
    return $this->docket()->fail('file.unsupported');
}
```

In a queued job, `fail()` ends the job without a retry. Inside `Docket::run()`, it throws `RunFailed`, which `run()` records and rethrows (see [Exceptions](#exceptions)).

An uncaught exception after a queued job's last try fails the run with `run.failed`; an exception out of `Docket::run()` fails it with `run.exception`. A run that stops reporting for longer than `staleAfter()` fails with `run.stalled`. Docket reserves the `run.` prefix.

### Cancellation

`track()` checks for cancellation before each item. Outside `track()`, check at your own safe points:

```php
$run->throwIfCancelled();
```

## Reading Runs

A run is an Eloquent model:

```php
use Tey\Docket\Facades\Docket;
use Tey\Docket\Run;

$run = Docket::find($token);                // or $ticket->run()

$upload->latestRun;
$upload->runs()->named('rows.import')->latest()->get();
Run::named('units.build')->unfinished()->latest()->first();

$run->status;                               // Tey\Docket\RunStatus
$run->succeeded();                          // also finished(), partial(), failed(), cancelled()
$run->subject;                              // the model from about()
$run->initiator;                            // the user from by()
$run->result;                               // the reference from result()
$run->results();                            // item results, keyed by item key
$run->items()->failed()->cursorPaginate(50);
```

`Docket::find()` doesn't check access. Authorize in your own routes: `Gate::authorize('view', $run)`.

### The Status Snapshot

A run serializes to its status snapshot, never to its table columns:

```php
return response()->json($run);
```

```json
{
  "schema_version": 1,
  "id": "01JA8Z3K6M2X9QH7T4V5B0N1CD",
  "token": "7hQ2mV9xL4pR8sT1wY6zB3nC5fG0jK2aDq",
  "name": "rows.import",
  "status": "running",
  "revision": 42,
  "step": "validate",
  "progress": { "done": 340, "total": 1200, "percent": 28 },
  "counts": { "processed": 340, "succeeded": 337, "failed": 3, "skipped": 0 },
  "error": null,
  "result": null,
  "partial": [],
  "cancel_requested": false,
  "parent_run_id": null,
  "root_run_id": null,
  "retry_of_run_id": null,
  "children": { "total": 0, "running": 0, "succeeded": 0, "partial": 0, "failed": 0 },
  "created_at": "2026-10-13T14:02:11Z",
  "finished_at": null,
  "expires_at": null,
  "poll_after_ms": 2000,
  "links": {
    "poll": "https://example.test/docket/runs/7hQ2mV9xL4pR8sT1wY6zB3nC5fG0jK2aDq",
    "items": "https://example.test/docket/runs/7hQ2mV9xL4pR8sT1wY6zB3nC5fG0jK2aDq/items",
    "logs": "https://example.test/docket/runs/7hQ2mV9xL4pR8sT1wY6zB3nC5fG0jK2aDq/logs",
    "cancel": "https://example.test/docket/runs/7hQ2mV9xL4pR8sT1wY6zB3nC5fG0jK2aDq/cancel"
  }
}
```

Every field is described in [docs/json.md](docs/json.md).

### From a Stored Run to a Ticket

`$run->ticket()` turns any stored run back into a ticket, the same shape `dispatch()` returns. Use it for page props and list rows:

```php
return Inertia::render('Uploads/Index', [
    'uploads' => $request->user()->uploads()->with('latestRun')->latest()->paginate()
        ->through(fn (Upload $upload) => [
            'id' => $upload->id,
            'path' => $upload->path,
            'run' => $upload->latestRun?->ticket(),
        ]),
]);
```

### Package Routes

Tickets and snapshots link to routes that Docket registers. Each route runs your `Run` policy (see [Authorization](#authorization)):

| Route | Ability | Returns |
| --- | --- | --- |
| `GET /docket/runs/{token}` | `view` | the snapshot |
| `GET /docket/runs/{token}/stream` | `view` | the snapshot as Server-Sent Events (see [Streamed Mode](#streamed-mode)) |
| `GET /docket/runs/{token}/items?status=failed` | `view` | cursor-paginated items |
| `GET /docket/runs/{token}/logs` | `view` | cursor-paginated logs |
| `GET /docket/runs/{token}/children` | `view` | cursor-paginated child tickets, each with progress and latest log (each child also checked) |
| `POST /docket/runs/{token}/cancel` | `cancel` | the snapshot |
| `POST /docket/runs/{token}/retry` | `retry` | a ticket for the new run, `202` |

### Events

| Event | Fired when |
| --- | --- |
| `Tey\Docket\Events\RunDispatched` | a run is saved and its work queued |
| `Tey\Docket\Events\ItemFinished` | an item succeeds, fails or is skipped |
| `Tey\Docket\Events\RunFinished` | a run reaches a final status (`$event->run->status`) |
| `Tey\Docket\Events\RunExpiring` | `docket:prune` is about to delete an expired run |
| `Tey\Docket\Events\LoopDetected` | a branch failed because its work repeated exactly (`$event->run`, `$event->repeats`) |

Each event has a stable `$event->id`, and delivery is at least once. Deduplicate on that id in anything that charges or counts.

### Notifying the Initiator

With [inertiaui/notifications](https://github.com/inertiaui/notifications) installed, a run can tell the person who started it that it finished, in their inbox and as a toast:

```php
Docket::job(new BuildReport($report))->about($report)->notify()->dispatch();
```

A succeeded run sends a success row with a Download action when it has an output. A failed or partial run sends an error row with the failure reason and, when the initiator may retry it, a Retry action. A cancelled run sends nothing. The row is sent once per run, even when a worker handles the finish twice, and only after the completion callbacks and `RunFinished` listeners, so an output they record is included.

Pass a category, `notify('reports')`, to file it somewhere other than `docket.notifications.category` (default `runs`). Set `docket.notifications.default` to `true` to notify for every top-level run; a run opts out with `notify(false)`. Children never notify under the default. The initiator needs Laravel's `Notifiable` trait. To link the row to the run's subject, or file it under a tenant, adjust the message:

```php
Docket::notifyUsing(fn (InboxMessage $message, Run $run) => $message->url(route('reports.show', $run->subject_id)));
```

Without inertiaui/notifications, `notify()` does nothing. In tests, `Notification::fake()` and `assertSentTo($user, Tey\Docket\Notifications\RunNotification::class)` work as usual.

## Cancelling and Retrying

```php
$run->cancel();
```

Cancelling is cooperative and safe to repeat. The run shows `cancel_requested` until the work reaches its next check, then finishes as `cancelled`. Work already done isn't undone. Cancelling a run also cancels its Laravel batch.

```php
$ticket = $run->retry()->dispatch();
```

`retry()` returns a pending run for a new run linked to the old one (`retry_of_run_id`). It re-runs the same work, skips items that already succeeded and inherits the checkpoint. This one call covers both "retry the failed rows" and "continue after a crash". Because retried work runs again, keep side effects safe to repeat.

## Showing Progress

Every surface reads the same snapshot.

### Vue and Inertia

**On tey/kit, or drawing your own run UI?** Draw it with a kit or Bakery recipe that imports Docket's composables and helpers from `@/docket`, and publish only those with `--tag=docket-js` (from 0.11.8). That tag writes the TypeScript files and an `index.ts` without the components, so your app holds no copy of Docket's unstyled components. If you published `--tag=docket-vue` before, delete `resources/js/docket/*.vue` and republish with `php artisan vendor:publish --tag=docket-js --force`. The kit-drawn set that `--tag=docket-kit` published was removed in 0.11; a copy an app already published keeps working until the app replaces it.

Publish the components into your app, then import them from `@/docket`:

```bash
php artisan vendor:publish --tag=docket-vue
# -> resources/js/docket: useDocketRun, useDocketRuns, DocketProgress, DocketRunModal, DocketRunsList, DocketRunsWidget
```

```vue
<!-- resources/js/pages/Uploads/Show.vue -->
<script setup lang="ts">
import { DocketProgress, useDocketRun, type DocketRun } from '@/docket'

const props = defineProps<{ run: DocketRun | null }>()
const { run, unavailable, retry } = useDocketRun(() => props.run)
</script>

<template>
  <DocketProgress :run="run" :unavailable="unavailable" :steps="{ resize: 'Resizing images' }" @retry="retry" />
</template>
```

`useDocketRun()` takes a ticket or snapshot, a ref of one, or a getter such as a page prop. It polls the run's `poll` link at `poll_after_ms`, waits out a 429's `Retry-After`, ignores responses older than the snapshot it holds, and stops when the run finishes or the component unmounts. `retry()` posts to the run's `retry` link and follows the new run.

Docket makes its own requests with `fetch`, sending the session cookie and the `XSRF-TOKEN` cookie as `X-XSRF-TOKEN` on a retry. On an Inertia page with a `pageSession` prop (tey/kit 0.187 or later, or a Bakery app) or tey/kit 0.186's `kitSession`, a retry also sends the page's `X-Page-User` and `X-Page-Workspace`, plus the same ids as `X-Kit-Page-User` and `X-Kit-Page-Workspace` for kit 0.186, so the server refuses a retry from a tab drawn for another person or workspace (from 0.11.5; `pageSession` and the new names from 0.11.7); `pageHeaders(page)` builds them for your own `request`. The run dialog and modal then say why the retry didn't run and offer Reload in place of Try again (from 0.11.6); with your own UI, read `useDocketRun()`'s `refused`. To route them through your app's HTTP client instead (an axios instance with interceptors, or one that adds tracing headers), pass `request`: a function that takes the method and URL and resolves to `{ ok, status, headers.get(), json() }`, which a `fetch` `Response` already is. `useDocketRuns()` and the `<DocketRunDialog>`, `<DocketRunModal>` and `<DocketRunsWidget>` components take the same `request` option or prop:

```ts
import axios from 'axios'
import type { DocketRequest } from '@/docket'

const request: DocketRequest = async (method, url) => {
  const response = await axios.request({ method, url, validateStatus: () => true })

  return { ok: response.status < 400, status: response.status, headers: { get: name => response.headers[name.toLowerCase()] ?? null }, json: async () => response.data }
}

const { run } = useDocketRun(() => props.run, { request })
```

The server answers a poll that comes sooner than `poll_after_ms` with 429. It counts polls on the app's default cache store; on a database cache that is several queries per poll, so set `DOCKET_LIMITER_STORE` (`docket.limiter_store`) to a store such as `redis`, or to `array` to turn the limit off.

`<DocketProgress>` shows the step (through your `steps` labels), a native `<progress>` bar that is determinate when the run knows its total and indeterminate otherwise, failed and skipped counts, and a final state with Retry. Its status line is a polite live region. The markup is unstyled: style it through the `data-docket-*` attributes, or replace the final state with the `final` slot.

### Variants

`<DocketProgress>` and `<DocketRunModal>` take `variant`:

- `bar` (the default): the current step, a progress bar, counts and Retry, as before.
- `stepper`: every declared step in order (after a failure, only the steps up to the failed one, without the actions step; the failed step shows `failures[code]`, else the server's reason; Retry is left to the host unless `:retry="true"`). Pending steps are marked `data-status="pending"` (style them muted), the active step shows a spinner, a done step a check, and a failed step its error inline. A last step holds the `actions` slot, given `enabled` (the run succeeded) and `finished`; in `<DocketRunModal>` it holds Download and View, disabled until the run succeeds.
- `minimal`: a spinner and the current step's label.

```vue
<DocketRunModal v-model:open="building" :run="ticket" title="Building the report" variant="stepper" mode="streamed" />
```

To draw the steps with your own checklist component (for example a kit `<Checklist>`), use the `steps` slot. It gets `items`, the snapshot's `checklist` (each step's `state` and a human `reason`), plus `enabled` and `finished`; a settling run's last step stays `active`, so the checklist is never complete before the result is there:

```vue
<DocketRunModal v-model:open="building" :run="ticket" title="Building the report" variant="stepper">
  <template #steps="{ items, download }">
    <Checklist :items="items" label="Building the report">
      <template #actions="{ complete }"><Button :disabled="!complete" @click="download">Download</Button></template>
    </Checklist>
  </template>
</DocketRunModal>
```

The components stay unstyled: style the `data-docket-step`, `data-docket-spinner`, `data-docket-check` and `data-docket-step-error` hooks. The spinner animates through SVG, without a stylesheet.

### Streamed Mode

Polling is the default. Pass `mode: 'streamed'` to have the server push each change instead:

```ts
const { run, unavailable } = useDocketRun(() => props.run, { mode: 'streamed' })
```

```vue
<DocketRunModal v-model:open="building" :run="ticket" title="Building the report" mode="streamed" />
```

Streamed mode opens an `EventSource` on `GET /docket/runs/{token}/stream`, which runs the same `view` policy as the snapshot. The server sends a `snapshot` event at once and again whenever the run's revision changes (it checks every `docket.stream.check_ms`), a comment line every `docket.stream.heartbeat_seconds` so idle proxies keep the connection open, and an `end` event when the run finishes or after `docket.stream.seconds`. On a `timeout` end the client reconnects at once. It sends `X-Accel-Buffering: no` and flushes each event, so nginx-style proxies pass events through as they happen.

If the browser has no `EventSource`, or the stream errors in any way (a proxy that buffers or cuts it, a lost connection, access revoked, a garbled event), the composable closes the stream and polls that run instead, exactly as in polling mode. A stream holds a PHP worker for up to `docket.stream.seconds`, so size your workers for the number of people watching at once, or lower it.

### Runs That Produce a File

Record the file in the work, then show the run in a dialog:

```php
// app/Jobs/BuildReport.php
$path = $report->renderTo('reports/'.$report->id.'.pdf');
$run->output($path, disk: 'local', name: 'Report.pdf', mime: 'application/pdf');
```

```vue
<DocketRunModal v-model:open="building" :run="ticket" title="Building the report" :steps="{ render: 'Rendering' }" />
```

Docket keeps a reference to the file, never a copy; your application owns its lifetime. The snapshot shows the output's name, type and size, and `links.download` and `links.view` are signed for `docket.output_link_ttl` seconds and also checked by the run's `view` policy. Download is always an attachment; View opens inline only for PDFs, images and plain text, and downloads anything else. An inline image or text file is also served with `Content-Security-Policy: sandbox` (browsers refuse to show a sandboxed PDF, so PDFs go without it). The links are signed as relative paths, so a proxy or a second host name doesn't invalidate them. A browser that opens an expired or invalid link gets a plain "This link has expired" page (403) with a link back to `docket.expired_link.url` (default `/`, label `docket.expired_link.label`); publish `--tag=docket-views` to restyle it. JSON requests keep the JSON error. `GET /docket/runs/{token}/download` redirects a viewer to a freshly signed download link, for a link that must outlive the signature, such as a notification.

When the run succeeds, `<DocketRunModal>` shows Download and View and starts the download at once (once per run on the page, even if the dialog opens again) by submitting a hidden GET form to `links.download`, aimed at a hidden frame. The browser saves the file while the page and dialog stay put, no popup blocker is involved, and an error answer lands in the frame instead of over the page. A later click on Download reads the run again first, so the link is freshly signed; if the file is gone, the dialog says so. Pass `:auto-download="false"` to wait for a click, `:download="url => yourForm.submit(url, { target: ensureDownloadFrame() })"` to reuse your own form component (always aim it at `ensureDownloadFrame()`: a form aimed at a missing frame opens a window, which the popup blocker stops), or the `complete` slot to replace the buttons.

### Run in a Modal

Open a modal with a POST link to your controller. The controller starts the run, or reuses the active one, and passes its snapshot as the modal's prop: one request, and a repeat click or a refresh shows the same run.

```php
// app/Http/Controllers/ReportPreviewController.php
public function store(Report $report)
{
    $ticket = Docket::job(new BuildPreview($report))->name('report.preview')->about($report)->uniqueBy('pdf')->dispatch();

    return Inertia::modal('Reports/Preview', ['run' => $ticket->snapshot()]);
}
```

```php
// app/Jobs/BuildPreview.php: write to a path of this run's own
$path = $run->outputPath('Preview.pdf', 'previews'); // previews/{run id}/Preview.pdf
$run->output($path, disk: 'local', mime: 'application/pdf');
```

```vue
<DocketRunDialog :run="run">
  <template #steps="{ items }"><Checklist :items="items" label="Building the preview" /></template>
</DocketRunDialog>
```

Start-or-reuse is per user: the match includes the initiator, so one user is never handed another's run. `idempotencyKey()` follows the same rule. A dispatch with no initiator (a guest, a command, a job, a webhook) never reuses unless it is `shared()`: system work that must not run twice should use `->shared()` with a subject and/or a `uniqueBy()` scope, and a policy that fits. For work several people should share, add `->shared()` and register a `view` policy that admits everyone it is reused for (`SubjectRunPolicy`, say); a viewer it doesn't admit gets an `AuthorizationException`. During an HTTP request with nobody signed in, the guest meets the policy too (a `?User` policy can admit guests); a console or queue process has no viewer and skips it, and a webhook that should reuse a shared run passes `->shared(system: true)`. `$ticket->snapshot()` also throws `AuthorizationException` when the signed-in user may not view the run. `uniqueBy(...$values)` implies `unique()` and scopes it further. A plain `unique()` reuses the user's active run with that name and subject. A unique database key guards the start, so concurrent requests get one run. `$ticket->snapshot()` (or `Docket::snapshot($run)`) is the run's full snapshot, with `links.stream` and the `checklist`, so the dialog paints at once. `<DocketRunDialog>` streams the run and falls back to polling. Its `steps` slot gets `items`, `enabled` and `finished`, and its `actions` slot gets `download`, `retry`, `enabled` and `failed`. When the run fails, it shows only the failed step, one alert with the snapshot's `failure.reason`, and Retry; there is no download.

### Runs in Progress

List the runs of one type that are active or just finished, for example on a dashboard, with `<DocketRunsWidget>`:

```vue
<DocketRunsWidget :filter="{ name: 'report.build', subjectType: 'workspace', subjectId: workspace.id }" title="Reports in progress" :linger="30" mode="streamed" />
```

The server decides everything the widget shows. `GET /docket/runs?name=…` (route `docket.runs`) returns display-ready rows, and the widget renders them as given: no permission checks, thresholds or copy in the browser. Each row carries a `label`, the current `step`, a `state` (`queued`, `running`, `slow`, `timed_out`, `succeeded`, `partial`, `failed` or `cancelled`), a `tone`, the `message` to show, a failure or timeout `reason`, and `links.output` (the run's file, signed like the snapshot's links) and `links.help`. The full shape is in [the JSON contract](docs/json.md#runs-in-progress-get-docketruns).

- **Who sees what:** every row passes the run's `view` policy, the same check as the snapshot, so the default lists only the viewer's own runs and `SubjectRunPolicy` lists the runs about subjects they may view. To narrow the candidate query first (a tenant column, say), register a scope; it never replaces the `view` check:

  ```php
  // app/Providers/AppServiceProvider.php, boot()
  use Tey\Docket\Facades\Docket;

  Docket::runs()->scopeUsing(fn ($query, $user) => $query->where('subject_type', 'workspace')->whereIn('subject_id', $user->workspaceIds()));
  Docket::runs()->describeUsing(fn (array $row, $run) => [...$row, 'label' => __('runs.'.$run->name)]);
  ```

  Scopes and custom `view` policies also run inside the event streams, after the request's middleware has finished: use the `$viewer` and filter they are given, never ambient state (a current tenant, the session). If you can't, re-enter that state with `Docket::contextUsing()` (see [Tenant-Scoped Access](#tenant-scoped-access)); it wraps every request and each tick of the runs-list stream and every run stream.

  `describeUsing()` adjusts a row (its label, reason or links) after Docket builds it. Labels can also come from `docket.runs.labels` (run name to label) and failure reasons from `docket.runs.reasons` (error code to text); every other piece of copy is in `docket.runs.copy`.
- **Results and reasons:** a done row's `links.output` is the link the work recorded with `$run->outputLink('/records/42', 'Open the record')` (an absolute http(s) URL, or a path on this host; `//host` and `/\host` are refused), else the run's file. A row whose run failed or finished partial because a child failed shows the failing child's reason (followed down the tree), so the root says why the work stopped.
- **Stuck runs never vanish:** an active run past `docket.runs.slow_after` seconds is `slow` ("Taking longer than usual"); past its timeout it is `timed_out`, with a reason and, when `docket.runs.help_url` is set, a help link. The timeout is `docket.runs.timeout_after`, or by default the run's own stale interval (`staleAfter()`, the job's `$timeout` or `docket.stale_after`), the same one after which `docket:prune --stale` fails it as `run.stalled`. A timed-out row stays until the run finishes.
- **Finished rows linger,** then drop off: a run that succeeded stays for `linger` seconds (the widget prop, else `docket.runs.linger_seconds`, capped at `docket.runs.max_linger_seconds`); one that failed, finished partial or was cancelled stays for at least `docket.runs.failed_linger_seconds`. The list keeps no clock while nothing lingers: it wakes once, when the next row's `linger_until` passes, and not at all while the tab is hidden (0.6.8). Each finished row carries `linger_until`, read on the server's clock.
- **Bounded:** at most `limit` rows (`docket.runs.limit`, at most `docket.runs.max_limit`), active runs first, after reading at most `docket.runs.scan` candidates. A migration adds the indexes the list reads.
- **Live:** the list is polled at the server's `poll_after_ms`, fast (`docket.poll_after_ms`) while any row is active and slow (`docket.runs.idle_poll_ms`) while idle, and paused while the tab is hidden. With `mode="streamed"`, `GET /docket/runs/stream` (route `docket.runs.stream`) pushes the list whenever a row changes, over the same transport as a run's stream, falling back to polling on any stream error.

Widget props: `filter` (`{ name, subjectType?, subjectId?, limit? }`), `title`, `hideWhenEmpty` (default `true`; otherwise it shows the server's `empty` copy), `linger` (seconds), `mode` (`polling` or `streamed`), `prefix` (when `docket.routes.prefix` isn't `docket`) and `request` (your HTTP client, as for `useDocketRun()`). Pass a `row` slot to replace a row's markup. The default row separates its inline parts with explicit spaces, so they stay apart after your formatter reflows a published copy (0.6.9). To restyle completely, use the headless parts: `useDocketRuns(filter, { mode })` returns `rows` (the server's descriptors, minus rows past their linger), the raw `list`, and `connection` (`streaming`, `polling`, `paused` or `unavailable`); `<DocketRunsList :rows>` renders rows without any transport. The markup is unstyled: style the `data-docket-run` hooks, with `data-state` and `data-tone` on each row. Links that open a new tab (View, and a row's output and help links) end with an up-right arrow, hidden from screen readers and styled through `data-docket-new-tab`, and a visually hidden "(opens in new tab)" (Tailwind's `sr-only`).

## Console

Wrap a command's work in `Docket::run()`, and add a progress bar with `withProgressBar()`:

```php
// app/Console/Commands/ImportLegacy.php
public function handle(LegacyReader $reader): int
{
    Docket::withProgressBar($this->output)->run('legacy.import', function (Run $run) use ($reader) {
        $rows = $reader->open($this->argument('path'));

        foreach ($run->step('import')->track($rows, key: fn ($row) => "row:{$row->line}") as $key => $row) {
            if (! $row->isValid()) {
                $run->itemFailed($key, code: 'row.invalid');

                continue;
            }

            $row->save();
        }
    });

    return self::SUCCESS;
}
```

The command's run is recorded like any other, so a page or `docket:watch` can follow it while it works. An exception fails the run and then reaches Artisan as usual. To run an existing job class in the command instead, `Docket::job($job)->withProgressBar($this->output)->dispatchSync()` does the same and returns a ticket.

```text
 legacy.import · import
 1200/1200 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100%  12 secs  24 MiB

 partial  Succeeded 1,188   Failed 12 (row.invalid 9, row.duplicate 3)   Skipped 0
```

Follow a queued run from any terminal by token or name:

```bash
php artisan docket:watch rows.import
# -> rows.import  running  340 of 1,200 (28%)  rows.staged
```

## Authorization

Docket checks access with a Laravel policy for `Tey\Docket\Run`. The policy it ships allows `view`, `cancel` and `retry` only for the run's initiator. Runs started from the scheduler have no initiator, so they are hidden until you register your own policy.

### Tenant-Scoped Access

Register the built-in `SubjectRunPolicy` to grant access through the run's `about()` subject, including runs with no initiator:

```php
// app/Providers/AppServiceProvider.php, boot()
use Illuminate\Support\Facades\Gate;
use Tey\Docket\Policies\SubjectRunPolicy;
use Tey\Docket\Run;

Gate::policy(Run::class, SubjectRunPolicy::class);
```

For runs about a workspace, use `->about($workspace)`. Its Laravel policy decides membership: Docket delegates `view` to `view` on the workspace, and `cancel` and `retry` to `update`. Members who may only view it can follow progress but cannot cancel or retry. Package control routes require `view` as well.

If the subject belongs to a tenant instead of being the tenant itself, register a [subject resolver](docs/reference.md#authorization) to return that tenant. This replaces an application-side `Run` policy without adding a tenant column to runs.

#### Entering the run's tenant

Docket's routes carry no tenant, so an app whose models are tenant-scoped (a global scope, row-level security) can't read a run's subject during a poll. Register a context hook: Docket finds the run by its token first, without your tenant, then runs the rest of the request (the policy checks, the response, and each tick of an event stream) inside your closure.

```php
// app/Providers/AppServiceProvider.php, boot()
use Closure;
use Illuminate\Http\Request;
use Tey\Docket\Facades\Docket;
use Tey\Docket\Run;

Docket::contextUsing(function (Closure $next, Request $request, ?Run $run) {
    $workspace = $run ? Workspace::forRun($run) : null; // your lookup, e.g. from $run->subject_type and subject_id

    return $workspace ? $workspace->execute($next) : $next();
});
```

On the runs list (`GET /docket/runs`) the hook first wraps the whole request with `$run` null, which you scope with `scopeUsing()`, then wraps each candidate row's policy check with that row's run, so a list that spans tenants checks each row in its own (from 0.9). A hook that aborts one row with a 403 or 404, such as for a run whose tenant was deleted, hides that row rather than failing the list (0.10). Always return `$next()`'s value. With the hook in place, `SubjectRunPolicy` and your own policies load the subject as usual.

#### Entering the run's tenant on a queue worker

A queue worker starts each job outside every tenant, and Docket reads and writes a queued run before the job's handler runs: it marks the run running, checks it before the handler, and settles it afterwards. Under a strict tenant policy (row-level security) the worker can't see the run there, so the job fails with "No query results for model [Tey\Docket\Run]". Register a queue context hook, given the queue job, that enters the run's tenant from what the job carries:

```php
// app/Providers/AppServiceProvider.php, boot()
use Closure;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Context;
use Tey\Docket\Facades\Docket;

Docket::queueContextUsing(function (Closure $next, Job $job) {
    $workspace = Workspace::find(Context::get('tenantId')); // spatie/laravel-multitenancy carries the dispatching tenant's id here

    return $workspace ? $workspace->execute($next) : $next();
});
```

Docket runs only its own reads and writes inside the hook. The job's handler runs outside it and enters its tenant as it already does, so a long job can commit in batches. Leave the tenant when `$next()` returns or throws, as `execute()` does, and return its value. Every wrap sees the job's `Context` as it was before the handler ran, and Docket puts the `Context` back afterwards, so a handler that leaves its tenant and forgets the id doesn't stop the final wrap from finding it. Jobs on the `sync` connection skip the hook: the dispatcher's tenant is still current (from 0.11.3).

This policy replaces the initiator rule; it does not add to it. Guests, missing or deleted subjects, and subjects without an allowing policy are denied. A resolver returning `null` also denies access. Each check reads the stored subject again and evaluates the requested viewer's permissions, so membership revocation takes effect on the next poll. Children are checked independently, not granted access through their parent. No tenant attributes are added to tickets or snapshots.

### Custom Policies

Register an application policy when you need different abilities or access rules:

```php
<?php

namespace App\Policies;

use App\Models\User;
use Tey\Docket\Run;

class RunPolicy
{
    public function view(User $user, Run $run): bool
    {
        return $run->subject !== null && $user->can('view', $run->subject);
    }

    public function cancel(User $user, Run $run): bool
    {
        return $run->subject !== null && $user->can('update', $run->subject);
    }

    public function retry(User $user, Run $run): bool
    {
        return $this->cancel($user, $run);
    }
}
```

```php
// app/Providers/AppServiceProvider.php, boot()
use App\Policies\RunPolicy;
use Illuminate\Support\Facades\Gate;
use Tey\Docket\Run;

Gate::policy(Run::class, RunPolicy::class);
```

### What a Ticket Contains

A ticket holds only the run's id, its read token, name, status, revision, poll interval and links, in every form: JSON, a page prop or a queued payload. It includes the `cancel` and `retry` links only when the current user is allowed to use them. It **never** includes secrets, the checkpoint, item content, any attribute of the subject, or the in-process `result()` of an inline run. The token locates a run; every read still goes through your policy, so revoking a user's access takes effect on their next poll.

## Retention

A run and its items are deleted when they expire: `docket.ttl` after the run finishes, or at the time you set with `expiresAt()`. An unfinished run is never deleted; `staleAfter()` takes care of runs that stop reporting.

Schedule `docket:prune` weekly:

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('docket:prune')->weekly();
```

It fails stale runs, then deletes expired ones. Don't schedule it every minute: reading a run already checks it, so the sweep is only a backstop, and a per-minute task keeps an app that sleeps between requests (and its database) awake. Its poll routes and `Docket::find()` fail a run past its stale interval, and reading a parent that waits on children checks those children too, at most once a minute, so a lost child fails and its parent finishes when someone looks. The weekly sweep fails runs nobody reads and deletes expired runs, which may outlive `docket.ttl` by up to a week. If a parent's `then()`, `catch()` or `finally()` must run soon after a lost child even when nobody reads the parent, schedule `docket:prune --stale` as often as that needs (hourly, say); `--stale` only fails stale runs and `--expired` only deletes expired ones.

Docket stores references, never content: ids, paths and codes your app resolves. Deleting the files those references point to is your app's job: listen for `RunExpiring`, which `docket:prune` fires before it deletes a run.

## Testing

Fake dispatching to assert what was started:

```php
// tests/Feature/UploadTest.php
use App\Jobs\ImportRows;
use Tey\Docket\Facades\Docket;
use Tey\Docket\PendingRun;

it('imports an upload', function () {
    Docket::fake();

    $this->actingAs($user = User::factory()->create())
        ->post(route('uploads.store'), ['file' => UploadedFile::fake()->create('rows.csv')])
        ->assertAccepted()
        ->assertJsonPath('status', 'queued');

    Docket::assertDispatched(ImportRows::class, fn (PendingRun $run) => $run->subject->user->is($user));
});
```

Tickets always return JSON, including for form posts. SQLite `:memory:` tests need no setup: Docket shares the in-memory connection (see [the testing recipe](docs/reference.md#testing-with-sqlite-in-memory)).

```php
Docket::assertBatched(fn (PendingRun $run) => $run->name === 'units.build');
```

Under the fake, `Docket::run()` still runs its closure, because your code needs the result. It passes a fake run and records it, so you can assert on inline runs too:

```php
Docket::assertRan('profile.update', fn (FakeRun $run) => $run->subject->is($profile));
```

To test what a job reports, run it with a fake run attached:

```php
// tests/Unit/ImportRowsTest.php
it('fails invalid rows', function () {
    [$job, $run] = (new ImportRows(Upload::factory()->withRows(['valid', 'invalid'])->create()))->withFakeDocket();

    $job->handle();

    $run->assertItemSucceeded('row:1');
    $run->assertItemFailed('row:2', 'row.invalid');
});
```

The fake records what the job reported. It doesn't prove queueing, final status, authorization or pruning; cover those with a feature test on a real queue connection.

## Before Production

| Check | Why |
| --- | --- |
| Schedule `docket:prune` weekly, not every minute | Fail stale runs nobody reads and delete expired runs, without keeping a sleeping app awake. See [Retention](#retention). |
| Use a background queue driver, not `sync` | With `sync`, `dispatch()` runs the work before it returns, so there is no early response. |
| Set `docket.ttl` for your data | Runs, items and logs stay until they expire. |
| Register a `Run` policy | The default policy hides scheduled runs and anything not started by the viewer. |
| Keep side effects safe to repeat | `retry()` and queue retries run work again. |
| Set `staleAfter()` on jobs without a `$timeout` | Otherwise a dead worker leaves a run `running` until `docket.stale_after`. |
| Allow for Docket's database connection | By default, each process that runs tracked work opens one more connection to your database (`docket.connection`). |

## Configuration

```bash
php artisan vendor:publish --tag=docket-config
```

| Key | Default | Meaning |
| --- | --- | --- |
| `ttl` | `86400` | Seconds a finished run is kept when it has no `expiresAt()`. |
| `stale_after` | `3600` | Seconds without a report before a run fails as `run.stalled`, when the job has no `$timeout`. |
| `poll_after_ms` | `2000` | The poll interval suggested to clients, and the reconnect delay a stream suggests. |
| `settle_seconds` | `30` | The longest a finished run stays `settling` while its completion callbacks and listeners run. |
| `stream.seconds` | `60` | How long one event stream stays open before it ends with `timeout` and the client reconnects. |
| `stream.heartbeat_seconds` | `15` | How often an idle stream sends a comment line. |
| `expired_link.url`, `expired_link.label` | `null`, `Back` | Where the expired-link page points (`null` is `/`). |
| `stream.check_ms` | `1000` | How often a stream reads the run for a new revision (at least 250). |
| `routes.enabled` | `true` | Register the package routes. |
| `routes.prefix` | `docket` | Their URL prefix. |
| `routes.middleware` | `['web']` | Their middleware, for example `['api', 'auth:sanctum']`. |
| `connection` | `null` | The database connection Docket writes runs on. `null` opens a separate connection to your default database, so records survive your transactions' rollbacks. |
| `runs.slow_after` | `120` | Seconds after which an active run in the runs list shows as `slow` ("Taking longer than usual"). `null` turns it off. |
| `runs.timeout_after` | `null` | Seconds after which an active run in the list shows as `timed_out`. `null` uses the run's own stale interval. |
| `runs.linger_seconds`, `runs.max_linger_seconds` | `30`, `3600` | How long a succeeded run stays in the list, and the most a client may ask for. |
| `runs.failed_linger_seconds` | `600` | How long a failed, partial or cancelled run stays in the list, at least. |
| `runs.limit`, `runs.max_limit`, `runs.scan` | `10`, `50`, `200` | Rows per list by default, the most a client may ask for, and the most candidates one list reads. |
| `runs.idle_poll_ms` | `15000` | The poll interval the list suggests while no row is active. |
| `runs.help_url` | `null` | A help link on timed-out and failed rows. |
| `runs.labels`, `runs.reasons`, `runs.copy` | | Row labels by run name, failure reasons by error code, and every other piece of list copy. |
| `max_depth` | `10` | How deep runs may nest; a deeper `Docket::run()` or nested dispatch throws `run.depth_exceeded`. `null` turns the cap off. Use `->linkedTo()` to start fresh. |

Partial `routes` overrides keep unspecified defaults. A supplied `middleware` list replaces the default list, including `[]`. With `routes.enabled = false`, tickets and snapshots keep `links` as an empty array (`[]` in JSON), without reading `routes.prefix` or `routes.middleware`. Ticket responses omit `Location`; their status, poll interval and other fields are unchanged. Register and authorize your own endpoints if clients need HTTP access.

## FAQ

### How Is This Different From Job Batches?

A batch counts jobs. Docket counts the items inside them (rows, pages, records) and keeps their outcomes, so you can show "3 rows failed" and retry only those. Docket runs on top of `Bus`: batches, chains, retries, backoff and `release()` behave as they always do.

### Is Docket Only for Queued Jobs?

No. The queue is one source. `Docket::run()` tracks code in a request or a command, with no queue at all, and gives it the same run, ticket and status.

### How Is This Different From an Activity Log?

An activity log records changes to models. Docket records a piece of work: what ran, who started it, how it ended, and its progress and item outcomes along the way. The two fit together: an observer can log to `Docket::current()`, so a model change is recorded on the run that caused it.

### How Is This Different From Horizon?

Horizon shows operators how queues and workers are doing. Docket shows your users how their work is going. They work well together.

### Do I Need Inertia?

No. Docket's routes return JSON that any client can read, and the console works without it. The Vue components take a ticket or snapshot from any source, not only an Inertia prop.

## Documentation

- [API reference](docs/reference.md)
- [JSON status contract](docs/json.md)
- [llms.txt](llms.txt) for coding agents

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Contributing

See the [contributing guide](https://github.com/teylabs/.github/blob/main/CONTRIBUTING.md).

## Security Vulnerabilities

See the [security policy](https://github.com/teylabs/docket/security/policy).

## Credits

- [Jasper Tey](https://github.com/jaspertey)
- [All contributors](https://github.com/teylabs/docket/graphs/contributors)

## License

MIT. See [LICENSE.md](LICENSE.md).
