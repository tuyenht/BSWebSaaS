<?php

use App\Modules\Admin\Livewire\AdvancedSettings;
use App\Modules\Admin\Livewire\ConsentNoticeSettings;
use App\Modules\Admin\Support\Settings\ChoosablePages;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Slugger;
use App\Modules\Storefront\EdgeCache\PurgeEdgeLine;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Authorize;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * Cài đặt › «Bảo mật & Nâng cao», the maintenance mode (site_settings storefront/maintenance): one
 * switch, the owner's words per website language, an optional reopen time in the website's time
 * zone (stored in UTC). Every holder of settings.manage may open it; only the website's owner (or a
 * platform operator) may change it, checked on every action. Saving purges the website's pages from
 * the edge, records who saved it, and touches no other website.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    // the embed code needs the plan's tracking.integrations (IntegrationsPlanLockTest); these websites have no plan
    enableTrackingIntegrations(1, 2);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/** @return array<string, mixed>|null */
function advStored(int $siteId = 1, string $key = 'maintenance'): ?array
{
    return app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()
        ->where('group_name', 'storefront')->where('key', $key)->first()?->value);
}

/** @return list<array{action: string, meta: mixed}> the embed-code audit rows after $after */
function advCodeAudits(int $after): array
{
    return app(Tenancy::class)->enter(1, fn () => AuditLog::query()->where('id', '>', $after)->orderBy('id')->get(['action', 'meta'])
        ->filter(fn (AuditLog $row): bool => str_starts_with((string) $row->action, 'settings.embed_code.'))
        ->map(fn (AuditLog $row): array => ['action' => (string) $row->action, 'meta' => $row->meta])->values()->all());
}

it('lets the owner turn maintenance on with words and a reopen time, stored in UTC', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-22 03:00:00', 'UTC'));
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->assertSee('Đang tắt')
            ->assertSee('Khi bật, khách chỉ thấy trang báo bảo trì kèm lời nhắn của bạn.')
            ->call('toggleMaintenance')
            ->set('messages.vi', '  Chúng tôi đang cập nhật chuyên mục sản phẩm.  ')
            ->set('reopenDate', '2026-11-22')
            ->set('reopenTime', '15:30')
            ->assertHasNoErrors()
            ->assertSee('Khách sẽ thấy: «Dự kiến xong lúc 22/11/2026 15:30.»')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Đã lưu Bảo mật &amp; Nâng cao.', false)
            ->assertSee('Website đang bảo trì')
            ->assertSee('Khách đang chỉ thấy trang báo bảo trì kèm lời nhắn dưới đây.')
            ->assertSee('Cập nhật lần cuối')
            ->assertSet('reopenTime', '15:30');
    });

    // 15:30 in Asia/Ho_Chi_Minh is 08:30 UTC
    expect(advStored())->toBe(['on' => true, 'messages' => ['vi' => 'Chúng tôi đang cập nhật chuyên mục sản phẩm.'], 'reopens_at' => '2026-11-22T08:30:00Z'])
        ->and(advStored(2))->toBeNull()
        // the embed code was not touched, so it has no row of its own
        ->and(advStored(1, 'embed_code'))->toBeNull()
        ->and(app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('key', 'maintenance')->value('updated_by')))->toBe($owner->id);
});

it('purges the website’s pages from the edge when maintenance is switched, and records it', function (): void {
    edgeCacheRecorder();
    Bus::fake([PurgeEdgeLine::class]); // the websites stay in the line, to be read
    countEdgeLine();
    $owner = blockLibraryUser(1, 'owner');
    $auditBefore = (int) app(Tenancy::class)->enter(1, fn () => AuditLog::query()->max('id')); // the audit log outlives a test

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)->call('toggleMaintenance')->call('save')->assertHasNoErrors());
    expect(edgeLineSites())->toBe([1])->and(edgeLineAnnounced())->toBe(1);
    Bus::assertDispatched(PurgeEdgeLine::class);

    // the waiting purge is done with: the next switch puts the website in the line again
    forgetEdgePurgeLine();
    countEdgeLine();
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)->call('toggleMaintenance')->call('save')->assertHasNoErrors());
    expect(edgeLineSites())->toBe([1])
        ->and(edgeLineAnnounced())->toBe(1)
        ->and(advStored()['on'])->toBeFalse()
        ->and(app(Tenancy::class)->enter(1, fn () => AuditLog::query()->where('id', '>', $auditBefore)->orderBy('id')->pluck('action')->filter(fn (string $a): bool => str_starts_with($a, 'settings.maintenance.'))->values()->all()))
        ->toBe(['settings.maintenance.on', 'settings.maintenance.off']);
});

it('keeps each language’s words, and leaves out an empty one', function (): void {
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true, 'created_at' => now(), 'updated_at' => now()]);
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->assertSee('Lời nhắn — Tiếng Việt')->assertSee('Lời nhắn — English')
            ->assertSee('Khách xem bản English thấy lời này. Để trống thì dùng câu chung bằng English.')
            ->set('messages.vi', '')
            ->set('messages.en', 'Back soon.')
            ->call('save')->assertHasNoErrors();
    });

    expect(advStored()['messages'])->toBe(['en' => 'Back soon.']);
});

it('asks for both a day and an hour, and refuses a time already past', function (array $sets, string $message): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-22 03:00:00', 'UTC'));
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner, $sets, $message): void {
        $lw = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        foreach ($sets as [$property, $value]) {
            $lw->set($property, $value);
        }
        $lw->assertHasErrors('reopen')->assertSee($message)
            ->call('save')->assertHasErrors('reopen')->assertSee('Chưa lưu được: hãy sửa các ô đang báo lỗi.');
    });

    expect(advStored())->toBeNull();
})->with([
    'an hour with no day' => [[['reopenTime', '15:30']], 'Chọn cả ngày, hoặc xóa giờ nếu không muốn ghi thời gian.'],
    'a day, then its hour cleared' => [[['reopenDate', '2026-11-23'], ['reopenTime', '15:30'], ['reopenTime', '']], 'Chọn cả giờ, hoặc xóa ngày nếu không muốn ghi thời gian.'],
    'a time already past' => [[['reopenDate', '2026-11-22'], ['reopenTime', '09:00']], 'Thời gian này đã qua. Chọn một lúc sau bây giờ, hoặc để trống.'],
]);

it('tells a day without its hour only once the hour is left or on save', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->set('reopenDate', '2030-01-01')
            ->assertHasNoErrors()
            ->call('save')
            ->assertHasErrors('reopen')
            ->assertSee('Chọn cả giờ, hoặc xóa ngày nếu không muốn ghi thời gian.');
    });
});

it('saves a reopen time that has passed since it was saved, unchanged', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'maintenance', 'value' => ['on' => true, 'messages' => [], 'reopens_at' => '2026-01-01T01:00:00Z']]));

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->assertSet('reopenDate', '2026-01-01')->assertSet('reopenTime', '08:00')
            ->call('toggleMaintenance')
            ->call('save')
            ->assertHasNoErrors();
    });

    expect(advStored())->toBe(['on' => false, 'messages' => [], 'reopens_at' => '2026-01-01T01:00:00Z']);
});

