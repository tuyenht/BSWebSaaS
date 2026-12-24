<?php

use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Redirects\RedirectBook;
use App\Modules\Cms\Redirects\RedirectImport;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Actions\ImportRedirects;
use App\Modules\Import\Data\ImportBatch;
use App\Modules\Import\Data\ImportedRedirect;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportChannel;
use App\Modules\Import\Enums\ImportSource;
use App\Modules\Import\Exceptions\ImportFault;
use App\Modules\Import\Exceptions\ImportTeamMismatch;
use App\Modules\Import\Models\ImportRun;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/*
 * An old website's addresses added as redirects through the redirect file's own checks: only by a member
 * who may change the settings, each old address once per language, one that is here never changed, a
 * refused one kept with its reason, never to another website nor for good to where no page is live, one
 * list at a time, and a trial that leaves nothing.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    app()->setLocale('vi');
    imrPage('/moi');
    imrPage('/khac');
});

function imrMember(array $permissions = ['settings.manage'], int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'imr-admin-'.$site, $permissions));

    return $user->fresh() ?? $user;
}

/** A page or post standing at $path on website $site, live unless $entry says otherwise. */
function imrPage(string $path, int $site = 1, string $locale = 'vi', string $text = 'published', array $entry = []): Entry
{
    return app(Tenancy::class)->enter($site, function () use ($path, $locale, $text, $entry): Entry {
        $page = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()->subDay(), ...$entry]);
        $page->translations()->create(['locale' => $locale, 'title' => 'Trang '.$path, 'slug' => trim(str_replace('/', '-', $path), '-') ?: 'home', 'status' => $text]);
        SiteRoute::query()->create(['locale' => $locale, 'path' => $path, 'entry_id' => $page->id]);

        return $page;
    });
}

/** A tag of website 1 with its page at $path, on $post when one is given. */
function imrTag(string $path, ?Entry $post = null): void
{
    app(Tenancy::class)->enter(1, function () use ($path, $post): void {
        $slug = basename($path);
        $tag = Taxonomy::query()->create(['vocabulary' => Taxonomy::TAG, 'position' => 0]);
        $tag->translations()->create(['locale' => 'vi', 'name' => $slug, 'slug' => $slug]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => $path, 'taxonomy_id' => $tag->id]);
        if ($post !== null) {
            DB::table('entry_taxonomies')->insert(['site_id' => 1, 'entry_id' => $post->id, 'taxonomy_id' => $tag->id, 'position' => Entry::FACET_POSITION_BASE, 'created_at' => now()]);
        }
    });
}

/** @param  list<array{0: string, 1: string, 2: string, 3?: string}>  $rows */
function imrImport(array $rows, User $actor, int $site = 1, bool $trial = false, mixed ...$more): ImportReport
{
    $items = array_map(static fn (array $row): ImportedRedirect => new ImportedRedirect(...$row), $rows);

    return app(ImportRedirects::class)->handle($site, new ImportBatch(ImportSource::Manual, ImportChannel::Cli, 'old.example', $items, $trial, ...$more), $actor);
}

/** @return list<string|null> each row's code; null for one added */
function imrCodes(ImportReport $report): array
{
    return array_map(static fn (ImportItemResult $item): ?string => $item->code?->value, $report->items);
}

/** @return list<array{0: string, 1: string|null}> */
function imrSaid(ImportReport $report): array
{
    return array_map(static fn (ImportItemResult $item): array => [$item->outcome->value, $item->problem], $report->items);
}

function imrRows(string $table, int $site = 1): array
{
    return DB::connection('pgsql_admin')->table($table)->where('site_id', $site)->orderBy('id')->get()->all();
}

