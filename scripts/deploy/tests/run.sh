#!/usr/bin/env bash
# Deploy engine tests on a fake prod: a synthetic git history, a clone of it as "prod", stub docker / gh /
# pnpm (tests/stub) that answer from files, the test prefix fake_deploy_ and the real launcher + engine taken
# from a commit. Nothing here reaches a container, GitHub or the real prod checkout.
#   bash scripts/deploy/tests/run.sh [empty work dir]      (exit 0 = every check passed)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=${1:-$(mktemp -d)}
mkdir -p "$ROOT"; [ -z "$(ls -A "$ROOT")" ] || { echo "work dir $ROOT is not empty" >&2; exit 2; }
PASS=0 FAIL=0
ok() { if eval "$1"; then PASS=$((PASS + 1)); echo "  ok   $2"; else FAIL=$((FAIL + 1)); echo "  FAIL $2   [$1]"; fi; }
quiet() { "$@" >/dev/null 2>&1; }
gitc() { git -C "$SRC" -c user.name=t -c user.email=t@t commit -q "$@"; }

# ---------------------------------------------------------------- synthetic history + engine commit
SRC=$ROOT/src ORIGIN=$ROOT/origin.git STUB=$ROOT/stub
mkdir -p "$STUB" && cp "$HERE"/stub/* "$STUB"/ && chmod +x "$STUB"/*
git init -q -b main "$SRC"
w() { mkdir -p "$(dirname "$SRC/$1")"; printf '%s\n' "$2" > "$SRC/$1"; }
w composer.json '{"name":"t/t"}'
w composer.lock '{"packages":[{"name":"laravel/framework","version":"v13.1.0"},{"name":"ezyang/htmlpurifier","version":"v4.18.0"}]}'
w package.json '{"name":"t"}'
w vite.config.js "export default { plugins: [laravel({ input: ['resources/css/storefront.css', 'resources/js/app.js'] })] };"
w resources/css/storefront.css 'a{}'
w resources/js/app.js 'x()'
w config/app.php "<?php return ['name' => env('APP_NAME', 'x')];"
w config/octane.php '<?php return ["listeners" => ["one"]];'
w .env.example 'APP_NAME=x'
w routes/console.php "<?php
Schedule::command('audit:months')->daily();"
w routes/web.php '<?php'
w app/Modules/X/Foo.php '<?php'
w app/Modules/Shared/Support/RichTextSanitizer.php '<?php // v1'
w database/migrations/0001_01_01_000000_base.php "<?php Schema::create('sites', fn (\$t) => \$t->id());"
w database/migrations/0002_01_01_000000_more.php "<?php Schema::create('more', fn (\$t) => \$t->id());"
git -C "$SRC" add -A && gitc -m old
OLD=$(git -C "$SRC" rev-parse HEAD)
branch() { git -C "$SRC" checkout -q -B "$1" "$OLD"; }
# the full scenario: two migrations, a new nightly job, the sanitizer, views, text, tests, docs
branch t-full
w database/migrations/2100_01_01_000000_add_col.php "<?php
return new class extends Migration {
    /** a comment that says rename and DROP COLUMN must not count */
    public function up(): void { Schema::table('sites', fn (\$t) => \$t->text('extra')->nullable()); }
    public function down(): void { Schema::table('sites', fn (\$t) => \$t->dropColumn('extra')); }
};"
w database/migrations/2100_01_01_000100_add_idx.php "<?php
return new class extends Migration {
    public \$withinTransaction = false;
    public function up(): void { DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS sites_extra_idx ON sites (extra)'); }
    public function down(): void { DB::statement('DROP INDEX CONCURRENTLY IF EXISTS sites_extra_idx'); }
};"
w routes/console.php "<?php
Schedule::command('audit:months')->daily();
Schedule::command('products:purge-trash')->daily();"
w app/Modules/Shared/Support/RichTextSanitizer.php '<?php // v2'
w themes/default/x.blade.php 'x'; w lang/vi.json '{}'; w tests/Unit/FooTest.php '<?php'; w docs/a.md 'a'
w resources/css/storefront.css 'a{color:red} .sf-newclass{}'
w resources/js/app.js "x(); bsNewThing(); const lazy = () => import('./lazy.js');"
w resources/js/lazy.js 'lazy()'
git -C "$SRC" add -A && gitc -m full
FULL=$(git -C "$SRC" rev-parse HEAD)
# the same release on top of a prod that already ran a migration numbered after its two files
branch t-late-base; w database/migrations/2150_01_01_000000_shipped_earlier.php '<?php'
git -C "$SRC" add -A && gitc -m 'old, with a later-numbered migration'; LATE_OLD=$(git -C "$SRC" rev-parse HEAD)
quiet git -C "$SRC" -c user.name=t -c user.email=t@t cherry-pick "$FULL"; LATE_FULL=$(git -C "$SRC" rev-parse HEAD)
# migration shapes for the flag patterns, among them the two real files the first review found unflagged
branch t-flags
w database/migrations/3000_01_01_000000_builder_update.php "<?php
return new class extends Migration {
    public function up(): void {
        Schema::create('site_types', function (Blueprint \$t) { \$t->id(); });
        DB::table('sites')->whereNull('site_type_id')->update(['site_type_id' => 1]);
    }
};"
w database/migrations/3000_01_01_000100_aliased_update.php "<?php
return new class extends Migration {
    public function up(): void {
        foreach (['logo', 'favicon'] as \$column) {
            run_sql(<<<SQL
                    UPDATE site_profiles AS p SET {\$column} = NULL
                    WHERE NOT EXISTS (SELECT 1 FROM media m WHERE m.id = p.{\$column})
                SQL);
        }
    }
};"
w database/migrations/3000_01_01_000200_alias_without_as.php "<?php
return new class extends Migration {
    public function up(): void { run_sql('update site_profiles p set x = null'); }
};"
w database/migrations/3000_01_01_000300_add_only.php "<?php
return new class extends Migration {
    public function up(): void {
        Schema::table('sites', function (Blueprint \$t) {
            \$t->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete()->onUpdate('cascade');
            \$t->timestamp('seen_at')->nullable()->useCurrentOnUpdate();
        });
    }
    public function down(): void { DB::table('sites')->update(['x' => 1]); }
};"
w database/migrations/3000_01_01_000400_eloquent.php "<?php
return new class extends Migration {
    public function up(): void { Schema::create('things', fn (\$t) => \$t->id()); Role::create(['name' => 'x']); }
};"
w database/migrations/3000_01_01_000500_pdo.php "<?php
return new class extends Migration {
    public function up(): void { \$this->conn()->getPdo()->exec('delete from things'); }
};"
w database/migrations/3000_01_01_000600_insert_using.php "<?php
return new class extends Migration {
    public function up(): void { \$q->from('a')->insertUsing(['x'], \$sub); }
};"
# the write shapes the second review listed: Eloquent destroy, the quiet and OrFail instance writes, restore,
# touch, and a command or seeder run from a migration
n=0
for body in "Media::destroy([1, 2]);" "\$m->saveQuietly();" "\$m->updateQuietly(['x' => 1]);" "\$m->deleteQuietly();" \
    "\$m->restore();" "\$m->touch();" "Artisan::call('site:link-contact-page');" "\$this->call(RoleSeeder::class);" \
    "\$m->forceDeleteQuietly();" "\$m->updateOrFail(['x' => 1]);"; do
    w "database/migrations/3000_01_01_001${n}00_write_$n.php" "<?php
return new class extends Migration {
    public function up(): void { $body }
};"
    n=$((n + 1))
done
# the third review's shapes: relation writes, statics that load a model to write it, incrementEach, forceDestroy, push
n=0
for body in "\$s->roles()->create(['x' => 1]);" "\$s->roles()->attach(1);" "\$s->roles()->sync([1]);" "\$s->roles()->saveMany([]);" \
    "Site::all();" "Site::find(1);" "Site::findOrFail(1);" "\$m->incrementEach(['n' => 1]);" "Media::forceDestroy([1]);" "\$m->push();"; do
    w "database/migrations/3000_01_01_002${n}00_write2_$n.php" "<?php
return new class extends Migration {
    public function up(): void { $body }
};"
    n=$((n + 1))
done
git -C "$SRC" add -A && gitc -m flags; FLAGSC=$(git -C "$SRC" rev-parse HEAD)
branch t-unknown; w weird/thing.txt x; w app/Modules/X/Foo.php '<?php // 2'; git -C "$SRC" add -A && gitc -m unknown; UNKNOWN=$(git -C "$SRC" rev-parse HEAD)
branch t-sched; w routes/console.php "<?php
Schedule::command('audit:months')->daily();
Schedule::command('x:new')->daily();"; git -C "$SRC" add -A && gitc -m sched; SCHED=$(git -C "$SRC" rev-parse HEAD)
branch t-sched2; w routes/console.php "<?php
Schedule::command('audit:months')->daily();
Schedule::command('xa')->daily();
Schedule::command('x:b')->daily();"; git -C "$SRC" add -A && gitc -m sched2; SCHED2=$(git -C "$SRC" rev-parse HEAD)
branch t-env; w config/app.php "<?php return ['name' => env('APP_NAME', 'x'), 'k' => env('NEW_KEY', 'd')];"; git -C "$SRC" add -A && gitc -m env; ENVK=$(git -C "$SRC" rev-parse HEAD)
branch t-env2; w config/app.php "<?php return ['name' => env('APP_NAME', 'x'), 'k' => env('A_NEW', 'd'), 'l' => env('AZ_NEW', 'd')];"; git -C "$SRC" add -A && gitc -m env2; ENVK2=$(git -C "$SRC" rev-parse HEAD)
branch t-worker; w deploy/media-worker/src/index.js "export default {};"; git -C "$SRC" add -A && gitc -m worker; WORKER=$(git -C "$SRC" rev-parse HEAD)
branch t-perm; w app/Modules/Rbac/Registry/PermissionRegistry.php '<?php // a new permission'; git -C "$SRC" add -A && gitc -m perm; PERM=$(git -C "$SRC" rev-parse HEAD)
# a migration prod already ran, edited after it shipped (its down() and docblock), beside a new one
branch t-edit; w database/migrations/0001_01_01_000000_base.php "<?php /** down() hardened */ Schema::create('sites', fn (\$t) => \$t->id());"
w database/migrations/2400_01_01_000000_new.php "<?php
return new class extends Migration {
    public function up(): void { Schema::create('fresh', fn (\$t) => \$t->id()); }
};"
git -C "$SRC" add -A && gitc -m edit; EDIT=$(git -C "$SRC" rev-parse HEAD)
EDIT_SHA=$(git -C "$SRC" show "$EDIT:database/migrations/0001_01_01_000000_base.php" | sha256sum | cut -d' ' -f1)
branch t-octane; w config/octane.php '<?php return ["listeners" => ["one", "two"]];'; git -C "$SRC" add -A && gitc -m octane; OCT=$(git -C "$SRC" rev-parse HEAD)
OCT_SHA=$(git -C "$SRC" show "$OCT:config/octane.php" | sha256sum | cut -d' ' -f1)
w docker-compose.prod.yml 'services: {}'; git -C "$SRC" add -A && gitc -m octcompose; OCTC=$(git -C "$SRC" rev-parse HEAD)
OCTC_SHA=$(git -C "$SRC" show "$OCTC:docker-compose.prod.yml" | sha256sum | cut -d' ' -f1)
branch t-octdel; git -C "$SRC" rm -q config/octane.php; gitc -m octdel; OCTDEL=$(git -C "$SRC" rev-parse HEAD)
branch t-editdel; git -C "$SRC" rm -q database/migrations/0002_01_01_000000_more.php; gitc -m editdel; EDITDEL=$(git -C "$SRC" rev-parse HEAD)
# outside a transaction: a column change and a CONCURRENTLY index in one file
branch t-colconc; w database/migrations/2300_01_01_000000_add_col_and_idx.php "<?php
return new class extends Migration {
    public \$withinTransaction = false;
    public function up(): void {
        Schema::table('sites', fn (\$t) => \$t->text('extra')->nullable());
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS sites_extra_idx ON sites (extra)');
    }
};"; git -C "$SRC" add -A && gitc -m colconc; COLCONC=$(git -C "$SRC" rev-parse HEAD)
# the project's usual column add: outside a transaction with a short lock-timeout retry, no index
branch t-briefly; w database/migrations/2300_01_01_000000_add_col_and_idx.php "<?php
return new class extends Migration {
    public \$withinTransaction = false;
    public function up(): void {
        \$this->briefly(fn () => Schema::table('sites', fn (\$t) => \$t->text('extra')->nullable()));
    }
};"; git -C "$SRC" add -A && gitc -m briefly; BRIEFLY=$(git -C "$SRC" rev-parse HEAD)
branch t-newtable; w database/migrations/2300_01_01_000000_add_col_and_idx.php "<?php
return new class extends Migration {
    public \$withinTransaction = false;
    public function up(): void {
        Schema::create('counters', fn (\$t) => \$t->id());
        DB::statement('ALTER TABLE counters ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE counters FORCE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE counters SET (autovacuum_vacuum_scale_factor = 0.01)');
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS counters_type_idx ON counters (type)');
    }
    public function down(): void { Schema::dropIfExists('counters'); DB::statement('ALTER TABLE sites DROP COLUMN x'); }
};"; git -C "$SRC" add -A && gitc -m newtable; NEWTABLE=$(git -C "$SRC" rev-parse HEAD)
# inside a transaction a column change beside an index needs no MIG_NOTX_OK; outside one, a data-only file neither
branch t-txidx; w database/migrations/2300_01_01_000000_add_col_and_idx.php "<?php
return new class extends Migration {
    public function up(): void {
        Schema::table('sites', function (\$t) { \$t->text('extra')->nullable(); \$t->index('extra'); });
    }
};"; git -C "$SRC" add -A && gitc -m txidx; TXIDX=$(git -C "$SRC" rev-parse HEAD)
# a migration that relaxes NOT NULL in up(): step 4 sees a changed snapshot line, so the plan asks for it first
branch t-shrink; w database/migrations/2400_01_01_000000_relax.php "<?php
return new class extends Migration {
    public function up(): void { Schema::table('sites', fn (\$t) => \$t->string('name')->nullable()->change()); }
};"; git -C "$SRC" add -A && gitc -m shrink; SHRINK=$(git -C "$SRC" rev-parse HEAD)
branch t-shrinkraw; w database/migrations/2400_01_01_000000_relax.php "<?php
return new class extends Migration {
    public function up(): void { DB::statement('ALTER TABLE sites ALTER name  DROP
        NOT NULL'); }
};"; git -C "$SRC" add -A && gitc -m shrinkraw; SHRINKRAW=$(git -C "$SRC" rev-parse HEAD)
branch t-shrinktype; w database/migrations/2400_01_01_000000_relax.php "<?php
return new class extends Migration {
    public function up(): void { DB::statement('ALTER TABLE sites ALTER line2
        TYPE text'); }
};"; git -C "$SRC" add -A && gitc -m shrinktype; SHRINKTYPE=$(git -C "$SRC" rev-parse HEAD)
branch t-notxdata; w database/migrations/2300_01_01_000000_add_col_and_idx.php "<?php
return new class extends Migration {
    public \$withinTransaction = false;
    public function up(): void {
        DB::table('sites')->where('id', 0)->update(['name' => 'x']);
    }
};"; git -C "$SRC" add -A && gitc -m notxdata; NOTXDATA=$(git -C "$SRC" rev-parse HEAD)
branch t-notxconn; w database/migrations/2300_01_01_000000_add_col_and_idx.php "<?php
return new class extends Migration {
    public \$withinTransaction = false;
    public function up(): void {
        Schema::connection('pgsql_admin')->table('sites', fn (\$t) => \$t->text('extra')->nullable());
        DB::connection()->getSchemaBuilder()->table('sites', fn (\$t) => \$t->index('extra'));
    }
};"; git -C "$SRC" add -A && gitc -m notxconn; NOTXCONN=$(git -C "$SRC" rev-parse HEAD)
branch t-notxctor; w database/migrations/2300_01_01_000000_add_col_and_idx.php "<?php
return new class extends Migration {
    public function __construct() { \$this->withinTransaction = FALSE; }
    public function up(): void {
        Schema::table('sites', fn (\$t) => \$t->text('extra')->nullable());
    }
};"; git -C "$SRC" add -A && gitc -m notxctor; NOTXCTOR=$(git -C "$SRC" rev-parse HEAD)
branch t-notxlate; w database/migrations/2300_01_01_000000_add_col_and_idx.php "<?php
return new class extends Migration {
    public function up(): void {
        Schema::table('sites', fn (\$t) => \$t->text('extra')->nullable());
    }
    public function down(): void {
    }
    /** run each statement on its own */ public \$withinTransaction = false;
};"; git -C "$SRC" add -A && gitc -m notxlate; NOTXLATE=$(git -C "$SRC" rev-parse HEAD)
branch t-notxzero; w database/migrations/2300_01_01_000000_add_col_and_idx.php "<?php
return new class extends Migration {
    public \$withinTransaction = 0;
    public function up(): void { Schema::table('sites', fn (\$t) => \$t->text('extra')->nullable()); }
};"; git -C "$SRC" add -A && gitc -m notxzero; NOTXZERO=$(git -C "$SRC" rev-parse HEAD)
branch t-notxtrait; w database/migrations/2300_01_01_000000_add_col_and_idx.php "<?php
return new class extends Migration {
    use RunsOutsideTransaction;
    public function up(): void { Schema::table('sites', fn (\$t) => \$t->text('extra')->nullable()); }
};"; git -C "$SRC" add -A && gitc -m notxtrait; NOTXTRAIT=$(git -C "$SRC" rev-parse HEAD)
branch t-notxcommit; w database/migrations/2300_01_01_000000_add_col_and_idx.php "<?php
return new class extends Migration {
    public function up(): void {
        DB::statement('COMMIT');
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS sites_extra_idx ON sites (extra)');
    }
};"; git -C "$SRC" add -A && gitc -m notxcommit; NOTXCOMMIT=$(git -C "$SRC" rev-parse HEAD)
branch t-txtrue; w database/migrations/2300_01_01_000000_add_col_and_idx.php "<?php
return new class extends Migration
{
    public \$withinTransaction = true;
    public function up(): void { Schema::table('sites', fn (\$t) => \$t->text('extra')->nullable()); }
};"; git -C "$SRC" add -A && gitc -m txtrue; TXTRUE=$(git -C "$SRC" rev-parse HEAD)
# a big file: under pipefail a grep -q that stops early used to kill its writer and lose the flags
branch t-big; { printf '%s\n' '<?php' 'return new class extends Migration {' '    public $withinTransaction = false;' '    public function up(): void {' \
    "        Schema::table('sites', fn (\$t) => \$t->text('extra')->nullable());"
    for i in $(seq 1 6000); do printf "        DB::statement('SELECT %d');\n" "$i"; done
    printf '%s\n' "        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS sites_extra_idx ON sites (extra)');" '    }' '};'; } > "$SRC/database/migrations/2300_01_01_000000_add_col_and_idx.php"
git -C "$SRC" add -A && gitc -m big; BIG=$(git -C "$SRC" rev-parse HEAD)
branch t-kinds
for p in database/content-packs/p/pages.json package.json resources/js/app.js routes/web.php config/octane.php \
    database/data/units.csv database/page-templates/README.md database/page-templates/media/hero.jpg database/page-templates/media/hero.png database/page-templates/media/hero.webp database/page-templates/templates.json \
    database/page-templates-old/x.json database/page-templates/reader.php \
    docker-compose.prod.yml deploy/Caddyfile deploy/media-worker/src/index.js app/Modules/Rbac/Registry/PermissionRegistry.php themes/default/y.blade.php \
    lang/en.json scripts/backup-prod-db.sh scripts/other.mjs tests/Unit/BarTest.php docs/b.md weird/thing.txt; do w "$p" changed; done
w "docs/Biểu mẫu.dc.html" x; w public/x.php '<?php'; w public/.htaccess x; w public/vendor/.htaccess x; w public/robots.txt x
w composer.lock '{"packages":[{"name":"laravel/framework","version":"v13.2.0"}]}'
w database/migrations/0001_01_01_000000_base.php '<?php // edited'
git -C "$SRC" rm -q database/migrations/0002_01_01_000000_more.php
w database/migrations/2200_01_01_000000_x.php '<?php'
git -C "$SRC" add -A && gitc -m kinds; KINDS=$(git -C "$SRC" rev-parse HEAD)
# the engine under test, committed on its own branch (the tmux line pins this commit)
branch engine
mkdir -p "$SRC/scripts/deploy" && cp "$HERE/../deploy.sh" "$HERE/../launch.sh" "$SRC/scripts/deploy/"
git -C "$SRC" add -A && gitc -m engine
ECOMMIT=$(git -C "$SRC" rev-parse HEAD) EBLOB=$(git -C "$SRC" rev-parse HEAD:scripts/deploy/deploy.sh)
git clone -q --bare "$SRC" "$ORIGIN"
# the engine commit is merged: origin/main of the dev repo contains it (launch.sh refuses any other commit)
git -C "$ORIGIN" update-ref refs/heads/main "$ECOMMIT"
git -C "$SRC" remote add origin "$ORIGIN" && git -C "$SRC" fetch -q origin
# the same engine blob on a commit that never reached origin/main
git -C "$SRC" checkout -q -b engine-unmerged engine; w scripts/deploy/x.txt x; git -C "$SRC" add -A && gitc -m unmerged
UNMERGED=$(git -C "$SRC" rev-parse HEAD); git -C "$SRC" checkout -q engine

# ---------------------------------------------------------------- one fake prod per scenario
N=0
fresh() { # fresh <target>: a new fake prod at OLD, its fake DB files, profile and runs folder
    N=$((N + 1)); S=$ROOT/s$N; FAKE=$S/fake PROD=$S/prod RUNS=$S/runs TGT=$1
    mkdir -p "$FAKE" "$S/bk" "$RUNS"
    git clone -q "$ORIGIN" "$PROD" && git -C "$PROD" checkout -q -B main "$OLD"
    printf 'APP_NAME=x\nAPP_KEY=secret-not-printed\n' > "$PROD/.env"
    printf 'DB_ADMIN_PASSWORD=x\n' > "$S/secret.env"
    ls "$PROD/database/migrations" | sed 's/\.php$//' > "$FAKE/migrations.txt"
    printf '%s\n' 'col|sites|id|bigint|notnull' 'idx|sites|sites_pkey|valid' 'con|sites|sites_pkey|p|validated' > "$FAKE/catalog.txt"
    echo 'col|sites|extra|text|null' > "$FAKE/catalog-add-2100_01_01_000000_add_col"
    echo 'idx|sites|sites_extra_idx|valid' > "$FAKE/catalog-add-2100_01_01_000100_add_idx"
    echo 1 > "$FAKE/oneoff-count"; echo 2 > "$FAKE/pre-count"
    mkdir -p "$PROD/storage/framework/views"; echo old > "$PROD/storage/framework/views/page.php"   # a view the serving workers compiled
    mkdir -p "$PROD/storage/logs"   # an old line of each kind: from before the run, never counted
    printf '[2026-01-01 00:00:00] production.ERROR: cached plan must not change result type\n[2026-01-01 00:00:00] production.CRITICAL: The superuser database password is loaded\n' > "$PROD/storage/logs/laravel.log"
    printf '/bai-1\n/bai-2\n' > "$FAKE/pages"; echo 404 > "$FAKE/code_bai-1"   # release_pages keeps the first that opens
    cat > "$S/profile" <<EOF
PROD=$PROD PREFIX=fake_deploy_ COMPOSE_PROJECT=fake-deploy BK=$S/bk SECRETS=$S/secret.env DEPLOY_RUNS=$RUNS
REPO=t/t IMAGE=fake:img MIN_DISK_GB=0 LOCK_RETRY_SLEEP=0 QUIET_FROM=0 QUIET_TO=59 STUB_BIN=$STUB
EOF
    release
}
release() { # release [extra lines]: the release file of the scenario
    REL=$S/release.sh
    {
        printf 'OLD=%s\nTARGET=%s\nHOST=fake.test\nPAGES=(/ /lien-he /admin/login)\n' "$OLD" "$TGT"
        if [ "$TGT" = "$FULL" ] || [ "$TGT" = "$LATE_FULL" ]; then cat <<'EOF'
DECLARED=(migration schedule sanitizer)
MIGRATIONS=(2100_01_01_000000_add_col 2100_01_01_000100_add_idx)
declare -gA MIG_OK=([2100_01_01_000100_add_idx]="index only, CONCURRENTLY")
declare -gA PGB_SKIP=([2100_01_01_000100_add_idx]="index only")
declare -gA MIG_NOTX_OK=([2100_01_01_000100_add_idx]="only CREATE INDEX CONCURRENTLY, no column change")
SCHEDULE_ADDED=(products:purge-trash)
ONEOFFS=(sample)
oneoff_sample() { case "$1" in
    preview) q "SELECT FAKE_ONEOFF" ;;
    apply) [ "$2" = 1 ] || die "apply got '$2', not the preview count"; art fake:oneoff; echo 0 > "$FAKE/oneoff-count" ;;
    verify) touch "$FAKE/verified" ;;
esac; }
ONEOFFS_PRE=(early)
oneoff_early() { case "$1" in
    preview) q "SELECT FAKE_PRE" ;;
    apply) [ ! -e "$FAKE/exit-in-pre" ] || exit 3   # an exit that skips die
        [ "$2" = 2 ] || die "early apply got '$2', not the preview count"; art fake:pre; echo 0 > "$FAKE/pre-count" ;;
    verify) touch "$FAKE/pre-verified" ;;
esac; }
release_guard() { [ ! -e "$FAKE/past-deadline" ] || die "hạn của bản thử đã qua"; }
release_pages() { local p; p=$(first_open "SELECT FAKE_PAGES"); [ -n "$p" ] || die "no page opens"; echo "$p"; }
BUILD_DYNAMIC=(resources/js/lazy.js)
BUILD_MARKERS=("resources/js/app.js bsNewThing" "resources/css/storefront.css sf-newclass")
EOF
        fi
        printf '%s\n' "$@"
    } > "$REL"
}
launch() { # launch [step]: the owner's line, exactly as plan prints it, with the test profile; output in $OUT. A run that hangs is killed (RC 137)
    OUT=$S/out-$RANDOM.txt
    ( export DEPLOY_PROFILE=$S/profile DEPLOY_DEV_REPO=$SRC DEPLOY_RUNS_DIR=$RUNS FAKE FAKE_PROD=$PROD PATH="$STUB:$PATH"
      timeout -s KILL 120 bash -c "$(git -C "$SRC" show "$ECOMMIT:scripts/deploy/launch.sh")" launch "${LBLOB_COMMIT:-$ECOMMIT}" "${LBLOB:-$EBLOB}" "$REL" "${LSHA:-$(sha256sum "$REL" | cut -d' ' -f1)}" "$@" ) > "$OUT" 2>&1
    RC=$?
}
head_is() { [ "$(git -C "$PROD" rev-parse HEAD)" = "$1" ]; }
calls() { grep -c -- "$1" "$FAKE/calls.log" 2>/dev/null || true; }
line_of() { grep -n -- "$1" "$FAKE/calls.log" | sed -n "${2:-1}p" | cut -d: -f1; }
says() { grep -qF -- "$1" "$OUT"; }
RELOAD="exec fake_deploy_app curl .*-X POST http://localhost:2019/frankenphp/workers/restart"
AGAIN="docker restart -t 10 fake_deploy_app"   # the way out when the server does not reload its workers
both_up() { [ ! -e "$FAKE/down-fake_deploy_horizon" ] && [ ! -e "$FAKE/down-fake_deploy_scheduler" ]; }

