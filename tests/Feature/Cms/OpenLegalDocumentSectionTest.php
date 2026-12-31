<?php

use App\Modules\Cms\Actions\OpenLegalDocumentSection;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Actions\SyncSiteFeatures;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\SiteFeatureOverridden;
use App\Modules\Tenancy\Models\ContentSection;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * A website whose plan includes «Văn bản» gets the section, its category and the ready-made kinds, once:
 * nothing is written again, deleted kinds stay deleted, an address already taken is left to its owner,
 * and one website that fails never stops the others. Turning the feature on opens the section once that
 * change has committed; a daily run of the command covers a website that gets the feature from its plan.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs');
    deleteAllPlans();
});

function olsSwitch(int $siteId, bool $on = true): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => $siteId, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => $on ? 'true' : 'false', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'],
        ['value', 'updated_at'],
    );
}

function olsOpen(int $siteId): bool
{
    return app(Tenancy::class)->enter($siteId, fn (): bool => app(OpenLegalDocumentSection::class)->handle());
}

/** Rows of website $siteId in $table, read past RLS. */
function olsCount(string $table, int $siteId): int
{
    return DB::connection('pgsql_admin')->table($table)->where('site_id', $siteId)->count();
}

/** @return array<string, int> */
function olsRows(int $siteId): array
{
    $counts = [];
    foreach (['content_sections', 'taxonomies', 'taxonomy_translations', 'routes', 'audit_logs'] as $table) {
        $counts[$table] = olsCount($table, $siteId);
    }

    return $counts;
}

/**
 * The names of the kinds in order, in one language.
 *
 * @return list<string>
 */
function olsKinds(int $siteId, string $locale = 'vi'): array
{
    return app(Tenancy::class)->enter($siteId, function () use ($locale): array {
        $root = ContentSection::query()->where('key', LegalDocumentSection::KEY)->firstOrFail()->taxonomy_id;

        return Taxonomy::query()->where('parent_id', $root)->orderBy('position')->get()
            ->map(fn (Taxonomy $kind): string => $kind->translationFor($locale)->name)->values()->all();
    });
}

const OLS_KINDS = ['Luật', 'Nghị định', 'Thông tư', 'Nghị quyết', 'Quyết định', 'Chỉ thị', 'Kế hoạch', 'Công văn', 'Thông báo', 'Quy chế', 'Điều lệ'];

it('writes nothing while the plan does not include the section', function (): void {
    olsSwitch(1, false);

    expect(olsOpen(1))->toBeFalse()->and(array_sum(olsRows(1)))->toBe(0);
});

it('creates the section, its category and the kinds on a fresh website', function (): void {
    olsSwitch(1);

    expect(olsOpen(1))->toBeTrue()->and(olsKinds(1))->toBe(OLS_KINDS);

    app(Tenancy::class)->enter(1, function (): void {
        $section = ContentSection::query()->where('key', LegalDocumentSection::KEY)->sole();
        $root = Taxonomy::query()->findOrFail($section->taxonomy_id);

        expect($section->only(['label', 'entry_type', 'permission_prefix']))->toBe(['label' => 'Văn bản', 'entry_type' => 'post', 'permission_prefix' => 'entries'])
            ->and($root->vocabulary)->toBe('post_cat')
            ->and($root->parent_id)->toBeNull()
            ->and($root->path)->not->toBeNull()
            ->and(Taxonomy::query()->whereNull('path')->count())->toBe(0)
            ->and($root->translationFor('vi')->slug)->toBe('van-ban')
            ->and(SiteRoute::query()->where('taxonomy_id', $root->id)->sole()->path)->toBe('/van-ban')
            ->and(SiteRoute::query()->whereNotNull('taxonomy_id')->count())->toBe(12);
    });

    expect(olsRows(1)['audit_logs'])->toBe(1);
});

it('writes nothing on a second run', function (): void {
    olsSwitch(1);
    olsOpen(1);
    $before = olsRows(1);

    expect(olsOpen(1))->toBeFalse()->and(olsRows(1))->toBe($before);
});

