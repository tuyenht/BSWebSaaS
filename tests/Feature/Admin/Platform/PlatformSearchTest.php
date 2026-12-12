<?php

use App\Modules\Admin\Http\Controllers\QuickSearchController;
use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\Platform\PlatformSearch;
use App\Modules\Admin\Support\Search\Platform\StaffSource;
use App\Modules\Admin\Support\Search\SearchGroup;
use App\Modules\Admin\Support\Search\SearchHit;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/*
 * The console's top-bar search (PlatformSearch and its sources, the quick JSON route `platform.search.quick`):
 * what each group finds (customers by name, owner name and email; websites by name, address and code;
 * staff by name and email); that each group asks the right of the screen its rows open, the same check
 * as that screen; that no website content ever appears; the bounded counts; the keyset of «Xem thêm»;
 * the route's planes, guards and query budget. `tenants`, `sites`, `domains`, `users` and the role
 * tables are platform-wide (D6).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // customer T1 (id 1) with websites A (a.test) and B (b.test)
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
});

function psHost(): string
{
    return 'http://'.config('tenancy.platform_host');
}

/** An operator holding the platform role $role (super_admin, support, billing). */
function psStaff(string $role, string $name = 'Nhân viên', ?string $email = null): User
{
    $user = User::factory()->withAuthenticatorApp()->create(['name' => $name] + ($email === null ? [] : ['email' => $email]));
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** The staff screen's route, which has not shipped yet: a stand-in on the console host, so the group can run. */
function psStaffScreen(): void
{
    Route::domain((string) config('tenancy.platform_host'))->middleware('web')
        ->get('/staff', fn () => 'staff')->name(StaffSource::SCREEN);
    app('router')->getRoutes()->refreshNameLookups();
}

/** A customer owned by a new account; its ulid. */
function psCustomer(string $name, string $owner = 'Chủ', ?string $email = null, ?Carbon $at = null): string
{
    $user = User::factory()->create(['name' => $owner] + ($email === null ? [] : ['email' => $email]));
    $ulid = (string) Str::ulid();
    DB::connection('pgsql_admin')->table('tenants')->insert([
        'ulid' => $ulid, 'name' => $name, 'status' => 'active', 'settings' => '{}', 'owner_user_id' => $user->id,
        'created_at' => $at ?? now(), 'updated_at' => now(),
    ]);

    return $ulid;
}

/** A website of customer 1 with one platform address; its ulid. */
function psSite(string $name, ?string $host = null): string
{
    $admin = DB::connection('pgsql_admin');
    $ulid = (string) Str::ulid();
    $id = (int) $admin->table('sites')->insertGetId(['ulid' => $ulid, 'tenant_id' => 1, 'name' => $name, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('domains')->insert([
        'site_id' => $id, 'hostname' => $host ?? 'ps-'.Str::lower(Str::random(10)).'-x.test', 'kind' => 'subdomain', 'is_primary' => true,
        'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $ulid;
}

/**
 * The results page's groups for $user, as key => titles.
 *
 * @return array<string, list<string>>
 */
function psOverview(User $user, string $q): array
{
    $out = [];
    foreach (app(PlatformSearch::class)->overview(SearchQuery::from($q), $user) as $group) {
        $out[$group->key] = array_map(static fn (SearchHit $hit): string => $hit->title, $group->hits);
    }

    return $out;
}

/** @return array<string, SearchGroup> */
function psGroups(User $user, string $q): array
{
    $out = [];
    foreach (app(PlatformSearch::class)->overview(SearchQuery::from($q), $user) as $group) {
        $out[$group->key] = $group;
    }

    return $out;
}

/** The platform role $role without $permission (as an operator group set up without that screen). */
function psRevoke(string $role, string $permission): void
{
    app(PlatformAccess::class)->onPlatform(fn () => Role::findByName($role)->revokePermissionTo($permission));
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(PlatformAccess::class)->forgetMemo();
}

it('finds customers by their name, their owner’s name and email, accents and case aside', function (): void {
    psCustomer('Công ty Phượng Hoàng', 'Lê Thị Mai', 'mai.le@example.test');
    psCustomer('Cơ khí Bình Minh', 'Trần Văn Phượng', 'tvp@example.test');
    psCustomer('Nhà hàng Sen Vàng', 'Ngô Bảo', 'ketoan.senvang@example.test');
    $admin = psStaff('super_admin');

    expect(psOverview($admin, 'PHUONG')['customers'])->toEqualCanonicalizing(['Công ty Phượng Hoàng', 'Cơ khí Bình Minh'])
        ->and(psOverview($admin, 'phượng hoàng')['customers'])->toBe(['Công ty Phượng Hoàng'])
        ->and(psOverview($admin, 'le thi mai')['customers'])->toBe(['Công ty Phượng Hoàng'])
        ->and(psOverview($admin, 'ketoan.senvang@')['customers'])->toBe(['Nhà hàng Sen Vàng']);

    // a row shows the owner under the name, as the customers screen does, and opens the customer by ulid
    $hit = psGroups($admin, 'sen vang')['customers']->hits[0];
    expect($hit->meta)->toBe('Khách hàng · Ngô Bảo · ketoan.senvang@example.test')
        ->and($hit->status)->toBe('active')
        ->and($hit->url)->toMatch('#/tenants/[0-9A-Z]{26}$#');
});

it('finds websites by their name, part of an address with a dot, and their code', function (): void {
    $shop = psSite('Cửa hàng Phượng Hoàng', 'phuonghoang-shop.example.vn');
    psSite('Trang tin Bình Minh');
    $code = (string) DB::connection('pgsql_admin')->table('sites')->where('ulid', $shop)->value('code');
    $admin = psStaff('super_admin');

    expect(psOverview($admin, 'cua hang phuong')['sites'])->toBe(['Cửa hàng Phượng Hoàng'])
        ->and(psOverview($admin, 'example.vn')['sites'])->toBe(['Cửa hàng Phượng Hoàng'])
        ->and(psOverview($admin, $code)['sites'])->toBe(['Cửa hàng Phượng Hoàng']);

    $hit = psGroups($admin, 'example.vn')['sites']->hits[0];
    expect($hit->meta)->toBe('Website · phuonghoang-shop.example.vn')
        ->and($hit->status)->toBe('active')
        ->and($hit->url)->toBe(route('platform.sites.show', ['ulid' => $shop]));
});

it('finds the platform staff by name and email, and opens the staff screen by name, never by email', function (): void {
    psStaffScreen();
    $admin = psStaff('super_admin', 'Quản trị');
    psStaff('support', 'Đỗ Thị Phượng', 'do.phuong@baoson.test');
    psStaff('billing', 'Vũ Minh', 'ketoan.vu@baoson.test');
    // a website's member with the same name is no staff
    $member = User::factory()->create(['name' => 'Phượng thành viên', 'email' => 'tv.phuong@example.test']);
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'editor', ['entries.view']));

    expect(psOverview($admin, 'phuong')['staff'])->toBe(['Đỗ Thị Phượng'])
        ->and(psOverview($admin, 'ketoan.vu@')['staff'])->toBe(['Vũ Minh']);

    $hit = psGroups($admin, 'ketoan.vu')['staff']->hits[0];
    expect($hit->meta)->toBe('Nhân sự vận hành · ketoan.vu@baoson.test')
        ->and($hit->url)->toBe(route(StaffSource::SCREEN, ['q' => 'Vũ Minh']))
        ->and($hit->url)->not->toContain('ketoan')->not->toContain('%40');
});

it('shows each group only to an operator its screen lets in, by the same check as that screen', function (): void {
    psStaffScreen();
    $customer = psCustomer('Công ty Phượng Hoàng');
    $site = psSite('Web Phượng Hoàng');
    psStaff('billing', 'Phượng kế toán');
    $super = psStaff('super_admin');
    $support = psStaff('support');
    $billing = psStaff('billing');

    // support: customers and websites, no staff; billing has no platform.sites.view: no Website group
    expect(array_keys(psOverview($super, 'phuong hoang')))->toBe(['customers', 'sites'])
        ->and(array_keys(psOverview($super, 'phuong')))->toBe(['customers', 'sites', 'staff'])
        ->and(array_keys(psOverview($support, 'phuong')))->toBe(['customers', 'sites'])
        ->and(array_keys(psOverview($billing, 'phuong')))->toBe(['customers']);

    // the screens a hit opens agree: each operator opens exactly the rows they were shown
    foreach ([[$super, 200, 200], [$support, 200, 200], [$billing, 200, 403]] as [$who, $tenants, $sites]) {
        $this->actingAs($who)->get(psHost().'/tenants/'.$customer)->assertStatus($tenants);
        $this->actingAs($who)->get(psHost().'/sites/'.$site)->assertStatus($sites);
    }

    // «Xem thêm» asks the same right as the group
    $q = SearchQuery::from('phuong');
    expect(app(PlatformSearch::class)->more($q, $billing, 'sites', null))->toBeNull()
        ->and(app(PlatformSearch::class)->more($q, $support, 'staff', null))->toBeNull()
        ->and(app(PlatformSearch::class)->more($q, $super, 'staff', null)?->hits)->toHaveCount(1);

    // an operator group set up without platform.tenants.view: no Khách hàng group, and its page is closed
    psRevoke('support', 'platform.tenants.view');
    expect(array_keys(psOverview($support, 'phuong')))->toBe(['sites'])
        ->and(app(PlatformSearch::class)->more($q, $support, 'customers', null))->toBeNull();
    $this->actingAs($support)->get(psHost().'/tenants/'.$customer)->assertForbidden();
});

it('leaves out the staff group until the staff screen has a route, even for super_admin', function (): void {
    psStaff('support', 'Đỗ Thị Phượng');
    $super = psStaff('super_admin');

    expect(Route::has(StaffSource::SCREEN))->toBeFalse()
        ->and(psOverview($super, 'phuong'))->not->toHaveKey('staff')
        ->and(app(PlatformSearch::class)->more(SearchQuery::from('phuong'), $super, 'staff', null))->toBeNull();
});

it('lists the console screens the operator’s menu holds, and no other', function (): void {
    $super = psStaff('super_admin');
    $billing = psStaff('billing');

    expect(psOverview($super, 'website')['screens'])->toBe(['Website'])
        ->and(psOverview($billing, 'website'))->toBe([])
        ->and(psOverview($billing, 'khach')['screens'])->toBe(['Khách hàng'])
        ->and(psOverview($billing, 'tai khoan')['screens'])->toBe(['Tài khoản']);
});

it('never returns a website’s content, whatever it holds', function (): void {
    psStaffScreen();
    app(Tenancy::class)->enter(1, function (): void {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published']);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang Phượng Hoàng', 'slug' => 'trang-phuong-hoang', 'status' => 'published', 'body' => ['blocks' => []]]);
        $product = Product::query()->create(['status' => 'published', 'sku' => 'PH-1']);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Sản phẩm Phượng Hoàng', 'slug' => 'sp-phuong-hoang']);
    });
    psCustomer('Công ty Phượng Hoàng');
    $super = psStaff('super_admin');

    $groups = psOverview($super, 'phuong hoang');
    expect(array_keys($groups))->toBe(['customers'])
        ->and(array_merge(...array_values($groups)))->not->toContain('Trang Phượng Hoàng')->not->toContain('Sản phẩm Phượng Hoàng');
    $json = $this->actingAs($super)->getJson(psHost().'/search/quick?q=phuong+hoang')->assertOk()->json();
    expect(array_column($json['groups'], 'key'))->toBe(['customers'])
        ->and(array_column($json['groups'][0]['hits'], 'title'))->toBe(['Công ty Phượng Hoàng']);
});

it('finds nothing inside a website’s context, and each plane answers only its own search', function (): void {
    psCustomer('Công ty Phượng Hoàng');
    $super = psStaff('super_admin');
    expect(psOverview($super, 'phuong hoang'))->toHaveKey('customers')
        ->and(app(Tenancy::class)->enter(1, fn (): array => app(PlatformSearch::class)->overview(SearchQuery::from('phuong hoang'), $super)))->toBe([])
        ->and(app(Tenancy::class)->enter(1, fn (): array => app(PlatformSearch::class)->quick(SearchQuery::from('phuong hoang'), $super)))->toBe([]);

    // the console's search is not served on a website's address, nor the website admin's on the console's
    $onSite = $this->actingAs($super)->getJson('http://a.test/search/quick?q=phuong+hoang');
    expect($onSite->getStatusCode())->not->toBe(200);
    $onConsole = $this->actingAs($super)->getJson(psHost().'/admin/search/quick?q=phuong+hoang');
    expect($onConsole->getStatusCode())->not->toBe(200)
        ->and((string) $onConsole->getContent())->not->toContain('Công ty Phượng Hoàng');
});

it('refuses a website-only member and keeps guests out', function (): void {
    $member = User::factory()->withAuthenticatorApp()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'admin', ['users.manage', 'entries.view', 'catalog.view']));

    $this->actingAs($member)->getJson(psHost().'/search/quick?q=phuong')->assertForbidden();
    auth()->logout();
    $this->getJson(psHost().'/search/quick?q=phuong')->assertRedirect(route('platform.login'));
});

