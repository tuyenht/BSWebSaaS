<?php

use App\Modules\Admin\Livewire\Catalog\Editor as ProductEditor;
use App\Modules\Admin\Livewire\Catalog\Index as ProductIndex;
use App\Modules\Admin\Livewire\Entries\Editor as EntryEditor;
use App\Modules\Admin\Livewire\Entries\Index as EntryIndex;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Catalog\Actions\ChangeProductExpiry;
use App\Modules\Catalog\Actions\ChangeProductMainCategory;
use App\Modules\Catalog\Actions\ChangeProductSlug;
use App\Modules\Catalog\Actions\ChangeProductStatus;
use App\Modules\Catalog\Actions\FlagProduct;
use App\Modules\Catalog\Actions\ForceDeleteProducts;
use App\Modules\Catalog\Actions\RenameProduct;
use App\Modules\Catalog\Actions\UnpublishExpiredProduct;
use App\Modules\Catalog\Exceptions\ProductsReadOnlyException;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslationDraft;
use App\Modules\Catalog\Support\ContactPageSetting;
use App\Modules\Cms\Actions\ApplyEntryDraft;
use App\Modules\Cms\Actions\CreateEntryDraft;
use App\Modules\Cms\Actions\DuplicateEntry;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\RestoreEntryRevision;
use App\Modules\Cms\Data\EntryDraftData;
use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Exceptions\EntryCapReachedException;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Support\EditPresence;
use App\Modules\Cms\Support\EditTargetKind;
use App\Modules\Cms\Support\EntryDraftAudit;
use App\Modules\Cms\Support\EntryDraftFolder;
use App\Modules\Cms\Support\PageCap;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\ContentPack\Applier;
use App\Modules\Provisioning\ContentPack\PackReader;
use App\Modules\Provisioning\ContentPack\Plan;
use App\Modules\Provisioning\ContentPack\PlanItem;
use App\Modules\Provisioning\ContentPack\Planner;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Fixtures\ContentPacks;
use Tests\Fixtures\StorefrontCards;

/*
 * What a website's plan lets it write (PlanWrites), while config('tenancy.writes_by_plan') is on: with no
 * products in the plan its products are kept, read, moved to the Trash and deleted, and nothing is added,
 * changed or brought back, whoever asks and from whichever screen; at the plan's number of pages no new
 * page of its own is written, its Trash counted, and the pages it has stay as they are. Off (as shipped)
 * every website writes as before and nothing is asked.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Storage::fake('r2');
    Mail::fake();
    Notification::fake();
    Cache::flush();
    config(['tenancy.writes_by_plan' => true]);
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate tenant_history, platform_settings restart identity cascade');
    deleteAllPlans();
});

const PLW_PAGES = 3;

/** A plan with every content section, for a website whose sections are not what is asked. */
const PLW_SECTIONS = ['sections.news' => true, 'sections.services' => true, 'sections.projects' => true, 'sections.jobs' => true, 'sections.documents' => true];

/** @return mixed what $run answers inside website $site, as one new request reads its plan */
function plwIn(int $site, Closure $run): mixed
{
    app()->forgetScopedInstances();

    return app(Tenancy::class)->enter($site, $run);
}

/**
 * Website $site on a paid plan of its own granting $grants.
 *
 * @param  array<string, bool|int>  $grants
 */
function plwPlan(int $site, array $grants): void
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'plw-'.$site, 'name' => 'Gói '.$site, 'is_active' => true, 'is_free' => false, 'sort_order' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach ($grants as $key => $value) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => $key, 'value' => json_encode($value)]);
    }
    $admin->table('sites')->where('id', $site)->update(['plan_id' => $plan]);
}

function plwMember(int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'plw-'.$site, [
        'entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.delete.any', 'catalog.view', 'catalog.manage', 'media.view',
    ]));
    app(TeamContext::class)->forget();

    return $user->fresh();
}

/** A product of website 1 in a category of its own. */
function plwProduct(string $name = 'Đồ gá', string $status = 'draft'): Product
{
    return app(Tenancy::class)->enter(1, function () use ($name, $status): Product {
        $category = plwCategory();
        $product = Product::query()->create(['status' => $status, 'published_at' => $status === 'published' ? now()->subDay() : null]);
        $product->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => 'do-ga-'.uniqid()]);
        $product->assignCategories([$category->id]);

        return $product->fresh();
    });
}

function plwCategory(): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Nhóm', 'slug' => 'nhom-'.uniqid()]);

    return $category;
}

/** Everything website 1 stores about its products (past RLS), so "nothing was written" is one comparison. */
function plwStored(): string
{
    $admin = DB::connection('pgsql_admin');

    return json_encode(array_map(
        static fn (string $table): array => $admin->table($table)->where('site_id', 1)->orderBy($table === 'products' ? 'id' : 'product_id')->get()->all(),
        ['products', 'product_translations', 'product_taxonomies', 'product_translation_drafts'],
    ), JSON_THROW_ON_ERROR);
}

/** A page of the current website. */
function plwPage(?PageKind $kind = null, string $status = 'draft'): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => $status, 'meta' => [], 'page_kind' => $kind, 'template_override' => PageKind::templateOf($kind)]);
    $page->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang-'.uniqid(), 'status' => $status, 'body' => ['blocks' => []]]);

    return $page->fresh();
}

function plwEntries(int $site = 1): int
{
    return DB::connection('pgsql_admin')->table('entries')->where('site_id', $site)->count();
}

/** The sentence $run is refused with, or null when it goes through. */
function plwRefusal(Closure $run): ?string
{
    try {
        $run();
    } catch (EntryCapReachedException|ProductsReadOnlyException $refused) {
        return $refused->getMessage();
    }

    return null;
}

function plwPagesFull(int $max = PLW_PAGES): string
{
    return __('entries.err_pages_full', ['max' => $max, 'legal' => PageCap::LEGAL_FREE]);
}

describe('the switch', function (): void {
    it('is off as shipped, and is a code setting', function (): void {
        $shipped = file_get_contents(config_path('tenancy.php'));

        expect($shipped)->toContain("'writes_by_plan' => false,")
            ->and((require config_path('tenancy.php'))['writes_by_plan'])->toBeFalse();
    });

    it('asks nothing and refuses nothing while it is off', function (): void {
        config(['tenancy.writes_by_plan' => false]);
        plwPlan(1, ['module.catalog' => false, 'site.pages_max' => 1]);
        $product = plwProduct();
        $member = plwMember();

        plwIn(1, function () use ($product, $member): void {
            plwPage();
            plwPage();
            $asked = 0;
            DB::listen(function () use (&$asked): void {
                $asked++;
            });
            expect(app(PlanWrites::class)->productsWritable())->toBeTrue()
                ->and(app(PlanWrites::class)->pagesMax())->toBeNull()
                ->and(app(PageCap::class)->refusal())->toBeNull()
                ->and($asked)->toBe(0);
            test()->actingAs($member);
            app(RenameProduct::class)->handle($product, 'Tên mới', 'vi');
            Livewire::actingAs($member)->test(EntryEditor::class)->set('title', 'Trang nữa')->call('save')->assertHasNoErrors();
        });

        expect(plwEntries())->toBe(3);
    });
});