it('refuses words longer than the limit', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->set('messages.vi', str_repeat('a', 501))
            ->assertHasErrors('messages.vi')
            ->assertSee('Lời nhắn dài quá 500 ký tự. Hãy rút gọn lại.')
            ->call('save')->assertHasErrors('messages.vi');
    });

    expect(advStored())->toBeNull();
});

it('shows another holder of settings.manage the page «Chỉ xem», with no save bar', function (): void {
    $admin = blockLibraryUser(1, 'admin');

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(AdvancedSettings::class)
            ->assertSet('readOnly', true)
            ->assertSee('Chỉ xem')
            ->assertSee('Chỉ Chủ website đổi được mục này.')
            ->assertSee('nên chỉ xem được. Chỉ Chủ website làm mới được website và đổi được chế độ bảo trì, trang Điều khoản sử dụng, nơi được vào trang quản trị, mã nhúng thêm, việc tự khóa màn hình khi không dùng, việc bắt buộc thành viên bật xác thực 2 lớp, quyền đăng nhập của nhân viên hỗ trợ và đăng nhập không mật khẩu.')
            ->assertSeeHtml('disabled aria-disabled="true"')
            ->assertDontSeeHtml('data-set-savebar')
            ->assertDontSee('Ví dụ: Chúng tôi đang cập nhật');
    });
});

it('refuses every change from a member who is not the owner', function (string $action, array $args): void {
    $admin = blockLibraryUser(1, 'admin');

    app(Tenancy::class)->enter(1, function () use ($admin, $action, $args): void {
        $lw = Livewire::actingAs($admin)->test(AdvancedSettings::class);
        if ($action === 'set') {
            $lw->set(...$args)->assertForbidden();
        } else {
            $lw->call($action, ...$args)->assertForbidden();
        }
    });

    expect(advStored())->toBeNull();
})->with([
    'toggleMaintenance' => ['toggleMaintenance', []],
    'save' => ['save', []],
    'resetChanges' => ['resetChanges', []],
    'a message' => ['set', ['messages.vi', 'x']],
    'the day' => ['set', ['reopenDate', '2030-01-01']],
    'the hour' => ['set', ['reopenTime', '10:00']],
    'the addresses that still see the website' => ['set', ['addresses', '203.0.113.24']],
    'toggleCode' => ['toggleCode', []],
    'a confirmed save' => ['save', [true]],
    'a code box' => ['set', ['code.foot', '<script></script>']],
    'the embed-code question' => ['set', ['askCode', true]],
    'the privacy page' => ['set', ['policyPage', '']],
    'the terms page' => ['set', ['termsPage', '']],
    'toggleSupport' => ['toggleSupport', []],
    'togglePasskey' => ['togglePasskey', []],
    'allowPasskey' => ['allowPasskey', []],
    'the passkey question' => ['set', ['askPasskey', true]],
]);

it('refuses the switch from the browser side too', function (string $property, mixed $value): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)->set($property, $value));
})->with([
    'the switch' => ['maintenanceOn', true],
    'read-only' => ['readOnly', false],
    'the saved switch' => ['savedOn', true],
    'the loaded addresses' => ['loadedAddresses', []],
    'the saved time' => ['savedReopen', '2020-01-01 00:00'],
    'the code switch' => ['codeOn', true],
    'the running code' => ['codeRunning', true],
    'the confirmation' => ['codeAcknowledged', true],
    'the support switch' => ['supportOn', false],
    'the saved support switch' => ['supportSavedOn', false],
])->throws(CannotUpdateLockedPropertyException::class);

it('lets a platform operator change it', function (): void {
    $operator = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($operator->fresh())->test(AdvancedSettings::class)
        ->assertSet('readOnly', false)->call('toggleMaintenance')->call('save')->assertHasNoErrors());

    expect(advStored()['on'])->toBeTrue();
});

it('refuses the page to a member without settings.manage, and the owner of another website', function (): void {
    $editor = blockLibraryUser(1, 'editor');
    $otherOwner = blockLibraryUser(2, 'owner');

    $this->actingAs($editor)->get('http://a.test/admin/settings/advanced')->assertForbidden();
    $this->actingAs($editor)->get('http://a.test/admin/settings/advanced/preview')->assertForbidden();
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($editor)->test(AdvancedSettings::class)->assertForbidden());
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($otherOwner)->test(AdvancedSettings::class)->assertForbidden());
});

it('opens over HTTP for the owner and the admin, and lists it in the menu for the owner only', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $admin = blockLibraryUser(1, 'admin');

    $this->actingAs($owner)->get('http://a.test/admin/settings/advanced')->assertOk()->assertSee('Chế độ bảo trì')->assertSee('Xem trang khách sẽ thấy');
    $this->actingAs($owner)->get('http://a.test/admin/settings/integrations')->assertOk()->assertSee('/admin/settings/advanced', false);
    $this->actingAs($admin)->get('http://a.test/admin/settings/advanced')->assertOk()->assertSee('Chỉ xem');
    $this->actingAs($admin)->get('http://a.test/admin/settings/integrations')->assertOk()->assertDontSee('/admin/settings/advanced', false);
});

it('shows the owner what visitors will see, in the language asked for, never cached', function (): void {
    app(Tenancy::class)->enter(1, fn () => SiteProfile::query()->create(['brand_name' => 'Ánh Kim Hà']));
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'maintenance', 'value' => ['on' => false, 'messages' => ['vi' => 'Đang nâng cấp kho hàng.'], 'reopens_at' => null]]));
    $owner = blockLibraryUser(1, 'owner');

    $response = $this->actingAs($owner)->get('http://a.test/admin/settings/advanced/preview')->assertOk();
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $response->headers->get('X-Robots-Tag'))->toContain('noindex')
        ->and((string) $response->getContent())->toContain('Website đang bảo trì')->toContain('Đang nâng cấp kho hàng.');

    $this->actingAs($owner)->get('http://a.test/admin/settings/advanced/preview?locale=xx')->assertNotFound();
});

it('puts settings.manage on every action, not only in boot()', function (string $method): void {
    $attrs = (new ReflectionMethod(AdvancedSettings::class, $method))->getAttributes(Authorize::class);
    expect($attrs)->toHaveCount(1)->and($attrs[0]->getArguments()[0])->toBe('settings.manage');
})->with(['toggleMaintenance', 'toggleCode', 'toggleSupport', 'togglePasskey', 'allowPasskey', 'save', 'resetChanges', 'dismissToast']);

// ── «Máy vẫn xem được website khi bảo trì» ───────────────────────────────────

/** @return list<array{action: string, meta: mixed}> the maintenance audit rows after $after */
function advMaintenanceAudits(int $after): array
{
    return app(Tenancy::class)->enter(1, fn () => AuditLog::query()->where('id', '>', $after)->orderBy('id')->get(['action', 'meta'])
        ->filter(fn (AuditLog $row): bool => str_starts_with((string) $row->action, 'settings.maintenance.'))
        ->map(fn (AuditLog $row): array => ['action' => (string) $row->action, 'meta' => $row->meta])->values()->all());
}

