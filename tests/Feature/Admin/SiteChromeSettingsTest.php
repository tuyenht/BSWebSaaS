<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\SiteChromeSettings;
use App\Modules\Admin\Support\SiteOwner;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\SiteLocale as SiteLocaleContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\StorefrontChrome;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Đầu trang & chân trang»: the form over storefront.header and storefront.footer. An untouched save
 * changes nothing, one edit changes one value, and whatever the form cannot show stays as stored. The places
 * the footer names are another screen's (PlacesSettingsTest).
 * The screen is for the platform's super admins alone, who reach a website through a support session: a
 * website's own members, its owner included, neither see it nor reach anything behind it.
 */

const CHROME_SCREEN_UA = 'Mozilla/5.0 (header and footer support)';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    config(['cms.map_hosts' => ['maps.app.goo.gl']]);
});

afterEach(function (): void {
    Livewire::flushState();
});

function chromeScreenMember(array $permissions = ['settings.manage'], int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'site-admin', $permissions));

    return $user->fresh();
}

/** The website's owner, with every right the screen's actions ask for unless $permissions says otherwise. */
function chromeScreenOwner(array $permissions = ['settings.manage', 'media.view', 'menus.manage']): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, SiteOwner::ROLE, $permissions));

    return $user->fresh();
}

function chromeScreenSuperAdmin(): User
{
    $user = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));

    return $user->fresh();
}

/** A platform staff member with these platform roles. */
function chromeScreenStaff(string ...$roles): User
{
    $user = User::factory()->create(['name' => 'Lê Hoàng Phúc']);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($roles));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** $staff enters website 1 as $member through a real support link. */
function chromeScreenEnter(User $staff, User $member): void
{
    Notification::fake();
    Mail::fake();
    $token = app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail(1), $member, 'Khách nhờ sửa chân trang', 30, CHROME_SCREEN_UA);
    chromeScreenVisit("/admin/support/enter?token={$token}")->assertStatus(303);
}

function chromeScreenVisit(string $path): TestResponse
{
    return test()->get('http://a.test'.$path, ['User-Agent' => CHROME_SCREEN_UA]);
}

/** What the browser posts for one action of the screen on the page $html it has open, with the fields changed since. */
function chromeScreenPost(string $html, string $method, array $params = [], array $updates = []): TestResponse
{
    return test()->postJson('http://a.test/livewire/update', ['components' => [[
        'snapshot' => screenSnapshot($html, 'app.modules.admin.livewire.site-chrome-settings'), 'updates' => $updates,
        'calls' => [['method' => $method, 'params' => $params, 'metadata' => []]],
    ]]], ['User-Agent' => CHROME_SCREEN_UA, 'X-Livewire' => '1']);
}

/** Settings can be searched for on website 1. Before its first request, which remembers the modules. */
function chromeScreenSearchable(): void
{
    DB::connection('pgsql_admin')->table('site_modules')->insertOrIgnore(['site_id' => 1, 'module_key' => 'settings', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
}

/** What the admin's search answers $word with. */
function chromeScreenSearch(string $word): string
{
    return (string) json_encode(test()->getJson('http://a.test/admin/search/quick?q='.urlencode($word), ['User-Agent' => CHROME_SCREEN_UA])->assertOk()->json(), JSON_UNESCAPED_SLASHES);
}

function chromeScreenPut(string $key, array $value, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => $key], ['value' => $value]));
}

function chromeScreenGet(string $key, int $site = 1): ?array
{
    return app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->where('group_name', 'storefront')->where('key', $key)->first()?->value);
}

function chromeScreenAudits(): int
{
    return app(Tenancy::class)->enter(1, fn (): int => AuditLog::query()->where('action', 'settings.chrome.changed')->count());
}

function chromeScreenEnglish(): void
{
    app(Tenancy::class)->enter(1, fn () => SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]));
    app(SiteLocaleContext::class)->forget();
}