it('answers the quick results as JSON with ulid addresses, no numeric id, no count and no email in an address', function (): void {
    psStaffScreen();
    psCustomer('Công ty Phượng Hoàng', 'Lê Mai', 'mai.phuong@example.test');
    psSite('Web Phượng Hoàng');
    psStaff('support', 'Phượng Hoàng Anh', 'pha@baoson.test');
    $super = psStaff('super_admin');

    $json = $this->actingAs($super)->getJson(psHost().'/search/quick?q='.urlencode('  phuong  hoang '))->assertOk()->json();
    $raw = (string) json_encode($json);
    expect($json['q'])->toBe('phuong hoang')
        ->and(array_column($json['groups'], 'key'))->toBe(['customers', 'sites', 'staff'])
        ->and($raw)->not->toContain('"id"')->not->toContain('"count"');
    foreach ($json['groups'] as $group) {
        foreach ($group['hits'] as $hit) {
            expect($hit['url'])->toMatch('#/(tenants|sites)/[0-9A-Z]{26}$|/staff\?q=#')
                ->and($hit['url'])->not->toContain('@')->not->toContain('%40')
                ->and($hit['url'])->not->toMatch('#/\d+($|[/?])#');
        }
    }
});

it('reads at most two rows a group and six in all in the drop-down, screens first', function (): void {
    psStaffScreen();
    foreach (range(1, 4) as $i) {
        psCustomer("Website khách {$i}");
        psSite("Website số {$i}");
    }
    $super = psStaff('super_admin');

    $groups = app(PlatformSearch::class)->quick(SearchQuery::from('website'), $super);
    expect(array_map(static fn (SearchGroup $g): string => $g->key, $groups))->toBe(['screens', 'customers', 'sites'])
        ->and(array_map(static fn (SearchGroup $g): int => count($g->hits), $groups))->toBe([1, 2, 2])
        ->and(array_map(static fn (SearchGroup $g): ?int => $g->count, $groups))->toBe([null, null, null]);
});

