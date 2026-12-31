---
paths:
  - "tests/**"
  - "phpunit.xml"
---

# Pest on the shared, never-rolled-back test database

- The dev DB is the test DB and nothing rolls back.
  - Truncate the GLOBAL tables you write or assert on (e.g. `plans`, `plan_features`, settings, `audit_logs`) in `beforeEach` via `DB::connection('pgsql_admin')->statement('truncate <table> restart identity cascade')`. `seedTenancy`'s cascade does not reach them.
  - Never hardcode a UNIQUE value; factories use random/ULID values.
- A TestCase advisory lock serializes Pest runs; still, don't start a full run while a subagent is running Pest.
- `phpunit.xml`: every value is a forced `<env>` + `<server>` twin (Laravel reads `$_SERVER` first) — keep new values in that form.
- Red first: read the failure and confirm it shows the bug's symptom — a TypeError or harness error is not a valid red.
  - New features too: run the new tests red before writing the implementation. Tests first run only after the code was written get checked by hand-made mutations instead.
- Before adding tests, grep by module/directory name, not only the class name: HTTP-level tests exercise classes without importing them.
- Assertions:
  - jsonb read back → compare by content (`toMatchArray`), not `toBe` (jsonb normalizes key order).
  - One printed line → one `expectsOutputToContain` holding the whole substring.
  - Query budgets across two renders → warm up after any grant/role change (Spatie flushes its cache: +2 queries).
- Arch tests: never put an ARRAY on the expectation side under negation — `expect([A, B])->not->toUse(X)` passes as soon as ONE namespace is clean. Loop one rule per namespace; arrays on the target side are fine.
- A case one second past a time limit (expiry, clock-drift window) is exact only on a frozen clock: freeze in `beforeEach` (`$this->freezeSecond()`) and build the input from `now()`, never `time()`, or a tick between building and checking flips the result on a slow runner.
- Environment-guard tests (e.g. PHP upload ceiling ≥ media cap) fail on runners not configured like dev/prod — fix the runner config, never weaken the guard.
- The full suite takes ~5–6 minutes.
  - `composer qa` disables the process timeout; for `composer exec pest` pass `-e COMPOSER_PROCESS_TIMEOUT=0`.
  - A piped run's exit code is the last stage's — read the `Tests:` line.
- Top-level helpers and constants in a Pest file get a file-specific prefix, after a grep of `tests/` for the name: every file loads into one process.
- Before changing shared markup, a lang string, a validator, a limiter or a snapshot shape, grep `tests/` for the old strings and selectors and update every hit in the same commit.
- A new query, listener or job on a hot path: run the pinned query-count tests first and keep it to one batched statement.
- A flow that gains a mail or a queued job: update the tests that count `mail_logs` or assert `Queue::assertNothingPushed`.
- A test that reads shared settings state sets that state itself.
- What a file leaves behind outside the tables it truncates reaches every later file of its CI lane, and the lanes change whenever the shards are balanced again, so the failure looks random.
  - A test that travels in time and writes counters by day leaves them on that date: a test that sums a range of days clears every day of the range first, not only today.
  - A test that writes platform settings (the platform's mail server above all) truncates `platform_settings` in `afterEach`: with a mail server left there, later files send their platform mail another way.
  - Red in one lane only: run that lane's earlier files together with the failing one before calling it flaky; a rerun of the same shards gives the same order.
- After merging main, recompute running counts (budgets) as main's value plus the branch's own raise, even on a clean merge. A new admin preview screen goes in the file of its area under `tests/Tools/AdminPreview/` (`RenderAdminPreviewTest` runs them in order) and needs no list or count: the axe scan reads the folder.