it('never brings deleted kinds back', function (int $deleted): void {
    olsSwitch(1);
    olsOpen(1);
    app(Tenancy::class)->enter(1, function () use ($deleted): void {
        $root = ContentSection::query()->where('key', LegalDocumentSection::KEY)->sole()->taxonomy_id;
        Taxonomy::query()->where('parent_id', $root)->orderBy('position')->limit($deleted)->get()->each->delete();
    });

    expect(olsOpen(1))->toBeFalse()->and(olsKinds(1))->toBe(array_slice(OLS_KINDS, $deleted));
})->with(['one kind' => 1, 'every kind' => 11]);

it('leaves a category already at the address alone and takes the next free one', function (): void {
    olsSwitch(1);
    $own = app(Tenancy::class)->enter(1, function (): int {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Văn bản cũ', 'slug' => 'van-ban']);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/thong-bao', 'taxonomy_id' => $category->id]);

        return $category->id;
    });

    expect(olsOpen(1))->toBeTrue()->and(olsKinds(1))->toBe(OLS_KINDS);

    app(Tenancy::class)->enter(1, function () use ($own): void {
        $root = Taxonomy::query()->findOrFail(ContentSection::query()->where('key', LegalDocumentSection::KEY)->sole()->taxonomy_id);

        expect($root->id)->not->toBe($own)
            ->and($root->position)->toBe(1)
            ->and($root->translationFor('vi')->slug)->toBe('van-ban-2')
            ->and(Taxonomy::query()->findOrFail($own)->translationFor('vi')->name)->toBe('Văn bản cũ')
            ->and(SiteRoute::query()->where('path', '/thong-bao')->sole()->taxonomy_id)->toBe($own)
            ->and(SiteRoute::query()->where('path', '/thong-bao-2')->exists())->toBeTrue();
    });
});

