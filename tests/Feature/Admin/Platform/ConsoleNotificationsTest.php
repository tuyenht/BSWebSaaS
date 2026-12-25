<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Platform\NotificationBell;
use App\Modules\Admin\Livewire\Platform\Notifications;
use App\Modules\Admin\Support\NotificationLink;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\PlatformNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * The platform console's bell and «Thông báo» page: the website's own bell and page, reading the
 * platform's notices. Staff see their own, of the kinds whose right they hold now; every request asks
 * again; the bell costs a console page one bounded count, and nothing for staff no kind is for.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_notifications restart identity');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi'); // Livewire::test renders outside the locale middleware
});

function cntStaff(string $role = 'super_admin'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** @param  array<string, mixed>  $data */
function cntNotice(User $user, string $kind = 'promotion.submitted', array $data = [], bool $read = false): string
{
    $ulid = (string) Str::ulid();
    DB::connection('pgsql_admin')->table('platform_notifications')->insert([
        'ulid' => $ulid, 'user_id' => $user->id, 'kind' => $kind, 'read_at' => $read ? now() : null, 'created_at' => now(),
        'data' => json_encode($data + ['promotion' => (string) Str::ulid(), 'name' => 'Chào hè', 'actor' => 'Chị Hà', 'starts_at' => '2027-01-05T00:00:00+07:00']),
    ]);

    return $ulid;
}

function cntUnread(string $ulid): bool
{
    return DB::connection('pgsql_admin')->table('platform_notifications')->where('ulid', $ulid)->whereNull('read_at')->exists();
}

function cntUrl(string $path): string
{
    return 'http://'.config('tenancy.platform_host').$path;
}

it('shows the unread count on the console\'s bell, and the newest notices once the panel opens', function (): void {
    $me = cntStaff();
    cntNotice($me, data: ['name' => 'Tết Đinh Mùi']);
    cntNotice($me, read: true);
    cntNotice(cntStaff(), data: ['name' => 'Của người khác']);

    $this->actingAs($me)->withSession(['locale' => 'vi'])->get(cntUrl('/tenants'))->assertOk()
        ->assertSee('wire:name="admin.platform.notification-bell"', false)
        ->assertSee('<span class="ntf-badge" aria-hidden="true">1</span>', false)
        ->assertDontSee('Tết Đinh Mùi'); // the list is read only when the panel opens

    Livewire::actingAs($me)->test(NotificationBell::class)->call('load')
        ->assertSee('Chị Hà gửi khuyến mại «Tết Đinh Mùi» chờ duyệt, bắt đầu ngày 05/01/2027.')
        ->assertDontSee('Của người khác')
        ->assertSee('href="'.route('platform.notifications').'"', false)
        ->call('readAll')->assertDispatched('bs-toast', text: 'Đã đánh dấu đã đọc 1 thông báo')
        ->assertDontSee('ntf-badge', false);
});

it('caps the console\'s badge and tab counts at 99+', function (): void {
    $me = cntStaff();
    DB::connection('pgsql_admin')->statement(<<<'SQL'
        INSERT INTO platform_notifications (ulid, user_id, kind, data)
        SELECT lpad(i::text, 26, '0'), ?, 'promotion.submitted', '{"name":"K"}' FROM generate_series(1, 120) i
        SQL, [$me->id]);

    $html = (string) $this->actingAs($me)->withSession(['locale' => 'vi'])->get(cntUrl('/notifications'))->assertOk()
        ->assertSee('<span class="ntf-badge" aria-hidden="true">99+</span>', false)->assertSee('Đang hiện 8 / 99+ thông báo')->getContent();
    expect($html)->toMatch('~id="tb-tab-tat-ca".*?>99\+</span>~s')->toMatch('~id="tb-tab-chua-doc".*?>99\+</span>~s');
});

it('lists the notices by day under two tabs, with the reason of a rejection', function (): void {
    $me = cntStaff();
    cntNotice($me, 'promotion.rejected', ['name' => 'Giảm sâu', 'note' => 'Vượt ngân sách quý.']);
    cntNotice($me, 'promotion.approved', ['name' => 'Chào xuân'], read: true);

    $html = (string) $this->actingAs($me)->withSession(['locale' => 'vi'])->get(cntUrl('/notifications'))->assertOk()
        ->assertSee('Chị Hà từ chối khuyến mại «Giảm sâu».')->assertSee('Lý do: Vượt ngân sách quý.')
        ->assertSee('Chị Hà đã duyệt khuyến mại «Chào xuân», bắt đầu ngày 05/01/2027.')
        ->assertSee('Khuyến mại · ')->assertSee('>Hôm nay</h2>', false)
        ->assertDontSee('id="tb-tab-duyet-bai"', false)->assertDontSee('Chờ backend')->getContent();
    expect($html)->toMatch('~id="tb-tab-tat-ca".*?>2</span>~s')->toMatch('~id="tb-tab-chua-doc".*?>1</span>~s');

    Livewire::actingAs($me)->test(Notifications::class)->call('show', 'chua-doc')
        ->assertSee('Giảm sâu')->assertDontSee('Chào xuân')->call('show', 'duyet-bai')->assertStatus(404);
});

it('gives each promotion notice a shape and a colour of its own, and a search hint of the console', function (string $kind, string $icon, string $tone): void {
    $me = cntStaff();
    cntNotice($me, $kind);
    preg_match('~\sd="([^"]+)"~', Blade::render('<x-bs-admin::icon :name="$icon" />', ['icon' => $icon]), $shape);

    $html = Livewire::actingAs($me)->test(Notifications::class)->assertSee('Tết 2027, Trần Minh Thư…')->assertDontSee('máy phay 5 trục')->html();
    // without Livewire's block markers
    $html = (string) preg_replace('~<!--\[if (?:END)?BLOCK\]><!\[endif\]-->~', '', $html);
    expect($shape[1] ?? '')->not->toBe('')
        ->and($html)->toMatch('~<span class="[^"]*\b'.$tone.'\b[^"]*"[^>]*>\s*<svg[^>]*>\s*<path[^>]*\bd="'.preg_quote($shape[1], '~').'"~');
})->with([
    'waiting' => ['promotion.submitted', 'ri-coupon-3', 'bg-warning-soft'],
    'approved' => ['promotion.approved', 'ri-checkbox-circle-line', 'bg-success-soft'],
    'rejected' => ['promotion.rejected', 'ri-close-circle', 'bg-danger-soft'],
]);

it('loads more by eight, searches the facts, and marks read with undo', function (): void {
    $me = cntStaff();
    $first = cntNotice($me, data: ['name' => 'Tết Đinh Mùi']);
    foreach (range(1, 9) as $i) {
        cntNotice($me, data: ['name' => "Đợt {$i}"]);
    }

    $page = Livewire::actingAs($me)->test(Notifications::class)
        ->assertSee('Đang hiện 8 / 10 thông báo')->assertDontSee('Tết Đinh Mùi')
        ->call('more')->assertSee('Tết Đinh Mùi')->assertSee('Đã hiện hết thông báo trong 90 ngày qua (10).')
        ->set('q', 'dinh mui')->assertSee('Tết Đinh Mùi')->assertDontSee('Đợt 1')
        ->set('q', 'khong co')->assertSee('Không có thông báo nào khớp «khong co»')
        ->call('clearSearch')->call('read', $first)->assertSee('Hoàn tác');
    expect(cntUnread($first))->toBeFalse();

    $page->call('undo');
    expect(cntUnread($first))->toBeTrue();

    $page->call('readAll')->assertSee('Đã đánh dấu đã đọc 10 thông báo.');
    expect(cntUnread($first))->toBeFalse();
    $page->call('undo');
    expect(cntUnread($first))->toBeTrue();
});

it('answers another person\'s public id like one that is gone, and changes nothing', function (): void {
    $me = cntStaff();
    $theirs = cntNotice(cntStaff());

    Livewire::actingAs($me)->test(NotificationBell::class)->call('open', $theirs)
        ->assertDispatched('bs-toast', text: __('admin.bell.gone'))->assertNoRedirect()->call('readAll');
    Livewire::actingAs($me)->test(Notifications::class)->call('open', $theirs)->assertSee(__('admin.bell.gone'))
        ->call('read', $theirs)->assertSee(__('admin.bell.gone'))->call('readAll');
    Livewire::actingAs($me)->test(NotificationBell::class)->call('open', '1 or 1=1')->assertStatus(422);

    expect(cntUnread($theirs))->toBeTrue();
});

it('asks for the console right on every request, once the page is already open', function (): void {
    $me = cntStaff();
    $ulid = cntNotice($me);
    $bell = Livewire::actingAs($me)->test(NotificationBell::class);
    $page = Livewire::actingAs($me)->test(Notifications::class);
    app(PlatformAccess::class)->onPlatform(fn () => $me->fresh()->syncRoles([]));
    app(PlatformAccess::class)->forgetMemo();
    $this->actingAs($me->fresh());

    foreach (['load', 'readAll'] as $action) {
        (clone $bell)->call($action)->assertStatus(403);
    }
    (clone $bell)->call('open', $ulid)->assertStatus(403);
    foreach (['more', 'readAll', 'undo', 'clearSearch', 'dismissToast'] as $action) {
        (clone $page)->call($action)->assertStatus(403);
    }
    (clone $page)->call('show', 'chua-doc')->assertStatus(403);
    (clone $page)->call('open', $ulid)->assertStatus(403);
    (clone $page)->call('read', $ulid)->assertStatus(403);
    (clone $page)->set('q', 'he')->assertStatus(403);
    expect(cntUnread($ulid))->toBeTrue();
});

it('is closed to a website\'s owner, on the console and on the website', function (): void {
    $owner = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($owner, 'owner', ['entries.view']));

    foreach ([NotificationBell::class, Notifications::class] as $screen) {
        Livewire::actingAs($owner->fresh())->test($screen)->assertStatus(403);
        app(Tenancy::class)->enter(1, fn () => Livewire::actingAs(cntStaff())->test($screen)->assertStatus(404));
    }
});