/** @param list<string> $addresses */
function advSeenSaved(array $addresses, bool $on = true): void
{
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'maintenance'], ['value' => ['on' => $on, 'messages' => ['vi' => 'Bảo trì'], 'reopens_at' => null, 'addresses' => $addresses]]));
}

it('shows the addresses that still see the website only while maintenance is on, and keeps them when it is turned off', function (): void {
    edgeCacheRecorder();
    $owner = blockLibraryUser(1, 'owner');
    $before = (int) app(Tenancy::class)->enter(1, fn () => AuditLog::query()->max('id'));

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->assertDontSeeHtml('id="adv-seen"')
            ->call('toggleMaintenance')
            ->assertSee('Máy vẫn xem được website khi bảo trì')
            ->assertSee('Mỗi dòng một địa chỉ IP — dãy số nhận ra mạng của văn phòng bạn, để người ở đó chưa đăng nhập vẫn xem được. Để trống: chỉ thành viên đã đăng nhập.')
            ->assertSeeHtml('placeholder="113.161.42.10"')
            ->assertSeeHtml('<label for="adv-seen"')
            ->assertSeeHtml('aria-describedby="adv-seen-h"')
            // Windows line endings, blank lines, spaces, commas, one address twice (written as IPv6 too)
            ->set('addresses', "  203.0.113.24 \r\n\r\n203.0.113.24/32, ::ffff:203.0.113.24\r\n2001:DB8:1234:5678:9::1/64\t;198.51.100.0/24\r\n")
            ->assertHasNoErrors()
            ->call('save')->assertReturned(true)
            ->assertSet('addresses', "203.0.113.24\n2001:db8:1234:5678::/64\n198.51.100.0/24")
            // blank lines and line endings are no change of their own
            ->set('addresses', "203.0.113.24\r\n\r\n 2001:db8:1234:5678::/64\r\n198.51.100.0/24\r\n")
            ->call('save')->assertReturned(true)
            ->call('toggleMaintenance')->assertDontSeeHtml('id="adv-seen"')
            ->call('save')->assertReturned(true);
    });

    expect(advStored())->toEqual(['on' => false, 'messages' => [], 'reopens_at' => null, 'addresses' => ['203.0.113.24', '2001:db8:1234:5678::/64', '198.51.100.0/24']])
        ->and(advStored(2))->toBeNull();
    $audits = advMaintenanceAudits($before);
    expect(array_column($audits, 'action'))->toBe(['settings.maintenance.on', 'settings.maintenance.addresses_changed', 'settings.maintenance.off'])
        // how many, never which
        ->and($audits[1]['meta'])->toEqual(['count' => 3, 'added' => 3, 'removed' => 0]);
});

it('records a changed list while maintenance stays on, purges the pages, and leaves the key out once it is empty', function (): void {
    edgeCacheRecorder();
    Bus::fake([PurgeEdgeLine::class]);
    advSeenSaved(['203.0.113.24', '198.51.100.7']);
    forgetEdgePurgeLine();
    countEdgeLine();
    $owner = blockLibraryUser(1, 'owner');
    $before = (int) app(Tenancy::class)->enter(1, fn () => AuditLog::query()->max('id'));

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->set('addresses', "203.0.113.24\n192.0.2.0/24")->call('save')->assertReturned(true));
    expect(edgeLineSites())->toBe([1])->and(advStored()['addresses'])->toBe(['203.0.113.24', '192.0.2.0/24']);

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)->set('addresses', ' ')->call('save')->assertReturned(true));
    expect(advStored())->toEqual(['on' => true, 'messages' => ['vi' => 'Bảo trì'], 'reopens_at' => null]);

    $audits = advMaintenanceAudits($before);
    expect(array_column($audits, 'action'))->toBe(['settings.maintenance.addresses_changed', 'settings.maintenance.addresses_changed'])
        ->and($audits[0]['meta'])->toEqual(['count' => 2, 'added' => 1, 'removed' => 1])
        ->and($audits[1]['meta'])->toEqual(['count' => 0, 'added' => 0, 'removed' => 2]);
});

it('tells which line is wrong and why, and saves nothing until it is right', function (string $typed, array $says): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner, $typed, $says): void {
        $lw = Livewire::actingAs($owner)->test(AdvancedSettings::class)->call('toggleMaintenance')->set('messages.vi', 'Đang nâng cấp.')->set('addresses', $typed)->assertHasErrors('addresses');
        foreach ($says as $text) {
            $lw->assertSee($text);
        }
        $lw->assertSeeHtml('aria-describedby="adv-seen-err adv-seen-h"')
            ->call('save')->assertReturned(false)->assertHasErrors('addresses')->assertSee('Chưa lưu được: hãy sửa các ô đang báo lỗi.')
            // the box stays in view while it holds a fault, also with the switch off
            ->call('toggleMaintenance')->assertSeeHtml('id="adv-seen"')
            ->call('save')->assertReturned(false)
            ->set('addresses', '203.0.113.24')->assertHasNoErrors()->call('save')->assertReturned(true);
    });

    expect(advStored()['addresses'])->toBe(['203.0.113.24']);
})->with([
    'two wrong lines, counted as they stand in the box' => ["203.0.113.24\r\n\r\n113.161.42\r\nvăn phòng", ['Dòng 3: «113.161.42» chưa đúng dạng địa chỉ mạng.', 'Dòng 4: «văn» chưa đúng dạng địa chỉ mạng.']],
    'every address' => ['0.0.0.0/0', ['Dòng 1: «0.0.0.0/0» là mọi địa chỉ trên internet, nên ai cũng sẽ xem được website đang bảo trì.']],
    'every IPv6 address' => ["203.0.113.24\n::/0", ['Dòng 2: «::/0» là mọi địa chỉ trên internet']],
    'too wide a range' => ['128.0.0.0/1', ['Dòng 1: «128.0.0.0/1» là một dải quá rộng', 'nên nhiều người lạ sẽ xem được website đang bảo trì.']],
    'an address of Cloudflare' => ["203.0.113.24\n104.16.0.9", ['Dòng 2: «104.16.0.9» là địa chỉ của Cloudflare']],
    'a range inside Cloudflare’s' => ['104.16.0.0/16', ['Dòng 1: «104.16.0.0/16» là địa chỉ của Cloudflare']],
    'a wider range that starts at Cloudflare’s' => ['104.16.0.0/12', ['Dòng 1: «104.16.0.0/12» là một dải rộng, gồm cả địa chỉ của Cloudflare']],
    'a wider range with some of Cloudflare’s' => ['162.156.0.0/14', ['Dòng 1: «162.156.0.0/14» là một dải rộng, gồm cả địa chỉ của Cloudflare']],
    'a character that shows nothing' => ["203.0.113.24\n\0", ['Dòng 2:', 'chưa đúng dạng địa chỉ mạng.']],
    'a wrong end after the slash' => ['203.0.113.0/33', ['Dòng 1: «203.0.113.0/33» có phần sau dấu / chưa đúng.']],
    'markup, shown as text' => ['<script>x</script>', ['Dòng 1: «<script>x</script>» chưa đúng dạng địa chỉ mạng.']],
    'control characters' => ["203.0.113.24\u{0007}", ['Dòng 1:']],
    '51 addresses' => [implode("\n", array_map(fn (int $n): string => '203.0.113.'.$n, range(1, 51))), ['Danh sách có tối đa 50 địa chỉ.']],
    '100 KB of text' => [str_repeat('9', 102400), ['Danh sách quá dài.']],
    '100 KB of spaces around an address' => [str_repeat(' ', 102400).'203.0.113.24', ['Danh sách quá dài.']],
]);