function chromeScreenPicture(string $slug): Media
{
    $hash = hash('sha256', $slug);

    return app(Tenancy::class)->enter(1, fn (): Media => Media::query()->create([
        'collection' => 'brand', 'slug' => $slug, 'hash' => $hash, 'original_filename' => $slug.'.png',
        'storage_key' => 's/brand/'.$slug.'-'.substr($hash, 0, 12).'.png',
        'mime' => 'image/png', 'size' => 1_000, 'width' => 512, 'height' => 512,
    ]));
}

/** Values in every shape an older writer may have left. */
function chromeScreenAwkward(): array
{
    $picture = chromeScreenPicture('xuong')->id;
    $header = [
        'search' => false, 'drawer_tone' => 'dark', 'own_key' => ['a' => 1],
        'top_bar' => ['note' => 'kept', 'items' => [
            ['kind' => 'phone', 'text' => 'Hotline: 0912 000 111', 'value' => '0912000111', 'from' => 'sm', 'phone_only_below' => 'lg', 'extra' => 'x'],
            ['kind' => 'address', 'text' => ['vi' => 'Xuân Sơn', 'en' => 'Xuan Son', 'zh' => '春山'], 'sync' => false, 'from' => 'md'],
            ['kind' => 'link', 'text' => ['vi' => 'Bảng giá'], 'url' => '/bang-gia'],
        ]],
    ];
    $footer = [
        'about' => 'Giới thiệu chung', 'columns_menu_region' => 'footer', 'own_key' => true,
        'copyright' => ['holder' => ['vi' => 'An Vinh', 'zh' => '安荣'], 'start_year' => 2019],
        'factories' => [
            ['key' => 'nha-may-1', 'title' => 'NHÀ MÁY 1', 'phone' => '0243 000 000', 'image_media_id' => $picture, 'area_m2' => 2000, 'lat' => 21.0655337, 'lng' => 105.45],
            ['title' => ['vi' => 'NHÀ MÁY 2', 'zh' => '二厂'], 'approximate' => true],
        ],
    ];
    chromeScreenPut('header', $header);
    chromeScreenPut('footer', $footer);

    return [$header, $footer];
}

/** The mark a save by $user leaves now. */
function chromeScreenMark(User $user): array
{
    return ['saved_as' => ['by' => $user->id, 'platform' => true, 'at' => now()->toIso8601String()]];
}

/** @param  Closure(Testable): void  $do */
function chromeScreenOn(Closure $do, ?User $who = null, int $site = 1): void
{
    $who ??= chromeScreenSuperAdmin();
    app(Tenancy::class)->enter($site, fn () => $do(Livewire::actingAs($who)->test(SiteChromeSettings::class)));
}

dataset('chrome screen outsiders', [
    'a member without settings.manage' => [fn () => chromeScreenMember(['entries.view'])],
    'the website owner, with settings.manage' => [fn () => chromeScreenOwner()],
]);

it('leaves everything as stored on an untouched save, whatever shape it is in', function (): void {
    chromeScreenEnglish();
    [$header, $footer] = chromeScreenAwkward();

    chromeScreenOn(fn (Testable $lw) => $lw->call('setLocale', 'en')->call('save')->assertHasNoErrors()->assertReturned(true));

    expect(chromeScreenGet('header'))->toEqual($header)
        ->and(chromeScreenGet('footer'))->toEqual($footer)
        ->and(chromeScreenAudits())->toBe(0);
});

