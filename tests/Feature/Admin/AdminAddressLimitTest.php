<?php

use App\Modules\Admin\Livewire\AdvancedSettings;
use App\Modules\Admin\Support\AdminAddressLimit;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Storefront\EdgeCache\PurgeEdgeLine;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Attributes\Authorize;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * Cài đặt › «Bảo mật & Nâng cao», «Giới hạn nơi được vào trang quản trị» (site_settings
 * admin_access/ip_limit): while it is on, every door into the website's admin (its pages, its
 * sign-in pages, its Livewire updates) is open only from the listed addresses, for every member,
 * the owner included; a live support session is the one way past. The address is the request's own,
 * never a header the visitor writes. The storefront and other websites are untouched. The screen
 * never saves a list that would lock out the owner saving it.
 */

const IPL_UA = 'Mozilla/5.0 (support desk)';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_notifications, users, site_settings, platform_settings, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Notification::fake();
    Mail::fake();
});

/**
 * Limit site $site's admin to $addresses (on) or keep them switched off.
 *
 * @param  list<string>  $addresses
 */
function ipLimit(array $addresses, bool $on = true, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => AdminAddressLimit::GROUP, 'key' => AdminAddressLimit::KEY],
        ['value' => ['on' => $on, 'entries' => array_map(fn (string $a): array => ['address' => $a, 'note' => ''], $addresses)]],
    ));
}

/** @return array<string, mixed>|null */
function ipStored(int $site = 1): ?array
{
    return app(Tenancy::class)->enter($site, fn () => SiteSetting::query()
        ->where('group_name', AdminAddressLimit::GROUP)->where('key', AdminAddressLimit::KEY)->first()?->value);
}

/**
 * The address-list audit rows; meta keys come back in jsonb order (shorter keys first, then by name).
 *
 * @return list<array{action: string, meta: mixed}>
 */
function ipAudits(): array
{
    return app(Tenancy::class)->enter(1, fn () => AuditLog::query()->orderBy('id')->get(['action', 'meta'])
        ->filter(fn (AuditLog $row): bool => str_starts_with((string) $row->action, 'settings.admin_ip.'))
        ->map(fn (AuditLog $row): array => ['action' => (string) $row->action, 'meta' => $row->meta])->values()->all());
}

/** A request from $ip (the address the app sees, as Caddy hands it over). */
function fromIp(mixed $test, string $ip): mixed
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip]);
}

// ── the doors ───────────────────────────────────────────────────────────────────────

it('lets listed IPv4, IPv6 and range addresses into the admin, and refuses every other on every door', function (): void {
    config(['admin.brand.name' => 'Nền tảng X']);
    ipLimit(['203.0.113.0/24', '2001:db8:1234:5678::/64', '198.51.100.7']);
    $owner = blockLibraryUser(1, 'owner');

    foreach (['203.0.113.24', '203.0.113.255', '198.51.100.7', '2001:db8:1234:5678::abcd', '::ffff:203.0.113.9'] as $ip) {
        fromIp($this, $ip)->actingAs($owner)->get('http://a.test/admin')->assertOk();
    }

    foreach (['198.51.100.8', '203.0.114.1', '2001:db8:1234:5679::1', '::ffff:198.51.100.8'] as $ip) {
        $page = fromIp($this, $ip)->actingAs($owner)->get('http://a.test/admin/settings/advanced')->assertForbidden()
            ->assertSee('Không vào được trang quản trị từ nơi này')
            ->assertSee('liên hệ bộ phận hỗ trợ của Nền tảng X')
            ->assertSee('data-te-page="ipblock"', false)
            ->assertDontSee('203.0.113')->assertDontSee('2001:db8')->assertDontSee('198.51.100.7');
        expect((string) $page->headers->get('Cache-Control'))->toContain('no-store');

        fromIp($this, $ip)->actingAs($owner)->withHeader('X-Livewire', '1')->post('http://a.test/livewire/update', [])->assertForbidden();
    }
});

it('closes the sign-in pages to a guest from elsewhere', function (string $path, int $open): void {
    ipLimit(['203.0.113.0/24']);

    fromIp($this, '198.51.100.8')->get('http://a.test'.$path)->assertForbidden()->assertSee('Không vào được trang quản trị từ nơi này');
    fromIp($this, '203.0.113.5')->get('http://a.test'.$path)->assertStatus($open);
})->with([
    'sign in' => ['/admin/login', 200],
    'forgotten password' => ['/admin/forgot-password', 200],
    'the language switch' => ['/admin/locale?set=en', 302],
]);

it('refuses the Livewire update a sign-in form posts, from elsewhere only', function (): void {
    ipLimit(['203.0.113.0/24']);

    fromIp($this, '198.51.100.8')->withHeader('X-Livewire', '1')->post('http://a.test/livewire/update', [])->assertForbidden();
    // past the limit, an empty update is simply not found
    fromIp($this, '203.0.113.5')->withHeader('X-Livewire', '1')->post('http://a.test/livewire/update', [])->assertNotFound();
});

it('reads the address the proxies hand over, never a header the visitor writes', function (array $headers, string $remote): void {
    ipLimit(['203.0.113.0/24']);
    $owner = blockLibraryUser(1, 'owner');

    $test = fromIp($this, $remote)->actingAs($owner);
    foreach ($headers as $name => $value) {
        $test = $test->withHeader($name, $value);
    }
    $test->get('http://a.test/admin')->assertForbidden();
    fromIp($this, $remote)->withHeaders($headers)->get('http://a.test/admin/login')->assertForbidden();
})->with([
    'X-Forwarded-For from a public address' => [['X-Forwarded-For' => '203.0.113.24'], '198.51.100.9'],
    'CF-Connecting-IP from a public address' => [['CF-Connecting-IP' => '203.0.113.24'], '198.51.100.9'],
    'X-Real-IP and Forwarded' => [['X-Real-IP' => '203.0.113.24', 'Forwarded' => 'for=203.0.113.24'], '198.51.100.9'],
    'CF-Connecting-IP through the private proxy' => [['CF-Connecting-IP' => '203.0.113.24'], '10.0.0.5'],
]);

it('takes the client address the private proxy forwards, as production requests arrive', function (string $remote, string $forwarded, bool $in): void {
    ipLimit(['203.0.113.0/24']);
    $owner = blockLibraryUser(1, 'owner');

    $signIn = fromIp($this, $remote)->withHeader('X-Forwarded-For', $forwarded)->get('http://a.test/admin/login');
    $in ? $signIn->assertOk() : $signIn->assertForbidden();
    $admin = fromIp($this, $remote)->withHeader('X-Forwarded-For', $forwarded)->actingAs($owner)->get('http://a.test/admin');
    $in ? $admin->assertOk() : $admin->assertForbidden();
})->with([
    'a listed client behind the proxy' => ['10.0.0.5', '203.0.113.24', true],
    // the proxy appends the address it saw: the visitor's own listed one, written first, is not it
    'a client not listed, behind a listed address it wrote itself' => ['10.0.0.5', '203.0.113.24, 198.51.100.9', false],
    'a public address that writes a listed one' => ['198.51.100.9', '203.0.113.24', false],
]);

it('leaves the storefront and other websites alone', function (): void {
    ipLimit(['203.0.113.0/24']);
    $otherOwner = blockLibraryUser(2, 'owner');

    fromIp($this, '198.51.100.8')->get('http://a.test/robots.txt')->assertOk();
    fromIp($this, '198.51.100.8')->get('http://b.test/admin/login')->assertOk();
    fromIp($this, '198.51.100.8')->actingAs($otherOwner)->get('http://b.test/admin')->assertOk();
});

