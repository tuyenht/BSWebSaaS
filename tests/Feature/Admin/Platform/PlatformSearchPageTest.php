<?php

use App\Modules\Admin\Http\Controllers\QuickSearchController;
use App\Modules\Admin\Livewire\Platform\SearchResults;
use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * «Kết quả tìm kiếm» on the console (Platform\SearchResults, route platform.search): the page the website
 * admin has, on the console's own search. Any operator opens it and sees only the groups of the screens
 * they may open; it answers on the console alone; no language filter; a website shows its status; the
 * per-minute limit is the drop-down's own; its queries do not grow with the matches. What the search finds
 * is PlatformSearchTest's; the shared page's own states are SearchResultsPageTest's.
 */

/**
 * The page opened with words, a cold request on warm caches (measured, see the budget tests below): 7, the
 * bell's unread count, and the matching staff with their count.
 */
const PSP_BUDGET_GET = 10;

/** One «Xem thêm»: the operator's roles, the cursor's row, the next rows, their count. */
const PSP_BUDGET_MORE = 5;

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // customer T1 (id 1) with websites A (a.test) and B (b.test)
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
});

function pspUrl(string $path): string
{
    return 'http://'.config('tenancy.platform_host').$path;
}

/** An operator with the authenticator app holding the platform role $role (super_admin, support, billing). */
function pspOperator(string $role): User
{
    // an address with no letters before the @: the factory's own holds any two letters now and then, and staff are found by it
    $user = User::factory()->withAuthenticatorApp()->create(['name' => 'Nhân viên', 'email' => hrtime(true).'@example.com']);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();
    RateLimiter::clear(QuickSearchController::limiterKey($user->id));

    return $user->fresh() ?? $user;
}

/** The platform role $role without $permission. */
function pspRevoke(string $role, string $permission): void
{
    app(PlatformAccess::class)->onPlatform(fn () => Role::findByName($role)->revokePermissionTo($permission));
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(PlatformAccess::class)->forgetMemo();
}

/** $count customers «$name 1…» and as many websites «Web $name 1…» (of customer 1). */
function pspData(string $name, int $count, int $from = 1): void
{
    $admin = DB::connection('pgsql_admin');
    $owner = User::factory()->create(['name' => 'Chủ chung']);
    foreach (range($from, $from + $count - 1) as $i) {
        $admin->table('tenants')->insert(['ulid' => (string) Str::ulid(), 'name' => "{$name} {$i}", 'status' => 'active', 'settings' => '{}',
            'owner_user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        pspSite("Web {$name} {$i}");
    }
}

function pspSite(string $name, string $status = 'active'): void
{
    DB::connection('pgsql_admin')->table('sites')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'name' => $name, 'status' => $status,
        'created_at' => now(), 'updated_at' => now()]);
}

/** $count members of the platform's staff, named «$name 1», «$name 2»… */
function pspStaff(string $name, int $count): void
{
    foreach (range(1, $count) as $i) {
        $person = User::factory()->create(['name' => "{$name} {$i}"]);
        app(PlatformAccess::class)->onPlatform(fn () => $person->assignRole('support'));
    }
    app(PlatformAccess::class)->forgetMemo();
}

/** The page as a Livewire component on the console for $user, opened at the address $query. */
function pspPage(User $user, array $query = []): Testable
{
    app(PlatformAccess::class)->forgetMemo();

    return Livewire::withQueryParams($query)->actingAs($user->fresh() ?? $user)->test(SearchResults::class);
}

/**
 * The groups the page draws, as key => row titles.
 *
 * @return array<string, list<string>>
 */
function pspShown(Testable $page): array
{
    $out = [];
    foreach ($page->viewData('shown') as $group) {
        $out[$group['key']] = array_column($group['rows'], 'title');
    }

    return $out;
}

