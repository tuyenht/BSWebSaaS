<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\EntryViewCounter;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Tenancy\Context\SiteWorkFailed;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;

/*
 * The commands that sweep every website: a fault in the middle one leaves it as it was, the others
 * are done, the command says what was really done, names the website and ends with a failure code.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->table('sites')->insert([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach ([1, 2, 3] as $site) {
        app(EntryViewCounter::class)->drain($site);
    }
});

/**
 * Run the command while website 2 may not $event a row of $table once it has at most $left of them: with
 * a small $left the fault comes half way through that website's work.
 *
 * @return array{int, string} exit code, output
 */
function sweepWithSiteTwoFaulty(string $table, string $event, int $left, string $command, array $options = []): array
{
    $admin = DB::connection('pgsql_admin');
    $row = $event === 'delete' ? 'old' : 'new';
    $admin->unprepared(<<<SQL
        create or replace function test_sweep_fault() returns trigger language plpgsql as \$fn\$
        begin
            if {$row}.site_id = 2 and (select count(*) from {$table} where site_id = 2) <= {$left} then
                raise exception 'refused the row of Bí Mật';
            end if;
            return {$row};
        end
        \$fn\$;
        drop trigger if exists test_sweep_fault on {$table};
        create trigger test_sweep_fault before {$event} on {$table} for each row execute function test_sweep_fault();
        SQL);

    try {
        return [Artisan::call($command, $options), Artisan::output()];
    } finally {
        $admin->unprepared("drop trigger if exists test_sweep_fault on {$table}; drop function if exists test_sweep_fault();");
    }
}

/** @param  Closure(): mixed  $seed  run in each of the three websites */
function sweepSeed(Closure $seed): void
{
    foreach ([1, 2, 3] as $site) {
        app(Tenancy::class)->enter($site, $seed);
    }
}

function sweepPage(): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'published', 'meta' => []]);
    $page->translations()->create(['locale' => 'vi', 'title' => 'T', 'slug' => 'trang', 'status' => 'published', 'body' => ['blocks' => []]]);

    return $page;
}

/** Site id => rows, read past RLS; a site with none is left out. @return array<int, int> */
function sweepRows(string $table, string $where = 'true'): array
{
    return DB::connection('pgsql_admin')->table($table)->whereRaw($where)->groupBy('site_id')->orderBy('site_id')
        ->selectRaw('site_id, count(*) as n')->pluck('n', 'site_id')->all();
}

/** One website was reported, website 2, without the row's words; the command named it and failed. */
function sweepExpectSiteTwoFailed(int $exit, string $output): void
{
    expect($exit)->toBe(1)
        ->and($output)->toContain('The work failed on 1 of ')->toContain('website(s): 2 (see the log).');
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (SiteWorkFailed $e): bool => $e->siteId === 2 && ! str_contains((string) $e, 'Bí Mật'));
}

it('notifications:prune goes on after a website that fails', function (): void {
    Exceptions::fake();
    $user = User::factory()->create();
    sweepSeed(fn () => SiteNotification::query()->forceCreate(['user_id' => $user->id, 'kind' => 'lead.new', 'data' => [], 'created_at' => now()->subDays(91)]));

    [$exit, $output] = sweepWithSiteTwoFaulty('site_notifications', 'delete', 9, 'notifications:prune');

    sweepExpectSiteTwoFailed($exit, $output);
    expect($output)->toContain('Removed 2 notifications older than 90 days on 2 sites.')
        ->and(sweepRows('site_notifications'))->toBe([2 => 1]);
});

it('menus:purge-trash goes on after a website that fails', function (): void {
    Exceptions::fake();
    sweepSeed(function (): void {
        $menu = Menu::query()->create(['handle' => 'chinh', 'name' => 'Chính']);
        $item = MenuItem::query()->create(['menu_id' => $menu->id, 'link_type' => 'dynamic', 'dynamic_key' => 'home', 'position' => 0]);
        MenuItem::query()->whereKey($item->id)->toBase()->update(['deleted_at' => now()->subDays(31)]);
    });

    [$exit, $output] = sweepWithSiteTwoFaulty('menu_items', 'delete', 9, 'menus:purge-trash');

    sweepExpectSiteTwoFailed($exit, $output);
    expect($output)->toContain('Purged 2 menu item(s)')
        ->and(sweepRows('menu_items'))->toBe([2 => 1]);
});

