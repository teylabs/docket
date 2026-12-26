# Changelog

## [0.11.11] - 2026-12-26

## Publishing migrations again no longer duplicates them

`vendor:publish --tag=docket-migrations` now copies only the migrations an app doesn't have yet, so upgrading with publish and migrate is safe to repeat. Nothing else changes, and the JSON contract is the same.

Features affected: publishing the migrations (`--tag=docket-migrations`).

### Fixed

- Laravel re-dates each published migration, then decides whether a migration is already published by its original file name, which never matches a re-dated copy. Publishing `docket-migrations` after an upgrade therefore copied earlier Docket migrations again under new dates, and migrating would run them twice. Docket now offers only the migrations whose name, without its date, isn't already in `database/migrations`. If an earlier upgrade left duplicates, delete the newer copy of each Docket migration your app had already run before migrating.
- `--force` no longer restores a Docket migration the app already has, since it isn't offered at all; delete your copy first to get Docket's again. Publishing reads only the top level of `database/migrations`, so copies in a subfolder or removed by `schema:dump --prune` are still published again.

## [0.11.10] - 2026-12-26

## Index the run-tree columns

A new migration indexes the four columns that point one run at another, so PostgreSQL no longer scans `docket_runs` to find a run's children, retries or links, or to clear them when a run is deleted. Publish the migrations and migrate to add them. Nothing else changes, and the JSON contract is the same.

Features affected: the database migrations (`--tag=docket-migrations`).

### Fixed

- `docket_runs.parent_run_id`, `root_run_id`, `retry_of_run_id` and `linked_from_run_id` are foreign keys to `docket_runs` with no index of their own. MySQL indexes a foreign key itself, but PostgreSQL and SQLite don't, so reading a run's children and nulling the references when a parent run is pruned scanned the table, and tey/standards' `perf.defaults` reported the keys as unindexed. `2026_12_26_000000_index_docket_runs_tree_columns` adds `docket_runs_<column>_index` on each column that has no index yet, so it adds nothing on MySQL. On PostgreSQL the index builds block writes to `docket_runs` until they finish (about 4.5 s for 2 million runs), so an app with a large table should migrate at a quiet time.

## [0.11.9] - 2026-12-26

## Status actions no longer count as hand-rolled run tracking

The adoption inventory now reads hand-rolled run tracking only from a run model or a queued job, so an action that changes a record's status is no longer counted. Nothing else changes, and the JSON contract is the same.

Features affected: `resources/adoption/surfaces.json` (`jobs.run-tracking`).

### Fixed

- `jobs.run-tracking`'s hand-rolled class signal matched any class named like `*JobStatus`, so an action such as `ChangeDispatchJobStatus`, which moves a record's status and tracks no run, counted as hand-rolled run tracking. The names now count only on an Eloquent model (`*JobStatus`, `*JobProgress`, `*JobRun`, `*ImportLog`, `*ExportLog`) or a queued job (`*JobStatus`, `*JobProgress`, `*JobRun`, `*TracksProgress`). The table and package signals are unchanged.

## [0.11.8] - 2026-12-25

## Publish the composables without the components

An app that draws its own run UI can now publish only Docket's composables and helpers, so it no longer holds copies of Docket's unstyled components. Nothing else changes, and the JSON contract is the same.

Features affected: publishing the JavaScript (`vendor:publish`).

### Added

- `php artisan vendor:publish --tag=docket-js` publishes Docket's composables and helpers (`useDocketRun`, `useDocketRuns`, `useDocketChildren`, `run.ts`, `runs.ts`) to `resources/js/docket` with an `index.ts` that exports them without the components, so `import { useDocketRun } from '@/docket'` works with no `.vue` files present. It's for apps whose run UI comes from a kit or Bakery recipe. `--tag=docket-vue` is unchanged and still publishes the components. Switching: delete `resources/js/docket/*.vue`, then publish `docket-js` with `--force`.

## [0.11.7] - 2026-12-25

## Prune weekly, not every minute

Docket's docs no longer tell apps to run `docket:prune --stale` every minute, which kept apps that sleep between requests awake. Reading a waiting parent now fails its lost children, so a weekly `docket:prune` is enough. A retry also sends tey/kit 0.187's page headers. The JSON contract is the same.

Features affected: `docket:prune` scheduling, reading a parent that waits on children, and the published run UI's retry.

### Changed

- The documented schedule is now `Schedule::command('docket:prune')->weekly()`, in place of `docket:prune --stale` every minute and `--expired` daily. Move an existing every-minute schedule to weekly.

### Fixed

