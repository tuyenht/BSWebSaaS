<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Queries\LegalDocumentList;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * legal_document_details: row-level security forced, the one policy reading app.current_site_id, the
 * app role's four rights, one row per post, a number unique per website, issuer and year issued (case
 * ignored) through an index on EXTRACT(year FROM issued_on), which PostgreSQL takes only because the
 * expression is IMMUTABLE; the CHECKs on the number, the issuer and the status; gone with its post and
 * its website. The list's two indexes serve app_user's queries under RLS. down() drops the table; up()
 * builds it again on top of that, and twice in a row, as after a half-finished deploy.
 */

beforeEach(function (): void {
    seedTenancy();
});

/** @return array{exists: bool, rls: ?object, policies: list<string>, grants: list<string>, columns: list<string>, checks: list<string>, indexes: list<string>} */
function lddShape(): array
{
    $db = DB::connection('pgsql_admin');

    return [
        'exists' => $db->selectOne("select to_regclass('public.legal_document_details') is not null as e")->e,
        'rls' => $db->selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'legal_document_details' and relkind = 'r'"),
        'policies' => array_map(fn ($r): string => $r->policyname, $db->select("select policyname from pg_policies where tablename = 'legal_document_details' order by policyname")),
        'grants' => array_map(fn ($r): string => $r->privilege_type, $db->select("select privilege_type from information_schema.role_table_grants where table_name = 'legal_document_details' and grantee = 'app_user' order by privilege_type")),
        'columns' => array_map(fn ($r): string => "{$r->column_name}:{$r->udt_name}:{$r->is_nullable}", $db->select("select column_name, udt_name, is_nullable from information_schema.columns where table_name = 'legal_document_details' order by ordinal_position")),
        'checks' => array_map(fn ($r): string => $r->conname, $db->select("select conname from pg_constraint where conrelid = to_regclass('public.legal_document_details') and contype in ('c', 'f', 'p') order by conname")),
        'indexes' => array_map(fn ($r): string => $r->indexdef, $db->select("select indexdef from pg_indexes where tablename = 'legal_document_details' order by indexname")),
    ];
}