it('writes only the value that was edited', function (Closure $edit, Closure $expected): void {
    $this->freezeSecond();
    chromeScreenEnglish();
    [$header, $footer] = $was = chromeScreenAwkward();

    chromeScreenOn(function (Testable $lw) use ($edit): void {
        $edit($lw, $lw->instance()->order);
        $lw->call('save')->assertHasNoErrors();
    }, $who = chromeScreenSuperAdmin());

    $expected($header, $footer);
    $header += $header === $was[0] ? [] : chromeScreenMark($who);
    $footer += $footer === $was[1] ? [] : chromeScreenMark($who);
    expect(chromeScreenGet('header'))->toEqual($header)->and(chromeScreenGet('footer'))->toEqual($footer)->and(chromeScreenAudits())->toBe(1);
})->with([
    'a switch of the header' => [
        fn (Testable $lw) => $lw->set('header.sticky', false),
        function (array &$h): void {
            $h['sticky'] = false;
        },
    ],
    'one language of words stored without a language' => [
        fn (Testable $lw) => $lw->set('footer.about.en', 'About us'),
        function (array &$h, array &$f): void {
            $f['about'] = ['vi' => 'Giới thiệu chung', 'en' => 'About us'];
        },
    ],
    'one language of a map' => [
        fn (Testable $lw, array $o) => $lw->set("top.{$o[1]}.text.en", 'New'),
        function (array &$h): void {
            $h['top_bar']['items'][1]['text']['en'] = 'New';
        },
    ],
    'the sizes' => [
        fn (Testable $lw, array $o) => $lw->set("top.{$o[0]}.show", 'lg+md'),
        function (array &$h): void {
            $h['top_bar']['items'][0] = [...$h['top_bar']['items'][0], 'from' => 'lg', 'phone_only_below' => 'md'];
        },
    ],
    'the source of an item with none stored' => [
        fn (Testable $lw, array $o) => $lw->set("top.{$o[0]}.sync", '0'),
        function (array &$h): void {
            $h['top_bar']['items'][0]['sync'] = false;
        },
    ],
    'an emptied year' => [
        fn (Testable $lw) => $lw->set('footer.year', ''),
        function (array &$h, array &$f): void {
            unset($f['copyright']['start_year']);
        },
    ],
]);

it('shows an item with no source stored as the storefront reads it, and keeps that when it moves', function (): void {
    app(Tenancy::class)->enter(1, fn () => SiteProfile::query()->updateOrCreate([], ['hotline' => '0988 777 666']));
    chromeScreenPut('header', ['top_bar' => ['items' => [
        ['kind' => 'phone', 'text' => 'Hotline: 0912 000 111', 'value' => '0912000111'],
        ['kind' => 'phone', 'text' => '0912 000 222', 'value' => '0912000222'],
    ]]]);

    chromeScreenOn(function (Testable $lw): void {
        [$a, $b] = $lw->instance()->order;
        $lw->assertSet("top.{$a}.sync", '1')->assertSet("top.{$b}.sync", '0')->assertSee('Hotline: 0988 777 666')
            ->call('move', $b, -1)->call('save')->assertHasNoErrors();
    });

    $items = chromeScreenGet('header')['top_bar']['items'];
    expect($items[0]['value'])->toBe('0912000222')->and($items[0]['sync'])->toBeFalse()
        ->and($items[1]['value'])->toBe('0912000111')->and($items[1]['sync'])->toBeTrue();
});

it('adds a top bar item, and leaves the places of the footer as they are', function (): void {
    chromeScreenPut('footer', ['factories' => [['key' => 'nha-may-1', 'title' => 'Nhà máy 1']]]);

    chromeScreenOn(function (Testable $lw): void {
        $lw->call('addTop');
        $t = $lw->instance()->order[0];
        $lw->set("top.{$t}.kind", 'link')->set("top.{$t}.text.vi", 'Bảng giá')->set("top.{$t}.value", '/bang-gia')
            ->call('save')->assertHasNoErrors()->assertSet('askFirst', true) // its first header
            ->call('confirmFirst')->assertHasNoErrors()->assertReturned(true);
    });

    expect(chromeScreenGet('header')['top_bar']['items'])->toEqual([['kind' => 'link', 'text' => ['vi' => 'Bảng giá'], 'url' => '/bang-gia', 'from' => 'xs']])
        ->and(chromeScreenGet('footer'))->toEqual(['factories' => [['key' => 'nha-may-1', 'title' => 'Nhà máy 1']]]);
});

