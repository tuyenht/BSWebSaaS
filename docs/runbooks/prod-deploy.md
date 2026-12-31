# Runbook — deploy the app to prod

Prod is a separate git checkout, `/opt/bswebsaas/prod` (branch `main`), on the same host as dev. It runs as compose project `bsweb-prod` (`docker-compose.prod.yml`), with containers `bsweb_prod_app`, `bsweb_prod_horizon`, `bsweb_prod_scheduler`, `bsweb_prod_pg`, `bsweb_prod_pgbouncer` and `bsweb_prod_valkey`. There is no CI deploy job — deploys are manual.

The steps below run through one shared engine, `scripts/deploy/deploy.sh`. Each deploy adds only a small
release file, and the owner starts the run with a single tmux line that pins the engine and the release file
by hash. How to write a release file, print the plan and run the tests: `scripts/deploy/README.md`. This
runbook stays the reference for what each step does and why.

## Before

1. Merge to `origin/main` first. Deploy a pinned SHA — `main` moves fast because parallel sessions push to it — and only one with **a full CI run green on that exact commit**.
   - A merge starts no run. A pull request's own run does not count: it ran on the branch's commits (a rebase merge gives `main` new SHAs) and may have skipped jobs. Full runs are the nightly one (`schedule`, 02:30 Vietnam time, on the head of `main` at that time) and the ones started by hand (`workflow_dispatch`).
   - Check the exact commit:
     ```bash
     gh run list --workflow ci.yml --commit <full sha> --json event,status,conclusion,url
     ```
     It must list at least one run with `event` `schedule` or `workflow_dispatch` — or `push`, for a commit from before 10/2026, when every merge still started a full run on `main` — and every run listed must be `completed` + `success`. An empty list, or a run that failed, was cancelled or is still going, means not deployable yet.
   - No run, and the commit is the head of `main` — start one and wait for it:
     ```bash
     gh workflow run ci.yml --ref main
     gh run list --workflow ci.yml --event workflow_dispatch --limit 1 --json databaseId,headSha,status
     gh run watch <databaseId> --exit-status
     ```
     `headSha` must be the SHA you mean to deploy. If `main` moved in between, the run is on the newer head: deploy that one, or use the next step.
   - No run, and the commit is behind the head of `main` — deploy the head instead when you can. Otherwise run CI on a throwaway branch that points at the commit, then remove it (`gh workflow run` takes a branch or a tag, not a SHA):
     ```bash
     git push origin <full sha>:refs/heads/ci-check-<short sha>
     gh workflow run ci.yml --ref ci-check-<short sha>
     gh run list --workflow ci.yml --commit <full sha> --json databaseId,event,status,conclusion
     gh run watch <databaseId> --exit-status
     git push origin --delete ci-check-<short sha>
     ```
     This needs a commit whose own `ci.yml` has the manual trigger (any commit from 10/2026 on).
   - A full run takes about ten minutes. Start it before the other steps here, not after.
2. If another session may deploy too, tell it first so two deploys don't overlap.
3. Read the delta: `git -C /opt/bswebsaas/prod fetch origin && git -C /opt/bswebsaas/prod diff --stat HEAD <sha>`. Look for migrations, routes/middleware, config, events, Blade views and front-end assets.
4. Migrations in the delta → dump first:
   ```bash
   docker exec bsweb_prod_pg sh -c 'PGPASSWORD="$POSTGRES_PASSWORD" pg_dump --no-password -U "$POSTGRES_USER" bswebsaas' \
     | gzip -9 > /opt/bswebsaas/db-backups/prod-predeploy-<sha>-<timestamp>.sql.gz
   chmod 600 /opt/bswebsaas/db-backups/prod-predeploy-<sha>-<timestamp>.sql.gz
   ```
   Nightly backups and restore: `prod-db-backup-restore.md`.
5. A migration that makes a column NOT NULL fails while a row still holds NULL. It runs outside a transaction, so it may leave its unvalidated check constraint behind; that is harmless, and the next run reuses it. Count those rows on prod before step 2 of the deploy; any above 0 stops the deploy. Read-only, for example `audit_logs.created_at`:
   ```bash
   docker exec bsweb_prod_pg sh -c 'psql -U "$POSTGRES_USER" -d bswebsaas -tAc "SELECT count(*) FROM audit_logs WHERE created_at IS NULL"'
   ```
6. The migration that splits `audit_logs` by month (`2046_01_01_000000`) copies every row and refuses rows dated more than 10 years back or 1 year ahead. Before step 2, record the row count and the oldest and newest `created_at` (read-only), and compare the count after:
   ```bash
   docker exec bsweb_prod_pg sh -c 'psql -U "$POSTGRES_USER" -d bswebsaas -tAc "SELECT count(*), min(created_at), max(created_at) FROM audit_logs"'
   ```
7. The migration that gives every website its code (`2097_01_01_000000_add_code_to_sites`) aborts unless the admin role sees every row (superuser or BYPASSRLS), every media storage key is a clean relative path, no storage key is held by two websites, and no key lies under `sys/` (the platform's own folder). Before step 2 of the deploy, both lists must be empty (read-only):
   ```bash
   docker exec bsweb_prod_pg sh -c 'psql -U "$POSTGRES_USER" -d bswebsaas -tAc "SELECT site_id, storage_key FROM media WHERE storage_key !~ '"'"'^[A-Za-z0-9][A-Za-z0-9._-]*(/[A-Za-z0-9][A-Za-z0-9._-]*)+$'"'"' OR split_part(storage_key, '"'"'/'"'"', 1) = '"'"'sys'"'"'"'
   docker exec bsweb_prod_pg sh -c 'psql -U "$POSTGRES_USER" -d bswebsaas -tAc "SELECT storage_key FROM media GROUP BY storage_key HAVING count(DISTINCT site_id) > 1"'
   ```
   It freezes old folders in `reserved_site_codes` (reason `legacy_key`, with the owning website in `site_id`), so old pictures keep working, no code is drawn from them, and no other website may write under them:
   - the first folder of every existing key, owned by the website whose rows use it;
   - the slug of every website's name (trashed ones too), owned by that website. Between the migration (step 2) and the new code going live, the running code still uploads as `{slug(name)}/{collection}/…`; these frozen folders are why those uploads are accepted in that window. Keep that window short, and in it do not create a website or rename one: the new name's slug is not frozen, so the old code's uploads for that website are refused. The same holds for any website whose name slugs to nothing (a name of symbols only: the old key would start with `/`, which is not a clean path) or to `sys` (the platform's folder): the old code's uploads for it are refused for the whole window. Look through the website names before step 2 (`SELECT id, name FROM sites`); for such a website, finish the deploy quickly or tell its owner that uploads pause for a few minutes.
   Two websites with the same name own one folder together; there a key is accepted for one of them only. The migration runs in one transaction with `lock_timeout = 5s`; it first locks `media` against writes and then `sites` entirely (uploads and every page read of `sites` wait until it commits, usually well under a second). If it stops on a lock timeout, nothing changed; rerun it once traffic is quiet. Once an upload is filed under a website code, its rollback refuses to run: restore the pre-deploy dump instead.