it('writes every language the website has enabled, Vietnamese names where there is no language file', function (): void {
    olsSwitch(1);
    foreach (['en', 'ja', 'fr'] as $locale) {
        DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => $locale, 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    olsOpen(1);

    expect(olsKinds(1, 'en')[0])->toBe('Laws')
        ->and(olsKinds(1, 'ja')[0])->toBe('法律')
        ->and(olsKinds(1, 'fr'))->toBe(OLS_KINDS)
        ->and(olsCount('taxonomy_translations', 1))->toBe(48)
        ->and(olsCount('routes', 1))->toBe(48);

    // kanji cannot be read into a correct address: the Vietnamese one is used
    app(Tenancy::class)->enter(1, function (): void {
        expect(SiteRoute::query()->where('locale', 'ja')->where('path', '/luat')->exists())->toBeTrue();
    });
});

it('leaves every other website untouched', function (): void {
    olsSwitch(1);
    olsSwitch(2);

    olsOpen(1);

    expect(array_sum(olsRows(2)))->toBe(0);
});

it('opens every website that has the feature, going on past one that fails', function (): void {
    olsSwitch(1);
    olsSwitch(2);
    // Website 1 cannot take its section: its categories are refused by the database.
    DB::connection('pgsql_admin')->statement('alter table taxonomies add constraint ols_refuse_site_1 check (site_id <> 1) not valid');

    try {
        $code = Artisan::call('cms:open-legal-documents');
        $output = Artisan::output();
    } finally {
        DB::connection('pgsql_admin')->statement('alter table taxonomies drop constraint ols_refuse_site_1');
    }

    expect($code)->toBe(1)
        ->and($output)->toContain('Checked 2 website(s); created the section on 1; failed on 1.')
        ->and(array_sum(olsRows(1)))->toBe(0)
        ->and(olsKinds(2))->toBe(OLS_KINDS);
});

it('counts in a dry run and writes nothing', function (): void {
    olsSwitch(1);

    expect(Artisan::call('cms:open-legal-documents', ['--dry-run' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Checked 2 website(s); would create the section on 1; failed on 0.')
        ->and(array_sum(olsRows(1)) + array_sum(olsRows(2)))->toBe(0);
});

it('runs for one website only when asked, and refuses an unknown one', function (): void {
    olsSwitch(1);
    olsSwitch(2);

    expect(Artisan::call('cms:open-legal-documents', ['--site' => 2]))->toBe(0)
        ->and(array_sum(olsRows(1)))->toBe(0)
        ->and(olsKinds(2))->toBe(OLS_KINDS)
        ->and(array_map(fn (int|string $id): int => Artisan::call('cms:open-legal-documents', ['--site' => $id]), [99, '1.9', '1e0', 'abc', '']))->toBe([2, 2, 2, 2, 2])
        ->and(array_map(Artisan::call(...), ['cms:open-legal-documents --site', 'cms:open-legal-documents --site --dry-run', 'cms:open-legal-documents --site=']))->toBe([2, 2, 2])
        ->and(array_sum(olsRows(1)))->toBe(0);
});

it('writes nothing when another run opened the section while this one waited for the category lock', function (): void {
    olsSwitch(1);
    $category = app(Tenancy::class)->enter(1, fn (): int => Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0])->id);
    $before = olsRows(1);

    $opened = false;
    DB::listen(function ($query) use (&$opened, $category): void {
        if (! $opened && str_contains($query->sql, 'pg_advisory_xact_lock')) {
            $opened = true;
            DB::connection('pgsql_admin')->table('content_sections')->insert([
                'site_id' => 1, 'key' => LegalDocumentSection::KEY, 'label' => 'Văn bản', 'entry_type' => 'post', 'taxonomy_id' => $category,
                'permission_prefix' => 'entries', 'sort_order' => 5, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    });

    expect(olsOpen(1))->toBeFalse()
        ->and($opened)->toBeTrue()
        ->and(olsRows(1))->toBe([...$before, 'content_sections' => 1]);
});

it('waits for a website that has no language yet', function (): void {
    olsSwitch(1);
    DB::connection('pgsql_admin')->table('site_locales')->where('site_id', 1)->delete();

    expect(olsOpen(1))->toBeFalse()->and(array_sum(olsRows(1)))->toBe(0);
});

it('leaves an address that a redirect sends on, or that a page not yet published is written for', function (): void {
    olsSwitch(1);
    app(Tenancy::class)->enter(1, function (): void {
        Redirect::query()->create(['locale' => 'vi', 'from_path' => '/van-ban', 'to_path' => '/gioi-thieu', 'status_code' => 301]);
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Thông báo', 'slug' => 'thong-bao', 'status' => 'draft']);
    });

    expect(olsOpen(1))->toBeTrue();

    app(Tenancy::class)->enter(1, function (): void {
        $paths = SiteRoute::query()->whereNotNull('taxonomy_id')->pluck('path')->all();

        expect($paths)->toContain('/van-ban-2', '/thong-bao-2', '/luat')->not->toContain('/van-ban', '/thong-bao');
    });
});

/** Give website $siteId its own value of $key, as staff do. */
function olsTurn(int $siteId, bool|int|null $value, string $key = LegalDocumentSection::FEATURE): void
{
    app(Tenancy::class)->enter($siteId, function () use ($key, $value): void {
        app(OverrideSiteFeature::class)->handle($key, $value, null, 'Tặng kèm');
    });
}

it('opens the section as soon as the feature is turned on, on that website only', function (): void {
    olsTurn(1, true);

    expect(olsKinds(1))->toBe(OLS_KINDS)
        ->and(olsCount('content_sections', 1))->toBe(1)
        ->and(array_sum(olsRows(2)))->toBe(0);
});

it('opens it when the platform writes the value of what the customer pays for', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        app(SyncSiteFeatures::class)->handle([LegalDocumentSection::FEATURE => true], 'Mua kèm');
    });

    expect(olsKinds(1))->toBe(OLS_KINDS);
});

it('opens it only after the change commits, leaving no website entered', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        app(OverrideSiteFeature::class)->handle(LegalDocumentSection::FEATURE, true, null, 'Tặng kèm');

        expect(ContentSection::query()->where('key', LegalDocumentSection::KEY)->exists())->toBeFalse()
            ->and(app(CurrentSite::class)->id())->toBe(1);
    });

    expect(olsCount('content_sections', 1))->toBe(1)
        ->and(app(CurrentSite::class)->hasId())->toBeFalse()
        ->and(DB::transactionLevel())->toBe(0);
});

