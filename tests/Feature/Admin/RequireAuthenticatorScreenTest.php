<?php

use App\Modules\Admin\Http\Middleware\RequireWebsiteAuthenticator;
use App\Modules\Admin\Livewire\AdvancedSettings;
use App\Modules\Admin\Support\MemberAuthenticatorSwitch;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SupportAccess;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The switch «Bắt buộc thành viên bật xác thực 2 lớp» on a website's «Bảo mật & Nâng cao»: the owner with
 * their own app on turns it on, after a question that says how many other members have no app; turning it
 * off asks nothing. What the saved switch does to a member: WebsiteAuthenticatorGateTest. Inside a support
 * session: SupportSignInTest.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
});

function rasMember(bool $app, string $role = 'owner', int $site = 1): User
{
    $user = blockLibraryUser($site, $role);
    $user->forceFill(['two_factor_confirmed_at' => $app ? now() : null])->save();

    return $user;
}

function rasPage(User $user, Closure $work): void
{
    app(Tenancy::class)->enter(1, fn () => $work(Livewire::actingAs($user)->test(AdvancedSettings::class)));
}

function rasOn(int $site = 1): bool
{
    return app(Tenancy::class)->enter($site, fn (): bool => MemberAuthenticatorSwitch::enabledIn(app(SettingsRepository::class)->get(MemberAuthenticatorSwitch::GROUP, MemberAuthenticatorSwitch::KEY)));
}

function rasStore(): void
{
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put(MemberAuthenticatorSwitch::GROUP, MemberAuthenticatorSwitch::KEY, ['enabled' => true]));
}

/** @return list<array{enabled: bool, was: bool}> */
function rasAudit(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'settings.require_authenticator.changed')->orderBy('id')
        ->pluck('meta')->map(fn (string $meta): array => array_intersect_key(json_decode($meta, true), ['enabled' => 1, 'was' => 1]))->all();
}

const RAS_LOCKED = '/aria-labelledby="adv-app-h" aria-describedby="adv-app-d"\s+disabled aria-disabled="true"/';

it('asks with the number of other members without the app, saves with the save bar, and never asks to turn it off', function (): void {
    $owner = rasMember(app: true);
    $twice = rasMember(app: false, role: 'admin');
    app(Tenancy::class)->enter(1, fn () => grantRole($twice, 'editor', [])); // one person, two roles
    rasMember(app: false, role: 'editor');
    rasMember(app: true, role: 'admin');
    rasMember(app: false, role: 'admin', site: 2);
    User::factory()->create(['two_factor_confirmed_at' => null]); // no role anywhere

    rasPage($owner, function (Testable $page): void {
        $page->assertSeeHtml('data-adv-app-chip="off"')
            ->assertSee('Thành viên chưa bật sẽ được hướng dẫn bật ở lần đăng nhập kế tiếp.')->assertDontSeeHtml('data-adv-app-own')
            ->call('toggleAuthenticator')->assertSet('askAuthenticator', true)->assertSet('authenticatorOn', false)
            ->assertSee('Bắt buộc thành viên bật xác thực 2 lớp?')
            ->assertSee('2 thành viên chưa có ứng dụng xác thực. Sau khi bạn Lưu, từ lần đăng nhập kế tiếp họ chỉ mở được trang Tài khoản của tôi cho tới khi bật xong (mất khoảng 2 phút). Ai đang làm việc lúc này vẫn làm tiếp tới khi đăng xuất. Tắt lại công tắc là trở về như cũ ngay.')
            ->set('askAuthenticator', false)->assertSet('authenticatorOn', false) // «Hủy»
            ->call('toggleAuthenticator')->call('requireAuthenticator')
            ->assertSet('askAuthenticator', false)->assertSet('authenticatorOn', true)->assertViewHas('changes', 1)
            ->assertSeeHtml('data-adv-app-chip="off"'); // nothing is saved yet
        expect(app(SettingsRepository::class)->get(MemberAuthenticatorSwitch::GROUP, MemberAuthenticatorSwitch::KEY))->toBeNull()->and(rasAudit())->toBe([]);

        $page->call('save')->assertReturned(true)->assertSeeHtml('data-adv-app-chip="on"')->assertViewHas('changes', 0);
    });
    expect(rasOn())->toBeTrue()->and(rasOn(2))->toBeFalse();

    rasPage($owner, fn (Testable $page) => $page->call('toggleAuthenticator')
        ->assertSet('askAuthenticator', false)->assertSet('authenticatorOn', false)
        ->call('save')->assertReturned(true)->assertSeeHtml('data-adv-app-chip="off"'));
    expect(rasOn())->toBeFalse()->and(rasAudit())->toEqual([['enabled' => true, 'was' => false], ['enabled' => false, 'was' => true]]);
});

