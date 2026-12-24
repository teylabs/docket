# Working on Docket

Docket (`tey/docket`) is a released Laravel package (0.x) that wraps work in durable runs with tickets, progress and published Vue components. Read `README.md` and the issue before changing code.

## Setup and Gates

Run `composer install`. This is a package, not a Laravel application: there is no root `artisan`, frontend build or database setup. Tests boot Laravel through Orchestra Testbench.

Run every gate before you push:

- `composer validate --strict`: package metadata.
- `composer test`: the Pest suite.
- `composer analyse`: PHPStan with Larastan, for both `src` and `tests`.
- `composer lint`: Pint's Laravel preset (`composer format` fixes style).
- `composer check-docs`: every local document indexed by `llms.txt` exists.
- `npm ci && npm test`: the published Vue components and their TypeScript.

`composer test-coverage` is optional and needs a coverage driver.

CI runs these gates on pushes to `main` and on pull requests. The test matrix mirrors Mod: Ubuntu and Windows, PHP 8.3 and 8.4, Laravel 12 and 13, lowest and stable dependencies; PHP 8.5 runs both Laravel versions with stable dependencies only. Legs on PHP 8.4+ with Laravel 13 run Pest 5; PHP 8.3 and Laravel 12 legs run Pest 4, which Pest 5 can't install on. All 20 matrix legs and every other check must stay green on `main`, including Windows; a red run is fixed forward or reverted at once.

## Conventions

- Follow the [Tey Labs package conventions](https://github.com/teylabs/.github/blob/main/CONVENTIONS.md) and the surrounding code.
- Use the `Tey\Docket` namespace. Reuse Laravel's behaviour and conventions.
- Mark public API `@api` and implementation details `@internal`.
- Test observable behaviour; regression tests must fail without the fix.
- Keep the README honest about what exists. Do not document unreleased APIs as usable features.
- Keep `llms.txt` accurate when its indexed documents change.
- Hand-write user-facing changes under `## Unreleased` in `CHANGELOG.md`, with the issue number. Repository housekeeping needs no entry.
- Use Canadian spelling in prose ("behaviour", "colour", "favour"; "-ize" is fine). Keep code identifiers and quoted framework names unchanged.
- Shared contributing and security policies live in `teylabs/.github`; do not duplicate them here.

## Git and Shipping

- Tey Labs agents ship without pull requests: commit, fetch and rebase onto `origin/main`, run the gates, then push to `main`; if `main` moved, rebase and push again. Stop and ask before resolving a conflict that changes behaviour. Only the docket lead tags and releases.
- Outside contributors open a pull request from a branch off the latest `origin/main`; the docket lead merges it on green CI.
- Commit as `Jasper Tey <jasper@teylabs.com>` with short, imperative, sentence-case subjects.
- **No attribution or trailers:** no `Co-authored-by`, agent thread IDs, "Generated with" lines or agent session links in commits or pull requests.
- Check `git log origin/main..HEAD --format=%B` before pushing and remove any attribution.
- Reference the issue in the commit body (`Closes #N`), and watch CI on `main` to completion.
- This repository is public. Never include secrets, local absolute paths, private application or client names, or internal notes.
