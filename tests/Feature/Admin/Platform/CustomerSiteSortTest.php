<?php

use App\Modules\Admin\Livewire\Platform\Sites\Index as SitesIndex;
use App\Modules\Admin\Livewire\Platform\Tenants\Index as CustomersIndex;
use App\Modules\Admin\Support\Customers\CustomerDirectory;
use App\Modules\Admin\Support\Sites\SiteDirectory;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * «Sắp xếp» on the console's customer list (board 03: Mới tham gia trước · Tên A → Z · Nhiều website
 * trước) and website list (board 04: Mới tạo trước · Tên A → Z · Theo khách hàng (A → Z)). Names sort in
 * the Vietnamese alphabet (ICU vi-VN), which the database's own en_US collation does not: there "Đặng"
 * comes before "Dũng", in Vietnamese after every "D…", and "Dũng" before "Dương" (u before ư). Every order
 * pages by the last row seen, one row a page here, forward and back, each row exactly once, with and
 * without a search; an order the list does not know reads as the default, and a changed order starts from
 * the first page.
 */

beforeEach(function (): void {
    truncateRbac();
    DB::connection('pgsql_admin')->statement('truncate users, audit_logs restart identity cascade');
    seedTenancy(); // customer T1 (id 1) with websites A (1) and B (2)
    deleteAllPlans();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    $this->app->instance('request', Request::create('http://'.config('tenancy.platform_host').'/sites'));

    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', 1)->update(['ulid' => (string) Str::ulid(), 'name' => 'Bảo', 'created_at' => now()->subDays(10)]);
    foreach ([1, 2] as $id) {
        $admin->table('sites')->where('id', $id)->update(['ulid' => (string) Str::ulid(), 'created_at' => now()->subDays(10)]);
    }
    // customers (id 2..6), each a day newer than the one before; «Âu» is in the trash
    $days = 9;
    foreach (['Cơ khí Đặng', 'Cơ khí Dương', 'Cơ khí Dũng', 'Cơ khí An', 'Âu'] as $name) {
        $admin->table('tenants')->insert([
            'ulid' => (string) Str::ulid(), 'name' => $name, 'status' => 'active', 'settings' => '{}',
            'created_at' => now()->subDays($days), 'updated_at' => now(), 'deleted_at' => $name === 'Âu' ? now() : null,
        ]);
        $days--;
    }
    // websites (id 3..): by customer, the last one of Cơ khí Dương in the trash
    $sites = [[2, 'Dương'], [3, 'Dũng'], [3, 'Đặng'], [4, 'An'], [4, 'Dương'], [6, 'Zeta'], [3, 'Đã xoá']];
    foreach ($sites as $i => [$tenant, $name]) {
        $admin->table('sites')->insert([
            'ulid' => (string) Str::ulid(), 'tenant_id' => $tenant, 'name' => $name, 'status' => 'active',
            'created_at' => now()->subHours(100 - $i), 'updated_at' => now(), 'deleted_at' => $name === 'Đã xoá' ? now() : null,
        ]);
    }
});

function sortStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/**
 * Every row of the list, one page of $per at a time, forward to the end and then back to the start
 * from the last page, as $read turns them ($read($after, $before) → page).
 *
 * @param  Closure(string, string): array{rows: Collection<int, mixed>, older: string|null, newer: string|null}  $read
 * @param  Closure(mixed): string  $label
 * @return array{forward: list<string>, back: list<string>}
 */
function sortWalk(Closure $read, Closure $label): array
{
    $forward = [];
    $after = '';
    $last = null;
    do {
        $page = $read($after, '');
        array_push($forward, ...$page['rows']->map($label)->all());
        $last = $page;
        $after = $page['older'] ?? '';
    } while ($after !== '' && count($forward) < 100);

    $back = array_reverse($last['rows']->map($label)->all());
    $before = $last['newer'] ?? '';
    while ($before !== '' && count($back) < 100) {
        $page = $read('', $before);
        array_push($back, ...array_reverse($page['rows']->map($label)->all()));
        $before = $page['newer'] ?? '';
    }

    return ['forward' => $forward, 'back' => array_reverse($back)];
}