it('shows a support session nothing', function (): void {
    $me = cntStaff();
    cntNotice($me);
    $support = ['staff_id' => 1, 'staff_label' => 'Phúc', 'member_id' => $me->id, 'reason' => 'x', 'site_id' => 1, 'expires_at' => now()->addHour()->getTimestamp(), 'session_ulid' => null];

    $this->actingAs($me)->withSession(['locale' => 'vi', 'support_session' => $support])->get(cntUrl('/notifications'))->assertOk()
        ->assertDontSee('ntf-badge', false)->assertDontSee('Chào hè')->assertSee('Bạn chưa có thông báo mới.');
});

it('leads to the promotion\'s own page only once the console has one', function (): void {
    $me = cntStaff();
    $promotion = (string) Str::ulid();
    $ulid = cntNotice($me, data: ['promotion' => $promotion]);
    $notice = PlatformNotification::query()->where('ulid', $ulid)->sole();
    if (! Route::has('platform.promotions.show')) {
        expect(NotificationLink::for($notice))->toBeNull();
        Route::get('/promotions/{promotion}', fn (): string => '')->name('platform.promotions.show');
        Route::getRoutes()->refreshNameLookups();
    }

    $url = NotificationLink::for($notice)['url'] ?? null;
    expect($url)->toBe('/promotions/'.$promotion);
    Livewire::actingAs($me)->test(NotificationBell::class)->call('open', $ulid)->assertRedirect($url);
    expect(cntUnread($ulid))->toBeFalse();
});

