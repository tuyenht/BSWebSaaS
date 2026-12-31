# Prod deploy engine

One reviewed engine (`deploy.sh`) runs every prod deploy; each deploy adds only a small release file
(`releases/<old7>-<target8>.sh`: data plus one-off commands). It replaces the hand-written script per deploy.
The steps and their order are those of `docs/runbooks/prod-deploy.md`, which stays the reference.

## Per deploy

1. Write the release file (copy the newest one under `releases/`, change `OLD`, `TARGET` and the lists).
2. Print the plan. It reads git on the dev machine only; docker, gh, ssh, psql and pnpm are blocked:
   `bash scripts/deploy/deploy.sh plan scripts/deploy/releases/<file>.sh [engine commit]`
3. Review the release file and the plan. The plan ends with the owner's line. That line pins the engine
   commit, the engine's blob hash and the release file's sha256. A file changed after the review is refused,
   and so is an engine commit that is not on `origin/main` (merge first, then print the plan again).
4. The owner runs the line in tmux. To resume after a stop, he runs the same line with the step number
   added. `rollback` moves the code back to OLD. `dump` takes a fresh database dump.

The first run records OLD, TARGET, the engine blob and the release sha256 in
`plans/reports/deploy-runs/<old7>-<target8>/run.env` (mode 0700). A resume or rollback must match that
record. The log is written next to it, mode 0600. Only one deploy runs at a time (`flock`).
While `plans/reports/deploy-runs/.hold` exists the engine runs nothing, rollback included, and prints the file's text: a
one-off server script (`runtime-wave-prod-*.sh`, `server-limits-prod-*.sh`) writes it before it changes prod and removes it when it is done or rolled back.
Only engines that have this check obey it, so a release pins an engine at or after the commit that added it. The file's first line
says who placed it, and a script removes only its own.

## Classes of changed paths

Every changed path must belong to a class (`class_of` in `deploy.sh`). Otherwise the run stops in step 1,
before the dump.

