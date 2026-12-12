<?php

use App\Modules\Admin\Http\Controllers\QuickSearchController;
use App\Modules\Admin\Navigation\SettingsMenu;
use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\SearchContext;
use App\Modules\Admin\Support\Search\SearchGroup;
use App\Modules\Admin\Support\Search\SearchHit;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\ContentSection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The admin top-bar search (AdminSearch and its sources, the quick JSON route): what each group finds,
 * accents and case aside; that every group asks the member's right and the site's module; that a site
 * never sees another's rows; the Trash; the bounded counts; the keyset of «Xem thêm»; the route's guards
 * and its query budget.
 */

/** Every right the search groups ask for. */
const ADMIN_FIND_RIGHTS = ['entries.view', 'entries.edit.any', 'catalog.view', 'users.manage', 'settings.manage'];

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $rows = [];
    foreach ([1, 2] as $site) {
        foreach (['catalog', 'users', 'settings'] as $module) {
            $rows[] = ['site_id' => $site, 'module_key' => $module, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()];
        }
    }
    DB::connection('pgsql_admin')->table('site_modules')->insertOrIgnore($rows);
});

/**
 * The site's Pages section and a news section on its own category; returns the category. Call inside the site.
 */
function adminFindSections(): Taxonomy
{
    ContentSection::query()->create(['key' => 'pages', 'label' => 'Trang', 'entry_type' => 'page', 'permission_prefix' => 'entries', 'sort_order' => 0]);
    $news = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $news->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
    ContentSection::query()->create(['key' => 'tin-tuc', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $news->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);

    return $news;
}

/** A page or post of the current site with a Vietnamese title (a post filed under $category). */
function adminFindEntry(string $title, string $status = 'draft', ?User $author = null, ?Taxonomy $category = null, string $type = 'page'): Entry
{
    $entry = Entry::query()->create(['type' => $category === null ? $type : 'post', 'status' => $status, 'author_id' => $author?->id]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => Str::slug($title).'-'.$entry->id, 'status' => in_array($status, ['draft', 'pending', 'published', 'archived'], true) ? $status : 'draft', 'body' => ['blocks' => []]]);
    if ($category !== null) {
        $entry->taxonomies()->attach($category->id, ['site_id' => $entry->site_id, 'position' => 0]);
    }

    return $entry;
}

function adminFindProduct(string $name, ?string $sku = null, string $status = 'published'): Product
{
    $product = Product::query()->create(['status' => $status, 'sku' => $sku]);
    $product->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => 'sp-'.$product->id]);

    return $product;
}

/** A member of $site holding $permissions (a role of their own). */
function adminFindMember(int $site, array $permissions, string $name = 'Người dùng'): User
{
    $user = User::factory()->create(['name' => $name]);
    app(Tenancy::class)->enter($site, function () use ($user, $permissions): void {
        grantRole($user, 'r'.Str::lower(Str::random(8)), $permissions);
    });

    return $user->fresh() ?? $user;
}

/**
 * The results page's groups for $user on $site, as key => titles.
 *
 * @return array<string, list<string>>
 */
function adminFindOverview(int $site, User $user, string $q, ?string $locale = null): array
{
    test()->actingAs($user);

    return app(Tenancy::class)->enter($site, function () use ($user, $q, $locale): array {
        $out = [];
        foreach (app(AdminSearch::class)->overview(SearchQuery::from($q, $locale), $user) as $group) {
            $out[$group->key] = array_map(static fn (SearchHit $hit): string => $hit->title, $group->hits);
        }

        return $out;
    });
}

/** @return array<string, SearchGroup> */
function adminFindGroups(int $site, User $user, string $q): array
{
    test()->actingAs($user);

    return app(Tenancy::class)->enter($site, function () use ($user, $q): array {
        $out = [];
        foreach (app(AdminSearch::class)->overview(SearchQuery::from($q), $user) as $group) {
            $out[$group->key] = $group;
        }

        return $out;
    });
}

function adminFindMore(int $site, User $user, string $q, string $group, ?string $after): ?SearchGroup
{
    test()->actingAs($user);

    return app(Tenancy::class)->enter($site, fn (): ?SearchGroup => app(AdminSearch::class)->more(SearchQuery::from($q), $user, $group, $after));
}