it('counts up to the cap and says when it stopped there', function (): void {
    psStaffScreen();
    $admin = DB::connection('pgsql_admin');
    $owner = User::factory()->create(['name' => 'Chủ chung']);
    $admin->statement(<<<'SQL'
        insert into tenants (ulid, name, status, settings, owner_user_id, created_at, updated_at)
        select lpad(upper(to_hex(i)), 26, 'P'), 'Công ty Kim Ngân ' || i, 'active', '{}', ?, now(), now() from generate_series(1, 101) as i
        SQL, [$owner->id]);
    $admin->statement(<<<'SQL'
        insert into sites (ulid, tenant_id, name, status, created_at, updated_at)
        select lpad(upper(to_hex(i)), 26, 'Q'), 1, 'Web Kim Ngân ' || i, 'active', now(), now() from generate_series(1, 7) as i
        SQL);
    $super = psStaff('super_admin');

    $groups = psGroups($super, 'kim ngan');
    expect($groups['customers']->count)->toBe(AdminSearch::CAP)
        ->and($groups['customers']->capped)->toBeTrue()
        ->and($groups['customers']->hits)->toHaveCount(AdminSearch::PAGE_ROWS)
        ->and($groups['sites']->count)->toBe(7)
        ->and($groups['sites']->capped)->toBeFalse();
});