- Reading a parent that waits on children (its poll routes, `Docket::find()`, `docket:watch`) now checks its unfinished children, at most once a minute per parent, and fails any past its stale interval as `run.stalled`, so the parent finishes. Before, only a scheduled `docket:prune --stale` failed a lost child, which is why the docs asked for it every minute.
- A retry reads the page's ids from tey/kit 0.187's `pageSession` prop (falling back to `kitSession`) and sends them as `X-Page-User` and `X-Page-Workspace`, the names kit 0.187 sends and Bakery apps check, as well as the old `X-Kit-Page-*` names kit 0.186 reads. Before, it read only `kitSession` and sent only `X-Kit-Page-*`, so its stale-tab guard would stop once the kit drops those names. Republish the published JavaScript to pick this up.

## [0.11.6] - 2026-12-24

## A refused retry says why

When a stale tab's retry is refused because the session moved to another person or workspace, the run dialog now says so and offers Reload. Nothing else changes, and the JSON contract is the same.

Features affected: the published run UI's retry in apps with a stale-page check (tey/kit 0.186.1 or later, or a Bakery app's page session).

### Fixed

- A retry refused because its page was drawn for another person or workspace (a 409 with the code `session_changed` or `workspace_changed`, from tey/kit's stale-page check or a Bakery app's page-session check) now says so. `<DocketRunDialog>`, `<DocketRunModal>` and `<DocketProgress>` show why and offer Reload in place of Try again, and `useDocketRun()` exposes the refusal as `refused`. Before, the refusal worked but nothing appeared. Docket's own 409 for a run that can't be retried still shows nothing. Republish the published JavaScript to pick this up.

## [0.11.5] - 2026-12-24

## A retry carries the kit's page headers

The run dialog's retry now tells a tey/kit server which person and workspace its page was drawn for, so the kit refuses a retry from a stale tab. Nothing else changes, and the JSON contract is the same.

Features affected: the published run UI's retry in apps on tey/kit 0.186.1 or later.

### Fixed

- A retry from the run dialog now sends tey/kit's page headers, `X-Kit-Page-User` and `X-Kit-Page-Workspace`, read from the Inertia page's `kitSession` prop when it is sent. Before, Docket's own `fetch` sent neither, so the kit's stale-page check (kit 0.186.1) let a retry from a tab drawn for another person or workspace through. Polls send none, as the kit's own GETs don't, and a page without `kitSession` sends none. An app that passes its own `request` adds them with the new `pageHeaders(page)`. Republish the published JavaScript to pick this up.

## [0.11.4] - 2026-12-22

## A queued run settles after its handler leaves the tenant

A `queueContextUsing()` hook that reads the tenant from `Context` now finds it in every wrap, so a queued run no longer stays `running` when its handler leaves its tenant. Nothing else changes, and the JSON contract is the same.

Features affected: queued runs in apps that use `queueContextUsing()`.

### Fixed

- A `queueContextUsing()` hook now sees the job's `Context` as it was before the handler ran in every wrap, including the one that settles the run after the job. Before, a handler that left its tenant and forgot the tenant id in `Context` left a hook that read the id from `Context` without it, so the run stayed `running`.

## [0.11.3] - 2026-12-22

## Queued runs start under row-level security

`Docket::queueContextUsing()` lets an app enter a queued run's tenant on the worker before Docket reads the run, so queued runs about tenant records start under a fail-closed row-level security policy. Without the hook, nothing changes, and the JSON contract is the same.

Features affected: queued runs in apps whose runs are tenant-scoped by row-level security.

### Added

- `Docket::queueContextUsing()` wraps Docket's own work on a queue worker in the host's context, given the queue job, so an app whose runs are tenant-scoped (row-level security) can enter the run's tenant before Docket looks the run up. Without it, a queued run under a strict policy failed on the worker with "No query results for model [Tey\Docket\Run]" before its handler ran. The job's handler runs outside the hook, the job's `Context` is restored afterwards, and `sync` jobs skip it. Docket never bypasses the policy itself, and the JSON contract is unchanged (`schema_version` 1). (#122)

## [0.11.2] - 2026-12-22

## A rollback keeps its own exception

With Docket on the app's own connection, a run dispatched inside a transaction that rolls back no longer hides the exception that caused the rollback. Nothing else changes, and the JSON contract is the same.

Features affected: apps that set `docket.connection` to the app's connection, such as apps under row-level security.

### Fixed