it('holds a member without the app at the next page once it is saved', function (): void {
    $member = rasMember(app: false, role: 'admin');
    $this->actingAs($member)->get('http://a.test/admin')->assertOk();
    $this->flushSession();

    rasPage(rasMember(app: true), fn (Testable $page) => $page->call('toggleAuthenticator')->call('requireAuthenticator')->call('save')->assertReturned(true));
    $this->actingAs($member)->get('http://a.test/admin')->assertRedirect('http://a.test/admin/account?tab=security#ac-h-tfa');
});

it('asks nothing when every other member has the app', function (): void {
    $owner = rasMember(app: true);
    rasMember(app: true, role: 'editor');
    rasMember(app: false, role: 'editor', site: 2);

    rasPage($owner, fn (Testable $page) => $page->call('toggleAuthenticator')->assertSet('askAuthenticator', false)->assertSet('authenticatorOn', true));
});

it('counts once, when the switch is pressed, and opens the page without a read of its own', function (): void {
    $owner = rasMember(app: true);
    rasMember(app: false, role: 'editor');
    $seen = [];
    DB::listen(function (QueryExecuted $query) use (&$seen): void {
        $seen[] = $query;
    });
    $counts = function () use (&$seen): int {
        return count(array_filter($seen, fn (QueryExecuted $q): bool => str_starts_with($q->sql, 'select count(*)') && str_contains($q->sql, '"two_factor_confirmed_at" is null')));
    };

    rasPage($owner, function (Testable $page) use (&$seen, $counts): void {
        $reads = array_filter($seen, fn (QueryExecuted $q): bool => str_contains($q->sql, '"site_settings"') && in_array(MemberAuthenticatorSwitch::KEY, $q->bindings, true));
        expect($counts())->toBe(0)->and($reads)->toHaveCount(1);
        $page->call('toggleAuthenticator');
        expect($counts())->toBe(1);
        $page->call('requireAuthenticator')->call('toggleAuthenticator');
        expect($counts())->toBe(1);
    });
});

it('does not turn on for an owner without the app, who reads why and where to turn it on', function (): void {
    $owner = rasMember(app: false);

    rasPage($owner, function (Testable $page): void {
        expect($page->html())->toMatch(RAS_LOCKED)->not->toContain('wire:click="toggleAuthenticator"');
        $page->assertSee('Bạn chưa bật ứng dụng xác thực cho tài khoản của mình. Bật nó trước rồi mới bật được công tắc này, để bạn không tự khóa mình.')
            ->assertDontSee(__('admin.adv.app.hint'))->assertSee('Bật ứng dụng xác thực cho tài khoản của bạn')
            ->assertSeeHtml('href="'.e(RequireWebsiteAuthenticator::accountUrl()).'"')->assertSee('Mở Tài khoản của tôi › Bảo mật');
        foreach (['toggleAuthenticator', 'requireAuthenticator'] as $method) {
            $page->call($method)->assertSet('authenticatorOn', false)->assertSet('askAuthenticator', false)->assertSet('toast', __('admin.adv.app.lock'));
        }
    });
    expect(rasOn())->toBeFalse();
});

it('is turned off by an owner without the app', function (): void {
    rasStore();
    rasPage(rasMember(app: false), function (Testable $page): void {
        expect($page->html())->not->toMatch(RAS_LOCKED);
        $page->assertDontSeeHtml('data-adv-app-locked')->call('toggleAuthenticator')->assertSet('authenticatorOn', false)
            ->call('save')->assertReturned(true)->assertSeeHtml('data-adv-app-chip="off"');
    });
    expect(rasOn())->toBeFalse();
});

