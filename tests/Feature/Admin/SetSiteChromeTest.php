<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Settings\SetSiteChrome;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    config(['cms.map_hosts' => ['maps.app.goo.gl']]);
});

function chromeMember(array $permissions = ['settings.manage']): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'site-admin', $permissions));

    return $user->fresh();
}

function chromeRow(string $key, int $site = 1): ?array
{
    return app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->where('group_name', 'storefront')->where('key', $key)->first()?->value);
}

function chromePut(string $key, array $value, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => $key], ['value' => $value]));
}

/** One save by a member of site 1, with the lists as they are stored now unless $seen says otherwise. */
function chromeSave(User $user, array $header = [], array $footer = [], ?array $topBar = null, ?array $factories = null, array $seen = []): void
{
    $seen += [
        'top_bar' => SetSiteChrome::fingerprint(chromeRow('header')['top_bar']['items'] ?? null),
        'factories' => SetSiteChrome::fingerprint(chromeRow('footer')['factories'] ?? null),
    ];
    test()->actingAs($user);
    app(Tenancy::class)->enter(1, fn () => app(SetSiteChrome::class)->handle($header, $footer, $topBar, $factories, $seen));
}

it('writes only what changed and keeps the keys the screen does not show, on this site only', function (): void {
    chromePut('header', ['sticky' => true, 'search' => false, 'drawer_tone' => 'dark', 'top_bar' => ['x' => 1, 'items' => []]]);
    chromePut('footer', ['columns_menu_region' => 'footer', 'legal' => ['license_issuer' => 'Sở', 'other' => 1], 'about' => ['vi' => 'Cũ', 'ja' => '古い']]);
    chromePut('header', ['sticky' => true], 2);

    chromeSave(chromeMember(), ['sticky' => false], ['legal.license_issuer' => null, 'copyright.start_year' => 2019],
        [['kind' => 'phone', 'sync' => true]], [['title' => 'Nhà máy 1', 'key' => 'nha-may-1', 'phone' => '0243 000 000', 'lat' => 21.5, 'lng' => 105.4]]);

    $header = chromeRow('header');
    expect($header['sticky'])->toBeFalse()->and($header['search'])->toBeFalse()->and($header['drawer_tone'])->toBe('dark')
        ->and($header['top_bar']['x'])->toBe(1)->and($header['top_bar']['items'])->toHaveCount(1);
    $footer = chromeRow('footer');
    expect($footer['columns_menu_region'])->toBe('footer')->and($footer['legal'])->toBe(['other' => 1])
        ->and($footer['copyright'])->toBe(['start_year' => 2019])->and($footer['about'])->toEqual(['vi' => 'Cũ', 'ja' => '古い'])
        ->and($footer['factories'][0]['phone'])->toBe('0243 000 000')
        ->and(chromeRow('header', 2))->toBe(['sticky' => true]);
});

it('creates no setting when nothing changed', function (): void {
    chromeSave(chromeMember());

    expect(chromeRow('header'))->toBeNull()->and(chromeRow('footer'))->toBeNull();
});

it('refuses a member without the settings permission', function (): void {
    chromeSave(chromeMember(['menus.manage']), ['sticky' => false]);
})->throws(AuthorizationException::class);

it('puts each language’s words into the text as it is now, whoever saved the others meanwhile', function (): void {
    chromePut('footer', ['about' => 'Cũ']);
    $member = chromeMember();
    chromeSave($member, [], ['about' => ['en' => 'New'], 'credit.label' => ['vi' => 'Bảo Sơn']]);
    chromeSave($member, [], ['about' => ['vi' => 'Mới']]);
    expect(chromeRow('footer'))->toEqual(['about' => ['vi' => 'Mới', 'en' => 'New'], 'credit' => ['label' => ['vi' => 'Bảo Sơn']]]);

    chromeSave($member, [], ['about' => ['vi' => ''], 'credit.label' => ['vi' => '']]);
    expect(chromeRow('footer'))->toEqual(['about' => ['en' => 'New']]);
});