it('saves the page with a range of Cloudflare the list already held, and takes no new one', function (): void {
    advSeenSaved(['162.156.0.0/14', '203.0.113.24']);
    $owner = blockLibraryUser(1, 'owner');

    $lw = app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->set('messages.vi', 'Đang nâng cấp.')->call('save')->assertReturned(true)->assertHasNoErrors()
        ->set('addresses', "162.156.0.0/14\n203.0.113.24\n104.16.0.0/12")->assertHasErrors('addresses')->call('save')->assertReturned(false));
    expect(advStored()['addresses'])->toBe(['162.156.0.0/14', '203.0.113.24'])->and(advStored()['messages'])->toBe(['vi' => 'Đang nâng cấp.']);

    // once taken off and saved, it is a new one like any other
    app(Tenancy::class)->enter(1, fn () => $lw->set('addresses', '203.0.113.24')->call('save')->assertReturned(true)
        ->set('addresses', "203.0.113.24\n162.156.0.0/14")->assertHasErrors('addresses')->call('save')->assertReturned(false));
    expect(advStored()['addresses'])->toBe(['203.0.113.24']);
});

it('saves words and embed code that differ only as text from those stored', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'maintenance', 'value' => ['on' => false, 'messages' => ['vi' => '01'], 'reopens_at' => null]]);
        SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'embed_code', 'value' => [
            'on' => true, 'code' => ['head' => '1', 'body_top' => '', 'body_end' => '', 'foot' => ''], 'acknowledged_at' => '2026-11-01T00:00:00Z', 'acknowledged_by' => $owner->id,
        ]]);
        Livewire::actingAs($owner)->test(AdvancedSettings::class)->set('messages.vi', '1')->set('code.head', '1.0')->call('save')->assertReturned(true);
    });

    expect(advStored()['messages'])->toBe(['vi' => '1'])->and(advStored(1, 'embed_code')['code']['head'])->toBe('1.0');
});

it('takes fifty addresses, a repeated one not counted', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $fifty = array_map(fn (int $n): string => '203.0.113.'.$n, range(1, 50));

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleMaintenance')->set('addresses', implode("\n", [...$fifty, '203.0.113.7']))->call('save')->assertReturned(true));

    expect(advStored()['addresses'])->toBe($fifty);
});

it('says the list has no effect only on a domain whose own Cloudflare hides who asks', function (): void {
    config(['tenancy.base_domains' => ['platform.test'], 'tenancy.primary_base' => 'platform.test', 'services.cloudflare.edge_ranges' => ['198.51.100.0/24']]);
    advSeenSaved(['203.0.113.24']);
    $this->actingAs(blockLibraryUser(1, 'owner'));
    $page = fn (string $ip): string => (string) $this->withServerVariables(['REMOTE_ADDR' => $ip])->get('http://a.test/admin/settings/advanced')->assertOk()->getContent();

    expect($page('198.51.100.9'))->toContain('Danh sách này không có tác dụng ở tên miền đang mở')
        ->and($page('203.0.113.24'))->not->toContain('data-adv-seen-unknown')->toContain('id="adv-seen"');
});

it('takes the addresses only as one text from the browser', function (string $property, mixed $value): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)->set($property, $value)->assertStatus(422));

    expect(advStored())->toBeNull();
})->with([
    'a list' => ['addresses', ['203.0.113.24']],
    'nothing' => ['addresses', null],
    'a part of it' => ['addresses.0', '203.0.113.24'],
]);

it('never writes back a list this tab left alone: an address taken off in another tab stays off', function (): void {
    advSeenSaved(['203.0.113.24', '198.51.100.7']);
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $older = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        Livewire::actingAs($owner)->test(AdvancedSettings::class)->set('addresses', '203.0.113.24')->call('save')->assertReturned(true);
        $older->set('messages.vi', 'Đang nâng cấp.')->call('save')->assertReturned(true)->assertSet('addresses', '203.0.113.24');
    });

    expect(advStored()['addresses'])->toBe(['203.0.113.24'])->and(advStored()['messages'])->toBe(['vi' => 'Đang nâng cấp.']);
});

it('applies what this tab added and took off to the list another tab changed since', function (): void {
    advSeenSaved(['203.0.113.24', '198.51.100.7', '192.0.2.5']);
    $owner = blockLibraryUser(1, 'owner');
    $before = (int) app(Tenancy::class)->enter(1, fn () => AuditLog::query()->max('id'));

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $older = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        // the other tab takes 198.51.100.7 off and adds 203.0.113.50
        Livewire::actingAs($owner)->test(AdvancedSettings::class)->set('addresses', "203.0.113.24\n192.0.2.5\n203.0.113.50")->call('save')->assertReturned(true);
        // this one, whose box still shows it, takes 192.0.2.5 off and adds 203.0.113.60
        $older->set('addresses', "203.0.113.24\n198.51.100.7\n203.0.113.60")->call('save')->assertReturned(true)
            ->assertSet('addresses', "203.0.113.24\n203.0.113.60\n203.0.113.50");
    });

    expect(advStored()['addresses'])->toBe(['203.0.113.24', '203.0.113.60', '203.0.113.50'])
        ->and(array_map(fn (array $row): array => $row['meta'], advMaintenanceAudits($before)))->toEqual([
            ['count' => 3, 'added' => 1, 'removed' => 1], ['count' => 3, 'added' => 1, 'removed' => 1],
        ]);
});

it('saves nothing when both tabs together list more addresses than it may hold, and says so', function (): void {
    $some = fn (int $from, int $to): array => array_map(fn (int $n): string => '203.0.113.'.$n, range($from, $to));
    advSeenSaved($some(1, 10));
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner, $some): void {
        $older = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        Livewire::actingAs($owner)->test(AdvancedSettings::class)->set('addresses', implode("\n", $some(1, 40)))->call('save')->assertReturned(true);
        // saved from the dialog that confirms the extra code: it closes, so the fault can be read
        $older->set('addresses', implode("\n", [...$some(1, 10), ...$some(41, 51)]))
            ->call('toggleCode')->set('code.head', '<script>window.x = 1;</script>')->call('save')->assertReturned(false)->assertSet('askCode', true)
            ->call('save', true)->assertReturned(false)->assertHasErrors('addresses')->assertSet('askCode', false)
            ->assertSee('Danh sách vừa được thêm địa chỉ ở nơi khác, cộng lại nhiều hơn 50.');
    });

    expect(advStored()['addresses'])->toBe($some(1, 40));
});