| Kind | Classes | What the engine does |
|---|---|---|
| auto | code, view, text, assets, config, routes, queue, composer, env-doc, public, tooling | always: `composer install`, `pnpm install --frozen-lockfile` + build (every build that served within `ASSET_KEEP_DAYS`, default 2, keeps its CSS/JS beside the new build, so a page drawn before the reload still finds them; see Kept build files); before the code moves, date the compiled views ahead (`hold_views`), so the workers in service draw their own views until the `view:clear` right before the reload; stop the scheduler (its every-minute run boots from the caches rebuilt next; a stop in between starts it again), `optimize --except=views`, `view:clear`, reload the workers (`workers_restart`, see The reload), `view:clear` again, stop Horizon (`HORIZON_GRACE`, 100 s at most, for the jobs under way; an AI step may run longer and is then cut, which is said), after a flagged migration restart PgBouncer, start Horizon, restart the scheduler (without such a migration the scheduler goes first, as it has nothing to wait for; a stop of the engine in between starts both again, a `kill -9` or a reboot of the host does not: then a resume at the step it stopped in or a rollback does, and step 0 names the container that is down), `view:clear` + `view:cache` once the new workers serve (no compiled view crosses a reload: Blaze-compiled admin components only run on the code that compiled them), then `storefront:purge-edge --all` queues the purge of every site's pages at the Cloudflare edge (skipped when the code has no such command; a failure only warns) |
| declare (must be listed in `DECLARED`) | migration | stage each file from TARGET (blob checked) and run it alone while the old code serves; for a flagged file Horizon is down from before the first attempt until after the last restart, and PgBouncer gets a `restart -t 2` after every attempt (mail waits that long: a file that only builds indexes belongs in `PGB_SKIP`, and the plan warns of one that does not), each attempt started between second 8 and 40 of a minute (the scheduler's commands start at second 0); retry a lock timeout 3 times; schema delta before/after (new indexes valid, new FKs validated); every page of step 0 (`PAGES` plus `release_pages`) answers as before on the old code; removed or changed snapshot lines must equal `SCHEMA_REMOVED_OK` exactly (lines as the snapshot prints them: `col\|table\|column\|type\|null`, `idx\|table\|index\|valid`, `con\|table\|name\|type\|validated`; a column type keeps its spaces, e.g. `timestamp(0) with time zone`) |
| | schedule | `schedule:list` before and after: the added and removed jobs must equal `SCHEDULE_ADDED` / `SCHEDULE_REMOVED` |
| | sanitizer | `cms:resanitize-bodies --dry-run`; it writes only with `RESANITIZE=apply`, then runs `media:reconcile-content-usage` |
| | permission | `rbac:sync` after the reload, then the workers reloaded once more (each worker keeps the permission list it first loads); once per release, and again after a rollback, which syncs the old list back |
| | composer-lock, npm, data, content-pack, ops-script | listed for review; content packs are reported only, never loaded |
| | worker (`deploy/media-worker/`) | listed for review only: the media Worker on Cloudflare is deployed apart (`docs/runbooks/media-worker-deploy.md`), never by this engine |
| stop | migration-edit (edited or deleted migration; an edited one passes only when `MIG_EDIT_OK` pins its exact bytes, see below), server (docker, deploy/ other than deploy/media-worker/, compose, Dockerfile, `config/octane.php` unless `SERVER_OK` pins its exact bytes, see below, artisan, any `public/*.php`, `.phtml`, `.phar` or `.htaccess`), unknown (also a name with a tab or newline) | stop |

Paths are read with `-z` and `core.quotePath=false`, so a Vietnamese file name keeps its class.

Migration flags come from the file without its `down()`: `raw` (hand-written SQL), `nonadd` (drop, rename,
change, NOT NULL…, and every data write: `UPDATE … [AS x] SET`, `DELETE`, `INSERT`, `DB::table(…)->update(…)`
and the other builder writes, Eloquent `Model::create(…)` / `::destroy(…)` & co., instance writes with their
`…Quietly` and `…OrFail` forms, `->restore(`, `->touch(`, PDO `exec`, `Artisan::call(…)` and `$this->call(…)`), `table` (touches a table:
PgBouncer restart), and `concurrent` (read on the whole file: any mention of `withinTransaction` other than `= true;`, a class
that is not a plain `extends Migration`, a trait used in it, or a hand-written `COMMIT`/`BEGIN`/`END`/`ROLLBACK`). `deploy.sh flags <git dir> <commit>`
prints the flags of every migration. A `raw` or `nonadd` file needs a reviewed reason in `MIG_OK`; every `concurrent`
file needs one in `MIG_NOTX_OK` (why it does not change a column and then run a long step).
A file whose `up()` drops, renames or changes a column, an index or a constraint (`->change()`, `->drop…(`,
`Schema::drop`, `rename`, `nullable(false)`, any SQL `DROP`, `SET NOT NULL`, any `ALTER COLUMN` (even `SET DEFAULT`), `ALTER … [SET DATA] TYPE`,
`VALIDATE CONSTRAINT`, `ATTACH PARTITION`) stops the plan and step 1 while `SCHEMA_REMOVED_OK` is empty (one check per
release, not per file): list every snapshot line step 4 will see removed or changed (a dropped unique key removes its
`con|` and its `idx|` line; a dropped column takes its indexes and constraints with it), or, when none
changes (a constraint dropped and added back under its name, a `DROP INDEX IF EXISTS` before its `CREATE`, a column
added and set NOT NULL in the same file), give the reason in `SCHEMA_REMOVED_NONE="…"`. Step 4 runs the migrations
before it compares, and a fixed release file cannot resume that run, so this is read from git first.
`SCHEMA_REMOVED_NONE` stops when no file of the release matches, and when `SCHEMA_REMOVED_OK` has lines too.

An edited migration (prod already ran it) stops unless the release pins it in `MIG_EDIT_OK`, keyed like `MIG_OK`
(the file name without `.php`): `declare -gA MIG_EDIT_OK=([<name>]="<sha256> · <reason>")`, where `<sha256>` is
`git show <TARGET>:database/migrations/<name>.php | sha256sum` (64 lowercase hex characters) and the reason is not
empty. The edit passes only when the file's bytes at TARGET hash to exactly that value; a wrong sha (the stop names
the pinned and the actual one), an unlisted edit, an empty reason, a value not in that form, a deleted file and a
key that names no edited file of the range all stop. The plan and the run log (step 1) print each accepted edit's
reason and its full `git diff OLD TARGET`. An accepted edit only lifts the stop: it is not a new migration, never
goes in `MIGRATIONS`, and is never staged or run again. **Prefer a new migration.** `MIG_EDIT_OK` is only for a
file that already shipped whose edit does not change what `up()` does (`down()`, comments, message text); check
that in the printed diff before signing the release.