echo "== classify: every kind"
EXP="migration A database/migrations/2200_01_01_000000_x.php
migration-edit M database/migrations/0001_01_01_000000_base.php
migration-edit D database/migrations/0002_01_01_000000_more.php
content-pack A database/content-packs/p/pages.json
data A database/data/units.csv
data A database/page-templates/README.md
data A database/page-templates/media/hero.jpg
data A database/page-templates/media/hero.png
data A database/page-templates/media/hero.webp
data A database/page-templates/templates.json
unknown A database/page-templates-old/x.json
unknown A database/page-templates/reader.php
composer-lock M composer.lock
npm M package.json
assets M resources/js/app.js
routes M routes/web.php
server M config/octane.php
server A docker-compose.prod.yml
server A deploy/Caddyfile
worker A deploy/media-worker/src/index.js
permission A app/Modules/Rbac/Registry/PermissionRegistry.php
view A themes/default/y.blade.php
text A lang/en.json
ops-script A scripts/backup-prod-db.sh
tooling A scripts/other.mjs
tooling A tests/Unit/BarTest.php
tooling A docs/b.md
tooling A docs/Biểu mẫu.dc.html
server A public/x.php
server A public/.htaccess
server A public/vendor/.htaccess
public A public/robots.txt
unknown A weird/thing.txt"
GOT=$(bash "$SRC/scripts/deploy/deploy.sh" classify "$SRC" "$OLD" "$KINDS" | tr '\t' ' ' | sort)
ok '[ "$GOT" = "$(printf "%s\n" "$EXP" | sort)" ]' "path → class table ($(printf '%s\n' "$EXP" | wc -l) kinds incl. unknown, edited and deleted migration)"
[ "$GOT" = "$(printf '%s\n' "$EXP" | sort)" ] || diff <(printf '%s\n' "$EXP" | sort) <(printf '%s\n' "$GOT")
GOT=$(bash "$SRC/scripts/deploy/deploy.sh" classify "$SRC" "$OLD" "$FULL" | cut -f1 | sort -u | tr '\n' ' ')
ok '[ "$GOT" = "assets migration sanitizer schedule text tooling view " ]' "full range classes: $GOT"