it('adds the good addresses, says what is wrong with the others, and keeps both with the run', function (): void {
    $admin = imrMember();
    app(Tenancy::class)->enter(1, fn () => Redirect::query()->create(['locale' => 'vi', 'from_path' => '/uu-dai', 'to_path' => '/khuyen-mai', 'status_code' => 301, 'source' => Redirect::SOURCE_MANUAL]));

    $report = imrImport([
        ['vi', '/cu.html', '/moi'], ['', 'https://a.test/cu-2/', '/moi-2', '302'], ['vi', '/uu-dai', '/khac'], ['vi', '/ra-ngoai', 'https://evil.example/x'],
        ['vi', '', '/moi'], ['vi', "/a\0b", '/moi'], ['fr', '/fr', '/moi'], ['vi', '/cu.html', '/moi'], ['vi', '/cu.html', '/moi-khac'],
    ], $admin);

    $run = imrRows('import_runs')[0];
    expect(imrSaid($report))->toBe([
        ['created', null], ['created', null], ['failed', __('admin.rd.err_taken', ['to' => '/khuyen-mai'])], ['failed', __('admin.rd.err_to_site')],
        ['failed', __('admin.rd.err_from_empty')], ['failed', __('import.address_unreadable')], ['failed', __('admin.rd.csv_err_lang', ['lang' => 'fr', 'list' => 'vi'])],
        ['skipped', __('import.already_here')], ['skipped', __('import.redirect_changed')],
    ])
        ->and(array_map(static fn (object $r): array => [$r->from_path, $r->to_path, $r->status_code], imrRows('redirects')))
        ->toBe([['/uu-dai', '/khuyen-mai', 301], ['/cu.html', '/moi', 301], ['/cu-2', '/moi-2', 302]])
        ->and(collect(imrRows('import_items'))->countBy('status')->all())->toEqual(['created' => 2, 'failed' => 3])
        ->and(array_unique(array_column(imrRows('import_items'), 'item_kind')))->toBe(['redirect'])
        ->and([$run->source_kind, $run->channel, $run->created_count, $run->skipped_count, $run->failed_count])->toBe(['manual', 'cli', 2, 2, 5])
        ->and($run->finished_at)->not->toBeNull()
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->pluck('action')->all())->toBe(['import.run.finished']);
});

it('skips what it added before, never changing it, and tries a refused one again', function (): void {
    $admin = imrMember();
    imrPage('/dung');
    imrImport([['vi', '/a', '/moi'], ['vi', '/b', 'https://evil.example/x']], $admin);

    expect(imrSaid(imrImport([['vi', 'https://www.old.example/a/', '/moi'], ['vi', '/a', '/moi'], ['vi', '/b', '/dung']], $admin)))
        ->toBe([['skipped', __('import.already_here')], ['skipped', __('import.already_here')], ['created', null]])
        ->and(imrSaid(imrImport([['vi', '/a', '/khac']], $admin)))->toBe([['skipped', __('import.redirect_changed')]])
        ->and(array_column(imrRows('redirects'), 'to_path'))->toBe(['/moi', '/dung'])
        ->and(imrRows('import_items'))->toHaveCount(2);
});

it('tries the list out and leaves nothing', function (): void {
    $admin = imrMember();
    $rows = [['vi', '/a', '/b', '302'], ['vi', '/b', '/a', '302'], ['vi', '/c', '']];

    $trial = imrImport($rows, $admin, trial: true);
    $left = array_map(static fn (string $table): array => imrRows($table), ['redirects', 'import_items', 'import_runs', 'audit_logs']);

    expect($left)->toBe([[], [], [], []])
        ->and([$trial->trial, $trial->runUlid, $trial->notice])->toBe([true, null, __('import.trial_notice')])
        ->and(array_column(imrSaid($trial), 0))->toBe(['created', 'failed', 'failed'])
        ->and(imrSaid(imrImport($rows, $admin)))->toBe(imrSaid($trial));
});

it('asks for the right to change the settings of this very website, an open one, and a list that fits', function (): void {
    $admin = imrMember();
    $many = array_map(static fn (int $n): array => ['vi', '/cu-'.$n, '/moi'], range(1, 501));

    expect(fn () => imrImport([['vi', '/a', '/b']], imrMember(['entries.create'])))->toThrow(AuthorizationException::class, __('import.redirects_forbidden'))
        ->and(fn () => imrImport([['vi', '/a', '/b']], imrMember(site: 2)))->toThrow(AuthorizationException::class)
        ->and(fn () => imrImport($many, $admin))->toThrow(ValidationException::class, __('import.batch_too_big', ['max' => 500]));
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'archived']);
    expect(fn () => imrImport([['vi', '/a', '/b']], $admin))->toThrow(SiteNotActive::class)
        ->and(imrRows('import_runs'))->toBe([])
        ->and(imrRows('redirects'))->toBe([]);
});

it('keeps the same old address apart on two websites', function (): void {
    imrPage('/b-moi', 2);
    imrImport([['vi', '/a', '/b-moi']], imrMember(site: 2), site: 2);

    expect(imrSaid(imrImport([['vi', '/a', '/moi']], imrMember())))->toBe([['created', null]])
        ->and(array_column(imrRows('redirects'), 'to_path'))->toBe(['/moi'])
        ->and(array_column(imrRows('redirects', 2), 'to_path'))->toBe(['/b-moi']);
});

