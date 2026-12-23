<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Tenancy\Context\DueSites;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * The every-minute sweeps (entries:publish-due, entries:unpublish-due, products:unpublish-due) ask the
 * database once which websites have something due, and open a transaction only for those. The database
 * function that answers looks across websites, so it returns their ids and nothing else, and only the
 * application role may call it.
 */

beforeEach(function (): void {
    seedTenancy();
});

it('names the websites with something due, for each kind of work, and no other', function (): void {
    $tenancy = app(Tenancy::class);
    $tenancy->enter(1, function (): void {
        Entry::query()->create(['type' => 'page', 'status' => 'scheduled', 'published_at' => now()->subMinute()]);
        // none of these is due
        Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now()->subDay(), 'expires_at' => now()->addHour()]);
        Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now()->subDay()]);
        Product::query()->create(['status' => 'published', 'published_at' => now()->subDay(), 'expires_at' => now()->addHour()]);
    });
    $tenancy->enter(2, function (): void {
        Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now()->subDay(), 'expires_at' => now()->subMinute()]);
        Product::query()->create(['status' => 'published', 'published_at' => now()->subDay(), 'expires_at' => now()->subMinute()]);
        Entry::query()->create(['type' => 'post', 'status' => 'scheduled', 'published_at' => now()->addHour()]);
        Entry::query()->create(['type' => 'post', 'status' => 'scheduled', 'published_at' => now()->subMinute()])->delete();
        Entry::query()->create(['type' => 'post', 'status' => 'draft', 'published_at' => now()->subMinute()]);
    });

    $due = app(DueSites::class);
    expect($due->ids(DueSites::ENTRIES_PUBLISH, now()))->toBe([1])
        ->and($due->ids(DueSites::ENTRIES_UNPUBLISH, now()))->toBe([2])
        ->and($due->ids(DueSites::PRODUCTS_UNPUBLISH, now()))->toBe([2])
        ->and($due->ids(DueSites::ENTRIES_PUBLISH, now()->addHours(2)))->toBe([1, 2])
        ->and($due->ids(DueSites::ENTRIES_UNPUBLISH, now()->addHours(2)))->toBe([1, 2])
        ->and($due->ids(DueSites::PRODUCTS_UNPUBLISH, now()->addHours(2)))->toBe([1, 2]);
});

it('counts an item as due from its very moment, and never a product in the Trash or not on the website', function (): void {
    $this->freezeSecond();
    app(Tenancy::class)->enter(1, function (): void {
        Entry::query()->create(['type' => 'post', 'status' => 'scheduled', 'published_at' => now()]);
        Product::query()->create(['status' => 'draft', 'published_at' => now()->subDay(), 'expires_at' => now()->subMinute()]);
        Product::query()->create(['status' => 'published', 'published_at' => now()->subDay(), 'expires_at' => now()->subMinute()])->delete();
    });

    $due = app(DueSites::class);
    expect($due->ids(DueSites::ENTRIES_PUBLISH, now()->subSecond()))->toBe([])
        ->and($due->ids(DueSites::ENTRIES_PUBLISH, now()))->toBe([1])
        ->and($due->ids(DueSites::PRODUCTS_UNPUBLISH, now()))->toBe([]);
});

it('leaves the moment it was given as it is', function (): void {
    $at = Carbon::parse('2026-12-23 08:00:00', 'Asia/Ho_Chi_Minh');
    app(DueSites::class)->ids(DueSites::ENTRIES_PUBLISH, $at);

    expect($at->timezoneName)->toBe('Asia/Ho_Chi_Minh');
});

it('visits no website that has nothing due', function (string $command): void {
    app(Tenancy::class)->enter(1, function (): void {
        Entry::query()->create(['type' => 'post', 'status' => 'scheduled', 'published_at' => now()->addHour()]);
    });

    $entered = 0;
    DB::listen(function (QueryExecuted $query) use (&$entered): void {
        $entered += (int) str_contains($query->sql, 'set_config(');
    });
    $this->artisan($command)->assertSuccessful();

    expect($entered)->toBe(0);
})->with(['entries:publish-due', 'entries:unpublish-due', 'products:unpublish-due']);

it('publishes the due posts of every website that has some', function (): void {
    $tenancy = app(Tenancy::class);
    $ids = [];
    foreach ([1, 2] as $siteId) {
        $ids[$siteId] = $tenancy->enter($siteId, function () use ($siteId): int {
            $page = Entry::query()->create(['type' => 'page', 'status' => 'scheduled', 'published_at' => now()->subMinute()]);
            $page->translations()->create(['locale' => 'vi', 'title' => 'Trang hẹn giờ', 'slug' => 'trang-'.$siteId, 'status' => 'draft', 'body' => ['blocks' => []]]);

            return $page->id;
        });
    }

    $this->artisan('entries:publish-due')->assertSuccessful();

    foreach ($ids as $siteId => $id) {
        expect($tenancy->enter($siteId, fn (): mixed => Entry::query()->whereKey($id)->value('status')))->toBe('published');
    }
});

it('may be called by the application role only', function (): void {
    $grantees = array_column(DB::connection('pgsql_admin')->select(<<<'SQL'
        select coalesce(r.rolname, 'PUBLIC') as grantee
        from pg_proc p
        cross join lateral aclexplode(p.proacl) a
        left join pg_roles r on r.oid = a.grantee
        where p.oid = 'public.sites_with_due_content(text, timestamptz)'::regprocedure
          and a.privilege_type = 'EXECUTE' and a.grantee <> p.proowner
        SQL), 'grantee');

    expect($grantees)->toBe(['app_user']);
});

it('runs as its owner with its names and row policies fixed', function (): void {
    $function = DB::selectOne("select prosecdef, array_to_string(proconfig, '; ') as settings from pg_proc where oid = 'public.sites_with_due_content(text, timestamptz)'::regprocedure");

    expect($function->prosecdef)->toBeTrue()
        ->and($function->settings)->toBe('search_path=pg_catalog, pg_temp; row_security=off');
});

it('refuses a kind of work it does not know', function (): void {
    DB::select("select public.sites_with_due_content('users', now())");
})->throws(QueryException::class, 'unknown kind of due content');

it('keeps the two indexes the sweep and the review queue read', function (string $index, string $columns, string $condition): void {
    $definition = DB::scalar('select indexdef from pg_indexes where indexname = ?', [$index]);

    expect($definition)->toContain($columns)->toContain($condition);
    expect(DB::scalar('select indisvalid from pg_index where indexrelid = to_regclass(?)', [$index]))->toBeTrue();
})->with([
    ['entries_scheduled_due_idx', '(site_id, published_at)', "((status)::text = 'scheduled'::text) AND (deleted_at IS NULL)"],
    ['entries_review_idx', '(site_id, workflow_state)', '(workflow_state IS NOT NULL) AND (scheduled_by IS NULL) AND (deleted_at IS NULL)'],
]);