it('keeps guests, website members and staff without the authenticator app out', function (): void {
    $this->get(pspUrl('/search?q=lo+hoi'))->assertRedirect(route('platform.login'));

    $member = User::factory()->withAuthenticatorApp()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'admin', ['users.manage', 'entries.view']));
    $this->actingAs($member->fresh())->get(pspUrl('/search?q=lo+hoi'))->assertForbidden();
    pspPage($member, ['q' => 'lo hoi'])->assertForbidden();

    $newcomer = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $newcomer->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $this->actingAs($newcomer->fresh())->get(pspUrl('/search?q=lo+hoi'))->assertRedirect(route('platform.account', ['tab' => 'security']).'#ac-h-tfa');
});

it('refuses every action of a page left open once its operator lost their platform role', function (Closure $act): void {
    pspData('Lò Hơi', 7);
    $operator = pspOperator('super_admin');
    $page = pspPage($operator, ['q' => 'lo hoi']);
    expect(pspShown($page))->toHaveKeys(['customers', 'sites']);

    app(PlatformAccess::class)->onPlatform(fn () => $operator->syncRoles([]));
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(PlatformAccess::class)->forgetMemo();
    test()->actingAs($operator->fresh());

    $act($page)->assertForbidden();
})->with([
    'typing' => [fn (Testable $page): Testable => $page->set('q', 'kim ngan')],
    '«Xem thêm»' => [fn (Testable $page): Testable => $page->call('showMore', 'customers')],
    'a group' => [fn (Testable $page): Testable => $page->call('pickType', 'sites')],
    'a language' => [fn (Testable $page): Testable => $page->call('pickLang', '')],
    '«Bỏ lọc»' => [fn (Testable $page): Testable => $page->call('clearFilters')],
    'the end of the wait' => [fn (Testable $page): Testable => $page->call('searchAgain')],
    'a plain refresh' => [fn (Testable $page): Testable => $page->call('$refresh')],
]);

it('opens in the console\'s frame at «Gõ từ khóa để tìm», in the board\'s words for the console', function (): void {
    $html = (string) $this->actingAs(pspOperator('super_admin'))->withSession(['locale' => 'vi'])->get(pspUrl('/search'))->assertOk()->getContent();
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    expect($html)->toContain('id="platform-sidebar"')
        ->and($dom->querySelector('title')?->textContent)->toContain('Kết quả tìm kiếm')
        ->and(trim((string) $dom->querySelector('main h1')?->textContent))->toBe('Kết quả tìm kiếm')
        ->and(trim((string) $dom->querySelector('main h1 + p')?->textContent))->toBe('Mọi thứ khớp từ khóa trong khách hàng, website, nhân sự vận hành và các màn của nền tảng — chỉ những gì bạn được xem.')
        // the field's example is the console's own, not the website page's
        ->and($dom->querySelector('#ks-q')?->getAttribute('placeholder'))->toBe('Ví dụ: tên khách hàng, tên miền')
        ->and(trim((string) $dom->querySelector('[data-ks-state="start"] p')?->textContent))->toBe('Tìm trong khách hàng, website, nhân sự vận hành và các màn của nền tảng. Ví dụ: tên khách hàng, tên miền.');
});

it('speaks the reader\'s language', function (string $locale, string $example): void {
    $html = (string) $this->actingAs(pspOperator('support'))->withSession(['locale' => $locale])->get(pspUrl('/search'))->assertOk()->getContent();
    expect(HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('#ks-q')?->getAttribute('placeholder'))->toBe($example);
})->with([
    ['en', "E.g. a customer's name, a domain name"],
    ['ja', '例: 顧客名、ドメイン名'],
    ['zh', '例如：客户名称、域名'],
]);