it('undoes the whole list on a database fault, in plain words, and logs no address', function (): void {
    Exceptions::fake();
    $admin = imrMember();
    $broken = true;
    Event::listen('eloquent.retrieved: '.Redirect::class, function (Redirect $row) use (&$broken): void {
        if ($broken && $row->from_path === '/b') {
            DB::select('select cast(? as integer)', ['/dia-chi-rieng']);
        }
    });

    $report = imrImport([['vi', '/a', '/moi'], ['vi', '/b', '/moi']], $admin);
    $broken = false;

    expect(imrSaid($report))->toBe([['failed', __('import.fault')], ['failed', __('import.fault')]])
        ->and(imrRows('redirects'))->toBe([])
        ->and(imrRows('import_runs')[0]->failed_count)->toBe(2);
    Exceptions::assertReported(fn (ImportFault $e): bool => ! str_contains((string) $e, '/dia-chi-rieng'));
});

it('takes a full list with the same few reads as a short one', function (): void {
    $admin = imrMember();
    imrImport([['vi', '/khoi-dong', '/moi']], $admin);
    $rows = static fn (string $set, int $n): array => array_map(static fn (int $i): array => ['vi', "/{$set}-{$i}", '/moi'], range(1, $n));

    $short = countQueries(fn () => imrImport($rows('ngan', 10), $admin));
    $long = countQueries(fn () => imrImport($rows('dai', 500), $admin));

    // one write per redirect; the addresses already here are looked up in blocks
    expect($long - $short)->toBeLessThanOrEqual(490 + 2);
});

it('refuses an old address told apart by what follows its «?», but not one that only carries a tracking mark', function (): void {
    $admin = imrMember();
    $rows = [['vi', '/?p=12', '/moi'], ['vi', 'https://a.test/?p=13&utm_source=zalo', '/khac'], ['vi', '/bai?utm_source=zalo#dau', '/moi']];

    expect(imrSaid(imrImport($rows, $admin)))->toBe([['failed', __('import.address_query')], ['failed', __('import.address_query')], ['created', null]])
        ->and(array_column(imrRows('redirects'), 'from_path'))->toBe(['/bai'])
        ->and(array_column(imrRows('import_items'), 'status'))->toEqualCanonicalizing(['failed', 'failed', 'created']);
});

it('says a redirect it added is gone when it was deleted here, and does not add it again', function (): void {
    $admin = imrMember();
    imrImport([['vi', '/a', '/moi'], ['vi', 'a.test/b', '/moi'], ['vi', 'https://a.test/c/', '/moi'], ['vi', 'a.test/d', '/moi']], $admin);
    app(Tenancy::class)->enter(1, function (): void {
        app(RedirectBook::class)->trash([Redirect::query()->where('from_path', '/a')->sole()->ulid]);
        Redirect::query()->where('from_path', '/b')->sole()->forceDelete();
    });

    $rows = [['vi', '/a', '/moi'], ['vi', '/a', '/khac'], ['vi', 'https://a.test/b', '/khac'], ['vi', 'a.test/c', '/moi'], ['vi', 'https://www.a.test/d', '/khac']];
    $said = [['skipped', __('import.redirect_deleted')], ['skipped', __('import.redirect_deleted')], ['skipped', __('import.redirect_deleted')],
        ['skipped', __('import.already_here')], ['skipped', __('import.redirect_changed')]];
    expect(imrSaid(imrImport($rows, $admin, trial: true)))->toBe($said)
        ->and(imrSaid(imrImport($rows, $admin)))->toBe($said)
        ->and(array_column(array_filter(imrRows('redirects'), static fn (object $r): bool => $r->deleted_at === null), 'from_path'))->toBe(['/c', '/d'])
        ->and(collect(imrRows('import_items'))->pluck('problem', 'source_url')->all())->toMatchArray(['https://old.example/a' => __('import.redirect_deleted'), 'https://a.test/c/' => __('import.already_here')]);
});