it('drops a value of the kind before when the kind changes', function (): void {
    chromeScreenAwkward();
    chromeScreenOn(function (Testable $lw): void {
        $id = $lw->instance()->order[0];
        $lw->set("top.{$id}.kind", 'link')->assertSet("top.{$id}.value", '')->assertSet("top.{$id}.sync", '0')
            ->call('save')->assertHasErrors("top.{$id}.value")->assertDispatched('chrome-first-error')
            ->set("top.{$id}.value", '/lien-he')->assertHasNoErrors()->call('save');
    });
    expect(chromeScreenGet('header')['top_bar']['items'][0])->toEqual(['kind' => 'link', 'text' => 'Hotline: 0912 000 111', 'url' => '/lien-he', 'from' => 'sm', 'phone_only_below' => 'lg', 'extra' => 'x']);
});

it('refuses a value it cannot keep, at its own field, and writes nothing', function (string $field, string $value, ?string $at = null): void {
    [$header, $footer] = chromeScreenAwkward();
    chromeScreenOn(function (Testable $lw) use ($field, $value, $at): void {
        $o = $lw->instance()->order;
        $name = fn (string $f): string => strtr($f, ['{T}' => $o[1], '{L}' => $o[2]]);
        $lw->set($name($field), $value)->call('save')->assertReturned(false)->assertHasErrors($name($at ?? $field));
    });
    expect(chromeScreenGet('header'))->toEqual($header)->and(chromeScreenGet('footer'))->toEqual($footer)->and(chromeScreenAudits())->toBe(0);
})->with([
    'a year of the future' => ['footer.year', '2999'],
    'a year in words' => ['footer.year', '20l9'],
    'a script as the credit link' => ['footer.credit_url', 'javascript:alert(1)'],
    'too long an introduction' => ['footer.about.vi', str_repeat('a', 301), 'footer.about'],
    'too long a top bar text' => ['top.{T}.text.vi', str_repeat('a', 121), 'top.{T}.text'],
    'a link to another website' => ['top.{L}.value', 'https://example.com/x'],
]);

it('removes a row, offers it back, and holds the limit of the list', function (): void {
    chromeScreenPut('header', ['top_bar' => ['items' => array_map(fn (int $i): array => ['kind' => 'link', 'text' => "L{$i}", 'url' => '/a'], range(1, 4))]]);

    chromeScreenOn(function (Testable $lw): void {
        $before = $lw->instance()->order;
        $lw->call('addTop')->assertSet('order', $before)
            ->call('move', $before[0], -1)->call('move', 'zz', 1)->call('remove', 'zz')->assertSet('order', $before)
            ->call('remove', $before[2])->assertSee('Hoàn tác')
            ->call('undoRemove')->assertSet('order', $before)
            ->call('remove', $before[2])->call('addTop')->set('toast', '')
            ->call('undoRemove');
        expect(count($lw->instance()->order))->toBe(4);
    });
});

it('refuses a top bar somebody else changed meanwhile, and keeps the draft', function (): void {
    chromeScreenAwkward();
    chromeScreenOn(function (Testable $lw): void {
        $id = $lw->instance()->order[1];
        $lw->set("top.{$id}.text.vi", 'Sơn Tây');
        SiteSetting::query()->where('key', 'header')->first()->update(['value' => ['top_bar' => ['items' => [['kind' => 'link', 'text' => 'Khác', 'url' => '/khac']]]]]);
        $lw->call('save')->assertReturned(false)->assertSee('Có người vừa sửa danh sách này')->assertSet("top.{$id}.text.vi", 'Sơn Tây')
            ->call('resetChanges')->assertSee('Khác');
    });
    expect(chromeScreenGet('header')['top_bar']['items'])->toEqual([['kind' => 'link', 'text' => 'Khác', 'url' => '/khac']]);
});

