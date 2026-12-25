<?php

use App\Modules\Admin\Http\Controllers\QuickSearchController;
use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\Platform\PlatformSearch;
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
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/*
 * The console's top-bar search (PlatformSearch and its sources, the quick JSON route `platform.search.quick`):
 * what each group finds (customers by name, owner name and email; websites by name, address and code;
 * staff by name and email, people only); that each group asks the right of the screen its rows open, the
 * same check as that screen; that no website content ever appears; the bounded counts; the keyset of «Xem thêm»;
 * the route's planes, guards and query budget. `tenants`, `sites`, `domains`, `users` and the role
 * tables are platform-wide (D6).
 */

beforeEach(function (): void {
    truncateRbac();
    DB::connection('pgsql_admin')->statement('truncate platform_invitations restart identity cascade');
    // accounts outlive a test: the ones with an address of their own here go first
    DB::connection('pgsql_admin')->table('users')->whereRaw("email::text ~ '@(hotro|boss)[.]test$'")->delete();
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
function psOperator(string $role, string $name = 'Nhân viên', ?string $email = null): User
{
    $user = User::factory()->withAuthenticatorApp()->create(['name' => $name] + ($email === null ? [] : ['email' => $email]));
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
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
    $admin = psOperator('super_admin');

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
    $admin = psOperator('super_admin');

    expect(psOverview($admin, 'cua hang phuong')['sites'])->toBe(['Cửa hàng Phượng Hoàng'])
        ->and(psOverview($admin, 'example.vn')['sites'])->toBe(['Cửa hàng Phượng Hoàng'])
        ->and(psOverview($admin, $code)['sites'])->toBe(['Cửa hàng Phượng Hoàng']);

    $hit = psGroups($admin, 'example.vn')['sites']->hits[0];
    expect($hit->meta)->toBe('Website · phuonghoang-shop.example.vn')
        ->and($hit->status)->toBe('active')
        ->and($hit->url)->toBe(route('platform.sites.show', ['ulid' => $shop]));
});

it('shows each group only to an operator its screen lets in, by the same check as that screen', function (): void {
    $customer = psCustomer('Công ty Phượng Hoàng');
    $site = psSite('Web Phượng Hoàng');
    $super = psOperator('super_admin');
    $support = psOperator('support');
    $billing = psOperator('billing');

    // support: customers and websites; billing has no platform.sites.view: no Website group
    expect(array_keys(psOverview($super, 'phuong')))->toBe(['customers', 'sites'])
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
        ->and(app(PlatformSearch::class)->more($q, $support, 'sites', null)?->hits)->toHaveCount(1)
        ->and(app(PlatformSearch::class)->more($q, $super, 'nope', null))->toBeNull();

    // an operator group set up without platform.tenants.view: no Khách hàng group, and its page is closed
    psRevoke('support', 'platform.tenants.view');
    expect(array_keys(psOverview($support, 'phuong')))->toBe(['sites'])
        ->and(app(PlatformSearch::class)->more($q, $support, 'customers', null))->toBeNull();
    $this->actingAs($support)->get(psHost().'/tenants/'.$customer)->assertForbidden();
});

it('lists the console screens the operator’s menu holds, and no other', function (): void {
    $super = psOperator('super_admin');
    $billing = psOperator('billing');

    expect(psOverview($super, 'website')['screens'])->toBe(['Website'])
        ->and(psOverview($billing, 'website'))->toBe([])
        ->and(psOverview($billing, 'khach')['screens'])->toBe(['Khách hàng'])
        ->and(psOverview($billing, 'tai khoan')['screens'])->toBe(['Tài khoản']);
});

it('never returns a website’s content, whatever it holds', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published']);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang Phượng Hoàng', 'slug' => 'trang-phuong-hoang', 'status' => 'published', 'body' => ['blocks' => []]]);
        $product = Product::query()->create(['status' => 'published', 'sku' => 'PH-1']);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Sản phẩm Phượng Hoàng', 'slug' => 'sp-phuong-hoang']);
    });
    psCustomer('Công ty Phượng Hoàng');
    $super = psOperator('super_admin');

    $groups = psOverview($super, 'phuong hoang');
    expect(array_keys($groups))->toBe(['customers'])
        ->and(array_merge(...array_values($groups)))->not->toContain('Trang Phượng Hoàng')->not->toContain('Sản phẩm Phượng Hoàng');
    $json = $this->actingAs($super)->getJson(psHost().'/search/quick?q=phuong+hoang')->assertOk()->json();
    expect(array_column($json['groups'], 'key'))->toBe(['customers'])
        ->and(array_column($json['groups'][0]['hits'], 'title'))->toBe(['Công ty Phượng Hoàng']);
});

