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
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteWorkFailed;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Context\TenantContextMismatch;
use Illuminate\Database\Events\QueryExecuted;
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
 * a small $left the fault comes half way through that website's work. With $atCommit the row is refused
 * only when the website's transaction commits, past every catch around one row.
 *
 * @return array{int, string} exit code, output
 */
function sweepWithSiteTwoFaulty(string $table, string $event, int $left, string $command, array $options = [], bool $atCommit = false): array
{
    $admin = DB::connection('pgsql_admin');
    $row = $event === 'delete' ? 'old' : 'new';
    $trigger = $atCommit
        ? "create constraint trigger test_sweep_fault after {$event} on {$table} deferrable initially deferred"
        : "create trigger test_sweep_fault before {$event} on {$table}";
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
        {$trigger} for each row execute function test_sweep_fault();
        SQL);

    try {
        return [Artisan::call($command, $options), Artisan::output()];
    } finally {
        $admin->unprepared("drop trigger if exists test_sweep_fault on {$table}; drop function if exists test_sweep_fault();");
    }
}

/** Let $fault loose when website 2 is entered, before any of its work: once. */
function sweepFaultOnEntryOfSiteTwo(Throwable $fault): void
{
    $armed = true;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$armed, $fault): void {
        if ($armed && str_contains($sql, 'set_config(') && ($bindings[1] ?? null) === '2') {
            $armed = false;

            throw $fault;
        }
    });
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

/** A page in each website with two views waiting in the buffer. */
function sweepSeedViews(): void
{
    foreach ([1, 2, 3] as $site) {
        $page = app(Tenancy::class)->enter($site, fn (): int => sweepPage()->id);
        app(EntryViewCounter::class)->record($site, $page);
        app(EntryViewCounter::class)->record($site, $page);
    }
}

/** @return array<int, int> site id => views written */
function sweepStoredViews(): array
{
    return DB::connection('pgsql_admin')->table('entries')->orderBy('site_id')->pluck('view_count', 'site_id')->all();
}

it('entries:flush-views puts the views back when the website faults before its write begins', function (): void {
    Exceptions::fake();
    sweepSeedViews();
    sweepFaultOnEntryOfSiteTwo(new RuntimeException('Bí Mật'));

    $exit = Artisan::call('entries:flush-views');

    sweepExpectSiteTwoFailed($exit, Artisan::output());
    expect(sweepStoredViews())->toBe([1 => 2, 2 => 0, 3 => 2]);

    $this->artisan('entries:flush-views')->expectsOutputToContain('Flushed 2 view(s).')->assertSuccessful();
    expect(sweepStoredViews())->toBe([1 => 2, 2 => 2, 3 => 2]);
});

it('entries:flush-views puts the views back when the run stops before the write', function (): void {
    sweepSeedViews();
    sweepFaultOnEntryOfSiteTwo(new TenantContextMismatch('1', 2));

    expect(fn () => Artisan::call('entries:flush-views'))->toThrow(TenantContextMismatch::class);
    expect(sweepStoredViews())->toBe([1 => 2, 2 => 0, 3 => 0]);

    $this->artisan('entries:flush-views')->expectsOutputToContain('Flushed 4 view(s).')->assertSuccessful();
    expect(sweepStoredViews())->toBe([1 => 2, 2 => 2, 3 => 2]);
});

it('entries:flush-views does not put views back once their COMMIT was sent: they could count twice', function (): void {
    Exceptions::fake();
    sweepSeedViews();

    [$exit, $output] = sweepWithSiteTwoFaulty('entries', 'update', 9, 'entries:flush-views', atCommit: true);

    sweepExpectSiteTwoFailed($exit, $output);
    expect(sweepStoredViews())->toBe([1 => 2, 2 => 0, 3 => 2])
        ->and(app(EntryViewCounter::class)->drain(2))->toBe([]);
});