it('takes effect on the next request once saved, and lets everyone in again once switched off, keeping the list', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    fromIp($this, '198.51.100.8')->actingAs($owner)->get('http://a.test/admin')->assertOk();

    ipLimit(['203.0.113.0/24']);
    fromIp($this, '198.51.100.8')->actingAs($owner)->get('http://a.test/admin')->assertForbidden();

    ipLimit(['203.0.113.0/24'], on: false);
    fromIp($this, '198.51.100.8')->actingAs($owner)->get('http://a.test/admin')->assertOk();
    expect(ipStored()['entries'])->toEqual([['address' => '203.0.113.0/24', 'note' => '']]);
});

it('lets no member in when it is on with nothing listed', function (): void {
    ipLimit([]);
    $owner = blockLibraryUser(1, 'owner');

    fromIp($this, '203.0.113.5')->actingAs($owner)->get('http://a.test/admin')->assertForbidden();
});

it('refuses a platform account that is not in a support session', function (): void {
    ipLimit(['203.0.113.0/24']);
    $operator = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));

    fromIp($this, '198.51.100.8')->actingAs($operator->fresh())->get('http://a.test/admin')->assertForbidden();
});

it('lets a signed-in member sign out from an address the limit refuses, and opens nothing else from there', function (): void {
    ipLimit(['203.0.113.0/24']);
    $owner = blockLibraryUser(1, 'owner');
    fromIp($this, '198.51.100.8')->actingAs($owner)->get('http://a.test/admin')->assertForbidden();

    fromIp($this, '198.51.100.8')->actingAs($owner)->post('http://a.test/admin/logout')->assertRedirect(route('admin.login'));

    $this->assertGuest();
    // signed out, the admin only points to its sign-in, which stays shut to that address
    fromIp($this, '198.51.100.8')->get('http://a.test/admin')->assertRedirect('http://a.test/admin/login');
    fromIp($this, '198.51.100.8')->get('http://a.test/admin/login')->assertForbidden();
});

// ── support ─────────────────────────────────────────────────────────────────────────

it('lets platform support in from anywhere during a live support session only', function (): void {
    ipLimit(['203.0.113.0/24']);
    $owner = blockLibraryUser(1, 'owner');
    $staff = User::factory()->create(['name' => 'Staff support']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $token = app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail(1), $owner, 'Khách bị chặn khỏi trang quản trị', 15, IPL_UA);

    fromIp($this, '198.51.100.50')->withHeader('User-Agent', IPL_UA)->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);
    fromIp($this, '198.51.100.50')->get('http://a.test/admin')->assertOk();
    fromIp($this, '198.51.100.50')->get('http://a.test/admin/settings/advanced')->assertOk()->assertSee('Bạn đang vào bằng Đăng nhập hỗ trợ');
    fromIp($this, '198.51.100.50')->withHeader('X-Livewire', '1')->post('http://a.test/livewire/update', [])->assertNotFound();
    $this->flushHeaders();

    // once its time is up the session ends, and the limit holds again
    $this->travel(16)->minutes();
    fromIp($this, '198.51.100.50')->withHeader('User-Agent', IPL_UA)->get('http://a.test/admin')->assertRedirect(route('platform.support.back', ['e' => 'ended', 's' => Site::query()->findOrFail(1)->ulid]));
    fromIp($this, '198.51.100.50')->get('http://a.test/admin/login')->assertForbidden();
});

it('stops letting a support session through the sign-in pages once support has lost its right', function (): void {
    ipLimit(['203.0.113.0/24']);
    $owner = blockLibraryUser(1, 'owner');
    $staff = User::factory()->create(['name' => 'Staff support']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $token = app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail(1), $owner, 'Khách bị chặn khỏi trang quản trị', 15, IPL_UA);
    fromIp($this, '198.51.100.50')->withHeader('User-Agent', IPL_UA)->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);
    fromIp($this, '198.51.100.50')->get('http://a.test/admin/session-expired')->assertOk();

    app(PlatformAccess::class)->onPlatform(fn () => $staff->removeRole('support'));
    app(PlatformAccess::class)->forgetMemo();

    // the sign-in side ends the session as the rest of the admin does, and then the limit holds
    fromIp($this, '198.51.100.50')->get('http://a.test/admin/session-expired')->assertRedirect(route('platform.support.back', ['e' => 'ended', 's' => Site::query()->findOrFail(1)->ulid]));
    fromIp($this, '198.51.100.50')->get('http://a.test/admin/login')->assertForbidden();
});

// ── the query budget ───────────────────────────────────────────────────────────────

it('adds no query to an admin request, limited or not', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $count = function () use ($owner): int {
        fromIp($this, '203.0.113.5')->actingAs($owner)->get('http://a.test/admin')->assertOk(); // warm
        $n = 0;
        DB::listen(function () use (&$n): void {
            $n++;
        });
        fromIp($this, '203.0.113.5')->actingAs($owner)->get('http://a.test/admin')->assertOk();

        return $n;
    };
    $free = $count();
    ipLimit(['203.0.113.0/24']);
    $limited = $count();

    expect($free)->toBeGreaterThan(0)->and($limited)->toBe($free);
});

// ── the screen ─────────────────────────────────────────────────────────────────────

it('starts an empty list with the address in use, saves it without purging the edge, and records it', function (): void {
    edgeCacheRecorder();
    Bus::fake([PurgeEdgeLine::class]); // a purge would wait in the line
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->assertSee('Giới hạn nơi được vào trang quản trị')
            ->assertSeeHtml('data-adv-ip-chip="off"')
            ->assertSee('Địa chỉ mạng bạn đang dùng:')
            ->assertDontSeeHtml('data-adv-ip-row')
            ->call('toggleIp')
            ->assertSet('ips.0.address', '127.0.0.1')->assertSet('ips.0.note', 'Máy bạn đang dùng')
            ->assertSee('Đã có trong danh sách')->assertSee('Có địa chỉ bạn đang dùng')
            ->assertSee('Mạng dùng IPv6 thường đổi địa chỉ')
            ->call('addIpRow')
            ->set('ips.1.address', ' 203.0.113.77/24 ')->set('ips.1.note', 'Văn phòng Đà Nẵng')
            ->call('save')->assertHasNoErrors()
            ->assertSet('ipSavedOn', true)->assertSeeHtml('data-adv-ip-chip="on"');
    });

    expect(ipStored())->toEqual(['on' => true, 'entries' => [
        ['address' => '127.0.0.1', 'note' => 'Máy bạn đang dùng'],
        ['address' => '203.0.113.0/24', 'note' => 'Văn phòng Đà Nẵng'],
    ]])->and(ipAudits())->toBe([['action' => 'settings.admin_ip.on', 'meta' => ['on' => true, 'added' => ['127.0.0.1', '203.0.113.0/24'], 'count' => 2, 'removed' => []]]]);
    Bus::assertNotDispatched(PurgeEdgeLine::class);
    expect(edgeLineSites())->toBe([]);
});