it('finds nothing inside a website’s context, and each plane answers only its own search', function (): void {
    psCustomer('Công ty Phượng Hoàng');
    $super = psOperator('super_admin');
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
    psCustomer('Công ty Phượng Hoàng', 'Lê Mai', 'mai.phuong@example.test');
    psSite('Web Phượng Hoàng');
    $super = psOperator('super_admin');

    $json = $this->actingAs($super)->getJson(psHost().'/search/quick?q='.urlencode('  phuong  hoang '))->assertOk()->json();
    $raw = (string) json_encode($json);
    expect($json['q'])->toBe('phuong hoang')
        ->and(array_column($json['groups'], 'key'))->toBe(['customers', 'sites'])
        ->and($raw)->not->toContain('"id"')->not->toContain('"count"');
    foreach ($json['groups'] as $group) {
        foreach ($group['hits'] as $hit) {
            expect($hit['url'])->toMatch('#/(tenants|sites)/[0-9A-Z]{26}$#')
                ->and($hit['url'])->not->toContain('@')->not->toContain('%40')
                ->and($hit['url'])->not->toMatch('#/\d+($|[/?])#');
        }
    }
});

it('reads at most two rows a group and six in all in the drop-down, screens first', function (): void {
    foreach (range(1, 4) as $i) {
        psCustomer("Website khách {$i}");
        psSite("Website số {$i}");
        psOperator('support', "Người giữ website {$i}");
    }
    $super = psOperator('super_admin');

    $groups = app(PlatformSearch::class)->quick(SearchQuery::from('website'), $super);
    expect(array_map(static fn (SearchGroup $g): string => $g->key, $groups))->toBe(['screens', 'customers', 'sites', 'staff'])
        ->and(array_map(static fn (SearchGroup $g): int => count($g->hits), $groups))->toBe([1, 2, 2, 2])
        ->and(array_map(static fn (SearchGroup $g): ?int => $g->count, $groups))->toBe([null, null, null, null]);
});

it('counts up to the cap and says when it stopped there', function (): void {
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
    $super = psOperator('super_admin');

    $groups = psGroups($super, 'kim ngan');
    expect($groups['customers']->count)->toBe(AdminSearch::CAP)
        ->and($groups['customers']->capped)->toBeTrue()
        ->and($groups['customers']->hits)->toHaveCount(AdminSearch::PAGE_ROWS)
        ->and($groups['sites']->count)->toBe(7)
        ->and($groups['sites']->capped)->toBeFalse();
});