it('finds pages, posts, products, members, screens and settings, each in its group', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS, 'Quản trị');
    adminFindMember(1, ['entries.view'], 'Thu Khuôn Hà');
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $news = adminFindSections();
        adminFindEntry('Khuôn mẫu chính xác', 'published', $admin);
        adminFindEntry('Gia công khuôn mẫu', 'draft', $admin, $news);
        adminFindEntry('Giới thiệu công ty', 'published', $admin);
        adminFindProduct('Khuôn mẫu ép nhựa', 'AB-270E5');
    });

    $found = adminFindOverview(1, $admin, 'khuôn');
    expect($found)->toHaveKeys(['type:pages', 'type:tin-tuc', 'products', 'members'])
        ->and($found['type:pages'])->toBe(['Khuôn mẫu chính xác'])
        ->and($found['type:tin-tuc'])->toBe(['Gia công khuôn mẫu'])
        ->and($found['products'])->toBe(['Khuôn mẫu ép nhựa'])
        ->and($found['members'])->toBe(['Thu Khuôn Hà']);

    // a screen of the menu and a settings section, matched on their names (and a section's description)
    test()->actingAs($admin);
    $section = app(Tenancy::class)->enter(1, fn (): array => SettingsMenu::sections()[0]);
    expect(adminFindOverview(1, $admin, $section['label'])['settings'] ?? [])->toContain($section['label'])
        ->and(adminFindOverview(1, $admin, (string) __('admin.catalog'))['screens'] ?? [])->toContain(__('admin.catalog').' · '.__('admin.list'));
});

it('matches word starts in any order, accents and case aside, and the endings of a product code', function (string $q, array $pages, array $products): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        adminFindSections();
        adminFindEntry('Khuôn Mẫu Chính Xác', 'draft', $admin);
        adminFindEntry('Mẫu nhà xưởng', 'draft', $admin);
        adminFindProduct('Vòng bi chịu nhiệt', 'AB-270E5');
    });

    $found = adminFindOverview(1, $admin, $q);
    expect($found['type:pages'] ?? [])->toEqualCanonicalizing($pages)
        ->and($found['products'] ?? [])->toBe($products);
})->with([
    'no accents' => ['khuon mau', ['Khuôn Mẫu Chính Xác'], []],
    'upper case, any order' => ['MẪU KHUÔN', ['Khuôn Mẫu Chính Xác'], []],
    'word starts' => ['kh ma', ['Khuôn Mẫu Chính Xác'], []],
    'one word, two items' => ['mau', ['Khuôn Mẫu Chính Xác', 'Mẫu nhà xưởng'], []],
    'a code ending' => ['270e', [], ['Vòng bi chịu nhiệt']],
    'a name' => ['vong bi', [], ['Vòng bi chịu nhiệt']],
    'a word inside, not a start' => ['huon', [], []],
]);

it('finds a post through its category name, without the words in its title', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $news = adminFindSections();
        $jobs = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $news->id, 'position' => 0]);
        $jobs->translations()->create(['locale' => 'vi', 'name' => 'Tuyển dụng', 'slug' => 'tuyen-dung']);
        adminFindEntry('Kỹ sư cơ khí', 'published', $admin, $jobs);
    });

    expect(adminFindOverview(1, $admin, 'tuyen dung')['type:tin-tuc'] ?? [])->toBe(['Kỹ sư cơ khí']);
});

it('finds every status but the Trash, for pages, posts and products', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        adminFindSections();
        foreach (['draft', 'scheduled', 'pending', 'private', 'published', 'archived'] as $status) {
            adminFindEntry("Bơm {$status}", $status, $admin);
        }
        adminFindEntry('Bơm bỏ đi', 'published', $admin)->delete();
        adminFindProduct('Bơm nước', 'P-1', 'draft');
        adminFindProduct('Bơm dầu bỏ đi', 'P-2')->delete();
    });

    $groups = adminFindGroups(1, $admin, 'bom');
    $pages = adminFindMore(1, $admin, 'bom', 'type:pages', null);
    expect($groups['type:pages']->count)->toBe(6)
        ->and(array_map(fn (SearchHit $h): ?string => $h->status, $pages->hits))->toEqualCanonicalizing(['draft', 'scheduled', 'pending', 'private', 'published', 'archived'])
        ->and(array_map(fn (SearchHit $h): string => $h->title, $groups['products']->hits))->toBe(['Bơm nước']);
});