echo "== migration flags: data writes are non-additive"
GOT=$(bash "$SRC/scripts/deploy/deploy.sh" flags "$SRC" "$FLAGSC" | grep '^3000_' | tr '\t' ' ')
EXP="3000_01_01_000000_builder_update nonadd table
3000_01_01_000100_aliased_update nonadd
3000_01_01_000200_alias_without_as nonadd
3000_01_01_000300_add_only table
3000_01_01_000400_eloquent nonadd table
3000_01_01_000500_pdo nonadd
3000_01_01_000600_insert_using nonadd
3000_01_01_001000_write_0 nonadd
3000_01_01_001100_write_1 nonadd
3000_01_01_001200_write_2 nonadd
3000_01_01_001300_write_3 nonadd
3000_01_01_001400_write_4 nonadd
3000_01_01_001500_write_5 nonadd
3000_01_01_001600_write_6 nonadd
3000_01_01_001700_write_7 nonadd
3000_01_01_001800_write_8 nonadd
3000_01_01_001900_write_9 nonadd
3000_01_01_002000_write2_0 nonadd
3000_01_01_002100_write2_1 nonadd
3000_01_01_002200_write2_2 nonadd
3000_01_01_002300_write2_3 nonadd
3000_01_01_002400_write2_4 nonadd
3000_01_01_002500_write2_5 nonadd
3000_01_01_002600_write2_6 nonadd
3000_01_01_002700_write2_7 nonadd
3000_01_01_002800_write2_8 nonadd
3000_01_01_002900_write2_9 nonadd"
ok '[ "$GOT" = "$EXP" ]' "builder update (0008 shape), aliased UPDATE (2051 shape), alias without AS, Eloquent create, PDO exec, insertUsing, ::destroy, saveQuietly/updateQuietly/deleteQuietly/forceDeleteQuietly, updateOrFail, restore, touch, Artisan::call, \$this->call → nonadd; onUpdate/nullOnDelete/useCurrentOnUpdate and a write in down() stay additive"
[ "$GOT" = "$EXP" ] || diff <(printf '%s\n' "$EXP") <(printf '%s\n' "$GOT")