it('tells a row’s fault once it is left, and every fault on save', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $lw = Livewire::actingAs($owner)->test(AdvancedSettings::class)->call('toggleIp')->call('addIpRow');
        $id = $lw->get('ips.1.id');
        $lw->set('ips.1.address', '113.161.42')
            ->assertDontSee('chưa đúng dạng địa chỉ mạng')
            ->call('touchIp', $id)
            ->assertHasErrors('ip.'.$id)
            ->assertSee('«113.161.42» chưa đúng dạng địa chỉ mạng. Viết bốn nhóm số cách nhau bằng dấu chấm, mỗi nhóm từ 0 đến 255, ví dụ 203.0.113.24.')
            ->call('addIpRow')
            ->call('save')
            ->assertSee('Nhập địa chỉ mạng cho dòng 3, hoặc bấm Xóa.')
            ->set('ips.1.address', '203.0.113.0/40')->call('save')
            ->assertSee('«203.0.113.0/40» có phần sau dấu / chưa đúng.');
    });

    expect(ipStored())->toBeNull();
});

it('refuses an address that would let every address in, and says why', function (string $catchAll): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleIp')->call('addIpRow')->set('ips.1.address', $catchAll)->call('save')
        ->assertSee('«'.$catchAll.'» là mọi địa chỉ trên internet, nên giới hạn sẽ không chặn ai.'));

    expect(ipStored())->toBeNull();
})->with(['0.0.0.0/0', '::/0', '::ffff:0.0.0.0/96']);

it('refuses a range so wide it would let almost every address in, and says what to enter', function (string $wide): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleIp')->call('addIpRow')->set('ips.1.address', $wide)->call('save')
        ->assertSee('«'.$wide.'» là một dải quá rộng, gồm hàng triệu địa chỉ ở những nơi khác, nên giới hạn gần như không chặn được ai. Nhập địa chỉ của văn phòng bạn, hoặc một dải hẹp hơn, ví dụ 203.0.113.0/24.'));

    expect(ipStored())->toBeNull();
})->with(['0.0.0.0/1', '128.0.0.0/1', '10.0.0.0/7', '2001::/15', '::ffff:10.0.0.0/103']);

it('never saves a list that would lock out the owner saving it', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->call('toggleIp')->set('ips.0.address', '198.51.100.0/24')
            ->assertDontSee('Chưa lưu: danh sách này sẽ chặn chính bạn.')
            ->assertSee('Thêm địa chỉ này')
            ->call('save')
            ->assertHasErrors('ip.lock')
            ->assertSee('Chưa lưu: danh sách này sẽ chặn chính bạn.')
            ->assertSee('Địa chỉ mạng bạn đang dùng (127.0.0.1) không nằm trong danh sách')
            ->assertSee('Thêm địa chỉ đang dùng')
            ->assertDontSee('Vẫn lưu')
            ->call('addMyIp')
            ->assertHasNoErrors()
            ->assertDontSee('Chưa lưu: danh sách này sẽ chặn chính bạn.')
            ->call('save')->assertHasNoErrors();
    });

    expect(array_column(ipStored()['entries'], 'address'))->toBe(['198.51.100.0/24', '127.0.0.1']);
});

it('checks the saver’s own address in each written form, IPv4, IPv6 and IPv4 written as IPv6', function (array $list, string $me, bool $covered): void {
    $addresses = array_map(fn (string $a): string => AdminAddressLimit::normalize($a)['address'] ?? '', $list);

    expect(AdminAddressLimit::covers($addresses, $me))->toBe($covered);
})->with([
    'IPv4 in its range' => [['203.0.113.0/24'], '203.0.113.9', true],
    'IPv4 outside' => [['203.0.113.0/24'], '203.0.114.9', false],
    'IPv6 in its range' => [['2001:db8:1234:5678::/64'], '2001:db8:1234:5678:aaaa::1', true],
    'IPv6 outside' => [['2001:db8:1234:5678::/64'], '2001:db8:1234:5679::1', false],
    'a mapped visitor against an IPv4 entry' => [['203.0.113.0/24'], '::ffff:203.0.113.9', true],
    'a mapped visitor outside the IPv4 entry' => [['203.0.113.0/24'], '::ffff:198.51.100.9', false],
    'an IPv4 visitor against a mapped entry' => [['::ffff:203.0.113.9'], '203.0.113.9', true],
    'an IPv4 visitor against a mapped range' => [['::ffff:203.0.113.0/120'], '203.0.113.200', true],
    'IPv4 never matches an IPv6 range' => [['2001:db8::/32'], '203.0.113.9', false],
]);

it('starts an owner on IPv6 with the /64 network in use, not an address the device will change', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $this->actingAs($owner);

    $page = (string) fromIp($this, '2001:db8:1234:5678:9abc:def0:1:2')->get('http://a.test/admin/settings/advanced')->assertOk()->getContent();
    expect(preg_match('/wire:snapshot="([^"]*advanced-settings[^"]*)"/', $page, $m))->toBe(1);
    $response = fromIp($this, '2001:db8:1234:5678:9abc:def0:1:2')->withHeader('X-Livewire', '1')->postJson('http://a.test/livewire/update', ['components' => [[
        'snapshot' => html_entity_decode($m[1]), 'updates' => [],
        'calls' => [['method' => 'toggleIp', 'params' => [], 'metadata' => []], ['method' => 'save', 'params' => [], 'metadata' => []]],
    ]]])->assertOk();

    expect($response->json('components.0.effects.html'))->not->toContain('Chưa lưu: danh sách này sẽ chặn chính bạn.')
        ->and(ipStored()['entries'])->toEqual([['address' => '2001:db8:1234:5678::/64', 'note' => 'Máy bạn đang dùng']]);
    // the same device a day later, on a new address of the same network, still gets in
    fromIp($this, '2001:db8:1234:5678:1111:2222:3333:4444')->get('http://a.test/admin')->assertOk();
    fromIp($this, '2001:db8:1234:9999::1')->get('http://a.test/admin')->assertForbidden();
});

it('does not hold a support session to the lock-out check, and offers it no address of its own', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $staff = User::factory()->create(['name' => 'Staff support']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $token = app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail(1), $owner, 'Khách nhờ giới hạn trang quản trị', 15, IPL_UA);
    fromIp($this, '198.51.100.50')->withHeader('User-Agent', IPL_UA)->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);

    $page = (string) fromIp($this, '198.51.100.50')->get('http://a.test/admin/settings/advanced')->assertOk()->getContent();
    expect(preg_match('/wire:snapshot="([^"]*advanced-settings[^"]*)"/', $page, $m))->toBe(1);
    $update = function (string $snapshot, array $updates, array $calls): array {
        $response = fromIp($this, '198.51.100.50')->withHeader('X-Livewire', '1')->postJson('http://a.test/livewire/update', ['components' => [[
            'snapshot' => $snapshot, 'updates' => $updates,
            'calls' => array_map(fn (string $method): array => ['method' => $method, 'params' => [], 'metadata' => []], $calls),
        ]]])->assertOk();

        return $response->json('components.0');
    };
    // switched on, the list starts empty (never the support desk's address) and the box says why
    $first = $update(html_entity_decode($m[1]), [], ['toggleIp', 'addIpRow']);
    expect($first['effects']['html'])->toContain('Bạn đang vào bằng Đăng nhập hỗ trợ')->not->toContain('data-adv-ip-add-me')
        ->and(json_decode($first['snapshot'], true)['data']['ips'][0])->toHaveCount(1);
    $saved = $update($first['snapshot'], ['ips.0.address' => '203.0.113.0/24'], ['save']);
    expect($saved['effects']['html'])->not->toContain('Chưa lưu: danh sách này sẽ chặn chính bạn.');

    expect(ipStored()['entries'])->toEqual([['address' => '203.0.113.0/24', 'note' => '']]);
    // the support session itself still gets in from anywhere
    fromIp($this, '198.51.100.50')->get('http://a.test/admin')->assertOk();
});

