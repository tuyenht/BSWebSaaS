<?php

use App\Modules\Admin\Livewire\Catalog\Editor as ProductEditor;
use App\Modules\Admin\Livewire\Entries\Editor as EntryEditor;
use App\Modules\Admin\Livewire\Entries\Index as EntryIndex;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Actions\DuplicateEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Actions\UploadMedia;
use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Rbac\Actions\InviteMember;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Exceptions\InvitationRejectedException;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Actions\SetSitePlan;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use App\Modules\Tenancy\Services\SiteCounters;
use App\Modules\Theme\Theming\StorefrontSettings;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * The free trial's limits made real (billing-pricing-spec §12.9, §12.12): TrialRules reads them through
 * Entitlement for the current website, and each one bites where the row is written — a new page or
 * post, a new product, an upload, an invitation — while every other plan keeps the registry's answer
 * (no cap, the platform's storage switch, its own users.max). Caps count the Trash too. A website on the
 * trial is told noindex and has no sitemap (TrialPlanKeysTest covers the storefront output).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate invitations, invitation_roles, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Storage::fake('r2');
    Mail::fake();
    Notification::fake();
    config(['media.storage_enforce' => false]);
    Cache::flush();
});

afterEach(function (): void {
    // a plan change's history row holds its plans (ON DELETE RESTRICT)
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
});

/** The small trial the caps are tested on: 3 entries, 3 products, 1 MB, 2 accounts. */
const TRL_CAP = 3;

/**
 * A plan granting $grants (written on the privileged connection) put on website $site alone.
 *
 * @param  array<string, bool|int>  $grants
 */
function trlPlan(int $site, bool $free, array $grants): int
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => ($free ? 'trl-trial-' : 'trl-paid-').$site, 'name' => $free ? 'Dùng thử' : 'Doanh nghiệp',
        'is_active' => true, 'is_free' => $free, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach ($grants as $key => $value) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => $key, 'value' => json_encode($value)]);
    }
    $admin->table('sites')->where('id', $site)->update(['plan_id' => $plan]);

    return $plan;
}

/** Website $site on the trial: the catalog's keys, with small caps. */
function trlOnTrial(int $site = 1): int
{
    return trlPlan($site, true, [
        'trial.entries_max' => TRL_CAP, 'trial.products_max' => TRL_CAP, 'media.storage_mb' => 1, 'users.max' => 2,
        'seo.indexable' => false, 'trial.ads_after_days' => 15, 'trial.readonly' => true, 'trial.footer_notice' => true,
    ]);
}

/** Website $site on a paid plan granting none of the trial's keys. */
function trlOnPaid(int $site = 2): int
{
    return trlPlan($site, false, ['workflow.editorial' => true]);
}

/** @return mixed what $read answers inside website $site */
function trlIn(int $site, Closure $read): mixed
{
    return app(Tenancy::class)->enter($site, $read);
}

/** $n draft pages on website $site, the last $trashed of them in the Trash. */
function trlEntries(int $site, int $n, int $trashed = 0): void
{
    trlIn($site, function () use ($n, $trashed): void {
        for ($i = 0; $i < $n; $i++) {
            $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
            if ($i >= $n - $trashed) {
                $entry->delete();
            }
        }
    });
}

/** $n draft products on website $site, the last $trashed of them in the Trash. */
function trlProducts(int $site, int $n, int $trashed = 0): void
{
    trlIn($site, function () use ($n, $trashed): void {
        for ($i = 0; $i < $n; $i++) {
            $product = Product::query()->create(['status' => 'draft']);
            if ($i >= $n - $trashed) {
                $product->delete();
            }
        }
    });
}

/** A member of website $site who writes pages, posts and products. */
function trlWriter(int $site): User
{
    $user = User::factory()->create();
    trlIn($site, fn () => grantRole($user, 'trl-writer', ['entries.view', 'entries.create', 'entries.edit.any', 'catalog.view', 'catalog.manage', 'media.view']));

    return $user->fresh();
}

/** A new page saved from the editor on website $site: the error it is refused with, or null. */
function trlNewPage(int $site, User $writer): ?string
{
    return trlIn($site, function () use ($writer): ?string {
        $errors = Livewire::actingAs($writer)->test(EntryEditor::class)
            ->set('title', 'Trang mới '.uniqid())
            ->call('save')
            ->errors();

        return $errors->first('workflow') ?: null;
    });
}