it('shows a member who may edit only their own records only their own entries, and no entry group without an edit right', function (): void {
    $writer = adminFindMember(1, ['entries.view', 'entries.edit.own']);
    $viewer = adminFindMember(1, ['entries.view']);
    $other = adminFindMember(1, ['entries.view', 'entries.edit.any']);
    app(Tenancy::class)->enter(1, function () use ($writer, $other): void {
        adminFindSections();
        adminFindEntry('Bảng giá của tôi', 'draft', $writer);
        adminFindEntry('Bảng giá của người khác', 'draft', $other);
    });

    expect(adminFindOverview(1, $writer, 'bang gia'))->toBe(['type:pages' => ['Bảng giá của tôi']])
        ->and(adminFindOverview(1, $other, 'bang gia')['type:pages'])->toHaveCount(2)
        ->and(adminFindOverview(1, $viewer, 'bang gia'))->toBe([]);
});

it('leaves out a group without its right, and without its module on the site', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS, 'Quản trị viên');
    $plain = adminFindMember(1, ['entries.view', 'entries.edit.any'], 'Trần Quản Lý');
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        adminFindSections();
        adminFindEntry('Quản lý chất lượng', 'draft', $admin);
        adminFindProduct('Quản lý kho', 'QL-1');
    });

    $all = adminFindOverview(1, $admin, 'quan');
    expect($all)->toHaveKeys(['type:pages', 'products', 'members']);

    // no catalog.view, no users.manage, no settings.manage: those groups are gone, and no email anywhere
    $found = adminFindGroups(1, $plain, 'quan');
    expect(array_keys($found))->not->toContain('products', 'members', 'settings')
        ->and(json_encode(array_map(static fn (SearchGroup $g): array => $g->toArray(), $found)))->not->toContain('@');
    $settings = adminFindGroups(1, $plain, (string) __('admin.gs.title'));
    expect(array_keys($settings))->not->toContain('settings');

    // the site no longer carries the catalog and the members modules: no group, whatever the rights
    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->whereIn('module_key', ['catalog', 'users'])->delete();
    $this->app->forgetInstance(Entitlement::class);
    expect(array_keys(adminFindOverview(1, $admin, 'quan')))->toBe(['type:pages']);
});

it('never returns another site’s rows, and nothing without a site', function (): void {
    $a = adminFindMember(1, ADMIN_FIND_RIGHTS);
    $b = adminFindMember(2, ADMIN_FIND_RIGHTS);
    $ulids = [];
    foreach ([1 => $a, 2 => $b] as $site => $user) {
        $ulids[$site] = app(Tenancy::class)->enter($site, function () use ($user, $site): array {
            adminFindSections();

            return [adminFindEntry("Máy phay site {$site}", 'draft', $user)->ulid, adminFindProduct("Máy phay sp {$site}", "MP-{$site}")->ulid];
        });
    }

    $groups = adminFindGroups(1, $a, 'may phay');
    $json = json_encode(array_map(static fn (SearchGroup $g): array => $g->toArray(), $groups));
    expect($json)->toContain($ulids[1][0], $ulids[1][1])
        ->not->toContain($ulids[2][0])->not->toContain($ulids[2][1])->not->toContain('site 2')->not->toContain('sp 2');

    // no site context: nothing at all (fail closed), never another site's rows
    expect(app(AdminSearch::class)->overview(SearchQuery::from('may phay'), $a))->toBe([]);
});

it('counts up to the cap and says when it stopped there', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        adminFindSections();
        foreach (range(1, AdminSearch::CAP + 3) as $i) {
            adminFindEntry("Ống thép {$i}", 'draft', $admin);
        }
        foreach (range(1, 3) as $i) {
            adminFindProduct("Ống nhựa {$i}", "ON-{$i}");
        }
    });

    $groups = adminFindGroups(1, $admin, 'ong');
    expect($groups['type:pages']->count)->toBe(AdminSearch::CAP)
        ->and($groups['type:pages']->capped)->toBeTrue()
        ->and($groups['type:pages']->hits)->toHaveCount(AdminSearch::PAGE_ROWS)
        ->and($groups['type:pages']->lower)->toBeFalse()
        ->and($groups['products']->count)->toBe(3)
        ->and($groups['products']->capped)->toBeFalse()
        ->and($groups['products']->next)->toBeNull();
});