echo "== plan: git only, flags, hash line"
fresh "$FULL"; : > "$FAKE/calls.log"
git -C "$SRC" checkout -q engine
PLAN=$S/plan.txt
( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$PLAN" 2>&1; RC=$?
ok '[ "$RC" = 0 ]' "plan exits 0"
ok '[ ! -s "$FAKE/calls.log" ]' "plan called no docker, gh or pnpm"
ok 'grep -q "2100_01_01_000000_add_col: \[table\] PgBouncer: restart" "$PLAN"' "add_col flagged table only (down() and comments ignored), restart"
ok 'grep -q "add_idx: \[raw nonadd table concurrent\] PgBouncer: no-restart (PGB_SKIP: index only)" "$PLAN"' "add_idx raw + concurrent, restart narrowed"
ok 'grep -qF "launch $ECOMMIT $EBLOB $REL $(sha256sum "$REL" | cut -d" " -f1)" "$PLAN"' "the owner line carries commit, engine blob and release sha256"
ok 'grep -q "một lần trước khi nạp lại.*: early" "$PLAN" && grep -q "optimize (trừ view), một lần trước khi nạp lại (code mới, worker cũ còn phục vụ): early, view:clear, nạp lại worker (không được thì khởi động lại container app), view:clear" "$PLAN"' "the plan names the pre-reload one-off between optimize and the reload"
release 'unset "MIG_OK[2100_01_01_000100_add_idx]"'
( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$PLAN" 2>&1; RC=$?
ok '[ "$RC" = 1 ] && grep -q "MIG_OK" "$PLAN"' "raw SQL migration without a reviewed reason stops"
release 'docker() { echo LEAK; }; gh run list'
( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$PLAN" 2>&1; RC=$?
ok '[ "$RC" = 1 ] && grep -q "không được gọi gh" "$PLAN" && [ ! -s "$FAKE/calls.log" ]' "plan mode blocks gh even from the release file"
release 'SCHEMA_REMOVED_OK=("sites extra")'
( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$PLAN" 2>&1; RC=$?
ok '[ "$RC" = 1 ] && grep -q "SCHEMA_REMOVED_OK: dòng" "$PLAN"' "a SCHEMA_REMOVED_OK line not in snapshot form stops the plan"
release 'SCHEMA_REMOVED_OK=("col|sites|created_at|timestamp(0) with time zone|null" "col|sites|name|character varying(255)|notnull" "con|sites|sites_owner_fk|f|NOT-VALID")'
( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$PLAN" 2>&1; RC=$?
ok '[ "$RC" = 0 ] && grep -qF "timestamp(0) with time zone|null" "$PLAN"' "SCHEMA_REMOVED_OK lines with spaces in the column type (as format_type prints them) pass the plan"
release 'SCHEMA_REMOVED_OK=("col|sites|created_at|timestamp(0) with time zone")'
( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$PLAN" 2>&1; RC=$?
ok '[ "$RC" = 1 ] && grep -q "SCHEMA_REMOVED_OK: dòng" "$PLAN"' "a col| line without its null/notnull field stops the plan"
release 'ONEOFFS_PRE=(early missing)'
( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$PLAN" 2>&1; RC=$?
ok '[ "$RC" = 1 ] && grep -q "thiếu hàm oneoff_missing" "$PLAN"' "a pre-reload one-off without its function stops the plan"
release 'ONEOFFS_PRE=(sample)'
( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$PLAN" 2>&1; RC=$?
ok '[ "$RC" = 1 ] && grep -q "cả ONEOFFS và ONEOFFS_PRE" "$PLAN"' "a one-off in both lists stops the plan"
release; touch "$FAKE/past-deadline"
( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$PLAN" 2>&1; RC=$?
rm -f "$FAKE/past-deadline"
ok '[ "$RC" = 1 ] && grep -q "hạn của bản thử đã qua" "$PLAN"' "the plan runs the release guard"
release 'BUILD_MARKERS=("resources/js/app.js notInTheSource")'
( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$PLAN" 2>&1; RC=$?
ok '[ "$RC" = 1 ] && grep -q "không có trong resources/" "$PLAN"' "a build marker missing from resources/ at TARGET stops the plan"
release 'BUILD_MARKERS=("resources/js/app.js x()")'
( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$PLAN" 2>&1; RC=$?
ok '[ "$RC" = 1 ] && grep -q "đã có ở" "$PLAN"' "a build marker already at OLD (proves nothing) stops the plan"
release
( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$PLAN" 2>&1
INNER=$(sed -n "s/^  ! tmux new-session -d -s deploy-[0-9a-f]\{8\}-\$(date +%d%H%M%S) '\(.*\); exec bash'\$/\1/p" "$PLAN")
ok '[ -n "$INNER" ]' "the owner line names its own tmux session (target + start time), never a fixed name"
BADC=$(printf '%040d' 7)
( export DEPLOY_PROFILE=$S/profile DEPLOY_RUNS_DIR=$S/runs FAKE PATH="$STUB:$PATH"
  bash -c "${INNER//show $ECOMMIT:/show $BADC:}" ) > "$S/line.txt" 2>&1; RC=$?
ok '[ -n "$INNER" ] && [ "$RC" != 0 ] && grep -q "DỪNG: không đọc được launch.sh" "$S/line.txt" && [ ! -s "$FAKE/calls.log" ]' "the owner line with an unreadable launcher stops (rc $RC), no empty bash -c"

echo "== launcher: pinned hashes"
fresh "$FULL"
LBLOB=0123456789012345678901234567890123456789 launch
ok '[ "$RC" != 0 ] && says "khác blob đã duyệt" && head_is "$OLD"' "wrong engine blob refuses before anything runs"
LSHA=$(printf '%064d' 0) launch
ok '[ "$RC" != 0 ] && says "khác mã kiểm đã duyệt" && head_is "$OLD"' "wrong release sha256 refuses"
ok '[ ! -s "$FAKE/calls.log" ]' "no stub call before the hash checks pass"
LBLOB_COMMIT=$UNMERGED launch
ok '[ "$RC" != 0 ] && says "chưa nằm trên origin/main" && head_is "$OLD" && [ ! -s "$FAKE/calls.log" ]' "an engine commit not on origin/main is refused (same engine blob)"

echo "== full run on the fake prod"
served() { # the build serving on the fake prod before the deploy: one CSS file its manifest names, one it does not
    mkdir -p "$PROD/public/build/assets" && echo "old" > "$PROD/public/build/assets/served-before.css" && echo "older" > "$PROD/public/build/assets/kept-from-older.css" \
        && echo '{"resources/css/storefront.css":{"file":"assets/served-before.css"},"x":{"file":"../escape.css"}}' > "$PROD/public/build/manifest.json" \
        && echo bad > "$PROD/public/escape.css"
}
fresh "$FULL"; served
ARC=$RUNS/build-archive; mkdir -p "$ARC/assets" "$RUNS/older-run/prev-build/assets"; echo x > "$RUNS/older-run/prev-build/assets/x.css"
mkdir -p "$RUNS/stale-run/prev-build/assets"; echo s > "$RUNS/stale-run/prev-build/assets/stale.css"; touch -d '3 days ago' "$RUNS/stale-run/prev-build"
echo ancient > "$ARC/assets/ancient.css"; touch -d '3 days ago' "$ARC/assets/ancient.css"   # served last 3 days ago: past the 2-day window
echo recent > "$ARC/assets/recent.css"; touch -d '1 day ago' "$ARC/assets/recent.css"      # served last yesterday: inside it
launch
ok '[ "$RC" = 0 ] && says "===== XONG"' "deploy ends XONG (rc $RC)"
[ "$RC" = 0 ] || tail -25 "$OUT"
ok 'head_is "$FULL"' "prod HEAD is TARGET"
ok 'grep -qx 2100_01_01_000100_add_idx "$FAKE/migrations.txt" && grep -qx 2100_01_01_000000_add_col "$FAKE/migrations.txt"' "both migrations recorded"
A=$(line_of "MIGRATED 2100_01_01_000000_add_col"); R=$(line_of "restart -t 2 fake_deploy_pgbouncer"); H=$(line_of "docker stop -t 100 fake_deploy_horizon"); H2=$(line_of "docker start fake_deploy_horizon"); B=$(line_of "MIGRATED 2100_01_01_000100_add_idx")
ok '[ -n "$A" ] && [ -n "$R" ] && [ -n "$B" ] && [ "$A" -lt "$R" ] && [ "$R" -lt "$B" ]' "PgBouncer restarted right after the column migration, before the index one ($A < $R < $B)"
ok '[ -n "$H" ] && [ -n "$H2" ] && [ "$H" -lt "$A" ] && [ "$R" -lt "$H2" ] && [ "$H2" -lt "$B" ]' "Horizon is down from before the column migration until after its restart of PgBouncer, and up for the index one ($H < $A < $R < $H2 < $B)"
ok '[ "$(calls "restart -t 2 fake_deploy_pgbouncer")" = 2 ]' "two PgBouncer restarts in all (after add_col, at the reload)"
ok 'says "Dòng lỗi trong nhật ký app từ bước 0 tới lúc nạp lại" && { says "$(TZ=Asia/Ho_Chi_Minh date "+%d/%m") giờ Việt Nam)" || says "$(TZ=Asia/Ho_Chi_Minh date -d "15 minutes ago" "+%d/%m") giờ Việt Nam)"; }' "the count of step 8 names its moment as Vietnam time"
M=$(line_of "MIGRATED 2100_01_01_000100_add_idx"); G=$(line_of "pnpm run build")
ok '[ "$M" -lt "$G" ]' "migrations ran before the code build"
ok 'says "OK   lịch chạy thêm = products:purge-trash"' "schedule diff equals the declared job"
ok 'says "0 would change on 1 site(s)." && [ "$(calls "cms:resanitize-bodies --dry-run")" -ge 1 ] && [ "$(calls "cms:resanitize-bodies$")" = 0 ]' "sanitizer: dry run only"
ok '[ "$(cat "$FAKE/oneoff-count")" = 0 ] && says "OK   sample xem lại sau khi chạy (còn đổi) = 0"' "one-off: preview → apply → re-preview 0"
ok 'says "chỉ mục mới hợp lệ" && says "+ idx|sites|sites_extra_idx|valid"' "schema delta printed and checked"
ok '[ -e "$FAKE/verified" ]' "one-off: apply got the preview count, verify ran"
O=$(line_of "artisan optimize"); P=$(line_of "artisan fake:pre"); L=$(line_of "$RELOAD"); Q1=$(line_of "artisan fake:oneoff")
ok '[ -n "$O" ] && [ -n "$P" ] && [ -n "$L" ] && [ "$O" -lt "$P" ] && [ "$P" -lt "$L" ] && [ "$L" -lt "$Q1" ]' "pre-reload one-off ran after optimize, before the reload; the other one-off after it ($O < $P < $L < $Q1)"
ok '[ "$(cat "$FAKE/pre-count")" = 0 ] && [ -e "$FAKE/pre-verified" ] && says "OK   early xem lại sau khi chạy (còn đổi) = 0" && [ -s "$RUNS/${OLD:0:7}-${FULL:0:8}/oneoff-pre-early" ]' "pre-reload one-off: preview 2 → apply 2 → re-preview 0 → verify, its own mark"
O=$(line_of "artisan optimize --except=views"); L=$(line_of "$RELOAD"); V2=$(line_of "artisan view:clear" 2); V3=$(line_of "artisan view:clear" 3); C=$(line_of "artisan view:cache")
ok '[ -n "$O" ] && [ -n "$V2" ] && [ -n "$V3" ] && [ -n "$C" ] && [ "$(calls "artisan optimize$")" = 0 ] && [ "$L" -lt "$V2" ] && [ "$V2" -lt "$V3" ] && [ "$V3" -lt "$C" ]' "no compiled view crosses the reload: optimize skips views, view:clear right after the reload, view:clear + view:cache at the end ($O; $L < $V2 < $V3 < $C)"
L=$(line_of "$RELOAD"); E=$(line_of "artisan storefront:purge-edge --all")
ok '[ -n "$E" ] && [ "$L" -lt "$E" ] && [ "$(calls "artisan storefront:purge-edge --all")" = 1 ]' "the edge purge is queued once, after the reload ($L < $E)"
S1=$(line_of "docker stop fake_deploy_scheduler"); V1=$(line_of "artisan view:clear"); O=$(line_of "artisan optimize --except=views"); L=$(line_of "$RELOAD"); R=$(line_of "docker restart fake_deploy_scheduler"); H=$(line_of "docker stop -t 100 fake_deploy_horizon" 2); H2=$(line_of "docker start fake_deploy_horizon" 2); K=$(line_of "restart -t 2 fake_deploy_pgbouncer" 2)
ok '[ -n "$S1" ] && [ -n "$R" ] && [ "$S1" -lt "$V1" ] && [ "$S1" -lt "$O" ] && [ "$O" -lt "$V1" ] && [ "$V1" -lt "$L" ] && [ "$L" -lt "$H" ] && [ "$H" -lt "$K" ] && [ "$K" -lt "$H2" ] && [ "$H2" -lt "$R" ] && [ "$(calls "docker start fake_deploy_horizon")" = 2 ] && [ "$(calls "docker stop fake_deploy_scheduler")" = 1 ] && [ "$(calls "docker start fake_deploy_scheduler")" = 0 ]' "the scheduler is stopped before the caches are cleared and started last; after the reload Horizon ends its jobs, PgBouncer restarts, Horizon starts; the views the old workers draw go only right before the reload ($S1 < $O < $V1 < $L < $H < $K < $H2 < $R)"
ok '[ "$(calls "VIEWS held")" = 1 ]' "the compiled views of the serving code are kept in use when the new files land"
ok '! says "Bỏ qua xoá trang lưu ở Cloudflare"' "a long command list (the writer cut off by an early reader) does not make the purge look missing"
ok '[ -s "$PROD/public/build/assets/served-before.css" ] && [ -s "$PROD/public/build/assets/storefront.css-${FULL:0:7}" ]' "the previous build's files stay beside the new build"
ok '[ ! -e "$PROD/public/build/assets/kept-from-older.css" ]' "a file the serving manifest does not name is not carried into the next build"
ok '[ -s "$ARC/assets/served-before.css" ] && cmp -s "$RUNS/${OLD:0:7}-${FULL:0:8}/served-manifest.json" <(echo '"'"'{"resources/css/storefront.css":{"file":"assets/served-before.css"},"x":{"file":"../escape.css"}}'"'"')' "the serving build's files go to the shared archive, its manifest to the run's state"
ok '[ -s "$PROD/public/build/assets/x.css" ] && [ -s "$ARC/assets/x.css" ] && [ ! -e "$RUNS/older-run/prev-build" ]' "an older engine's recent kept copy joins the archive before its folder goes"
ok '[ ! -e "$PROD/public/build/assets/stale.css" ] && [ ! -e "$RUNS/stale-run/prev-build" ]' "an older engine's kept copy past the window is dropped"
ok '[ ! -e "$ARC/../escape.css" ] && [ ! -e "$ARC/escape.css" ] && ! find "$ARC" -name escape.css | grep -q .' "a manifest name leaving public/build is never archived"
ok '[ -s "$PROD/public/build/assets/recent.css" ] && [ -s "$ARC/assets/recent.css" ]' "an archived file served within the window goes back beside the new build"
ok '[ ! -e "$PROD/public/build/assets/ancient.css" ] && [ ! -e "$ARC/assets/ancient.css" ]' "an archived file older than the window is pruned and not restored"
ok '[ ! -e "$RUNS/older-run/prev-build" ]' "a per-run prev-build folder of an older engine is removed"
PB=$RUNS/${OLD:0:7}-${FULL:0:8}/pages-before
ok 'grep -qx "/bai-2 200" "$PB" && ! grep -q "^/bai-1 " "$PB" && says "OK   trang /bai-2 (code cũ trên cấu trúc bảng mới; trước: 200) = 200"' "release_pages: the first page that opens is kept and re-checked on the old code in step 4"
ok 'says "OK   bản build có phần tải sau resources/js/lazy.js = true" && says "OK   bản build: resources/js/app.js có '"'"'bsNewThing'"'"'" && says "OK   bản build: resources/css/storefront.css có '"'"'sf-newclass'"'"'"' "build: lazy chunk and the new strings checked"
LOGF=$(ls "$RUNS"/*-run-*.log | head -1)
ok '[ "$(stat -c %a "$LOGF")" = 600 ] && [ "$(stat -c %a "$RUNS/${OLD:0:7}-${FULL:0:8}")" = 700 ]' "log 0600, state 0700"
ok '! grep -q "secret-not-printed" "$LOGF"' "no .env value in the log"
DUMPS=$(ls "$S/bk" | wc -l)
ok '[ "$DUMPS" = 1 ] && [ "$(stat -c %a "$S/bk/$(ls "$S/bk")")" = 600 ]' "one 0600 dump"
echo "== same deploy: resume refuses another release file, rollback reads the record"
release '# edited after the review'
launch 8
ok '[ "$RC" = 1 ] && says "khác bản ghi lần đầu"' "a resume with a changed release file is refused"
touch "$FAKE/no-purge-command"; release; launch rollback
ok 'says "Bỏ qua xoá trang lưu ở Cloudflare: bản code này chưa có storefront:purge-edge" && [ "$(calls "artisan storefront:purge-edge --all")" = 1 ]' "a rollback to code without the purge command skips it and goes on"
rm -f "$FAKE/no-purge-command"
ok '[ "$RC" = 0 ] && head_is "$OLD"' "rollback puts the code back on OLD"
ok '[ "$(calls "VIEWS held")" = 2 ]' "a rollback keeps the compiled views of the outgoing code in use too"
ok '[ "$(calls "MIGRATED")" = 2 ]' "rollback ran no migration"
ok '[ "$(calls "artisan fake:pre")" = 1 ] && [ "$(calls "$RELOAD")" = 2 ]' "rollback reloads without the pre-reload one-off"
B=$PROD/public/build/assets
ok '[ -s "$B/storefront.css-${OLD:0:7}" ] && [ -s "$B/storefront.css-${FULL:0:7}" ] && [ -s "$B/app.js-${FULL:0:7}" ] && [ -s "$B/served-before.css" ]' "the rollback build keeps TARGET's files (pages it drew stay styled) beside OLD's"
launch 5
ok '[ "$RC" = 0 ] && head_is "$FULL"' "a forward run again after the rollback finishes (a third build)"
ok '[ -s "$B/served-before.css" ] && [ -s "$B/storefront.css-${OLD:0:7}" ] && [ -s "$B/app.js-${OLD:0:7}" ] && [ -s "$B/storefront.css-${FULL:0:7}" ] && [ -s "$B/app.js-${FULL:0:7}" ]' "three builds within the window: every build's files are still served"

echo "== a migration numbered below one prod already ran"
KEEP=$OLD; OLD=$LATE_OLD; fresh "$LATE_FULL"; launch; OLD=$KEEP
ok '[ "$RC" = 0 ] && says "===== XONG" && says "OK   migration mới nhất đã chạy = 2150_01_01_000000_shipped_earlier"' "a release whose migrations sort before one prod already ran still ends XONG"
[ "$RC" = 0 ] || tail -8 "$OUT"
fresh "$FULL"; echo 2150_01_01_000000_no_file >> "$FAKE/migrations.txt"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 7)" && says "không có tệp trong bản"' "a newest row on prod without its file in the target stops step 7"
echo "== a stop in step 3, a migration run meanwhile, then a resume at 3"
KEEP=$OLD; OLD=$LATE_OLD; fresh "$LATE_FULL"; sed -i '/^2150_01_01_000000_shipped_earlier$/d' "$FAKE/migrations.txt"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 3)"' "step 3 stops while an old migration of prod is still pending"
echo 2150_01_01_000000_shipped_earlier >> "$FAKE/migrations.txt"; launch 3; OLD=$KEEP
ok '[ "$RC" = 0 ] && says "===== XONG" && says "OK   migration mới nhất đã chạy = 2150_01_01_000000_shipped_earlier"' "the resume reads the newest migration again, and step 7 expects the one run meanwhile"
[ "$RC" = 0 ] || tail -8 "$OUT"
echo "== a migration that drops or changes a snapshot line needs SCHEMA_REMOVED_OK (or its reason) before anything runs"
SH_REL=('DECLARED=(migration)' 'MIGRATIONS=(2400_01_01_000000_relax)' 'declare -gA MIG_OK=([2400_01_01_000000_relax]="test")')
shplan() { ( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$PLAN" 2>&1; RC=$?; }
fresh "$FULL"; shplan
ok 'grep -q "horizon dừng trong lúc chạy tệp có khởi động lại PgBouncer" "$PLAN" && grep -q "view:clear, dừng horizon (chờ việc đang chạy xong, tối đa 100 giây), khởi động lại PgBouncer, bật horizon, khởi động lại scheduler, view:clear" "$PLAN"' "the plan names the stop of Horizon around both restarts of PgBouncer"
ok '[ "$RC" = 0 ] && ! grep -q "không có PGB_SKIP" "$PLAN"' "an index file with PGB_SKIP keeps no job waiting"
release 'PGB_SKIP=()'; shplan
ok '[ "$RC" = 0 ] && grep -q "LƯU Ý 2100_01_01_000100_add_idx có lệnh chỉ mục CONCURRENTLY và không có PGB_SKIP" "$PLAN" && ! grep -q "LƯU Ý 2100_01_01_000000_add_col" "$PLAN"' "the plan warns of an index file that would hold the queue while it builds"
fresh "$SHRINK"; release "${SH_REL[@]}"; shplan
ok '[ "$RC" = 1 ] && grep -q "SCHEMA_REMOVED_OK trống" "$PLAN" && grep -q "2400_01_01_000000_relax" "$PLAN"' "a ->change() in up() with SCHEMA_REMOVED_OK empty stops the plan"
release "${SH_REL[@]}"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 1)" && says "SCHEMA_REMOVED_OK trống" && head_is "$OLD" && [ "$(calls "MIGRATED")" = 0 ]' "the same release stops step 1 before any migration runs"
release "${SH_REL[@]}" 'SCHEMA_REMOVED_OK=("col|sites|name|character varying(255)|notnull")'; shplan
ok '[ "$RC" = 0 ] && grep -q "migration bớt/đổi cấu trúc bảng.*2400_01_01_000000_relax" "$PLAN"' "with its snapshot line the plan passes and names the file"
release "${SH_REL[@]}" 'SCHEMA_REMOVED_NONE="drops only what it adds"'; shplan
ok '[ "$RC" = 0 ] && grep -q "SCHEMA_REMOVED_NONE): drops only what it adds" "$PLAN"' "with a reason that no snapshot line changes the plan passes and prints it"
release "${SH_REL[@]}" 'SCHEMA_REMOVED_NONE="x"' 'SCHEMA_REMOVED_OK=("col|sites|name|character varying(255)|notnull")'; shplan
ok '[ "$RC" = 1 ] && grep -q "không đi cùng nhau" "$PLAN"' "SCHEMA_REMOVED_NONE beside SCHEMA_REMOVED_OK stops"
fresh "$SHRINKRAW"; release "${SH_REL[@]}"; shplan
ok '[ "$RC" = 1 ] && grep -q "SCHEMA_REMOVED_OK trống" "$PLAN"' "raw SQL without the COLUMN keyword, two spaces and a line break inside the statement stops too"
fresh "$SHRINKTYPE"; release "${SH_REL[@]}"; shplan
ok '[ "$RC" = 1 ] && grep -q "SCHEMA_REMOVED_OK trống" "$PLAN"' "ALTER <column with a digit> TYPE split over two lines stops too (read as one line)"
fresh "$FULL"; release; shplan
ok '[ "$RC" = 0 ] && ! grep -q "migration bớt/đổi cấu trúc bảng" "$PLAN"' "a drop only in down() (and a comment that says DROP COLUMN) asks for nothing"
release 'SCHEMA_REMOVED_NONE="stale"'; shplan
ok '[ "$RC" = 1 ] && grep -q "không migration nào của bản này xoá hay đổi" "$PLAN"' "a SCHEMA_REMOVED_NONE reason with no such migration stops"
echo "== a new migration outside a transaction needs its reason in MIG_NOTX_OK"
CC_REL=('DECLARED=(migration)' 'MIGRATIONS=(2300_01_01_000000_add_col_and_idx)' 'declare -gA MIG_OK=([2300_01_01_000000_add_col_and_idx]="test")')
NOTX_REL=("${CC_REL[@]}" 'declare -gA MIG_NOTX_OK=([2300_01_01_000000_add_col_and_idx]="only a short column add")')
fresh "$COLCONC"; release "${CC_REL[@]}"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 1)" && says "MIG_NOTX_OK" && says "tách làm hai tệp" && head_is "$OLD" && [ "$(calls "MIGRATED")" = 0 ]' "a column change and CONCURRENTLY in one file, undeclared, stop step 1 before anything runs"
fresh "$BRIEFLY"; release "${CC_REL[@]}"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 1)" && says "MIG_NOTX_OK"' "even a short column add outside a transaction stops without its reason"
fresh "$NEWTABLE"; release "${CC_REL[@]}"; launch
ok '[ "$RC" = 1 ] && says "MIG_NOTX_OK"' "a new table built outside a transaction stops without its reason too"
fresh "$BRIEFLY"; release "${NOTX_REL[@]}"; launch
ok '! says "MIG_NOTX_OK" && says "OK   migration mới (theo thứ tự tên)" && says "ngoài giao dịch: only a short column add"' "with its reason the file passes and the plan prints the reason"
fresh "$BRIEFLY"; release "${NOTX_REL[@]}"; shplan
ok '[ "$RC" = 0 ] && ! grep -q "không có PGB_SKIP" "$PLAN"' "a file outside a transaction without CONCURRENTLY gets no such warning"
fresh "$TXIDX"; release "${CC_REL[@]}"; launch
ok '! says "MIG_NOTX_OK" && says "OK   migration mới (theo thứ tự tên)"' "inside a transaction a column change beside an index needs no reason"
fresh "$NOTXDATA"; release "${CC_REL[@]}"; launch
ok '[ "$RC" = 1 ] && says "MIG_NOTX_OK"' "outside a transaction even a data-only file stops without its reason (whether it touches a table is not read)"
for c in "$NOTXCONN" "$NOTXCTOR" "$NOTXLATE" "$NOTXZERO" "$NOTXTRAIT" "$NOTXCOMMIT"; do
    fresh "$c"; release "${CC_REL[@]}"; launch
    ok '[ "$RC" = 1 ] && says "DỪNG (bước 1)" && says "MIG_NOTX_OK"' "outside a transaction, written as $(git -C "$SRC" log -1 --format=%s "$c"), stops without its reason"
done
fresh "$TXTRUE"; release "${CC_REL[@]}"; launch
ok '! says "MIG_NOTX_OK" && says "OK   migration mới (theo thứ tự tên)"' "an explicit withinTransaction = true, with the brace on the next line, needs no reason"
fresh "$TXIDX"; release "${CC_REL[@]}" 'declare -gA MIG_NOTX_OK=([2300_01_01_000000_other]="stale")'; launch
ok '[ "$RC" = 1 ] && says "tệp khai báo nêu migration không có trong bản này: 2300_01_01_000000_other"' "a MIG_NOTX_OK reason for a migration not in the release stops"
FL=$(for i in $(seq 1 30); do bash "$HERE/../deploy.sh" flags "$SRC" "$BIG" | awk -F'\t' '$1=="2300_01_01_000000_add_col_and_idx" {print $2}'; done | sort -u | tr '\n' ';')
ok '[ "$FL" = "raw nonadd table concurrent;" ]' "a 200 KB migration gets the same flags on 30 runs (no flag lost to an early grep exit)"
fresh "$BIG"; release "${CC_REL[@]}"; launch
ok '[ "$RC" = 1 ] && says "MIG_NOTX_OK"' "the 200 KB file outside a transaction stops without its reason"
echo "== a stop between view:clear and the reload, then a rollback: views compiled in between are not kept"
fresh "$FULL"; touch "$FAKE/fail-reload-once"; launch
ok '[ "$RC" = 1 ] && [ -e "$RUNS/${OLD:0:7}-${FULL:0:8}/views-cleared" ]' "the stop leaves the mark that the old workers compile the new views"
rm "$PROD/storage/framework/views/page.php"; echo mixed > "$PROD/storage/framework/views/mixed.php"; launch rollback
ok '[ "$RC" = 0 ] && head_is "$OLD" && [ ! -e "$PROD/storage/framework/views/mixed.php" ] && [ ! -e "$RUNS/${OLD:0:7}-${FULL:0:8}/views-cleared" ]' "the rollback drops them once the files are back, and its reload takes the mark away"
fresh "$FULL"; rm -r "$PROD/storage/framework/views"; launch
ok '[ "$RC" = 0 ] && says "không giữ được giao diện đã dịch sẵn"' "a missing folder of compiled views is said and stops nothing"
echo "== the mark of mixed views goes with the views it names, and is set only while other code serves"
V=storage/framework/views
fresh "$FULL"; touch "$FAKE/fail-reload-once"; launch; M=$RUNS/${OLD:0:7}-${FULL:0:8}/views-cleared; H=$(calls "VIEWS held")
touch "$FAKE/fail-build-once"; launch rollback
ok '[ "$RC" = 1 ] && head_is "$OLD" && [ ! -e "$PROD/$V/page.php" ] && [ ! -e "$M" ]' "a rollback that stops in its build has dropped the mixed views and their mark"
echo old > "$PROD/$V/page.php"; launch 5
ok '[ "$RC" = 0 ] && head_is "$FULL" && [ "$(calls "VIEWS held")" = $((H + 1)) ]' "going forward again holds the views the old workers compiled since"
fresh "$FULL"; M=$RUNS/${OLD:0:7}-${FULL:0:8}/views-cleared; touch "$FAKE/fail-build-once"; launch
touch "$FAKE/fail-reload-once"; launch rollback
ok '[ "$RC" = 1 ] && head_is "$OLD" && [ ! -e "$M" ]' "a rollback before any reload leaves no mark when its own reload fails: the old workers draw their own views"
H=$(calls "VIEWS held"); launch 5
ok '[ "$RC" = 0 ] && [ "$(calls "VIEWS held")" = $((H + 1)) ]' "going forward again after that holds them"
touch "$FAKE/fail-reload-once"; launch rollback
ok '[ "$RC" = 1 ] && head_is "$OLD" && [ -e "$M" ]' "with the new code in service a rollback whose reload fails leaves the mark"
touch "$FAKE/fail-build-once"; launch 5
ok '[ "$RC" = 1 ] && head_is "$FULL" && [ ! -e "$PROD/$V/page.php" ] && [ ! -e "$M" ]' "going forward from there drops the mixed views and the mark"
echo new > "$PROD/$V/page.php"; H=$(calls "VIEWS held"); launch rollback
ok '[ "$RC" = 0 ] && head_is "$OLD" && [ "$(calls "VIEWS held")" = $((H + 1)) ]' "a rollback after that holds the views of the code in service"
echo "== a mark left behind (a reload by hand, a run killed right after its reload) costs one compile, no more"
fresh "$FULL"; M=$RUNS/${OLD:0:7}-${FULL:0:8}/views-cleared; launch; : > "$M"; H=$(calls "VIEWS held"); launch rollback
ok '[ "$RC" = 0 ] && head_is "$OLD" && [ ! -e "$PROD/$V/page.php" ] && [ ! -e "$M" ] && [ "$(calls "VIEWS held")" = "$H" ]' "the rollback finishes, with the views dropped instead of held and the mark gone"
echo old > "$PROD/$V/page.php"; launch 5
ok '[ "$RC" = 0 ] && head_is "$FULL" && [ "$(calls "VIEWS held")" = $((H + 1)) ]' "the next move of the files holds the views again"
: > "$M"; launch 7
ok '[ "$RC" = 0 ] && [ ! -e "$M" ]' "a resume at 7 takes it away too"
git -C "$PROD" reset -q --hard "$OLD"; : > "$M"; rm -r "$PROD/$V"; launch 5
ok '[ "$RC" = 0 ] && head_is "$FULL" && says "không giữ được giao diện đã dịch sẵn" && [ ! -e "$M" ]' "step 5 with the mark and no folder of compiled views says so and goes on"
echo "== pre-reload one-off: a stop at the reload, then resume at 7"
fresh "$FULL"; touch "$FAKE/fail-reload-once"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 7)" && [ "$(calls "artisan fake:pre")" = 1 ]' "a reload that fails, the container's restart too, after the pre-reload one-off applied"
ok '[ "$(calls "docker stop fake_deploy_scheduler")" = 2 ] && [ "$(calls "docker start fake_deploy_scheduler")" = 1 ] && [ "$(line_of "docker stop fake_deploy_scheduler" 2)" -lt "$(line_of "docker start fake_deploy_scheduler")" ]' "a stop between the scheduler's stop and its restart starts it again"
launch 7
ok '[ "$RC" = 0 ] && says "Bỏ qua early: đã chạy" && [ "$(calls "artisan fake:pre")" = 1 ] && [ "$(calls "artisan fake:oneoff")" = 1 ]' "resume at 7 skips the marked pre-reload one-off and finishes"

echo "== the scheduler after an exit that skips die"
fresh "$FULL"; touch "$FAKE/exit-in-pre"; launch
ok '[ "$RC" = 3 ] && [ "$(calls "docker stop fake_deploy_scheduler")" = 2 ] && [ "$(calls "docker start fake_deploy_scheduler")" = 1 ] && [ "$(line_of "docker stop fake_deploy_scheduler" 2)" -lt "$(line_of "docker start fake_deploy_scheduler")" ] && ! says "chưa bật lại được"' "an exit inside a pre-reload one-off starts the scheduler again, once (rc $RC)"
fresh "$FULL"; touch "$FAKE/exit-in-pre" "$FAKE/fail-start"; launch
ok '[ "$RC" = 3 ] && says "Lịch chạy nền (fake_deploy_scheduler) đang dừng và chưa bật lại được"' "a failed start on that exit is said in the log"
fresh "$FULL"; touch "$FAKE/fail-reload-once" "$FAKE/fail-start"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 7)" && says "chưa bật lại được" && [ "$(calls "docker start fake_deploy_scheduler")" = 3 ]' "a failed start after a stop through die is said, and its three tries are not made twice"

echo "== release guard before every step, a resume included"
fresh "$FULL"; touch "$FAKE/past-deadline"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 0)" && says "hạn của bản thử đã qua" && [ ! -s "$FAKE/calls.log" ]' "a first run past the release deadline stops before step 0 does anything"
fresh "$FULL"; touch "$FAKE/bad-dump"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 2)"' "a run stops in step 2"
rm -f "$FAKE/bad-dump"; touch "$FAKE/past-deadline"; launch 2
ok '[ "$RC" = 1 ] && says "DỪNG (bước 2)" && says "hạn của bản thử đã qua" && [ "$(calls "pg_dump")" = 1 ] && head_is "$OLD" && ! says "NGAY"' "a resume from step 2 after the deadline stops before the step runs (no rollback advice: the old code is still on disk)"
rm -f "$FAKE/past-deadline"; launch 2
ok '[ "$RC" = 0 ] && head_is "$FULL"' "the same resume before the deadline finishes"
fresh "$FULL"; touch "$FAKE/fail-reload-once"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 7)" && head_is "$FULL"' "a run stops in step 7 with the new code on disk"
touch "$FAKE/past-deadline"; launch 7
ok '[ "$RC" = 1 ] && says "DỪNG (bước 7)" && says "hạn của bản thử đã qua" && says "chạy \"rollback\" NGAY" && [ "$(calls "artisan fake:pre")" = 1 ]' "a resume after step 5 past the deadline stops before the step and says to roll back now"
rm -f "$FAKE/past-deadline"
fresh "$FULL"; touch "$FAKE/fail-reload-once"; launch
echo 500 > "$FAKE/code_bai-2"; launch 7
ok '[ "$RC" = 1 ] && says "DỪNG (bước 8)" && ! says "Code trên đĩa đã đổi" && ! says "NGAY"' "a step-8 stop after a passing guard does not say the code is half-updated"
rm -f "$FAKE/code_bai-2"

echo "== step 8 reads the app's own log file"
fresh "$FULL"; echo '[2026-01-02 00:00:00] production.ERROR: SQLSTATE[0A000]: cached plan must not change result type' > "$FAKE/log-on-reload"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 8)" && says "cached plan"' "a cached-plan error the reload left in laravel.log stops step 8"
fresh "$FULL"; echo '[2026-01-02 00:00:00] production.CRITICAL: The superuser database password is loaded in a production app process' > "$FAKE/log-on-reload"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 8)" && says "mật khẩu superuser"' "a superuser-password warning in laravel.log stops step 8"
fresh "$FULL"; printf '[2026-01-02 00:00:00] production.ERROR: no mail for someone@example.test\n[2026-01-02 00:00:00] production.WARNING: w\n' > "$FAKE/log-on-reload"; launch
ok '[ "$RC" = 0 ] && says "nhật ký app từ lúc nạp lại: 1" && says "[2026-01-02 00:00:00] production.ERROR" && ! says "no mail for"' "another error is counted and shown by time and level only, and does not stop the run"
fresh "$FULL"; launch
ok '[ "$RC" = 0 ] && says "nhật ký app từ lúc nạp lại: 0" && says "từ bước 0 tới lúc nạp lại: 0"' "lines from before the run are not counted"
fresh "$FULL"; echo '[2026-01-02 00:00:00] production.ERROR: no database for someone@example.test' > "$FAKE/log-on-migrate"; touch "$FAKE/fail-reload-once"; launch; launch 0
ok '[ "$RC" = 0 ] && says "nhật ký app từ lúc nạp lại: 0" && says "từ bước 0 tới lúc nạp lại: 2" && ! says "no database for"' "errors logged during the migrations are counted apart, also after a resume from step 0"
ok '! says "chỉ đếm phần còn lại"' "a whole log carries no word about a part"
fresh "$FULL"; touch "$FAKE/fail-reload-once"; launch; : > "$PROD/storage/logs/laravel.log"; launch 7
ok '[ "$RC" = 0 ] && says "từ bước 0 tới lúc nạp lại: 0" && says "chỉ đếm phần còn lại"' "a log emptied before the reload: the count says that it is a part"
fresh "$FULL"; touch "$FAKE/log-emptied-on-reload"; launch
ok '[ "$RC" = 0 ] && says "đã bị làm rỗng sau lúc nạp lại" && ! says "từ bước 0 tới lúc nạp lại:"' "a log emptied at the reload gives no count of what came before"
fresh "$FULL"; echo "stderr=? debug" > "$FAKE/log-channel"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 0)" && head_is "$OLD"' "an app that logs elsewhere stops the run before anything changes"
fresh "$FULL"; echo "single=/app/storage/logs/laravel.log critical" > "$FAKE/log-channel"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 0)" && head_is "$OLD"' "a log level that drops errors stops the run before anything changes"
fresh "$FULL"; rm "$PROD/storage/logs/laravel.log"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 0)" && head_is "$OLD"' "a missing log file stops the run before anything changes"
fresh "$FULL"; touch "$FAKE/fail-reload-once"; launch; : > "$PROD/storage/logs/laravel.log"
echo '[2026-01-02 00:00:00] production.ERROR: cached plan must not change result type' > "$FAKE/log-on-reload"; launch 7
ok '[ "$RC" = 1 ] && says "DỪNG (bước 8)" && says "cached plan"' "a log emptied between two attempts is still read"
fresh "$FULL"; touch "$FAKE/log-emptied-on-reload"; echo '[2026-01-02 00:00:00] production.ERROR: cached plan must not change result type' > "$FAKE/log-on-reload"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 8)" && says "cached plan" && [ "$(stat -c %s "$PROD/storage/logs/laravel.log")" -lt "$(cat "$RUNS"/*/log-from)" ]' "a log emptied after its size was noted is read from its start"

fresh "$FULL"; echo "daily=/app/storage/logs/laravel.log debug" > "$FAKE/log-channel-after-reload"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 8)" && says "không ghi cảnh báo và lỗi"' "a config that starts logging elsewhere stops step 8"
fresh "$FULL"; echo no-cache > "$FAKE/log-channel-after-reload"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 8)" && says "chưa có cấu hình lưu sẵn"' "no config cache after the reload stops step 8"
fresh "$FULL"; echo no-cache > "$FAKE/log-channel"; echo "single=/app/storage/logs/laravel.log debug" > "$FAKE/log-channel-after-reload"; launch
ok '[ "$RC" = 0 ] && says "bước 8 kiểm nơi ghi nhật ký"' "no config cache before the run is noted, not a stop"
fresh "$FULL"; touch "$FAKE/log-gone-on-reload"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 8)" && says "không đọc được"' "a log that vanished by step 8 stops the run instead of reading as no errors"
fresh "$FULL"; echo 'PHP Fatal error: cached plan must not change result type' > "$FAKE/logs-fake_deploy_horizon"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 8)" && says "cached plan"' "what a container printed itself is still read"
fresh "$FULL"; echo 'PHP Fatal error: cached plan must not change result type' > "$FAKE/logs-err-fake_deploy_horizon"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 8)" && says "cached plan"' "what a container printed to stderr is read too"
fresh "$FULL"; printf '[Nguyen Van A 0901234567 a@b.test] x.ERROR: hi\n[Nguyen Van A a@b.test] production.ERROR: hi\n[2026-01-02 00:00:00] someone.ERROR: secret\n[2026-01-02 00:00:00] production.ERROR: \xff secret a@b.test\n' > "$FAKE/log-on-reload"; launch
ok '[ "$RC" = 0 ] && ! says "a@b.test" && ! says "Nguyen Van A" && ! says "someone.ERROR" && says "nhật ký app từ lúc nạp lại: 1"' "a forged or odd line prints no message text"
fresh "$FULL"; touch "$FAKE/fail-reload-once"; launch; echo "daily=/app/storage/logs/laravel.log debug" > "$FAKE/log-channel"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 8)" && ! says "DỪNG (bước 0)"' "a resume with the new code already in place is not stopped at step 0 by the log setting"
fresh "$FULL"; touch "$FAKE/logs-fail"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 8)" && says "không đọc được docker logs"' "docker logs that cannot be read stops step 8 instead of reading as no errors"
fresh "$FULL"; launch; rm "$PROD/storage/logs/laravel.log"; launch rollback
ok '[ "$RC" = 0 ] && head_is "$OLD"' "a rollback goes on without the log file"

echo "== the reload: the server starts its workers anew; when it does not, the container starts again"
fresh "$FULL"; launch
ok '[ "$RC" = 0 ] && [ "$(calls "$RELOAD")" = 1 ] && [ "$(calls "curl .*-m 45 .*workers/restart")" = 1 ] && [ "$(calls "$AGAIN")" = 0 ] && says "OK   nạp lại worker" && ! says "lệnh nạp lại worker trả"' "a 200 is enough: one call with a time limit, and the container stays up"
for a in 503 405 timeout no-exec; do
    fresh "$FULL"; echo "$a" > "$FAKE/workers-answer"; launch
    case "$a" in timeout) GOT=000 ;; no-exec) GOT="không có câu trả lời" ;; *) GOT=$a ;; esac
    L=$(line_of "$RELOAD"); K=$(line_of "$AGAIN"); V2=$(line_of "artisan view:clear" 2)
    ok '[ "$RC" = 0 ] && says "===== XONG" && says "lệnh nạp lại worker trả '"'"'$GOT'"'"' (cần 200): khởi động lại container fake_deploy_app" && ! says "OK   nạp lại worker" && [ "$(calls "$AGAIN")" = 1 ] && [ "$L" -lt "$K" ] && [ "$K" -lt "$V2" ] && says "OK   container và trang chủ sẵn sàng" && both_up' "answer $a: said, the container starts again before anything else goes on ($L < $K < $V2), and the run finishes"
done
fresh "$FULL"; touch "$FAKE/fail-reload-once"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 7)" && says "chạy ngay docker restart -t 10 fake_deploy_app, rồi nhắn AI" && says "thêm \"7\" ở cuối" && both_up' "the container's restart fails too: step 7 stops with the command to type, Horizon and the scheduler up"
launch 7
ok '[ "$RC" = 0 ] && says "===== XONG" && [ "$(calls "$RELOAD")" = 2 ] && [ "$(calls "$AGAIN")" = 1 ]' "a resume at 7 reloads and finishes"
echo 503 > "$FAKE/workers-answer"; launch rollback
ok '[ "$RC" = 0 ] && head_is "$OLD" && says "khởi động lại container fake_deploy_app" && [ "$(calls "$AGAIN")" = 2 ] && both_up' "a rollback has the same way out"
launch 5; touch "$FAKE/fail-reload-once"; launch rollback
ok '[ "$RC" = 1 ] && says "DỪNG (bước rollback)" && says "chạy ngay docker restart -t 10 fake_deploy_app, rồi nhắn AI" && says "thêm \"rollback\" ở cuối" && both_up' "a rollback that cannot reload stops with the same command, Horizon and the scheduler up"
fresh "$PERM"; release 'DECLARED=(permission)'; echo 503 > "$FAKE/workers-answer"; launch
ok '[ "$RC" = 0 ] && [ "$(calls "$AGAIN")" = 2 ] && [ "$(line_of "artisan rbac:sync")" -lt "$(line_of "$AGAIN" 2)" ] && [ "$(line_of "$AGAIN" 2)" -lt "$(line_of "docker stop -t 100 fake_deploy_horizon" 2)" ]' "the reload after rbac:sync has it too"
launch rollback
ok '[ "$RC" = 0 ] && head_is "$OLD" && [ "$(calls "$AGAIN")" = 4 ]' "and so has the one after the sync back of a rollback"
fresh "$PERM"; release 'DECLARED=(permission)'; touch "$FAKE/fail-reload-after-sync"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 7)" && says "chạy ngay docker restart -t 10 fake_deploy_app, rồi nhắn AI" && both_up' "a second reload that fails both ways stops with the command to type"
for n in 1 2; do
    fresh "$PERM"; release 'DECLARED=(permission)'; echo "HOME_WAIT=1" >> "$S/profile"; echo "$n" > "$FAKE/dead-code-at-reload"; launch
    ok '[ "$RC" = 1 ] && says "OK   nạp lại worker" && says "DỪNG (bước 7)" && says "trang chủ chưa trả 200 sau 1 giây" && [ "$(calls "$RELOAD")" = "$n" ] && both_up' "reload $n answers 200 but the code serves no page: step 7 stops"
