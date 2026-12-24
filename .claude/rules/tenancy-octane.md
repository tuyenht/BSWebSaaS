---
paths:
  - "app/Modules/Tenancy/**"
  - "app/Modules/*/Console/**"
  - "app/Providers/**"
  - "config/octane.php"
  - "config/tenancy.php"
  - "tests/Concurrency/**"
  - "app/Modules/Identity/Support/SupportSession.php"
  - "app/Modules/Admin/Http/Middleware/EnforceSupportSession.php"
---

# Tenancy + Octane

- Loops over tenants/rows inside `Tenancy::enter` catch `Throwable` per row. `enter` wraps the loop in one transaction, so an escaped exception rolls back that tenant and, in a hand-written loop over `siteIds()`, aborts every later one — forever, for a cron.
  - `Tenancy::eachSite` does the per-site part itself: a fault rolls back that site only, is reported once with the site id, and the sweep goes on; at the end it throws `SitesFailed`, which a command catches to print what was done and return a failure code. Count in its `kept:` callback (runs after the site's commit; returning true gives the site another turn, for batches), never in the work. A transaction the work left open, or ended itself, is that site's fault: what is open is rolled back before the next site. `putOff:` lets a command leave a site for its next run (a lock conflict) without failing. Three things stop it at once: a broken isolation assertion, a transaction that cannot be rolled back, and a lost connection, also one the work caught and went on from (Laravel opened a new session behind its back); a failure that only reads like a loss does not, because the connection is asked first.
  - A catch alone keeps later rows working only when each row also runs in its own savepoint (`DB::transaction` per row). In PostgreSQL the first failed statement aborts the whole transaction: without the savepoint every later row fails (25P02), and `enter` rolls the whole site back at the end, with a warning in the log.
- `Tenancy::enter` notices a transaction PostgreSQL aborted (a failed statement the code caught and swallowed) only through the failed-statement count of the pgsql connection (`TrackedPostgresConnection`); it then rolls back the Laravel way, so after-commit work is dropped and after-rollback callbacks run. Never send a statement on the raw PDO handle (`getPdo()`) in `app/`: it would go uncounted (`tests/Arch/DatabaseConnectionTrackingTest.php`).
- A request that ends in a fault is rolled back too: the router turns the exception into a 5xx page before `Tenancy::enter` sees it, so `enter` checks the response (an attached exception and status ≥ 500), rolls back the same way and logs one info line. A bare `abort(419)` counts as a fault as well, because Livewire answers a `TypeError` in a screen with it: never abort with 419 in our code. Refusals (302, 403, 404, 422, 429, an expired page or an ended sign-in) and a 5xx returned without an exception commit. A sign-in made in a transaction that rolls back is undone (`UndoSignInOnRollback`). Mail about a row written in the request waits for the commit (`->afterCommit()`), except the owners' notice of a support session: it is queued before the commit, so no session opens without it. The audit row of a refused try (`AuditService::REFUSALS`) is written again after the rollback: add a new kind of refusal to that list. In an after-rollback callback use a plain statement, never `DB::transaction` on the same connection: at level 0 its commit would run the after-commit work of the transaction that just rolled back, and inside a savepoint its failure would run the callbacks again.
- Octane keeps singletons between requests.
  - No request state in singletons or static properties.
  - A per-request `config([...])` change to an already-built service (e.g. `session.cookie`) is a no-op. Act on the resolved object and verify with a live request, not a config-value test.
  - A request that ends in a worker error (its answer could not be sent, or its terminate step threw) skips `RequestTerminated` and `OperationTerminated`. Anything reset only there must also be reset on `WorkerErrorOccurred`, in `config/octane.php`, before `ReportException` (`tests/Feature/Tenancy/FailedRequestLeavesNothingTest.php`). Packages listen to `OperationTerminated` themselves and miss a worker error too: laravel/ai keeps its on-demand providers (spatie/laravel-permission's team is covered, `FlushRbacTeamContext` forgets it).
- CI's `ContextIsolationTest` only interleaves sites over one pooled connection. When changing tenancy middleware, Octane listeners or site resolution, also run the real worker-pool hammer: `docker compose run --rm --no-deps app bash tests/Concurrency/octane-hammer.sh`.
  - ⚠ It runs `migrate:fresh` on the shared dev/test DB and takes no Pest lock.
  - Run it only when no Pest run or other session is using the DB, and with the owner's OK.
  - It covers the storefront, support sign-in (one staff member per site, signed in as its owner, two cookie jars) and a permission taken away by another process (every worker must refuse it at its next request). It reports FAIL (server error) apart from LEAK (wrong site's content) and STALE (a removed permission still worked).
  - Run it too when changing the permission cache (`VersionedPermissionRegistrar`, `SyncPermissionCache`).
  - It needs `public/build/manifest.json`: in a worktree, copy the dev tree's built assets in first. Afterwards run `docker compose restart pgbouncer`, because `migrate:fresh` leaves stale prepared plans.
  - Restart PgBouncer BEFORE it too when Pest or a migration ran since the last restart: twice on 02–03/10 the hammer stopped right after its `migrate:fresh` (no sites, no permissions) and passed on the next run after a restart. A failing setup step now prints its error.
  - Also run it when changing support sign-in (`SupportSession`, `EnforceSupportSession`).
- D14 (PgBouncer transaction mode + prepared statements) is exercised only by local Pest runs (dev `DB_HOST=pgbouncer`); CI talks to Postgres directly.