/** A new product saved from the editor on website $site: the error it is refused with, or null. */
function trlNewProduct(int $site, User $writer): ?string
{
    return trlIn($site, function () use ($writer): ?string {
        $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0]);
        $slug = 'nhom-'.uniqid();
        $category->translations()->create(['locale' => 'vi', 'name' => 'Nhóm', 'slug' => $slug]);
        $errors = Livewire::actingAs($writer)->test(ProductEditor::class)
            ->set('name', 'Đồ gá '.uniqid())
            ->set('categoryId', $category->id)
            ->call('save')
            ->errors();

        return $errors->first('name') ?: null;
    });
}

function trlEntryCount(int $site): int
{
    return trlIn($site, fn (): int => Entry::withTrashed()->count());
}

function trlProductCount(int $site): int
{
    return trlIn($site, fn (): int => Product::withTrashed()->count());
}

/** A real PNG of $tail-varied content. */
function trlPng(string $tail): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true).$tail;
}

/** Website $site's library made to hold $bytes, then one upload of $png: why it was refused, or null. */
function trlUploadAt(int $site, int $bytes, string $png): ?string
{
    trlIn($site, fn () => app(SiteCounters::class)->add(MediaStorage::BYTES, $bytes));
    try {
        trlIn($site, fn (): Media => app(UploadMedia::class)->handle(UploadedFile::fake()->createWithContent('anh.png', $png)));
    } catch (MediaRejectedException $e) {
        return $e->getMessage() !== '' ? $e->getMessage() : 'refused';
    }

    return null;
}

/** $site's system role $name with its corporate permissions. */
function trlRole(int $site, string $name): Role
{
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
    $perms = $tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions'];

    return trlIn($site, function () use ($name, $tpl, $perms): Role {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions($perms);

        return $role;
    });
}

/** Website $site's owner plus $others viewers. */
function trlTeam(int $site, int $others): User
{
    $owner = User::factory()->create();
    $ownerRole = trlRole($site, 'owner');
    trlIn($site, fn () => $owner->assignRole($ownerRole));
    $viewer = trlRole($site, 'viewer');
    for ($i = 0; $i < $others; $i++) {
        $user = User::factory()->create();
        trlIn($site, fn () => $user->assignRole($viewer));
    }

    return $owner->fresh();
}

function trlInviteRefusal(int $site, User $owner): ?string
{
    $viewer = trlRole($site, 'viewer');
    try {
        trlIn($site, fn () => app(InviteMember::class)->handle($owner->fresh(), 'moi-'.uniqid().'@example.test', [$viewer]));
    } catch (InvitationRejectedException $e) {
        return $e->reason;
    }

    return null;
}

/** The queries $run makes. */
function trlQueries(Closure $run): int
{
    $count = 0;
    DB::listen(function (QueryExecuted $q) use (&$count): void {
        $count++;
    });
    $run();
    $n = $count;
    DB::flushQueryLog();

    return $n;
}