it('costs a console page one count, and nothing for staff no kind is for', function (): void {
    $read = function (User $staff, string $path): int {
        $this->actingAs($staff)->get(cntUrl($path))->assertOk(); // the shared caches fill on the first request
        app(PlatformAccess::class)->forgetMemo();
        $statements = 0;
        DB::listen(function ($query) use (&$statements): void {
            $statements += str_contains($query->sql, 'platform_notifications') ? 1 : 0;
        });
        $this->actingAs($staff)->get(cntUrl($path))->assertOk();

        return $statements;
    };
    [$super, $billing, $support] = [cntStaff(), cntStaff('billing'), cntStaff('support')];
    foreach ([$super, $billing] as $staff) {
        cntNotice($staff, 'promotion.approved');
    }

    foreach (['/tenants', '/account', '/plans', '/pricing'] as $path) {
        expect($read($super, $path))->toBe(1, $path)->and($read($billing, $path))->toBe(1, $path);
    }
    foreach (['/audit', '/sites', '/support', '/settings/email'] as $path) {
        expect($read($super, $path))->toBe(1, $path);
    }
    foreach (['/tenants', '/account'] as $path) {
        expect($read($support, $path))->toBe(1, $path);
    }
    // the one kind for support goes with its right
    app(PlatformAccess::class)->onPlatform(fn () => Role::findByName('support')->revokePermissionTo('platform.ai.requests'));
    $none = cntStaff('support');
    foreach (['/tenants', '/account'] as $path) {
        expect($read($none, $path))->toBe(0, $path);
    }
});

