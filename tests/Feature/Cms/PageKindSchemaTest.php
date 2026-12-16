<?php

use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * What a page is («Loại trang», migrations 2136_01_01_000000 and _000100): entries.page_kind, NULL or
 * one of the six kinds, on pages only, behind the same site isolation as the rest of the row. The
 * pages that drew the contents layout through template_override become legal texts; down() keeps
 * their layout for the code from before, and up() runs again on top of it.
 */

beforeEach(function (): void {
    seedTenancy();
});

/** A bare entry written on the privileged connection (RLS does not apply), returning its id. */
function pageKindRow(int $siteId, string $type, ?string $template = null, ?string $kind = null, bool $trashed = false): int
{
    return DB::connection('pgsql_admin')->table('entries')->insertGetId([
        'site_id' => $siteId, 'ulid' => (string) Str::ulid(), 'type' => $type, 'status' => 'published',
        'template_override' => $template, 'page_kind' => $kind, 'meta' => '{}',
        'created_at' => '2026-01-01 00:00:00+00', 'updated_at' => '2026-01-01 00:00:00+00',
        'deleted_at' => $trashed ? '2026-02-01 00:00:00+00' : null,
    ]);
}

/** Runs $step on the privileged connection, as migrations run. */
function asPageKindMigrator(Closure $step): mixed
{
    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        return $step();
    } finally {
        DB::setDefaultConnection($original);
    }
}

/** @return array{column: ?object, check: ?object} */
function pageKindShape(): array
{
    $db = DB::connection('pgsql_admin');

    return [
        'column' => $db->selectOne(
            "select data_type, character_maximum_length as len, is_nullable, column_default from information_schema.columns
             where table_schema = current_schema() and table_name = 'entries' and column_name = 'page_kind'"
        ),
        'check' => $db->selectOne(
            "select convalidated, pg_get_constraintdef(oid) as def from pg_constraint where conname = 'entries_page_kind_check' and conrelid = 'entries'::regclass"
        ),
    ];
}

it('adds page_kind as a nullable varchar(20) with no default and a validated check', function (): void {
    $shape = pageKindShape();

    expect($shape['column']?->data_type)->toBe('character varying')
        ->and($shape['column']?->len)->toBe(20)
        ->and($shape['column']?->is_nullable)->toBe('YES')
        ->and($shape['column']?->column_default)->toBeNull()
        ->and($shape['check']?->convalidated)->toBeTrue();
});

it('allows exactly the kinds the code knows', function (): void {
    preg_match_all("~'([a-z_]+)'::character varying~", (string) pageKindShape()['check']?->def, $listed);
    $allowed = array_values(array_diff($listed[1], ['page']));
    sort($allowed);
    $known = array_map(fn (PageKind $kind): string => $kind->value, PageKind::cases());
    sort($known);

    expect($allowed)->toBe($known);
});

it('stores every kind on a page and reads it back as the enum', function (PageKind $kind): void {
    app(Tenancy::class)->enter(1, function () use ($kind): void {
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'page_kind' => $kind]);

        expect($page->fresh()?->page_kind)->toBe($kind);
    });
})->with(PageKind::cases());

it('refuses an unknown kind, and any kind on a post', function (string $type, string $kind): void {
    expect(fn () => pageKindRow(1, $type, null, $kind))
        ->toThrow(QueryException::class, 'entries_page_kind_check');
})->with([
    'unknown kind on a page' => ['page', 'faq'],
    'blank kind on a page' => ['page', ''],
    'upper-case kind on a page' => ['page', 'Legal'],
    'legal on a post' => ['post', 'legal'],
    'standard on a post' => ['post', 'standard'],
]);

it('refuses an unknown kind in the model before it reaches the database', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        expect(fn () => Entry::query()->create(['type' => 'page', 'status' => 'draft', 'page_kind' => 'faq']))
            ->toThrow(ValueError::class);
    });
});