describe('the reader', function (): void {
    it('reads the trial\'s limits on a trial website, and the registry\'s answers on any other', function (): void {
        trlOnTrial(1);
        trlOnPaid(2);
        $read = fn (): array => [
            'entries' => app(TrialRules::class)->entriesMax(),
            'products' => app(TrialRules::class)->productsMax(),
            'storage' => app(TrialRules::class)->storageMb(),
            'accounts' => app(TrialRules::class)->accountsMax(),
            'indexable' => app(TrialRules::class)->indexable(),
            'trial' => app(TrialRules::class)->isTrial(),
        ];

        expect(trlIn(1, $read))->toBe(['entries' => TRL_CAP, 'products' => TRL_CAP, 'storage' => 1, 'accounts' => 2, 'indexable' => false, 'trial' => true])
            ->and(trlIn(2, $read))->toBe([
                'entries' => FeatureRegistry::LIMIT_MAX, 'products' => FeatureRegistry::LIMIT_MAX,
                'storage' => FeatureRegistry::default('media.storage_mb'), 'accounts' => FeatureRegistry::default('users.max'),
                'indexable' => true, 'trial' => false,
            ])
            // no website: the defaults, as Entitlement answers
            ->and($read())->toBe([
                'entries' => FeatureRegistry::LIMIT_MAX, 'products' => FeatureRegistry::LIMIT_MAX,
                'storage' => FeatureRegistry::default('media.storage_mb'), 'accounts' => FeatureRegistry::default('users.max'),
                'indexable' => true, 'trial' => false,
            ]);

        // and the storefront settings read, with no website open, asks nothing of the plans
        expect(app(TrialRules::class)->indexableExpression())->toBe(['null::jsonb', []]);

        // the website's own value wins over its plan
        trlIn(1, fn () => SiteFeature::query()->create(['feature_key' => TrialRules::ENTRIES, 'value' => 7]));
        expect(trlIn(1, fn (): int => app(TrialRules::class)->entriesMax()))->toBe(7);
    });

    it('dates the ads from the website\'s creation plus the trial\'s days, and never on any other plan', function (): void {
        trlOnTrial(1);
        trlOnPaid(2);
        DB::connection('pgsql_admin')->table('sites')->whereIn('id', [1, 2])->update(['created_at' => '2026-12-01 03:04:05+00']);
        $from = fn (): ?CarbonImmutable => app(TrialRules::class)->adsFrom();

        expect(trlIn(1, $from)?->toIso8601String())->toBe('2026-12-16T03:04:05+00:00')
            ->and(trlIn(2, $from))->toBeNull()
            ->and($from())->toBeNull();

        // the default (never) is never added to a date, nor is a number of days no calendar reaches
        foreach ([FeatureRegistry::LIMIT_MAX, FeatureRegistry::LIMIT_MAX - 1, 4_000_000] as $days) {
            trlIn(1, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => TrialRules::ADS], ['value' => $days]));
            expect(trlIn(1, $from))->toBeNull((string) $days);
        }
        // none: from the day it was made
        trlIn(1, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => TrialRules::ADS], ['value' => 0]));
        expect(trlIn(1, $from)?->toIso8601String())->toBe('2026-12-01T03:04:05+00:00');
    });
});

describe('the plan derivation', function (): void {
    it('takes a restricting switch from the plan\'s own grants only, never from a component or a feature in every plan', function (): void {
        $this->seed(BillingCatalogSeeder::class);
        $admin = DB::connection('pgsql_admin');
        $biz = (int) $admin->table('billing_items')->where('code', 'plan.biz')->value('id');
        $free = (int) $admin->table('billing_items')->where('code', 'plan.free')->value('id');
        $component = (int) $admin->table('billing_plan_items')->where('plan_item_id', $biz)->orderBy('feature_item_id')->value('feature_item_id');
        $everywhere = (int) $admin->table('billing_items')->where('kind', 'feature')->where('is_included_everywhere', true)->where('is_coming_soon', false)->orderBy('id')->value('id');
        expect($component)->toBeGreaterThan(0)->and($everywhere)->toBeGreaterThan(0);

        $admin->table('billing_item_grants')->insert([
            ['item_id' => $component, 'feature_key' => 'trial.readonly', 'value' => 'true'],
            ['item_id' => $everywhere, 'feature_key' => 'trial.footer_notice', 'value' => 'true'],
        ]);

        expect(PlanComposition::derive($biz))->not->toHaveKey('trial.readonly')
            ->not->toHaveKey('trial.footer_notice')
            // the trial grants both itself, and keeps them
            ->and(PlanComposition::derive($free))->toMatchArray(['trial.readonly' => true, 'trial.footer_notice' => true]);
    });
});