it('adds a lasting redirect only to where a page is live, and one more try does once the page is', function (): void {
    $admin = imrMember();
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true, 'created_at' => now(), 'updated_at' => now()]);
    imrPage('/about', locale: 'en');
    imrPage('/ha-xuong', entry: ['status' => 'archived']);
    $draft = imrPage('/nhap', text: 'draft');
    imrPage('/het-han', entry: ['expires_at' => now()->subMinute()]);
    imrPage('/thung-rac', entry: ['deleted_at' => now()]);
    imrPage('/chi-b', 2);
    app(Tenancy::class)->enter(1, function (): void {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Tin', 'slug' => 'tin']);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/tin', 'taxonomy_id' => $category->id]);
        foreach (['published' => ['published', null], 'draft' => ['draft', null], 'het-han' => ['published', now()->subMinute()]] as $slug => [$status, $ends]) {
            $product = Product::query()->create(['status' => $status, 'published_at' => now()->subDay(), 'expires_at' => $ends]);
            $product->translations()->create(['locale' => 'vi', 'name' => $slug, 'slug' => $slug]);
            SiteRoute::query()->create(['locale' => 'vi', 'path' => '/hang/'.$slug, 'product_id' => $product->id]);
        }
    });
    // a tag has a page only while a published post in that language carries it
    imrTag('/the/co-bai', imrPage('/bai-co-the', entry: ['type' => 'post']));
    imrTag('/the/nhap', imrPage('/bai-nhap-co-the', text: 'draft', entry: ['type' => 'post']));
    imrTag('/the/trong');
    $live = [['vi', '/1', '/tin?page=2'], ['vi', '/2', '/hang/published/'], ['vi', '/3', '/en/about'], ['en', '/4', '/en/about#x'], ['vi', '/5', '/tim-kiem'], ['vi', '/6', 'https://a.test/Moi'], ['vi', '/7', '/the/co-bai']];
    $dead = array_map(static fn (string $to): array => ['vi', '/cu'.str_replace('/', '-', $to), $to], ['/ha-xuong', '/nhap', '/het-han', '/thung-rac', '/chi-b', '/hang/draft', '/about', '/khong-co', '/hang/het-han', '/the/trong', '/the/nhap']);

    expect(array_unique(imrSaid(imrImport($live, $admin)), SORT_REGULAR))->toBe([['created', null]])
        ->and(array_unique(imrSaid(imrImport($dead, $admin)), SORT_REGULAR))->toBe([['failed', __('import.target_not_live')]])
        ->and(imrRows('redirects'))->toHaveCount(count($live))
        // a temporary one may wait for its page
        ->and(imrSaid(imrImport([['vi', '/tam', '/khong-co', '302']], $admin)))->toBe([['created', null]]);

    app(Tenancy::class)->enter(1, fn () => $draft->translations()->update(['status' => 'published']));
    expect(imrSaid(imrImport([$dead[1]], $admin)))->toBe([['created', null]]);
});

it('leaves out an old address that is a live page here as not needed, until the page is not', function (): void {
    $admin = imrMember();
    $page = imrPage('/bang-gia');
    $rows = [['vi', '/bang-gia/', '/moi'], ['vi', '/bang-gia', '/khac']];
    $said = [['skipped', __('import.redirect_not_needed')], ['skipped', __('import.redirect_not_needed')]];

    $trial = imrImport($rows, $admin, trial: true);
    expect(imrSaid($trial))->toBe($said)
        ->and($trial->items[0]->itemUlid)->toBeNull()
        ->and(imrSaid(imrImport($rows, $admin)))->toBe($said)
        ->and(array_column(imrRows('import_items'), 'status'))->toBe(['skipped'])
        ->and(imrRows('redirects'))->toBe([]);

    app(Tenancy::class)->enter(1, fn () => $page->update(['status' => 'archived']));
    expect(imrSaid(imrImport([$rows[0]], $admin)))->toBe([['created', null]]);
});

it('reads the live pages, and the redirects still here, once for the whole list', function (): void {
    $admin = imrMember();
    $rows = array_map(static fn (int $n): array => ['vi', '/cu-'.$n, $n % 2 === 0 ? '/moi' : '/khong-co-'.$n], range(1, 200));
    $reads = ['routes' => 0, 'redirects' => 0];
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        foreach (array_keys($reads) as $table) {
            $reads[$table] += (int) str_contains($query->sql, 'from "'.$table.'"');
        }
    });

    imrImport($rows, $admin);
    $first = $reads;
    $reads = ['routes' => 0, 'redirects' => 0];
    imrImport(array_values(array_filter($rows, static fn (array $row): bool => $row[2] === '/moi')), $admin);

    expect($first['routes'])->toBe(1)
        ->and($reads)->toBe(['routes' => 0, 'redirects' => 1]);
});