it('never writes back what this tab left alone: the switch, the words and the reopen time', function (string $first, array $second): void {
    CarbonImmutable::setTestNow('2026-12-01 03:00:00');
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'maintenance'], ['value' => json_decode($first, true)]));
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner, $second): void {
        $older = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        $newer = Livewire::actingAs($owner)->test(AdvancedSettings::class)->call('toggleMaintenance');
        foreach ($second as $field => $value) {
            $newer->set($field, $value);
        }
        $newer->call('save')->assertReturned(true);
        $older->set('addresses', '203.0.113.24')->call('save')->assertReturned(true);
    });
    $was = json_decode($first, true);

    expect(advStored())->toEqual([
        'on' => ! $was['on'],
        'messages' => isset($second['messages.vi']) ? ['vi' => $second['messages.vi']] : $was['messages'],
        'reopens_at' => isset($second['reopenDate']) ? '2026-12-20T01:00:00Z' : $was['reopens_at'],
        'addresses' => ['203.0.113.24'],
    ]);
})->with([
    'the website was opened elsewhere' => ['{"on":true,"messages":{"vi":"Bảo trì"},"reopens_at":"2026-12-10T01:00:00Z"}', []],
    'the website was closed elsewhere, with words and a time' => ['{"on":false,"messages":{},"reopens_at":null}', ['messages.vi' => 'Đang nâng cấp.', 'reopenDate' => '2026-12-20', 'reopenTime' => '08:00']],
]);

it('keeps the words of a language switched on after this tab was opened', function (array $typed, array $kept): void {
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'maintenance'], ['value' => ['on' => true, 'messages' => ['vi' => 'Bảo trì', 'en' => 'Back soon.', 'ja' => '準備中'], 'reopens_at' => null]]));
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner, $typed, $kept): void {
        $tab = Livewire::actingAs($owner)->test(AdvancedSettings::class)->assertDontSee('Lời nhắn — English');
        foreach (['en', 'ja'] as $locale) {
            DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => $locale, 'is_default' => false, 'enabled' => true, 'is_public' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        app(SiteLocale::class)->forget();

        $tab->set('addresses', '203.0.113.24')->assertSee('Lời nhắn — English');
        foreach ($typed as [$field, $value]) {
            $tab->set($field, $value);
        }
        $tab->call('save')->assertReturned(true)->assertSet('messages', $kept);
    });

    expect(advStored())->toEqual(['on' => true, 'messages' => $kept, 'reopens_at' => null, 'addresses' => ['203.0.113.24']]);
})->with([
    'nothing typed for either' => [[], ['vi' => 'Bảo trì', 'en' => 'Back soon.', 'ja' => '準備中']],
    // the browser sends the words of every language when a box is typed in for the first time
    'words typed for one of two' => [[['messages', ['vi' => 'Bảo trì', 'en' => 'Open again on Monday.']]], ['vi' => 'Bảo trì', 'en' => 'Open again on Monday.', 'ja' => '準備中']],
    'typed, then cleared' => [[['messages', ['vi' => 'Bảo trì', 'en' => 'Open']], ['messages.en', '']], ['vi' => 'Bảo trì', 'en' => 'Back soon.', 'ja' => '準備中']],
]);

it('deletes the words of a language whose box was emptied', function (): void {
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'maintenance'], ['value' => ['on' => true, 'messages' => ['vi' => 'Bảo trì', 'en' => 'Back soon.'], 'reopens_at' => null]]));
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true, 'created_at' => now(), 'updated_at' => now()]);
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->assertSet('messages', ['vi' => 'Bảo trì', 'en' => 'Back soon.'])
        ->set('messages.en', '')->call('save')->assertReturned(true));

    expect(advStored()['messages'])->toBe(['vi' => 'Bảo trì']);
});

it('keeps the words of a language switched off and on again while other words are typed', function (): void {
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'maintenance'], ['value' => ['on' => true, 'messages' => ['vi' => 'Bảo trì', 'ja' => '準備中'], 'reopens_at' => null]]));
    $switchOn = function (string $locale): void {
        DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => $locale, 'is_default' => false, 'enabled' => true, 'is_public' => true, 'created_at' => now(), 'updated_at' => now()]);
        app(SiteLocale::class)->forget();
    };
    $switchOn('ja');
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner, $switchOn): void {
        $tab = Livewire::actingAs($owner)->test(AdvancedSettings::class)->assertSet('messages', ['vi' => 'Bảo trì', 'ja' => '準備中']);
        DB::connection('pgsql_admin')->table('site_locales')->where('site_id', 1)->where('locale', 'ja')->delete();
        $switchOn('en');

        // the browser sends the words of every language it holds when a box is typed in for the first time
        $tab->set('messages', [...$tab->get('messages'), 'en' => 'Back soon.']);
        $switchOn('ja');
        $switchOn('zh');
        $tab->set('messages', [...$tab->get('messages'), 'zh' => '维护中'])->call('save')->assertReturned(true);
    });

    expect(advStored()['messages'])->toEqual(['vi' => 'Bảo trì', 'ja' => '準備中', 'en' => 'Back soon.', 'zh' => '维护中']);
});

it('lets support change the list for the owner, recorded as the switch is', function (): void {
    advSeenSaved(['198.51.100.7']);
    $owner = blockLibraryUser(1, 'owner');
    $before = (int) app(Tenancy::class)->enter(1, fn () => AuditLog::query()->max('id'));
    $session = app('session')->driver();
    $session->flush();
    request()->setLaravelSession($session);
    auth()->login($owner);
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    app(SupportSession::class)->start($staff, $owner, 1, 'Kiểm tra', now()->addMinutes(30), null);

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)->set('addresses', '203.0.113.24')->call('save')->assertReturned(true));
    $session->flush();

    expect(advStored()['addresses'])->toBe(['203.0.113.24'])
        ->and(array_column(advMaintenanceAudits($before), 'action'))->toBe(['settings.maintenance.addresses_changed']);
});

it('shows a member who is not the owner the addresses read-only', function (): void {
    advSeenSaved(['203.0.113.24']);
    $admin = blockLibraryUser(1, 'admin');

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $html = Livewire::actingAs($admin)->test(AdvancedSettings::class)->assertSet('addresses', '203.0.113.24')->html();
        expect(preg_match('~<textarea id="adv-seen"[^>]*\breadonly\b[^>]*>~', $html))->toBe(1)->and($html)->not->toContain('113.161.42.10');
    });
});

// ── «Mã nhúng thêm» ─────────────────────────────────────────────────────────

