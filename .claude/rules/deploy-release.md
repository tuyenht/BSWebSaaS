---
paths:
  - "scripts/deploy/**"
  - "docs/runbooks/prod-deploy.md"
---

# Deploy scripts and release files

- One release a day, cut from `main` at 13:00 (Vietnam), at most 15 merged PRs or 150 changed code files; urgent and security fixes at once (`CLAUDE.md` §8 step 10). Count before writing the release file: `git rev-list --count <OLD>..<TARGET>` and `git diff --name-only <OLD> <TARGET> -- app resources database config routes bootstrap lang scripts composer.lock | wc -l`.
- Under `pipefail`, count with `grep -c` and read an HTTP status with `curl -w '%{http_code}'`; a pipeline never ends in `grep -q` or `head` (the early exit raises SIGPIPE).
- A smoke line captures its value with `code=$(...)` (never `read … < <(...)`), asserts only what holds for any prod data, and matches an exact, place-specific marker. Re-check every line copied from the previous release file.
- Every gate that tells a person how to clear a stop: check that the remedy brings the gate's count to 0.
- After editing the engine, run its suite (`bash scripts/deploy/tests/run.sh`, about 4 minutes; CI runs it too, job `deploy-engine`) and `tests/Unit/Deploy`.
- After editing an engine `*_SQL` string or query, run `tests/Feature/Deploy/DeployEngineSqlTest.php`.
- Before handing the owner a launch or resume line, run each SQL, path and check against the real target (plan mode, `git ls-tree`) from the folder it will run in, and move a stale `deploy-runs/<OLD7>-<TARGET8>` folder aside after checking prod is still at OLD.
- An owner deploy script is checked with `bash -n` and its sha only; it is never executed, `DRY=1` included.
- Content packs: restore a pack from its base commit before a second merge, and test a retiring change on a site loaded with the previous pack version.