describe('the caps', function (): void {
    it('lets a trial website write a new page up to its cap, its Trash counted, and refuses past it in plain words', function (int $held, int $trashed, bool $refused): void {
        trlOnTrial(1);
        $writer = trlWriter(1);
        trlEntries(1, $held, $trashed);

        $why = trlNewPage(1, $writer);

        expect($why)->toBe($refused ? __('entries.err_cap_full', ['max' => TRL_CAP]) : null)
            ->and(trlEntryCount(1))->toBe($refused ? $held : $held + 1);
    })->with([
        'one below the cap' => [TRL_CAP - 1, 1, false],
        'at the cap' => [TRL_CAP, 1, true],
        'past the cap (a plan that went back to the trial)' => [TRL_CAP + 1, 0, true],
    ]);

    it('refuses a copy past the cap as a new entry', function (int $held, bool $refused): void {
        trlOnTrial(1);
        $writer = trlWriter(1);
        trlEntries(1, $held);
        $source = trlIn(1, fn (): Entry => Entry::query()->firstOrFail());

        $why = null;
        try {
            trlIn(1, fn (): Entry => app(DuplicateEntry::class)->handle($source, $writer));
        } catch (AuthorizationException $e) {
            $why = $e->getMessage();
        }

        expect($why)->toBe($refused ? __('entries.err_cap_full', ['max' => TRL_CAP]) : null)
            ->and(trlEntryCount(1))->toBe($refused ? $held : $held + 1);
    })->with([
        'one below the cap' => [TRL_CAP - 1, false],
        'at the cap' => [TRL_CAP, true],
        'past the cap' => [TRL_CAP + 1, true],
    ]);

    it('lets a trial website add a product up to its cap, its Trash counted, and refuses past it in plain words', function (int $held, int $trashed, bool $refused): void {
        trlOnTrial(1);
        enableCatalog(1);
        $writer = trlWriter(1);
        trlProducts(1, $held, $trashed);

        $why = trlNewProduct(1, $writer);

        expect($why)->toBe($refused ? __('catalog.err_cap_full', ['max' => TRL_CAP]) : null)
            ->and(trlProductCount(1))->toBe($refused ? $held : $held + 1);
    })->with([
        'one below the cap' => [TRL_CAP - 1, 1, false],
        'at the cap' => [TRL_CAP, 1, true],
        'past the cap' => [TRL_CAP + 1, 0, true],
    ]);

    it('says the cap in the plan\'s own words when a bulk copy runs out of room, not as rows skipped', function (): void {
        trlOnTrial(1);
        $writer = trlWriter(1);
        trlEntries(1, TRL_CAP - 1);
        $ulids = trlIn(1, fn (): array => Entry::query()->orderBy('id')->pluck('ulid')->all());

        trlIn(1, fn () => Livewire::actingAs($writer)->test(EntryIndex::class)
            ->set('selected', $ulids)
            ->call('bulkDuplicate')
            ->assertDispatched('bs-toast', text: __('entries.bulk_duplicated', ['count' => 1]).' '.__('entries.err_cap_full', ['max' => TRL_CAP])));

        expect(trlEntryCount(1))->toBe(TRL_CAP);
    });

    it('leaves no address made up for a product the cap refused', function (): void {
        trlOnTrial(1);
        enableCatalog(1);
        $writer = trlWriter(1);
        trlProducts(1, TRL_CAP);

        trlIn(1, function () use ($writer): void {
            $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0]);
            $category->translations()->create(['locale' => 'vi', 'name' => 'Nhóm', 'slug' => 'nhom-'.uniqid()]);
            Livewire::actingAs($writer)->test(ProductEditor::class)
                ->set('name', 'Đồ gá mới')
                ->set('categoryId', $category->id)
                ->call('save')
                ->assertHasErrors(['name' => __('catalog.err_cap_full', ['max' => TRL_CAP])])
                ->assertSet('slug', '');
        });
    });

    it('caps nothing on a paid plan', function (): void {
        trlOnPaid(1);
        enableCatalog(1);
        $writer = trlWriter(1);
        trlEntries(1, TRL_CAP + 2, 1);
        trlProducts(1, TRL_CAP + 2, 1);

        expect(trlNewPage(1, $writer))->toBeNull()
            ->and(trlNewProduct(1, $writer))->toBeNull()
            ->and(trlEntryCount(1))->toBe(TRL_CAP + 3)
            ->and(trlProductCount(1))->toBe(TRL_CAP + 3);
    });
});