describe('what the plan answers', function (): void {
    it('is the website\'s own value before its plan\'s, read once for a request, never another website\'s', function (): void {
        plwPlan(1, ['module.catalog' => false, 'site.pages_max' => 5]);
        plwPlan(2, ['module.catalog' => true, 'site.pages_max' => FeatureRegistry::LIMIT_MAX]);
        app()->forgetScopedInstances();
        $ask = fn (int $site): array => app(Tenancy::class)->enter($site, fn (): array => [app(PlanWrites::class)->productsWritable(), app(PlanWrites::class)->pagesMax()]);

        // two websites answered by one worker, back and forth in one scope
        expect($ask(1))->toBe([false, 5])->and($ask(2))->toBe([true, null])->and($ask(1))->toBe([false, 5]);

        plwIn(1, function (): void {
            $asked = [];
            DB::listen(function ($query) use (&$asked): void {
                $asked[] = $query->sql;
            });
            $plan = app(PlanWrites::class);
            $plan->productsWritable();
            $plan->pagesMax();
            $plan->productsWritable();
            expect($asked)->toHaveCount(1);
            SiteFeature::query()->create(['feature_key' => 'module.catalog', 'value' => true]);
            SiteFeature::query()->create(['feature_key' => 'site.pages_max', 'value' => 9]);
        });
        // the next request reads the website's own value
        expect(plwIn(1, fn (): array => [app(PlanWrites::class)->productsWritable(), app(PlanWrites::class)->pagesMax()]))->toBe([true, 9]);
    });

    it('leaves which modules a website may use as it was', function (): void {
        enableCatalog(1);
        plwPlan(1, ['module.catalog' => false]);

        expect(plwIn(1, fn (): array => app(Entitlement::class)->entitledModuleKeys()))->toContain('catalog');
    });

    it('gives the free trial products, and as many pages as the entries it may hold', function (): void {
        $this->seed(BillingCatalogSeeder::class);
        $trial = PlanComposition::derive((int) DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.free')->value('id'));

        expect($trial)->toHaveKey('module.catalog', true)
            ->and($trial['site.pages_max'])->toBeGreaterThanOrEqual($trial['trial.entries_max']);
    });
});

describe('products in a plan without them', function (): void {
    beforeEach(function (): void {
        enableCatalog(1);
        plwPlan(1, ['module.catalog' => false]);
    });

    it('refuses every action that changes a product, for a member, a super_admin and the console alike', function (string $who): void {
        $product = plwProduct();
        $member = plwMember();
        if ($who === 'super_admin') {
            app(PlatformAccess::class)->onPlatform(fn () => $member->assignRole('super_admin'));
        }
        $before = plwStored();
        $category = app(Tenancy::class)->enter(1, fn (): Taxonomy => plwCategory());

        plwIn(1, function () use ($who, $member, $product, $category): void {
            if ($who !== 'console') {
                test()->actingAs($member);
            }
            $words = __('catalog.err_plan_read_only');
            foreach ([
                'status' => fn () => app(ChangeProductStatus::class)->handle($product, 'published'),
                'after a publish' => fn () => app(ChangeProductStatus::class)->publishEffects($product),
                'end time' => fn () => app(ChangeProductExpiry::class)->handle($product, now()->addWeek()),
                'name' => fn () => app(RenameProduct::class)->handle($product, 'Tên mới', 'vi'),
                'address' => fn () => app(ChangeProductSlug::class)->handle($product, 'dia-chi-moi', 'vi'),
                'main category' => fn () => app(ChangeProductMainCategory::class)->handle(new EloquentCollection([$product]), $category),
                'filing' => fn () => app(ChangeProductMainCategory::class)->file($product, [$category->id], $category, []),
                'flags' => fn () => app(FlagProduct::class)->handle($product, ['is_featured' => true]),
                'flags on a form' => fn () => app(FlagProduct::class)->fill($product, ['is_featured' => true]),
            ] as $write => $run) {
                expect(plwRefusal($run))->toBe($words, $write);
            }
        });
        expect(plwStored())->toBe($before);
    })->with(['member', 'super_admin', 'console']);

    it('carries no «somebody else is editing» strip on a product it takes no save of', function (): void {
        $member = plwMember();
        $product = plwProduct();

        plwIn(1, function () use ($member, $product): void {
            Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid])
                ->assertOk()->assertDontSeeHtml('data-edit-presence');
        });
    });

    it('writes nothing from the list and says the plan\'s words, while the Trash and deleting for good stay open', function (): void {
        $member = plwMember();
        $kept = plwProduct('Đồ gá giữ');
        $gone = plwProduct('Đồ gá bỏ');
        $binned = plwProduct('Đồ gá trong thùng rác');
        app(Tenancy::class)->enter(1, fn () => $binned->delete());
        $this->travel(PlanWrites::UNDO_MINUTES + 1)->minutes();   // no slip any more: the plan decides
        $before = plwStored();
        $words = __('catalog.err_plan_read_only');
        $list = fn () => Livewire::actingAs($member)->test(ProductIndex::class);

        plwIn(1, function () use ($list, $kept, $binned, $words): void {
            $category = plwCategory();
            $list()->assertOk()->assertSee('Đồ gá giữ')->call('setStatus', $kept->ulid, 'published')->assertOk()->assertSet('toastMsg', $words);
            $list()->call('toggleFlag', $kept->ulid, 'featured', true)->assertSet('toastMsg', $words);
            $list()->call('restore', $binned->ulid)->assertSet('toastMsg', $words);
            $list()->call('toggleSelect', [$kept->ulid])->call('bulkPublish')->assertSet('toastMsg', $words);
            $list()->call('toggleSelect', [$kept->ulid])->call('bulkArchive')->assertSet('toastMsg', $words);
            $list()->call('toggleSelect', [$kept->ulid])->call('changeCategory', $category->ulid)->assertSet('toastMsg', $words);
            $list()->call('setTab', 'trash')->call('toggleSelect', [$binned->ulid])->call('bulkRestore')->assertSet('toastMsg', $words);
            // the two fields edited in place keep what was typed and say it there
            $list()->call('saveName', $kept->ulid, 'Tên mới')->assertReturned(['ok' => false, 'keep' => true, 'name' => 'Đồ gá giữ', 'error' => $words]);
            $list()->call('saveSlug', $kept->ulid, 'dia-chi-moi')->assertReturned(['ok' => false, 'keep' => true, 'slug' => 'dia-chi-moi', 'error' => $words]);
        });
        expect(plwStored())->toBe($before);

        plwIn(1, function () use ($list, $kept, $gone, $binned): void {
            // ticking rows is no write: they may still go to the Trash together
            $list()->call('toggleSelect', [$gone->ulid])->assertSet('selected', [$gone->ulid])
                ->call('bulkTrash');
            expect(Product::query()->where('ulid', $gone->ulid)->exists())->toBeFalse();
            $list()->call('trash', $kept->ulid);
            $list()->call('setTab', 'trash')->call('forceDelete', $binned->ulid);
            expect(Product::withTrashed()->where('ulid', $binned->ulid)->exists())->toBeFalse();
        });
    });

    it('undoes a restore of the time the plan had products by the Trash alone: the draft stays a draft', function (): void {
        $member = plwMember();
        [$one, $two, $three] = [plwProduct('Đồ gá một'), plwProduct('Đồ gá hai'), plwProduct('Đồ gá ba')];
        app(Tenancy::class)->enter(1, fn () => Product::query()->update(['status' => 'published']));
        $list = fn () => Livewire::actingAs($member)->test(ProductIndex::class);

        plwIn(1, fn () => SiteFeature::query()->create(['feature_key' => 'module.catalog', 'value' => true]));
        [$row, $rows] = plwIn(1, function () use ($list, $one, $two, $three): array {
            $list()->call('toggleSelect', [$one->ulid, $two->ulid, $three->ulid])->call('bulkTrash');

            return [
                $list()->call('setTab', 'trash')->call('restore', $one->ulid),
                $list()->call('setTab', 'trash')->call('toggleSelect', [$two->ulid, $three->ulid])->call('bulkRestore'),
            ];
        });
        expect(plwIn(1, fn (): array => Product::query()->pluck('status')->all()))->toBe(['draft', 'draft', 'draft']);

        plwIn(1, fn () => SiteFeature::query()->where('feature_key', 'module.catalog')->delete());
        plwIn(1, function () use ($row, $rows): void {
            $row->call('undoLast');
            $rows->call('undoLast');
            expect(Product::onlyTrashed()->pluck('status')->all())->toBe(['draft', 'draft', 'draft']);
        });
    });

    it('asks nobody who else has a product open: no one can save it, so its row stays to be read and moved to the Trash', function (): void {
        [$member, $other, $product] = [plwMember(), plwMember(), plwProduct('Đồ gá đang mở')];
        plwIn(1, fn () => app(EditPresence::class)->touch(EditTargetKind::Product, $product->id, $other));

        plwIn(1, function () use ($member, $product): void {
            Livewire::actingAs($member)->test(ProductIndex::class)
                ->assertDontSeeHtml('data-guide="row-lock"')
                ->assertSeeHtml('aria-label="'.e(__('catalog.ro_open_named', ['name' => 'Đồ gá đang mở'])).'"')
                ->call('trash', $product->ulid);
            expect(Product::onlyTrashed()->pluck('id')->all())->toBe([$product->id]);
        });

        // with products in the plan the same row is held for the colleague
        $second = plwProduct('Đồ gá thứ hai');
        plwIn(1, function () use ($second, $other): void {
            SiteFeature::query()->create(['feature_key' => 'module.catalog', 'value' => true]);
            app(EditPresence::class)->touch(EditTargetKind::Product, $second->id, $other);
        });
        plwIn(1, function () use ($member, $second): void {
            Livewire::actingAs($member)->test(ProductIndex::class)->assertSeeHtml('data-row-held')->call('trash', $second->ulid);
            expect(Product::query()->whereKey($second->id)->exists())->toBeTrue();
        });
    });

    it('takes a slip back: a product moved to the Trash a moment ago returns as it was, a later one does not', function (): void {
        $member = plwMember();
        [$one, $two, $three] = [plwProduct('Đồ gá một'), plwProduct('Đồ gá hai'), plwProduct('Đồ gá ba')];
        app(Tenancy::class)->enter(1, fn () => Product::query()->update(['status' => 'published']));
        $words = __('catalog.err_plan_read_only');
        $list = fn () => Livewire::actingAs($member)->test(ProductIndex::class);
        $live = fn (): array => Product::query()->where('status', 'published')->orderBy('id')->pluck('ulid')->all();
        $all = [$one->ulid, $two->ulid, $three->ulid];

        plwIn(1, function () use ($list, $live, $all, $member): void {
            $list()->call('trash', $all[0])->call('undoLast');
            expect($live())->toBe($all);
            $list()->call('toggleSelect', [$all[1], $all[2]])->call('bulkTrash')->call('undoLast');
            expect($live())->toBe($all);
            Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $all[0]])
                ->call('trash')->assertSet('screen', 'trash')->call('undoLast')->assertSet('screen', 'form');
            expect($live())->toBe($all);
        });

        // the message is gone: «Khôi phục» in the Trash and in the editor bring a slip back as it was too,
        // since nobody could publish a draft again
        plwIn(1, function () use ($list, $live, $all, $member): void {
            $undone = __('catalog.ro_restored', ['count' => 1]);
            $list()->call('trash', $all[0]);
            $list()->call('setTab', 'trash')->call('restore', $all[0])->assertSet('toastMsg', $undone);
            expect($live())->toBe($all);
            $list()->call('toggleSelect', [$all[1], $all[2]])->call('bulkTrash');
            $list()->call('setTab', 'trash')->call('toggleSelect', [$all[1], $all[2]])->call('bulkRestore')->assertSet('toastMsg', __('catalog.ro_restored', ['count' => 2]));
            expect($live())->toBe($all);
            Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $all[0]])
                ->call('trash')->call('restore')->assertDispatched('bs-toast', text: __('catalog.ed.ro_restored'))->assertSet('status', 'published');
            expect($live())->toBe($all);
        });

        // one of the ticked products went there too long ago: the other comes back, that one stays ticked,
        // and alone it is refused in the plan's words
        plwIn(1, function () use ($list, $live, $all, $words): void {
            $list()->call('trash', $all[0]);
            $this->travel(PlanWrites::UNDO_MINUTES + 1)->minutes();
            $list()->call('trash', $all[1]);
            $list()->call('setTab', 'trash')->call('toggleSelect', [$all[0], $all[1]])->call('bulkRestore')
                ->assertSet('toastMsg', __('catalog.ro_restored', ['count' => 1]))->assertSet('selected', [$all[0]])
                ->call('bulkRestore')->assertSet('toastMsg', $words);
            expect($live())->toBe([$all[1], $all[2]]);
            Product::onlyTrashed()->update(['deleted_at' => null]);
            $this->travelBack();
        });

        plwIn(1, function () use ($list, $live, $all, $words, $member): void {
            $row = $list()->call('trash', $all[0]);
            $rows = $list()->call('toggleSelect', [$all[1]])->call('bulkTrash');
            $editor = Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $all[2]])->call('trash');
            $this->travel(PlanWrites::UNDO_MINUTES + 1)->minutes();
            $row->call('undoLast')->assertSet('toastMsg', $words);
            $rows->call('undoLast')->assertSet('toastMsg', $words);
            $editor->call('undoLast')->assertDispatched('bs-toast', text: $words)->assertSet('screen', 'trash');
            expect($live())->toBe([]);
        });
    });

    it('keeps what was typed when the editor\'s save is refused, and still lets the product go to the Trash', function (): void {
        $member = plwMember();
        $product = plwProduct();
        $before = plwStored();

        plwIn(1, function () use ($member, $product, $before): void {
            $words = __('catalog.err_plan_read_only');
            $open = fn () => Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid])->assertSet('screen', 'form')->set('name', 'Tên đang gõ');
            foreach (['save', 'publish', 'autosave'] as $button) {
                $open()->call($button)
                    ->assertOk()
                    ->assertDispatched('bs-toast', text: $words)
                    ->assertSet('name', 'Tên đang gõ')
                    ->assertSet('status', 'draft')
                    ->assertSet('saveFailed', true);
            }
            // a draft saving itself says it once
            $said = $open()->call('autosave')->assertDispatched('bs-toast');
            $said->call('autosave')->assertNotDispatched('bs-toast');
            expect(plwStored())->toBe($before);

            $binned = $open()->call('trash')->assertSet('screen', 'trash');
            $this->travel(PlanWrites::UNDO_MINUTES + 1)->minutes();
            $binned->call('restore')->assertDispatched('bs-toast', text: $words)->assertSet('screen', 'trash');
            expect(Product::onlyTrashed()->where('ulid', $product->ulid)->exists())->toBeTrue();
        });
    });

    it('writes nothing over another member\'s save once the plan takes no products, whichever answer the question gets', function (): void {
        [$member, $other] = [plwMember(), plwMember()];
        [$first, $second] = [plwProduct(), plwProduct()];

        plwIn(1, function () use ($member, $other, $first, $second): void {
            config(['tenancy.writes_by_plan' => false]);
            $asked = function (Product $product, string $name) use ($member, $other) {
                $mine = Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid]);
                Livewire::actingAs($other)->test(ProductEditor::class, ['ulid' => $product->ulid])->set('name', $name)->call('save')->assertHasNoErrors();
                $this->actingAs($member);
                $mine->set('name', 'Tên đang gõ')->call('save');
                expect($mine->get('stale'))->not->toBeNull();

                return $mine;
            };
            [$keeps, $takes] = [$asked($first, 'Tên mới'), $asked($second, 'Tên mới hơn')];
            config(['tenancy.writes_by_plan' => true]);
            $before = plwStored();

            $keeps->call('keepMine')->assertDispatched('bs-toast', text: __('catalog.err_plan_read_only'))->assertSet('name', 'Tên đang gõ');
            $takes->call('takeNewer')->assertSet('name', 'Tên mới hơn')->call('undoLast')->assertSet('name', 'Tên đang gõ');
            expect(plwStored())->toBe($before);
        });
    });

    it('says only the plan\'s sentence when a field is wrong too: no count of fields to fix', function (string $button): void {
        $member = plwMember();
        $product = plwProduct();

        plwIn(1, function () use ($member, $product, $button): void {
            $inEnglish = $button === 'publishDraft';
            if ($inEnglish) {
                SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
                app()->forgetScopedInstances();
                app(Tenancy::class)->enter(1, fn () => ProductTranslationDraft::query()->create(['product_id' => $product->id, 'locale' => 'en', 'name' => 'Fixture', 'slug' => 'fixture']));
            }
            app(Tenancy::class)->enter(1, function () use ($member, $product, $button, $inEnglish): void {
                $form = Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid, 'locale' => $inEnglish ? 'en' : 'vi'])->assertSet('screen', 'form');
                $form = $inEnglish
                    ? $form->assertSet('langDraft', true)->set('name', '!!!')->set('slug', '')->assertHasErrors('slug')
                    : $form->set('price', 'giá sai')->assertHasErrors('price');
                $toasts = array_values(array_filter($form->call($button)->effects['dispatches'] ?? [], static fn (array $event): bool => $event['name'] === 'bs-toast'));

                expect(array_column(array_column($toasts, 'params'), 'text'))->toBe([__('catalog.err_plan_read_only')]);
            });
        });
    })->with(['save', 'publish', 'publishDraft']);

    it('refuses to translate a product with AI before a word is sent or counted', function (): void {
        resetAiLedger();
        config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
        TextTranslationAgent::fake(static fn (string $prompt): array => ['translations' => array_map(static fn (string $text): string => 'EN: '.$text, json_decode($prompt, true))]);
        $member = plwMember();
        $product = plwProduct();
        app(Tenancy::class)->enter(1, function (): void {
            SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
            SiteFeature::query()->create(['feature_key' => 'ai.words_monthly', 'value' => 1000]);
        });
        $used = static fn (): int => (int) DB::table('ai_usage_monthly')->where('tenant_id', 1)->sum('words_used');
        $before = plwStored();

        plwIn(1, function () use ($member, $product, $used): void {
            $open = fn () => Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid]);
            $open()->call('aiTranslate', 'en')->assertDispatched('bs-toast', text: __('catalog.err_plan_read_only'));
            // the two the browser calls for an answer, not a page: the answer carries the same words
            foreach ([['aiTranslatePlan', ['en']], ['aiTranslatePart', 'en']] as [$call, $with]) {
                expect($open()->call($call, $with)->effects['returns'][0] ?? null)
                    ->toMatchArray(['ok' => false, 'message' => __('catalog.err_plan_read_only')], $call);
            }
            expect($used())->toBe(0);
        });
        TextTranslationAgent::assertNeverPrompted();
        expect(plwStored())->toBe($before);

        // the same call goes through once the website may write products, so it was the plan that stopped it
        app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'module.catalog', 'value' => true]));
        plwIn(1, function () use ($member, $product, $used): void {
            Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid])->call('aiTranslate', 'en');
            expect(ProductTranslationDraft::query()->where('product_id', $product->id)->where('locale', 'en')->exists())->toBeTrue()
                ->and($used())->toBeGreaterThan(0);
        });
        resetAiLedger();   // counted for the whole platform, so it would stay for the next test
    });

    it('opens no form for a new product', function (): void {
        $member = plwMember();

        plwIn(1, fn () => Livewire::actingAs($member)->test(ProductEditor::class)
            ->assertSet('screen', 'ronew')
            ->assertViewHas('supportMail', app(PlatformBrand::class)->supportEmail())
            ->assertSee(__('catalog.ro_title'))
            ->assertSee(__('catalog.ro_text'))
            ->assertDontSee('âng gói')
            ->assertDontSee(__('admin.ro_strip.cta'))
            ->assertDontSeeHtml('id="catalog-name"'));

        // the way to a higher plan is shown only while the platform invites to one, and only to who handles the payments; anyone else reads whom to ask
        app(UpgradeInvitation::class)->set(true);
        plwIn(1, fn () => Livewire::actingAs($member)->test(ProductEditor::class)->assertDontSee(__('admin.ro_strip.cta'))->assertDontSee(__('admin.pu.contact'))->assertDontSee(__('catalog.ro_text_up'))
            ->assertSeeText(__('catalog.ro_text').' Nhờ người quản lý thanh toán của website nâng gói để thêm hoặc sửa sản phẩm.'));
        $keeper = User::factory()->create();
        plwIn(1, fn () => grantRole($keeper, 'plw-keeper', ['catalog.view', 'catalog.manage', 'billing.manage', 'settings.manage']));
        app(TeamContext::class)->forget();
        $keeper = $keeper->fresh();
        plwIn(1, fn () => Livewire::actingAs($keeper)->test(ProductEditor::class)->assertSee(__('admin.pu.contact'))->assertSee(__('catalog.ro_text_up'))->assertDontSeeHtml('data-plan-lock-ask'));
        plwIn(1, fn () => Livewire::actingAs($keeper)->test(ProductIndex::class)->assertSee(__('admin.ro_strip.cta'))->assertSee(__('catalog.ro_text_up'))->assertSee(__('catalog.ro_empty_text_up')));
        plwIn(1, fn () => Livewire::actingAs($member)->test(ProductIndex::class)->assertDontSee(__('admin.ro_strip.cta'))->assertDontSee(__('catalog.ro_text_up'))->assertSee(__('admin.plan_lock.ask')));
        // the strip over a stored product says the same
        $product = plwProduct();
        plwIn(1, fn () => Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid])
            ->assertSeeHtml('data-read-only-strip')->assertSee(__('catalog.ro_text'))->assertDontSee(__('admin.ro_strip.cta'))->assertDontSee(__('catalog.ro_text_up'))
            ->assertSeeHtml('<span data-plan-lock-ask>'.__('catalog.ro_ask').'</span>'));
    });

    it('shows the list to read: the strip, no control that writes, the move to the Trash kept', function (): void {
        $member = plwMember();
        $product = plwProduct();

        plwIn(1, function () use ($member, $product): void {
            Livewire::actingAs($member)->test(ProductIndex::class)
                ->assertSeeHtml('data-read-only-strip')
                ->assertSee(__('catalog.ro_title'))
                ->assertDontSeeHtml(route('admin.catalog.create'))
                ->assertDontSeeHtml('$wire.setStatus(')
                ->assertDontSeeHtml('toggleFlag(')
                ->assertDontSeeHtml("openCategory('")
                ->assertDontSeeHtml('class="list-path list-slug-btn')
                ->assertDontSeeHtml('data-name="Đồ gá"')
                ->assertSeeHtml("trash('{$product->ulid}')")
                ->assertSee(__('catalog.ro_menu_trash_hint'))
                ->call('toggleSelect', [$product->ulid])
                ->assertDontSeeHtml('$wire.bulkPublish()')
                ->assertDontSeeHtml('$wire.openCategory()')
                ->assertSeeHtml('$wire.bulkTrash()')
                ->call('bulkTrash')
                ->assertSet('toastMsg', __('catalog.toast_trashed', ['name' => 'Đồ gá']).' '.__('catalog.ro_trashed_late'));
        });
    });

    it('leads to the preview of a published product, not to its page the plan took off the website', function (): void {
        $member = plwMember();
        $product = plwProduct('Đồ gá đã đăng', 'published');
        $list = fn () => plwIn(1, fn () => Livewire::actingAs($member)->test(ProductIndex::class));
        $form = fn () => plwIn(1, fn () => Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid]));
        $preview = route('admin.catalog.preview', ['ulid' => $product->ulid]);
        // the address in its field: a link as drawn, and as the browser decides again
        $linked = static function (string $html): bool {
            expect(preg_match('#<a x-show="open"[^>]*>#', $html, $tag))->toBe(1)
                ->and($html)->toContain('return this.opens && this.live !== null');

            return ! str_contains($tag[0], 'style="display: none"');
        };

        $list()->assertSeeHtml($preview)->assertDontSee(__('catalog.view_on_site'));
        $form()->assertViewHas('publicUrl', fn (mixed $value): bool => $value === null)->assertDontSee(__('catalog.view_on_site'))->assertSeeHtml('data-opens="0"');
        expect($linked($form()->html()))->toBeFalse();

        config(['tenancy.writes_by_plan' => false]);
        $list()->assertDontSeeHtml($preview)->assertSee(__('catalog.view_on_site'));
        $form()->assertViewHas('publicUrl', fn (?string $url): bool => $url !== null)->assertSee(__('catalog.view_on_site'))->assertSeeHtml('data-opens="1"');
        expect($linked($form()->html()))->toBeTrue();
    });

    it('says in an empty list that the plan takes no new product', function (): void {
        $member = plwMember();

        plwIn(1, fn () => Livewire::actingAs($member)->test(ProductIndex::class)
            ->assertSeeHtml('data-read-only-strip')
            ->assertSee(__('catalog.ro_empty_text'))
            ->assertDontSee(__('catalog.empty_add_first')));
    });

    it('offers «Khôi phục» in the Trash for the slips only', function (): void {
        $member = plwMember();
        [$late, $slip] = [plwProduct('Đồ gá cũ'), plwProduct('Đồ gá vừa bỏ')];
        app(Tenancy::class)->enter(1, fn () => $late->delete());
        $this->travel(PlanWrites::UNDO_MINUTES + 1)->minutes();
        app(Tenancy::class)->enter(1, fn () => $slip->delete());

        plwIn(1, function () use ($member, $late, $slip): void {
            Livewire::actingAs($member)->test(ProductIndex::class)->call('setTab', 'trash')
                ->assertSee(__('catalog.ro_trash_late'))
                ->assertSeeHtml("restore('{$slip->ulid}')")
                ->assertDontSeeHtml("restore('{$late->ulid}')")
                ->assertSeeHtml("forceDelete('{$late->ulid}')")
                ->call('toggleSelect', [$late->ulid, $slip->ulid])
                ->assertSee(__('catalog.bulk_label_n', ['label' => __('catalog.bulk_restore'), 'count' => 1]))
                ->assertSee(__('catalog.ro_trash_restore_title'));
            Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $slip->ulid])
                ->assertSee(__('catalog.ed.ro_trash_fresh'))->assertSeeHtml('wire:click="restore"');
            Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $late->ulid])
                ->assertSee(__('catalog.ed.ro_trash_late'))->assertDontSeeHtml('wire:click="restore"');
        });
    });

    it('opens the editor to read: the strip, nothing to save or translate, the preview and the Trash kept', function (): void {
        $member = plwMember();
        $product = plwProduct();

        plwIn(1, function () use ($member, $product): void {
            Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid])
                ->assertSet('canEdit', false)->assertSet('mayTrash', true)->assertSet('aiBar', [])
                ->assertViewHas('actions', fn (array $actions): bool => $actions['primary'] === null && $actions['secondary'] === null)
                ->assertViewHas('frame', fn (array $frame): bool => $frame['preview']['url'] !== null && $frame['trash'] !== null)
                ->assertSeeHtml('data-read-only-strip')
                ->assertDontSeeHtml('data-state="readonly"')
                ->assertSee(__('catalog.ro_menu_trash_hint'));
        });
    });

    it('draws the screens as before while the plans decide nothing, or give products', function (bool $enforced): void {
        config(['tenancy.writes_by_plan' => $enforced]);
        if ($enforced) {
            app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'module.catalog', 'value' => true]));
        }
        $member = plwMember();
        $product = plwProduct();

        plwIn(1, function () use ($member, $product): void {
            Livewire::actingAs($member)->test(ProductIndex::class)
                ->assertDontSeeHtml('data-read-only-strip')
                ->assertSeeHtml(route('admin.catalog.create'))
                ->assertSeeHtml('toggleFlag(')
                ->assertSeeHtml('data-name="Đồ gá"');
            Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid])
                ->assertSet('canEdit', true)
                ->assertDontSeeHtml('data-read-only-strip');
        });
    })->with(['off' => [false], 'given' => [true]]);

    it('still takes a product down at its end time, and deletes one for good', function (): void {
        $product = plwProduct(status: 'published');
        app(Tenancy::class)->enter(1, fn () => $product->forceFill(['expires_at' => now()->subMinute()])->save());

        plwIn(1, function () use ($product): void {
            expect(app(UnpublishExpiredProduct::class)->handle($product->fresh()))->toBeTrue()
                ->and($product->fresh()->status)->not->toBe('published');
            $product->fresh()->delete();
            expect(app(ForceDeleteProducts::class)->handle(Product::onlyTrashed()->get()))->toBe(1);
        });
    });

    it('takes every write again when the website is given products of its own', function (): void {
        $member = plwMember();
        $product = plwProduct();
        app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'module.catalog', 'value' => true]));

        plwIn(1, function () use ($member, $product): void {
            Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid])
                ->set('name', 'Tên mới')->call('save')->assertHasNoErrors();
            expect($product->fresh()->translationFor('vi')?->name)->toBe('Tên mới');
        });
    });
});