it('saves the footer while the places are changed on their own screen, and keeps those', function (): void {
    $this->freezeSecond();
    chromeScreenAwkward();
    chromeScreenOn(function (Testable $lw): void {
        $lw->set('footer.about.vi', 'Mới');
        SiteSetting::query()->where('key', 'footer')->first()->update(['value' => ['about' => 'Giới thiệu chung', 'factories' => [['title' => 'Khác']]]]);
        $lw->call('save')->assertReturned(true);
    }, $who = chromeScreenSuperAdmin());
    expect(chromeScreenGet('footer'))->toEqual(['about' => ['vi' => 'Mới'], 'factories' => [['title' => 'Khác']], ...chromeScreenMark($who)]);
});

it('leads to the screen of the places', function (): void {
    chromeScreenOn(fn (Testable $lw) => $lw->assertSeeHtml('/admin/settings/places'));
});

it('shows anyone but a super admin the card, and reads nothing', function (Closure $member): void {
    chromeScreenAwkward();
    $who = $member();
    $this->actingAs($who)->get('http://a.test/admin/settings/header-footer')->assertOk()
        ->assertSee('Màn này chưa mở cho website')->assertDontSee('Bạn chưa có quyền sửa cài đặt')
        ->assertSee('chỉ dành cho quản trị nền tảng')->assertDontSee('Tài khoản đang dùng chưa có quyền')->assertDontSee('Xuân Sơn')->assertDontSee('Hotline: 0912 000 111');
    chromeScreenOn(fn (Testable $lw) => $lw->assertSet('loaded', [])->assertSet('top', []), $who);
})->with('chrome screen outsiders');

it('refuses every action to anyone but a super admin, and writes nothing', function (Closure $member, string $action, array $with): void {
    [$header, $footer] = chromeScreenAwkward();
    chromeScreenOn(fn (Testable $lw) => $lw->call($action, ...$with)->assertForbidden(), $member());
    expect(chromeScreenGet('header'))->toEqual($header)->and(chromeScreenGet('footer'))->toEqual($footer)->and(chromeScreenAudits())->toBe(0);
})->with('chrome screen outsiders')->with([
    ['save', []], ['resetChanges', []], ['retry', []], ['setLocale', ['vi']], ['addTop', []],
    ['move', ['t0', 1]], ['remove', ['t0']], ['undoRemove', []],
    ['confirmFirst', []], ['cancelFirst', []], ['dismissToast', []],
]);

it('refuses a field sent by anyone but a super admin', function (Closure $member, string $field, mixed $value): void {
    chromeScreenOn(fn (Testable $lw) => $lw->set($field, $value)->assertForbidden(), $member());
})->with('chrome screen outsiders')->with([['header.sticky', false], ['askFirst', true]]);

it('refuses a super admin who lost the role while the page was open, whatever they may do on the website', function (): void {
    [$header, $footer] = chromeScreenAwkward();
    $who = chromeScreenSuperAdmin();
    app(Tenancy::class)->enter(1, fn () => grantRole($who, SiteOwner::ROLE, ['settings.manage']));
    chromeScreenOn(function (Testable $lw) use ($who): void {
        $lw->set('header.sticky', false)->assertOk();
        app(PlatformAccess::class)->onPlatform(fn () => $who->removeRole('super_admin'));
        app(PlatformAccess::class)->forgetMemo();   // a new request asks again
        auth()->setUser($who->fresh());
        $lw->call('save')->assertForbidden();
    }, $who->fresh());
    expect(chromeScreenGet('header'))->toEqual($header)->and(chromeScreenGet('footer'))->toEqual($footer)->and(chromeScreenAudits())->toBe(0);
});

