<?php

use App\Modules\Import\Models\ImportItem;
use App\Modules\Import\Models\ImportRun;
use App\Modules\Media\Models\Media;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * import_runs and import_items: what an import of an old website's pages, posts, files and redirects
 * did, and the key that stops the same source item being imported twice. Both are website tables:
 * row security forced, one policy on app.current_site_id, the app role's four rights. The dedup key is
 * (site_id, item_kind, locale, source_key), source_key the 32-byte SHA-256 of the source address. A run,
 * a file and another website's run are named only within the row's own website; deleting a user, a
 * run, an entry or a file clears the reference, deleting the website takes both tables' rows. down()
 * drops both tables; up() builds them again on top of that, and twice in a row.
 */

const ITM_MIGRATION = 'migrations/2138_01_01_000000_create_import_tables.php';

/** Gives import_items one more index, outside a transaction; the index goes with the table. */
const ITM_INDEX_MIGRATION = 'migrations/2158_01_01_000000_index_import_items_by_site_and_id.php';

beforeEach(function (): void {
    seedTenancy();
});

/** decode('<sha-256 of $text>', 'hex'): a 32-byte bytea for source_key or source_text_hash. */
function itmHash(string $text, int $bytes = 32): Expression
{
    return DB::raw("decode('".substr(hash('sha256', $text), 0, $bytes * 2)."', 'hex')");
}

/** @return array<string, mixed> */
function itmShape(): array
{
    $db = DB::connection('pgsql_admin');
    $tables = ['import_runs', 'import_items'];
    $shape = [];

    foreach ($tables as $table) {
        $shape[$table] = [
            'exists' => $db->selectOne('select to_regclass(?) is not null as e', ["public.{$table}"])->e,
            'rls' => (array) $db->selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = ? and relkind = 'r'", [$table]),
            'policies' => collect($db->select('select policyname, cmd, qual, with_check from pg_policies where tablename = ? order by policyname', [$table]))->map(fn ($r): array => (array) $r)->all(),
            'grants' => collect($db->select("select privilege_type from information_schema.role_table_grants where table_name = ? and grantee = 'app_user' order by privilege_type", [$table]))->pluck('privilege_type')->all(),
            'constraints' => collect($db->select('select conname, pg_get_constraintdef(oid) as def from pg_constraint where conrelid = to_regclass(?) order by conname', ["public.{$table}"]))->pluck('def', 'conname')->all(),
            'indexes' => collect($db->select('select indexname, indexdef from pg_indexes where tablename = ? order by indexname', [$table]))->pluck('indexdef', 'indexname')->all(),
            'columns' => collect($db->select("select column_name, data_type, is_nullable, character_maximum_length from information_schema.columns where table_schema = 'public' and table_name = ? order by ordinal_position", [$table]))->map(fn ($r): array => (array) $r)->all(),
        ];
    }

    return $shape;
}