`config/octane.php` stops too, unless the release pins it the same way:
`declare -gA SERVER_OK=([config/octane.php]="<sha256 at TARGET> · <reason>")`. No other server file can pass, whatever
the key says. Pin it only when a reload is enough: the listener lists are read at the start of each worker, while the
keys the server itself starts with (server, https, port and worker settings) need the container started again.

`PGB_SKIP` may only narrow the restart, with a reason; step 4 snapshots the columns around every file run
without a restart and stops (restarting PgBouncer) when a `col|` line changed. New `env('X')` names in config, and new keys in `.env.example`, are
compared with the key names of prod `.env` (values are never read). A missing key stops unless it is listed
in `ENV_DEFAULT_OK`; the plan names the new keys that are not.

One-off commands (`ONEOFFS`) run after the reload. Each one follows preview → `apply <preview count>` →
preview again (must print 0) → `verify` (the end state; also runs when a resume finds nothing left to apply).
A mark makes sure a resume never applies twice. A rollback keeps these marks, since it keeps the data: a release
whose old code undoes such work removes its mark (`oneoff-<name>`) in `release_rollback`, so that going forward
again applies it again.

`ONEOFFS_PRE` lists one-off commands that must finish before the new code serves its first request (a fill
the new code reads). They run in step 7 between `optimize` and the reload: a fresh `artisan` exec there
runs the new code with the new config cache, while the old Octane workers still serve. Same sequence and
functions (`oneoff_<name>`) as `ONEOFFS`, with their own marks (`oneoff-pre-<name>`), so a resume at 7 skips
the ones already done; a name may be in only one of the two lists. Rollback never runs them. **What they
write must be harmless to the old code**: the old workers read it until the reload, and a rollback keeps it.
Octane also recycles a worker after `--max-requests`, so a recycled worker may already run the new code
before the fill ends; keep the fill short and its "not filled yet" state harmless. They must draw no Blade view:
the compiled views are still the old code's (`hold_views`). Most releases keep
`ONEOFFS_PRE=()`.

Optional release hooks: `release_pages` (paths found in the DB, e.g. a post and a product, added to the
step-0 pages and re-checked in steps 4 and 8; `first_open <sql>` picks the first that answers 200),
`release_git <git dir>` (git-only checks, in the plan and in step 1), `release_guard` (in the plan and
before every step of every run, a resume from a later step included; not in rollback or dump: put a date
the deploy must not pass here), `release_before` (step 0),
`release_check` (step 3), `release_schema` (step 4), `release_smoke` (step 8), `release_rollback`.
`BUILD_DYNAMIC` lists lazy chunks the manifest must mark `isDynamicEntry`; `BUILD_MARKERS` lists
`"<vite input> <string>"` pairs: the plan checks the string is in `resources/` at TARGET and not at OLD,
step 6 checks it is in that input's built file.

## The reload