/**
 * The page as opened on a.test from $ip, then one update of it, from $then when it comes from elsewhere;
 * $between runs after the page was opened: [the page's HTML, the update's component].
 */
function iplUpdate(mixed $test, string $ip, array $updates, array $calls, ?string $then = null, ?Closure $between = null): array
{
    $page = (string) fromIp($test, $ip)->get('http://a.test/admin/settings/advanced')->assertOk()->getContent();
    expect(preg_match('/wire:snapshot="([^"]*advanced-settings[^"]*)"/', $page, $m))->toBe(1);
    if ($between !== null) {
        $between();
    }
    $response = fromIp($test, $then ?? $ip)->withHeader('X-Livewire', '1')->postJson('http://a.test/livewire/update', ['components' => [[
        'snapshot' => html_entity_decode($m[1]), 'updates' => $updates,
        'calls' => array_map(fn (string $method): array => ['method' => $method, 'params' => [], 'metadata' => []], $calls),
    ]]])->assertOk();

    return [$page, $response->json('components.0')];
}

/** Maintenance switched on with $addresses, or (null) the maintenance row as stored. */
function advSeenRow(?array $addresses = []): array
{
    return app(Tenancy::class)->enter(1, function () use ($addresses): array {
        $row = SiteSetting::query()->firstOrNew(['group_name' => 'storefront', 'key' => 'maintenance']);
        if ($addresses !== null) {
            $row->fill(['value' => ['on' => true, 'messages' => ['vi' => 'Bảo trì'], 'reopens_at' => null, 'addresses' => $addresses]])->save();
        }

        return $row->value;
    });
}

/** The opening tag of the limit's switch. */
function iplSwitch(string $html): string
{
    expect(preg_match('/<button[^>]*aria-label="Bật giới hạn nơi được vào trang quản trị"[^>]*>/', $html, $m))->toBe(1);

    return $m[0];
}

/** a.test as a customer's own domain behind their own Cloudflare, whose addresses are 198.51.100.0/24. */
function iplOwnCloudflare(): void
{
    config(['tenancy.base_domains' => ['platform.test'], 'tenancy.primary_base' => 'platform.test', 'services.cloudflare.edge_ranges' => ['198.51.100.0/24']]);
}

it('says so and does not switch on where the domain’s own Cloudflare hides who asks', function (): void {
    iplOwnCloudflare();
    $this->actingAs(blockLibraryUser(1, 'owner'));

    [$page, $update] = iplUpdate($this, '198.51.100.9', [], ['toggleIp', 'addMyIp', 'save']);
    foreach ([$page, $update['effects']['html']] as $html) {
        expect($html)->toContain('data-adv-ip-unknown')->toContain('Vì vậy chưa bật được giới hạn này ở đây.')
            ->not->toContain('Địa chỉ mạng bạn đang dùng:')->not->toContain('198.51.100.9')->not->toContain('data-adv-ip-add-me')
            ->and(iplSwitch($html))->toContain('aria-disabled="true"')->toContain('aria-describedby="adv-ip-unknown"')
            ->not->toContain('toggleIp')->not->toMatch('/\sdisabled[\s>]/');
    }
    expect(json_decode($update['snapshot'], true)['data']['ipOn'])->toBeFalse()
        ->and(ipStored())->toBeNull();

    // the same domain reached directly, and a domain of the platform's, know who asks
    [$page, $update] = iplUpdate($this, '203.0.113.24', [], ['toggleIp', 'save']);
    expect($page)->not->toContain('data-adv-ip-unknown')->toContain('203.0.113.24')
        ->and(iplSwitch($page))->toContain('wire:click="toggleIp"')->not->toContain('aria-disabled')->not->toContain('aria-describedby')
        ->and(ipStored()['entries'])->toEqual([['address' => '203.0.113.24', 'note' => 'Máy bạn đang dùng']]);
});

it('keeps a limit saved with an address of Cloudflare as it is, and lets its owner switch it off', function (): void {
    iplOwnCloudflare();
    ipLimit(['198.51.100.0/24', '203.0.113.24']);
    $this->actingAs(blockLibraryUser(1, 'owner'));

    // still in, told that the limit tells no one apart here, and able to save the rest of the list
    [$page, $update] = iplUpdate($this, '198.51.100.9', ['ips.1.note' => 'Văn phòng'], ['save']);
    expect($page)->toContain('Vì vậy giới hạn này không phân biệt được ai đang vào ở tên miền này.')
        ->and(ipStored())->toEqual(['on' => true, 'entries' => [['address' => '198.51.100.0/24', 'note' => ''], ['address' => '203.0.113.24', 'note' => 'Văn phòng']]]);

    // a list that would shut them out is not saved, with no address to offer
    [, $update] = iplUpdate($this, '198.51.100.9', ['ips.0.address' => '203.0.113.0/24'], ['save']);
    expect($update['effects']['html'])->toContain('Chưa lưu: danh sách này có thể chặn chính bạn.')->toContain('Danh sách đang thiếu 198.51.100.0/24')->not->toContain('data-adv-ip-lock-add')
        ->and(ipStored()['entries'])->toHaveCount(2)->and(ipStored()['entries'][0]['address'])->toBe('198.51.100.0/24');

    // told to switch it off, and that it stays off here; once it is off on the page, only the latter
    $advice = 'Bạn nên tắt nó.';
    $back = 'chỉ bật lại được ở đây sau khi tên miền chuyển sang chế độ «DNS only»';
    [$page, $update] = iplUpdate($this, '198.51.100.9', [], ['toggleIp']);
    expect($page)->toContain($advice)->toContain($back)
        ->and($update['effects']['html'])->not->toContain($advice)->toContain($back)
        ->and(iplSwitch($update['effects']['html']))->not->toContain('aria-disabled');

    iplUpdate($this, '198.51.100.9', [], ['toggleIp', 'save']);
    expect(ipStored()['on'])->toBeFalse();
});

it('takes no address of Cloudflare off the list from a domain where the next visit may come from it', function (): void {
    iplOwnCloudflare();
    ipLimit(['198.51.100.0/25', '198.51.100.128/25', '203.0.113.24']);
    $this->actingAs(blockLibraryUser(1, 'owner'));

    // this request comes from the first of the two
    [, $update] = iplUpdate($this, '198.51.100.9', ['ips.1.address' => '203.0.113.88'], ['save']);
    expect($update['effects']['html'])->toContain('data-adv-err="ip-lock"')->toContain('Danh sách đang thiếu 198.51.100.128/25')
        ->and(array_column(ipStored()['entries'], 'address'))->toBe(['198.51.100.0/25', '198.51.100.128/25', '203.0.113.24']);

    // any other address may go, and from one of their own so may Cloudflare's
    iplUpdate($this, '198.51.100.9', ['ips.2.address' => '203.0.113.0/24'], ['save']);
    expect(array_column(ipStored()['entries'], 'address'))->toBe(['198.51.100.0/25', '198.51.100.128/25', '203.0.113.0/24']);
    iplUpdate($this, '203.0.113.24', ['ips.1.address' => '203.0.113.88'], ['save']);
    expect(array_column(ipStored()['entries'], 'address'))->toBe(['198.51.100.0/25', '203.0.113.88', '203.0.113.0/24']);
});