it('asks the owner to confirm the first save that turns code on, then saves it, purges and records it without the code', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-22 03:00:00', 'UTC'));
    edgeCacheRecorder();
    Bus::fake([PurgeEdgeLine::class]); // the websites stay in the line, to be read
    countEdgeLine();
    $owner = blockLibraryUser(1, 'owner');
    $auditBefore = (int) app(Tenancy::class)->enter(1, fn () => AuditLog::query()->max('id'));
    $code = '<script>window.dataLayer = []; /* secret-ish provider key 1234 */</script>';

    app(Tenancy::class)->enter(1, function () use ($owner, $code): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->assertSee('Mã nhúng thêm')
            ->assertSee('Trang bạn mở khi đã đăng nhập không chạy mã này.')
            ->assertSee('Mở Tích hợp &amp; Theo dõi', false)
            ->assertDontSeeHtml('data-adv-code-box')
            ->call('toggleCode')
            ->assertSeeHtml('data-adv-code-box="head"')->assertSeeHtml('data-adv-code-box="foot"')
            ->assertSee('Không khuyên dùng')->assertSee('Khuyên dùng')
            ->set('code.foot', $code)
            ->assertHasNoErrors()
            // the first save asks, and keeps nothing yet
            ->call('save')
            ->assertReturned(false)
            ->assertSet('askCode', true)
            ->assertSee('Bật mã nhúng thêm cho website?')
            ->assertSee('Tôi hiểu. Mã này do tôi tự thêm và tôi chịu trách nhiệm về nó.');
    });
    expect(advStored(1, 'embed_code'))->toBeNull()
        ->and(edgeLineSites())->toBe([]);

    app(Tenancy::class)->enter(1, function () use ($owner, $code): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->call('toggleCode')->set('code.foot', $code)
            ->call('save')->assertSet('askCode', true)
            // «Hủy» closes it and nothing is kept; a confirmation sent without the question open asks again
            ->set('askCode', false)
            ->call('save', true)
            ->assertReturned(false)
            ->assertSet('askCode', true)
            ->call('save', true)
            ->assertReturned(true)
            ->assertSet('askCode', false)
            ->assertSet('codeRunning', true)
            ->assertSee('Đang chạy trên website')
            ->assertSee('Đã lưu Bảo mật &amp; Nâng cao.', false);
    });

    expect(advStored(1, 'embed_code'))->toEqual(['on' => true, 'code' => ['head' => '', 'body_top' => '', 'body_end' => '', 'foot' => $code], 'acknowledged_at' => '2026-11-22T03:00:00Z', 'acknowledged_by' => $owner->id])
        ->and(advStored(2, 'embed_code'))->toBeNull()
        // the maintenance part did not change, so it was not written
        ->and(advStored())->toBeNull()
        ->and(edgeLineSites())->toBe([1])
        ->and(edgeLineAnnounced())->toBe(1);

    $rows = advCodeAudits($auditBefore);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['action'])->toBe('settings.embed_code.on')
        ->and($rows[0]['meta']['bytes'])->toEqual(['head' => 0, 'body_top' => 0, 'body_end' => 0, 'foot' => strlen($code)])
        ->and($rows[0]['meta']['acknowledged'])->toBeTrue()
        ->and(json_encode($rows[0]['meta']))->not->toContain('dataLayer')->not->toContain('1234');
});

it('never asks again once the first enable was confirmed, and keeps the code when switched off', function (): void {
    edgeCacheRecorder();
    Bus::fake([PurgeEdgeLine::class]); // the websites stay in the line, to be read
    $owner = blockLibraryUser(1, 'owner');
    $auditBefore = (int) app(Tenancy::class)->enter(1, fn () => AuditLog::query()->max('id'));
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'embed_code', 'value' => [
        'on' => true, 'code' => ['head' => '', 'body_top' => '', 'body_end' => '', 'foot' => '<script>a()</script>'], 'acknowledged_at' => '2026-11-01T00:00:00Z', 'acknowledged_by' => $owner->id,
    ]]));

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->assertSee('Đang chạy trên website')
            ->call('toggleCode')
            ->assertSee('Mã đã lưu được giữ lại nhưng không chạy trên website khi công tắc tắt.')
            ->call('save')->assertReturned(true)->assertSet('askCode', false)
            ->assertSee('Đang tắt')
            ->call('toggleCode')->set('code.head', '<meta name="x" content="y">')
            ->call('save')->assertReturned(true)->assertSet('askCode', false)
            ->assertSee('Đang chạy trên website');
    });

    expect(advStored(1, 'embed_code'))->toEqual(['on' => true, 'code' => ['head' => '<meta name="x" content="y">', 'body_top' => '', 'body_end' => '', 'foot' => '<script>a()</script>'], 'acknowledged_at' => '2026-11-01T00:00:00Z', 'acknowledged_by' => $owner->id])
        ->and(array_column(advCodeAudits($auditBefore), 'action'))->toBe(['settings.embed_code.off', 'settings.embed_code.on'])
        ->and(edgeLineSites())->toBe([1]);
});

it('needs no confirmation to keep code switched off, and keeps it for later', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleCode')->set('code.body_top', '<noscript>x</noscript>')->call('toggleCode')
        ->call('save')->assertReturned(true)->assertSet('askCode', false));

    expect(advStored(1, 'embed_code'))->toEqual(['on' => false, 'code' => ['head' => '', 'body_top' => '<noscript>x</noscript>', 'body_end' => '', 'foot' => ''], 'acknowledged_at' => null, 'acknowledged_by' => null]);
});

it('refuses code longer than the limit in any box, and keeps nothing', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->call('toggleCode')
            ->set('code.head', str_repeat('a', 32 * 1024))
            ->assertHasNoErrors()
            ->set('code.head', str_repeat('a', 32 * 1024 + 1))
            ->assertHasErrors('code.head')
            ->assertSee('Mã ở ô này dài quá 32 KB.')
            ->call('save', true)->assertReturned(false)->assertHasErrors('code.head')->assertSet('askCode', false);
    });

    expect(advStored(1, 'embed_code'))->toBeNull();
});

it('keeps only the four places, as text', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->set('code.elsewhere', '<script>x()</script>')
        ->assertSet('code', ['head' => '', 'body_top' => '', 'body_end' => '', 'foot' => ''])
        ->set('code.foot', ['not', 'text'])
        ->assertSet('code.foot', ''));
});

it('shows another holder of settings.manage the saved code read-only, never as page markup', function (): void {
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'embed_code', 'value' => [
        'on' => true, 'code' => ['head' => '', 'body_top' => '', 'body_end' => '', 'foot' => '<script>window.advLeak = 1;</script>'], 'acknowledged_at' => '2026-11-01T00:00:00Z', 'acknowledged_by' => null,
    ]]));
    $admin = blockLibraryUser(1, 'admin');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(AdvancedSettings::class)
        ->assertSee('Đang chạy trên website')
        ->assertSeeHtml('data-adv-code-box="foot"')
        ->assertSeeHtml('readonly')
        ->assertSet('code.foot', '<script>window.advLeak = 1;</script>')
        ->assertDontSeeHtml('<script>window.advLeak = 1;</script>'));

    $this->actingAs($admin)->get('http://a.test/admin/settings/advanced')->assertOk()->assertDontSee('<script>window.advLeak = 1;</script>', false);
});