it('goes on after the last row shown, with no gap and no repeat while rows are added and edited', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    $entries = app(Tenancy::class)->enter(1, function () use ($admin): array {
        adminFindSections();
        $out = [];
        foreach (range(1, 12) as $i) {
            $entry = adminFindEntry("Van công nghiệp {$i}", 'draft', $admin);
            DB::table('entries')->where('id', $entry->id)->update(['updated_at' => now()->subMinutes(100 - $i)]);
            $out[] = $entry;
        }

        return $out;
    });

    $first = adminFindGroups(1, $admin, 'van')['type:pages'];
    expect($first->hits)->toHaveCount(5)->and($first->next)->not->toBeNull();

    // meanwhile: a new match (newest of all) and a row already shown edited again
    app(Tenancy::class)->enter(1, function () use ($admin, $entries): void {
        adminFindEntry('Van mới thêm', 'draft', $admin);
        DB::table('entries')->where('id', $entries[11]->id)->update(['updated_at' => now()]);
    });

    $second = adminFindMore(1, $admin, 'van', 'type:pages', $first->next);
    $titles = [...array_map(fn (SearchHit $h): string => $h->title, $first->hits), ...array_map(fn (SearchHit $h): string => $h->title, $second->hits)];
    expect($second->hits)->toHaveCount(7)
        ->and($titles)->toHaveCount(12)
        ->and(array_unique($titles))->toHaveCount(12)
        ->and($titles)->toEqualCanonicalizing(array_map(fn (int $i): string => "Van công nghiệp {$i}", range(1, 12)))
        ->and($second->next)->toBeNull();

    // a cursor naming another site's item, or a forged one, continues nothing
    $foreign = app(Tenancy::class)->enter(2, function () use ($admin): string {
        adminFindSections();

        return adminFindEntry('Van site B', 'draft', $admin)->ulid;
    });
    $forged = preg_replace('/[0-9A-Za-z]{26}$/', $foreign, (string) $first->next);
    expect(adminFindMore(1, $admin, 'van', 'type:pages', $forged)->hits)->toBe([])
        ->and(adminFindMore(1, $admin, 'van', 'type:pages', '1.2.3')->hits)->toBe([])
        ->and(adminFindMore(1, $admin, 'van', 'type:nope', null))->toBeNull();
});

it('walks the newest items when even the rarest word is too common, and says the count is a floor', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        adminFindSections();
        $entry = adminFindEntry('Phớt chặn dầu', 'draft', $admin);
        // more word rows starting with "pho" than the gather limit (one item, many words)
        DB::statement("insert into entry_search_words (site_id, locale, word, entry_id, weight)
            select 1, 'vi', 'pho' || lpad(g::text, 5, '0'), ?, 3 from generate_series(1, ?) as g", [$entry->id, SearchContext::GATHER + 1]);
    });

    $groups = adminFindGroups(1, $admin, 'pho');
    expect($groups['type:pages']->lower)->toBeTrue()
        ->and(array_map(fn (SearchHit $h): string => $h->title, $groups['type:pages']->hits))->toBe(['Phớt chặn dầu']);
});

it('reads at most 100 characters and 8 words of what was typed', function (): void {
    $q = SearchQuery::from('  '.str_repeat('alpha beta gamma delta epsilon zeta eta theta iota kappa ', 4).'  ');
    expect(mb_strlen($q->text))->toBeLessThanOrEqual(SearchQuery::MAX_LENGTH)
        ->and($q->needles)->toHaveCount(SearchQuery::MAX_WORDS)
        ->and(SearchQuery::from('a')->searchable())->toBeFalse()
        ->and(SearchQuery::from("\xff\xfe")->searchable())->toBeFalse()
        ->and(SearchQuery::from('khuôn khu')->needles)->toBe(['khuon']);
});