it('says the limit is off since, when another tab switched it off and this one took off an address of Cloudflare', function (): void {
    iplOwnCloudflare();
    ipLimit(['198.51.100.0/24', '203.0.113.24']);
    $this->actingAs(blockLibraryUser(1, 'owner'));

    [, $update] = iplUpdate($this, '198.51.100.9', ['ips.0.address' => '203.0.113.88'], ['save'], null, fn () => ipLimit(['203.0.113.24'], false));
    expect($update['effects']['html'])->toContain('data-adv-err="ip-list"')->toContain('Chưa lưu: giới hạn này đang tắt')->toContain('data-adv-ip-chip="off"')->not->toContain('data-adv-err="ip-lock"')
        ->and(ipStored())->toEqual(['on' => false, 'entries' => [['address' => '203.0.113.24', 'note' => '']]]);
});

it('holds on to an address of Cloudflare another tab puts back while this save takes it off', function (): void {
    iplOwnCloudflare();
    ipLimit(['198.51.100.0/25', '198.51.100.128/25', '203.0.113.24']);
    $this->actingAs(blockLibraryUser(1, 'owner'));
    $theirs = ipStored();
    $waited = 0;
    DB::listen(function (QueryExecuted $query) use (&$waited, $theirs): void {
        if ($waited === 0 && str_contains($query->sql, 'for no key update')) {
            $waited++;
            DB::connection('pgsql_admin')->table('site_settings')->where(['site_id' => 1, 'group_name' => AdminAddressLimit::GROUP, 'key' => AdminAddressLimit::KEY])
                ->update(['value' => json_encode($theirs)]);
        }
    });

    // gone from the stored list when this save is checked, back in it once the lock is held
    [, $update] = iplUpdate($this, '198.51.100.9', ['ips.1.address' => '203.0.113.88'], ['save'], null, function () use (&$waited): void {
        $waited = 1;
        ipLimit(['198.51.100.0/25', '203.0.113.24']);
        $waited = 0;
    });

    expect($waited)->toBe(1)->and(ipStored())->toEqual($theirs)->and($update['effects']['html'])->toMatch('/data-adv-err="ip-list".*?vừa được sửa ở nơi khác/su');
});

it('is not switched on with an address of Cloudflare left in the list, and keeps it while it is off', function (): void {
    iplOwnCloudflare();
    ipLimit(['198.51.100.0/24', '203.0.113.24'], false);
    $this->actingAs(blockLibraryUser(1, 'owner'));

    [, $update] = iplUpdate($this, '203.0.113.24', [], ['toggleIp', 'save']);
    expect($update['effects']['html'])->toContain('địa chỉ của Cloudflare')->toContain('Chưa lưu được')
        ->and(ipStored())->toEqual(['on' => false, 'entries' => [['address' => '198.51.100.0/24', 'note' => ''], ['address' => '203.0.113.24', 'note' => '']]]);

    // another part saved while it is off leaves the row alone; without it the limit goes on
    advSeenRow();
    iplUpdate($this, '203.0.113.24', ['ips.1.note' => 'Văn phòng', 'addresses' => '203.0.113.88'], ['save']);
    expect(array_column(ipStored()['entries'], 'address'))->toBe(['198.51.100.0/24', '203.0.113.24']);
    iplUpdate($this, '203.0.113.24', ['ips.0.address' => '203.0.113.88'], ['toggleIp', 'save']);
    expect(ipStored()['on'])->toBeTrue()->and(array_column(ipStored()['entries'], 'address'))->toBe(['203.0.113.88', '203.0.113.24']);
});

it('saves nothing when another tab switches the limit off while this save switches it on with an address of Cloudflare', function (): void {
    config(['services.cloudflare.edge_ranges' => ['198.51.100.0/24']]);
    ipLimit(['198.51.100.0/24', '203.0.113.24'], false);
    $this->actingAs(blockLibraryUser(1, 'owner'));
    $theirs = ['on' => false, 'entries' => [['address' => '198.51.100.0/24', 'note' => ''], ['address' => '203.0.113.24', 'note' => '']]];
    $waited = 0;
    DB::listen(function (QueryExecuted $query) use (&$waited, $theirs): void {
        if ($waited === 0 && str_contains($query->sql, 'for no key update')) {
            $waited++;
            DB::connection('pgsql_admin')->table('site_settings')->where(['site_id' => 1, 'group_name' => AdminAddressLimit::GROUP, 'key' => AdminAddressLimit::KEY])
                ->update(['value' => json_encode($theirs)]);
        }
    });

    // on in another tab since this page was opened, off again just before this save gets the lock
    [, $update] = iplUpdate($this, '203.0.113.24', [], ['toggleIp', 'save'], null, fn () => ipLimit(['198.51.100.0/24', '203.0.113.24']));

    expect($waited)->toBe(1)->and(ipStored())->toEqual($theirs)->and($update['effects']['html'])->toMatch('/data-adv-err="ip-list".*?vừa được sửa ở nơi khác/su');
});

it('gives no advice to switch the limit off to a member who cannot, nor to a support session', function (string $who): void {
    iplOwnCloudflare();
    ipLimit(['198.51.100.0/24']);
    $owner = blockLibraryUser(1, 'owner');
    if ($who === 'support') {
        $staff = User::factory()->create(['name' => 'Staff support']);
        app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
        app(PlatformAccess::class)->forgetMemo();
        $token = app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail(1), $owner, 'Khách nhờ xem giới hạn', 15, IPL_UA);
        fromIp($this, '198.51.100.9')->withHeader('User-Agent', IPL_UA)->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);
    } else {
        $this->actingAs(blockLibraryUser(1, 'admin'));
    }

    $page = (string) fromIp($this, '198.51.100.9')->get('http://a.test/admin/settings/advanced')->assertOk()->getContent();
    expect($page)->toContain('Vì vậy giới hạn này không phân biệt được ai đang vào ở tên miền này.')
        ->not->toContain('Bạn nên tắt nó.')->not->toContain('Tắt và lưu rồi thì')->not->toContain('data-adv-ip-support');
})->with(['a member who only reads' => 'member', 'support' => 'support']);