/** Something due for $command in each of the three websites. */
function sweepSeedDue(string $command): void
{
    sweepSeed(function () use ($command): void {
        if ($command === 'products:unpublish-due') {
            $product = Product::query()->create(['status' => 'published', 'published_at' => now()->subDay(), 'expires_at' => now()->subMinute()]);
            $product->translations()->create(['locale' => 'vi', 'name' => 'Hàng', 'slug' => 'hang']);

            return;
        }

        $live = $command === 'entries:unpublish-due';
        $page = Entry::query()->create([
            'type' => 'page', 'status' => $live ? 'published' : 'scheduled', 'meta' => [],
            'published_at' => $live ? now()->subDay() : now()->subMinute(), 'expires_at' => $live ? now()->subMinute() : null,
        ]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'T', 'slug' => 'trang', 'status' => $live ? 'published' : 'draft', 'body' => ['blocks' => []]]);
    });
}

dataset('due sweeps', [
    'entries:publish-due' => ['entries:publish-due', 'entries', 'published', 'Published 2 scheduled entr(y/ies)', 'Published 1 scheduled entr(y/ies)'],
    'entries:unpublish-due' => ['entries:unpublish-due', 'entries', 'archived', 'Took 2 entr(y/ies) off', 'Took 1 entr(y/ies) off'],
    'products:unpublish-due' => ['products:unpublish-due', 'products', 'archived', 'Took 2 product(s) off', 'Took 1 product(s) off'],
]);

it('an every-minute sweep goes on after a website whose work cannot be committed', function (string $command, string $table, string $after, string $done, string $rest): void {
    Exceptions::fake();
    sweepSeedDue($command);

    [$exit, $output] = sweepWithSiteTwoFaulty($table, 'update', 9, $command, atCommit: true);

    sweepExpectSiteTwoFailed($exit, $output);
    expect($output)->toContain($done)->toContain('0 site(s) left for the next run after a lock conflict')
        ->and(sweepRows($table, "status = '{$after}'"))->toBe([1 => 1, 3 => 1]);

    // the website that failed is still due
    $this->artisan($command)->expectsOutputToContain($rest)->assertSuccessful();
    expect(sweepRows($table, "status = '{$after}'"))->toBe([1 => 1, 2 => 1, 3 => 1]);
})->with('due sweeps');

it('an every-minute sweep stops at once when the isolation is broken', function (string $command, string $table, string $after): void {
    sweepSeedDue($command);
    sweepFaultOnEntryOfSiteTwo(new TenantContextMismatch('1', 2));

    expect(fn () => Artisan::call($command))->toThrow(TenantContextMismatch::class);
    expect(sweepRows($table, "status = '{$after}'"))->toBe([1 => 1]);
})->with('due sweeps');

it('an every-minute sweep leaves a website for the next run after a lock conflict, and does not fail', function (string $command, string $table, string $after, string $done, string $rest, string $state, string $message): void {
    Exceptions::fake();
    sweepSeedDue($command);
    $conflict = new PDOException($message);
    (new ReflectionProperty(Exception::class, 'code'))->setValue($conflict, $state);   // as PDO gives the SQLSTATE
    sweepFaultOnEntryOfSiteTwo($conflict);

    expect(Artisan::call($command))->toBe(0)
        ->and(Artisan::output())->toContain($done)->toContain('1 site(s) left for the next run after a lock conflict')->toContain('Website 2 is left for the next run after a lock conflict.')
        ->and(sweepRows($table, "status = '{$after}'"))->toBe([1 => 1, 3 => 1]);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(PDOException::class);
})->with('due sweeps')->with([
    'a deadlock' => ['40P01', 'SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected'],
    'a statement after one that failed' => ['25P02', 'SQLSTATE[25P02]: In failed sql transaction: 7 ERROR:  current transaction is aborted, commands ignored until end of transaction block'],
]);

it('counts a website whose work was kept, though a step after the commit failed', function (): void {
    Exceptions::fake();
    $user = User::factory()->create();
    sweepSeed(fn () => SiteNotification::query()->forceCreate(['user_id' => $user->id, 'kind' => 'lead.new', 'data' => [], 'created_at' => now()->subDays(91)]));
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'delete from "site_notifications"') && app(CurrentSite::class)->id() === 2) {
            DB::afterCommit(fn () => throw new RuntimeException('Bí Mật'));
        }
    });

    $exit = Artisan::call('notifications:prune');

    sweepExpectSiteTwoFailed($exit, $output = Artisan::output());
    expect($output)->toContain('Removed 3 notifications older than 90 days on 3 sites.')
        ->and(sweepRows('site_notifications'))->toBe([]);
});