it('redirects:purge-trash goes on after a website that fails', function (): void {
    Exceptions::fake();
    sweepSeed(function (): void {
        $row = Redirect::query()->create(['locale' => 'vi', 'from_path' => '/cu', 'to_path' => '/moi', 'status_code' => 301, 'source' => 'manual']);
        Redirect::query()->whereKey($row->id)->toBase()->update(['deleted_at' => now()->subDays(Redirect::TRASH_DAYS + 1)]);
    });

    [$exit, $output] = sweepWithSiteTwoFaulty('redirects', 'delete', 9, 'redirects:purge-trash');

    sweepExpectSiteTwoFailed($exit, $output);
    expect($output)->toContain('Purged 2 redirect(s)')
        ->and(sweepRows('redirects'))->toBe([2 => 1]);
});

it('cms:prune-revisions does not count the batches a failing website had already removed', function (): void {
    Exceptions::fake();
    sweepSeed(function (): void {
        $page = sweepPage();
        foreach ([100, 90, 80, 70] as $days) {
            EntryRevision::query()->create([
                'entry_id' => $page->id, 'locale' => 'vi', 'kind' => RevisionKind::Edit,
                'snapshot' => ['v' => 1, 'title' => 'r'], 'created_at' => now()->subDays($days),
            ]);
        }
    });

    // three of four may go, one at a time: website 2 is refused at its second
    [$exit, $output] = sweepWithSiteTwoFaulty('entry_revisions', 'delete', 3, 'cms:prune-revisions', ['--keep' => 1, '--days' => 1, '--batch' => 1]);

    sweepExpectSiteTwoFailed($exit, $output);
    expect($output)->toContain('Removed 6 revision(s) beyond the newest 1 and older than 1 days on 2 site(s), 1 failed.')
        ->and(sweepRows('entry_revisions'))->toBe([1 => 1, 2 => 4, 3 => 1]);
});

it('cms:rebuild-taxonomy-paths goes on after a website that fails', function (): void {
    Exceptions::fake();
    sweepSeed(fn () => Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]));

    [$exit, $output] = sweepWithSiteTwoFaulty('taxonomies', 'update', 9, 'cms:rebuild-taxonomy-paths');

    sweepExpectSiteTwoFailed($exit, $output);
    expect($output)->toContain('Checked 2 site(s); 2 category path(s) written.')
        ->and(sweepRows('taxonomies', 'path is not null'))->toBe([1 => 1, 3 => 1]);
});

it('catalog:sync-routes lists only the websites it did, and never says there is nothing to do when one failed', function (): void {
    Exceptions::fake();
    sweepSeed(function (): void {
        $product = Product::query()->create(['status' => 'published']);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Hàng', 'slug' => 'hang']);
    });

    [$exit, $output] = sweepWithSiteTwoFaulty('routes', 'insert', 9, 'catalog:sync-routes', ['--apply' => true]);

    sweepExpectSiteTwoFailed($exit, $output);
    expect(substr_count($output, '/hang'))->toBe(2)
        ->and(sweepRows('routes'))->toBe([1 => 1, 3 => 1]);

    // the others have their addresses by now: only the website that fails is left
    Exceptions::fake();
    [$exit, $output] = sweepWithSiteTwoFaulty('routes', 'insert', 9, 'catalog:sync-routes', ['--apply' => true]);

    sweepExpectSiteTwoFailed($exit, $output);
    expect($output)->not->toContain('nothing to do')->not->toContain('Done.')
        ->and(app(Tenancy::class)->enter(2, fn (): int => SiteRoute::query()->count()))->toBe(0);
});

it('entries:flush-views puts the views of a failing website back and writes the others', function (): void {
    Exceptions::fake();
    $pages = [];
    foreach ([1, 2, 3] as $site) {
        $pages[$site] = app(Tenancy::class)->enter($site, fn (): int => sweepPage()->id);
        app(EntryViewCounter::class)->record($site, $pages[$site]);
        app(EntryViewCounter::class)->record($site, $pages[$site]);
    }

    [$exit, $output] = sweepWithSiteTwoFaulty('entries', 'update', 9, 'entries:flush-views');

    sweepExpectSiteTwoFailed($exit, $output);
    expect($output)->toContain('Flushed 4 view(s).')
        ->and(DB::connection('pgsql_admin')->table('entries')->orderBy('site_id')->pluck('view_count', 'site_id')->all())->toBe([1 => 2, 2 => 0, 3 => 2]);

    $this->artisan('entries:flush-views')->expectsOutputToContain('Flushed 2 view(s).')->assertSuccessful();
    expect(DB::connection('pgsql_admin')->table('entries')->where('site_id', 2)->value('view_count'))->toBe(2);
});