it('does not switch the limit on from a page opened earlier, where the domain hides who asks', function (): void {
    iplOwnCloudflare();
    ipLimit(['198.51.100.0/24', '203.0.113.24']);
    $this->actingAs(blockLibraryUser(1, 'owner'));
    $offSince = fn () => ipLimit(['198.51.100.0/24', '203.0.113.24'], false);
    $off = fn (): array => ['on' => false, 'entries' => [['address' => '198.51.100.0/24', 'note' => ''], ['address' => '203.0.113.24', 'note' => '']]];

    // switched off in another tab since: a note changed here is saved and does not bring it back
    advSeenRow();
    [, $update] = iplUpdate($this, '198.51.100.9', ['ips.1.note' => 'Văn phòng', 'addresses' => '203.0.113.88'], ['save'], null, $offSince);
    expect($update['effects']['html'])->toContain('data-adv-ip-chip="off"')->not->toContain('data-adv-err=')
        ->and(ipStored())->toEqual(['on' => false, 'entries' => [['address' => '198.51.100.0/24', 'note' => ''], ['address' => '203.0.113.24', 'note' => 'Văn phòng']]])
        ->and(advSeenRow(null)['addresses'])->toBe(['203.0.113.88']);

    // switched off here and on again before that save: nothing of the switch changed in this tab either
    ipLimit(['198.51.100.0/24', '203.0.113.24']);
    iplUpdate($this, '198.51.100.9', ['ips.1.note' => 'Kho'], ['toggleIp', 'toggleIp', 'save'], null, $offSince);
    expect(ipStored()['on'])->toBeFalse();

    // another part of that page alone is saved, and leaves the limit as the other tab left it
    ipLimit(['198.51.100.0/24', '203.0.113.24']);
    iplUpdate($this, '198.51.100.9', ['addresses' => '203.0.113.77'], ['save'], null, $offSince);
    expect(ipStored())->toEqual($off())->and(advSeenRow(null)['addresses'])->toBe(['203.0.113.77']);

    // so does one whose list still shows an address of Cloudflare that another tab removed since
    ipLimit(['198.51.100.0/24', '203.0.113.24']);
    iplUpdate($this, '203.0.113.24', ['addresses' => '203.0.113.78'], ['save'], null, fn () => ipLimit(['203.0.113.24']));
    expect(ipStored()['entries'])->toHaveCount(1)->and(advSeenRow(null)['addresses'])->toBe(['203.0.113.78']);

    // and when that tab switched the limit off as well, from the address only that row let in
    ipLimit(['198.51.100.0/24', '203.0.113.24']);
    iplUpdate($this, '198.51.100.9', ['addresses' => '203.0.113.79'], ['save'], null, fn () => ipLimit(['203.0.113.24'], false));
    expect(ipStored())->toEqual(['on' => false, 'entries' => [['address' => '203.0.113.24', 'note' => '']]])->and(advSeenRow(null)['addresses'])->toBe(['203.0.113.79']);
});

it('leaves off an address of Cloudflare that another tab removes while this save waits, and saves the rest', function (): void {
    config(['services.cloudflare.edge_ranges' => ['198.51.100.0/24']]);
    ipLimit(['198.51.100.0/24', '203.0.113.24']);
    advSeenRow();
    $this->actingAs(blockLibraryUser(1, 'owner'));
    $theirs = ['on' => true, 'entries' => [['address' => '203.0.113.24', 'note' => '']]];
    $waited = 0;
    DB::listen(function (QueryExecuted $query) use (&$waited, $theirs): void {
        // the other tab's save ends just before this one gets the lock
        if ($waited === 0 && str_contains($query->sql, 'for no key update')) {
            $waited++;
            DB::connection('pgsql_admin')->table('site_settings')->where(['site_id' => 1, 'group_name' => AdminAddressLimit::GROUP, 'key' => AdminAddressLimit::KEY])
                ->update(['value' => json_encode($theirs)]);
        }
    });

    [, $update] = iplUpdate($this, '203.0.113.24', ['ips.1.note' => 'Văn phòng', 'addresses' => '203.0.113.88'], ['save']);

    expect($waited)->toBe(1)->and(ipStored())->toEqual(['on' => true, 'entries' => [['address' => '203.0.113.24', 'note' => 'Văn phòng']]])
        ->and(advSeenRow(null)['addresses'])->toBe(['203.0.113.88'])->and($update['effects']['html'])->not->toContain('data-adv-err=');
});

it('does not switch the limit on where the domain hides who asks, for a page drafted while it did not', function (): void {
    iplOwnCloudflare();
    $owner = blockLibraryUser(1, 'owner');
    $staff = User::factory()->create(['name' => 'Staff support']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $token = app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail(1), $owner, 'Khách nhờ bật giới hạn', 15, IPL_UA);
    fromIp($this, '203.0.113.24')->withHeader('User-Agent', IPL_UA)->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);

    // support is not held to the lock-out check, so only the refusal itself stands in the way
    $drafted = iplUpdate($this, '203.0.113.24', [], ['toggleIp', 'addIpRow'])[1];
    $response = fromIp($this, '198.51.100.9')->withHeader('X-Livewire', '1')->postJson('http://a.test/livewire/update', ['components' => [[
        'snapshot' => $drafted['snapshot'], 'updates' => ['ips.0.address' => '203.0.113.0/24'], 'calls' => [['method' => 'save', 'params' => [], 'metadata' => []]],
    ]]])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('Chưa lưu: giới hạn này đang tắt')->and(ipStored())->toBeNull();
});

it('takes no new address of Cloudflare into the list, on any domain', function (string $typed): void {
    config(['services.cloudflare.edge_ranges' => ['198.51.100.0/24', '2001:db8:cf::/48']]);
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleIp')->call('addIpRow')->set('ips.1.address', $typed)
        ->call('save')->assertHasErrors()
        ->assertSee('địa chỉ của Cloudflare')
        // nor by way of a list saved while the limit is off
        ->call('toggleIp')->call('save')->assertHasNoErrors()
        ->tap(fn () => expect(ipStored())->toEqual(['on' => false, 'entries' => [['address' => '127.0.0.1', 'note' => 'Máy bạn đang dùng']]]))
        ->call('toggleIp')->call('addIpRow')->set('ips.1.address', $typed)->call('save')->assertHasErrors());

    expect(ipStored()['on'])->toBeFalse();
})->with([
    'one address' => '198.51.100.9', 'a range' => '198.51.100.0/25', 'IPv6' => '2001:db8:cf:1::/64',
    'a wider range' => '198.51.96.0/20', 'a wider IPv6 range' => '2001:db8::/32',
]);

it('asks for an address when the list is on and empty', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleIp')->call('removeIpRow', 1)->call('save')
        ->assertHasErrors('ip.list')
        ->assertSee('Thêm ít nhất một địa chỉ mạng, hoặc tắt giới hạn này.'));

    expect(ipStored())->toBeNull();
});

it('holds at most fifty addresses', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $rows = array_map(fn (int $i): array => ['id' => $i, 'address' => '203.0.113.'.$i, 'note' => ''], range(1, 60));

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleIp')
        ->set('ips', $rows)
        ->assertCount('ips', AdminAddressLimit::MAX_ENTRIES)
        ->call('addIpRow')
        ->assertCount('ips', AdminAddressLimit::MAX_ENTRIES)
        ->assertSee('Danh sách có tối đa 50 địa chỉ.')
        ->call('addMyIp')
        ->assertCount('ips', AdminAddressLimit::MAX_ENTRIES)
        ->set('ips.49.address', '127.0.0.1')
        ->call('save')->assertHasNoErrors());

    expect(ipStored()['entries'])->toHaveCount(AdminAddressLimit::MAX_ENTRIES);
});

it('keeps the valid addresses when switched off, and records it', function (): void {
    ipLimit(['127.0.0.1', '203.0.113.0/24']);
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->assertSeeHtml('data-adv-ip-chip="on"')->assertSee('Đang giới hạn')
        ->call('addIpRow')->set('ips.2.address', 'not an address')
        ->call('toggleIp')->assertDontSeeHtml('data-adv-ip-row')
        ->call('save')->assertHasNoErrors()
        ->assertSeeHtml('data-adv-ip-chip="off"'));

    expect(ipStored())->toEqual(['on' => false, 'entries' => [['address' => '127.0.0.1', 'note' => ''], ['address' => '203.0.113.0/24', 'note' => '']]])
        ->and(ipAudits())->toBe([['action' => 'settings.admin_ip.off', 'meta' => ['on' => false, 'added' => [], 'count' => 2, 'removed' => []]]]);
});