it('sorts the customers newest first, by name in the Vietnamese alphabet, or by most live websites', function (string $sort, string $search, array $expected): void {
    $directory = app(CustomerDirectory::class);

    $whole = $directory->page($search, '', [], 50, '', '', $sort)['rows']->pluck('name')->all();
    $walk = sortWalk(fn (string $after, string $before): array => $directory->page($search, '', [], 1, $after, $before, $sort), fn ($t): string => $t->name);

    expect($whole)->toBe($expected)
        ->and($walk['forward'])->toBe($expected)
        ->and($walk['back'])->toBe($expected);
})->with([
    'newest first' => ['new', '', ['Cơ khí An', 'Cơ khí Dũng', 'Cơ khí Dương', 'Cơ khí Đặng', 'Bảo']],
    'name A → Z' => ['az', '', ['Bảo', 'Cơ khí An', 'Cơ khí Dũng', 'Cơ khí Dương', 'Cơ khí Đặng']],
    // two websites each (by name), then one, then none
    'most websites first' => ['sites', '', ['Bảo', 'Cơ khí Dũng', 'Cơ khí Dương', 'Cơ khí Đặng', 'Cơ khí An']],
    'most websites first, searched (trigram)' => ['sites', 'khí', ['Cơ khí Dũng', 'Cơ khí Dương', 'Cơ khí Đặng', 'Cơ khí An']],
    'name A → Z, searched (word starts)' => ['az', 'c', ['Cơ khí An', 'Cơ khí Dũng', 'Cơ khí Dương', 'Cơ khí Đặng']],
    'an order the list does not know: newest first' => ['zz', '', ['Cơ khí An', 'Cơ khí Dũng', 'Cơ khí Dương', 'Cơ khí Đặng', 'Bảo']],
]);

it('sorts the websites newest first, by name in the Vietnamese alphabet, or by customer then name', function (string $sort, string $search, array $expected): void {
    $directory = app(SiteDirectory::class);
    $label = fn ($s): string => $s->name.' @ '.$s->tenant->name;

    $whole = $directory->page($search, '', [], [], 50, '', '', [], $sort)['rows']->map($label)->all();
    $walk = sortWalk(fn (string $after, string $before): array => $directory->page($search, '', [], [], 1, $after, $before, [], $sort), $label);

    expect($whole)->toBe($expected)
        ->and($walk['forward'])->toBe($expected)
        ->and($walk['back'])->toBe($expected);
})->with([
    'newest first' => ['new', '', ['Zeta @ Âu', 'Dương @ Cơ khí Dũng', 'An @ Cơ khí Dũng', 'Đặng @ Cơ khí Dương', 'Dũng @ Cơ khí Dương', 'Dương @ Cơ khí Đặng', 'B @ Bảo', 'A @ Bảo']],
    // the two «Dương» by id
    'name A → Z' => ['az', '', ['A @ Bảo', 'An @ Cơ khí Dũng', 'B @ Bảo', 'Dũng @ Cơ khí Dương', 'Dương @ Cơ khí Đặng', 'Dương @ Cơ khí Dũng', 'Đặng @ Cơ khí Dương', 'Zeta @ Âu']],
    // a customer in the trash still has its websites listed, in its place in the alphabet (Â after A, before B)
    'by customer' => ['kh', '', ['Zeta @ Âu', 'A @ Bảo', 'B @ Bảo', 'An @ Cơ khí Dũng', 'Dương @ Cơ khí Dũng', 'Dũng @ Cơ khí Dương', 'Đặng @ Cơ khí Dương', 'Dương @ Cơ khí Đặng']],
    'by customer, searched' => ['kh', 'dung', ['An @ Cơ khí Dũng', 'Dương @ Cơ khí Dũng', 'Dũng @ Cơ khí Dương']],
    'name A → Z, searched' => ['az', 'duong', ['Dũng @ Cơ khí Dương', 'Dương @ Cơ khí Đặng', 'Dương @ Cơ khí Dũng', 'Đặng @ Cơ khí Dương']],
    'an order the list does not know: newest first' => ['zz', '', ['Zeta @ Âu', 'Dương @ Cơ khí Dũng', 'An @ Cơ khí Dũng', 'Đặng @ Cơ khí Dương', 'Dũng @ Cơ khí Dương', 'Dương @ Cơ khí Đặng', 'B @ Bảo', 'A @ Bảo']],
]);

