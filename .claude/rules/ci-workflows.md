---
paths:
  - ".github/workflows/**"
  - ".github/dependabot.yml"
  - "package.json"
  - "pnpm-workspace.yaml"
  - "composer.json"
  - ".lighthouserc.cjs"
  - "scripts/**"
  - "tests/**"
---

# CI workflows

- Runners are pinned (`ubuntu-24.04`); move the pin deliberately, in its own commit.
- A job that calls `artisan` directly (not through Pest) must set every fail-closed env var `phpunit.xml` provides (`AUTH_PASSWORD_PEPPER`, `SETTINGS_ENCRYPTION_KEY`).
- `setup-php` mirrors `docker/frankenphp/conf.d/app.ini` (upload limits) — environment-guard tests depend on it.
- CommonJS config files are named `.cjs`: `package.json` is `"type": "module"`, so a `.js` `module.exports` silently loads as `{}`.
- `actions/upload-artifact@v4` skips dot-prefixed paths unless `include-hidden-files: true`. Optional steps (reports, uploads) get `continue-on-error: true`.
- Workflow changes are proven on the PR's own run; never merge before it is green.
- Pest runs as twenty-four shards in six jobs of four lanes each (`Pest job 1` … `Pest job 6`; the matrix list and `PEST_LANES` in `ci.yml` are the only two numbers, the shard total is their product), plus the Arch suite as a job of its own (2G: its rules parse and keep the whole code base, 861M measured 15/11/2026), beside a `static` job (pint, phpstan, lang:check). A lane is an ordinary `pest --exclude-testsuite=Arch --shard=K/24` process (split by the class times in `tests/.pest/shards.json`, which holds one time per class and so serves any shard count; 1G each; `--shard` lists the suite in a child `php` that ignores the command's `-d`, so `scripts/ci-pest-lanes.sh` gives it the same 1G through an extra ini file on `PHP_INI_SCAN_DIR`). `fail-fast: false`, 20 minutes a job. Lanes are kept apart by `scripts/ci-pest-lanes.sh`: a database each (`CREATE DATABASE … TEMPLATE` of the migrated one, checked equal by `scripts/ci-lane-databases.sh`; the suite's advisory lock is per database), a Valkey each (the service for lane one, a container on the next port for the others), a copy of the working tree each, and a `TMPDIR` each. A test that touches shared state outside those (a cluster-wide role, a fixed port, a fixed path outside `TMPDIR` and `storage/`, a database name) breaks that isolation: make it read its own connection config instead. Each lane's log is printed in full in its own group by `scripts/ci-print-lane-logs.sh` (the step runs even after a timeout); the job fails when any lane fails, and one red lane never stops the others. The job named `Guardrails (pint · phpstan · pest · migrate)` only gathers their results: keep that name: branch protection may require it (our token cannot read the protection settings), and deploy scripts read the run-level conclusion. When a lane log prints the WARN that `shards.json` is out of date, or a job nears its limit, rebuild the file from green full runs on `main` (`python3 scripts/ci-shard-timings.py <run-id> <run-id>`) in its own commit; when the slowest job still passes 12 minutes, add shards (another entry in the matrix list, or a different `PEST_LANES`; the scripts and the totals follow). Never raise one job's limit to hold the whole suite again. A job that shows "cancelled" with `Tests: N passed` in a lane log ran out of time: compare the runner `Image` line before hunting a regression.
- When CI runs: on a pull request (jobs chosen by the `changes` job from the changed paths), every night on the head of `main` (every job) and by hand (`gh workflow run ci.yml --ref <branch>`, every job). A merge to `main` starts no run; a deploy needs a full run on the exact commit (`docs/runbooks/prod-deploy.md`).
- The `changes` job skips work only for paths it names: documents skip every job; the four Pest suites, their shard times (`tests/.pest/*`) and the host-side `scripts/*.py` / `scripts/*.sh` skip `cwv` and `admin-a11y` only. Any other path runs everything. Before a job, script or test starts reading a path on that list (a test that reads `docs/`, a CI step that runs a `scripts/*.sh`), take the path off the list in the same commit.
- The `cwv` job's page list lives in three places that must stay equal: `.lighthouserc.cjs` (`url` and the assert matrix), the axe step and the tap-check step in `ci.yml`. `/`, `/lien-he` and `/tin-tuc` come from provisioning the measurement site; every other measured page's path is a `SeedMeasurementSite` constant (the block pages, `POST_PATH`, and since 08/12 `CHILD_POST_PATH` and `PRODUCT_PATH`). A new page joins with LCP/JS at `warn` and accessibility, best practices and SEO at 100 from its first run; it is promoted to `error` for LCP/JS once its own CI samples show headroom. Thresholds change only with the owner's OK.
- A new job gets `needs: changes`, an `if:` that skips only on a literal `'false'` output (`!cancelled() && needs.changes.outputs.<name> != 'false'`) and a `timeout-minutes`.

## Dependabot (`.github/dependabot.yml`)

- npm and composer ignore every semver-major. Expect an advisory fixed only in a new major to stay an alert with no pull request (the docs mark `ignore` as applying to security updates too; not yet seen on a real run). Do that major as planned work. GitHub Actions take majors, one pull request each.
- Every Dependabot pull request runs every job (lockfiles, manifests and workflows fall under the `changes` catch-all). Never add a lockfile or manifest to the skip list to save minutes.
- Dependabot never edits `overrides:` in `pnpm-workspace.yaml` (dependabot-core#16529). Remove an override by hand once its parent ships the fix, and check that no override pins a direct dependency a Dependabot pull request bumps.
- Keep `pnpm-lock.yaml` a single YAML document. Adding `devEngines.packageManager` or `configDependencies` makes pnpm 11 write a second document, and the dependency graph then reads only the first: alerts disappear without a warning (dependabot-core#14919).