it('reads and writes the website it is on, and no other', function (): void {
    chromeScreenAwkward();
    chromeScreenPut('footer', ['about' => 'Site hai'], 2);

    chromeScreenOn(function (Testable $lw): void {
        $lw->assertDontSee('Xuân Sơn')->assertSet('order', [])->set('footer.year', '2001')->call('save')->assertHasNoErrors();
    }, site: 2);

    expect(chromeScreenGet('footer')['copyright']['start_year'])->toBe(2019)
        ->and(chromeScreenGet('footer', 2)['about'])->toBe('Site hai')->and(chromeScreenGet('footer', 2)['copyright']['start_year'])->toBe(2001);
});

it('is in the settings menu right after the general information, for a super admin', function (): void {
    $html = (string) $this->actingAs(chromeScreenSuperAdmin())->get('http://a.test/admin/settings/general')->assertOk()->getContent();
    expect(strpos($html, '/admin/settings/header-footer'))->toBeGreaterThan(0)
        ->toBeLessThan(strrpos($html, '/admin/settings/appearance'));
});

it('is named to no member of the website, its owner included: not in the menu, not in the search', function (): void {
    chromeScreenSearchable();
    $this->actingAs(chromeScreenOwner())->get('http://a.test/admin/settings/general')->assertOk()
        ->assertSee('/admin/settings/appearance', false)->assertDontSee('/admin/settings/header-footer', false);
    // the owner's search does answer with the other settings sections of the same words
    expect(chromeScreenSearch('trang'))->toContain('/admin/settings/admin-ui')->not->toContain('/admin/settings/header-footer')
        ->and(chromeScreenSearch('chân trang'))->not->toContain('/admin/settings/header-footer');

    $this->actingAs(chromeScreenSuperAdmin());
    expect(chromeScreenSearch('trang'))->toContain('/admin/settings/admin-ui')->toContain('/admin/settings/header-footer')
        ->and(chromeScreenSearch('chân trang'))->toContain('/admin/settings/header-footer');
});

it('is seen, opened and saved by a super admin signed in for support, on record in their name', function (): void {
    chromeScreenSearchable();
    [$header] = chromeScreenAwkward();
    $staff = chromeScreenStaff('super_admin');
    $owner = chromeScreenOwner();
    chromeScreenEnter($staff, $owner);

    chromeScreenVisit('/admin/settings/general')->assertOk()->assertSee('/admin/settings/header-footer', false);
    expect(chromeScreenSearch('chân trang'))->toContain('/admin/settings/header-footer');
    $page = (string) chromeScreenVisit('/admin/settings/header-footer')->assertOk()->assertSee('Xuân Sơn')->getContent();
    $this->freezeSecond();
    chromeScreenPost($page, 'save', updates: ['header.sticky' => false])->assertOk()->assertJsonPath('components.0.effects.returns.0', true);

    $this->assertAuthenticatedAs($owner);
    expect(chromeScreenGet('header'))->toEqual([...$header, 'sticky' => false, ...chromeScreenMark($owner)]);
    [$saved, $entered] = app(Tenancy::class)->enter(1, fn (): array => [
        AuditLog::query()->where('action', 'settings.chrome.changed')->sole(), AuditLog::query()->where('action', 'support.session.entered')->sole(),
    ]);
    expect($saved->actor_id)->toBe($owner->id)->and($saved->impersonator_id)->toBe($staff->id)
        ->and($saved->impersonator_label)->toBe('Lê Hoàng Phúc')->and($saved->site_id)->toBe(1)
        ->and($saved->support_session_ulid)->not->toBeNull()->toBe($entered->support_session_ulid)
        ->and($saved->meta)->toEqual(['parts' => ['header']]);
});