it('records a changed list as a change, with the addresses that came and went, and leaves the other parts of the page alone', function (): void {
    ipLimit(['127.0.0.1', '198.51.100.7']);
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $lw = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        $lw->call('removeIpRow', $lw->get('ips.1.id'))
            ->call('addIpRow')->set('ips.1.address', '2001:DB8:1234:5678:0:0:0:1/64')->set('ips.1.note', 'Ghi chú văn phòng')
            ->call('save')->assertHasNoErrors();
    });

    expect(ipStored()['entries'][1]['address'])->toBe('2001:db8:1234:5678::/64')
        ->and(ipAudits())->toBe([['action' => 'settings.admin_ip.changed', 'meta' => ['on' => true, 'added' => ['2001:db8:1234:5678::/64'], 'count' => 2, 'removed' => ['198.51.100.7']]]])
        ->and(app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'storefront')->count()))->toBe(0);
});

it('records at most fifty addresses each way, and never the notes', function (): void {
    ipLimit(array_map(fn (int $i): string => '198.51.100.'.$i, range(1, 50)));
    $owner = blockLibraryUser(1, 'owner');
    $rows = array_map(fn (int $i): array => ['id' => 100 + $i, 'address' => '203.0.113.'.$i, 'note' => 'Ghi chú riêng'], range(1, 50));

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleIp')->set('ips', $rows)->call('save')->assertHasNoErrors());

    $audits = ipAudits();
    expect($audits)->toHaveCount(1)
        ->and($audits[0]['action'])->toBe('settings.admin_ip.off')
        ->and($audits[0]['meta']['count'])->toBe(50)
        ->and($audits[0]['meta']['added'])->toBe(array_map(fn (int $i): string => '203.0.113.'.$i, range(1, 50)))
        ->and($audits[0]['meta']['removed'])->toBe(array_map(fn (int $i): string => '198.51.100.'.$i, range(1, 50)))
        ->and(json_encode($audits[0]['meta'], JSON_UNESCAPED_UNICODE))->not->toContain('Ghi chú');
});

it('shows another holder of settings.manage the list read-only', function (): void {
    ipLimit(['127.0.0.1', '203.0.113.0/24']);
    $admin = blockLibraryUser(1, 'admin');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(AdvancedSettings::class)
        ->assertSet('readOnly', true)
        ->assertSee('Chỉ Chủ website làm mới được website và đổi được chế độ bảo trì, trang Điều khoản sử dụng, nơi được vào trang quản trị, mã nhúng thêm, việc tự khóa màn hình khi không dùng, việc bắt buộc thành viên bật xác thực 2 lớp, quyền đăng nhập của nhân viên hỗ trợ và đăng nhập không mật khẩu.')
        ->assertSeeHtml('data-adv-ip-row="2"')
        ->assertDontSeeHtml('data-adv-ip-remove')->assertDontSeeHtml('data-adv-ip-add-row')->assertDontSeeHtml('data-adv-ip-add-me')
        ->assertSee('Đã có trong danh sách'));
});

it('refuses every address-list change from a member who is not the owner', function (string $action, array $args): void {
    ipLimit(['127.0.0.1']);
    $admin = blockLibraryUser(1, 'admin');

    app(Tenancy::class)->enter(1, function () use ($admin, $action, $args): void {
        $lw = Livewire::actingAs($admin)->test(AdvancedSettings::class);
        $action === 'set' ? $lw->set(...$args)->assertForbidden() : $lw->call($action, ...$args)->assertForbidden();
    });

    expect(ipStored()['entries'])->toEqual([['address' => '127.0.0.1', 'note' => '']]);
})->with([
    'toggleIp' => ['toggleIp', []],
    'addIpRow' => ['addIpRow', []],
    'addMyIp' => ['addMyIp', []],
    'removeIpRow' => ['removeIpRow', [1]],
    'touchIp' => ['touchIp', [1]],
    'an address' => ['set', ['ips.0.address', '0.0.0.0/1']],
    'a note' => ['set', ['ips.0.note', 'x']],
    'the list' => ['set', ['ips', []]],
]);

it('refuses the address-list state from the browser side', function (string $property, mixed $value): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)->set($property, $value));
})->with([
    'the switch' => ['ipOn', true],
    'the saved switch' => ['ipSavedOn', true],
    'the tried flag' => ['ipTried', true],
    'the left rows' => ['ipTouched', [1]],
    'the row counter' => ['ipSeq', 0],
    'the list as loaded' => ['loadedIps', []],
])->throws(CannotUpdateLockedPropertyException::class);

it('puts settings.manage on every address-list action', function (string $method): void {
    $attrs = (new ReflectionMethod(AdvancedSettings::class, $method))->getAttributes(Authorize::class);
    expect($attrs)->toHaveCount(1)->and($attrs[0]->getArguments()[0])->toBe('settings.manage');
})->with(['toggleIp', 'addIpRow', 'addMyIp', 'removeIpRow', 'touchIp']);

/** Two tabs opened on the same list: the first does $first and saves, then the second does $second and saves. */
function iplTwoTabs(array $saved, Closure $first, Closure $second): mixed
{
    ipLimit($saved);
    $owner = blockLibraryUser(1, 'owner');

    return app(Tenancy::class)->enter(1, function () use ($owner, $first, $second): mixed {
        $a = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        $b = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        $first($a);
        $a->call('save')->assertReturned(true);
        $second($b);

        return $b->call('save');
    });
}

/** The saved list as address → note. */
function iplNotes(): array
{
    return array_column(ipStored()['entries'] ?? [], 'note', 'address');
}

it('saves what a tab changed in the list, and leaves what another tab changed since', function (): void {
    iplTwoTabs(
        ['127.0.0.1', '203.0.113.7', '203.0.113.8'],
        fn ($a) => $a->call('removeIpRow', $a->get('ips.1.id'))->call('addIpRow')->set('ips.2.address', '203.0.113.9')->set('ips.2.note', 'Kho')->set('ips.0.note', 'Máy chủ nhà'),
        fn ($b) => $b->set('ips.1.note', 'Nhà cũ')->set('ips.2.note', 'Xưởng')->call('addIpRow')->set('ips.3.address', '203.0.113.10'),
    )->assertReturned(true)->assertCount('ips', 4);

    // .7 was taken off there and stays off, its note typed here with it
    expect(iplNotes())->toBe(['127.0.0.1' => 'Máy chủ nhà', '203.0.113.8' => 'Xưởng', '203.0.113.10' => '', '203.0.113.9' => 'Kho'])
        ->and(ipAudits()[1]['meta'])->toBe(['on' => true, 'added' => ['203.0.113.10'], 'count' => 4, 'removed' => []]);
});

it('leaves the switch as another tab saved it when only the list changed here, and the list when only the switch did', function (): void {
    iplTwoTabs(['127.0.0.1', '203.0.113.7'], fn ($a) => $a->call('toggleIp'), fn ($b) => $b->set('ips.1.note', 'Xưởng'))->assertReturned(true);
    expect(ipStored()['on'])->toBeFalse()->and(iplNotes())->toBe(['127.0.0.1' => '', '203.0.113.7' => 'Xưởng']);

    iplTwoTabs(['127.0.0.1', '203.0.113.7'], fn ($a) => $a->call('removeIpRow', $a->get('ips.1.id')), fn ($b) => $b->call('toggleIp'))->assertReturned(true);
    expect(ipStored())->toEqual(['on' => false, 'entries' => [['address' => '127.0.0.1', 'note' => '']]]);
});