done
fresh "$PERM"; release 'DECLARED=(permission)'; echo "HOME_WAIT=4" >> "$S/profile"; echo 1 > "$FAKE/dead-code-at-reload"; echo 3 > "$FAKE/dead-page-takes"; launch
ok '[ "$RC" = 1 ] && says "trang chủ chưa trả 200 sau 4 giây" && [ "$(sed "1,/workers.restart/d" "$FAKE/calls.log" | grep -c "http://localhost:80/$")" = 1 ]' "the wait for the home page is by the clock: a try of 3 s and its pause use up 4 s"
fresh "$PERM"; release 'DECLARED=(permission)'; echo "HOME_WAIT=1" >> "$S/profile"; launch; echo 2 > "$FAKE/dead-code-at-reload"; launch rollback
ok '[ "$RC" = 1 ] && says "DỪNG (bước rollback)" && says "trang chủ chưa trả 200 sau 1 giây" && [ "$(calls "$RELOAD")" = 4 ] && both_up' "the second reload of a rollback is waited for too"
fresh "$FULL"; echo "INT $AGAIN" > "$FAKE/signal-at"; echo 503 > "$FAKE/workers-answer"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 7): bị ngắt bằng Ctrl-C" && says "không thấy nó chạy thì chạy ngay docker start fake_deploy_app" && [ "$(grep -n "docker start fake_deploy_app" "$OUT" | cut -d: -f1)" -lt "$(grep -n "Bật lại fake_deploy_" "$OUT" | sed -n "1s/:.*//p")" ] && both_up' "Ctrl-C while the container starts again: said with the command to type, Horizon and the scheduler up"