it('takes no confirmation the server did not ask for', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleCode')->set('code.foot', '<script>a()</script>')
        ->call('save', true)->assertReturned(false)->assertSet('askCode', true));

    expect(advStored(1, 'embed_code'))->toBeNull();
});

it('never writes back a part this tab left alone: code switched off in another tab stays off', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'embed_code', 'value' => [
        'on' => true, 'code' => ['head' => '', 'body_top' => '', 'body_end' => '', 'foot' => '<script>broken(</script>'], 'acknowledged_at' => '2026-11-01T00:00:00Z', 'acknowledged_by' => $owner->id,
    ]]));
    $auditBefore = (int) app(Tenancy::class)->enter(1, fn () => AuditLog::query()->max('id'));

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $older = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        // another tab switches the broken code off
        Livewire::actingAs($owner)->test(AdvancedSettings::class)->call('toggleCode')->call('save')->assertReturned(true);
        // the older tab saves only the maintenance words
        $older->set('messages.vi', 'Đang nâng cấp.')->call('save')->assertReturned(true);
    });

    expect(advStored(1, 'embed_code')['on'])->toBeFalse()
        ->and(advStored()['messages'])->toBe(['vi' => 'Đang nâng cấp.'])
        ->and(array_column(advCodeAudits($auditBefore), 'action'))->toBe(['settings.embed_code.off']);
});

// ── «Cho phép nhân viên hỗ trợ đăng nhập dưới tên thành viên» ───────────────────────────

/** @return array<string, mixed>|null the saved support switch of $siteId */
function advSupportStored(int $siteId = 1): ?array
{
    return app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()
        ->where('group_name', 'support_access')->where('key', 'config')->first()?->value);
}

/** @return list<mixed> the meta of each support-switch audit row of site 1 after $after */
function advSupportAudits(int $after): array
{
    return app(Tenancy::class)->enter(1, fn () => AuditLog::query()->where('id', '>', $after)
        ->where('action', 'settings.support_access.changed')->orderBy('id')->pluck('meta')->all());
}

it('lets the owner switch support sign-in off and on again, each save stored and recorded with what it was', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $auditBefore = (int) app(Tenancy::class)->enter(1, fn () => AuditLog::query()->max('id'));

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->assertSee('Cho phép nhân viên hỗ trợ đăng nhập dưới tên thành viên')
            ->assertSee('Đang cho phép')
            ->assertSeeHtml('wire:click="toggleSupport"')
            ->assertSet('supportOn', true)
            ->call('toggleSupport')
            ->assertSet('supportOn', false)
            ->assertViewHas('changes', 1)
            ->call('save')->assertReturned(true)
            ->assertSet('supportSavedOn', false)
            ->assertViewHas('changes', 0);
    });
    expect(advSupportStored())->toMatchArray(['enabled' => false]);

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->assertSet('supportOn', false)
        ->call('toggleSupport')->call('save')->assertReturned(true));

    expect(advSupportStored())->toMatchArray(['enabled' => true])
        ->and(advSupportStored(2))->toBeNull()
        // jsonb keeps its own key order: compared by content
        ->and(advSupportAudits($auditBefore))->toEqual([
            ['enabled' => false, 'was' => true],
            ['enabled' => true, 'was' => false],
        ]);
});

it('says what the support switch does to outside applications only while they may connect', function (bool $on): void {
    config(['mcp.connections.enabled' => $on]);
    $owner = blockLibraryUser(1, 'owner');
    $visits = 'mỗi lần đều ghi nhật ký và báo Chủ website. Tắt thì không nhân viên nào đăng nhập dưới tên thành viên được.';
    $applications = ' Công tắc này cũng cho Quản trị nền tảng kết nối ứng dụng ngoài (như Claude Code) để xem nội dung, thêm bản nháp và thêm chuyển hướng cho website; mỗi lần cho phép đều ghi nhật ký. Tắt thì các ứng dụng đó ngừng ngay; bật lại thì chúng dùng tiếp được.';

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->assertSeeHtml($visits.($on ? $applications : '').'</p>'));
})->with(['they may connect' => true, 'they may not' => false]);

it('writes and records nothing for the support switch when it was not changed', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $auditBefore = (int) app(Tenancy::class)->enter(1, fn () => AuditLog::query()->max('id'));

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        // switched there and back: nothing left to save for it
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->call('toggleSupport')->call('toggleSupport')->assertViewHas('changes', 0)
            ->set('messages.vi', 'Đang nâng cấp.')
            ->call('save')->assertReturned(true);
    });

    expect(advSupportStored())->toBeNull()
        ->and(advSupportAudits($auditBefore))->toBe([]);

    // two tabs switch it off: the second save finds it already off and records nothing more
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $first = Livewire::actingAs($owner)->test(AdvancedSettings::class)->call('toggleSupport');
        $second = Livewire::actingAs($owner)->test(AdvancedSettings::class)->call('toggleSupport');
        $first->call('save')->assertReturned(true);
        $second->call('save')->assertReturned(true);
    });

    expect(advSupportStored())->toMatchArray(['enabled' => false])
        ->and(advSupportAudits($auditBefore))->toEqual([['enabled' => false, 'was' => true]]);
});

it('shows a member who is not the owner the support switch read-only, and refuses to change it', function (string $who): void {
    $member = $who === 'admin' ? blockLibraryUser(1, 'admin') : blockLibraryUser(1, 'editor', ['settings.manage']);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        Livewire::actingAs($member)->test(AdvancedSettings::class)
            ->assertSet('readOnly', true)
            ->assertSee('Cho phép nhân viên hỗ trợ đăng nhập dưới tên thành viên')
            ->assertSee('mã nhúng thêm, việc tự khóa màn hình khi không dùng, việc bắt buộc thành viên bật xác thực 2 lớp, quyền đăng nhập của nhân viên hỗ trợ và đăng nhập không mật khẩu.')
            ->assertDontSeeHtml('wire:click="toggleSupport"');
        Livewire::actingAs($member)->test(AdvancedSettings::class)->call('toggleSupport')->assertForbidden();
        Livewire::actingAs($member)->test(AdvancedSettings::class)->call('save')->assertForbidden();
    });

    expect(advSupportStored())->toBeNull();
})->with(['admin', 'an editor given settings.manage']);

it('switches only the current website’s support sign-in', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    app(Tenancy::class)->enter(2, fn () => SiteSetting::query()->create(['group_name' => 'support_access', 'key' => 'config', 'value' => ['enabled' => true]]));

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)->call('toggleSupport')->call('save')->assertReturned(true));

    expect(advSupportStored())->toMatchArray(['enabled' => false])
        ->and(advSupportStored(2))->toMatchArray(['enabled' => true]);
});