it('shows each operator the groups of the screens they may open, and no language filter', function (): void {
    pspData('Website Lò Hơi', 1);
    $super = pspPage(pspOperator('super_admin'), ['q' => 'website']);
    expect(pspShown($super))->toBe(['screens' => ['Website'], 'customers' => ['Website Lò Hơi 1'], 'sites' => ['Web Website Lò Hơi 1']]);
    $super->assertSet('lang', '')->assertDontSee(__('admin.search_page.lang_group'))
        ->assertSeeText('3 kết quả cho “website”');
    expect(array_column($super->viewData('shown'), 'label'))->toBe(['Màn', 'Khách hàng', 'Website'])
        ->and(array_column($super->viewData('shown'), 'icon'))->toBe(['ri-layout-4', 'ri-building-2', 'ri-window']);

    // customers only (billing may not open the websites), then websites only
    expect(array_keys(pspShown(pspPage(pspOperator('billing'), ['q' => 'lo hoi']))))->toBe(['customers']);
    $support = pspOperator('support');
    pspRevoke('support', 'platform.tenants.view');
    $page = pspPage($support, ['q' => 'lo hoi', 'type' => 'customers']);
    expect(array_keys(pspShown($page)))->toBe(['sites'])->and($page->get('type'))->toBe('');
    // a group they may not see is neither chosen nor read further
    $page->call('pickType', 'customers')->assertSet('type', '')->call('showMore', 'customers');
    expect(array_keys(pspShown($page)))->toBe(['sites']);

    // neither: their own screens are still found
    pspRevoke('support', 'platform.sites.view');
    expect(pspShown(pspPage($support, ['q' => 'lo hoi'])))->toBe([])
        ->and(pspShown(pspPage($support, ['q' => 'tai khoan'])))->toBe(['screens' => ['Tài khoản']]);
});

it('stops «Xem thêm» of a group whose right the operator lost since', function (): void {
    pspData('Lò Hơi', 7);
    $support = pspOperator('support');
    $page = pspPage($support, ['q' => 'lo hoi']);
    pspRevoke('support', 'platform.sites.view');
    $this->actingAs($support->fresh());

    $page->call('showMore', 'sites')->assertOk();
    expect(pspShown($page)['sites'])->toHaveCount(AdminSearch::PAGE_ROWS)
        ->and(collect($page->get('groups'))->firstWhere('key', 'sites')['next'])->toBeNull();
});

it('adds the next rows after the last one shown, and opens a group alone from the address', function (): void {
    pspData('Lò Hơi', 7);
    $operator = pspOperator('super_admin');
    $page = pspPage($operator, ['q' => 'lo hoi']);
    $first = pspShown($page);
    expect(array_map(count(...), $first))->toBe(['customers' => 5, 'sites' => 5]);
    $page->assertSeeText('14 kết quả cho “lo hoi”')->assertSeeText('Xem thêm 2 kết quả khách hàng')->assertSeeText('Xem thêm 2 kết quả website');

    $page->call('showMore', 'customers')->assertDispatched('ks-focus-new')->assertDontSeeText('Xem thêm 2 kết quả khách hàng');
    $all = pspShown($page)['customers'];
    expect($all)->toHaveCount(7)->and(array_unique($all))->toHaveCount(7)->and(array_slice($all, 0, 5))->toBe($first['customers'])
        ->and(pspShown($page)['sites'])->toBe($first['sites']);

    // «Loại»: the group alone, in full; «Bỏ lọc» brings the others back
    $page->call('pickType', 'sites')->assertSet('type', 'sites')->assertSeeText('Khớp 7 / 14 kết quả cho “lo hoi”');
    expect(array_map(count(...), pspShown($page)))->toBe(['sites' => 7]);
    $page->call('clearFilters')->assertSet('type', '');
    expect(array_keys(pspShown($page)))->toBe(['customers', 'sites']);

    $alone = pspPage($operator, ['q' => 'lo hoi', 'type' => 'sites']);
    expect(array_map(count(...), pspShown($alone)))->toBe(['sites' => 7]);
    foreach ($alone->viewData('shown')[0]['rows'] as $row) {
        expect($row['url'])->toMatch('#/sites/[0-9A-Z]{26}$#');
    }
});

it('counts to «100+» and never keeps more rows than the search counts', function (): void {
    pspData('Lò Hơi', AdminSearch::CAP + 25);
    $page = pspPage(pspOperator('billing'), ['q' => 'lo hoi']);
    $page->assertSeeText('100+ kết quả cho “lo hoi”')->assertSeeText('Xem thêm 95+ kết quả khách hàng');
    for ($i = 0; $i < 10 && $page->get('groups')[0]['next'] !== null; $i++) {
        $page->call('showMore', 'customers');
    }
    expect($page->get('groups')[0]['next'])->toBeNull()
        ->and(count($page->get('groups')[0]['hits']))->toBeGreaterThanOrEqual(AdminSearch::CAP)->toBeLessThan(AdminSearch::CAP + AdminSearch::MORE_ROWS);
    $page->assertDontSeeText('Xem thêm');
});