echo "== a container still going down is started again only once it is down"
fresh "$FULL"; launch; echo "INT docker stop -t 100 fake_deploy_horizon" > "$FAKE/signal-at"; echo 2 > "$FAKE/slow-stop-fake_deploy_horizon"; echo 1 > "$FAKE/slow-stop-fake_deploy_scheduler"; launch 7
ok '[ "$RC" = 1 ] && says "bị ngắt bằng Ctrl-C" && both_up && ! says "chưa dừng hẳn"' "Ctrl-C during the stop of Horizon: both are started after Docker says that they are down"
launch 7
ok '[ "$RC" = 0 ]' "a resume at 7 finishes after it"
fresh "$FULL"; launch; echo "HORIZON_GRACE=-8" >> "$S/profile"; echo 9 > "$FAKE/slow-stop-fake_deploy_scheduler"; touch "$FAKE/fail-reload-once"; launch 7
ok '[ "$RC" = 1 ] && says "fake_deploy_scheduler chưa dừng hẳn sau 2 giây chờ" && says "thì chạy docker start fake_deploy_scheduler" && [ "$(calls "docker start fake_deploy_scheduler")" = 1 ]' "the wait has an end, and says the command to type"

fresh "$FULL"; launch; echo "INT docker restart fake_deploy_scheduler" > "$FAKE/signal-at"; echo 1 > "$FAKE/back-by-itself-fake_deploy_scheduler"; T=$SECONDS; launch 7; T=$((SECONDS - T))
ok '[ "$RC" = 1 ] && says "bị ngắt bằng Ctrl-C" && ! says "chưa dừng hẳn" && [ "$T" -lt 40 ] && both_up' "a restart that Docker finishes by itself after Ctrl-C: seen as up again, not waited for ($T s)"
for n in 2 3; do
    fresh "$FULL"; launch; echo "$n" > "$FAKE/fail-start-times-fake_deploy_scheduler"; touch "$FAKE/fail-reload-once"; launch 7
    case "$n" in 2) ok '[ "$RC" = 1 ] && [ "$(calls "docker start fake_deploy_scheduler")" = 3 ] && both_up && ! says "chưa bật lại được"' "a start that is cut off twice is tried a third time" ;;
        3) ok '[ "$RC" = 1 ] && [ "$(calls "docker start fake_deploy_scheduler")" = 3 ] && says "(fake_deploy_scheduler) đang dừng và chưa bật lại được"' "after three tries it is said that the container is down" ;; esac
done
fresh "$FULL"; launch; touch "$FAKE/fail-inspect-fake_deploy_scheduler" "$FAKE/fail-reload-once"; T=$SECONDS; launch 7; T=$((SECONDS - T))
ok '[ "$RC" = 1 ] && says "Docker không trả lời về fake_deploy_scheduler" && says "thì chạy docker start fake_deploy_scheduler" && ! says "chưa dừng hẳn" && [ "$T" -lt 40 ] && both_up' "no answer from Docker: said as that after a few tries, not after the whole wait ($T s), and the start is tried all the same"

echo "== a signal ends the run and frees the deploy lock, also while a step writes a file"
for x in "INT 0 docker exec fake_deploy_app php artisan --version" "TERM 0 docker exec fake_deploy_app php artisan --version" "HUP 0 docker exec fake_deploy_app php artisan --version" \
    "TERM 7 docker exec fake_deploy_app php artisan optimize --except=views" "TERM 7 docker restart fake_deploy_scheduler" "TERM 7 docker stop -t 100 fake_deploy_horizon"; do
    read -r sig n at <<< "$x"
    fresh "$FULL"; [ "$n" = 0 ] || launch; echo "$sig $at" > "$FAKE/signal-at"; launch "$n"
    ok '[ "$RC" = 1 ] && says "DỪNG (bước $n)" && says "($sig)" && both_up && flock -n "$RUNS/.lock" true' "$sig in step $n at: $at"
done
fresh "$FULL"; touch "$FAKE/no-sql"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 3)" && flock -n "$RUNS/.lock" true' "so does a query that fails while its answer goes to a file"