`workers_restart` asks the FrankenPHP server in the app container, on its admin address, to start every worker anew
(`POST /frankenphp/workers/restart`, 45 s at most). Requests that arrive meanwhile are held and then answered by the new
code, and nothing compiled from the old files is kept. Only the answer 200 counts. After any other answer, or none, the
log says what came back and the engine runs `docker restart -t 10` on the app container (the site is away for the few
seconds Octane takes to start); if that fails too, the run stops and prints the command to type. A 200 does not say that
the new code starts, so `wait_up` follows every call: the home page must answer 200 within `HOME_WAIT` (60 s). Step 7, the
second reload after `rbac:sync` and the rollback all use it.

A stop of the engine starts Horizon and the scheduler again only once Docker says that they are down (`start_again`): a
stop that Ctrl-C cut off goes on inside Docker.

## Kept build files

A public page may stay at the Cloudflare edge until its site's next midnight, and a browser may keep a page it
already opened, so CSS and JS named by an earlier build must still answer after a deploy. `build()` (step 6, and
the rollback) keeps one archive shared by every deploy, `deploy-runs/build-archive/`, outside `public/build`:

- before every build (forward, resume, rollback): every file the serving `manifest.json` names is copied into the
  archive and stamped "served now" (its mtime); that manifest is saved to the run's state as `served-manifest.json`;
- after a successful build: every archived file stamped within `ASSET_KEEP_DAYS` (default 2 = a day at the edge
  plus margin) goes back into `public/build`, never over a file there (`cp --update=none`); older files are deleted;
- a failed `pnpm run build` (Vite has already emptied `public/build`): the archive's recent files and the saved
  manifest go back, so the old code keeps serving with its assets, then the run stops in step 6;
- `prev-build` folders left in run folders by older engines are removed.

## Tests

CI runs the suite (job `deploy-engine`) when a pull request changes `scripts/deploy/` beside the release files or a workflow, every night and on a manual run.

`bash scripts/deploy/tests/run.sh [empty dir]` builds a fake prod: a synthetic git history and its clone,
stub `docker`/`gh`/`pnpm` under `tests/stub`, and the container prefix `fake_deploy_`. Through the real
launcher it then runs: every class, the plan guard, the hash checks, a full run, a lock-timeout retry, a
failed migration, resumes, an invalid index, an unknown path, an undeclared schedule, a missing env key, the
CI, dump and lock guards, the profile guards, the migration flag shapes, the exact removal list, a refused
`PGB_SKIP`, an edited migration pinned in `MIG_EDIT_OK` (the right sha passes, prints its reason and diff and is
never run again; a wrong sha, an unlisted edit, an empty reason, a deleted file or a new migration pinned stop), a page that breaks on the old code in step 4, a removal line whose column type holds spaces, the
build markers, an engine commit off `origin/main`, an owner line whose launcher cannot be read, the release
guard on a first run and on a resume from step 2, the pre-reload one-off (its place between `optimize` and
the reload, its own mark on a resume at 7, none in rollback), the kept build files (a rollback keeps
TARGET's files, three builds keep all three, a file past the window is pruned and not restored, a failed build
puts the serving files and manifest back, an old `prev-build` folder is removed), the reload (a refused, unanswered or failed
call restarts the container; a failed restart stops with the command to type; in step 7, after `rbac:sync`, on a
resume and in the rollback), containers still going down when a stop starts them again, a signal in step 0 and in
step 7 (the run ends and frees the deploy lock), a PgBouncer restart that fails
once or twice, the edge purge (once, after
the reload, read from a long command list; skipped by code without the command), and the worked release file's own checks
(trash deadline as the release guard, `ProductTrash::SINCE`, brand fill count, contact page, rollback layouts). A test profile may never use the prod prefix, the prod
folder or the real `docker`.

What the stubs cannot show is the real PostgreSQL and PgBouncer behaviour: the "cached plan must not change
result type" error, a CONCURRENTLY wait, a real lock wait. The first deploy with migrations through the
engine therefore gets a line-by-line check of its plan against a hand-made list.