describe('the number of pages', function (): void {
    beforeEach(function (): void {
        plwPlan(1, ['site.pages_max' => PLW_PAGES]);
    });

    it('takes a new page up to the plan\'s number, the Trash counted, and refuses the next on every road', function (int $held, bool $refused): void {
        $member = plwMember();
        $source = app(Tenancy::class)->enter(1, function () use ($held): Entry {
            $pages = array_map(fn (): Entry => plwPage(), range(1, $held));
            end($pages)->delete();

            return $pages[0];
        });
        $words = $refused ? plwPagesFull() : null;

        // the editor's first save: what was typed stays
        plwIn(1, function () use ($member, $words): void {
            DB::beginTransaction();
            $editor = Livewire::actingAs($member)->test(EntryEditor::class)->set('title', 'Trang mới')->call('save')->assertSet('title', 'Trang mới');
            expect($editor->errors()->first('workflow') ?: null)->toBe($words);
            DB::rollBack();
        });
        // a copy
        expect(plwRefusal(fn () => plwIn(1, function () use ($source, $member): void {
            DB::transaction(function () use ($source, $member): void {
                app(DuplicateEntry::class)->handle($source, $member);
                Entry::query()->orderByDesc('id')->firstOrFail()->forceDelete();
            });
        })))->toBe($words);
        // the action other callers use
        expect(plwRefusal(fn () => plwIn(1, fn () => app(CreateEntryDraft::class)->handle(new EntryDraftData(type: 'page', locale: 'vi', title: 'Trang từ nơi khác'), $member))))->toBe($words)
            ->and(plwEntries())->toBe($refused ? $held : $held + 1);
    })->with(['one below' => [PLW_PAGES - 1, false], 'at the number' => [PLW_PAGES, true], 'past it' => [PLW_PAGES + 2, true]]);

    it('never counts a post, a legal text, the Home page or the contact page', function (): void {
        expect([ContactPageSetting::GROUP, ContactPageSetting::KEY])->toBe(['catalog', 'contact_page']);
        plwIn(1, function (): void {
            foreach (range(1, PLW_PAGES - 1) as $n) {
                plwPage();
            }
            Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
            plwPage(PageKind::Legal);
            $home = plwPage(PageKind::Home);
            DB::table('routes')->insert(['site_id' => 1, 'locale' => 'vi', 'path' => '/', 'entry_id' => $home->id, 'created_at' => now(), 'updated_at' => now()]);
            $contact = plwPage(PageKind::Contact);
            SiteSetting::query()->create(['group_name' => 'catalog', 'key' => 'contact_page', 'value' => ['entry' => $contact->ulid]]);
            expect(app(PageCap::class)->refusal())->toBeNull();

            // a page only labelled «Trang chủ» or «Liên hệ» is one more page like any other
            plwPage(PageKind::Contact);
            expect(app(PageCap::class)->refusal())->toBe(plwPagesFull())
                ->and(app(PageCap::class)->refusal(PageKind::Contact))->toBe(plwPagesFull())
                ->and(app(PageCap::class)->refusal(PageKind::Legal))->toBeNull();
        });
    });

    it('leaves out one Home page only, the one at «/» in the default language', function (): void {
        plwIn(1, function (): void {
            SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
            $at = static fn (Entry $page, string $locale): bool => DB::table('routes')->insert(['site_id' => 1, 'locale' => $locale, 'path' => '/', 'entry_id' => $page->id, 'created_at' => now(), 'updated_at' => now()]);
            $at(plwPage(PageKind::Home), 'vi');
            foreach (range(1, PLW_PAGES - 1) as $n) {
                plwPage();
            }
            expect(app(PageCap::class)->refusal())->toBeNull();

            // another page holding «/» in English stays a page of the website's own
            $other = plwPage();
            $at($other, 'en');
            expect(app(PageCap::class)->refusal())->toBe(plwPagesFull());
        });
    });

    it('leaves out a set number of legal texts, and counts the ones past it like other pages', function (): void {
        $member = plwMember();
        plwIn(1, function () use ($member): void {
            $legal = array_map(fn (): Entry => plwPage(PageKind::Legal), range(1, PageCap::LEGAL_FREE));
            foreach (range(1, PLW_PAGES - 1) as $n) {
                plwPage();
            }
            $cap = app(PageCap::class);
            // one place left: a legal text past the free ones takes it like any page
            expect($cap->refusal())->toBeNull()->and($cap->refusal(PageKind::Legal))->toBeNull();
            $legal[] = plwPage(PageKind::Legal);
            expect($cap->refusal())->toBe(plwPagesFull())->and($cap->refusal(PageKind::Legal))->toBe(plwPagesFull());
            Livewire::actingAs($member)->test(EntryEditor::class)->set('title', 'Điều khoản')->set('pageKind', 'legal')->call('save')
                ->assertHasErrors('workflow')->assertSee(plwPagesFull());

            // one that counts already keeps its place as another kind; a free one would need a place of its own
            expect($cap->refusalOfKind($legal[0], null))->toBeNull();
            $legal[10]->forceDelete();
            plwPage();
            expect($cap->refusalOfKind($legal[0], null))->toBe(plwPagesFull())->and($cap->refusal(PageKind::Legal))->toBe(plwPagesFull());
        });
    });

    it('sees a legal text past the free ones even when the number of pages is 0', function (): void {
        app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'site.pages_max', 'value' => 0]));
        plwIn(1, function (): void {
            $legal = array_map(fn (): Entry => plwPage(PageKind::Legal), range(1, PageCap::LEGAL_FREE));
            expect(app(PageCap::class)->refusalOfKind($legal[0], null))->toBe(plwPagesFull(0));
            // eleven: one of them counts already, and keeps its place as another kind
            plwPage(PageKind::Legal);
            expect(app(PageCap::class)->refusalOfKind($legal[0], null))->toBeNull()
                ->and(app(PageCap::class)->staysLegal($legal[0], null))->toBeFalse()
                ->and(app(PageCap::class)->refusal())->toBe(plwPagesFull(0));
        });
    });

    it('lets the Home page and the contact page take another label at the number, counted in one statement', function (): void {
        plwIn(1, function (): void {
            $home = plwPage(PageKind::Legal);
            DB::table('routes')->insert(['site_id' => 1, 'locale' => 'vi', 'path' => '/', 'entry_id' => $home->id, 'created_at' => now(), 'updated_at' => now()]);
            $contact = plwPage(PageKind::Legal);
            SiteSetting::query()->create(['group_name' => 'catalog', 'key' => 'contact_page', 'value' => ['entry' => $contact->ulid]]);
            $text = plwPage(PageKind::Legal);
            foreach (range(1, PLW_PAGES) as $n) {
                plwPage();
            }
            $cap = app(PageCap::class);
            expect($cap->refusalOfKind($text, null))->toBe(plwPagesFull());
            $asked = [];
            DB::listen(function ($query) use (&$asked): void {
                $asked[] = $query->sql;
            });
            expect($cap->refusalOfKind($home, PageKind::Home))->toBeNull()
                ->and($cap->refusalOfKind($contact, PageKind::Contact))->toBeNull()
                ->and($cap->staysLegal($home, null))->toBeFalse()
                ->and(array_filter($asked, static fn (string $sql): bool => str_contains($sql, 'count(*)')))->toHaveCount(3);
        });
    });

    it('still takes a new post and a new legal text at the number, and saves the pages it has', function (): void {
        $member = plwMember();
        plwIn(1, function () use ($member): void {
            $pages = array_map(fn (): Entry => plwPage(), range(1, PLW_PAGES + 1));
            $news = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
            $news->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
            app(CreateEntryDraft::class)->handle(new EntryDraftData(type: 'post', locale: 'vi', title: 'Bài mới', categoryUlid: $news->ulid), $member);
            Livewire::actingAs($member)->test(EntryEditor::class)->set('title', 'Điều khoản')->set('pageKind', 'legal')->call('save')->assertHasNoErrors();
            Livewire::actingAs($member)->test(EntryEditor::class, ['ulid' => $pages[0]->ulid])->set('title', 'Tên đã sửa')->call('save')->assertHasNoErrors();
            expect($pages[0]->fresh()->translationFor('vi')?->title)->toBe('Tên đã sửa');
        });
        expect(plwEntries())->toBe(PLW_PAGES + 3);
    });

    it('says the plan\'s number when a bulk copy runs out of room', function (): void {
        $member = plwMember();
        plwIn(1, function () use ($member): void {
            $ulids = array_map(fn (): string => plwPage()->ulid, range(1, PLW_PAGES - 1));
            Livewire::actingAs($member)->test(EntryIndex::class)
                ->set('selected', $ulids)
                ->call('bulkDuplicate')
                ->assertDispatched('bs-toast', text: __('entries.bulk_duplicated', ['count' => 1]).' '.plwPagesFull());
        });
        expect(plwEntries())->toBe(PLW_PAGES);
    });

    it('counts a legal text made an ordinary page as a new page: in the editor, in a version put back, in a held change', function (): void {
        $member = plwMember();
        plwIn(1, function () use ($member): void {
            $page = plwPage(PageKind::About);
            app(RecordEntryRevision::class)->forLocale($page, $page->translationFor('vi'), RevisionKind::Edit, $member);
            $version = EntryRevision::query()->where('entry_id', $page->id)->orderByDesc('id')->firstOrFail();
            $page->forceFill(['page_kind' => PageKind::Legal, 'template_override' => PageKind::templateOf(PageKind::Legal)])->save();
            app(PublishEntry::class)->handle($page->fresh(), 'vi', $member);
            foreach (range(1, PLW_PAGES) as $n) {
                plwPage();
            }

            // the editor: refused in words, the pick and the text kept on the form
            $draft = plwPage(PageKind::Legal);
            Livewire::actingAs($member)->test(EntryEditor::class, ['ulid' => $draft->ulid])
                ->set('title', 'Tên đang gõ')->set('pageKind', 'about')->call('save')
                ->assertHasErrors(['workflow' => plwPagesFull()])
                ->assertSet('title', 'Tên đang gõ')->assertSet('pageKind', 'about');
            expect($draft->fresh()->page_kind)->toBe(PageKind::Legal)
                ->and($draft->fresh()->translationFor('vi')?->title)->toBe('Trang');

            // a version put back
            expect(plwRefusal(fn () => app(RestoreEntryRevision::class)->handle($version->fresh(), $member)))->toBe(plwPagesFull())
                ->and($page->fresh()->page_kind)->toBe(PageKind::Legal);
        });

        // a change held back, applied by a person
        $writer = User::factory()->create();
        app(Tenancy::class)->enter(1, fn () => grantRole($writer, 'plw-writer', ['entries.view', 'entries.edit.any']));
        app(TeamContext::class)->forget();
        plwIn(1, function () use ($writer, $member): void {
            $live = Entry::query()->where('status', 'published')->firstOrFail();
            Livewire::actingAs($writer->fresh())->test(EntryEditor::class, ['ulid' => $live->ulid])
                ->set('title', 'Tên chờ duyệt')->set('pageKind', 'about')->call('save')->assertHasNoErrors();
            $change = EntryDraft::query()->where('entry_id', $live->id)->firstOrFail();
            expect(plwRefusal(fn () => app(ApplyEntryDraft::class)->handle($live->fresh(), $member, $change->version())))->toBe(plwPagesFull());
            Livewire::actingAs($member)->test(EntryEditor::class, ['ulid' => $live->ulid])
                ->call('askApplyChange')->call('applyChange')->assertHasErrors(['workflow' => plwPagesFull()]);
            expect(EntryDraft::query()->where('entry_id', $live->id)->exists())->toBeTrue();

            // content leaving the website takes the held words with it, and stays the legal text it is
            DB::transaction(function () use ($live, $member): void {
                $live->forceFill(['status' => 'draft'])->save();
                app(EntryDraftFolder::class)->fold($live->fresh(), $member);
            });
            $folded = $live->fresh();
            expect($folded->page_kind)->toBe(PageKind::Legal)
                ->and($folded->template_override)->toBe(PageKind::templateOf(PageKind::Legal))
                ->and($folded->translationFor('vi')?->title)->toBe('Tên chờ duyệt')
                // the kind left out is named, as a language left out is
                ->and(AuditLog::query()->where('action', EntryDraftAudit::FOLDED)->sole()->meta)
                ->toMatchArray(['locales' => ['vi'], 'skipped_locales' => [], 'skipped_page_kind' => 'about']);
        });
    });

    it('starts a new website with all the pages of the smallest plan left', function (): void {
        $site = app(ProvisionSite::class)->handle(new ProvisionSiteData(
            tenantName: 'Demo', siteName: 'Demo', hostname: 'demo.platform.test',
            ownerEmail: 'owner@demo.test', ownerName: 'Demo Owner',
            ownerPassword: 'a-strong-password', locales: ['vi'], modules: ['cms', 'media'],
        ));
        plwPlan($site->id, ['site.pages_max' => 1]);
        expect(plwEntries($site->id))->toBeGreaterThan(1);

        plwIn($site->id, function (): void {
            expect(app(PageCap::class)->refusal())->toBeNull();
            plwPage();
            expect(app(PageCap::class)->refusal())->toBe(plwPagesFull(1));
        });
    });
});