echo "== Horizon and PgBouncer at the reload"
fresh "$FULL"; echo 2 > "$FAKE/fail-pgbouncer-at-reload"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 7)" && says "KHÔNG khởi động lại được PgBouncer: chạy ngay docker restart fake_deploy_pgbouncer" && [ "$(calls "restart -t 2 fake_deploy_pgbouncer")" = 3 ] && [ "$(line_of "restart -t 2 fake_deploy_pgbouncer" 3)" -lt "$(line_of "docker start fake_deploy_horizon" 2)" ] && both_up' "a restart of PgBouncer that fails twice is said with the command to type, and Horizon and the scheduler start all the same"
launch 7
ok '[ "$RC" = 0 ] && [ "$(calls "restart -t 2 fake_deploy_pgbouncer")" = 4 ]' "a resume at 7 restarts PgBouncer once more and finishes"
for n in 1 2; do
    fresh "$FULL"; echo "$n" > "$FAKE/fail-pgbouncer"; launch
    case "$n" in 1) GOT="Code cũ vẫn phục vụ website (trang chủ trả 200)" ;; 2) GOT="KHÔNG khởi động lại được PgBouncer: chạy ngay docker restart fake_deploy_pgbouncer" ;; esac
    ok '[ "$RC" = 1 ] && says "DỪNG (bước 4)" && head_is "$OLD" && says "$GOT" && [ "$(calls "restart -t 2 fake_deploy_pgbouncer")" = 2 ] && [ "$(line_of "restart -t 2 fake_deploy_pgbouncer" 2)" -lt "$(line_of "docker start fake_deploy_horizon")" ] && both_up' "step 4, a restart of PgBouncer that fails $n time(s): tried once more by the stop, not twice, then Horizon starts"
    launch 4
    ok '[ "$RC" = 0 ] && head_is "$FULL" && [ "$(calls "MIGRATED 2100_01_01_000000_add_col")" = 1 ]' "a resume at 4 finishes"
done
fresh "$FULL"; touch "$FAKE/fail-pgbouncer-at-reload"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 7)" && [ "$(calls "docker start fake_deploy_horizon")" = 2 ] && [ "$(calls "docker start fake_deploy_scheduler")" = 1 ] && [ "$(calls "restart -t 2 fake_deploy_pgbouncer")" = 3 ] && [ "$(line_of "restart -t 2 fake_deploy_pgbouncer" 3)" -lt "$(line_of "docker start fake_deploy_horizon" 2)" ] && ! says "chưa bật lại được"' "a restart of PgBouncer that fails while Horizon is down is done over, then Horizon and the scheduler start again"
touch "$FAKE/fail-start-horizon"; launch 7
ok '[ "$RC" = 1 ] && says "Việc nền (fake_deploy_horizon) đang dừng và chưa bật lại được"' "a Horizon that does not start again is said"
rm -f "$FAKE/fail-start-horizon"; launch 7
ok '[ "$RC" = 0 ]' "a resume at 7 finishes"
fresh "$SCHED"; release 'DECLARED=(schedule)' 'SCHEDULE_ADDED=(x:new)'; launch
ok '[ "$RC" = 0 ] && [ "$(calls "restart -t 2 fake_deploy_pgbouncer")" = 0 ] && [ "$(calls "docker stop -t 100 fake_deploy_horizon")" = 1 ] && [ "$(calls "docker start fake_deploy_horizon")" = 1 ] && [ "$(line_of "docker restart fake_deploy_scheduler")" -lt "$(line_of "docker stop -t 100 fake_deploy_horizon")" ]' "without a flagged migration Horizon ends its jobs too, PgBouncer stays up and the scheduler does not wait"

echo "== the lists compared are sorted one way, whatever the language of the machine"
if locale -a 2>/dev/null | grep -ixE 'en_US\.utf-?8' >/dev/null; then
    fresh "$ENVK2"; release 'ENV_DEFAULT_OK=(A_NEW)'; ( export LC_ALL=en_US.UTF-8; shplan )
    ok 'grep -qE "code đọc: AZ_NEW A_NEW" "$PLAN" && grep -q "chưa có: AZ_NEW (" "$PLAN" && ! grep -q "comm:" "$PLAN"' "the plan under en_US names the one new setting that is not accepted"
    fresh "$SCHED2"; release 'DECLARED=(schedule)' 'SCHEDULE_ADDED=(xa x:b)'; ( export LC_ALL=en_US.UTF-8; launch; exit "$RC" ); RC=$?
    ok '[ "$RC" = 0 ]' "a run under en_US compares the scheduled jobs in one order"
else echo "  (no en_US here: not checked)"
fi

echo "== lock timeout: retried, PgBouncer restarted after every attempt"
fresh "$FULL"; echo 1 > "$FAKE/lockfail-2100_01_01_000000_add_col"; launch
ok '[ "$RC" = 0 ] && says "Chưa lấy được khóa bảng hoặc bị kẹt khóa (lần 1)"' "one lock timeout, then success"
ok '[ "$(calls "restart -t 2 fake_deploy_pgbouncer")" = 3 ]' "three restarts (failed attempt, good attempt, reload)"

echo "== failed column migration: PgBouncer restarted, code untouched"
fresh "$FULL"; touch "$FAKE/fail-2100_01_01_000000_add_col"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 4)" && head_is "$OLD"' "stop in step 4, prod still on OLD"
ok '[ "$(calls "restart -t 2 fake_deploy_pgbouncer")" -ge 1 ] && [ "$(calls "docker start fake_deploy_horizon")" = 1 ] && [ "$(line_of "restart -t 2 fake_deploy_pgbouncer")" -lt "$(line_of "docker start fake_deploy_horizon")" ]' "PgBouncer restarted after the failed attempt, then Horizon started"
rm -f "$FAKE/fail-2100_01_01_000000_add_col"; launch 4
ok '[ "$RC" = 0 ] && head_is "$FULL"' "resume at step 4 finishes"
ok '[ "$(calls "MIGRATED 2100_01_01_000000_add_col")" = 1 ]' "each migration ran once"

echo "== a column migration already recorded when step 4 is resumed (the run was killed before its mark)"
fresh "$FULL"; touch "$FAKE/fail-2100_01_01_000100_add_idx"; launch
rm -f "$FAKE/fail-2100_01_01_000100_add_idx" "$RUNS/${OLD:0:7}-${FULL:0:8}/mig-2100_01_01_000000_add_col"; touch "$FAKE/fail-stop-horizon"; launch 4
ok '[ "$RC" = 1 ] && says "đã được ghi" && [ "$(calls "restart -t 2 fake_deploy_pgbouncer")" = 2 ] && [ "$(line_of "restart -t 2 fake_deploy_pgbouncer" 2)" -lt "$(line_of "docker start fake_deploy_horizon" 2)" ]' "a stop while Horizon ends its jobs restarts PgBouncer, then starts Horizon"
rm -f "$FAKE/fail-stop-horizon"; launch 4
ok '[ "$RC" = 0 ] && [ "$(calls "restart -t 2 fake_deploy_pgbouncer")" = 4 ] && [ "$(calls "MIGRATED 2100_01_01_000000_add_col")" = 1 ]' "the next resume restarts PgBouncer for it once more and finishes"

echo "== stop in step 6, resume at 6"
fresh "$FULL"; served; touch "$FAKE/fail-build-once"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 6)" && says "Code trên đĩa đã đổi"' "build failure stops with the half-updated warning"
ok 'says "pnpm run build lỗi: đã trả lại" && [ -s "$PROD/public/build/assets/served-before.css" ] && cmp -s "$PROD/public/build/manifest.json" <(echo '"'"'{"resources/css/storefront.css":{"file":"assets/served-before.css"},"x":{"file":"../escape.css"}}'"'"')' "a failed build (folder already emptied) puts back the serving files and manifest"
launch 6
ok '[ "$RC" = 0 ] && head_is "$FULL" && [ "$(calls "MIGRATED")" = 2 ]' "resume at 6 finishes without re-running migrations"

echo "== invalid new index stops before the code moves"
fresh "$FULL"; echo 'idx|sites|sites_extra_idx|INVALID' > "$FAKE/catalog-add-2100_01_01_000100_add_idx"; launch
ok '[ "$RC" = 1 ] && says "chỉ mục mới chưa hợp lệ" && head_is "$OLD"' "INVALID index → stop in step 4, code untouched"

echo "== step 4 on the old code: every page of step 0, the exact removal list, no column change without a restart"
fresh "$FULL"; mkdir -p "$FAKE/after-2100_01_01_000000_add_col"; echo 500 > "$FAKE/after-2100_01_01_000000_add_col/code_bai-2"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 4)" && says "trang /bai-2 (code cũ trên cấu trúc bảng mới; trước: 200): được '"'"'500'"'"'" && head_is "$OLD"' "a post that breaks on the old code after the migrations stops in step 4, code untouched"
fresh "$FULL"; echo 'idx|sites|sites_pkey|valid' > "$FAKE/catalog-del-2100_01_01_000000_add_col"; launch
ok '[ "$RC" = 1 ] && says "bớt/đổi mà không khai báo: idx|sites|sites_pkey|valid" && says "SCHEMA_REMOVED_OK" && head_is "$OLD"' "a dropped index stops although MIG_OK names another file"
fresh "$FULL"; echo 'idx|sites|sites_pkey|valid' > "$FAKE/catalog-del-2100_01_01_000000_add_col"; release 'SCHEMA_REMOVED_OK=("idx|sites|sites_pkey|valid")'; launch
ok '[ "$RC" = 0 ] && says "bớt/đổi đúng SCHEMA_REMOVED_OK (1 dòng)"' "the same drop listed exactly passes"
fresh "$FULL"; echo 'idx|sites|sites_pkey|valid' > "$FAKE/catalog-del-2100_01_01_000000_add_col"; release 'SCHEMA_REMOVED_OK=("idx|sites|sites_pkey|valid" "col|sites|id|bigint|notnull")'; launch
ok '[ "$RC" = 1 ] && says "khai báo mà không bớt/đổi: col|sites|id|bigint|notnull"' "a listed line that did not go stops (exact compare)"
fresh "$FULL"; echo 'col|sites|created_at|timestamp(0) with time zone|null' >> "$FAKE/catalog.txt"; echo 'col|sites|created_at|timestamp(0) with time zone|null' > "$FAKE/catalog-del-2100_01_01_000000_add_col"
release 'SCHEMA_REMOVED_OK=("col|sites|created_at|timestamp(0) with time zone|null")'; launch
ok '[ "$RC" = 0 ] && says "- col|sites|created_at|timestamp(0) with time zone|null" && says "bớt/đổi đúng SCHEMA_REMOVED_OK (1 dòng)"' "a dropped timestamptz column listed exactly (type with spaces) passes step 4"
fresh "$FULL"; echo 'col|sites|extra2|text|null' >> "$FAKE/catalog-add-2100_01_01_000100_add_idx"; launch
ok '[ "$RC" = 1 ] && says "đổi cột của bảng nhưng không khởi động lại PgBouncer" && says "PGB_SKIP: index only" && says "+ col|sites|extra2|text|null" && head_is "$OLD"' "PGB_SKIP on a file that changed a column is refused"
ok '[ "$(calls "restart -t 2 fake_deploy_pgbouncer")" = 2 ]' "the refusal restarts PgBouncer (after add_col, at the stop)"
fresh "$FULL"; touch "$FAKE/build-empty"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 6)" && says "chưa có chuỗi mới '"'"'bsNewThing'"'"'"' "a build without the new strings stops in step 6"

echo "== the worked release file's own checks (sourced with stub helpers)"
REAL=$HERE/../releases/534b709-6e4febb6.sh
TOP=$(git -C "$HERE" rev-parse --show-toplevel)
rel_unit() { # rel_unit <snippet>: the real release file with stub die/expect/note, then the snippet; output in $OUT
    OUT=$ROOT/rel-$RANDOM.txt
    ( set -Eeuo pipefail
      die() { echo "DIE: $*"; exit 1; }
      expect() { if [ "$2" = "$3" ]; then echo "OK   $1 = $2"; else die "$1: được '$2', cần '$3'"; fi; }
      note() { :; }
      # shellcheck disable=SC1090
      . "$REAL"
      eval "$1" ) > "$OUT" 2>&1
    RC=$?
}
rel_unit 'date() { echo 2026-12-09; }; trash_deadline'
ok '[ "$RC" = 1 ] && says "DIE: hôm nay 2026-12-09"' "deploy on the trash deadline (2026-12-09) stops"
rel_unit 'date() { echo 2026-12-08; }; trash_deadline'
ok '[ "$RC" = 0 ]' "the day before the deadline passes"
rel_unit 'date() { echo 2026-12-10; }; release_guard'
ok '[ "$RC" = 1 ] && says "DIE: hôm nay 2026-12-10"' "the release guard (run before every step) is the trash deadline"
rel_unit '[ "${#ONEOFFS_PRE[@]}" = 0 ] && echo empty'
ok '[ "$RC" = 0 ] && says empty' "the worked release has no pre-reload one-off"
rel_unit "date() { echo 2026-11-20; }; git() { echo \"    public const string SINCE = '2026-11-10';\"; }; release_git x"
ok '[ "$RC" = 1 ] && says "ProductTrash::SINCE"' "a ProductTrash::SINCE other than 2026-11-09 stops"
rel_unit "date() { echo 2026-11-20; }; release_git '$TOP'"
ok '[ "$RC" = 0 ] && says "= 2026-11-09"' "ProductTrash::SINCE at the real TARGET is 2026-11-09"
rel_unit "art() { printf '| logo | filled | /a.png | k1 |\n| favicon | not found | /b.png | |\n'; }; oneoff_fill_brand apply 2"
ok '[ "$RC" = 1 ] && says "bằng số xem trước"' "brand fill: filled ≠ would fill stops"
rel_unit "art() { printf '| logo | filled | /a.png | k1 |\n'; }; oneoff_fill_brand apply 1"
ok '[ "$RC" = 0 ]' "brand fill: filled = would fill passes"
rel_unit 'q() { case "$1" in *contact_page*) echo 01AAA ;; *) echo 01BBB ;; esac; }; oneoff_link_contact verify'
ok '[ "$RC" = 1 ] && says "catalog/contact_page"' "contact page: a recorded ulid other than the /lien-he page stops"
rel_unit 'q() { echo 01AAA; }; oneoff_link_contact verify'
ok '[ "$RC" = 0 ]' "contact page: the /lien-he ulid recorded passes"
rel_unit "q() { printf '%s\n' \"\$1\" > '$ROOT/layout.sql'; echo '0|1'; }; release_rollback"
ok '[ "$RC" = 0 ] && says "LƯU Ý" && grep -q "list_template <> '"''"'" "$ROOT/layout.sql" && grep -q "detail_template <> '"''"'" "$ROOT/layout.sql" && grep -q "template_override <> '"''"'" "$ROOT/layout.sql"' "rollback warning counts list/detail layouts and entry overrides, empty values excluded"

