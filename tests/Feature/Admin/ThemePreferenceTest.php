<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Theme\AdminChromeResolver;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\Support\UserPreferences;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\HTMLDocument;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Per-user Customizer persistence (fetch/JSON endpoints behind the floating launcher).
 * Writes merge per field into users.preferences.theme through the allow-list — the model
 * guards `preferences` against mass assignment, so this controller is the only write path.
 * The route is mirrored on both planes (different hosts, same-origin fetch).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();

    // These cover the endpoints' auth / allow-list / merge logic, not CSRF — the routes keep
    // CSRF in prod and the launcher sends X-CSRF-TOKEN from the <meta> tag. (This stack does
    // not auto-skip CSRF for test POSTs, so disable that middleware here.)
    $this->withoutMiddleware(PreventRequestForgery::class);
});

function prefMember(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    return $user->fresh();
}

it('pins a submitted axis and echoes the resolved attributes', function (): void {
    $user = prefMember();

    $this->actingAs($user)
        ->postJson('http://a.test/admin/theme-preference', ['scheme' => 'dark'])
        ->assertOk()
        ->assertJsonPath('attributes.data-bs-theme', 'dark');

    expect($user->fresh()->preferences['theme'])->toBe(['scheme' => 'dark']);
});

it('saves a posted contrast as the member\'s own, and a reset gives it back to the device', function (): void {
    $user = prefMember();

    $this->actingAs($user)
        ->postJson('http://a.test/admin/theme-preference', ['contrast' => 'high'])
        ->assertOk()
        ->assertJsonPath('attributes.data-contrast', 'high')
        ->assertJsonMissingPath('attributes.data-contrast-auto');
    expect($user->fresh()->preferences['theme'])->toBe(['contrast' => 'high']);

    $this->actingAs($user->fresh())
        ->postJson('http://a.test/admin/theme-preference', ['contrast' => 'max'])
        ->assertStatus(422);

    $this->actingAs($user->fresh())
        ->deleteJson('http://a.test/admin/theme-preference')
        ->assertOk()
        ->assertJsonPath('attributes.data-contrast', 'normal')
        ->assertJsonPath('attributes.data-contrast-auto', 'true');
});

it('merges per field instead of replacing the whole override', function (): void {
    $user = prefMember();
    $user->preferences = ['theme' => ['sidebar' => 'light']];
    $user->save();

    $this->actingAs($user->fresh())
        ->postJson('http://a.test/admin/theme-preference', ['topbar' => 'dark'])
        ->assertOk();

    // jsonb normalizes key order, so compare contents, not order.
    expect($user->fresh()->preferences['theme'])
        ->toEqualCanonicalizing(['sidebar' => 'light', 'topbar' => 'dark']);
});

