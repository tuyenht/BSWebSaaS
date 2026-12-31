<?php

use App\Modules\Admin\Navigation\AdminNav;
use App\Modules\Admin\Navigation\NavItem;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Actions\SyncSiteFeatures;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Tenancy\Events\SiteFeatureOverridden;
use App\Modules\Tenancy\Models\ContentSection;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\StorefrontCards;

/*
 * A website that has the document library's feature gets the section and its one category, once: at once
 * when its own value turns the feature on, by the daily command when its plan gives it. A section already
 * there is left as it is, an address already taken stays its owner's, and a fault never takes the feature
 * back nor stops the other websites.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs');
    deleteAllPlans();
});

const ODL_FEATURE = 'sections.documents';

/** Give website $siteId its own value of $key, as staff do. */
function odlTurn(int $siteId, ?bool $value, string $key = ODL_FEATURE): void
{
    app(Tenancy::class)->enter($siteId, function () use ($key, $value): void {
        app(OverrideSiteFeature::class)->handle($key, $value, null, 'Tặng kèm');
    });
}

/** The websites' customer on a plan that gives the feature, written past the application: nothing is told. */
function odlPlan(): void
{
    $admin = DB::connection('pgsql_admin');
    $plan = $admin->table('plans')->insertGetId(['key' => 'odl-plan', 'name' => 'Gói có thư viện', 'is_active' => true, 'sort_order' => 1, 'meta' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => ODL_FEATURE, 'value' => 'true']);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);
}

/** @return array<string, int> the rows of website $siteId, read past RLS */
function odlRows(int $siteId): array
{
    $counts = [];
    foreach (['content_sections', 'content_section_categories', 'taxonomies', 'taxonomy_translations', 'routes', 'audit_logs'] as $table) {
        $counts[$table] = DB::connection('pgsql_admin')->table($table)->where('site_id', $siteId)->count();
    }

    return $counts;
}

const ODL_ONE = ['content_sections' => 1, 'content_section_categories' => 1, 'taxonomies' => 1, 'taxonomy_translations' => 1, 'routes' => 1, 'audit_logs' => 1];

/** What the section and its category are on website $siteId: label, category name and address. */
function odlSection(int $siteId, string $locale = 'vi'): array
{
    return app(Tenancy::class)->enter($siteId, function () use ($locale): array {
        $section = ContentSection::query()->where('key', DocumentLibrary::KEY)->sole();
        $words = Taxonomy::query()->findOrFail($section->taxonomy_id)->translationFor($locale);

        return [$section->label, $words->name, $words->slug];
    });
}

function odlGet(string $uri, ?User $user = null): TestResponse
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $route->flushController();
    }
    app(TeamContext::class)->forget();
    if ($user !== null) {
        test()->actingAs($user)->withSession(['locale' => 'vi']);
    }

    return test()->get('http://mau.platform.test'.$uri);
}

it('shows the library in the menu, ready to use, as soon as the feature is turned on', function (): void {
    StorefrontCards::reset();
    $siteId = StorefrontCards::site();
    $owner = User::query()->firstWhere('email', 'owner@mau.platform.test');
    $menu = fn (): array => app(Tenancy::class)->enter($siteId, fn (): array => collect((new AdminNav)->items($owner))
        ->mapWithKeys(fn (NavItem $item): array => [$item->key => $item->label])->all());
    expect($menu())->not->toHaveKey(DocumentLibrary::KEY);

    odlTurn($siteId, true);

    expect($menu()[DocumentLibrary::KEY] ?? null)->toBe('Thư viện tài liệu');
    odlGet('/thu-vien-tai-lieu')->assertOk()->assertSee('Thư viện tài liệu');
    odlGet('/admin/content?section=documents', $owner)->assertOk()->assertSee('Thêm tài liệu');
    odlGet('/admin/content/create?section=documents', $owner)->assertOk();
    odlGet('/admin/taxonomies?section=documents', $owner)->assertOk();
});