it('goes on after the last row shown, with no gap and no repeat, among rows created in the same instant', function (): void {
    $same = Carbon::parse('2026-12-01 08:00:00');
    $customers = [];
    $sites = [];
    foreach (range(1, 12) as $i) {
        $customers[] = psCustomer("Công ty Kim Ngân {$i}", at: $same);
        $sites[] = psSite("Web Kim Ngân {$i}");
    }
    $super = psOperator('super_admin');
    $q = SearchQuery::from('kim ngan');
    $search = app(PlatformSearch::class);

    foreach (['customers', 'sites'] as $key) {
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
    foreach (['customers', 'sites'] as $key) {
        expect($search->more($q, $super, $key, (string) Str::ulid())->hits)->toBe([]);
    }
    expect($search->more($q, $super, 'customers', $sites[0])->hits)->toBe([])
        ->and($search->more($q, $super, 'sites', $customers[0])->hits)->toBe([])
        ->and($search->more($q, $super, 'nope', null))->toBeNull();
});

it('looks for websites only with three letters or digits in a row, what the name indexes serve', function (): void {
    psCustomer('An Phú');
    psSite('An Phú web');
    $super = psOperator('super_admin');

    expect(psOverview($super, 'an'))->toHaveKey('customers')->not->toHaveKey('sites')
        ->and(psOverview($super, 'an phu'))->toHaveKey('sites');
});

it('answers 429 past 60 quick searches a minute for one operator', function (): void {
    expect(QuickSearchController::PER_MINUTE)->toBe(60);
    $super = psOperator('super_admin');
    $other = psOperator('support');
    for ($i = 1; $i <= QuickSearchController::PER_MINUTE; $i++) {
        $this->actingAs($super)->getJson(psHost().'/search/quick?q=')->assertOk();
    }
    $this->actingAs($super)->getJson(psHost().'/search/quick?q=')->assertStatus(429);
    $this->actingAs($other)->getJson(psHost().'/search/quick?q=')->assertOk();
});

it('answers 429 past 60 real searches a minute, before any lookup runs', function (): void {
    $customer = psCustomer('Công ty Phượng Hoàng');
    $super = psOperator('super_admin');
    for ($i = 1; $i <= QuickSearchController::PER_MINUTE; $i++) {
        $this->actingAs($super)->getJson(psHost().'/search/quick?q=phuong+hoang')->assertOk()
            ->assertJsonPath('groups.0.key', 'customers');
    }
    $refused = $this->actingAs($super)->getJson(psHost().'/search/quick?q=phuong+hoang')->assertStatus(429);
    expect((string) $refused->getContent())->not->toContain($customer);
});

it('refuses a query longer than 100 characters once its spaces are squeezed', function (): void {
    $super = psOperator('super_admin');
    $this->actingAs($super)->getJson(psHost().'/search/quick?q='.str_repeat('a', SearchQuery::MAX_LENGTH + 1))
        ->assertUnprocessable()->assertJsonValidationErrors('q');
    $this->actingAs($super)->getJson(psHost().'/search/quick?q='.str_repeat('a', SearchQuery::MAX_LENGTH))->assertOk();
});

it('answers the quick results on a flat query budget, whatever the number of matches', function (): void {
    $super = psOperator('super_admin');
    $add = function (int $from, int $to): void {
        foreach (range($from, $to) as $i) {
            psCustomer("Công ty Lò Hơi {$i}");
            psSite("Web Lò Hơi {$i}");
        }
    };
    $page = function () use ($super): int {
        psOverview($super, 'lo hoi');   // warm, as above
        app(PlatformAccess::class)->forgetMemo();

        return countQueries(fn () => expect(array_keys(psOverview($super, 'lo hoi')))->toBe(['customers', 'sites']));
    };
    $measure = function () use ($super): int {
        // warm the shared caches (permissions) as a second search would find them; the per-request memo of
        // the operator's platform roles starts empty, as on every request (Octane forgets it in between)
        $this->actingAs($super)->getJson(psHost().'/search/quick?q=lo+hoi')->assertOk();
        app(PlatformAccess::class)->forgetMemo();

        return countQueries(fn () => $this->actingAs($super)->getJson(psHost().'/search/quick?q=lo+hoi')->assertOk()
            ->assertJsonPath('groups.*.key', ['customers', 'sites']));
    };

    $add(1, 3);
    $few = $measure();
    $fewPage = $page();
    $add(4, 30);
    $many = $measure();
    $manyPage = $page();

    // 5 for 3 and for 30 matches of each kind: the staff's rows (one statement, none found), the operator check (EnsurePlatformAccess), the
    // super_admin check every gate shares (memoized for the request), one statement each for the customers
    // and the websites; the screens come from the menu, which reads nothing more
    expect($many)->toBe($few)->and($few)->toBeLessThanOrEqual(5)
        // the results page's search: 7, the staff's rows (none found, so no count), the operator check of the menu's «Tổng quan» (in a real
        // request EnsurePlatformAccess has already made it), the super_admin check and, for each of the
        // two groups, its rows and its count bounded at the cap
        ->and($manyPage)->toBe($fewPage)->and($fewPage)->toBeLessThanOrEqual(7);
});

it('never returns a customer or a website in the trash', function (): void {
    $kept = psCustomer('Công ty Phượng Hoàng Mới');
    $gone = psCustomer('Công ty Phượng Hoàng Cũ');
    $site = psSite('Web Phượng Hoàng Mới', 'phuonghoang-moi.example.vn');
    $trashed = psSite('Web Phượng Hoàng Cũ', 'phuonghoang-cu.example.vn');
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('ulid', $gone)->update(['deleted_at' => now()]);
    $admin->table('sites')->where('ulid', $trashed)->update(['deleted_at' => now()]);
    $super = psOperator('super_admin');

    expect(psOverview($super, 'phuong hoang')['customers'])->toBe(['Công ty Phượng Hoàng Mới'])
        ->and(psOverview($super, 'phuong hoang')['sites'])->toBe(['Web Phượng Hoàng Mới'])
        ->and(psOverview($super, 'phuonghoang-cu.example'))->not->toHaveKey('sites')
        ->and(psGroups($super, 'phuong hoang')['customers']->count)->toBe(1)
        ->and(psGroups($super, 'phuong hoang')['sites']->count)->toBe(1);
    $raw = (string) $this->actingAs($super)->getJson(psHost().'/search/quick?q=phuong+hoang')->assertOk()->getContent();
    expect($raw)->not->toContain($gone)->not->toContain($trashed)
        ->and($raw)->toContain($kept)->toContain($site);
});

it('goes on past a last row moved to the trash after its page was shown, and still leaves trashed rows out', function (): void {
    $customers = [];
    $sites = [];
    foreach (range(1, 12) as $i) {
        $customers[] = psCustomer("Công ty Kim Ngân {$i}");
        $sites[] = psSite("Web Kim Ngân {$i}");
    }
    $super = psOperator('super_admin');
    $q = SearchQuery::from('kim ngan');
    $search = app(PlatformSearch::class);
    $admin = DB::connection('pgsql_admin');

    foreach (['customers' => 'tenants', 'sites' => 'sites'] as $key => $table) {
        $first = psGroups($super, 'kim ngan')[$key];
        expect($first->hits)->toHaveCount(AdminSearch::PAGE_ROWS)->and($first->next)->not->toBeNull();
        // the page's last row goes to the trash, then «Xem thêm»
        $admin->table($table)->where('ulid', $first->next)->update(['deleted_at' => now()]);
        $rest = $search->more($q, $super, $key, $first->next);
        $shown = array_map(static fn (SearchHit $h): string => $h->title, $first->hits);
        $titles = array_map(static fn (SearchHit $h): string => $h->title, $rest->hits);
        expect($titles)->toHaveCount(12 - AdminSearch::PAGE_ROWS)
            ->and(array_intersect($titles, $shown))->toBe([])
            ->and($rest->next)->toBeNull()
            ->and($rest->count)->toBe(11);
    }
});

it('reads %, _ and \\ in the text as themselves, never as wildcards', function (): void {
    psCustomer('Giảm 50% hè');
    psCustomer('Giảm 500 hè');
    psCustomer('Mã_khuyến mãi');
    psCustomer('Mãxkhuyến mãi');
    psCustomer('Kho\\Hàng miền Bắc');
    psCustomer('KhoHàng miền Nam');
    psSite('Web giảm 50% hè');
    psSite('Web giảm 500 hè');
    psSite('Web mã_khuyến');
    psSite('Web mãxkhuyến');
    $super = psOperator('super_admin');

    expect(psOverview($super, 'giam 50%')['customers'])->toBe(['Giảm 50% hè'])
        ->and(psOverview($super, 'giam 50%')['sites'])->toBe(['Web giảm 50% hè'])
        ->and(psOverview($super, 'ma_khuyen')['customers'])->toBe(['Mã_khuyến mãi'])
        ->and(psOverview($super, 'ma_khuyen')['sites'])->toBe(['Web mã_khuyến'])
        ->and(psOverview($super, 'kho\\hang')['customers'])->toBe(['Kho\\Hàng miền Bắc'])
        // a text that is only wildcards finds nothing at all, not every row
        ->and(psOverview($super, '%%'))->toBe([])
        ->and(psOverview($super, '__'))->toBe([])
        ->and(psOverview($super, '\\\\'))->toBe([]);
    $this->actingAs($super)->getJson(psHost().'/search/quick?q='.urlencode('%_%'))->assertOk()->assertJsonPath('groups', []);
});

it('refuses an operator without the authenticator app on the JSON route, with no results', function (): void {
    $customer = psCustomer('Công ty Phượng Hoàng');
    $operator = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    $json = $this->actingAs($operator)->getJson(psHost().'/search/quick?q=phuong+hoang');
    $json->assertForbidden();
    expect((string) $json->getContent())->not->toContain($customer);
    // opened as a page: sent to the account's «Bảo mật» tab to turn the app on
    $page = $this->actingAs($operator)->get(psHost().'/search/quick?q=phuong+hoang');
    $page->assertRedirect(route('platform.account', ['tab' => 'security']).'#ac-h-tfa');
    expect((string) $page->getContent())->not->toContain($customer);
});

/** An open invitation to the platform, sent to nobody. */
function psInvite(string $name, string $email): void
{
    DB::connection('pgsql_admin')->table('platform_invitations')->insert([
        'ulid' => (string) Str::ulid(), 'name' => $name, 'email' => $email, 'role' => 'support',
        'token_hash' => hash('sha256', $email), 'sent_at' => now(), 'expires_at' => now()->addDays(7),
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** The super_admin who searches, under a name and address the staff tests never look for. */
function psSearcher(): User
{
    return psOperator('super_admin', 'Zed', 'zed@boss.test');
}

it('finds the platform’s staff by name, with or without accents, and by email, with their role', function (): void {
    psOperator('support', 'Đặng Văn Nam', 'nam.dang@hotro.test');
    psOperator('billing', 'Hồ Minh Châu', 'chau.ho@hotro.test');
    User::factory()->create(['name' => 'Đặng Văn Ngoài', 'email' => 'ngoai@hotro.test']); // no platform role
    $super = psSearcher();

    expect(psOverview($super, 'dang van')['staff'])->toBe(['Đặng Văn Nam'])
        ->and(psOverview($super, 'Đặng Văn')['staff'])->toBe(['Đặng Văn Nam'])
        ->and(psOverview($super, 'chau.ho@')['staff'])->toBe(['Hồ Minh Châu'])
        ->and(psOverview($super, 'hotro.test')['staff'])->toBe(['Đặng Văn Nam', 'Hồ Minh Châu']);

    $group = psGroups($super, 'dang van')['staff'];
    expect($group->label)->toBe('Nhân sự vận hành')
        ->and($group->count)->toBe(1)
        ->and($group->hits[0]->meta)->toBe('Nhân viên hỗ trợ · nam.dang@hotro.test')
        ->and($group->hits[0]->status)->toBeNull()
        ->and($group->hits[0]->url)->toBe(route('platform.staff.index', ['q' => 'Đặng Văn Nam']));
});

it('shows a person once, under the highest role they hold', function (): void {
    $both = psOperator('billing', 'Đặng Văn Nam');
    app(PlatformAccess::class)->onPlatform(fn () => $both->assignRole('super_admin'));

    $hits = psGroups(psSearcher(), 'dang van')['staff']->hits;
    expect($hits)->toHaveCount(1)->and($hits[0]->meta)->toStartWith('Quản trị nền tảng · ');
});

it('never puts an email into the address a staff row opens, in the drop-down either', function (): void {
    psOperator('support', 'Đặng Văn Nam', 'nam.dang@hotro.test');
    $super = psSearcher();

    $json = $this->actingAs($super)->getJson(psHost().'/search/quick?q=nam.dang%40hotro')->assertOk()->json();
    expect(array_column($json['groups'], 'key'))->toBe(['staff'])
        ->and($json['groups'][0]['hits'][0]['url'])->toBe(route('platform.staff.index', ['q' => 'Đặng Văn Nam']))
        ->not->toContain('@')->not->toContain('%40')->not->toContain('nam.dang');
});

it('opens the whole staff list for a person whose name is an address', function (): void {
    psOperator('support', 'ten.la.thu@hotro.test', 'khac@hotro.test');

    expect(psGroups(psSearcher(), 'ten.la.thu')['staff']->hits[0]->url)->toBe(route('platform.staff.index'));
});

it('shows the staff to an operator who holds only the right over them', function (): void {
    psOperator('billing', 'Đặng Văn Nam', 'nam.dang@hotro.test');
    $operator = psOperator('support', 'Zed', 'zed@boss.test');
    app(PlatformAccess::class)->onPlatform(fn () => Role::findByName('support')->givePermissionTo('platform.users.manage'));
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(PlatformAccess::class)->forgetMemo();
    $q = SearchQuery::from('dang van');
    $search = app(PlatformSearch::class);

    expect(array_column($search->overview($q, $operator), 'key'))->toContain('staff')
        ->and(array_column($search->quick($q, $operator), 'key'))->toContain('staff')
        ->and($search->more($q, $operator, 'staff', null)?->hits)->toHaveCount(1);
});

it('lists no open invitation', function (): void {
    psInvite('Lý Thị Mời', 'moi@hotro.test');
    psOperator('support', 'Lý Thị Thật', 'that@hotro.test');
    $super = psSearcher();

    expect(psOverview($super, 'ly thi')['staff'])->toBe(['Lý Thị Thật'])
        ->and(psOverview($super, 'moi@hotro'))->not->toHaveKey('staff');
});

it('gives an operator without the right over the staff no group, and reads no staff row for them', function (string $role): void {
    psOperator('support', 'Đặng Văn Nam', 'nam.dang@hotro.test');
    $operator = psOperator($role, 'Zed', 'zed@boss.test');
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    $q = SearchQuery::from('dang van');
    $search = app(PlatformSearch::class);

    expect(array_column($search->overview($q, $operator), 'key'))->not->toContain('staff')
        ->and(array_column($search->quick($q, $operator), 'key'))->not->toContain('staff')
        ->and($search->more($q, $operator, 'staff', null))->toBeNull()
        // the permission check reads the role tables; the staff reader alone joins them to the accounts
        ->and(implode("\n", $sql))->not->toMatch('/"users" as "s"/')->not->toContain('platform_invitations');
    // the same statements do show for who holds the right
    $search->overview($q, psOperator('super_admin', 'Yen', 'yen@boss.test'));
    expect(implode("\n", $sql))->toMatch('/"users" as "s"/');
})->with(['support', 'billing']);

it('walks every matching person with «Xem thêm», none twice, past one who left the staff meanwhile', function (): void {
    foreach (range(1, 28) as $i) {
        psOperator('support', "Kim Ngân {$i}", "kn{$i}@hotro.test");
    }
    $super = psSearcher();
    $q = SearchQuery::from('kim ngan');
    $search = app(PlatformSearch::class);
    $first = psGroups($super, 'kim ngan')['staff'];
    expect($first->hits)->toHaveCount(AdminSearch::PAGE_ROWS)->and($first->count)->toBe(28);

    // the last person shown loses their role before «Xem thêm»: their account still marks the place
    $last = User::query()->where('ulid', $first->next)->firstOrFail();
    app(PlatformAccess::class)->onPlatform(fn () => $last->syncRoles([]));

    $titles = array_map(static fn (SearchHit $h): string => $h->title, $first->hits);
    for ($next = $first->next; $next !== null; $next = $page->next) {
        $page = $search->more($q, $super, 'staff', $next);
        $titles = [...$titles, ...array_map(static fn (SearchHit $h): string => $h->title, $page->hits)];
    }
    expect($titles)->toBe(array_map(static fn (int $i): string => "Kim Ngân {$i}", range(1, 28)));

    // an unknown or malformed cursor reads the first page
    foreach ([(string) Str::ulid(), 'x', "\xff"] as $cursor) {
        expect($search->more($q, $super, 'staff', $cursor)->hits[0]->title)->toBe('Kim Ngân 1');
    }
});

it('reads %, _ and \\ typed for a staff member as themselves', function (): void {
    psOperator('support', 'Giảm 50% hè', 'a_b@hotro.test');
    psOperator('support', 'Giảm 500 hè', 'axb@hotro.test');
    $super = psSearcher();

    expect(psOverview($super, 'giam 50%')['staff'])->toBe(['Giảm 50% hè'])
        ->and(psOverview($super, 'a_b@hotro')['staff'])->toBe(['Giảm 50% hè']);
});

it('reads the same number of statements for 3 staff as for 30', function (): void {
    $super = psSearcher();
    $add = function (int $from, int $to): void {
        foreach (range($from, $to) as $i) {
            psOperator('support', "Lò Hơi {$i}");
        }
    };
    $measure = function () use ($super): int {
        psOverview($super, 'lo hoi'); // warm the shared caches
        app(PlatformAccess::class)->forgetMemo();

        return countQueries(fn () => expect(array_keys(psOverview($super, 'lo hoi')))->toBe(['staff']));
    };

    $add(1, 3);
    $few = $measure();
    $add(4, 30);

    expect($measure())->toBe($few);
});