it('keeps the order in the address, drops one it does not know, and starts again from the first page on a change', function (string $component, string $other): void {
    $staff = sortStaff();
    $page = Livewire::actingAs($staff)->withQueryParams(['sort' => 'nope'])->test($component)->assertSet('sort', 'new');
    $after = (string) Str::ulid();

    $page->set('after', $after)->call('setSort', $other)->assertSet('sort', $other)->assertSet('after', '')->assertSet('before', '');
    $page->set('before', $after)->set('sort', 'az')->assertSet('sort', 'az')->assertSet('before', '');
    $page->set('sort', 'bogus')->assertSet('sort', 'new');
    $page->call('setSort', 'bogus')->assertSet('sort', 'new');

    // the menu: the order in force checked, the button tinted only off the default
    $page->call('setSort', $other)
        ->assertSeeHtml('aria-checked="true"')
        ->assertSeeHtml('data-sort="'.$other.'" data-act="1"');
    Livewire::actingAs($staff)->withQueryParams(['sort' => $other])->test($component)->assertSet('sort', $other);
})->with([
    'customers' => [CustomersIndex::class, 'sites'],
    'websites' => [SitesIndex::class, 'kh'],
]);

it('reads each order of both lists in the same number of queries as the default, however many rows', function (): void {
    $staff = sortStaff();
    $host = 'http://'.config('tenancy.platform_host');
    $count = function (string $path) use ($staff): int {
        $this->actingAs($staff)->get($path)->assertOk(); // warm up: grants, settings

        return countQueries(fn () => $this->actingAs($staff)->get($path)->assertOk());
    };
    $measure = fn (): array => [
        'customers' => array_map(fn (string $sort): int => $count($host.'/tenants?sort='.$sort), CustomerDirectory::SORTS),
        'websites' => array_map(fn (string $sort): int => $count($host.'/sites?sort='.$sort), SiteDirectory::SORTS),
    ];

    $few = $measure();
    $admin = DB::connection('pgsql_admin');
    for ($i = 0; $i < 12; $i++) {
        $tenant = (int) $admin->table('tenants')->insertGetId(['ulid' => (string) Str::ulid(), 'name' => 'Thêm '.$i, 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $admin->table('sites')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => $tenant, 'name' => 'Thêm '.$i, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }
    $many = $measure();

    expect($few['customers'])->toBe(array_fill(0, 3, $few['customers'][0]))
        ->and($few['websites'])->toBe(array_fill(0, 3, $few['websites'][0]))
        ->and($many)->toBe($few);
});

it('pages two customers of the same name under «Tên A → Z» once each, in id order', function (): void {
    $admin = DB::connection('pgsql_admin');
    // a second «Bảo» (the seeded one is id 1): the two tie on the name, so only the id tells them apart
    $admin->table('tenants')->insert([
        'ulid' => (string) Str::ulid(), 'name' => 'Bảo', 'status' => 'active', 'settings' => '{}',
        'created_at' => now()->subDays(20), 'updated_at' => now(),
    ]);
    $twin = (int) $admin->table('tenants')->where('name', 'Bảo')->max('id');
    $directory = app(CustomerDirectory::class);
    $label = fn ($t): string => $t->name.' #'.$t->getKey();
    $expected = ['Bảo #1', 'Bảo #'.$twin, 'Cơ khí An #5', 'Cơ khí Dũng #4', 'Cơ khí Dương #3', 'Cơ khí Đặng #2'];

    $walk = sortWalk(fn (string $after, string $before): array => $directory->page('', '', [], 1, $after, $before, CustomerDirectory::SORT_AZ), $label);

    expect($twin)->toBeGreaterThan(1)
        ->and($walk['forward'])->toBe($expected)
        ->and($walk['back'])->toBe($expected);
});