it('takes no kind but 301, 302 or none, and neither keeps nor repeats another one', function (string $code): void {
    $report = imrImport([['vi', '/a', '/moi', $code], ['vi', '/b', '/moi', '302']], imrMember());

    expect(imrSaid($report))->toBe([['failed', __('import.redirect_kind')], ['created', null]])
        ->and($report->items[0]->itemUlid)->toBeNull()
        ->and(imrRows('import_items'))->toHaveCount(1);
})->with(['another number' => ['307'], 'a space' => [' 301'], 'a long text' => [str_repeat('x', 5000)]]);

it('writes nothing while the rights would be read for another website', function (): void {
    $elsewhere = imrMember(site: 2);
    app(TeamContext::class)->force(2);
    try {
        expect(fn () => imrImport([['vi', '/a', '/moi']], $elsewhere))->toThrow(ImportTeamMismatch::class);
    } finally {
        app(TeamContext::class)->forget();
    }

    expect(imrRows('import_runs'))->toBe([])->and(imrRows('redirects'))->toBe([]);
});

it('waits its turn behind another list for the same website, before it takes anything', function (): void {
    Exceptions::fake();
    $admin = imrMember();
    $other = imrMember(site: 2);
    imrPage('/moi', 2);
    config(['database.connections.imr_rival' => config('database.connections.pgsql_admin')]);
    $rival = DB::connection('imr_rival');
    $rival->beginTransaction();
    $rival->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['redirects:1']);
    $hurry = true;
    Event::listen(TransactionBeginning::class, function (TransactionBeginning $e) use (&$hurry): void {
        if ($hurry && $e->connectionName === 'pgsql') {
            $e->connection->statement("set local statement_timeout = '8s'");
        }
    });
    $asked = [];
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        if ($query->connectionName === 'pgsql' && preg_match('/pg_advisory_xact_lock|(?:into|from) "(?:import_items|redirects|routes)"/', $query->sql, $m) === 1) {
            $asked[] = $m[0];
        }
    });

    try {
        expect(imrSaid(imrImport([['vi', '/a', '/moi']], $admin)))->toBe([['failed', __('import.fault')]])
            ->and($asked)->toBe([]);
        Exceptions::assertReported(fn (ImportFault $e): bool => str_contains($e->getMessage(), '[55P03]'));
        // the redirect file waits for the same turn, and another website's list does not
        expect(fn () => app(Tenancy::class)->enter(1, fn () => app(RedirectImport::class)->run([['line' => 1, 'cells' => ['vi', '/a', '/moi', '']]], ['a.test'], external: false, write: true)))
            ->toThrow(QueryException::class, 'lock timeout')
            ->and(imrSaid(imrImport([['vi', '/a', '/moi']], $other, site: 2)))->toBe([['created', null]]);
    } finally {
        $hurry = false;
        $rival->rollBack();
        DB::purge('imr_rival');
    }

    $asked = [];
    expect(imrSaid(imrImport([['vi', '/a', '/moi']], $admin)))->toBe([['created', null]])
        ->and($asked[0])->toBe('pg_advisory_xact_lock');
});

it('refuses an old address the website opens as another language\'s, and takes the default language\'s own code off', function (): void {
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true, 'created_at' => now(), 'updated_at' => now()]);

    expect(imrSaid(imrImport([['', '/en/about-us', '/moi'], ['', '/vi/en/about-us', '/moi'], ['', '/vi/x', '/moi']], imrMember())))
        ->toBe([['failed', __('import.address_prefixed')], ['failed', __('import.address_prefixed')], ['created', null]])
        ->and(array_column(imrRows('redirects'), 'from_path'))->toBe(['/x']);
});

it('counts the search page as live only while the website has search on', function (): void {
    $admin = imrMember();
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('storefront', 'header', ['search' => false]));

    expect(imrSaid(imrImport([['vi', '/a', '/tim-kiem']], $admin)))
        ->toBe([['failed', __('import.target_not_live')]]);
});

it('says of a second row for a refused address that its first one was not imported', function (): void {
    $report = imrImport([['vi', '/a', '/khong-co'], ['vi', '/a', '/moi']], imrMember());

    expect(imrSaid($report))->toBe([['failed', __('import.target_not_live')], ['failed', __('import.repeat_of_refused', ['line' => 1])]])
        ->and(imrRows('redirects'))->toBe([]);
});