it('goes on after the last row shown, with no gap and no repeat, among rows created in the same instant', function (): void {
    psStaffScreen();
    $same = Carbon::parse('2026-12-01 08:00:00');
    $customers = [];
    $sites = [];
    foreach (range(1, 12) as $i) {
        $customers[] = psCustomer("Công ty Kim Ngân {$i}", at: $same);
        $sites[] = psSite("Web Kim Ngân {$i}");
    }
    foreach (range(1, 12) as $i) {
        psStaff('support', "Kim Ngân {$i}");
    }
    $super = psStaff('super_admin');
    $q = SearchQuery::from('kim ngan');
    $search = app(PlatformSearch::class);

    foreach (['customers', 'sites', 'staff'] as $key) {
        $first = psGroups($super, 'kim ngan')[$key];
        expect($first->hits)->toHaveCount(AdminSearch::PAGE_ROWS)->and($first->next)->not->toBeNull();
        if ($key === 'customers') {
            psCustomer('Công ty Kim Ngân mới');   // added meanwhile: newer than the page, so never in what follows
        }
        $rest = $search->more($q, $super, $key, $first->next);
        $titles = array_map(static fn (SearchHit $h): string => $h->title, [...$first->hits, ...$rest->hits]);
        expect($titles)->toHaveCount(12)->and(array_unique($titles))->toHaveCount(12)
            ->and($rest->next)->toBeNull();
    }
    // the order is the lists' own: customers newest first (the id breaking a tie), websites newest first
    expect(array_map(static fn (SearchHit $h): string => $h->url, psGroups($super, 'kim ngan')['sites']->hits))
        ->toBe(array_map(static fn (string $u): string => route('platform.sites.show', ['ulid' => $u]), array_slice(array_reverse($sites), 0, 5)))
        ->and(array_map(static fn (SearchHit $h): string => $h->url, $search->more($q, $super, 'customers', null)->hits))
        ->toContain(route('platform.tenants.show', ['ulid' => $customers[11]]));

    // a cursor that is no row of the group continues nothing: a random ulid, a website's ulid as a customer
    foreach (['customers', 'sites', 'staff'] as $key) {
        expect($search->more($q, $super, $key, (string) Str::ulid())->hits)->toBe([]);
    }
    expect($search->more($q, $super, 'customers', $sites[0])->hits)->toBe([])
        ->and($search->more($q, $super, 'sites', $customers[0])->hits)->toBe([])
        ->and($search->more($q, $super, 'nope', null))->toBeNull();
});