it('keeps each website’s page kinds to itself (RLS, not the app scope)', function (): void {
    $a = pageKindRow(1, 'page', null, 'legal');
    pageKindRow(2, 'page', null, 'contact');

    $seen = fn (int $siteId): array => DB::transaction(function () use ($siteId, $a): array {
        DB::select("select set_config('app.current_site_id', ?, true)", [(string) $siteId]);

        return [
            'kinds' => DB::table('entries')->whereNotNull('page_kind')->orderBy('page_kind')->pluck('page_kind')->all(),
            'legal' => DB::table('entries')->where('page_kind', 'legal')->count(),
            // a write from website B never reaches website A's page
            'written' => DB::table('entries')->where('id', $a)->update(['page_kind' => 'about']),
        ];
    });

    expect($seen(1))->toBe(['kinds' => ['legal'], 'legal' => 1, 'written' => 1])
        ->and($seen(2))->toBe(['kinds' => ['contact'], 'legal' => 0, 'written' => 0])
        // no website in context: nothing at all (fail closed)
        ->and(DB::table('entries')->whereNotNull('page_kind')->count())->toBe(0)
        ->and(DB::connection('pgsql_admin')->table('entries')->where('id', $a)->value('page_kind'))->toBe('about');

    // the model's scope agrees: website B's query finds no legal page of website A
    app(Tenancy::class)->enter(2, function (): void {
        expect(Entry::query()->where('page_kind', PageKind::About)->count())->toBe(0)
            ->and(Entry::query()->where('page_kind', PageKind::Contact)->count())->toBe(1);
    });
});

it('marks the pages on the contents layout as legal texts, trash included, and nothing else', function (): void {
    $toc = pageKindRow(1, 'page', 'page-toc');
    $trashed = pageKindRow(2, 'page', 'page-toc', null, true);
    $chosen = pageKindRow(1, 'page', 'page-toc', 'about');
    $plain = pageKindRow(1, 'page', 'page');
    $none = pageKindRow(2, 'page');
    $post = pageKindRow(1, 'post', 'page-toc');
    $migration = require database_path('migrations/2136_01_01_000100_mark_contents_pages_legal_and_validate_page_kind.php');

    asPageKindMigrator(function () use ($migration): void {
        $migration->up();
        $migration->up();   // twice is harmless
    });

    $rows = DB::connection('pgsql_admin')->table('entries')->orderBy('id')->get(['id', 'page_kind', 'template_override', 'updated_at'])->keyBy('id');
    expect($rows[$toc]->page_kind)->toBe('legal')
        ->and($rows[$trashed]->page_kind)->toBe('legal')
        // a kind already chosen is never overwritten
        ->and($rows[$chosen]->page_kind)->toBe('about')
        ->and($rows[$plain]->page_kind)->toBeNull()
        ->and($rows[$none]->page_kind)->toBeNull()
        ->and($rows[$post]->page_kind)->toBeNull()
        // the stored layout stays for the code from before this release, and a mapping is no edit
        ->and($rows[$toc]->template_override)->toBe('page-toc')
        ->and(str_starts_with((string) $rows[$toc]->updated_at, '2026-01-01 00:00:00'))->toBeTrue()
        ->and(pageKindShape()['check']?->convalidated)->toBeTrue();
});

it('rolls back keeping the legal pages’ layout for the old code, and up() puts everything back', function (): void {
    $legal = pageKindRow(1, 'page', null, 'legal');
    $legalNamed = pageKindRow(1, 'page', 'page', 'legal');
    $about = pageKindRow(2, 'page', null, 'about');
    $add = require database_path('migrations/2136_01_01_000000_add_page_kind_to_entries.php');
    $mark = require database_path('migrations/2136_01_01_000100_mark_contents_pages_legal_and_validate_page_kind.php');
    $before = pageKindShape();

    try {
        asPageKindMigrator(function () use ($add, $mark): void {
            $mark->down();
            $add->down();
            $add->down();   // twice is harmless
        });
        $dropped = pageKindShape();
        $templates = DB::connection('pgsql_admin')->table('entries')->orderBy('id')->pluck('template_override', 'id');
    } finally {
        // Whatever failed above, the schema is left as it was found.
        asPageKindMigrator(function () use ($add, $mark): void {
            $add->up();
            $add->up();     // twice is harmless
            $mark->up();
        });
    }

    expect($dropped['column'])->toBeNull()
        ->and($dropped['check'])->toBeNull()
        ->and($templates[$legal])->toBe('page-toc')
        // a page that named its own layout keeps it
        ->and($templates[$legalNamed])->toBe('page')
        ->and($templates[$about])->toBeNull()
        ->and(pageKindShape())->toEqual($before);

    // back up: the page that drew the contents layout is a legal text again
    expect(DB::connection('pgsql_admin')->table('entries')->where('id', $legal)->value('page_kind'))->toBe('legal');
});

it('refuses to map the pages as a role that row-level security limits, instead of quietly finding none', function (): void {
    pageKindRow(1, 'page', 'page-toc');
    $migration = require database_path('migrations/2136_01_01_000100_mark_contents_pages_legal_and_validate_page_kind.php');

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'privileged role');
});