it('stays closed under support to staff who are no super admin, and to a member without settings.manage', function (string $role, array $permissions, string $why): void {
    chromeScreenSearchable();
    [$header, $footer] = chromeScreenAwkward();
    $member = chromeScreenOwner($permissions);
    chromeScreenEnter(chromeScreenStaff($role), $member);

    expect(chromeScreenSearch('chân trang'))->not->toContain('/admin/settings/header-footer');
    $page = (string) chromeScreenVisit('/admin/settings/header-footer')->assertOk()->assertSee('Màn này chưa mở cho website')->assertSee($why)->assertDontSee('Xuân Sơn')->getContent();
    expect($page)->not->toContain('href="http://a.test/admin/settings/header-footer"');
    chromeScreenPost($page, 'save', updates: ['header.sticky' => false])->assertForbidden();

    $this->assertAuthenticatedAs($member);   // refused by the screen: the support session itself goes on
    expect(chromeScreenGet('header'))->toEqual($header)->and(chromeScreenGet('footer'))->toEqual($footer)->and(chromeScreenAudits())->toBe(0);
})->with([
    'support staff, as the owner' => ['support', ['settings.manage', 'media.view', 'menus.manage'], 'chỉ dành cho quản trị nền tảng'],
    'a super admin, as a member without the right' => ['super_admin', ['entries.view'], 'chưa có quyền sửa cài đặt'],
]);