it('makes the section a content pack makes: a post section over one category, listed last', function (): void {
    app(Tenancy::class)->enter(1, fn () => ContentSection::query()->create(['key' => 'pages', 'label' => 'Trang', 'entry_type' => 'page', 'sort_order' => 7]));

    odlTurn(1, true);

    app(Tenancy::class)->enter(1, function (): void {
        $section = ContentSection::query()->where('key', DocumentLibrary::KEY)->sole();
        $root = Taxonomy::query()->sole();

        expect($section->only(['label', 'icon', 'entry_type', 'permission_prefix', 'sort_order', 'taxonomy_id', 'list_template', 'detail_template']))->toBe([
            'label' => 'Thư viện tài liệu', 'icon' => null, 'entry_type' => 'post', 'permission_prefix' => 'entries', 'sort_order' => 8,
            'taxonomy_id' => $root->id, 'list_template' => null, 'detail_template' => null,
        ])
            ->and($root->only(['vocabulary', 'parent_id', 'position', 'list_template', 'detail_template']))->toBe(['vocabulary' => 'post_cat', 'parent_id' => null, 'position' => 0, 'list_template' => null, 'detail_template' => null])
            ->and($root->path)->not->toBeNull()
            ->and($section->categoryIds())->toBe([$root->id])
            ->and(SiteRoute::query()->sole()->only(['locale', 'path', 'taxonomy_id']))->toBe(['locale' => 'vi', 'path' => '/thu-vien-tai-lieu', 'taxonomy_id' => $root->id]);
    });
    expect(DB::connection('pgsql_admin')->table('audit_logs')->where('site_id', 1)->pluck('action')->all())->toBe(['cms.document_library.section_opened'])
        ->and(array_sum(odlRows(2)))->toBe(0);
});

it('opens it when the platform writes the value of what the customer pays for', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        app(SyncSiteFeatures::class)->handle([ODL_FEATURE => true], 'Mua kèm');
    });

    expect(odlRows(1))->toBe(ODL_ONE);
});

it('opens both sections when one change turns both features on', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        app(SyncSiteFeatures::class)->handle([LegalDocumentSection::FEATURE => true, ODL_FEATURE => true], 'Mua kèm');
    });

    expect(DB::connection('pgsql_admin')->table('content_sections')->where('site_id', 1)->orderBy('sort_order')->pluck('key')->all())
        ->toEqualCanonicalizing([LegalDocumentSection::KEY, DocumentLibrary::KEY]);
});

it('opens it when the website\'s own «off» is taken away and its plan gives the feature', function (): void {
    odlPlan();
    odlTurn(1, false);
    expect(array_sum(odlRows(1)))->toBe(0);

    odlTurn(1, null);

    expect(odlRows(1))->toBe(ODL_ONE);
});

it('waits for a website that has no language yet', function (): void {
    odlPlan();
    DB::connection('pgsql_admin')->table('site_locales')->where('site_id', 1)->delete();

    expect(Artisan::call('cms:open-document-library', ['--site' => 1]))->toBe(0)
        ->and(array_sum(odlRows(1)))->toBe(0);
});

it('names the section in the website\'s main language and the category in every language it has', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('site_locales')->where('site_id', 1)->update(['is_default' => false]);
    foreach (['en' => true, 'ja' => false, 'fr' => false] as $locale => $main) {
        $admin->table('site_locales')->insert(['site_id' => 1, 'locale' => $locale, 'is_default' => $main, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    odlTurn(1, true);

    expect(odlSection(1, 'en'))->toBe(['Document library', 'Document library', 'document-library'])
        ->and(odlSection(1, 'vi'))->toBe(['Document library', 'Thư viện tài liệu', 'thu-vien-tai-lieu'])
        // kanji cannot be read into a correct address, and French has no language file: the Vietnamese words are used
        ->and(odlSection(1, 'ja'))->toBe(['Document library', '資料ライブラリ', 'thu-vien-tai-lieu'])
        ->and(odlSection(1, 'fr'))->toBe(['Document library', 'Thư viện tài liệu', 'thu-vien-tai-lieu'])
        ->and(odlRows(1)['routes'])->toBe(4);
});

it('keeps one library when turned on twice, or off and on again', function (): void {
    odlTurn(1, true);
    odlTurn(1, true);
    event(new SiteFeatureOverridden(1, ODL_FEATURE, true));
    expect(odlRows(1))->toBe(ODL_ONE);

    odlTurn(1, false);
    expect(odlRows(1))->toBe(ODL_ONE);

    odlTurn(1, true);
    expect(odlRows(1))->toBe(ODL_ONE);
});

it('keeps the library stored and off the website while the plan leaves it out', function (): void {
    config(['tenancy.writes_by_plan' => true]);
    StorefrontCards::reset();
    $siteId = StorefrontCards::site();
    odlTurn($siteId, true);
    $before = odlRows($siteId);
    odlGet('/thu-vien-tai-lieu')->assertOk();

    odlTurn($siteId, false);
    odlGet('/thu-vien-tai-lieu')->assertNotFound();
    expect(odlRows($siteId))->toBe($before);

    odlTurn($siteId, true);
    odlGet('/thu-vien-tai-lieu')->assertOk();
    expect(odlRows($siteId))->toBe($before);
});

it('leaves a library the website already has as it is, renamed and over another category', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $above = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $own = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $above->id, 'position' => 0]);
        $own->translations()->create(['locale' => 'vi', 'name' => 'Tải về', 'slug' => 'tai-ve']);
        ContentSection::query()->create(['key' => DocumentLibrary::KEY, 'label' => 'Tải về', 'icon' => 'ri-download', 'entry_type' => 'post', 'taxonomy_id' => $own->id, 'permission_prefix' => 'entries', 'sort_order' => 3]);
    });
    $before = odlRows(1);

    odlTurn(1, true);
    Artisan::call('cms:open-document-library');

    expect(odlRows(1))->toBe($before)->and(odlSection(1))->toBe(['Tải về', 'Tải về', 'tai-ve']);
    // the menu shows the name it was given, whatever language the reader uses
    app(Tenancy::class)->enter(1, fn () => expect(ContentSection::query()->sole()->localizedLabel())->toBe('Tải về'));
});