it('counts the other members only, not the owner, when an owner without the app moves the saved switch off and on again', function (): void {
    rasStore();
    $owner = rasMember(app: false);
    rasPage($owner, fn (Testable $page) => $page->call('toggleAuthenticator')->call('toggleAuthenticator')
        ->assertSet('askAuthenticator', false)->assertSet('authenticatorOn', true)->assertViewHas('changes', 0));

    rasMember(app: false, role: 'editor');
    rasPage($owner, fn (Testable $page) => $page->call('toggleAuthenticator')->call('toggleAuthenticator')
        ->assertSet('askAuthenticator', true)->assertSet('authenticatorMissing', 1)
        ->assertSeeHtml('aria-describedby="adv-app-ask-d"')->assertSeeHtml('id="adv-app-ask-d"')
        ->call('requireAuthenticator')->assertSet('authenticatorOn', true)->assertViewHas('changes', 0));
    expect(rasOn())->toBeTrue()->and(rasAudit())->toBe([]);
});

it('saves nothing and says why when the owner’s app was turned off after the switch was moved', function (): void {
    $owner = rasMember(app: true);

    rasPage($owner, function (Testable $page) use ($owner): void {
        $page->call('toggleAuthenticator')->assertSet('authenticatorOn', true)->call('toggleSupport');
        $owner->forceFill(['two_factor_confirmed_at' => null])->save();
        $page->call('save')->assertReturned(false)->assertSet('toast', __('admin.adv.app.lock'))->assertSet('toastTone', 'error')
            ->assertSeeHtml('data-adv-app-locked')->assertSeeHtml('data-adv-app-chip="off"');
        // the drafted switch can still go back
        $page->call('toggleAuthenticator')->assertSet('authenticatorOn', false);
        expect(SupportAccess::enabledIn(app(SettingsRepository::class)->get(SupportAccess::GROUP, SupportAccess::KEY)))->toBeTrue();
    });
    expect(rasOn())->toBeFalse()->and(rasAudit())->toBe([]);
});

it('leaves the switch as another tab saved it when only another part is saved', function (): void {
    rasPage(rasMember(app: true), function (Testable $page): void {
        app(SettingsRepository::class)->put(MemberAuthenticatorSwitch::GROUP, MemberAuthenticatorSwitch::KEY, ['enabled' => true]);
        $page->call('toggleSupport')->call('save')->assertReturned(true)->assertSeeHtml('data-adv-app-chip="on"');
    });
    expect(rasOn())->toBeTrue()->and(rasAudit())->toBe([]);
});

it('is locked for whoever is not the owner, and refuses the browser that says otherwise', function (): void {
    $admin = rasMember(app: true, role: 'admin');

    rasPage($admin, function (Testable $page): void {
        expect($page->html())->toMatch(RAS_LOCKED)->not->toContain('wire:click="toggleAuthenticator"');
        $page->assertSee(__('admin.adv.app.hint'));
    });
    foreach (['toggleAuthenticator', 'requireAuthenticator', 'save'] as $method) {
        rasPage($admin, fn (Testable $page) => $page->call($method)->assertForbidden());
    }
    rasPage($admin, fn (Testable $page) => $page->set('askAuthenticator', true)->assertForbidden());
    foreach (['authenticatorOn' => true, 'authenticatorSavedOn' => true, 'authenticatorMissing' => 0] as $property => $value) {
        rasPage(rasMember(app: false), fn (Testable $page) => expect(fn () => $page->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class));
    }
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs(rasMember(app: true, role: 'editor'))->test(AdvancedSettings::class)->assertForbidden());
    expect(rasOn())->toBeFalse()->and(rasAudit())->toBe([]);
});

it('has its words in the four languages, one member and several', function (): void {
    $seen = [];
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        foreach (['title', 'hint', 'lock', 'own_title', 'own_hint', 'open', 'ask_title', 'ask_ok'] as $key) {
            $seen[] = __('admin.adv.app.'.$key, [], $locale);
        }
        foreach ([1, 3] as $n) {
            expect(trans_choice('admin.adv.app.ask_text', $n, ['count' => $n], $locale))->toStartWith((string) $n)->not->toContain('|', ':count');
        }
    }
    expect(array_unique($seen))->toHaveCount(32)
        ->and(trans_choice('admin.adv.app.ask_text', 1, ['count' => 1], 'en'))->toStartWith('1 member has')
        ->and(trans_choice('admin.adv.app.ask_text', 3, ['count' => 3], 'en'))->toStartWith('3 members have');
});