echo "== unknown kind, undeclared class, env key"
fresh "$UNKNOWN"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 1)" && says "weird/thing.txt" && head_is "$OLD" && [ "$(calls "pg_dump")" = 0 ]' "unknown path stops in step 1, before any dump or write"
fresh "$SCHED"; launch
ok '[ "$RC" = 1 ] && says "nhóm cần khai báo: thấy '"'"'schedule'"'"'"' "an undeclared schedule change stops"
fresh "$SCHED"; release 'DECLARED=(schedule)' 'SCHEDULE_ADDED=(x:new)'; launch
ok '[ "$RC" = 0 ] && says "OK   lịch chạy thêm = x:new"' "declared schedule change passes and is checked after the reload"
fresh "$WORKER"; launch
ok '[ "$RC" = 1 ] && says "nhóm cần khai báo: thấy '"'"'worker'"'"'"' "an undeclared media Worker change stops"
fresh "$WORKER"; release 'DECLARED=(worker)'; launch
ok '[ "$RC" = 0 ]' "a declared media Worker change lets the app deploy go on"
fresh "$PERM"; release 'DECLARED=(permission)'; launch
L1=$(line_of "$RELOAD"); S=$(line_of "artisan rbac:sync"); L2=$(line_of "$RELOAD" 2)
ok '[ "$RC" = 0 ] && [ "$(calls "artisan rbac:sync")" = 1 ] && [ "$(calls "$RELOAD")" = 2 ] && [ -n "$L1" ] && [ -n "$S" ] && [ -n "$L2" ] && [ "$L1" -lt "$S" ] && [ "$S" -lt "$L2" ] && [ "$(line_of "docker start fake_deploy_horizon" 2)" -gt "$L2" ]' "a permission change syncs once after the reload, then reloads again so no worker keeps the old list ($L1 < $S < $L2)"
fresh "$PERM"; release 'DECLARED=(permission)'; touch "$FAKE/fail-reload-after-sync"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 7)" && [ "$(calls "artisan rbac:sync")" = 1 ]' "the reload after rbac:sync fails"
launch 7
ok '[ "$RC" = 0 ] && says "Bỏ qua rbac:sync: đã chạy" && [ "$(calls "artisan rbac:sync")" = 1 ] && [ "$(calls "$RELOAD")" = 4 ]' "resume at 7 skips the done rbac:sync and still reloads after it"
launch rollback
ok '[ "$RC" = 0 ] && head_is "$OLD" && [ "$(calls "artisan rbac:sync")" = 2 ] && [ "$(calls "$RELOAD")" = 6 ] && [ "$(line_of "docker start fake_deploy_horizon" "$(calls "docker start fake_deploy_horizon")")" -gt "$(line_of "$RELOAD" 6)" ]' "a rollback after a permission sync syncs back to the old list and reloads again"
launch 5
ok '[ "$RC" = 0 ] && says "XONG" && [ "$(calls "artisan rbac:sync")" = 3 ]' "going forward again after that rollback syncs the new list again"
fresh "$PERM"; release 'DECLARED=(permission)'; touch "$FAKE/fail-sync-once"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 7)" && [ "$(calls "artisan rbac:sync")" = 1 ]' "rbac:sync itself stops half-way"
launch rollback
ok '[ "$RC" = 0 ] && head_is "$OLD" && [ "$(calls "artisan rbac:sync")" = 2 ]' "a rollback after a half-done sync still syncs back to the old list"
( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$PLAN" 2>&1; RC=$?
ok '[ "$RC" = 0 ] && grep -q "nạp lại worker (không được thì khởi động lại container app), view:clear, khởi động lại scheduler, dừng horizon (chờ việc đang chạy xong, tối đa 100 giây) rồi bật lại, view:clear + view:cache, xếp việc xoá trang lưu ở Cloudflare, rbac:sync rồi nạp lại worker và dừng, bật horizon lần nữa" "$PLAN"' "the plan names the sync after the reload and the second reload"
fresh "$ENVK"; shplan
ok '[ "$RC" = 0 ] && grep -q "LƯU Ý bước 1 sẽ dừng nếu .env trên prod chưa có: NEW_KEY " "$PLAN"' "the plan names a new env key the release does not allow to default"
launch
ok '[ "$RC" = 1 ] && says "thiếu khóa mới: NEW_KEY"' "a new env key missing on prod stops"
fresh "$ENVK"; release 'ENV_DEFAULT_OK=(NEW_KEY)'; shplan
ok '[ "$RC" = 0 ] && ! grep -q "bước 1 sẽ dừng" "$PLAN"' "the plan says nothing of a key allowed to default"
launch
ok '[ "$RC" = 0 ]' "the same key allowed to default passes"

echo "== an edited migration passes only with its exact bytes at TARGET pinned in MIG_EDIT_OK"
plan_out() { OUT=$S/plan-$RANDOM.txt; ( export PATH="$STUB:$PATH" FAKE; bash "$SRC/scripts/deploy/deploy.sh" plan "$REL" ) > "$OUT" 2>&1; RC=$?; }
ED_REL=('DECLARED=(migration)' 'MIGRATIONS=(2400_01_01_000000_new)')
PIN="declare -gA MIG_EDIT_OK=([0001_01_01_000000_base]=\"$EDIT_SHA · down() hardened, up() unchanged\")"
ZERO=$(printf '%064d' 0)
fresh "$EDIT"; release "${ED_REL[@]}" "$PIN"; plan_out
ok '[ "$RC" = 0 ] && says "migration sửa 0001_01_01_000000_base (đã chạy trên prod, không chạy lại)" && says "lý do: down() hardened, up() unchanged" && says "| +<?php /** down() hardened */"' "plan: an edit pinned with the right sha passes and prints its reason and its diff"
ok 'says "OK   migration mới (theo thứ tự tên) = 2400_01_01_000000_new" && says "migration 2400_01_01_000000_new: [table]"' "plan: the new migration is checked as before; the accepted edit is not counted as a new one"
release "${ED_REL[@]}" "${PIN/$EDIT_SHA/$ZERO}"; plan_out
ok '[ "$RC" = 1 ] && says "DỪNG  migration-edit" && says "MIG_EDIT_OK ghi sha256 $ZERO, tệp ở ${EDIT:0:8} có sha256 $EDIT_SHA"' "a wrong sha stops and names the expected and the actual sha"
release "${ED_REL[@]}"; plan_out
ok '[ "$RC" = 1 ] && says "0001_01_01_000000_base.php  ← không có trong MIG_EDIT_OK"' "an unlisted edit stops"
release "${ED_REL[@]}" "declare -gA MIG_EDIT_OK=([0001_01_01_000000_base]=\"$EDIT_SHA ·  \")"; plan_out
ok '[ "$RC" = 1 ] && says "thiếu lý do"' "an empty reason stops"
release "${ED_REL[@]}" "declare -gA MIG_EDIT_OK=([0001_01_01_000000_base]=\"$EDIT_SHA\")"; plan_out
ok '[ "$RC" = 1 ] && says "không theo dạng"' "a value without its \"· reason\" part stops"
release 'DECLARED=(migration)' 'MIGRATIONS=()' "$PIN"; plan_out
ok '[ "$RC" = 1 ] && says "migration mới (theo thứ tự tên): được '"'"'2400_01_01_000000_new'"'"'"' "a pinned edit does not stand in for the new migration: it still needs its MIGRATIONS line"
NEW_SHA=$(git -C "$SRC" show "$EDIT:database/migrations/2400_01_01_000000_new.php" | sha256sum | cut -d' ' -f1)
release "${ED_REL[@]}" "declare -gA MIG_EDIT_OK=([0001_01_01_000000_base]=\"$EDIT_SHA · r\" [2400_01_01_000000_new]=\"$NEW_SHA · r\")"; plan_out
ok '[ "$RC" = 1 ] && says "MIG_EDIT_OK nêu migration không bị sửa trong bản này: 2400_01_01_000000_new"' "a new migration pinned in MIG_EDIT_OK stops (edits only)"
fresh "$EDITDEL"; release "declare -gA MIG_EDIT_OK=([0002_01_01_000000_more]=\"$EDIT_SHA · gone\")"; plan_out
ok '[ "$RC" = 1 ] && says "trạng thái D"' "a deleted migration stops even when pinned"
fresh "$EDIT"; release "${ED_REL[@]}" "$PIN"; launch
ok '[ "$RC" = 0 ] && says "===== XONG" && head_is "$EDIT"' "a run with a pinned edit ends XONG (rc $RC)"
[ "$RC" = 0 ] || tail -15 "$OUT"
ok '[ "$(calls "MIGRATED 2400_01_01_000000_new")" = 1 ] && [ "$(calls "MIGRATED 0001_01_01_000000_base")" = 0 ] && [ "$(calls "MIGRATED")" = 1 ] && says "OK   migration chờ trên prod = tệp mới của bản này = 2400_01_01_000000_new"' "the run stages and migrates the new file only: the pinned edit is never run again"
LOGF=$(ls "$RUNS"/*-run-*.log | head -1)
ok 'grep -qF "lý do: down() hardened, up() unchanged" "$LOGF" && grep -qF "| +<?php /** down() hardened */" "$LOGF"' "the run log records the reason and the diff"
fresh "$EDIT"; release "${ED_REL[@]}" "${PIN/$EDIT_SHA/$ZERO}"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 1)" && says "có sha256 $EDIT_SHA" && head_is "$OLD" && [ "$(calls "pg_dump")" = 0 ]' "a wrong sha stops the run in step 1, before any dump or write"

echo "== config/octane.php passes only with its exact bytes at TARGET pinned in SERVER_OK; no other server file does"
OPIN="declare -gA SERVER_OK=([config/octane.php]=\"$OCT_SHA · listeners only\")"
fresh "$OCT"; release "$OPIN"; plan_out
ok '[ "$RC" = 0 ] && says "config/octane.php sửa đúng tệp đã duyệt (SERVER_OK): listeners only" && says "+<?php return [\"listeners\" => [\"one\", \"two\"]];"' "plan: the right sha passes and prints its reason and its diff"
release; plan_out
ok '[ "$RC" = 1 ] && says "config/octane.php  ← không có trong SERVER_OK"' "an unlisted octane.php stops"
release "${OPIN/$OCT_SHA/$ZERO}"; plan_out
ok '[ "$RC" = 1 ] && says "SERVER_OK ghi sha256 $ZERO, tệp ở ${OCT:0:8} có sha256 $OCT_SHA"' "a wrong sha stops and names the expected and the actual sha"
release "declare -gA SERVER_OK=([config/octane.php]=\"$OCT_SHA ·  \")"; plan_out
ok '[ "$RC" = 1 ] && says "SERVER_OK[config/octane.php] thiếu lý do"' "an empty reason stops"
release "declare -gA SERVER_OK=([config/octane.php]=\"$OCT_SHA\")"; plan_out
ok '[ "$RC" = 1 ] && says "SERVER_OK[config/octane.php] không theo dạng"' "a value without its \"· reason\" part stops"
fresh "$OCTC"; release "declare -gA SERVER_OK=([config/octane.php]=\"$OCT_SHA · r\" [docker-compose.prod.yml]=\"$OCTC_SHA · r\")"; plan_out
ok '[ "$RC" = 1 ] && says "docker-compose.prod.yml  ← SERVER_OK không nhận tệp này"' "another server file stops even when pinned"
release "$OPIN"; plan_out
ok '[ "$RC" = 1 ] && says "DỪNG  server" && says "docker-compose.prod.yml"' "a pinned octane.php does not let the server file beside it through"
fresh "$OCTDEL"; release "$OPIN"; plan_out
ok '[ "$RC" = 1 ] && says "config/octane.php"' "a deleted octane.php stops even when pinned"
fresh "$FULL"; release "$OPIN"; plan_out
ok '[ "$RC" = 1 ] && says "SERVER_OK nêu tệp không được sửa trong bản này: config/octane.php"' "a pin for a file the release leaves alone stops"
fresh "$OCT"; release "$OPIN"; launch
ok '[ "$RC" = 0 ] && says "===== XONG" && head_is "$OCT" && [ "$(calls "$RELOAD")" = 1 ]' "a run with it pinned ends XONG with one reload (rc $RC)"
fresh "$OCT"; release "${OPIN/$OCT_SHA/$ZERO}"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 1)" && head_is "$OLD" && [ "$(calls "pg_dump")" = 0 ]' "a wrong sha stops the run in step 1, before any dump or write"

echo "== step 0 guards"
fresh "$FULL"; echo '[{"event":"pull_request","status":"completed","conclusion":"success"}]' > "$FAKE/ci.json"; launch
ok '[ "$RC" = 1 ] && says "CI đầy đủ" && head_is "$OLD"' "no full CI run on TARGET stops"
fresh "$FULL"; touch "$FAKE/bad-dump"; launch
ok '[ "$RC" = 1 ] && says "DỪNG (bước 2)"' "a broken dump stops in step 2"
fresh "$FULL"; flock "$RUNS/.lock" sleep 5 & LP=$!; sleep 0.5; launch; wait "$LP"
ok '[ "$RC" = 1 ] && says "một lần deploy khác đang chạy"' "a second deploy at the same time is refused"
fresh "$FULL"; echo "wave half done" > "$RUNS/.hold"; launch
ok '[ "$RC" = 1 ] && says "đang bị chặn" && says "wave half done" && head_is "$OLD"' "a hold file stops the engine and shows its reason"
rm -f "$RUNS/.hold"; launch
ok '[ "$RC" = 0 ]' "without the hold file the same line runs"

echo "== profile guards (never the prod prefix, path or real docker)"
fresh "$FULL"; sed -i 's/PREFIX=fake_deploy_/PREFIX=bsweb_prod_/' "$S/profile"; launch
ok '[ "$RC" = 1 ] && says "tiền tố container của prod"' "test profile with the prod prefix refused"
fresh "$FULL"; sed -i "s#^PROD=[^ ]*#PROD=/opt/bswebsaas/prod/x#" "$S/profile"; launch
ok '[ "$RC" = 1 ] && says "trỏ vào thư mục prod"' "test profile pointing into the prod folder refused"
fresh "$FULL"; sed -i "s#STUB_BIN=.*#STUB_BIN=$ROOT/elsewhere#" "$S/profile"; launch
ok '[ "$RC" = 1 ] && says "lệnh docker giả" && [ ! -s "$FAKE/calls.log" ]' "test profile without the stub docker refused"

echo
echo "passed $PASS, failed $FAIL   (work dir $ROOT)"
[ "$FAIL" = 0 ]