it('takes the next free address when a category, a redirect or a page not yet published has its own', function (Closure $owner): void {
    app(Tenancy::class)->enter(1, $owner);

    odlTurn(1, true);

    expect(odlSection(1))->toBe(['Thư viện tài liệu', 'Thư viện tài liệu', 'thu-vien-tai-lieu-2']);
})->with([
    'a category' => [function (): void {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Thư viện cũ', 'slug' => 'thu-vien-tai-lieu']);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/thu-vien-tai-lieu', 'taxonomy_id' => $category->id]);
    }],
    'a redirect' => [function (): void {
        Redirect::query()->create(['locale' => 'vi', 'from_path' => '/thu-vien-tai-lieu', 'to_path' => '/gioi-thieu', 'status_code' => 301]);
    }],
    'a draft page' => [function (): void {
        Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []])
            ->translations()->create(['locale' => 'vi', 'title' => 'Thư viện tài liệu', 'slug' => 'thu-vien-tai-lieu', 'status' => 'draft']);
    }],
]);

it('opens it only after the change commits, and nothing when it rolls back', function (bool $commits): void {
    // seen on the app's own connection: a row written before the outer commit is not visible from another one
    $written = 0;
    DB::listen(function (QueryExecuted $query) use (&$written): void {
        $written += str_starts_with($query->sql, 'insert into "content_sections"') ? 1 : 0;
    });

    try {
        DB::transaction(function () use ($commits, &$written): void {
            odlTurn(1, true);
            expect($written)->toBe(0);
            if (! $commits) {
                throw new RuntimeException('undone');
            }
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('undone');
    }

    expect($written)->toBe($commits ? 1 : 0)
        ->and(array_sum(odlRows(1)))->toBe($commits ? 6 : 0)
        ->and(app(CurrentSite::class)->hasId())->toBeFalse()
        ->and(DB::transactionLevel())->toBe(0);
})->with(['committed' => true, 'rolled back' => false]);

it('opens only the section whose feature changed', function (): void {
    odlTurn(1, true, LegalDocumentSection::FEATURE);
    odlTurn(2, true);

    $keys = fn (int $siteId): array => DB::connection('pgsql_admin')->table('content_sections')->where('site_id', $siteId)->pluck('key')->all();
    expect($keys(1))->toBe([LegalDocumentSection::KEY])->and($keys(2))->toBe([DocumentLibrary::KEY]);

    odlTurn(1, true);
    odlTurn(2, true, 'sections.news');
    expect($keys(1))->toBe([LegalDocumentSection::KEY, DocumentLibrary::KEY])->and($keys(2))->toBe([DocumentLibrary::KEY]);
});

it('writes nothing when another run opened the library while this one waited for the category lock', function (): void {
    $opened = false;
    DB::listen(function (QueryExecuted $query) use (&$opened): void {
        if (! $opened && str_contains($query->sql, 'pg_advisory_xact_lock') && in_array('taxonomies:1', $query->bindings, true)) {
            $opened = true;
            DB::connection('pgsql_admin')->table('content_sections')->insert([
                'site_id' => 1, 'key' => DocumentLibrary::KEY, 'label' => 'Tải về', 'entry_type' => 'post', 'permission_prefix' => 'entries',
                'sort_order' => 5, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    });

    odlTurn(1, true);

    expect($opened)->toBeTrue()
        ->and(odlRows(1))->toBe([...array_map(static fn (): int => 0, ODL_ONE), 'content_sections' => 1]);
});

it('keeps the feature on and logs when the library cannot be opened', function (): void {
    Log::spy();
    DB::connection('pgsql_admin')->statement('alter table taxonomies add constraint odl_refuse_site_1 check (site_id <> 1) not valid');

    try {
        odlTurn(1, true);
    } finally {
        DB::connection('pgsql_admin')->statement('alter table taxonomies drop constraint odl_refuse_site_1');
    }

    expect(DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->where('feature_key', ODL_FEATURE)->value('value'))->toBe('true')
        ->and(array_sum(odlRows(1)))->toBe(0)
        ->and(app(CurrentSite::class)->hasId())->toBeFalse()
        ->and(DB::transactionLevel())->toBe(0);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'document library') && $context['site_id'] === 1 && $context['exception'] instanceof Throwable)->once();
});

it('opens it by the daily command where the plan gives the feature, and again writes nothing', function (): void {
    odlPlan();
    odlTurn(2, false);

    expect(Artisan::call('cms:open-document-library', ['--dry-run' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Checked 2 website(s); would create the section on 1; failed on 0.')
        ->and(array_sum(odlRows(1)))->toBe(0)
        ->and(Artisan::call('cms:open-document-library'))->toBe(0)
        ->and(Artisan::output())->toContain('Checked 2 website(s); created the section on 1; failed on 0.')
        ->and(odlRows(1))->toBe(ODL_ONE)
        ->and(array_sum(odlRows(2)))->toBe(0)
        ->and(Artisan::call('cms:open-document-library'))->toBe(0)
        ->and(Artisan::output())->toContain('created the section on 0; failed on 0.')
        ->and(odlRows(1))->toBe(ODL_ONE);
});

it('goes on past a website that fails, and runs for one website when asked', function (): void {
    odlPlan();
    DB::connection('pgsql_admin')->statement('alter table taxonomies add constraint odl_refuse_site_1 check (site_id <> 1) not valid');

    try {
        $code = Artisan::call('cms:open-document-library');
        $output = Artisan::output();
    } finally {
        DB::connection('pgsql_admin')->statement('alter table taxonomies drop constraint odl_refuse_site_1');
    }

    expect($code)->toBe(1)
        ->and($output)->toContain('Checked 2 website(s); created the section on 1; failed on 1.')
        ->and(array_sum(odlRows(1)))->toBe(0)
        ->and(odlRows(2))->toBe(ODL_ONE)
        ->and(array_map(fn (int|string $id): int => Artisan::call('cms:open-document-library', ['--site' => $id]), [99, 'abc', '']))->toBe([2, 2, 2])
        ->and(array_sum(odlRows(1)))->toBe(0)
        ->and(Artisan::call('cms:open-document-library', ['--site' => 1]))->toBe(0)
        ->and(odlRows(1))->toBe(ODL_ONE);
});

it('counts a section that was kept though a step after its commit failed, and ends with a failure', function (): void {
    odlPlan();
    ContentSection::created(function (ContentSection $section): void {
        if ($section->site_id === 1) {
            DB::afterCommit(static fn () => throw new RuntimeException('a step after the commit'));
        }
    });

    expect(Artisan::call('cms:open-document-library'))->toBe(1)
        ->and(Artisan::output())->toContain('Checked 2 website(s); created the section on 2; failed on 1.')
        ->and(odlRows(1))->toBe(ODL_ONE)
        ->and(odlRows(2))->toBe(ODL_ONE);
});

it('creates nothing for a website without the feature, whether or not plans decide what is written', function (bool $enforced): void {
    config(['tenancy.writes_by_plan' => $enforced]);

    expect(Artisan::call('cms:open-document-library'))->toBe(0)
        ->and(array_sum(odlRows(1)) + array_sum(odlRows(2)))->toBe(0)
        ->and(PlanWrites::SECTIONS[DocumentLibrary::KEY])->toBe(ODL_FEATURE);
})->with([true, false]);

it('runs the command once a day', function (): void {
    $event = collect(app(Schedule::class)->events())->sole(fn ($event): bool => str_contains((string) $event->command, 'cms:open-document-library'));

    expect($event->expression)->toBe('22 19 * * *')
        ->and($event->timezone)->toBe('UTC')
        ->and($event->withoutOverlapping)->toBeTrue();
});