/** A page of website 1 with Vietnamese words. */
function advPage(string $title, string $status = 'published'): string
{
    return app(Tenancy::class)->enter(1, function () use ($title, $status): string {
        $entry = Entry::query()->create(['type' => 'page', 'status' => $status, 'published_at' => now()]);
        $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => Slugger::make($title), 'status' => $status, 'body' => ['blocks' => []]]);

        return (string) $entry->ulid;
    });
}

/** The page stored for $group.$key of website 1, or null. */
function advChosen(string $group, string $key): ?string
{
    return app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', $group)->where('key', $key)->first()?->value['ulid'] ?? null);
}

it('chooses the privacy page and the terms page among the published pages, and saves only what changed', function (): void {
    $privacy = advPage('Bảo mật thông tin');
    $terms = advPage('Điều khoản chung');
    advPage('Bản nháp', 'draft');
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner, $terms): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->assertSee('Trang Chính sách bảo mật')->assertSee('Trang Điều khoản sử dụng')->assertSee('Liên kết tự hiện ở chân trang.')
            ->assertSee('Bảo mật thông tin · /bao-mat-thong-tin')->assertDontSee('Bản nháp')
            ->set('termsPage', $terms)->call('save')->assertReturned(true)->assertHasNoErrors()->assertSet('termsPage', $terms);
    });
    expect(advChosen('tracking', 'consent_policy_page'))->toBeNull()->and(advChosen('storefront', 'terms_page'))->toBe($terms)
        ->and(advStored())->toBeNull();

    app(Tenancy::class)->enter(1, function () use ($owner, $privacy, $terms): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)->assertSet('termsPage', $terms)
            ->set('policyPage', $privacy)->set('termsPage', '')->call('save')->assertReturned(true);
    });
    expect(advChosen('tracking', 'consent_policy_page'))->toBe($privacy)->and(advChosen('storefront', 'terms_page'))->toBeNull();
});

it('refuses a page visitors cannot open, names the field and saves nothing', function (): void {
    $draft = advPage('Bản nháp', 'draft');
    $privacy = advPage('Bảo mật thông tin');
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleMaintenance')->set('policyPage', $privacy)->set('termsPage', $draft)
        ->call('save')->assertReturned(false)->assertHasErrors('termsPage')->assertHasNoErrors('policyPage')
        ->assertSeeHtml('data-adv-err="legal-terms"')->assertSeeHtml('aria-describedby="adv-lg-terms-err"')
        ->assertSee('Trang này chưa mở được cho mọi khách'));

    expect(advChosen('tracking', 'consent_policy_page'))->toBeNull()->and(advChosen('storefront', 'terms_page'))->toBeNull()->and(advStored())->toBeNull();
});

it('takes the refusal away once another page is chosen, and leaves a choice another tab made since', function (): void {
    $draft = advPage('Bản nháp', 'draft');
    $terms = advPage('Điều khoản chung');
    $privacy = advPage('Bảo mật thông tin');
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner, $draft, $terms, $privacy): void {
        $tab = Livewire::actingAs($owner)->test(AdvancedSettings::class)->set('termsPage', $draft)->call('save')->assertHasErrors('termsPage')
            ->set('termsPage', $terms)->assertHasNoErrors()->assertDontSeeHtml('data-adv-err="legal-terms"');
        Livewire::actingAs($owner)->test(AdvancedSettings::class)->set('policyPage', $privacy)->call('save')->assertReturned(true);
        $tab->call('save')->assertReturned(true);
    });

    expect(advChosen('tracking', 'consent_policy_page'))->toBe($privacy)->and(advChosen('storefront', 'terms_page'))->toBe($terms);
});

it('offers old legal pages on a website with more pages than the list holds, and says on both screens that the list is cut', function (): void {
    advPage('Điều khoản sử dụng');
    advPage('隐私政策');
    advPage('Trang cũ nhất');
    advPage('Sofa lưng cao');
    advPage('Goriyo kiyaku');
    advPage('Honsha no puraibashi');
    foreach (range(1, ChoosablePages::LIMIT) as $n) {
        advPage('Trang số '.$n);
    }
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)->assertSeeHtml('data-adv-lg-many')
            ->assertSee('Điều khoản sử dụng · /dieu-khoan-su-dung')->assertSee('隐私政策 · /yin-si-zheng-ce')
            ->assertSee('/goriyo-kiyaku')->assertSee('/honsha-no-puraibashi')->assertDontSee('Trang cũ nhất')->assertDontSee('Sofa lưng cao');
        Livewire::actingAs($owner)->test(ConsentNoticeSettings::class)->assertSeeHtml('data-cn-policy-many')->assertDontSee('Trang cũ nhất');
        expect(app(ChoosablePages::class)->all('vi', []))->toHaveCount(ChoosablePages::LIMIT);
    });
});

it('says when a chosen page can no longer be opened, keeps it on another save, and says when there is no page to choose', function (): void {
    $terms = advPage('Điều khoản chung');
    $owner = blockLibraryUser(1, 'owner');
    app(Tenancy::class)->enter(1, function () use ($owner, $terms): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)->assertDontSeeHtml('data-adv-lg-none')->set('termsPage', $terms)->call('save')->assertReturned(true);
        Entry::query()->where('ulid', $terms)->first()?->update(['status' => 'draft']);

        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->assertSeeHtml('data-adv-lg-gone')->assertSee('Trang đã chọn không còn mở được cho mọi khách')
            ->assertSeeHtml('data-adv-lg-none')->assertSee('Chưa có trang nào đang đăng bằng ngôn ngữ chính của website.')
            ->call('toggleMaintenance')->call('save')->assertReturned(true);
        expect(advChosen('storefront', 'terms_page'))->toBe($terms);
    });
});

it('does not let support choose the pages for the owner', function (string $field): void {
    $terms = advPage('Điều khoản chung');
    $owner = blockLibraryUser(1, 'owner');
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $agent = 'Mozilla/5.0 (support desk)';
    $token = app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail(1), $owner, 'Khách nhờ chọn trang', 15, $agent);
    $this->withHeader('User-Agent', $agent)->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);

    $page = (string) $this->get('http://a.test/admin/settings/advanced')->assertOk()->getContent();
    expect(preg_match('~<select[^>]*id="adv-lg-terms"[^>]*\bdisabled\b~', $page))->toBe(1)->and($page)->toContain('data-adv-lg-locked')
        ->and(preg_match('/wire:snapshot="([^"]*advanced-settings[^"]*)"/', $page, $m))->toBe(1);
    $this->withHeader('X-Livewire', '1')->postJson('http://a.test/livewire/update', ['components' => [[
        'snapshot' => html_entity_decode($m[1]), 'updates' => [$field => $terms], 'calls' => [['method' => 'save', 'params' => [], 'metadata' => []]],
    ]]])->assertForbidden();

    expect(advChosen('storefront', 'terms_page'))->toBeNull()->and(advChosen('tracking', 'consent_policy_page'))->toBeNull();
})->with(['policyPage', 'termsPage']);