/** A post of website $siteId, written on the privileged connection. */
function lddEntry(int $siteId): int
{
    return DB::connection('pgsql_admin')->table('entries')->insertGetId([
        'site_id' => $siteId, 'ulid' => (string) Str::ulid(), 'type' => 'post', 'status' => 'draft', 'meta' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** @param array<string, mixed> $row */
function lddInsert(array $row): void
{
    $db = DB::connection('pgsql_admin');
    $db->transaction(fn () => $db->table('legal_document_details')->insert($row + ['issuer' => 'Chính phủ', 'issued_on' => '2026-03-01', 'created_at' => now(), 'updated_at' => now()]));
}

it('rolls legal_document_details back and forward on a real database', function (): void {
    $migration = require base_path('database/migrations/2139_01_01_000000_create_legal_document_details.php');
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        $shape = lddShape();
        expect($shape['exists'])->toBeTrue()
            ->and($shape['rls']?->relrowsecurity)->toBeTrue()
            ->and($shape['rls']?->relforcerowsecurity)->toBeTrue()
            ->and($shape['policies'])->toBe(['legal_document_details_site_isolation'])
            ->and($shape['grants'])->toBe(['DELETE', 'INSERT', 'SELECT', 'UPDATE'])
            ->and($shape['columns'])->toBe([
                'entry_id:int8:NO', 'site_id:int8:NO', 'doc_number:citext:YES', 'issued_on:date:YES', 'effective_on:date:YES',
                'issuer:citext:YES', 'issuer_key:text:YES', 'validity:varchar:NO', 'created_at:timestamptz:YES', 'updated_at:timestamptz:YES',
            ])
            ->and($shape['checks'])->toBe([
                'legal_document_details_doc_number_check', 'legal_document_details_entry_id_fkey', 'legal_document_details_issuer_check',
                'legal_document_details_pkey', 'legal_document_details_site_id_fkey', 'legal_document_details_validity_check',
            ])
            ->and(implode("\n", $shape['indexes']))
            ->toContain('legal_document_details_site_issued_idx ON public.legal_document_details USING btree (site_id, issued_on DESC, entry_id)')
            ->toContain('legal_document_details_site_issuer_issued_idx ON public.legal_document_details USING btree (site_id, issuer_key, issued_on DESC, entry_id)')
            ->toContain('UNIQUE INDEX legal_document_details_number_unique ON public.legal_document_details USING btree (site_id, issuer, doc_number, EXTRACT(year FROM issued_on))');

        $migration->down();
        expect(lddShape()['exists'])->toBeFalse();
        $migration->down();     // twice is harmless

        DB::transaction(fn () => $migration->up());
        DB::transaction(fn () => $migration->up());       // twice is harmless too
        expect(lddShape())->toEqual($shape);
    } finally {
        DB::setDefaultConnection($previous);
    }
});

it('keys the year on an IMMUTABLE expression, as an index requires', function (): void {
    $db = DB::connection('pgsql_admin');

    // EXTRACT(year FROM <date>) is the extract(text, date) function: numeric, and IMMUTABLE
    $fn = $db->selectOne("select p.provolatile, pg_get_function_result(p.oid) as result from pg_proc p
        where p.proname = 'extract' and pg_get_function_identity_arguments(p.oid) = 'text, date'");
    expect($fn?->provolatile)->toBe('i')
        ->and($fn?->result)->toBe('numeric');

    // the expression stored in the unique index is that very function
    $used = $db->selectOne("select bool_and(p.provolatile = 'i') as immutable, count(*) as n
        from pg_index i
        cross join lateral regexp_matches(i.indexprs::text, ':funcid (\\d+)', 'g') as m(id)
        join pg_proc p on p.oid = m.id[1]::oid
        where i.indexrelid = 'legal_document_details_number_unique'::regclass");
    expect($used?->immutable)->toBeTrue()
        ->and((int) $used?->n)->toBeGreaterThan(0);

    // a function that is not IMMUTABLE is refused in an index: the guarantee above is real
    expect(fn () => $db->transaction(fn () => $db->statement('create index legal_document_details_probe on legal_document_details ((issued_on::timestamptz))')))
        ->toThrow(QueryException::class, 'IMMUTABLE');
});

it('keeps a number once per website, issuer and year, case ignored, and checks what it stores', function (): void {
    $a = lddEntry(1);
    $b = lddEntry(1);
    $c = lddEntry(1);
    $d = lddEntry(1);
    $other = lddEntry(2);

    lddInsert(['entry_id' => $a, 'site_id' => 1, 'doc_number' => '15/2026/NĐ-CP']);
    expect(fn () => lddInsert(['entry_id' => $b, 'site_id' => 1, 'doc_number' => '15/2026/nđ-cp', 'issuer' => 'CHÍNH PHỦ', 'issued_on' => '2026-12-31']))
        ->toThrow(QueryException::class, 'legal_document_details_number_unique');
    lddInsert(['entry_id' => $b, 'site_id' => 1, 'doc_number' => '15/2026/NĐ-CP', 'issued_on' => '2027-01-01']);    // another year
    lddInsert(['entry_id' => $c, 'site_id' => 1, 'doc_number' => '15/2026/NĐ-CP', 'issuer' => 'Bộ Tài chính']);      // another issuer
    lddInsert(['entry_id' => $other, 'site_id' => 2, 'doc_number' => '15/2026/NĐ-CP']);                                // another website
    expect(fn () => lddInsert(['entry_id' => $a, 'site_id' => 1, 'doc_number' => 'X']))->toThrow(QueryException::class, 'legal_document_details_pkey');

    foreach ([
        ['doc_number' => ''],
        ['doc_number' => ' 1/2026'],
        ['doc_number' => 'QĐ  1/2026'],
        ['doc_number' => '1/2026', 'issuer' => 'Bộ  Tài chính'],
        ['doc_number' => str_repeat('1', 101)],
        ['doc_number' => '1/2026', 'issuer' => ''],
        ['doc_number' => '1/2026', 'issuer' => 'Bộ '],
        ['doc_number' => '1/2026', 'validity' => 'repealed'],
    ] as $bad) {
        expect(fn () => lddInsert(['entry_id' => $d, 'site_id' => 1] + $bad))->toThrow(QueryException::class, 'check');
    }
    // in force from a day before it was issued (retroactive), and only some articles still are
    lddInsert(['entry_id' => $d, 'site_id' => 1, 'doc_number' => '1/2026', 'validity' => 'partial', 'effective_on' => '2026-01-01']);

    // a draft may lack any of the three, and clashes with nothing while it does
    foreach ([['issuer' => null], ['issued_on' => null], ['doc_number' => null], ['doc_number' => null, 'issued_on' => null, 'issuer' => null]] as $blank) {
        lddInsert(['entry_id' => $draft = lddEntry(1), 'site_id' => 1, ...['doc_number' => '1/2026', ...$blank]]);
        DB::connection('pgsql_admin')->table('entries')->where('id', $draft)->delete();
    }

    $db = DB::connection('pgsql_admin');
    expect($db->table('legal_document_details')->where('entry_id', $a)->value('validity'))->toBe('in_force');

    // gone with its post, and with its website
    $db->table('entries')->where('id', $a)->delete();
    expect($db->table('legal_document_details')->where('entry_id', $a)->exists())->toBeFalse();
    $db->table('sites')->where('id', 2)->delete();
    expect($db->table('legal_document_details')->where('site_id', 2)->exists())->toBeFalse()
        ->and($db->table('legal_document_details')->count())->toBe(3);
});

it('serves the list and its issuer filter from their indexes for app_user under RLS', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        DB::statement('set local enable_seqscan = off');
        $plan = function ($query): string {
            $rows = DB::select('explain '.$query->toSql(), $query->getBindings());

            return implode("\n", array_map(fn ($r): string => (string) ((array) $r)['QUERY PLAN'], $rows));
        };

        $newest = LegalDocumentDetail::query()->where('issued_on', '<', '2026-01-01')->orderByDesc('issued_on')->orderBy('entry_id')->limit(21)->toBase();
        expect($plan($newest))->toContain('legal_document_details_site_issued_idx')->toMatch('/Index Cond: .*site_id = .*issued_on < /');

        $byIssuer = LegalDocumentDetail::query()->whereRaw('legal_document_details.issuer_key = lower(?)', ['CHÍNH PHỦ'])->orderByDesc('issued_on')->orderBy('entry_id')->limit(21)->toBase();
        expect($plan($byIssuer))->toContain('legal_document_details_site_issuer_issued_idx')->toMatch('/Index Cond: .*issuer_key = /');

        // the save's lookup of the spelling the website already uses
        $spelling = LegalDocumentDetail::query()->whereRaw('issuer_key = lower(?)', ['CHÍNH PHỦ'])->where('entry_id', '<>', 1)->limit(1)->toBase()->select(DB::raw('issuer::text'));
        expect($plan($spelling))->toContain('legal_document_details_site_issuer_issued_idx')->toMatch('/Index Cond: .*issuer_key = /');
    });
});

it('pages on along the index, from a dated document and from a draft with no day issued, for app_user under RLS on a filled table', function (string $where, string $start): void {
    $db = DB::connection('pgsql_admin');
    $db->statement("insert into entries (site_id, ulid, type, status, meta, created_at, updated_at)
        select 1, lpad(g::text, 26, '0'), 'post', 'draft', '{}', now(), now() from generate_series(1, 3000) g");
    $db->statement("insert into legal_document_details (entry_id, site_id, doc_number, issued_on, issuer)
        select id, 1, ulid, case when id % 10 = 0 then null else date '2026-01-01' - (id % 900)::int end, 'Chính phủ' from entries where site_id = 1");
    app(Tenancy::class)->enter(1, function (): void {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        ContentSection::query()->create(['key' => LegalDocumentSection::KEY, 'label' => 'Văn bản', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);
        DB::insert('insert into entry_taxonomies (site_id, entry_id, taxonomy_id, position) select 1, id, ?, 0 from entries where site_id = 1', [$category->id]);
    });
    foreach (['entries', 'legal_document_details', 'entry_taxonomies'] as $table) {
        $db->statement("analyze {$table}");
    }

    app(Tenancy::class)->enter(1, function () use ($where, $start): void {
        $list = app(LegalDocumentList::class);
        $from = LegalDocumentDetail::query()->whereRaw($where)->orderBy('entry_id')->offset(100)->firstOrFail()->entry_id;
        $after = Entry::query()->whereKey($from)->valueOrFail('ulid');

        DB::enableQueryLog();
        $page = $list->page('vi', after: $after);
        $query = collect(DB::getQueryLog())->first(fn (array $q): bool => str_contains($q['query'], 'limit 21'));
        DB::disableQueryLog();
        $plan = implode("\n", array_map(fn ($r): string => (string) ((array) $r)['QUERY PLAN'], DB::select('explain '.$query['query'], $query['bindings'])));

        expect($page['rows'])->toHaveCount(20)
            ->and($plan)->toContain('legal_document_details_site_issued_idx')->toMatch("/Index Cond: .*site_id = .*{$start}/")->not->toContain('Sort');
    });
})->with([
    'a dated document' => ["issued_on < '2025-01-01'", 'issued_on <= '],
    'a draft with no day' => ['issued_on is null', 'issued_on IS NULL'],
]);
