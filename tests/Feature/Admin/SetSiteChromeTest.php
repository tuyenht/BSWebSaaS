<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Settings\SetSiteChrome;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\StorefrontChrome;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

function chromeMember(array $permissions = ['settings.manage']): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'site-admin', $permissions));

    return $user->fresh();
}

/** A platform staff member with $role: a super admin is who may write. */
function chromeOperator(string $role = 'super_admin'): User
{
    $user = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));

    return $user->fresh();
}

/** The request goes on as $member of website 1, signed in by $staff in a support session of website $site. */
function chromeUnderSupport(User $staff, User $member, int $site = 1, int $minutes = 30): void
{
    request()->setLaravelSession(app('session')->driver());
    test()->actingAs($member);
    app(SupportSession::class)->start($staff, $member, $site, 'Kiểm tra', now()->addMinutes($minutes));
}

function chromeRow(string $key, int $site = 1): ?array
{
    return app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->where('group_name', 'storefront')->where('key', $key)->first()?->value);
}

function chromePut(string $key, array $value, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => $key], ['value' => $value]));
}

/** The mark a save by $user leaves now, its keys as jsonb orders them. */
function chromeMark(User $user): array
{
    return ['at' => now()->toIso8601String(), 'by' => $user->id, 'platform' => true];
}

/** One save by $user on site 1, over the top bar as it is stored now unless $seen says otherwise. */
function chromeSave(User $user, array $header = [], array $footer = [], ?array $topBar = null, ?string $seen = null): void
{
    $seen ??= SetSiteChrome::fingerprint(chromeRow('header')['top_bar']['items'] ?? null);
    test()->actingAs($user);
    app(Tenancy::class)->enter(1, fn () => app(SetSiteChrome::class)->handle($header, $footer, $topBar, $seen));
}

it('writes only what changed and keeps the keys the screen does not show, on this site only', function (): void {
    chromePut('header', ['sticky' => true, 'search' => false, 'drawer_tone' => 'dark', 'top_bar' => ['x' => 1, 'items' => []]]);
    chromePut('footer', ['columns_menu_region' => 'footer', 'legal' => ['license_issuer' => 'Sở', 'other' => 1], 'about' => ['vi' => 'Cũ', 'ja' => '古い'], 'factories' => [['key' => 'kho', 'title' => 'Kho']]]);
    chromePut('header', ['sticky' => true], 2);

    chromeSave(chromeOperator(), ['sticky' => false], ['legal.license_issuer' => null, 'copyright.start_year' => 2019],
        [['kind' => 'phone', 'sync' => true]]);

    $header = chromeRow('header');
    expect($header['sticky'])->toBeFalse()->and($header['search'])->toBeFalse()->and($header['drawer_tone'])->toBe('dark')
        ->and($header['top_bar']['x'])->toBe(1)->and($header['top_bar']['items'])->toHaveCount(1);
    $footer = chromeRow('footer');
    expect($footer['columns_menu_region'])->toBe('footer')->and($footer['legal'])->toBe(['other' => 1])
        ->and($footer['copyright'])->toBe(['start_year' => 2019])->and($footer['about'])->toEqual(['vi' => 'Cũ', 'ja' => '古い'])
        ->and($footer['factories'])->toBe([['key' => 'kho', 'title' => 'Kho']])
        ->and(chromeRow('header', 2))->toBe(['sticky' => true]);
});

it('creates no setting when nothing changed', function (): void {
    chromeSave(chromeOperator());

    expect(chromeRow('header'))->toBeNull()->and(chromeRow('footer'))->toBeNull();
});

it('refuses a member without the settings permission', function (): void {
    chromeSave(chromeMember(['menus.manage']), ['sticky' => false]);
})->throws(AuthorizationException::class);

it('refuses a website account, its settings permission notwithstanding, and writes nothing', function (): void {
    expect(fn () => chromeSave(chromeMember(), ['sticky' => false]))->toThrow(AuthorizationException::class)
        ->and(fn () => chromeSave(chromeMember()))->toThrow(AuthorizationException::class)
        ->and(chromeRow('header'))->toBeNull();
});

it('writes for a member under support only while a super admin’s session of this website is running', function (string $role, int $site, int $minutes, bool $writes): void {
    $this->freezeSecond();
    $member = chromeMember();
    chromeUnderSupport(chromeOperator($role), $member, $site, $minutes);
    $save = fn () => chromeSave($member, ['sticky' => false]);

    $writes ? $save() : expect($save)->toThrow(AuthorizationException::class);
    expect(chromeRow('header'))->toBe($writes ? ['sticky' => false, 'saved_as' => chromeMark($member)] : null);
})->with([
    'a super admin' => ['super_admin', 1, 30, true],
    'support staff' => ['support', 1, 30, false],
    'a session of another website' => ['super_admin', 2, 30, false],
    'a session whose time is up' => ['super_admin', 1, -1, false],
]);

it('writes nothing for a member under support whose staff account is gone', function (): void {
    $staff = chromeOperator();
    $member = chromeMember();
    chromeUnderSupport($staff, $member);
    $staff->delete();

    expect(fn () => chromeSave($member, ['sticky' => false]))->toThrow(AuthorizationException::class)
        ->and(chromeRow('header'))->toBeNull();
});