it('takes the console\'s own group keys only, and nothing the browser sets', function (): void {
    pspData('Lò Hơi', 1);
    $page = pspPage(pspOperator('super_admin'), ['q' => 'lo hoi', 'type' => 'products', 'lang' => 'vi']);
    $page->assertSet('type', '')->assertSet('lang', '');
    expect(array_keys(pspShown($page)))->toBe(['customers', 'sites']);

    // the website page's groups and anything else are refused
    foreach (['products', 'members', 'settings', 'type:pages', "sites\x00", ''] as $key) {
        $page->call('showMore', $key)->assertHasErrors('key');
    }
    $page->call('pickType', 'products')->assertHasErrors('key');
    $page->call('pickLang', 'vi')->assertHasErrors('code');
    foreach (['type' => 'sites', 'lang' => 'vi', 'groups' => [], 'limited' => true] as $name => $value) {
        expect(fn () => $page->set($name, $value))->toThrow(CannotUpdateLockedPropertyException::class);
    }
    $page->set('q', str_repeat('a', SearchQuery::MAX_LENGTH + 1))->assertHasNoErrors();
    expect(mb_strlen($page->get('q')))->toBe(SearchQuery::MAX_LENGTH);
});

it('shows a website\'s status in the board\'s words, and none on a customer or a screen', function (): void {
    pspData('Lò Hơi', 1);
    pspSite('Lò Hơi tạm', 'suspended');
    pspSite('Lò Hơi đang tạo', 'provisioning');
    pspSite('Lò Hơi cũ', 'archived');
    pspSite('Lò Hơi nghỉ', 'paused');
    $page = pspPage(pspOperator('super_admin'), ['q' => 'lo hoi']);
    $groups = collect($page->viewData('shown'))->keyBy('key');

    expect(array_column($groups['sites']['rows'], 'statusText', 'title'))->toEqualCanonicalizing([
        'Web Lò Hơi 1' => 'Đang chạy', 'Lò Hơi tạm' => 'Tạm ngưng', 'Lò Hơi đang tạo' => 'Đang chuẩn bị', 'Lò Hơi cũ' => 'Lưu trữ',
        'Lò Hơi nghỉ' => 'Tạm dừng',
    ])->and(array_column($groups['customers']['rows'], 'statusText'))->toBe([null]);
    $dom = HTMLDocument::createFromString((string) $page->html(), LIBXML_NOERROR);
    expect($dom->querySelectorAll('[data-ks-row] [data-s]'))->toHaveCount(5)
        ->and(trim((string) $dom->querySelector('[data-ks-row] [data-s="suspended"]')?->textContent))->toBe('Tạm ngưng');
});

it('says when nothing is found', function (): void {
    pspPage(pspOperator('super_admin'), ['q' => 'zzqxw'])->assertSeeHtml('data-ks-state="none"')
        ->assertSeeText('Không thấy kết quả cho “zzqxw”')->assertSeeText('Thử từ ngắn hơn, bỏ dấu, hoặc kiểm tra lỗi gõ.');
});