it('rejects values outside the allow-list with a JSON 422 and writes nothing', function (): void {
    $user = prefMember();

    $this->actingAs($user)
        ->postJson('http://a.test/admin/theme-preference', ['scheme' => 'hotdog', 'position' => 'floaty', 'sidebar_image' => 'nope'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['scheme', 'position', 'sidebar_image']);

    expect($user->fresh()->preferences)->toBe([]);
});

it('turns a guest away to the admin login', function (): void {
    // Exceptions render as web outside api/* (bootstrap shouldRenderJsonWhen), so an
    // unauthenticated POST redirects rather than 401s — nothing is ever written.
    $this->postJson('http://a.test/admin/theme-preference', ['scheme' => 'dark'])
        ->assertRedirect(route('admin.login'));
});

it('drops the whole override on reset so the site default shows through', function (): void {
    $user = prefMember();
    $user->preferences = ['theme' => ['scheme' => 'dark'], 'other' => 'kept'];
    $user->save();

    $this->actingAs($user->fresh())
        ->deleteJson('http://a.test/admin/theme-preference')
        ->assertOk()
        ->assertJsonPath('attributes.data-bs-theme', 'light');

    $preferences = $user->fresh()->preferences;
    expect($preferences)->not->toHaveKey('theme')
        ->and($preferences['other'])->toBe('kept'); // reset touches only the theme namespace
});

it('resets the scheme and the text size on the platform console, keeping tenant-plane pins', function (): void {
    $host = (string) config('tenancy.platform_host');
    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    $operator = $operator->fresh();
    $operator->preferences = ['theme' => ['scheme' => 'dark', 'text_size' => 'xl', 'sidebar' => 'light', 'sidebar_size' => 'sm']];
    $operator->save();

    $this->actingAs($operator->fresh())
        ->deleteJson("http://{$host}/theme-preference")
        ->assertOk()
        ->assertJsonPath('attributes.data-bs-theme', 'light')
        ->assertJsonPath('attributes.data-sidebar-size', 'sm');

    // The console launcher shows the scheme and the text size — its reset must not silently drop the
    // operator's sidebar pins for tenant admins, nor the shared sidebar size.
    expect($operator->fresh()->preferences['theme'])->toBe(['sidebar' => 'light', 'sidebar_size' => 'sm']);
});

it('saves the sidebar size from the platform console and renders the console collapsed', function (): void {
    $host = (string) config('tenancy.platform_host');
    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    $this->actingAs($operator->fresh())
        ->postJson("http://{$host}/theme-preference", ['sidebar_size' => 'sm'])
        ->assertOk()
        ->assertJsonPath('attributes.data-sidebar-size', 'sm')
        ->assertJsonMissingPath('attributes.data-sidebar');

    // One per-user preference: the console and the tenant admin read the same pin.
    expect($operator->fresh()->preferences['theme'])->toBe(['sidebar_size' => 'sm']);

    $this->actingAs($operator->fresh())->get("http://{$host}/tenants")
        ->assertOk()
        ->assertSee('data-sidebar-size="sm"', false);
});

it('persists on the platform plane through the mirrored route', function (): void {
    $host = (string) config('tenancy.platform_host');
    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    $this->actingAs($operator->fresh())
        ->postJson("http://{$host}/theme-preference", ['scheme' => 'dark'])
        ->assertOk()
        ->assertJsonPath('attributes.data-bs-theme', 'dark');

    expect($operator->fresh()->preferences['theme'])->toBe(['scheme' => 'dark']);
});

it('pins new visual axes and echoes their attributes', function (): void {
    $user = prefMember();

    $this->actingAs($user)
        ->postJson('http://a.test/admin/theme-preference', ['sidebar' => 'gradient-3', 'sidebar_size' => 'sm'])
        ->assertOk()
        ->assertJsonPath('attributes.data-sidebar', 'gradient-3')
        ->assertJsonPath('attributes.data-sidebar-size', 'sm');

    expect($user->fresh()->preferences['theme'])
        ->toEqualCanonicalizing(['sidebar' => 'gradient-3', 'sidebar_size' => 'sm']);
});

it('keeps the member\'s list choices when the theme is saved or reset', function (): void {
    $user = prefMember();
    $lists = ['platform.customers' => ['per' => 50, 'cols' => ['plan']]];
    $user->forceFill(['preferences' => ['theme' => ['sidebar' => 'light'], 'lists' => $lists]])->save();

    $this->actingAs($user->fresh())->postJson('http://a.test/admin/theme-preference', ['scheme' => 'dark'])->assertOk();
    expect($user->fresh()->preferences['lists'])->toBe($lists)
        ->and($user->fresh()->preferences['theme'])->toEqualCanonicalizing(['sidebar' => 'light', 'scheme' => 'dark']);

    $this->actingAs($user->fresh())->deleteJson('http://a.test/admin/theme-preference')->assertOk();
    expect($user->fresh()->preferences)->toBe(['lists' => $lists]);
});

it('keeps a theme saved meanwhile when a list choice is written, and the other way round', function (): void {
    $user = prefMember();
    $stale = $user->fresh(); // a model read before the theme was saved, as a long-lived page holds it

    $this->actingAs($user)->postJson('http://a.test/admin/theme-preference', ['scheme' => 'dark'])->assertOk();
    UserPreferences::set($stale, ['lists', 'platform.customers', 'per'], 50);

    expect($user->fresh()->preferences)->toEqualCanonicalizing([
        'theme' => ['scheme' => 'dark'],
        'lists' => ['platform.customers' => ['per' => 50]],
    ]);
});

it('keeps saving choices made on purpose, and other members\' looks, in a support session', function (): void {
    $member = prefMember();
    $other = prefMember();
    request()->setLaravelSession(app('session')->driver());
    auth()->login($member);
    app(SupportSession::class)->start($member, $member, 1, 'Kiểm tra', now()->addMinutes(30));

    UserPreferences::set($member, ['lists', 'users', 'per'], 50);
    UserPreferences::set($member, ['start', 'hidden'], true);
    UserPreferences::set($other, ['theme', 'scheme'], 'dark');

    expect($member->fresh()->preferences)->toBe(['start' => ['hidden' => true]])
        ->and($other->fresh()->preferences['theme'])->toBe(['scheme' => 'dark']);
});

/** <html>'s opening tag of a page, where the look is printed. */
function lookHtmlTag(string $html): string
{
    preg_match('/<html[^>]*>/', $html, $tag);

    return $tag[0] ?? '';
}

it('saves each text size and "follow the device" from the panel, and My account reads the same choice', function (string $size): void {
    $user = prefMember();

    $this->actingAs($user)
        ->postJson('http://a.test/admin/theme-preference', ['text_size' => $size, 'scheme' => 'auto'])
        ->assertOk()
        ->assertJsonPath('attributes.data-text-size', $size)
        ->assertJsonPath('attributes.data-scheme-auto', 'true');

    expect($user->fresh()->preferences['theme'])->toEqual(['text_size' => $size, 'scheme' => 'auto']);

    app()->instance('request', Request::create('http://a.test/admin/account'));
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user->fresh())->test(Account::class, ['tab' => 'prefs'])
        ->assertViewHas('prefs', fn (array $prefs): bool => $prefs['textSize'] === $size && $prefs['ownTextSize'] && $prefs['scheme'] === 'auto')
        // and a change there tells the open panel whether the size is the member's own
        ->call('resetTextSize')
        ->assertDispatched('admin-chrome-changed', fn (string $name, array $params): bool => $params['ownTextSize'] === false));
})->with(['md', 'lg', 'xl', 'xxl']);