8. The migrations that hold every media reference to its own website (`2099_01_01_000000_add_same_site_media_foreign_keys`, then `2099_01_01_000100_drop_plain_media_foreign_keys`) need the admin role to see every row (superuser or BYPASSRLS). The first one clears nullable references that name no file of their own website, and stops before changing any row if a gallery row (`product_images`) does: deleting such rows is the owner's call. Every row it finds, cleared or stopping it, is written in full (action, table, id, site_id, column, old media id) to `storage/logs/media-same-site-keys-<UTC time>.csv` in the prod checkout; STDERR names the file and the count per column. Keep that file with the deploy notes: it is the only record of the cleared values.
   Before step 2, run these read-only counts:
   ```bash
   docker exec -i bsweb_prod_pg sh -c 'PGOPTIONS="-c default_transaction_read_only=on" psql -U "$POSTGRES_USER" -d bswebsaas -v ON_ERROR_STOP=1 -tA' <<'SQL'
   SELECT 'clear entries.cover_media_id', count(*) FROM entries t WHERE t.cover_media_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM media m WHERE m.site_id = t.site_id AND m.id = t.cover_media_id)
   UNION ALL SELECT 'clear entry_translations.og_image_id', count(*) FROM entry_translations t WHERE t.og_image_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM media m WHERE m.site_id = t.site_id AND m.id = t.og_image_id)
   UNION ALL SELECT 'clear taxonomies.cover_media_id', count(*) FROM taxonomies t WHERE t.cover_media_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM media m WHERE m.site_id = t.site_id AND m.id = t.cover_media_id)
   UNION ALL SELECT 'clear site_profiles.logo_media_id', count(*) FROM site_profiles t WHERE t.logo_media_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM media m WHERE m.site_id = t.site_id AND m.id = t.logo_media_id)
   UNION ALL SELECT 'clear site_profiles.logo_dark_media_id', count(*) FROM site_profiles t WHERE t.logo_dark_media_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM media m WHERE m.site_id = t.site_id AND m.id = t.logo_dark_media_id)
   UNION ALL SELECT 'clear site_profiles.favicon_media_id', count(*) FROM site_profiles t WHERE t.favicon_media_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM media m WHERE m.site_id = t.site_id AND m.id = t.favicon_media_id)
   UNION ALL SELECT 'clear site_profiles.og_image_media_id', count(*) FROM site_profiles t WHERE t.og_image_media_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM media m WHERE m.site_id = t.site_id AND m.id = t.og_image_media_id)
   UNION ALL SELECT 'clear mediables.media_id', count(*) FROM mediables t WHERE t.media_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM media m WHERE m.site_id = t.site_id AND m.id = t.media_id)
   UNION ALL SELECT 'STOP product_images.media_id', count(*) FROM product_images t WHERE NOT EXISTS (SELECT 1 FROM media m WHERE m.site_id = t.site_id AND m.id = t.media_id)
   UNION ALL SELECT 'cover id beside meta.image_url', count(*) FROM entries WHERE cover_media_id IS NOT NULL AND meta ? 'image_url'
   UNION ALL SELECT '  of which cleared here', count(*) FROM entries t WHERE t.cover_media_id IS NOT NULL AND t.meta ? 'image_url' AND NOT EXISTS (SELECT 1 FROM media m WHERE m.site_id = t.site_id AND m.id = t.cover_media_id)
   UNION ALL SELECT 'media rows', count(*) FROM media;
   SQL
   ```
   - `clear …`: rows the migration will set to NULL. Record each number; after the deploy they must match the counts on STDERR and the lines in the file.
   - `STOP product_images.media_id` above 0 stops the deploy: the migration would stop there (its keys added, no row changed). Bring the rows to the owner first.
   - `cover id beside meta.image_url` must be 0, or each row explained. A post or page reads its cover from `cover_media_id`; while the id is NULL only a glyph name or an outside address in `meta.image_url` is shown, never a storage key (`EntryCover::valueSql`). So once the id of such a row is cleared (by this migration, or by a purge past the app; the app's own purge drops the key too) it has no cover. The cover writers never store both, so such rows predate them; open the post and save it in the editor, which drops the key beside an id. `of which cleared here` counts the rows this migration turns into a fallback.
   - `media rows`: the unique `(site_id, id)` index is built CONCURRENTLY (two scans of `media`, no lock that blocks reads or writes).
   Every step waits at most 5 s for a lock (`lock_timeout`), the index builds and validations included. One that runs out stops step 2 with `Same-site media keys: stopped while …`. Nothing is left half-done: an index it had started is left INVALID and the next run drops and rebuilds it, and a key already added is kept. Look at what held the table (`SELECT pid, state, xact_start, left(query, 80) FROM pg_stat_activity WHERE xact_start < now() - interval '5 seconds' ORDER BY xact_start`), then run step 2 again when traffic is quieter. A dropped plain key locks `media` against reads for a moment, so run the release at low traffic.

## Deploy

1. `git -C /opt/bswebsaas/prod merge --ff-only <sha>`. Prod carries only untracked files, never commits; if it is not a fast-forward, stop.
   - `composer.lock` in the delta → `docker exec bsweb_prod_app composer install --no-dev --optimize-autoloader --no-interaction`, then `docker exec bsweb_prod_app php artisan --version` shows the locked framework version. The checkout is mounted at `/app`, so its packages live there, not in the image; prod has no dev packages (30/10: `composer show` lists no `pestphp/pest`). Skip it and the new code runs on the old packages until the next install.
2. Migrations, from `/opt/bswebsaas/prod`: `docker compose --profile ops run --rm --no-deps migrate`.
   - This one-off container is the only app process that receives the superuser password (from `/opt/bswebsaas/secrets/db-admin.env`); the app, the queue and the scheduler never hold it.
   - Any other superuser-only artisan command runs the same way: `docker compose --profile ops run --rm --no-deps migrate php artisan <command> --database=pgsql_admin`.
   - After the migration that splits `audit_logs` by month (Before step 6): compare the row count, restart PgBouncer (`docker restart bsweb_prod_pgbouncer`; its pooled server connections still hold prepared statements planned for the old table), then run `docker exec bsweb_prod_app php artisan audit:months` once; it must report at least 2 months ahead.
   - A migration that builds an index CONCURRENTLY waits for every open transaction to finish. If the step seems stuck, look for a session left idle in a transaction (`SELECT pid, state, xact_start FROM pg_stat_activity WHERE state LIKE 'idle in transaction%'`) before anything else; the build carries on by itself once that session ends.
3. Front-end: in `/opt/bswebsaas/prod`, run `pnpm install --frozen-lockfile` (only if the lockfile changed), then `pnpm run build`.
   - `public/build` is gitignored, and Tailwind emits only the classes it saw at build time.
   - Skip this step and new screens ship with stale CSS — silently.
4. Caches: prod caches config, routes, views and events.
   - Blade changed → `docker exec bsweb_prod_app php artisan view:clear`.
   - Routes/middleware/config/events changed → `docker exec bsweb_prod_app php artisan optimize --except=views`.
   - `octane:reload` alone does NOT pick up a cached route or middleware change.
   - Compiled views never cross a reload: Blaze compiles the admin components into calls that only the code that compiled them has. Cache everything except views (`optimize --except=views`), run `view:clear` right after `octane:reload`, then `view:clear` + `view:cache` once the new workers serve (`deploy.sh` `reload()` does this, the rollback too, with `workers_restart` in place of `octane:reload`: `scripts/deploy/README.md`, "The reload"). Before the code changes on disk `deploy.sh` also dates the compiled views ahead (`hold_views`), so the workers still in service keep drawing their own views until the `view:clear` right before the reload; without it a changed view that calls new code answers 500 until then. To turn Blaze off: set `BLAZE_ENABLED=false` in `.env`, recreate the containers, `optimize --except=views` (the flag lives in the config cache), `octane:reload`, `view:clear`, `docker restart -t 100 bsweb_prod_horizon`, `docker restart bsweb_prod_scheduler` (they read the config at start), then `view:cache`.
5. Reload: `docker exec bsweb_prod_app curl -fsS -m 45 -X POST http://localhost:2019/frankenphp/workers/restart`. It holds the requests that arrive meanwhile; `octane:reload` refuses some of them for about three seconds, so type this command wherever this runbook still says `octane:reload`. An error instead of an answer: `docker restart -t 10 bsweb_prod_app` (the website is away for a few seconds). Then `docker restart -t 100 bsweb_prod_horizon` (mail and jobs run on the queue; the time lets the jobs under way end). With step 6 to do, stop Horizon here and start it after step 6.
   - From the merge until this reload, the old workers serve old PHP against the new files on disk (Blade compiles on demand; a class moved in the delta is gone). Run steps 2–5 back to back.
   - Then `docker exec bsweb_prod_app php artisan storefront:purge-edge --all`: the pages kept at the Cloudflare edge were drawn by the old code, and they may be kept for up to a day. The engine runs it after every reload. The engine's build (step 6, and the rollback) puts the CSS and JS of every build that served in the last 2 days back beside the new ones, from a shared archive (`plans/reports/deploy-runs/build-archive/`), so a page still kept or open in a tab links files that exist; a failed build puts the serving files and manifest back before it stops (`scripts/deploy/README.md`, "Kept build files").
   - Commands that write data only the new code understands (a new field type, a new setting) run **after** the reload — never before — and the rollback must remove that data.
   - Idempotent data commands, safe to run on every deploy: `forms:sync-contact-fields`, `cms:rebuild-taxonomy-paths`, `cms:snapshot-published` (a baseline revision for each public post/page with none — needed once after `entry_revisions` first lands).
6. A migration that adds, drops or retypes a column changes what `select *` on that table returns. PgBouncer keeps prepared statements per server connection (`MAX_PREPARED_STATEMENTS`), so an old plan fails with "cached plan must not change result type" until that connection closes (08/07: the scheduler failed every minute for 10 minutes).
   - Stop Horizon (`docker stop -t 100 bsweb_prod_horizon`) before such a migration. After it, and again right after the reload of step 5, run `docker restart -t 2 bsweb_prod_pgbouncer` (a few seconds without database connections), then `docker start bsweb_prod_horizon`: a job running at the restart would lose its database half-way. The engine does it in this order.
   - The same applies to the shared dev database: `docker compose restart pgbouncer` after migrating from a worktree, before running tests.
7. The delta changes `PermissionRegistry.php` (a new permission or role grant) → `docker exec bsweb_prod_app php artisan rbac:sync` right after the migrations. It is idempotent. Without it, a new permission does not exist on prod and every check for it is denied.
8. The delta narrows what formatted text may hold or patches the sanitizer (`RichTextSanitizer.php`, or `ezyang/htmlpurifier` in `composer.lock`) → after step 5, `docker exec bsweb_prod_app php artisan cms:resanitize-bodies --dry-run` (prints per site how many bodies would change), then the same without `--dry-run`. Add `--site=<hostname>` for one site. It cleans stored page and post bodies and pending changes through the same cleaning every save uses, keeps their edit times and records no revision; it is idempotent (a second run changes 0) and keeps an editor's save made while it runs. A row it cannot clean is named (site, column, row id) and skipped; the others are still cleaned and the command ends with an error, so look at those rows and run it again. Then `docker exec bsweb_prod_app php artisan media:reconcile-content-usage`, so a picture the cleaning removed is no longer listed as used. Without it, the old markup stays stored until each body's next save (the storefront still checks it before printing).
9. The delta adds the product page's quote button (the `catalog` / `contact_page` setting) → after step 5, `docker exec bsweb_prod_app php artisan site:link-contact-page` once; add `--site=<id>` for one site. It records each existing site's contact page (the published page whose path in the default language, `vi` if none is set, is `/lien-he`) and relinks a setting whose page is gone; it never replaces one that points at a live page, and a second run changes nothing. Without it the button is missing on every site made before the deploy. A site whose contact page was renamed gets no link and needs the page chosen by hand.
10. The delta carries migration 2063 (`site_notifications.search_text`, the Notifications page's search box) → step 6's PgBouncer restart, then after step 5 `docker exec bsweb_prod_app php artisan notifications:search-text` once. It fills, site by site in chunks of 1,000, the search line of every notice written before the column or by a worker still on the old code; a second run fills 0. Until it has run, a search finds only notices written after the reload. `--all` rewrites every line that differs from its notice's facts (for a later change to what is searched).
11. The delta carries migration 2091 (the media library's «Người tạo» index) → after step 5 `docker exec bsweb_prod_app php artisan media:reconcile-content-usage` once. The same release reads a post's or page's featured picture from its "in use" row (`mediables`, collection `cover`), written with every save of the entry from then on; the command writes it for every entry saved before, and it is idempotent. Until it has run, a file used only as an existing post's featured picture says «Chưa dùng» on its tile, is missing from its drawer and is offered by the «Chưa dùng» filter (the delete rules and the Trash's "this file is used" warning still read the entries' meta, so they keep treating it as used).
12. The delta carries migration 2098 (`close_open_media_folders`: the seeded folders and the collections stop accepting new keys) → it runs in step 2 with the others. It locks `media` against writes while it scans it (one hash join per check, seconds at today's size; uploads wait, page reads do not) and gives up after 5 s (`lock_timeout`); then run step 2 again. Then, after step 5, move each website's files filed before website codes under its code, starting with av1, and **before any reseed** of that website (a reseed first leaves duplicate library rows):
    ```bash
    docker exec bsweb_prod_app php artisan media:rekey-site <site id or code>           # dry run: files to move, references per place, unmatched strings
    docker exec bsweb_prod_app php artisan media:rekey-site <site id or code> --apply   # copy the objects, move the keys a chunk at a time, rebuild cover usage; refused while `media:refs-by-id` for this website would still convert something (run that first)
    docker exec bsweb_prod_app php artisan media:rekey-site <site id or code>           # again: expect «Files to move: 0.»
    ```
    The dry run writes nothing; read its unmatched lines (strings under an old folder that name no file of the website; they are left as they are) and its «to adopt» lines: a demo seed file (`media.seed_folders`) that live content or a setting names with no row of the website (seeded before the seeder made one, such as an old brand logo) is copied under the code with a row (the reference itself stays as it is); one only a revision names, or one missing from storage («not adopted»), stays unmatched. `--apply` keeps the old objects, so addresses already shared keep working. It is resumable: a run that stops keeps its finished chunks and prints `Stopped after N of M keys`; run it again. The Rows and References columns only count: the command writes no content row, and no page reads a file named by its key. A count above 0 after the move is a name nothing draws.

### The deploy that carries migration 2054 (the product search words)

From this deploy on, the admin products list searches the word table `product_search_words`, and a product with no rows there is not found. The migration creates the table empty, and there is no switch that keeps the old search on, so the table is filled right after the code switch and before the reload. Prod mounts the checkout at `/app` and starts Octane with `--max-requests=500`: a worker that has served 500 requests restarts and loads whatever code is on disk, so from the merge on some workers already run the new code (Deploy step 5). Run these steps in this order, back to back:

1. Migrate 2054 BEFORE the code switch, while the checkout is still at the old commit (as the deploy scripts do: the target's migration file goes into a folder mounted into the `migrate` one-off container).
   ```bash
   mkdir -m 700 /tmp/mig-2054
   git -C /opt/bswebsaas/prod fetch origin
   git -C /opt/bswebsaas/prod show <sha>:database/migrations/2054_01_01_000000_create_product_search_words_table.php \
     > /tmp/mig-2054/2054_01_01_000000_create_product_search_words_table.php
   ( cd /opt/bswebsaas/prod && docker compose --profile ops run --rm --no-deps -v /tmp/mig-2054:/deploy-migrations:ro \
     migrate php artisan migrate --database=pgsql_admin --force --path=/deploy-migrations --realpath )
   rm -r /tmp/mig-2054
   ```
   - The old code never reads the table, and no existing column changes, so this step needs no PgBouncer restart.
   - Adding the foreign keys briefly locks `sites` and `products` against writes; the migration gives up after 5 s (`lock_timeout`) if a long transaction holds them. Run it again.
   - Laravel records the file under its name, so Deploy step 2 after the merge finds it done.
   - From here a product saved by a worker on the new code (after the merge below) gets its words; one saved by a worker on the old code does not (step 4 heals it).
2. Switch the code: Deploy step 1 (merge, `composer install`), step 2 (any other migration; 2054 is done), step 3 (front-end build). The image stays `bsweb/app:prod` and is not rebuilt.
3. Fill the table at once, after `optimize` and BEFORE `octane:reload`: Deploy step 4 (`view:clear`, `optimize --except=views`), then `docker exec bsweb_prod_app php artisan catalog:search-words`. A fresh `artisan` process loads the new code and the new cached config from disk; the running workers keep serving while it runs. Its writes are harmless to the old code, which ignores the table.
   - It works site by site, as the app user under each site's tenant context, and checks every product (the Trash too).
   - It must exit 0 and print `Checked N product(s) on M site(s); corrected K.`, where N is the number of products on prod and K the number of those with a name or a SKU. A site that fails is named, and the command exits 1; stop and look at it before the reload.
   - Measured: 2.4 ms a product (200,000 products in 485 s). A re-run must print `corrected 0.`
4. Reload: Deploy step 5 (`octane:reload`, restart horizon). From here every worker searches the words. Then heal the products saved by workers on the old code between step 1 and the reload, which got no words: `docker exec bsweb_prod_app php artisan catalog:search-words --recent=500` (they are among the 500 edited last). The nightly `catalog:search-words --recent=500 --rolling=10000` (20:45 UTC) does the same if this is skipped.

The short window: from the merge in step 2 until the fill in step 3 ends, a worker that has restarted after its 500 requests already runs the new search, so the admin products search on it may show "nothing found" for products whose words are not written yet. It lasts about the build plus the fill (2.4 ms a product); no product is lost or changed, and the storefront is not affected.

Rollback: the old code ignores the table, so the table can stay. `down()` drops it, and the source data is not touched.

### The deploy that carries migration 2062 (the storefront search words)

Three new, empty website tables (`entry_search_words`, `product_site_words`, `taxonomy_search_words`); no column changes, no PgBouncer restart. Nothing reads them until the storefront search page ships, so the ordinary order is enough:
1. Deploy steps 1–2 as usual (migration 2062 runs with the others). Adding the foreign keys briefly locks `sites`, `entries`, `products` and `taxonomies` against writes; the migration gives up after 5 s (`lock_timeout`) and is run again.
2. After the reload, fill the tables: `docker exec bsweb_prod_app php artisan search:words`. It must exit 0 and print `Checked N item(s) on M site(s); corrected K.`; a re-run must print `corrected 0.` Items saved by workers on the old code before the reload are among those it fills.
3. Only then may the deploy that turns the storefront search page on go out (migrate → fill → page on). The nightly `search:words --rolling=10000` (21:00 UTC) keeps checking every item in turn.

Rollback: the old code ignores the tables; `down()` drops them and no source data is touched.

### The deploy that carries migration 2086 (the lead inbox search words)

One new, empty website table (`lead_search_terms`); no column changes, no PgBouncer restart. The new code searches the inbox («Khách liên hệ») only through it, so a lead with no words cannot be found until the fill:
1. Deploy steps 1–2 as usual (migration 2086 runs with the others). Adding the foreign keys briefly locks `sites` and `form_submissions` against writes; the migration gives up after 5 s (`lock_timeout`) and is run again. From here every lead sent through a worker on the new code gets its words.
2. After the reload, fill the table: `php artisan forms:search-terms` in the app container, the same way as `search:words` above. It must exit 0 and print `Checked N lead(s) on M site(s); corrected K.`, where N is the number of leads on prod; a re-run must print `corrected 0.` Leads sent through workers on the old code before the reload are among those it fills. Until it ends, the inbox search finds only the leads sent since the reload; the list without a search is not affected.

Rollback: the old code ignores the table; `down()` drops it and no source data is touched. Rolling forward again after a rollback is this release once more: whether or not `down()` ran, the leads sent or edited on the old code have no words or stale ones, so step 2 (`php artisan forms:search-terms`) must run again after the reload.

## `.env` changes and the image

- The containers get `.env` through `env_file` **when they are created**. Laravel never overrides a variable the process already has, so after an `.env` edit `optimize` re-caches the old value (26/09: the Cloudflare token replaced in `.env` is still the old one inside `bsweb_prod_app`). Only a recreate (`docker compose up -d app horizon scheduler` in `/opt/bswebsaas/prod`) applies it — a few seconds of downtime.
- The app containers run their own tag, `bsweb/app:prod` (since 27/09 it points at the same build as `bsweb/app:dev`, `e00aba…`: PHP 8.5.7, FrankenPHP 1.12.4, plus the idle `pcov`). A dev rebuild moves only `bsweb/app:dev`. The tag must exist on the host before this compose file is used: `docker image inspect bsweb/app:prod`.
- Changing the prod runtime is a deliberate step, never a side effect: build from the prod checkout (`docker build -f docker/frankenphp/Dockerfile -t bsweb/app:prod-next .`), compare `php -v`, `php -m` and `frankenphp version` with the running app, run the test suite in it, then `docker tag bsweb/app:prod-next bsweb/app:prod` and recreate at a quiet hour. Keep the old image under another tag until the new one has run for a day.
- The Caddyfile (`docker/caddy/Caddyfile`) is bind-mounted as a single file (`docker-compose.prod.yml`), so moving the prod checkout leaves the running Caddy on the old file (the mount keeps the old inode) and `caddy reload` does not see the change. A release that changes it is not an engine release (`docker/*` stops the engine): move the checkout; validate the new file with the image prod runs (`docker run --rm --pull never -v "$PWD/docker/caddy/Caddyfile:/etc/caddy/Caddyfile:ro" caddy:2.11.9 caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile`); recreate only Caddy (`docker compose -f docker-compose.prod.yml up -d --no-deps --force-recreate caddy`, container `bsweb-prod-caddy-1`; every site is down for the few seconds Caddy takes to start, so pick a quiet minute). Then check that a platform subdomain, the console and a customer domain each answer, and that the branch taken is right: sign in once on a platform subdomain and once on the console, and confirm the app recorded your own address for each (the `ip_address` of `auth.login.succeeded` in the audit log), not a Cloudflare address. Rollback = the old checkout + the same recreate.
- qpdf in the image (`docker/frankenphp/Dockerfile`, `qpdf=12.2.0-1`) counts the pages of uploaded PDFs for the media library. The deploy engine stops on any `docker/*` path (class `server`, `scripts/deploy/README.md`), so the release that carries this line is not an engine release: it goes out as its own self-checking script, the way the image-only change of 23/11 did (`plans/tools/deploy-php-limits.sh`): it moves the prod checkout to the merged commit, switches the image, and rolls both back together; vendor, code and database do not change. It builds `bsweb/app:prod-next` from that commit's `docker/frankenphp/Dockerfile`, compare `php -v`, `php -m`, `frankenphp version` and `qpdf --version` with `docker run --rm bsweb/app:prod-next …`, then tag `bsweb/app:prod` and recreate app, horizon and scheduler with `--no-deps`. Later engine releases then start from that commit as `OLD`, so they never see the Dockerfile change. Until the switch the code runs without qpdf: PDFs show «PDF» with no page count and nothing is marked unreadable. After it, run `docker exec bsweb_prod_app php artisan media:pdf-pages --site=all` (a dry run) and then the same with `--apply`. The dev image (`bsweb/app:dev`) needs a rebuild too before the real-qpdf test runs locally (it skips without qpdf; CI installs it).
- The first `docker compose up -d` after the switch to `bsweb/app:prod` recreates app, horizon and scheduler (a few seconds of 502) — which is also what applies an edited `.env`.
- PgBouncer is pinned by digest (1.26.2), not `:latest`. Changing that line changes the service's config, so the next `docker compose up -d` recreates the pgbouncer container once — a few seconds without database connections.
- Scripts that read `.env` themselves (the backup and the restore drill) see an edit at their next run.
- **Adding a base domain to `BASE_DOMAINS` (or changing `PRIMARY_BASE`) needs an owner step first:** add the new domain to the hostnames of the Turnstile widget in the Cloudflare dashboard (Turnstile › the widget › Hostname management), and the Caddyfile matcher `*.baoson.net`. The app asks for a Turnstile check on every base domain and every name under it (`App\Modules\Shared\Support\TurnstileHosts`), and a widget that does not list the domain answers every check there with error 110200: every sign-in on that base is refused and every lead is filed as spam. After the recreate, open the sign-in page of one site on the new base and check that the check box appears and turns green. Customer domains never go on the widget: the app asks them for no Turnstile check.
- Rotating `APP_KEY` ends every device listed under "Tài khoản của tôi › Phiên đăng nhập" (each member signs in again) and voids the marks of devices signed out from there: the device keys and password fingerprints are keyed with it. Rotate at a quiet hour and expect every member to sign in again. It also ends every MCP connection (below): renewals are encrypted with it.
- The superuser password is **not** in `.env`. It lives in `/opt/bswebsaas/secrets/db-admin.env` (`DB_ADMIN_PASSWORD` and `POSTGRES_PASSWORD`, the same value; root only), read by the `postgres` and `migrate` services alone.
  - `DB_ADMIN_USERNAME` stays in `.env`: the postgres service, its healthcheck and every `psql -U "$POSTGRES_USER"` in the backup scripts need it.
  - A production app process that loads the password anyway logs a critical line on boot: `grep -a 'superuser database password' /opt/bswebsaas/prod/storage/logs/laravel.log | tail -1` should show nothing newer than the last reload (the file's times are UTC).
  - Postgres reads the file only to initialise an empty data directory, so a host without it keeps running; only `migrate` fails (it cannot sign in).

### Limits of the server: Valkey's memory, the size of a request

| Limit | Value | Where |
|---|---|---|
| Valkey's data | 512 MB, then new writes are refused (`noeviction`) | `docker-compose.prod.yml`, `command` of `valkey` |
| Valkey's container | 1536 MB, no swap | same service, `mem_limit` and `memswap_limit` |
| A website form with files (`/forms/*`, multipart) | 128 MiB, above PHP's `post_max_size` (64 MiB) and above one file field with all its files at their largest (5 × 20 MB) | `docker/caddy/Caddyfile`, snippet `body_limits` |
| A website form without files | 1 MB | same snippet |
| Every other request to the app | 12 MB, above the media library's 10 MB per file (`UploadMedia::MAX_KB`) | same snippet |

`tests/Unit/ServerLimitsTest.php` keeps these in step with each other and with the app.

- **When Valkey is full.** Nothing stored is dropped, reads work and the healthcheck stays green, but whatever has to store something is refused until there is room: sessions, jobs, counters, website forms. Make room first: `docker exec bsweb_prod_valkey valkey-cli CONFIG SET maxmemory 768mb` works at once (the owner's step; for a short time only, half of the container's limit at most, and gone at the next restart). Then find out what grew: `docker exec bsweb_prod_valkey valkey-cli --bigkeys` only reads. How much is in use: `docker exec bsweb_prod_valkey valkey-cli INFO memory | grep -E '^(used_memory_human|maxmemory_human|maxmemory_policy)'`. How often something was refused, counted without printing a line: `grep -ac 'OOM command not allowed' /opt/bswebsaas/prod/storage/logs/laravel.log`. Afterwards look at `failed_jobs`.
- **Raising Valkey's ceiling.** Change `--maxmemory` in the compose file, and the container's limit with it: at least three times the ceiling, since a snapshot or a rewrite of the log needs room beside the data. The next `up` of the service recreates it, which means a few seconds of errors: stop Horizon and the scheduler around it. The `CONFIG SET` above only bridges the time until the file is changed.
- **When Valkey restarts.** While it is down, pages that need it are errors, as before. Once it takes connections again it first reads its data back: a page opened then waits for it, up to about 2 seconds of its own, and opens normally; with several visitors at once some wait longer, since pages take turns. If the reading takes longer than that, the visitor sees a plain server error, not the website's own error page (`loading_wait`, `config/database.php`). Queued jobs wait the same way.
- **When a request is too large.** A form with files between PHP's limit and the gateway's reaches the app, which sends the visitor back to the form with a sentence about the size. Above the gateway's limit the gateway answers 413 with an empty body; over HTTP/3 it closes the request instead, and the browser shows its own error page.
- **Raising a request limit.** Change the snippet (what a form with files may really send is `post_max_size` in `docker/frankenphp/conf.d/app.ini`, which needs a new image; the gateway's ceiling stays above it) and recreate Caddy as described above for the Caddyfile. In the snippet `MB` is 1,000,000 bytes and `MiB` 1,048,576; PHP's `M` is the latter.
- Both files stop the deploy engine (class `server`). `scripts/deploy/server-limits-prod-261230.sh` takes the first version of these limits to prod, with its own `check`, `run` and `rollback`.

### MCP connections: on, off, withdraw, clear up

Claude Code reads a website's content through `/mcp/sites/{ulid}` on the console host, for platform staff who may manage websites (`platform.sites.manage`; among the shipped groups only super admin), while the website's owner leaves «Cho nhân viên hỗ trợ đăng nhập» on. A role on the website itself plays no part. Off unless `MCP_CONNECTIONS_ENABLED=true` **and** the two signing keys exist (`storage/oauth-private.key`, `storage/oauth-public.key`); otherwise every address of it answers 404.

- **Turn on** (owner's step, once the whole path, from adding the address in Claude Code to a call, was tried on dev with the same commands). `passport:keys` refuses to overwrite keys that exist, and the rest of the line then does not run:
  ```bash
  docker exec bsweb_prod_app php artisan passport:keys && printf '\nMCP_CONNECTIONS_ENABLED=true\n' >> /opt/bswebsaas/prod/.env && docker compose --project-directory /opt/bswebsaas/prod -f /opt/bswebsaas/prod/docker-compose.prod.yml up -d app horizon scheduler && docker exec bsweb_prod_app php artisan optimize --except=views && docker exec bsweb_prod_app php artisan octane:reload
  ```
- **Turn off:** set that line of `.env` to `false`, then the last three commands of the line above. Connections are kept and work again once it is back on, unless their renewals ran out meanwhile.
- **Withdraw** a connection (`<site>` is a website's code or one of its addresses):
  ```bash
  docker exec bsweb_prod_app php artisan mcp:revoke <site>                       # the 50 newest open ones, changes nothing
  docker exec -it bsweb_prod_app php artisan mcp:revoke <site> <connection>      # one, asks first
  docker exec -it bsweb_prod_app php artisan mcp:revoke <site> --user=<email>    # all of one person on that website
  ```
  A new password on their account (their own change, a reset link, the account taken back, an address given again with `account:give-address`), a passkey they remove from their account, or being taken off the platform's staff, ends all connections of a person on every website at once; invited back, they allow the application again. Three things only refuse each call and renewal and end nothing, so the connection works again once they are undone: the person is moved to a group that may not manage websites, the website's owner switches the support access off, the person's authenticator app is off. Should ending the connections of someone taken off the staff fail, the error is in the app log and their calls are still refused; joining the staff again, by an invitation or `rbac:bootstrap-super-admin`, ends what was left. Look in the app log then: if ending them fails again, whatever the error, withdraw their connections with `--user` on each website.
- **Clear up** applications that registered and were never allowed anywhere. By hand, on the admin database role (the app's own role may not delete them and could not tell which are in use), so never from the scheduler:
  ```bash
  docker compose --profile ops run --rm --no-deps migrate php artisan mcp:prune-applications --dry-run   # then without --dry-run
  ```
  Ended tokens go by themselves every day (`passport:purge --expired`). Never run that with `--revoked`: the row of a used renewal is how a second use is noticed.
- **Keys:** new signing keys end the access tokens only, and Claude Code renews by itself. A changed `APP_KEY` ends every connection; people connect again.

### Moving the superuser password out of the app (once per host)

Until this is done, `.env` holds `DB_ADMIN_PASSWORD` and the app containers can read it.

1. Before pulling the commit that adds the `migrate` service: create the secret file and give the superuser a new password (the old one has been inside the app containers, so moving it without changing it keeps any past leak valid).
   ```bash
   install -d -m 700 /opt/bswebsaas/secrets
   export NEWPW="$(openssl rand -hex 32)"
   ( umask 077 && printf 'DB_ADMIN_PASSWORD=%s\nPOSTGRES_PASSWORD=%s\n' "$NEWPW" "$NEWPW" > /opt/bswebsaas/secrets/db-admin.env )
   printf '%s\n' "SET log_statement = 'none';" "SET log_min_error_statement = 'panic';" \
     '\set pw `printenv NEWPW`' "ALTER ROLE CURRENT_USER PASSWORD :'pw';" \
     | docker exec -i -e NEWPW bsweb_prod_pg sh -c 'psql -U "$POSTGRES_USER" -d postgres -X -q -v ON_ERROR_STOP=1'
   unset NEWPW
   ```
   If `psql` prints an error, the password was not changed and the file holds one the database never received: `rm /opt/bswebsaas/secrets/db-admin.env` and stop.
   The password never appears in a process list, on screen or in the Postgres log (the two `SET` lines keep this one statement out of it). Nothing running uses the superuser over the network, so the site is unaffected; the backup scripts sign in over the container's local socket.
2. Run Deploy steps 1–3 only (merge, migrations through the `migrate` service, front-end build); steps 4–5 wait for step 4 here. Then remove the line from `.env` (`sed -i '/^DB_ADMIN_PASSWORD=/d' /opt/bswebsaas/prod/.env`) and drop the config cache built with it: `docker exec bsweb_prod_app php artisan config:clear`. Without that, the containers recreated in step 3 boot from a cache that still holds the old password.
3. `docker compose up -d` in `/opt/bswebsaas/prod`: recreates `postgres` (it now reads the secret file) and app, horizon and scheduler (they now start without the password). A few seconds without database connections.
4. Only now: `docker exec bsweb_prod_app php artisan optimize --except=views`, `docker exec bsweb_prod_app php artisan octane:reload`, `docker exec bsweb_prod_app php artisan view:clear`, `docker restart -t 100 bsweb_prod_horizon`, `docker restart bsweb_prod_scheduler`. Running `optimize` before step 3 would copy the password back into the config cache: the old containers still carry it in their environment. Then Deploy steps 6–7 if the delta calls for them.
5. Prove the superuser still works where it should: `docker compose --profile ops run --rm --no-deps migrate php artisan migrate:status --database=pgsql_admin`.
6. Run the check under "After", then a restore drill (`prod-db-backup-restore.md`) to confirm the backups still sign in. Record the new secret file in `docs/ops-log.md`.

Rollback (any step): `sed -i '/^DB_ADMIN_PASSWORD=/d' /opt/bswebsaas/prod/.env && printf '\n' >> /opt/bswebsaas/prod/.env && grep '^DB_ADMIN_PASSWORD=' /opt/bswebsaas/secrets/db-admin.env >> /opt/bswebsaas/prod/.env`, check out the previous commit, `docker compose up -d`, then `optimize --except=views` → `octane:reload` → `view:clear` → `docker restart -t 100 bsweb_prod_horizon`, `docker restart bsweb_prod_scheduler` (the cache from step 4 has no password, so the old in-container migrate command would fail to sign in). Use the NEW password: the old one no longer works.

## After

- Check from the host: `docker exec bsweb_prod_app curl -sI -H 'Host: <domain>' http://localhost:80/<path>`. Octane listens on :80.
- The app, Horizon and the scheduler log to `/opt/bswebsaas/prod/storage/logs/laravel.log` (times in UTC; time and level only, since a message can hold personal data): `grep -aoE '^\[[^]]+\] [a-z]+\.(ERROR|CRITICAL|ALERT|EMERGENCY)' /opt/bswebsaas/prod/storage/logs/laravel.log | tail -5`. `docker logs` holds only what the server processes print themselves, such as a crash at start; it carries no line of Laravel's log, so an empty result there proves nothing. The scheduler's own output proves nothing either: it prints «DONE» for a command that failed; look for `Scheduled command [` in the app log.
- No app process holds the superuser password: in the process environment, `/app/.env` or the config cache. The check prints only SET or nothing, never a value; expect `env= dotenv-lines=0` and `config-cache=unset` for each container:
  ```bash
  for c in bsweb_prod_app bsweb_prod_horizon bsweb_prod_scheduler; do
    printf '%s: ' "$c"
    docker exec "$c" sh -c 'echo "env=${DB_ADMIN_PASSWORD:+SET} dotenv-lines=$(grep -c "^DB_ADMIN_PASSWORD=." /app/.env)"'
    docker exec "$c" php -r '$c = @include "/app/bootstrap/cache/config.php"; echo "config-cache=", empty($c["database"]["connections"]["pgsql_admin"]["password"]) ? "unset" : "SET", PHP_EOL;'
  done
  ```
- Rollback with the engine: the release's own line with `rollback` at the end. Finish a rollback before going forward again: one that stopped half-way is run once more until it prints `XONG`, and only then the line runs with `5` (or the step the log names). In between, the files are one version and the workers in service may be the other. After a stop in step 7 or in a rollback, do not reload by hand: run the line again, so that the engine knows which code is in service. The one exception is a command that the stop itself prints (the app container's restart): type it, then run the line again. A run that was killed inside step 7 (a closed terminal, a restart of the machine) goes on with `7`, not with a rollback: the database and the files are the new ones already.
- Rollback by hand:
  1. `git -C /opt/bswebsaas/prod reset --hard <previous-sha>`.
  2. `pnpm run build` → `optimize --except=views` → the reload of Deploy step 5 → `view:clear` → restart horizon.
  3. Remove data the old code cannot render (whatever the deploy's post-reload commands added).
  4. If a migration broke data, restore the pre-deploy dump.

### Reading the background bot check

The lead forms, the sign-in and the reset request ask the visitor's browser for a small calculation and only count
the answers (`config/botcheck.php`, `Shared\Support\BotCheck`); nobody is refused because of them. The daily summary,
when it is sent, carries one line about it if there were checks. The detail comes from:

```bash
docker exec bsweb_prod_app php artisan bot-check:rates --days=7 --sites=50
```

It reads counters only. The sums are kept 35 days, the numbers per website 14. Days before every kept page was drawn
again by the new code (`storefront:purge-edge --all`, step 5) count forms that could not ask yet: leave them out. To
stop the check, set `driver` to `off` in `config/botcheck.php` and deploy: the server gives out and judges nothing
more (the pages still ask and are told there is none), and the lead forms, the sign-in and the reset request
work as they did before.

## Giving a sign-in address back to an account

An account that was taken back after an email change can be left without an address: its earlier one belongs to another account by now, or it is platform staff without an authenticator app. Nobody can sign in to it with an address, and the person sees a page that sends them to support. Check who they are first, over a channel you already had (the phone number on the contract, a paper in hand), never by the mail they write from alone.

Run it inside the prod app container, with a terminal attached (it asks before it writes):

```bash
php artisan account:give-address <earlier address or account code> <new address> --by="<your staff email or name>" --reason="<how you checked who asks>"
```

- It needs nobody signed in to the console, so it also works when the only super admin is the one locked out.
- It refuses an address another account holds. An account it cannot find by an earlier address (those are kept about ten days) is in the list it prints: use its code.
- Every session, reset link and pending email change of the account ends. The person then opens the sign-in page and sets a password with «Quên mật khẩu»; platform staff turn the authenticator app on again at once.
- The console's activity log has a line with who ran it, for which account and why.

## Loading a site's content pack

`site:load-content` writes a pack from `database/content-packs/<pack>/` into one site. It runs as the app user inside that site's tenant context, never as the superuser. It deletes nothing but a section the pack lists under `remove` (below), and it skips what staff changed since the last load unless an item is named with `--force-item=<key>`. A form item (`forms.json`, `form:<key>`) places the site's existing form fields, adds the pack's extra fields and names the thank-you page a send opens; it only places the contact form's platform fields (and may give them an example) and the consent box, never creates a form, a platform field or the consent box, and refuses an order that would leave any field after the consent box. A section item (`sections.json`, `section:<key>`) creates a post section of the admin over one of the pack's post categories (`"category"`), or several side by side (`"categories": [first, …]`: one admin list for categories that each sit at the top of the website's tree, a category belonging to one section at most), with the same permissions as every provisioned section, or takes over the site's section under that key (its label, icon and menu place change only once the loader has written them before; a section it has not written is `skip:edited` until forced, unless it already matches the pack, then `unchanged`, or differs only in its categories, then `adopt`); it never moves a section to another first category and never takes a category off a section. The feature of «Văn bản» or «Thư viện tài liệu» opens its section by itself (`cms:open-legal-documents`, `cms:open-document-library`), so a pack that names `section:legal_documents` or `section:documents` puts it over that section's own category (`tax:post_cat/van-ban`, `tax:post_cat/thu-vien-tai-lieu`, or the address that category has on the website when it is another one: the `conflict` line names it). Over any other category it is a `conflict` on a website that has the section already. A section is a `conflict` when a category it would take sits under a category another section covers, or is another section's (unless the pack removes that section in the same load), when an active workflow already uses a new section's key, or when it would move any post's address (the dry run says `0 post addresses move` when none does). `sections.json` may also list `"remove": ["section:<key>"]`: the plan line is `remove` only when the loader created that section (its ledger line says so; a line an older loader wrote does not, and the run must name the section with `--force-item=section:<key>`), staff changed nothing on it (label, icon, menu place, kind, permissions, layouts, settings), no active workflow uses its key, each of its categories then belongs to another section (one above it, or the section the pack adds it to; the line names that section's workflow if one is active) and not one post address moves; otherwise it is a `conflict`. Removals are written first. The apply backs the row up with its categories, its permalink setting and the members' saved views of its list, checks again inside its transaction that those did not change since, deletes the row, its permalink setting and those saved views, and drops the ledger line; a section the site no longer has is `unchanged` (nothing to remove). The owner runs every step.

1. Take the pre-deploy dump (Before, step 4), even when the delta has no migration.
2. Dry run, which writes nothing: `docker exec bsweb_prod_app php artisan site:load-content an-vinh --host=av1.baoson.net -v`. Read the unpublish notes, the `skip:*` lines and the warnings. Any `conflict` line stops the load: the command exits 1 and refuses to apply. This output is what you read before `--apply`. On the first load into a site whose products the loader did not write, every product shows `skip:edited`, because catalog edits leave no history. Check each one, then name it with `--force-item=product:<slug>` in both the dry run and the apply. A form item shows `skip:edited` the same way on its first load when the site's form already has a field the pack adds, built differently by staff; it is adopted without `--force-item=form:<key>` only when that field already matches the pack.
3. Apply exactly that plan: `docker exec bsweb_prod_app php artisan site:load-content an-vinh --host=av1.baoson.net --apply --plan=<fingerprint>`. If anything changed after the dry run (a staff edit, a pack change, or a post or product filed under a category the load renames while it runs), the command refuses with "plan changed" and writes nothing. Run step 2 again.
4. Before writing, the apply saves a backup and prints its path (`Backup: …`). The file holds every row it is about to change, plus the previous ledger. Prod mounts the checkout, so it is on the host under `/opt/bswebsaas/prod/storage/app/private/content-pack-backups/<site-ulid>/`, mode 0600. Keep it with the dump. A row put back by hand from a backup older than 29/11/2026 can hold storage keys, which no page shows: run `media:refs-by-id --site=<site id or code>` (dry run, then `--apply`) afterwards.
5. Resubmit the sitemap in Search Console.
6. `--claims` prints every unverified claim the pack holds. Those items load as drafts until the facts are confirmed.