it('calls a redirect taken away by a page at its old address not needed, not deleted', function (): void {
    $admin = imrMember();
    $rows = [['vi', '/cu', '/moi'], ['vi', '/cu', '/moi']];
    imrImport($rows, $admin);
    // as a page that moves to the old address does: the redirect is removed for good
    app(Tenancy::class)->enter(1, fn () => Redirect::query()->where('from_path', '/cu')->forceDelete());
    imrPage('/cu');

    expect(imrSaid(imrImport($rows, $admin)))->toBe([['skipped', __('import.redirect_not_needed')], ['skipped', __('import.redirect_not_needed')]]);
});

it('gives every row that is not added one code beside its sentence', function (): void {
    $admin = imrMember();
    imrPage('/dang-chay');
    imrImport([['vi', '/co', '/moi', '302'], ['vi', '/xoa', '/moi', '302']], $admin);
    app(Tenancy::class)->enter(1, fn () => Redirect::query()->where('from_path', '/xoa')->sole()->forceDelete());
    $rows = [
        ['vi', '/co', '/moi', '302'], ['vi', '/co', '/khac', '302'], ['vi', '/xoa', '/moi', '302'], ['vi', '/xoa', '/moi', '302'], ['vi', '/dang-chay', '/moi', '302'],
        ['vi', '', '/moi'], ['vi', "/a\0b", '/moi'], ['vi', '/k', '/moi', '307'], ['vi', '/?p=1', '/moi', '302'], ['vi', '/n', '/chua-co'], ['vi', '/n', '/chua-co'],
        ['vi', '/ngoai', 'https://evil.example/x', '302'], ['not a language', '/l', '/moi', '302'], ['fr', '/f', '/moi', '302'], ['vi', '/them', '/moi', '302'],
    ];
    $codes = [
        'already_here', 'source_changed', 'draft_deleted', 'draft_deleted', 'already_here', ...array_fill(0, 7, 'fields_invalid'), 'language_off', 'language_off', null,
    ];

    foreach ([true, false] as $trial) {
        $report = imrImport($rows, $admin, trial: $trial);
        expect(imrCodes($report))->toBe($codes)
            ->and(array_filter($report->items, static fn (ImportItemResult $item): bool => ($item->problem === null) !== ($item->code === null)))->toBe([]);
    }
});

it('tells a fault, a member whose right was taken away and a website closed meanwhile apart', function (): void {
    Exceptions::fake();
    $admin = imrMember();
    $then = null;
    // once the run has its row, before the list is begun
    Event::listen('eloquent.created: '.ImportRun::class, function () use (&$then): void {
        $then !== null && $then();
    });
    Event::listen('eloquent.retrieved: '.Redirect::class, fn () => DB::select('select 1/0'));

    app(Tenancy::class)->enter(1, fn () => Redirect::query()->create(['locale' => 'vi', 'from_path' => '/a', 'to_path' => '/b', 'status_code' => 301, 'source' => Redirect::SOURCE_MANUAL]));
    expect(imrCodes(imrImport([['vi', '/a', '/moi', '302'], ['vi', '/c', '/moi', '302']], $admin)))->toBe(['fault', 'fault']);

    $then = fn () => DB::connection('pgsql')->table('model_has_roles')->where('model_id', $admin->id)->where('site_id', 1)->delete();
    expect(imrCodes(imrImport([['vi', '/c', '/moi', '302']], $admin)))->toBe(['forbidden']);

    $then = fn () => DB::connection('pgsql')->table('sites')->where('id', 1)->update(['status' => 'suspended']);
    $closed = imrImport([['vi', '/c', '/moi', '302']], imrMember());
    expect(imrCodes($closed))->toBe(['website_closed'])
        ->and(imrSaid($closed))->toBe([['not_reached', __('import.website_closed')]]);
});

it('does not begin a list once the time to stop has passed, and keeps the connection in the audit', function (): void {
    $admin = imrMember();
    $connection = (string) Str::ulid();
    $late = imrImport([['vi', '/a', '/moi', '302']], $admin, stopAt: now()->subSecond(), connection: $connection);

    expect(imrSaid($late))->toBe([['not_reached', __('import.not_reached')]])
        ->and(imrCodes($late))->toBe(['not_reached'])
        ->and(imrRows('import_items'))->toBe([])
        ->and(json_decode((string) DB::connection('pgsql_admin')->table('audit_logs')->value('meta'), true))->toMatchArray(['connection' => $connection, 'not_reached' => 1])
        ->and(imrSaid(imrImport([['vi', '/a', '/moi', '302']], $admin, stopAt: now()->addMinute())))->toBe([['created', null]]);
});