it('waits for the outermost transaction, and opens nothing when it rolls back', function (bool $commits): void {
    // seen on the app's own connection: a row written before the outer commit is not visible from another one
    $written = 0;
    DB::listen(function (QueryExecuted $query) use (&$written): void {
        $written += str_starts_with($query->sql, 'insert into "content_sections"') ? 1 : 0;
    });

    try {
        DB::transaction(function () use ($commits, &$written): void {
            olsTurn(1, true);
            expect($written)->toBe(0);
            if (! $commits) {
                throw new RuntimeException('undone');
            }
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('undone');
    }

    expect($written)->toBe($commits ? 1 : 0)
        ->and(olsCount('content_sections', 1))->toBe($commits ? 1 : 0)
        ->and(olsCount('taxonomies', 1))->toBe($commits ? 12 : 0);
})->with(['committed' => true, 'rolled back' => false]);

it('keeps one section when turned off and on again, deleted and renamed kinds left as staff made them', function (): void {
    olsTurn(1, true);
    app(Tenancy::class)->enter(1, function (): void {
        $root = ContentSection::query()->where('key', LegalDocumentSection::KEY)->sole()->taxonomy_id;
        $kinds = Taxonomy::query()->where('parent_id', $root)->orderBy('position')->get();
        $kinds[0]->delete();
        $kinds[1]->translationFor('vi')->update(['name' => 'Nghị định mới']);
    });
    olsTurn(1, false);
    $before = olsRows(1);

    olsTurn(1, true);

    expect(olsKinds(1))->toBe(['Nghị định mới', ...array_slice(OLS_KINDS, 2)])
        ->and(olsRows(1))->toBe($before);
});

it('opens it when the website\'s own «off» is taken away and its plan gives the feature', function (): void {
    $admin = DB::connection('pgsql_admin');
    $plan = $admin->table('plans')->insertGetId(['key' => 'ols-plan', 'name' => 'Gói có Văn bản', 'is_active' => true, 'sort_order' => 1, 'meta' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => 'true']);
    $admin->table('tenants')->where('id', $admin->table('sites')->where('id', 1)->value('tenant_id'))->update(['plan_id' => $plan]);
    olsTurn(1, false);
    expect(olsCount('content_sections', 1))->toBe(0);

    olsTurn(1, null);

    expect(olsKinds(1))->toBe(OLS_KINDS);
});

it('opens nothing for another feature, or for this one turned off or cleared', function (string $key, ?bool $value): void {
    // the row written past the action: the website has the feature and no section yet
    olsSwitch(1);

    olsTurn(1, $value, $key);

    expect(array_sum(olsRows(1)))->toBe(0);
})->with([
    'another feature' => ['sections.news', true],
    'turned off again' => [LegalDocumentSection::FEATURE, false],
    'cleared' => [LegalDocumentSection::FEATURE, null],
]);

it('keeps the feature on and logs when the section cannot be opened', function (): void {
    Log::spy();
    DB::connection('pgsql_admin')->statement('alter table taxonomies add constraint ols_refuse_site_1 check (site_id <> 1) not valid');

    try {
        olsTurn(1, true);
    } finally {
        DB::connection('pgsql_admin')->statement('alter table taxonomies drop constraint ols_refuse_site_1');
    }

    expect(DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->where('feature_key', LegalDocumentSection::FEATURE)->value('value'))->toBe('true')
        ->and(olsCount('content_sections', 1))->toBe(0)
        ->and(app(CurrentSite::class)->hasId())->toBeFalse()
        ->and(DB::transactionLevel())->toBe(0);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $context['site_id'] === 1 && $context['exception'] instanceof Throwable)->once();
});

it('leaves no website entered when the fault comes before the work begins', function (): void {
    Log::spy();
    // the check that the website asked for is the one entered fails, before any of the listener's own work
    DB::listen(function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'current_setting') && app(CurrentSite::class)->hasId()) {
            throw new RuntimeException('the context check failed');
        }
    });

    event(new SiteFeatureOverridden(1, LegalDocumentSection::FEATURE, true));

    expect(app(CurrentSite::class)->hasId())->toBeFalse();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $context['exception']->getMessage() === 'the context check failed')->once();
});

it('runs the command once a day for the websites whose plan gives the feature', function (): void {
    $event = collect(app(Schedule::class)->events())->sole(fn ($event): bool => str_contains((string) $event->command, 'cms:open-legal-documents'));

    expect($event->expression)->toBe('7 19 * * *')
        ->and($event->timezone)->toBe('UTC')
        ->and($event->withoutOverlapping)->toBeTrue();
});