describe('a content pack', function (): void {
    beforeEach(function (): void {
        StorefrontCards::reset();
        StorefrontCards::pinMediaConfig();
        $this->packFolder = ContentPacks::use();
        $this->packSite = ContentPacks::site();
    });

    afterEach(fn () => ContentPacks::cleanup());

    it('is refused whole, in the plan\'s words, when it adds a page, a product or a post the plan does not take', function (array $grants, Closure $words): void {
        plwPlan($this->packSite, $grants + PLW_SECTIONS);
        $stored = static fn (): array => array_map(
            static fn (string $table): array => DB::connection('pgsql_admin')->table($table)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
            ['entries', 'entry_translations', 'products', 'product_translations', 'taxonomies', 'routes', 'site_settings'],
        );
        if (is_int($grants['site.pages_max'] ?? null) && $grants['site.pages_max'] < FeatureRegistry::LIMIT_MAX) {
            plwIn($this->packSite, fn (): Entry => plwPage());   // the one page of its own
        }
        $before = $stored();
        app()->forgetScopedInstances();

        [$exit, $output] = ContentPacks::load();

        expect($exit)->toBe(1)
            ->and($output)->toContain('rolled back; nothing was changed')->toContain($words())
            ->and($stored())->toEqual($before);
    })->with([
        'a page past the number' => [['module.catalog' => true, 'site.pages_max' => 1], fn (): string => plwPagesFull(1)],
        'a product' => [['module.catalog' => false, 'site.pages_max' => FeatureRegistry::LIMIT_MAX], fn (): string => __('catalog.err_plan_read_only')],
        'a post in a section' => [['module.catalog' => true, 'site.pages_max' => FeatureRegistry::LIMIT_MAX, 'sections.news' => false], fn (): string => __('entries.err_plan_section_read_only', ['section' => 'Tin tức'])],
    ]);

    it('judges a category by where it stands after the load moved it, whatever was read of it before', function (): void {
        plwPlan($this->packSite, ['module.catalog' => true, 'site.pages_max' => FeatureRegistry::LIMIT_MAX] + PLW_SECTIONS);
        $child = static fn (string $parent): array => ['key' => $parent.'/bao-tri', 'parent' => $parent, 'name' => ['vi' => 'Bảo trì']];
        // posts under their category's address, so a new address of a category reads the section of the posts under it
        plwIn($this->packSite, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'permalinks', 'key' => 'posts'], ['value' => ['pattern' => 'category']]));
        ContentPacks::edit($this->packFolder, 'taxonomies.json', fn (array $data): array => ['items' => [...$data['items'], $child('tax:post_cat/dich-vu')]] + $data);
        app()->forgetScopedInstances();
        [$exit, $output] = ContentPacks::load();
        expect($exit)->toBe(0, $output);
        plwIn($this->packSite, function (): void {
            $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now()->subDay()]);
            $post->translations()->create(['locale' => 'vi', 'title' => 'Bài', 'slug' => 'bai-bao-tri', 'status' => 'published', 'body' => ['blocks' => []]]);
            $post->assignCategories([Cast::int(TaxonomyTranslation::query()->where('slug', 'bao-tri')->value('taxonomy_id'))]);
            app(RouteSync::class)->sync($post->fresh(), 'vi', 'bai-bao-tri');
            SiteFeature::query()->create(['feature_key' => 'sections.news', 'value' => false]);
        });

        // «Dịch vụ» gets a new address: the load reads the section of the posts under it, so of «Bảo trì» too. A pack's
        // category is matched under the parent its key names, so the move itself is added to the Applier's plan line.
        ContentPacks::edit($this->packFolder, 'taxonomies.json', fn (array $data): array => ['items' => array_map(static fn (array $item): array => match ($item['key']) {
            'tax:post_cat/dich-vu' => ['key' => 'tax:post_cat/giai-phap', 'was' => ['dich-vu']] + $item,
            'tax:post_cat/dich-vu/bao-tri' => $child('tax:post_cat/giai-phap'),
            default => $item,
        }, $data['items'])] + $data);
        ContentPacks::edit($this->packFolder, 'posts.json', fn (array $data): array => ['items' => array_map(
            static fn (array $item): array => ['categories' => array_map(static fn (string $key): string => str_replace('tax:post_cat/dich-vu', 'tax:post_cat/giai-phap', $key), $item['categories'])] + $item,
            $data['items'],
        )] + $data);

        expect(fn () => plwIn($this->packSite, fn () => DB::transaction(function (): void {
            $planner = app(Planner::class);
            $plan = $planner->plan(app(PackReader::class)->read('demo-co'), (string) Site::query()->value('ulid'), 'Demo', ContentPacks::HOST);
            $items = array_map(static fn (PlanItem $planned): PlanItem => $planned->item->key !== 'tax:post_cat/giai-phap/bao-tri' ? $planned
                : new PlanItem($planned->item, PlanItem::UPDATE, $planned->current, ['parent' => 'tax:post_cat/tin-tuc'] + $planned->desired, null, $planned->recordId), $plan->items);
            app(Applier::class)->apply(new Plan($plan->pack, $plan->siteUlid, $plan->siteName, $plan->host, $items, [], [], [], $plan->ledger, $plan->media), $planner);
        })))->toThrow(SectionReadOnlyException::class, __('entries.err_plan_section_read_only', ['section' => 'Tin tức']));
    });

    it('makes a trashed post again where the pack puts it, though it was trashed from a section the plan does not give', function (): void {
        plwPlan($this->packSite, ['module.catalog' => true, 'site.pages_max' => FeatureRegistry::LIMIT_MAX] + PLW_SECTIONS);
        app()->forgetScopedInstances();
        [$exit, $output] = ContentPacks::load();
        expect($exit)->toBe(0, $output);
        $category = fn (string $slug): int => Cast::int(TaxonomyTranslation::query()->where('slug', $slug)->value('taxonomy_id'));
        $post = plwIn($this->packSite, function () use ($category): Entry {
            $post = Entry::query()->whereHas('translations', fn ($query) => $query->where('slug', 'thiet-ke-mau'))->firstOrFail();
            $post->assignCategories([$category('tin-tuc')]);
            $post->delete();
            SiteFeature::query()->create(['feature_key' => 'sections.news', 'value' => false]);

            return $post;
        });
        $this->travel(PlanWrites::UNDO_MINUTES + 1)->minutes();
        app()->forgetScopedInstances();

        [$exit, $output] = ContentPacks::load('demo-co', ['post:thiet-ke-mau']);

        expect($exit)->toBe(0, $output);
        plwIn($this->packSite, fn () => expect($post->fresh()->trashed())->toBeFalse()
            ->and($post->fresh()->taxonomies()->pluck('taxonomies.id')->all())->toBe([$category('dich-vu')]));
    });

    it('is refused whole when it files a post trashed a moment ago under a section the plan does not give', function (): void {
        plwPlan($this->packSite, ['module.catalog' => true, 'site.pages_max' => FeatureRegistry::LIMIT_MAX] + PLW_SECTIONS);
        app()->forgetScopedInstances();
        [$exit, $output] = ContentPacks::load();
        expect($exit)->toBe(0, $output);
        $post = plwIn($this->packSite, function (): Entry {
            $post = Entry::query()->whereHas('translations', fn ($query) => $query->where('slug', 'giai-thuong-mau'))->firstOrFail();
            $post->delete();
            SiteFeature::query()->create(['feature_key' => 'sections.news', 'value' => false]);

            return $post;
        });
        app()->forgetScopedInstances();

        [$exit, $output] = ContentPacks::load('demo-co', ['post:giai-thuong-mau']);

        expect($exit)->toBe(1)->and($output)->toContain('rolled back; nothing was changed')
            ->and($output)->toContain(__('entries.err_plan_section_read_only', ['section' => 'Tin tức']))
            ->and(plwIn($this->packSite, fn (): bool => $post->fresh()->trashed()))->toBeTrue();
    });

    it('loads in a plan that takes them all', function (): void {
        plwPlan($this->packSite, ['module.catalog' => true, 'site.pages_max' => FeatureRegistry::LIMIT_MAX] + PLW_SECTIONS);
        app()->forgetScopedInstances();

        [$exit, $output] = ContentPacks::load();
        expect($exit)->toBe(0, $output);
    });
});