- A run dispatched inside a transaction that rolls back no longer hides the exception that caused the rollback when Docket shares the app's connection. The rollback takes the run's row with it, and finishing it threw "No query results for model [Tey\Docket\Run]" in place of the original exception; there is now nothing to finish and the original exception reaches the caller. (#119)

## [0.11.1] - 2026-12-21

## Runs settle inside their tenant

A run that finishes when a transaction commits after its tenant block has ended now settles inside that tenant, so apps with tenant-scoped runs (row-level security) see it finish. Nothing else changes, and the JSON contract is the same.

Features affected: apps on spatie/laravel-multitenancy whose runs are tenant-scoped.

### Fixed

- A run that finishes when a transaction commits after its tenant block has ended now settles inside that tenant too: the step that runs its completion listeners and callbacks, clears `settling` and reads the run back re-enters the spatie/laravel-multitenancy tenant current when the run finished, as the finish itself already did. Under a tenant-scoped policy (row-level security) that step could not see the run, so `settling` stayed true, `RunFinished` never fired and the read threw. `ItemFinished` and `LoopDetected` re-enter the tenant the same way. (#118)

## [0.11.0] - 2026-12-11

## One Vue set

Docket now ships one set of Vue components. The kit-drawn set and `--tag=docket-kit`, deprecated in 0.10, are removed; apps on tey/kit draw their run UI with a kit recipe over the `--tag=docket-vue` composables. Nothing else changes, and the JSON contract is the same.

Features affected: apps that publish `--tag=docket-kit`.

### Removed

- `--tag=docket-kit` and the kit-drawn component set it published, deprecated in 0.10. Apps on tey/kit draw their run UI with a kit recipe over the `--tag=docket-vue` composables. (#113)

### Upgrading

`php artisan vendor:publish --tag=docket-kit` now publishes nothing. A copy already in `resources/js/docket/kit` stays in your app and keeps working with the `--tag=docket-vue` helpers until you replace it with a kit recipe and delete it.

## [0.10.0] - 2026-12-11

## Tell people when their run finishes

`notify()` sends a run's initiator an inbox row through inertiaui/notifications when the run finishes: Download for an output, or the reason and Retry when it fails. The kit-drawn component set is deprecated in favour of a kit recipe over the Vue composables, and a tenant hook that refuses one row of the runs list now hides that row instead of failing the list.

Features affected: runs whose initiator should hear when they finish (needs the new migration), apps that published `--tag=docket-kit`, and the runs list in a multi-tenant app.

### Added

- `PendingRun::notify()` tells a run's initiator in inertiaui/notifications' inbox that the run finished: a success row with Download for an output, or an error row with the reason and Retry when they may retry. A cancelled run sends nothing, and each run sends once. `docket.notifications.default` turns it on for every top-level run, and `Docket::notifyUsing()` adjusts the message. It does nothing without inertiaui/notifications. (#99)
- `GET /docket/runs/{token}/download` redirects a viewer to a freshly signed download link, so a link in a notification works after the signature's lifetime.

### Fixed

- A `contextUsing()` hook that refuses one row of the runs list with a 403 or 404 (for a run whose tenant was deleted, say) now hides that row instead of failing the whole list. Other exceptions still fail the request, and the run's own routes still answer with the hook's status.

### Deprecated

- `--tag=docket-kit`, the kit-drawn component set. Apps on tey/kit should draw their run UI with a kit recipe over the `--tag=docket-vue` composables instead. Published copies keep working, and the tag still publishes until a later major release removes it. (#100)

### Upgrading

`notify()` stores its choice in a new `notify` column. Before a run uses it, publish and run the new migration: `php artisan vendor:publish --tag=docket-migrations` then `php artisan migrate`. Runs that don't notify work without it.

## [0.9.0] - 2026-12-10

## Watch a run tree from the console or a page

`docket:watch` follows a run and its children in a terminal, `withProgressBar()` draws a progress bar for an inline or sync run in a command, and `<DocketTree>` shows a run's bar with its live children in Vue. The runs list now checks each row in the app's context for that row's run, and an in-memory SQLite test suite needs no Docket setting.

Features affected: console commands that run Docket work, pages that show a run tree, the runs list in a multi-tenant app, and app test suites on SQLite `:memory:`.

### Added

- `Docket::withProgressBar($this->output)` and `PendingRun::withProgressBar()` draw a progress bar in a console command during `run()` or `dispatchSync()`: the run's name and step, done of total, and then the succeeded, failed (by code) and skipped counts. It redraws from the stored run whenever the run or a child reports, so it shows what a page would. A failed run's bar stops where the work stopped. `dispatch()` with a progress bar throws, because the work would run in another process. (#14)
- `php artisan docket:watch {token or name}` follows a run and its children in a terminal until it finishes: the root's progress and children roll-up, then one line per child with its status, progress and latest log code (`--depth` levels, `--interval` seconds). It exits `1` when the run failed or was cancelled. (#14)
- `<DocketTree :run>`, in the unstyled and kit sets, shows a run's progress bar with its direct children underneath: each child's name, state, progress and latest log entry. It reads the children page whenever the root's revision changes, so it needs no timer beyond `useDocketRun`. `useDocketChildren()` and `childState()` give the same data for your own layout. (#14)

### Changed

- The docs now describe only what Docket ships plus the 0.9 console and tree surfaces. The React, Blade and Livewire surfaces, the watch page, capability mode and external workers are no longer planned (#16 closed); loop warnings moved to the backlog (#15).

### Fixed

- The runs list checks each row inside the app's `contextUsing()` hook for that row's run, as a single run's routes do. Before, the hook ran once with no run, so a hook that enters the run's tenant entered none, and a tenant-scoped policy such as `SubjectRunPolicy` failed or hid every row. The hook now also runs once per candidate row on the list.
- With an in-memory SQLite default connection, as in most app test suites, Docket now shares that connection instead of opening a second one that cannot see the app's tables. Apps no longer need `DOCKET_DB_CONNECTION` in `phpunit.xml`; setting it still works. File-backed and other databases keep their separate connection.

## [0.8.3] - 2026-12-10

Features affected: a copy of the Vue composables published with `--tag=docket-vue` in an app that formats its own JS and runs tey/standards.

### Fixed

- A published `run.ts` keeps passing tey/standards' `inertia.pure` check after the app's formatter rewraps it. The `X-Requested-With: XMLHttpRequest` header was on the `fetch` line, and a wrap moved it more than one line below the marker. It is now its own statement with its own marker.

## [0.8.2] - 2026-12-10

Features affected: the Vue composables and components (both sets) in an app with its own HTTP client or that runs tey/standards.

### Added

- A `request` option on `useDocketRun()` and `useDocketRuns()`, and a `request` prop on `<DocketRunDialog>`, `<DocketRunModal>` and `<DocketRunsWidget>` in both sets, route Docket's poll, retry and list calls (and the fresh-link read before a download) through the app's own HTTP client. It takes `(method, url)` and resolves to `{ ok, status, headers.get(), json() }`, which a `fetch` `Response` already is. Unset, it is `fetchRequest`: `fetch` with the session cookie and the XSRF header, as before. The `DocketRequest` and `DocketResponse` types and `fetchRequest` are exported from `@/docket`. (#50)

### Fixed

- The published composables pass tey/standards' `inertia.pure` check in an app: Docket's one `fetch`, now in `fetchRequest`, carries an `// inertia.pure: package` marker, so a copy published with `--tag=docket-vue` or used by the kit set no longer needs allowlisting. Before, `useDocketRun.ts`, `useDocketRuns.ts` and `run.ts` reported five hits. (#94)

## [0.8.1] - 2026-12-10

Features affected: the kit-drawn components (`--tag=docket-kit`) in an app that runs tey/standards.

### Fixed

- The kit-drawn set (`--tag=docket-kit`) passes tey/standards' `ui.action-group` check in a kit app: `DocketRunDialog`'s Download and View, `DocketRunModal`'s footer actions and a `DocketRunsList` row's output and help links now sit in the kit's `ActionGroup` instead of a plain `div`, `span` or slot, so the gap between the dialog's and the modal's buttons is the kit's 12px. Re-publish with `php artisan vendor:publish --tag=docket-kit --force`; it needs tey/kit 0.21 or later, which has `ActionGroup`. (#90)
- `DocketRunsList` in the kit-drawn set had no space between its `SectionHeader`'s `:count` and `:level` attributes, a template parse error that Vue tolerates but Prettier and ESLint flag. (#91)

## [0.8.0] - 2026-12-10

Features affected: the published Vue components, run polling and streaming, stale runs, and apps on immutable dates.

Upgrading: no migration is needed. `--tag=docket-vue` still publishes the unstyled components, now without the package's test files. An app on tey/kit should publish `--tag=docket-kit` and import from `resources/js/docket/kit` instead of styling the `data-docket-*` hooks.

### Added

- A tey/kit-drawn set of the Vue components, published with `--tag=docket-kit` into `resources/js/docket/kit`: `DocketProgress`, `DocketRunDialog`, `DocketRunModal`, `DocketRunsList` and `DocketRunsWidget`, with the same props, events and slots as the unstyled set. Steps draw as the kit `Checklist`, a known total as `Meter`, counts as `Badge`s, a failure as an `Alert` with Retry, Download as the one primary `Button`, the modal as the kit `Modal`, and the runs list as a kit `List` with tone badges, in light and dark. Apps on the kit should use it instead of styling the `data-docket-*` hooks. (#81)
- `docket.limiter_store` (`DOCKET_LIMITER_STORE`) names the cache store that throttles polls of a run and of the runs list. Unset, it stays the default store, which on a database cache costs several queries per poll; `redis` moves them off the database, and `array` turns the limit off. (#73)
- `Docket::contextUsing(fn (Closure $next, Request $request, ?Run $run) => …)` wraps every request to Docket's routes, and each event-stream tick, in the host's context, given the run its token names (null on the runs list). Docket finds the run without that context, so the hook can enter the run's tenant before the policy checks and the response run. Apps with tenant-scoped models no longer need a Run policy that reads around their tenancy. `streamContextUsing()` still works for streams; `contextUsing()` wins when both are set. (#84)

### Changed

- `--tag=docket-vue` publishes only the unstyled components and the helpers (`.vue` and `.ts` files), not the kit-drawn set or the package's own `*.test.mjs` files. (#81)
- Reading a run fails it as `run.stalled` once it is past its stale interval, the same check `docket:prune --stale` makes: its poll and stream routes and `Docket::find()` do it, once, under a row lock. An app without a frequent scheduler (one that hibernates between requests) now answers a dead run as failed on its next poll instead of after the next prune. (#85)

### Fixed

- In an app that uses immutable dates (`Date::use(CarbonImmutable::class)`), `docket:prune --stale` never failed a stale run, because its check only accepted mutable Carbon dates, and the runs list (`GET /docket/runs` and its stream) failed with a TypeError. Both now accept any Carbon date. (#86)

## [0.7.3] - 2026-11-17

Features affected: runs started with an idempotency key.

### Added

- `findByKey($key)` and `findByKeys($keys)` on a pending run (`Docket::name('listing.read')->findByKey('listing:1')`) find the unexpired run an idempotency key started, under the same rule as starting it: per initiator (`by()`, or the signed-in user) unless `shared()`. Not shared and nobody to attribute it to finds nothing. `findByKeys()` returns a collection keyed by the keys you passed, leaving out keys with no run. Keys are stored hashed with the run's name and initiator, so a raw `docket_runs.idempotency_key` query only matches if an app rebuilds that hash; use these instead.

## [0.7.2] - 2026-11-17

Features affected: runs on an integer-keyed subject (`HasRuns`), on PostgreSQL behind a transaction pooler.

### Fixed

- `HasRuns::runs()` and `latestRun()` compare `subject_id` as the string the column stores, for a single model and when eager-loaded. On PostgreSQL with emulated prepares (PgBouncer, Neon, Laravel Cloud's pooler), an integer-keyed model's runs failed with `SQLSTATE[42883] operator does not exist: character varying = integer`. The legacy idempotency-key and unique-run lookups compare `initiator_id` as a string too. A new CI job runs the run-lookup tests on PostgreSQL with emulated prepares.
- Read a model's progress through Docket (`$model->runs()->named(...)`, `$model->latestRun`, `Docket::find`, `Docket::snapshot`) rather than querying `docket_runs` directly: those lookups get this handling.

## [0.7.0] - 2026-11-15

### Changed

- Links in the published views that open a new tab (View in `DocketRunDialog` and `DocketRunModal`, a row's output and help links in `DocketRunsList`) now end with an up-right arrow and a visually hidden "(opens in new tab)", so a published copy passes tey/standards' `ui new-tab` rule. The arrow is an inline SVG, hidden from screen readers and styled through `data-docket-new-tab`; the text uses Tailwind's `sr-only`. Both come from a new published component, `ExternalLinkIcon.vue`. (#74)

### Upgrade note

- Applications that published the Vue components with `--tag=docket-vue` and haven't edited them: after upgrading to 0.7.0, re-publish with `php artisan vendor:publish --tag=docket-vue --force`. `--force` overwrites every file in `resources/js/docket`, so take the change into an edited copy by hand: publish without `--force` to add `ExternalLinkIcon.vue`, import it, and end each `target="_blank"` link's text with `<ExternalLinkIcon />`. (#74)

## [0.6.9] - 2026-11-10

### Fixed

- `DocketRunsList` separates a row's label, step, message and reason, and a failed child's label and reason, with explicit spaces (`{{ ' ' }}`), so they no longer run together after an application publishes the component and its formatter puts each span on its own line. (#69)

## [0.6.8] - 2026-11-10

### Fixed

- `useDocketRuns` no longer runs a 1 s timer. It schedules one timeout to the soonest finished row's `linger_until`, keeps no timer while nothing lingers or the tab is hidden (resuming when it is shown), and keeps the current list when a poll returns the same rows and cadence, so an idle list doesn't re-render. (#66)

## [0.6.7] - 2026-11-04

### Security

- A `shared()` run reused during an HTTP request with nobody signed in skipped the `view` policy, so a guest could be handed a run started by someone else. The guest now meets the policy through `Gate::forUser(null)`: a policy taking a non-nullable user refuses (an `AuthorizationException`), and a `?User` policy can admit guests. Console and queue processes still skip the check. A webhook (an HTTP request with no user) that should reuse a shared run must say so with `->shared(system: true)`.

### Upgrade note

- Webhook and other unauthenticated HTTP endpoints that rely on `shared()` reuse: add `system: true`, or give the run's policy a nullable user.

## [0.6.6] - 2026-11-04

### Security

- `idempotencyKey()` was keyed by run name and key only, so two users sending the same key got one run. The key is now per initiator, like start-or-reuse, unless the run is `shared()`. (#63)
- With no initiator (a guest, a command, a job, a webhook), every caller shared one start-or-reuse identity, so `unique()` reused runs across guests, and across tenants when there was no subject. An unattributed dispatch that isn't `shared()` now never reuses: it starts a fresh run, without throwing, for both `unique()`/`uniqueBy()` and `idempotencyKey()`. (#63)

### Upgrade note

- An idempotency key stored before 0.6.6 is still honoured, but only for the user who used it.
- Unattributed callers (commands, jobs, webhooks, guest requests) that relied on `unique()` or `idempotencyKey()` to de-duplicate must now add `->shared()`, with a subject and/or a `uniqueBy()` scope that fits. A shared run is handed to a signed-in initiator only if the `view` policy admits them. A system dispatch has no viewer, so it skips that check; viewers still meet the policy in `snapshot()` and the package routes. (#63)

## [0.6.5] - 2026-11-04

### Security

- Start-or-reuse (`unique()`, `uniqueBy()`) matched on name and subject only, so one user could be handed another user's active run, and with no subject the run name alone crossed users and tenants. `snapshot()` as a modal prop then carried that run's state to the wrong user. The match now includes the initiator, so each user gets their own run. `->shared()` opts in to reusing someone else's run, and that reuse throws `AuthorizationException` for a viewer the run's `view` policy doesn't admit. `$ticket->snapshot()` and `Docket::snapshot()` throw `AuthorizationException` when the signed-in user may not view the run. (#62)
- `$run->outputPath()` turned a name of `.` or `..` into the run's folder or its parent. Leading dots are now dropped, and an empty result becomes `output`. (#62)

### Upgrade note

- Reuse is per initiator by default. Work that several users should share (a report about a workspace, say) needs `->shared()` and a `view` policy, such as `SubjectRunPolicy`, that admits everyone it is reused for. A run started before the upgrade is still found by its name, subject and initiator, so an in-flight run keeps being reused by the user who started it. A shared run without `uniqueBy()` keeps the key earlier versions stored. A caller that hands `snapshot()` a run the user can't view now gets an exception instead of the state. (#62)

## [0.6.4] - 2026-11-04

### Fixed

- The `stepper` variant of `<DocketProgress>` no longer adds its own "Try again" button beside the host's actions. `retry` now defaults to off for `stepper` and on for `bar` and `minimal`, as before; pass `:retry="true"` to keep it. (#61)
- After a failure, the stepper lists only the steps up to the failed one and drops the actions step, instead of showing later steps as pending next to disabled success actions. (#61)
- A failed step no longer shows its raw error code. It shows `failures[code]` (a new prop, like `steps`), else the server's checklist reason, else a generic message. (#61)

### Added

- Run in a modal: the host's controller starts or reuses the run and hands the dialog its snapshot, in one request.
  - `->uniqueBy(...$values)` starts the run or returns the active one with the same name, subject and extra values (a format, a period). It implies `unique()`, and the unique database key means two racing starts never create two runs. (#61)
  - `$ticket->snapshot()` and `Docket::snapshot($runOrTicket)` return the full first snapshot for a page or modal prop (token, `links.poll`, `links.stream`, `steps`, `checklist`, `failure`), so the first paint needs no fetch. Snapshots gain `links.stream` and `failure` (`{ step, code, reason }`, once, for a failed run). (#61)
  - `<DocketRunDialog :run>` is the dialog body. It paints the snapshot, streams the run (falling back to polling), and has a `steps` slot (`items`, `enabled`, `finished`) for a checklist component and an `actions` slot (`download`, `retry`). A failed run shows only the failed step, one alert with the server's reason and Retry, with no download and no duplicated text. (#61)
  - `$run->outputPath($name, $directory)` gives each run its own storage path, `{directory}/{run id}/{name}`, so two builds never write over each other's file. (#61)

## [0.6.3] - 2026-11-04

### Fixed

- `failed_children` checked each child's `view` policy against the signed-in user, while the runs list checks its given viewer. `Run::failedChildren(?Authenticatable $viewer)` and `RunList::row(..., $viewer)` now take the viewer, so list rows and stream ticks check the same user as the rest of the row; snapshots still use the signed-in user, as their links do. (#60)

### Upgrade note

- `required` defaults to `false`, and the 0.6.2 migration gives existing rows `false`. Children dispatched before you upgrade, including ones still in flight at deploy, count as optional: if they fail, their parent finishes `partial` rather than failed. Only children started with `->required()` after the upgrade fail their parent. (#60)

## [0.6.2] - 2026-11-04

### Added

- The parent decides what a child failure means. `->required()` on a child run (`Docket::required()->run(...)`, `Docket::job($job)->required()->dispatch()`) makes its failure the parent's: the parent fails with the child's error code and params, plus `child`, the trail back to it, through any number of required levels. A child that isn't required (the default, unchanged) leaves the parent to finish `partial`. Publish and run the new migration (a `required` column). (#59)
- Snapshots and runs-list rows gain `failed_children`: the direct children that failed, each with its `label`, `required`, `code` and the `reason` to show (from `docket.runs.reasons`, else `docket.runs.copy.reason`), at most 20 and only those the viewer may view. The `checklist` adds each failed optional child as a `skipped`, `required: false` item with its reason, so a checklist reads "done with problems" rather than blocked; a required child's failure already shows on the failed step. `<DocketRunsList>` lists the failed children. (#59)

## [0.6.1] - 2026-11-04

### Security

- `$run->outputLink()` accepted protocol-relative (`//other.host/…`) and backslash (`/\other.host`) links, which browsers open on another host. It now accepts only an absolute `http(s)://` URL with a host and no user info, or a path on this host (`/` not followed by `/` or `\`), and rejects whitespace, control characters and backslashes. (#58)
- Event streams ran their checks after the request's middleware had restored its context, so a tenant or other ambient state set there was gone when the runs list's `scopeUsing()` scope and the `view` policy ran. `Docket::runs()->streamContextUsing(fn (Closure $next, Request $request) => …)` now wraps each tick of both the runs-list stream and a run's stream, so the host can re-enter its context. Scopes and custom policies should read the `$viewer` and filter they are given rather than ambient state. (#58)

### Fixed

- An unmapped failure no longer shows its raw error code to people: list rows and checklist items fall back to `docket.runs.copy.reason` ("Something went wrong."), and carry the code in a separate `code` field for logs and support. (#58)

## [0.6.0] - 2026-11-04

### Fixed

- A run no longer shows every step done before its result is there. The status was committed before `then()` callbacks and `RunFinished` listeners ran, and those often record the output, so a stepper could show all checks with Download and View still unavailable. A finished run is now `settling` until they finish (at most `docket.settle_seconds`, 30): the snapshot gains `settling`, keeps `poll_after_ms`, and keeps the last step `active`; streams stay open, and `finished()` and `succeeded()` in the Vue helpers wait for it. The runs list shows it as `finishing` ("Finishing…"). (#56)

### Added

- Runs in progress: `GET /docket/runs?name=…` (`docket.runs`) lists the runs of one name, optionally about one subject, that are active or just finished, as display-ready rows decided on the server: label, current step, state, copy, failure reason, and output and help links. Every row passes the run's `view` policy; `Docket::runs()->scopeUsing()` narrows the query and `->describeUsing()` adjusts rows. It is bounded by `limit` and `docket.runs.scan`, and a new migration adds the indexes it reads. `GET /docket/runs/stream` pushes the list as Server-Sent Events. (#56)
- Stuck runs never vanish from the list: past `docket.runs.slow_after` a row is `slow` ("Taking longer than usual"); past its timeout (`docket.runs.timeout_after`, else the run's stale interval) it is `timed_out` with a reason and an optional `docket.runs.help_url` link. Finished rows linger for `linger_seconds` (failed ones for `failed_linger_seconds`), then drop off. (#56)
- `useDocketRuns(filter)` (headless: the server's rows and the connection state), `<DocketRunsList>` (renders rows as given) and `<DocketRunsWidget>` (both together). Polling is fast while a row is active, slow while idle and paused while the tab is hidden; `mode="streamed"` uses the run stream's transport, now exported as `openEventStream()`, with the same polling fallback. Publish and run the new migration. (#56)
- The snapshot gains `checklist`: the steps as server-driven checklist items (`key`, `label`, `state`, `detail`, `reason`, `required`, `action`), with the failure reason as text from `docket.runs.reasons`. In `stepper`, `<DocketProgress>` and `<DocketRunModal>` take a `steps` slot given `items`, `enabled` and `finished`, so an app can draw the steps with its own checklist component; `checklistItems(run)` maps an older snapshot. Docket takes no UI dependency. (#56)
- `$run->outputLink($url, $label)` records where a run's result lives in the app (an http(s) URL or a path); the runs list offers it on the done row in place of the file link. A nullable `output_link` column, in the same new migration. (#56)
- A list row for a run that failed or finished partial because a child failed shows the failing child's own reason, followed down the tree, instead of the generic `run.child_failed` copy. (#56)

## [0.5.0] - 2026-11-04

### Added

- Named steps: `$run->steps(['prepare' => 'Preparing data', ...])` declares a run's steps up front, and the snapshot gains `steps: [{key, label, status, error?}]` (`pending`, `active`, `done`, `failed`), the same in polling and streamed mode. Advancing a step marks the earlier ones done; a failure marks the current step failed with the error code. Existing fields are unchanged. Publish and run the new migration (a nullable `steps` column). (#54)
- `<DocketProgress>` and `<DocketRunModal>` take `variant`: `bar` (the default, unchanged), `stepper` (every step, with a spinner, checks, an inline error, and a last step for the actions) or `minimal` (a spinner and the current step). (#54)

## [0.4.0] - 2026-11-04

### Added

- Streamed mode: `GET /docket/runs/{token}/stream` pushes the run's snapshot as Server-Sent Events whenever its revision changes, with a heartbeat comment, `X-Accel-Buffering: no` and an `end` event when the run finishes or after `docket.stream.seconds` (60). It runs the same `view` policy as the snapshot. `useDocketRun(source, { mode: 'streamed' })` and `<DocketRunModal mode="streamed">` follow it, reconnect after a timeout and fall back to polling on any stream error or when `EventSource` is missing. Polling stays the default. (#52)
- A browser that opens an expired or invalid output link sees a short "This link has expired" page (403) with a way back, set by `docket.expired_link.url` and `.label`; publish the view with `--tag=docket-views`. JSON requests keep the JSON error. (#52)

## [0.3.0] - 2026-11-03

### Added

- A run can record the file it produced with `$run->output($path, $disk, $name, $mime)`. The snapshot gains `output` (name, type and size, never the location) and signed, short-lived `links.download` (attachment) and `links.view` (inline, for PDFs, images and plain text only), streamed from the disk and checked by the run's `view` policy. `docket.output_link_ttl` sets their lifetime. (#48)
- Vue components ship with the package: `php artisan vendor:publish --tag=docket-vue` copies `useDocketRun`, `<DocketProgress>` and `<DocketRunModal>` to `resources/js/docket`. The modal shows progress, then Download and View, and starts the download through a hidden GET form aimed at a hidden frame, so the page stays put even when a link has expired. `useDocketRun` reads a run once when handed a ticket that already finished (a sync queue, or work that was reused), so its output and links arrive. (#48)
- Publish `resources/adoption/surfaces.json` (adoption surfaces format 1) so standards:adoption can read whether an app tracks queued work through Docket, hand-rolls job tracking, or has no queued jobs. A test keeps every `@api` class listed. (#46)

## [0.2.0] - 2026-10-28

### Fixed

- Carry the current spatie/laravel-multitenancy tenant through work dispatched inside a database transaction, so a job enqueued after the outer commit keeps the tenant it was dispatched in, even when the tenant block ended first. The tenant current at commit is restored afterwards. Without the package, or with no current tenant, dispatch is unchanged.

### Added

- Prune stale and expired runs on separate schedules with `docket:prune --stale` and `--expired`, while keeping both jobs enabled when neither or both options are supplied. (#39)
- Scope run access through an opt-in subject policy and tenant resolver, retaining initiator-only defaults and Laravel's view/update permissions. (#38)

## [0.1.1] - 2026-10-15

### Fixed

- Handle empty current-run stacks explicitly and avoid the deprecated object-storage membership method. (#37)

- Keep generated database connections stable during migration default switches so failed migration writes roll back on the same connection. (#33)
- Create the run primary key before its self-referencing foreign keys when migrating PostgreSQL databases. (#35)

## [0.1.0] - 2026-10-14

### Added

- Preserve defaults under partial route configuration, omit ticket and snapshot route links when routes are disabled, and document SQLite transaction limits and database queue failure cleanup. (#31)
- Find stored runs by read token with `Docket::find()`, correct the installation and fake response examples, and document shared SQLite in-memory connections for tests. (#29)
- Add long-running worker hygiene and query-bound regression coverage, batch tree-log and ancestor fingerprint reads, and reuse each ticket's serialization run without caching permissions. (#13)
- Add the runs, items and logs schema, models, status enums, `HasRuns`, progress value and v1 status snapshot on Docket's database connection. (#4)
- Dispatch jobs, closures, batches and chains through Docket with after-commit enqueueing, unique and idempotent runs, completion callbacks, lifecycle events and read-token-only JSON tickets. (#5)
- Run closures inline with in-process ticket results, durable exception and rollback records, and a scoped current-run stack that resets at queue and Octane boundaries. (#6)
- Report progress, logs, item outcomes, results and checkpoints from inline and queued work, with `Docketable`, lazy tracking, added jobs, cancellation safe points and stable `ItemFinished` events. (#7)
- Track child runs with parent/root relations, policy-filtered trees, atomic progress and status roll-up, detached children and completion that waits for the tree. (#8)
- Cap nesting depth, start independent linked runs, and rescue exact recursion and continuation loops with durable fingerprints, repeat opt-outs and reported `LoopDetected` events. (#9)
- Cancel runs cooperatively, retry retained work with inherited successes and checkpoints, and prune expired runs after `RunExpiring` while failing stale work as `run.stalled`. (#10)
- Fake dispatches and inline runs with `Docket::fake()`, assert reported work with `FakeRun`, and attach isolated fake runs to jobs with `withFakeDocket()`. (#11)
- Read snapshots and cursor-paginated items, logs and children through policy-checked JSON routes, with initiator-only defaults, private responses, polling limits and authorized cancel/retry controls. (#12)