it('says that a website needs three letters or digits in a row, to who may see websites', function (): void {
    $hint = 'Website chỉ tìm được khi từ khóa có ít nhất ba chữ hoặc số liền nhau';
    pspData('VN', 1);
    $operator = pspOperator('super_admin');

    // the customers are found: the line stands above the groups
    $found = pspPage($operator, ['q' => 'VN']);
    expect(array_keys(pspShown($found)))->toBe(['customers']);
    expect(HTMLDocument::createFromString((string) $found->html(), LIBXML_NOERROR)->querySelector('[data-ks-hint][role="note"]')?->textContent)->toContain($hint);
    $found->call('pickType', 'customers')->assertSet('type', 'customers')->assertSeeHtml('data-ks-hint')->assertSeeText($hint);
    // nothing is found: the line takes the place of «Thử từ ngắn hơn»
    pspPage($operator, ['q' => 'zq'])->assertSeeHtml('data-ks-state="none"')->assertSeeText($hint)->assertDontSeeText('Thử từ ngắn hơn')->assertDontSeeHtml('data-ks-hint');
    // enough letters, nothing typed, or no right to see websites: no such line
    pspPage($operator, ['q' => 'VN 1 Web'])->assertDontSeeText($hint);
    pspPage($operator)->assertDontSeeText($hint);
    pspRevoke('support', 'platform.sites.view');
    pspPage(pspOperator('support'), ['q' => 'zq'])->assertSeeHtml('data-ks-state="none"')->assertDontSeeText($hint)->assertSeeText('Thử từ ngắn hơn');
});

it('shares the drop-down\'s allowance: what one spends, the other no longer has', function (): void {
    pspData('Lò Hơi', 1);
    $operator = pspOperator('super_admin');
    $key = QuickSearchController::limiterKey($operator->id);
    $open = fn (): string => (string) $this->actingAs($operator)->withSession(['locale' => 'vi'])->get(pspUrl('/search?q=lo+hoi'))->assertOk()->getContent();

    expect($open())->toContain('data-ks-row')->and(RateLimiter::attempts($key))->toBe(1);
    $this->actingAs($operator)->getJson(pspUrl('/search/quick?q=lo+hoi'))->assertOk();
    expect(RateLimiter::attempts($key))->toBe(2);
    for ($i = 2; $i < QuickSearchController::PER_MINUTE; $i++) {
        RateLimiter::hit($key, 60);
    }

    expect($open())->toContain('data-ks-state="limit"', 'Mỗi phút chỉ tìm được 60 lần.')->not->toContain('data-ks-row');
    $this->actingAs($operator)->getJson(pspUrl('/search/quick?q=lo+hoi'))->assertStatus(429);
});

it('shows «Tìm hơi nhanh» past the limit with nothing searched and the words kept, then searches again', function (): void {
    pspData('Lò Hơi', 1);
    $operator = pspOperator('super_admin');
    $key = QuickSearchController::limiterKey($operator->id);
    $page = pspPage($operator, ['q' => 'lo hoi']);
    for ($i = 1; $i < QuickSearchController::PER_MINUTE; $i++) {
        RateLimiter::hit($key, 60);
    }

    $page->set('q', 'lo ho')->assertSet('limited', true)->assertSet('groups', [])->assertSet('q', 'lo ho')
        ->assertSeeHtml('data-ks-state="limit"')->assertDontSeeHtml('data-ks-row');
    RateLimiter::clear($key);
    $page->call('searchAgain')->assertSet('limited', false)->assertSeeHtml('data-ks-row');
});

it('takes an update as the page\'s script sends it, and refuses it once the operator lost their platform role', function (): void {
    pspData('Lò Hơi', 7);
    $operator = pspOperator('super_admin');
    $html = (string) $this->actingAs($operator)->get(pspUrl('/search?q=lo+hoi'))->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $found);
    $snapshot = collect($found[1])->map(fn (string $raw): string => html_entity_decode($raw, ENT_QUOTES))
        ->first(fn (string $json): bool => (json_decode($json, true)['memo']['name'] ?? '') === 'admin.platform.search-results');
    $send = function (array $call) use ($operator, $snapshot) {
        app(PlatformAccess::class)->forgetMemo();
        $response = $this->actingAs($operator->fresh())->withHeader('X-Livewire', '1')->postJson(pspUrl('/livewire/update'), ['components' => [
            ['snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => $call[0], 'params' => $call[1], 'metadata' => []]]],
        ]]);
        $this->flushHeaders();

        return $response;
    };

    $more = (string) $send(['showMore', ['customers']])->assertOk()->json('components.0.effects.html');
    expect(substr_count($more, 'data-ks-row'))->toBe(7 + AdminSearch::PAGE_ROWS);

    app(PlatformAccess::class)->onPlatform(fn () => $operator->syncRoles([]));
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $send(['showMore', ['customers']])->assertForbidden();
    $send(['$refresh', []])->assertForbidden();
});