it('gives back the text size alone, and the website\'s size shows again', function (): void {
    $user = prefMember();
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('admin_theme', 'config', ['text_size' => 'lg']));
    $user->preferences = ['theme' => ['text_size' => 'xxl', 'scheme' => 'dark']];
    $user->save();

    $this->actingAs($user->fresh())
        ->deleteJson('http://a.test/admin/theme-preference', ['axis' => 'text_size'])
        ->assertOk()
        ->assertJsonPath('attributes.data-text-size', 'lg')
        ->assertJsonPath('attributes.data-bs-theme', 'dark');
    expect($user->fresh()->preferences['theme'])->toBe(['scheme' => 'dark']);

    $this->actingAs($user->fresh())
        ->deleteJson('http://a.test/admin/theme-preference', ['axis' => 'sidebar'])
        ->assertStatus(422);
});

it('draws the four text sizes and the looks as cards in the panel, telling it the website\'s size', function (): void {
    $user = prefMember();
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('admin_theme', 'config', ['text_size' => 'lg']));

    $html = (string) $this->actingAs($user)->get('http://a.test/admin')->assertOk()->getContent();

    expect(lookHtmlTag($html))->toContain('data-text-size="lg"')
        ->and($html)->toContain('role="radiogroup" aria-labelledby="ct-fs-h"', ':data-size="opt[0]"', (string) Js::from([
            ['md', __('admin.account.fs_md')], ['lg', __('admin.account.fs_lg')],
            ['xl', __('admin.account.fs_xl')], ['xxl', __('admin.account.fs_xxl')],
        ]))
        ->toContain('name="ct-scheme"', (string) Js::from([
            ['light', __('admin.theme_light')], ['dark', __('admin.theme_dark')], ['auto', __('admin.account.scheme_auto')],
        ]))
        ->toContain('name="ct-layout_width"', 'name="ct-position"', 'name="ct-sidebar_size"', 'name="ct-sidebar"', 'name="ct-sidebar_image"', 'name="ct-topbar"')
        ->toContain(e(__('admin.look_sub')), e(__('admin.look_done')), 'ownTextSize: false', "siteTextSize: 'lg'", 'data-look-meta')
        // only the size in use differing from the website's shows the button, not merely having one's own
        ->toContain('x-show="$store.adminTheme.textSizeDiffers"', '<meta name="bs-text-size" data-site="lg" data-own="0">')
        // two buttons read «Về mặc định»: the one under the size is described by its heading, the footer's says more
        ->toContain('aria-describedby="ct-fs-h"', 'aria-label="'.e(__('admin.look_reset_all')).'"')
        // a reset the server did not take says so in the panel, in a region that is read out
        ->toMatch('/role="alert"[^>]*>\s*<template x-if="\$store\.adminTheme\.resetFailed">/')
        // closing the panel takes it away; opening does not, so a reset that failed after the panel was closed is still told
        ->toContain(e(__('admin.look_reset_failed')), '(open) => { if (! open) $store.adminTheme.resetFailed = false }')
        // the account menu names a size other than the usual one, never whose choice it is
        ->and(Str::betweenFirst($html, 'data-look-meta', '</span>'))->toContain('state.text_size')->not->toContain('ownTextSize');

    // a size of their own does not move the website's
    $user->preferences = ['theme' => ['text_size' => 'xl']];
    $user->save();

    expect((string) $this->actingAs($user->fresh())->get('http://a.test/admin')->getContent())->toContain('ownTextSize: true', "siteTextSize: 'lg'", '<meta name="bs-text-size" data-site="lg" data-own="1">');
});