it('finds a customer\'s request for more AI by the customer and by its code', function (string $typed): void {
    $support = cntStaff('support');
    cntNotice($support, 'ai.topup_requested', ['request' => (string) Str::ulid(), 'code' => 'MT-7KQ2XM', 'customer' => 'Cơ khí Phú Thịnh']);
    cntNotice($support, 'ai.topup_requested', ['request' => (string) Str::ulid(), 'code' => 'MT-ABCDEF', 'customer' => 'Hoa Sen']);

    Livewire::actingAs($support)->test(Notifications::class)->assertSee('Cơ khí Phú Thịnh')->assertSee('Hoa Sen')
        ->set('q', $typed)->assertSee('Cơ khí Phú Thịnh')->assertDontSee('Hoa Sen');
})->with(['the customer' => ['phu thinh'], 'the code' => ['mt-7kq2xm']]);

it('says what the console tells about, never a website\'s posts and contacts', function (): void {
    $me = cntStaff();

    $this->actingAs($me)->withSession(['locale' => 'vi'])->get(cntUrl('/notifications'))->assertOk()
        ->assertSee(__('admin.ntf.desc_platform'))->assertSee(__('admin.ntf.empty.all.d_platform'))
        ->assertDontSee(__('admin.ntf.desc'))->assertDontSee(__('admin.ntf.empty.all.d'))->assertDontSee('bài chờ duyệt');
    Livewire::actingAs($me)->test(Notifications::class)->set('q', 'khong co')
        ->assertSee(__('admin.ntf.empty.search.d_platform'))->assertDontSee('tiêu đề bài');
});

it('draws the bell from the page\'s own count, and counts afresh on the next request', function (): void {
    $me = cntStaff();
    $ulid = cntNotice($me);
    $this->actingAs($me)->get(cntUrl('/notifications'))->assertOk();
    $counts = 0;
    DB::listen(function ($query) use (&$counts): void {
        $counts += str_contains($query->sql, 'platform_notifications') && str_contains($query->sql, 'count(') ? 1 : 0;
    });
    $this->actingAs($me)->get(cntUrl('/notifications'))->assertOk()->assertSee('<span class="ntf-badge" aria-hidden="true">1</span>', false);
    expect($counts)->toBe(1);

    Livewire::actingAs($me)->test(Notifications::class)->call('read', $ulid);
    $this->actingAs($me)->get(cntUrl('/tenants'))->assertOk()->assertDontSee('ntf-badge', false);
});

it('reads the page in the same number of queries for 10 or 200 notices', function (): void {
    $me = cntStaff();
    $read = function () use ($me): int {
        $this->actingAs($me)->get(cntUrl('/notifications'))->assertOk();
        app(PlatformAccess::class)->forgetMemo();

        return countQueries(fn () => $this->actingAs($me)->get(cntUrl('/notifications'))->assertOk()->assertSee(__('admin.ntf.more')));
    };
    foreach (range(1, 10) as $i) {
        cntNotice($me);
    }
    $few = $read();
    foreach (range(1, 190) as $i) {
        cntNotice($me);
    }

    // the frame's 3, the rows, the «Tải thêm» probe, and both tabs' counts in one statement (the bell takes its number there)
    expect($read())->toBe($few)->and($few)->toBeLessThanOrEqual(6);
});