it('takes the year as it is where the website is', function (): void {
    $this->travelTo('2026-12-31 18:00:00 UTC'); // 01:00 on 1 January in Vietnam
    chromeSave(chromeMember(), [], ['copyright.start_year' => 2027]);
    expect(chromeRow('footer')['copyright']['start_year'])->toBe(2027);
});

it('refuses a list another save changed meanwhile, and writes nothing', function (string $list): void {
    chromePut('header', ['top_bar' => ['items' => []]]);
    chromePut('footer', ['factories' => []]);

    expect(fn () => chromeSave(chromeMember(), ['sticky' => false], [], $list === 'top_bar' ? [] : null, $list === 'factories' ? [] : null, [$list => 'stale']))
        ->toThrow(fn (SettingsChangeRejected $e) => expect([$e->reason, $e->field])->toBe(['conflict', $list]));
    expect(chromeRow('header'))->not->toHaveKey('sticky');
})->with(['top_bar', 'factories']);

it('names the reason of each refusal and writes nothing', function (string $reason, array $header, array $footer, ?array $topBar, ?array $factories): void {
    $member = chromeMember();

    expect(fn () => chromeSave($member, $header, $footer, $topBar, $factories))
        ->toThrow(fn (SettingsChangeRejected $e) => expect($e->reason)->toBe($reason));
    expect(chromeRow('header'))->toBeNull()->and(chromeRow('footer'))->toBeNull();
})->with([
    'item without the main language' => ['default_required', [], [], [['kind' => 'address', 'text' => ['en' => 'Hanoi']]], null],
    'branch without the main language' => ['default_required', [], [], null, [['title' => ['en' => 'Factory 1']]]],
    'corner' => ['choice_invalid', ['mobile_corner' => 'x'], [], null, null],
    'unknown header key' => ['choice_invalid', ['search' => true], [], null, null],
    'long about' => ['text_invalid', [], ['about' => str_repeat('a', 301)], null, null],
    'old year' => ['year_invalid', [], ['copyright.start_year' => 1890], null, null],
    'future year' => ['year_invalid', [], ['copyright.start_year' => 2999], null, null],
    'script link' => ['url_invalid', [], ['credit.url' => 'javascript:alert(1)'], null, null],
    'unknown footer path' => ['field_invalid', [], ['columns_menu_region' => 'x'], null, null],
    'five items' => ['items_too_many', [], [], array_fill(0, 5, ['kind' => 'address', 'text' => 'a']), null],
    'no words' => ['text_required', [], [], [['kind' => 'address', 'text' => ['vi' => ' ']]], null],
    'long words' => ['text_invalid', [], [], [['kind' => 'address', 'text' => str_repeat('a', 121)]], null],
    'bad phone' => ['phone_invalid', [], [], [['kind' => 'phone', 'text' => 'a', 'value' => 'abc123']], null],
    'bad email' => ['email_invalid', [], [], [['kind' => 'email', 'text' => 'a', 'value' => 'a@']], null],
    'other website' => ['link_invalid', [], [], [['kind' => 'link', 'text' => 'a', 'url' => 'https://elsewhere.test/a']], null],
    'no title' => ['title_required', [], [], null, [['title' => '']]],
    'bad branch phone' => ['phone_invalid', [], [], null, [['title' => 'a', 'phone' => 'gọi']]],
    'other map host' => ['map_url_invalid', [], [], null, [['title' => 'a', 'map_url' => 'https://example.com/m']]],
    'half a point' => ['coordinates_invalid', [], [], null, [['title' => 'a', 'lat' => 21.0]]],
]);

it('marks a footer it creates to fall back to the main menu, keeps the mark, and leaves an older footer unmarked', function (): void {
    $member = chromeMember();
    chromeSave($member, [], ['about' => ['vi' => 'Mới']]);
    chromeSave($member, [], ['about' => ['vi' => 'Sửa']]);
    expect(chromeRow('footer'))->toEqual(['about' => ['vi' => 'Sửa'], 'columns_fallback' => 'primary']);

    chromePut('footer', ['about' => 'Cũ']);
    chromeSave($member, [], ['about' => ['vi' => 'Khác']]);
    expect(chromeRow('footer'))->not->toHaveKey('columns_fallback');
});