it('saves nothing when both tabs together would lock out the owner saving, or leave the list empty', function (): void {
    // this owner is let in by either row; each tab takes the other one off
    $saved = ['127.0.0.1', '127.0.0.0/24'];
    iplTwoTabs($saved, fn ($a) => $a->call('removeIpRow', $a->get('ips.0.id')), fn ($b) => $b->call('removeIpRow', $b->get('ips.1.id'))->set('addresses', '203.0.113.88'))
        ->assertReturned(false)->assertHasErrors('ip.list')->assertSee('Chưa lưu: phần giới hạn này vừa được sửa ở nơi khác')->assertCount('ips', 1);
    expect(iplNotes())->toBe(['127.0.0.0/24' => ''])->and(ipAudits())->toHaveCount(1)
        ->and(app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'storefront')->count()))->toBe(0);

    iplTwoTabs([...$saved, '203.0.113.7'], fn ($a) => $a->call('removeIpRow', $a->get('ips.0.id')), fn ($b) => $b->call('removeIpRow', $b->get('ips.1.id')))
        ->assertReturned(false)->assertHasErrors('ip.list');
    expect(array_keys(iplNotes()))->toBe(['127.0.0.0/24', '203.0.113.7']);

    // switched on there since: this tab saw it off, and only its note is applied
    ipLimit(['203.0.113.7'], false);
    $owner = blockLibraryUser(1, 'owner');
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $b = Livewire::actingAs($owner)->test(AdvancedSettings::class)->call('toggleIp')->set('ips.0.note', 'Xưởng')->call('toggleIp');
        // written straight into the row: ipLimit() enters the site itself, and would leave this one behind
        DB::connection('pgsql_admin')->table('site_settings')->where(['site_id' => 1, 'group_name' => AdminAddressLimit::GROUP, 'key' => AdminAddressLimit::KEY])
            ->update(['value' => json_encode(['on' => true, 'entries' => [['address' => '203.0.113.7', 'note' => ''], ['address' => '127.0.0.1', 'note' => '']]])]);
        $b->call('save')->assertReturned(true); // the address that lets them in was added there, and stays
    });
    expect(ipStored()['on'])->toBeTrue()->and(iplNotes())->toBe(['203.0.113.7' => 'Xưởng', '127.0.0.1' => '']);
});

it('says so when both tabs together add more addresses than the list holds', function (): void {
    $add = fn (string $address): Closure => fn ($tab) => $tab->call('addIpRow')->set('ips.49.address', $address);
    iplTwoTabs(['127.0.0.1', ...array_map(fn (int $i): string => '198.51.100.'.$i, range(1, 48))], $add('203.0.113.1'), $add('203.0.113.2'))
        ->assertReturned(false)->assertHasErrors('ip.list')->assertSee('cộng lại nhiều hơn 50');
    expect(iplNotes())->toHaveCount(50)->toHaveKey('203.0.113.1')->not->toHaveKey('203.0.113.2');
});

it('says why under a switch that is off, with the chip as the limit is stored', function (): void {
    // the last free place went to the other tab, and this one switches the limit off with one more
    $full = ['127.0.0.1', ...array_map(fn (int $i): string => '198.51.100.'.$i, range(1, 48))];
    $html = iplTwoTabs($full, fn ($a) => $a->call('addIpRow')->set('ips.49.address', '203.0.113.1'), fn ($b) => $b->call('addIpRow')->set('ips.49.address', '203.0.113.2')->call('toggleIp'))
        ->assertReturned(false)->assertSet('ipOn', false)->html();
    expect($html)->toMatch('/data-adv-err="ip-list".*?cộng lại nhiều hơn 50/su')->toContain('data-adv-ip-chip="on"')
        ->and(ipStored()['on'])->toBeTrue();

    // switched on there; the row mistyped here while the switch was on for a moment is not dropped unseen
    ipLimit(['127.0.0.1', '203.0.113.7'], false);
    $owner = blockLibraryUser(1, 'owner');
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $a = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        $b = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        $a->call('toggleIp')->call('save')->assertReturned(true);
        $html = $b->call('toggleIp')->set('ips.1.address', '203.0.113.999')->call('toggleIp')->call('save')->assertReturned(false)->html();
        expect($html)->toMatch('/data-adv-err="ip-list".*?vừa được sửa ở nơi khác/su')->toContain('data-adv-ip-chip="on"');
    });
    expect(ipStored()['on'])->toBeTrue()->and(array_keys(iplNotes()))->toBe(['127.0.0.1', '203.0.113.7']);
});

it('joins an address changed in place, and one added in both tabs with the note of the tab that wrote it', function (): void {
    $add = fn ($tab, string $note) => $tab->call('addIpRow')->set('ips.2.address', '203.0.113.9')->set('ips.2.note', $note);
    iplTwoTabs(
        ['127.0.0.1', '203.0.113.7'],
        fn ($a) => $add($a->set('ips.1.address', '203.0.113.8'), 'Kho'),
        fn ($b) => $add($b->set('ips.0.note', 'Máy chủ'), ''),
    )->assertReturned(true);
    expect(iplNotes())->toBe(['127.0.0.1' => 'Máy chủ', '203.0.113.9' => 'Kho', '203.0.113.8' => '']);
});

it('writes and records nothing when joining leaves the same rows in another order', function (): void {
    iplTwoTabs(['203.0.113.7', '127.0.0.1'], fn ($a) => $a->set('ips.0.address', '203.0.113.8'), fn ($b) => $b->set('ips.0.note', 'Nhà cũ'))->assertReturned(true);
    expect(array_keys(iplNotes()))->toBe(['203.0.113.8', '127.0.0.1'])->and(ipAudits())->toHaveCount(1);
});

it('saves the whole list of a page opened before the loaded list was kept', function (): void {
    $merge = fn (?array $loaded): array => (function () use ($loaded): array {
        $this->loadedIps = $loaded;

        return $this->mergedIps([['address' => '203.0.113.7', 'note' => ''], ['address' => '203.0.113.8', 'note' => '']], [['address' => '203.0.113.7', 'note' => '']]);
    })->call(new AdvancedSettings);

    expect(array_column($merge(null), 'address'))->toBe(['203.0.113.7'])                                     // what it took off is off
        ->and(array_column($merge(['203.0.113.7' => '']), 'address'))->toBe(['203.0.113.7', '203.0.113.8']); // not loaded here: added since
});

it('saves a note that differs only as text from the one stored', function (): void {
    ipLimit(['127.0.0.1']);
    $owner = blockLibraryUser(1, 'owner');
    foreach (['01', '1', '0901234567', '+0901234567'] as $note) {
        app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)->set('ips.0.note', $note)->call('save')->assertReturned(true));
        expect(iplNotes()['127.0.0.1'])->toBe($note);
    }
});

it('lets a tab write a note after another tab took off an address of Cloudflare both had loaded', function (): void {
    config(['services.cloudflare.edge_ranges' => ['198.51.100.0/24']]);
    iplTwoTabs(['198.51.100.0/24', '127.0.0.1'], fn ($a) => $a->call('removeIpRow', $a->get('ips.0.id')), fn ($b) => $b->set('ips.1.note', 'Máy chủ'))
        ->assertReturned(true)->assertHasNoErrors();
    expect(iplNotes())->toBe(['127.0.0.1' => 'Máy chủ']);
});