it('looks for websites only with three letters or digits in a row, what the name indexes serve', function (): void {
    psCustomer('An Phú');
    psSite('An Phú web');
    $super = psStaff('super_admin');

    expect(psOverview($super, 'an'))->toHaveKey('customers')->not->toHaveKey('sites')
        ->and(psOverview($super, 'an phu'))->toHaveKey('sites');
});

it('answers 429 past 60 quick searches a minute for one operator', function (): void {
    expect(QuickSearchController::PER_MINUTE)->toBe(60);
    $super = psStaff('super_admin');
    $other = psStaff('support');
    for ($i = 1; $i <= QuickSearchController::PER_MINUTE; $i++) {
        $this->actingAs($super)->getJson(psHost().'/search/quick?q=')->assertOk();
    }
    $this->actingAs($super)->getJson(psHost().'/search/quick?q=')->assertStatus(429);
    $this->actingAs($other)->getJson(psHost().'/search/quick?q=')->assertOk();
});

it('refuses a query longer than 100 characters once its spaces are squeezed', function (): void {
    $super = psStaff('super_admin');
    $this->actingAs($super)->getJson(psHost().'/search/quick?q='.str_repeat('a', SearchQuery::MAX_LENGTH + 1))
        ->assertUnprocessable()->assertJsonValidationErrors('q');
    $this->actingAs($super)->getJson(psHost().'/search/quick?q='.str_repeat('a', SearchQuery::MAX_LENGTH))->assertOk();
});

it('answers the quick results on a flat query budget, whatever the number of matches', function (): void {
    psStaffScreen();
    $super = psStaff('super_admin');
    $add = function (int $from, int $to): void {
        foreach (range($from, $to) as $i) {
            psCustomer("Công ty Lò Hơi {$i}");
            psSite("Web Lò Hơi {$i}");
            psStaff('support', "Lò Hơi {$i}");
        }
    };
    $page = function () use ($super): int {
        psOverview($super, 'lo hoi');   // warm, as above
        app(PlatformAccess::class)->forgetMemo();

        return countQueries(fn () => expect(array_keys(psOverview($super, 'lo hoi')))->toBe(['customers', 'sites', 'staff']));
    };
    $measure = function () use ($super): int {
        // warm the shared caches (permissions) as a second search would find them; the per-request memo of
        // the operator's platform roles starts empty, as on every request (Octane forgets it in between)
        $this->actingAs($super)->getJson(psHost().'/search/quick?q=lo+hoi')->assertOk();
        app(PlatformAccess::class)->forgetMemo();

        return countQueries(fn () => $this->actingAs($super)->getJson(psHost().'/search/quick?q=lo+hoi')->assertOk()
            ->assertJsonPath('groups.*.key', ['customers', 'sites', 'staff']));
    };

    $add(1, 3);
    $few = $measure();
    $fewPage = $page();
    $add(4, 30);
    $many = $measure();
    $manyPage = $page();

    // measured 5 for 3 and for 30 matches of each kind: the operator check (EnsurePlatformAccess), the
    // super_admin check every gate shares (memoized for the request), one statement each for the customers,
    // the websites and the staff; the screens come from the menu, which reads nothing more
    expect($many)->toBe($few)->and($few)->toBeLessThanOrEqual(5)
        // the results page (service, no route yet): measured 7, the super_admin check and, for each of the
        // three groups, its rows and its count bounded at the cap
        ->and($manyPage)->toBe($fewPage)->and($fewPage)->toBeLessThanOrEqual(7);
});