it('puts each language’s words into the text as it is now, whoever saved the others meanwhile', function (): void {
    $this->freezeSecond();
    chromePut('footer', ['about' => 'Cũ']);
    $member = chromeOperator();
    chromeSave($member, [], ['about' => ['en' => 'New'], 'credit.label' => ['vi' => 'Bảo Sơn']]);
    chromeSave($member, [], ['about' => ['vi' => 'Mới']]);
    expect(chromeRow('footer'))->toEqual(['about' => ['vi' => 'Mới', 'en' => 'New'], 'credit' => ['label' => ['vi' => 'Bảo Sơn']], 'saved_as' => chromeMark($member)]);

    chromeSave($member, [], ['about' => ['vi' => ''], 'credit.label' => ['vi' => '']]);
    expect(chromeRow('footer'))->toEqual(['about' => ['en' => 'New'], 'saved_as' => chromeMark($member)]);
});

it('takes the year as it is where the website is', function (): void {
    $this->travelTo('2026-12-31 18:00:00 UTC'); // 01:00 on 1 January in Vietnam
    chromeSave(chromeOperator(), [], ['copyright.start_year' => 2027]);
    expect(chromeRow('footer')['copyright']['start_year'])->toBe(2027);
});

it('refuses a top bar another save changed meanwhile, and writes nothing', function (): void {
    chromePut('header', ['top_bar' => ['items' => []]]);

    expect(fn () => chromeSave(chromeOperator(), ['sticky' => false], [], [], 'stale'))
        ->toThrow(fn (SettingsChangeRejected $e) => expect([$e->reason, $e->field])->toBe(['conflict', 'top_bar']));
    expect(chromeRow('header'))->not->toHaveKey('sticky');
});

it('names the reason of each refusal and writes nothing', function (string $reason, array $header, array $footer, ?array $topBar): void {
    $member = chromeOperator();

    expect(fn () => chromeSave($member, $header, $footer, $topBar))
        ->toThrow(fn (SettingsChangeRejected $e) => expect($e->reason)->toBe($reason));
    expect(chromeRow('header'))->toBeNull()->and(chromeRow('footer'))->toBeNull();
})->with([
    'item without the main language' => ['default_required', [], [], [['kind' => 'address', 'text' => ['en' => 'Hanoi']]]],
    'corner' => ['choice_invalid', ['mobile_corner' => 'x'], [], null],
    'unknown header key' => ['choice_invalid', ['search' => true], [], null],
    'long about' => ['text_invalid', [], ['about' => str_repeat('a', 301)], null],
    'old year' => ['year_invalid', [], ['copyright.start_year' => 1890], null],
    'future year' => ['year_invalid', [], ['copyright.start_year' => 2999], null],
    'script link' => ['url_invalid', [], ['credit.url' => 'javascript:alert(1)'], null],
    'unknown footer path' => ['field_invalid', [], ['columns_menu_region' => 'x'], null],
    'five items' => ['items_too_many', [], [], array_fill(0, 5, ['kind' => 'address', 'text' => 'a'])],
    'no words' => ['text_required', [], [], [['kind' => 'address', 'text' => ['vi' => ' ']]]],
    'long words' => ['text_invalid', [], [], [['kind' => 'address', 'text' => str_repeat('a', 121)]]],
    'bad phone' => ['phone_invalid', [], [], [['kind' => 'phone', 'text' => 'a', 'value' => 'abc123']]],
    'bad email' => ['email_invalid', [], [], [['kind' => 'email', 'text' => 'a', 'value' => 'a@']]],
    'other website' => ['link_invalid', [], [], [['kind' => 'link', 'text' => 'a', 'url' => 'https://elsewhere.test/a']]],
]);

it('marks a footer it creates to fall back to the main menu, keeps the mark, and leaves an older footer unmarked', function (): void {
    $this->freezeSecond();
    $member = chromeOperator();
    chromeSave($member, [], ['about' => ['vi' => 'Mới']]);
    chromeSave($member, [], ['about' => ['vi' => 'Sửa']]);
    expect(chromeRow('footer'))->toEqual(['about' => ['vi' => 'Sửa'], 'columns_fallback' => 'primary', 'saved_as' => chromeMark($member)]);

    chromePut('footer', ['about' => 'Cũ']);
    chromeSave($member, [], ['about' => ['vi' => 'Khác']]);
    expect(chromeRow('footer'))->not->toHaveKey('columns_fallback');
});

it('takes a website out of the classic footer with the first save of the footer itself, not of its places', function (): void {
    $this->freezeSecond();
    chromePut('footer', ['factories' => [['key' => 'kho', 'title' => 'Kho']], StorefrontChrome::PLACES_ONLY => true]);
    $member = chromeOperator();
    chromeSave($member, ['sticky' => false]);
    expect(StorefrontChrome::hasFooter(chromeRow('footer')))->toBeFalse();

    chromeSave($member, [], ['about' => ['vi' => 'Mới']]);
    expect(chromeRow('footer'))->toEqual(['factories' => [['key' => 'kho', 'title' => 'Kho']], 'about' => ['vi' => 'Mới'], 'columns_fallback' => 'primary', 'saved_as' => chromeMark($member)])
        ->and(StorefrontChrome::hasFooter(chromeRow('footer')))->toBeTrue();
});

it('leaves the mark of who saved as it is when nothing differs', function (): void {
    chromeSave(chromeOperator(), ['sticky' => false]);
    $before = chromeRow('header');
    $this->travel(5)->minutes();
    chromeSave(chromeOperator(), ['sticky' => false]);

    expect(chromeRow('header'))->toBe($before);
});