describe('the storage', function (): void {
    it('refuses an upload past a trial website\'s room although the platform switch is off', function (int $spare, bool $refused): void {
        trlOnTrial(1);
        $png = trlPng('trial-'.$spare);
        $room = 1024 * 1024;

        $why = trlUploadAt(1, $room - strlen($png) - $spare, $png);

        expect($why === null)->toBe(! $refused);
        if ($refused) {
            expect(trlIn(1, fn (): int => Media::query()->count()))->toBe(0);
        }
    })->with([
        'one byte to spare' => [1, false],
        'exactly full' => [0, false],
        'one byte past' => [-1, true],
    ]);

    it('saves a page and a product, new and changed, on a trial website past its room', function (): void {
        trlOnTrial(1);
        enableCatalog(1);
        $writer = trlWriter(1);
        trlIn(1, fn () => app(SiteCounters::class)->add(MediaStorage::BYTES, 5 * 1024 * 1024));
        expect(trlUploadAt(1, 0, trlPng('day')))->not->toBeNull(); // no file goes in any more

        expect(trlNewPage(1, $writer))->toBeNull()
            ->and(trlNewProduct(1, $writer))->toBeNull()
            ->and(trlEntryCount(1))->toBe(1)
            ->and(trlProductCount(1))->toBe(1);

        $errors = trlIn(1, fn (): array => Livewire::actingAs($writer)->test(EntryEditor::class, ['ulid' => Entry::query()->firstOrFail()->ulid])
            ->set('title', 'Trang đã sửa')->call('save')->errors()->all());
        $wrong = trlIn(1, fn (): array => Livewire::actingAs($writer)->test(ProductEditor::class, ['ulid' => Product::query()->firstOrFail()->ulid])
            ->set('name', 'Đồ gá đã sửa')->call('save')->errors()->all());
        expect($errors)->toBe([])
            ->and($wrong)->toBe([])
            ->and(trlIn(1, fn (): string => Product::query()->firstOrFail()->translations()->firstOrFail()->name))->toBe('Đồ gá đã sửa')
            ->and(trlIn(1, fn (): string => Entry::query()->firstOrFail()->translations()->firstOrFail()->title))->toBe('Trang đã sửa')
            ->and(trlIn(1, fn (): int => app(MediaStorage::class)->usage()['content']))->toBeGreaterThan(0);
    });

    it('takes every upload on a paid plan while the switch is off', function (): void {
        trlOnPaid(1);
        $png = trlPng('paid');

        expect(trlUploadAt(1, 600 * 1024 * 1024, $png))->toBeNull();
    });
});

describe('the accounts', function (): void {
    it('lets a trial website invite up to its two accounts, and refuses past them', function (int $others, ?string $refusal): void {
        trlOnTrial(1);
        $owner = trlTeam(1, $others);

        expect(trlInviteRefusal(1, $owner))->toBe($refusal);
    })->with([
        'one below the cap' => [0, null],
        'at the cap' => [1, 'user_limit'],
        'past the cap' => [2, 'user_limit'],
    ]);

    it('holds a paid plan to its own number, not the trial\'s', function (): void {
        trlOnPaid(1);
        $owner = trlTeam(1, 2);

        expect(trlInviteRefusal(1, $owner))->toBeNull();
    });
});

describe('the storefront', function (): void {
    it('tells search engines about a trial website in the same queries as a paid one\'s', function (): void {
        trlOnTrial(1);
        trlOnPaid(2);
        seedHomepage(1, 'Trang chủ A');
        seedHomepage(2, 'Trang chủ B');
        Cache::flush();
        // warm once each (route, view and config caches), then count
        $this->get('http://a.test/')->assertOk();
        $this->get('http://b.test/')->assertOk();
        Cache::flush();

        $trial = trlQueries(fn () => $this->get('http://a.test/')->assertOk()->assertSee('noindex', false));
        $paid = trlQueries(fn () => $this->get('http://b.test/')->assertOk()->assertDontSee('noindex', false));
        expect($trial)->toBe($paid);

        Cache::flush();
        $trialRobots = trlQueries(fn () => $this->get('http://a.test/robots.txt')->assertOk()->assertSee('Disallow: /', false));
        $paidRobots = trlQueries(fn () => $this->get('http://b.test/robots.txt')->assertOk());
        expect($trialRobots)->toBe($paidRobots);
    });

    it('lets search engines in at once when a trial website moves to a paid plan', function (): void {
        trlOnTrial(1);
        $paid = trlOnPaid(2);
        seedHomepage(1, 'Trang chủ A');
        Cache::flush();
        // the shared copy of the search settings is made while on the trial: closed, no sitemap
        $this->get('http://a.test/robots.txt')->assertOk()->assertSee('Disallow: /', false);
        $this->get('http://a.test/sitemap.xml')->assertNotFound();

        app(SetSitePlan::class)->handle(1, $paid, 'Website A trả gói Doanh nghiệp');
        // the next request reads its settings afresh (the test keeps one app: drop this request's memo)
        app(StorefrontSettings::class)->forget();

        expect((string) $this->get('http://a.test/robots.txt')->assertOk()->getContent())->not->toContain('Disallow: /');
        $this->get('http://a.test/sitemap.xml')->assertOk();
    });
});