it('refuses a page opened under support once the staff member is no longer a super admin', function (): void {
    [$header] = chromeScreenAwkward();
    $staff = chromeScreenStaff('super_admin', 'support');
    $owner = chromeScreenOwner();
    chromeScreenEnter($staff, $owner);
    $page = (string) chromeScreenVisit('/admin/settings/header-footer')->assertOk()->assertSee('Xuân Sơn')->getContent();

    app(PlatformAccess::class)->onPlatform(fn () => $staff->removeRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();   // a new request asks again

    chromeScreenPost($page, 'save', updates: ['header.sticky' => false])->assertForbidden();
    $this->assertAuthenticatedAs($owner);
    chromeScreenVisit('/admin/settings/header-footer')->assertOk()->assertSee('Màn này chưa mở cho website')->assertDontSee('Xuân Sơn');
    expect(chromeScreenGet('header'))->toEqual($header)->and(chromeScreenAudits())->toBe(0);
});

it('refuses a page opened under support after that session has ended, to the member signed in on their own too', function (): void {
    [$header] = chromeScreenAwkward();
    $staff = chromeScreenStaff('super_admin');
    $owner = chromeScreenOwner();
    chromeScreenEnter($staff, $owner);
    $page = (string) chromeScreenVisit('/admin/settings/header-footer')->assertOk()->assertSee('Xuân Sơn')->getContent();

    $code = app(Tenancy::class)->enter(1, fn (): string => AuditLog::query()->where('action', 'support.session.entered')->sole()->support_session_ulid);
    expect(app(SupportSignIn::class)->end($staff, $code))->toBeTrue();
    chromeScreenPost($page, 'save', updates: ['header.sticky' => false])->assertForbidden();
    $this->assertGuest();

    $this->actingAs($owner->fresh());
    chromeScreenVisit('/admin/settings/header-footer')->assertOk()->assertSee('Màn này chưa mở cho website');
    chromeScreenPost($page, 'save', updates: ['header.sticky' => false])->assertForbidden();
    $this->assertAuthenticatedAs($owner);
    expect(chromeScreenGet('header'))->toEqual($header)->and(chromeScreenAudits())->toBe(0);
});

it('asks before the first save turns a classic header or footer into the rich one', function (string $field, mixed $value, string $row): void {
    chromeScreenOn(function (Testable $lw) use ($field, $value, $row): void {
        $stored = fn (): bool => SiteSetting::query()->where('group_name', 'storefront')->where('key', $row)->exists();
        $lw->set($field, $value)->call('save')->assertReturned(false)->assertSet('askFirst', true)
            ->assertSee(__('admin.chrome.first_'.$row))->assertDontSee(__('admin.chrome.first_'.($row === 'header' ? 'footer' : 'header')));
        expect($stored())->toBeFalse();
        $lw->call('cancelFirst')->assertSet('askFirst', false)->assertSet($field, $value);
        expect($stored())->toBeFalse();
        $lw->call('save')->call('confirmFirst')->assertReturned(true)->assertSet('askFirst', false);
        expect($stored())->toBeTrue();
        // from now on the site has the rich one: no question
        $lw->set($field, is_bool($value) ? ! $value : 'Khác')->call('save')->assertReturned(true);
    });
})->with([
    'header' => ['header.text_size', true, 'header'],
    'footer' => ['footer.about.vi', 'Gia công cơ khí', 'footer'],
]);

it('asks the same of a website that has only saved its places, whose footer is still the classic one', function (): void {
    chromeScreenPut('footer', ['factories' => [['key' => 'kho', 'title' => ['vi' => 'Kho']]], StorefrontChrome::PLACES_ONLY => true]);
    chromeScreenOn(function (Testable $lw): void {
        $lw->assertSet('mainMenuLinks', true)->set('footer.about.vi', 'Gia công cơ khí')->call('save')->assertReturned(false)->assertSet('askFirst', true)
            ->assertSee(__('admin.chrome.first_footer'))->call('confirmFirst')->assertReturned(true);
    });
    expect(StorefrontChrome::hasFooter(chromeScreenGet('footer')))->toBeTrue()->and(chromeScreenGet('footer')['factories'])->toHaveCount(1);
});

it('checks the fields before it asks, and again when the answer comes', function (): void {
    chromeScreenOn(function (Testable $lw): void {
        $lw->set('footer.year', '20l9')->call('save')->assertSet('askFirst', false)->assertHasErrors('footer.year')
            ->call('confirmFirst')->assertReturned(false)->assertHasErrors('footer.year');
    });
    expect(chromeScreenGet('footer'))->toBeNull();
});

it('lets go of what was typed on an item that takes the company information', function (string $field, string $value): void {
    chromeScreenPut('header', ['top_bar' => ['items' => []]]);
    chromeScreenOn(function (Testable $lw) use ($field, $value): void {
        $lw->call('addTop');
        $id = $lw->instance()->order[0];
        $lw->set("top.{$id}.sync", '0')->set("top.{$id}.{$field}", $value)->set("top.{$id}.sync", '1')
            ->call('save')->assertHasNoErrors()->assertReturned(true);
    });
    expect(chromeScreenGet('header')['top_bar']['items'])->toEqual([['kind' => 'phone', 'sync' => true, 'from' => 'xs']]);
})->with([
    'no phone number' => ['value', 'abc'],
    'too long a text' => ['text.vi', str_repeat('a', 121)],
]);

it('says whose words an item shows while the company information has none', function (): void {
    chromeScreenPut('header', ['top_bar' => ['items' => [['kind' => 'address', 'text' => 'Xuân Sơn cũ', 'sync' => true]]]]);
    chromeScreenOn(fn (Testable $lw) => $lw->assertSee(__('admin.chrome.company_words'))->assertSee('Xuân Sơn cũ')->assertDontSee(__('admin.chrome.company_now')));
});

it('opens with the same few reads however long the top bar is', function (): void {
    $reads = function (int $items): int {
        chromeScreenPut('header', ['top_bar' => ['items' => array_fill(0, $items, ['kind' => 'address', 'text' => 'Xuân Sơn', 'sync' => false])]]);
        chromeScreenPut('footer', ['factories' => [['title' => 'Kho']]]);
        $member = chromeScreenSuperAdmin();
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        chromeScreenOn(fn (Testable $lw) => $lw->assertSet('failed', false), $member);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };
    $reads(2); // what the first page of a test run reads once
    $few = $reads(1);

    expect($reads(4))->toBe($few)->and($few)->toBeLessThanOrEqual(16);
});