it('answers on the console alone: nothing inside a website\'s context', function (): void {
    pspData('Lò Hơi', 7);
    $operator = pspOperator('super_admin');
    app(Tenancy::class)->enter(1, fn () => pspPage($operator, ['q' => 'lo hoi'])->assertNotFound());

    $page = pspPage($operator, ['q' => 'lo hoi']);
    app(Tenancy::class)->enter(1, fn () => $page->call('showMore', 'customers')->assertNotFound());

    $onSite = $this->actingAs($operator)->get('http://a.test/search?q=lo+hoi');
    expect((string) $onSite->getContent())->not->toContain('Lò Hơi 1');
});

it('opens the page on a flat query budget whatever the number of matches', function (int $count): void {
    pspData('Website Lò Hơi', $count);
    pspStaff('Website người giữ', $count);
    $operator = pspOperator('super_admin');
    // warm the shared caches (permissions) as a second visit would find them; the per-request memo starts empty
    $this->actingAs($operator)->withSession(['locale' => 'vi'])->get(pspUrl('/search?q=website'))->assertOk();
    app(PlatformAccess::class)->forgetMemo();

    $queries = countQueries(fn () => $this->actingAs($operator)->withSession(['locale' => 'vi'])->get(pspUrl('/search?q=website'))->assertOk()
        ->assertSee('ksg-screens-', false)->assertSee('ksg-customers-', false)->assertSee('ksg-sites-', false)->assertSee('ksg-staff-', false));

    expect($queries)->toBeLessThanOrEqual(PSP_BUDGET_GET);
})->with([3, 30]);

it('asks for the right to see websites on a short text within the same budget', function (): void {
    pspData('VN', 3);
    $operator = pspOperator('support');
    $this->actingAs($operator)->withSession(['locale' => 'vi'])->get(pspUrl('/search?q=VN'))->assertOk();
    app(PlatformAccess::class)->forgetMemo();

    $queries = countQueries(fn () => $this->actingAs($operator)->withSession(['locale' => 'vi'])->get(pspUrl('/search?q=VN'))->assertOk()
        ->assertSee('data-ks-hint', false));

    expect($queries)->toBeLessThanOrEqual(PSP_BUDGET_GET);
});

it('reads only the group\'s next rows on «Xem thêm», on a flat query budget', function (int $more): void {
    pspData('Lò Hơi', AdminSearch::PAGE_ROWS + $more);
    $operator = pspOperator('super_admin');
    $page = pspPage($operator, ['q' => 'lo hoi']);
    app(PlatformAccess::class)->forgetMemo();

    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    $queries = countQueries(fn () => $page->call('showMore', 'customers'));

    expect(pspShown($page)['customers'])->toHaveCount(AdminSearch::PAGE_ROWS + min($more, AdminSearch::MORE_ROWS))
        ->and($queries)->toBeLessThanOrEqual(PSP_BUDGET_MORE)
        // the websites are not read again, and no row is skipped by an OFFSET
        ->and(implode("\n", $sql))->not->toMatch('/from "?sites"?\b/')->not->toMatch('/\boffset\b/i');
})->with([3, 30]);

it('draws the staff group after customers and websites, and «Xem thêm» adds its next people', function (): void {
    pspData('Lò Hơi', 1);
    pspStaff('Lò Hơi người', 7);
    $page = pspPage(pspOperator('super_admin'), ['q' => 'lo hoi']);

    $shown = $page->viewData('shown');
    expect(array_column($shown, 'key'))->toBe(['customers', 'sites', 'staff'])
        ->and($shown[2]['label'])->toBe('Nhân sự vận hành')
        ->and($shown[2]['icon'])->toBe('ri-user-star')
        ->and($shown[2]['rows'][0]['statusText'])->toBeNull();
    $page->assertSeeText('Xem thêm 2 kết quả nhân sự vận hành')->call('showMore', 'staff');
    expect(pspShown($page)['staff'])->toHaveCount(7);
});