it('puts the colours in one tab of the panel and the layout with the text size in the other', function (): void {
    $dom = HTMLDocument::createFromString((string) $this->actingAs(prefMember())->get('http://a.test/admin')->assertOk()->getContent(), LIBXML_NOERROR);
    $radios = function (string $pane) use ($dom): array {
        $names = [];
        foreach ($dom->querySelectorAll("#{$pane} input[type=radio], #{$pane} template") as $node) {
            preg_match_all('/name="(ct-[a-z_]+)"/', $dom->saveHtml($node), $found);
            $names = [...$names, ...$found[1]];
        }

        return array_values(array_unique($names));
    };

    expect($radios('cz-pane-color'))->toBe(['ct-scheme', 'ct-topbar', 'ct-sidebar', 'ct-sidebar_image'])
        ->and($radios('cz-pane-layout'))->toBe(['ct-layout', 'ct-sidebar_size', 'ct-layout_width', 'ct-position'])
        ->and($dom->querySelector('#cz-pane-layout [data-look-text-size]'))->not->toBeNull();

    // the choices drawn side by side offer every value the axis has, each setting its own
    foreach (['sidebar_size', 'layout_width', 'position'] as $axis) {
        $values = [];
        foreach ($dom->querySelectorAll("input[name=ct-{$axis}]") as $radio) {
            $values[] = $value = (string) $radio->getAttribute('value');
            expect($radio->getAttribute('@change'))->toBe("\$store.adminTheme.set('{$axis}', '{$value}')")
                ->and($radio->getAttribute(':checked'))->toBe("\$store.adminTheme.state.{$axis} === '{$value}'");
        }
        expect($values)->toBe(AdminChromeResolver::FIELDS[$axis]);
    }

    foreach (['color' => 'admin.look_tab_color', 'layout' => 'admin.look_tab_layout'] as $key => $words) {
        $tab = $dom->querySelector("[role=tablist] #cz-tab-{$key}[role=tab]");
        $pane = $dom->getElementById("cz-pane-{$key}");
        expect(trim((string) $tab?->textContent))->toBe(__($words))
            ->and($tab?->getAttribute('aria-controls'))->toBe("cz-pane-{$key}")
            ->and($pane?->getAttribute('role'))->toBe('tabpanel')
            ->and($pane?->getAttribute('aria-labelledby'))->toBe("cz-tab-{$key}")
            ->and($pane?->getAttribute('x-show'))->toBe("tab === '{$key}'");
    }
});

it('offers "back to the default" in My account only while the size in use is not the website\'s', function (): void {
    $user = prefMember();
    $user->preferences = ['theme' => ['text_size' => 'md']];
    $user->save();
    app()->instance('request', Request::create('http://a.test/admin/account'));
    $page = fn () => Livewire::actingAs($user->fresh())->test(Account::class, ['tab' => 'prefs']);

    app(Tenancy::class)->enter(1, function () use ($page): void {
        // their own choice is the website's size: nothing to go back to
        $page()->assertDontSeeHtml('resetTextSize()');

        // the website takes another size: the same stored choice now differs
        app(SettingsRepository::class)->put('admin_theme', 'config', ['text_size' => 'lg']);
        $page()->assertSeeHtml('resetTextSize()')
            ->call('setTextSize', 'lg')
            ->assertDontSeeHtml('resetTextSize()')
            ->assertDispatched('admin-chrome-changed', fn (string $name, array $params): bool => $params['siteTextSize'] === 'lg' && $params['ownTextSize']);
    });

    expect($user->fresh()->preferences['theme']['text_size'])->toBe('lg');
});

it('shows only the text size and the scheme in the console\'s panel', function (): void {
    $host = (string) config('tenancy.platform_host');
    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    $html = (string) $this->actingAs($operator->fresh())->get("http://{$host}/tenants")->assertOk()->getContent();

    expect($html)->toContain('data-look-text-size', 'name="ct-scheme"', "siteTextSize: 'md'")
        ->not->toContain('name="ct-topbar"')->not->toContain('name="ct-sidebar"')
        // two choices need no tabs, and none may stay hidden behind one
        ->not->toContain('cz-tab-')->not->toContain('x-show="tab === ')
        ->toContain(e(__('admin.look_sub')));

    $this->actingAs($operator->fresh())->postJson("http://{$host}/theme-preference", ['text_size' => 'xl', 'scheme' => 'auto'])
        ->assertOk()->assertJsonPath('attributes.data-text-size', 'xl')->assertJsonPath('attributes.data-scheme-auto', 'true');
});
