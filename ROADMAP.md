# Roadmap

Docket 1.0 means: any Laravel app can start work that outlives a request, hand the caller a ticket, and show truthful progress, per-item outcomes, cancel and retry from any surface (JSON, Vue and the console), with access checked on every read and every run deleted on schedule. Its public API and JSON contract are frozen and documented.

**Versions are milestones, not dates.** Each release is described in the [changelog](CHANGELOG.md).

## Shipped

- [x] **[v0.1: Runs you can come back to](https://github.com/teylabs/docket/milestone/1).** The run model, dispatch and inline runs, in-job reporting, run trees with roll-up, cancel and retry, staleness and prune, testing fakes, package routes with policy authorization, and the v1 JSON status contract. 0.1.1 fixed PostgreSQL migration ordering.
- [x] **v0.2: Access and pruning.** Tenant-scoped run access through an opt-in subject policy, and prune of stale and expired runs on separate schedules.
- [x] **v0.3: Outputs and Vue.** Runs record the file they produced with signed download and view links, and the Vue components ship with the package (`useDocketRun`, `<DocketProgress>`, `<DocketRunModal>`).
- [x] **v0.4: Streamed mode.** Snapshots pushed over Server-Sent Events, with a polling fallback, and a page for expired output links.
- [x] **v0.5: Named steps.** Steps declared up front in the snapshot, and the `bar`, `stepper` and `minimal` variants.
- [x] **v0.6: Runs in progress.** A server-described runs list (`GET /docket/runs`) with `useDocketRuns()`, `<DocketRunsList>` and `<DocketRunsWidget>`, the snapshot `checklist`, output links and `<DocketRunDialog>`.
- [x] **v0.7: New-tab links and key lookups.** Links that open a new tab carry an arrow and a hidden "(opens in new tab)" label in the published views, and `findByKey()` and `findByKeys()` find the run an idempotency key started.
- [x] **v0.8: The kit set.** A tey/kit-drawn set of the Vue components, a configurable poll limiter store, `Docket::contextUsing()`, stale runs failed on read, and the app's own HTTP client for the composables and components.
- [x] **[v0.9: Console and tree](https://github.com/teylabs/docket/milestone/6).** `Docket::withProgressBar()`, `php artisan docket:watch` and `<DocketTree>` ([#14](https://github.com/teylabs/docket/issues/14)).
- [x] **[v0.10: Finish notifications](https://github.com/teylabs/docket/milestone/7).** `notify()` tells a run's initiator it finished through inertiaui/notifications, and the kit set is deprecated.
- [x] **[v0.11: One Vue set](https://github.com/teylabs/docket/milestone/8).** The kit-drawn set and `--tag=docket-kit` are removed; kit apps use a kit recipe over the composables ([#113](https://github.com/teylabs/docket/issues/113)).

## The countdown to 1.0

- [ ] **[1.0: Stable](https://github.com/teylabs/docket/milestone/4).** A frozen API and JSON contract, a versioning and support policy, complete docs, and a release candidate.

## After 1.0

- [ ] **[1.x backlog](https://github.com/teylabs/docket/milestone/5).** In no particular order and not scheduled, including warn-only loop signals for runs that keep continuing without progress or grow without bound ([#15](https://github.com/teylabs/docket/issues/15)).