/** A user row (a global table, never truncated by seedTenancy: a random email). */
function itmUser(): int
{
    return (int) DB::connection('pgsql_admin')->table('users')->insertGetId([
        'ulid' => (string) Str::ulid(), 'name' => 'Importer', 'email' => 'itm-'.Str::lower(Str::random(10)).'@example.test',
        'password' => 'x', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function itmRun(int $site, array $values = []): int
{
    return (int) DB::connection('pgsql_admin')->table('import_runs')->insertGetId($values + [
        'ulid' => (string) Str::ulid(), 'site_id' => $site, 'source_kind' => 'wp_rest', 'channel' => 'mcp', 'source_host' => 'old.example.test',
    ]);
}

/** @return array<string, mixed> an import_items row; source_key from $url */
function itmItem(int $site, string $url = 'https://old.example.test/gioi-thieu/', array $values = []): array
{
    return $values + [
        'ulid' => (string) Str::ulid(), 'site_id' => $site, 'item_kind' => 'page', 'locale' => 'vi', 'source_key' => itmHash($url), 'source_url' => $url, 'status' => 'created',
    ];
}

function itmEntry(int $site): int
{
    return (int) DB::connection('pgsql_admin')->table('entries')->insertGetId([
        'site_id' => $site, 'ulid' => (string) Str::ulid(), 'type' => 'post', 'status' => 'draft', 'meta' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function itmMedia(int $site, string $slug): Media
{
    return app(Tenancy::class)->enter($site, fn (): Media => Media::query()->create([
        'collection' => 'library', 'slug' => $slug, 'hash' => hash('sha256', "{$site}-{$slug}"),
        'storage_key' => siteCode($site)."/library/{$slug}-".substr(hash('sha256', "{$site}-{$slug}"), 0, 12).'.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1_000,
    ]));
}

it('builds both tables as website tables, with the dedup key, the checks and the delete indexes', function (): void {
    $shape = itmShape();
    $policy = "(site_id = (NULLIF(current_setting('app.current_site_id'::text, true), ''::text))::bigint)";

    foreach (['import_runs', 'import_items'] as $table) {
        expect($shape[$table]['exists'])->toBeTrue()
            ->and($shape[$table]['rls'])->toBe(['relrowsecurity' => true, 'relforcerowsecurity' => true])
            ->and($shape[$table]['policies'])->toBe([['policyname' => "{$table}_site_isolation", 'cmd' => 'ALL', 'qual' => $policy, 'with_check' => $policy]])
            ->and($shape[$table]['grants'])->toBe(['DELETE', 'INSERT', 'SELECT', 'UPDATE']);
    }

    $runs = $shape['import_runs']['constraints'];
    expect($runs)->toMatchArray([
        'import_runs_ulid_unique' => 'UNIQUE (ulid)',
        'import_runs_site_id_id_unique' => 'UNIQUE (site_id, id)',
        'import_runs_site_id_foreign' => 'FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE',
        'import_runs_started_by_id_foreign' => 'FOREIGN KEY (started_by_id) REFERENCES users(id) ON DELETE SET NULL',
    ])->and($shape['import_runs']['indexes']['import_runs_site_id_created_at_id_index'])
        ->toBe('CREATE INDEX import_runs_site_id_created_at_id_index ON public.import_runs USING btree (site_id, created_at DESC, id DESC)');

    $items = $shape['import_items']['constraints'];
    expect($items)->toMatchArray([
        'import_items_ulid_unique' => 'UNIQUE (ulid)',
        'import_items_dedup_unique' => 'UNIQUE (site_id, item_kind, locale, source_key)',
        'import_items_site_id_foreign' => 'FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE',
        'import_items_first_run_id_same_site_foreign' => 'FOREIGN KEY (site_id, first_run_id) REFERENCES import_runs(site_id, id) ON DELETE SET NULL (first_run_id)',
        'import_items_last_run_id_same_site_foreign' => 'FOREIGN KEY (site_id, last_run_id) REFERENCES import_runs(site_id, id) ON DELETE SET NULL (last_run_id)',
        'import_items_entry_id_foreign' => 'FOREIGN KEY (entry_id) REFERENCES entries(id) ON DELETE SET NULL',
        'import_items_media_id_same_site_foreign' => 'FOREIGN KEY (site_id, media_id) REFERENCES media(site_id, id) ON DELETE SET NULL (media_id)',
    ]);
    foreach (['first_run_id', 'last_run_id', 'entry_id', 'media_id'] as $column) {
        expect($shape['import_items']['indexes']["import_items_{$column}_index"])
            ->toBe("CREATE INDEX import_items_{$column}_index ON public.import_items USING btree ({$column}) WHERE ({$column} IS NOT NULL)");
    }

    // every time column is timestamptz (D11), every kind a varchar with a CHECK (D13)
    $types = collect([...$shape['import_runs']['columns'], ...$shape['import_items']['columns']])
        ->filter(fn (array $c): bool => str_ends_with($c['column_name'], '_at'))->pluck('data_type')->unique()->values()->all();
    expect($types)->toBe(['timestamp with time zone'])
        ->and(array_keys(array_filter($runs, fn (string $def): bool => str_starts_with($def, 'CHECK'))))
        ->toEqualCanonicalizing(['import_runs_channel_check', 'import_runs_counts_check', 'import_runs_source_kind_check'])
        ->and(array_keys(array_filter($items, fn (string $def): bool => str_starts_with($def, 'CHECK'))))
        ->toEqualCanonicalizing(['import_items_item_kind_check', 'import_items_media_locale_check', 'import_items_source_key_check', 'import_items_source_text_hash_check', 'import_items_status_check']);
});

it('rolls both tables back and forward on a real database', function (): void {
    $migration = require database_path(ITM_MIGRATION);
    $index = require database_path(ITM_INDEX_MIGRATION);
    $shape = itmShape();
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        $migration->down();
        expect(itmShape()['import_runs']['exists'])->toBeFalse()
            ->and(itmShape()['import_items']['exists'])->toBeFalse();
        $migration->down();     // twice is harmless

        DB::transaction(fn () => $migration->up());
        DB::transaction(fn () => $migration->up());       // twice is harmless too
        $index->up();
        $index->up();
        expect(itmShape())->toEqual($shape);
    } finally {
        DB::transaction(fn () => $migration->up());
        $index->up();
        DB::setDefaultConnection($previous);
    }
});

it('shows a website only its own runs and items, none without a website, and refuses writing into another', function (): void {
    $runA = app(Tenancy::class)->enter(1, function (): ImportRun {
        $run = ImportRun::query()->create(['source_kind' => 'wxr', 'channel' => 'cli']);
        ImportItem::query()->create(itmItem(1, 'https://a.example.test/', ['first_run_id' => $run->id, 'last_run_id' => $run->id, 'site_id' => null]));

        return $run;
    });
    app(Tenancy::class)->enter(2, function (): void {
        $run = ImportRun::query()->create(['source_kind' => 'manual', 'channel' => 'mcp']);
        ImportItem::query()->create(itmItem(2, 'https://b.example.test/', ['first_run_id' => $run->id, 'site_id' => null]));
    });

    expect($runA->site_id)->toBe(1)
        ->and($runA->ulid)->toHaveLength(26);

    foreach ([1 => 'https://a.example.test/', 2 => 'https://b.example.test/'] as $site => $url) {
        // raw queries, so the database's row security is what filters, not the model's scope
        [$runs, $items] = app(Tenancy::class)->enter($site, fn (): array => [
            DB::table('import_runs')->pluck('site_id')->all(),
            DB::table('import_items')->pluck('source_url')->all(),
        ]);
        expect($runs)->toBe([$site])->and($items)->toBe([$url]);
    }

    // no website: nothing, never everything
    expect(DB::table('import_runs')->count())->toBe(0)
        ->and(DB::table('import_items')->count())->toBe(0);

    foreach (['import_runs' => ['ulid' => (string) Str::ulid(), 'site_id' => 2, 'source_kind' => 'wxr', 'channel' => 'cli'], 'import_items' => itmItem(2, 'https://x.example.test/')] as $table => $row) {
        expect(fn () => app(Tenancy::class)->enter(1, fn () => DB::table($table)->insert($row)))
            ->toThrow(QueryException::class, 'row-level security');
    }
});

it('takes each source item once per website, kind and language, and an ON CONFLICT DO NOTHING insert adds nothing', function (): void {
    $db = DB::connection('pgsql_admin');
    $db->table('import_items')->insert(itmItem(1));

    expect(fn () => $db->transaction(fn () => $db->table('import_items')->insert(itmItem(1, values: ['status' => 'skipped']))))
        ->toThrow(QueryException::class, 'import_items_dedup_unique');

    // two people importing the same page at once: the second insert adds nothing and says so
    $added = app(Tenancy::class)->enter(1, fn (): int => DB::table('import_items')->insertOrIgnore(itmItem(1, values: ['status' => 'skipped'])));
    expect($added)->toBe(0)
        ->and($db->table('import_items')->where('site_id', 1)->pluck('status')->all())->toBe(['created']);

    // the same address in another language, as another kind, or on another website is another item
    $db->table('import_items')->insert(itmItem(1, values: ['locale' => 'en']));
    $db->table('import_items')->insert(itmItem(1, values: ['item_kind' => 'redirect']));
    $db->table('import_items')->insert(itmItem(2));
    expect($db->table('import_items')->count())->toBe(4);
});

it('refuses a value outside each list, a key or text hash that is not 32 bytes, and a negative count', function (string $table, array $bad, string $constraint): void {
    $db = DB::connection('pgsql_admin');
    $row = $table === 'import_runs'
        ? ['ulid' => (string) Str::ulid(), 'site_id' => 1, 'source_kind' => 'wp_rest', 'channel' => 'mcp']
        : itmItem(1);
    $bad = array_map(fn (mixed $v): mixed => $v === 'short-hash' ? itmHash('x', 31) : $v, $bad);

    expect(fn () => $db->transaction(fn () => $db->table($table)->insert([...$row, ...$bad])))
        ->toThrow(QueryException::class, $constraint);
    $db->table($table)->insert($row);    // the row itself is fine
})->with([
    'a source kind' => ['import_runs', ['source_kind' => 'joomla'], 'import_runs_source_kind_check'],
    'a channel' => ['import_runs', ['channel' => 'web'], 'import_runs_channel_check'],
    'a negative created count' => ['import_runs', ['created_count' => -1], 'import_runs_counts_check'],
    'a negative skipped count' => ['import_runs', ['skipped_count' => -1], 'import_runs_counts_check'],
    'a negative failed count' => ['import_runs', ['failed_count' => -1], 'import_runs_counts_check'],
    'an item kind' => ['import_items', ['item_kind' => 'product'], 'import_items_item_kind_check'],
    'a status' => ['import_items', ['status' => 'done'], 'import_items_status_check'],
    'a short source key' => ['import_items', ['source_key' => 'short-hash'], 'import_items_source_key_check'],
    'a short text hash' => ['import_items', ['source_text_hash' => 'short-hash'], 'import_items_source_text_hash_check'],
    // a file has no language: a site's default language may change, and the same file must stay one item
    'a file with a language' => ['import_items', ['item_kind' => 'media', 'locale' => 'vi'], 'import_items_media_locale_check'],
    'a page without a language' => ['import_items', ['locale' => ''], 'import_items_media_locale_check'],
]);

it('takes a file once whatever the website\'s language', function (): void {
    $db = DB::connection('pgsql_admin');
    $db->table('import_items')->insert(itmItem(1, 'https://old.example.test/a.jpg', ['item_kind' => 'media', 'locale' => '']));

    expect(fn () => $db->transaction(fn () => $db->table('import_items')->insert(itmItem(1, 'https://old.example.test/a.jpg', ['item_kind' => 'media', 'locale' => '']))))
        ->toThrow(QueryException::class, 'import_items_dedup_unique');
});

it('names only runs and files of the row\'s own website', function (): void {
    $db = DB::connection('pgsql_admin');
    $theirRun = itmRun(2);
    $theirFile = itmMedia(2, 'logo-b');

    // a key check bypasses row security: only the site_id in the key refuses another website's row
    foreach ([['first_run_id', $theirRun, 'import_items_first_run_id_same_site_foreign'], ['last_run_id', $theirRun, 'import_items_last_run_id_same_site_foreign'], ['media_id', $theirFile->id, 'import_items_media_id_same_site_foreign']] as [$column, $id, $key]) {
        expect(fn () => app(Tenancy::class)->enter(1, fn () => DB::table('import_items')->insert(itmItem(1, values: [$column => $id]))))
            ->toThrow(QueryException::class, $key)
            ->and(fn () => $db->transaction(fn () => $db->table('import_items')->insert(itmItem(1, values: [$column => $id]))))
            ->toThrow(QueryException::class, $key);
    }
    expect($db->table('import_items')->count())->toBe(0);
});

it('clears a deleted user, run, entry or file, and goes with its website', function (): void {
    $db = DB::connection('pgsql_admin');
    $user = itmUser();
    $run = itmRun(1, ['started_by_id' => $user]);
    $later = itmRun(1);
    $entry = itmEntry(1);
    $file = itmMedia(1, 'anh-cu');
    $page = $db->table('import_items')->insertGetId(itmItem(1, values: ['first_run_id' => $run, 'last_run_id' => $later, 'entry_id' => $entry, 'source_text_hash' => itmHash('chữ cũ')]));
    $picture = $db->table('import_items')->insertGetId(itmItem(1, 'https://old.example.test/anh.png', ['item_kind' => 'media', 'locale' => '', 'first_run_id' => $run, 'last_run_id' => $run, 'media_id' => $file->id]));
    $db->table('import_items')->insert(itmItem(2));
    itmRun(2);

    $db->table('users')->where('id', $user)->delete();
    expect($db->table('import_runs')->where('id', $run)->value('started_by_id'))->toBeNull();

    $db->table('import_runs')->where('id', $run)->delete();
    expect((array) $db->table('import_items')->where('id', $page)->first(['site_id', 'first_run_id', 'last_run_id']))->toBe(['site_id' => 1, 'first_run_id' => null, 'last_run_id' => $later])
        ->and((array) $db->table('import_items')->where('id', $picture)->first(['site_id', 'first_run_id', 'last_run_id']))->toBe(['site_id' => 1, 'first_run_id' => null, 'last_run_id' => null]);

    $db->table('entries')->where('id', $entry)->delete();
    // a purge as the app inside the website: the database alone clears the reference
    app(Tenancy::class)->enter(1, fn () => Media::query()->whereKey($file->id)->forceDelete());
    expect($db->table('import_items')->where('id', $page)->value('entry_id'))->toBeNull()
        ->and((array) $db->table('import_items')->where('id', $picture)->first(['site_id', 'media_id']))->toBe(['site_id' => 1, 'media_id' => null])
        ->and($db->table('import_items')->where('site_id', 1)->count())->toBe(2);

    $db->table('sites')->where('id', 1)->delete();
    expect($db->table('import_items')->pluck('site_id')->all())->toBe([2])
        ->and($db->table('import_runs')->pluck('site_id')->all())->toBe([2]);
});

it('keeps the two hashes out of a model\'s array and JSON', function (): void {
    $item = app(Tenancy::class)->enter(1, function (): ImportItem {
        ImportItem::query()->create(itmItem(1, values: ['site_id' => null, 'source_text_hash' => itmHash('chữ')]));

        return ImportItem::query()->firstOrFail();
    });

    expect($item->toArray())->not->toHaveKeys(['source_key', 'source_text_hash'])
        ->and($item->locale)->toBe('vi')
        ->and($item->status)->toBe('created');
});

it('gives an item made through the model its own ulid', function (): void {
    $item = app(Tenancy::class)->enter(1, fn (): ImportItem => ImportItem::query()->create([
        'item_kind' => 'post', 'locale' => 'vi', 'source_key' => itmHash('https://old.example.test/tin/'),
        'source_url' => 'https://old.example.test/tin/', 'status' => 'created',
    ]));

    expect($item->ulid)->toHaveLength(26);
});