it('answers the quick results as JSON with ulid addresses and no numeric id', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $news = adminFindSections();
        adminFindEntry('Dao phay hợp kim', 'draft', $admin);
        adminFindEntry('Dao phay ngón', 'draft', $admin, $news);
        adminFindProduct('Dao phay ren', 'DP-1');
    });

    $json = $this->actingAs($admin)->getJson('http://a.test/admin/search/quick?q='.urlencode('  dao phay  '))->assertOk()->json();
    $raw = json_encode($json);
    expect($json['q'])->toBe('dao phay')
        ->and(array_column($json['groups'], 'key'))->toBe(['type:pages', 'type:tin-tuc', 'products'])
        ->and($raw)->not->toContain('"id"')->not->toContain('"count"')
        ->and($raw)->not->toMatch('#/\d+/edit#');
    foreach ($json['groups'] as $group) {
        foreach ($group['hits'] as $hit) {
            expect($hit['url'])->toMatch('#/(content|catalog)/[0-9A-Z]{26}/edit$#');
        }
    }
});

it('keeps guests out of the quick results', function (): void {
    // the admin sends every guest to its sign-in page, a fetch() included
    $this->getJson('http://a.test/admin/search/quick?q=dao')->assertRedirect(route('admin.login'));
    $this->get('http://a.test/admin/search/quick?q=dao')->assertRedirect(route('admin.login'));
});

it('refuses a query longer than 100 characters', function (): void {
    $member = adminFindMember(1, ['entries.view']);
    $this->actingAs($member)->getJson('http://a.test/admin/search/quick?q='.str_repeat('a', SearchQuery::MAX_LENGTH + 1))
        ->assertUnprocessable()->assertJsonValidationErrors('q');
    $this->actingAs($member)->getJson('http://a.test/admin/search/quick?q='.str_repeat('a', SearchQuery::MAX_LENGTH))->assertOk();
    $this->actingAs($member)->getJson('http://a.test/admin/search/quick?q[]=a')->assertUnprocessable();
});

it('answers 429 past 60 quick searches a minute for one member', function (): void {
    expect(QuickSearchController::PER_MINUTE)->toBe(60);
    $member = adminFindMember(1, ['entries.view']);
    $other = adminFindMember(1, ['entries.view']);
    for ($i = 1; $i <= QuickSearchController::PER_MINUTE; $i++) {
        $this->actingAs($member)->getJson('http://a.test/admin/search/quick?q=')->assertOk();
    }
    $this->actingAs($member)->getJson('http://a.test/admin/search/quick?q=')->assertStatus(429);
    $this->actingAs($other)->getJson('http://a.test/admin/search/quick?q=')->assertOk();
});

it('answers the quick results on a flat query budget, whatever the number of matches', function (int $per): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    foreach (range(1, $per) as $i) {
        adminFindMember(1, ['entries.view'], "Lò hơi thành viên {$i}");
    }
    app(Tenancy::class)->enter(1, function () use ($admin, $per): void {
        $news = adminFindSections();
        foreach (range(1, $per) as $i) {
            adminFindEntry("Lò hơi trang {$i}", 'draft', $admin);
            adminFindEntry("Lò hơi bài {$i}", 'draft', $admin, $news);
            adminFindProduct("Lò hơi sản phẩm {$i}", "LH-{$i}");
        }
    });
    // warm the shared caches (permissions, the address limit) as a second search would find them
    $this->actingAs($admin)->getJson('http://a.test/admin/search/quick?q=lo+hoi')->assertOk();

    $count = countQueries(fn () => $this->actingAs($admin)->getJson('http://a.test/admin/search/quick?q=lo+hoi')->assertOk()
        ->assertJsonPath('groups.0.key', 'type:pages'));

    // measured 11 for 3 and for 30 matches of each kind (the plan, one statement per group, the members)
    expect($count)->toBeLessThanOrEqual(11);
})->with([3, 30]);

it('searches the tenant tables through their word tables only, never a pattern scan', function (): void {
    foreach (glob(app_path('Modules/Admin/Support/Search/*.php')) ?: [] as $file) {
        // the code without its comments: SQL lives in the strings
        $code = '';
        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1]) : $token;
        }
        expect(preg_match('/\b(i?like|similarity|word_similarity)\b|\s~\*?\s|\s%\s/i', $code))->toBe(0, basename($file));
    }
});
