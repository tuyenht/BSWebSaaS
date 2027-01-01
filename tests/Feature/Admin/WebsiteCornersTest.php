<?php

use App\Modules\Admin\Livewire\WebsiteAppearanceSettings;
use App\Modules\Admin\Support\Settings\SetDensityMotion;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Rendering\PageRenderer;
use App\Modules\Theme\Theming\StorefrontSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

/*
 * "Giao diện website", "Kiểu bo góc": the `corners` seed of `theme.tokens` (`square` or `round`, removed
 * for "Bo nhẹ"), saved through SetDensityMotion. The storefront prints the corner roles only for those
 * two, and its stylesheets read each corner as `var(--role, <the corner of "Bo nhẹ">)`.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

afterEach(function (): void {
    Livewire::flushState();
});

function websiteCornersAdmin(): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

/** @param  array<string, string>  $value */
function websiteCornersStore(array $value, int $siteId = 1): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => $value]));
}

/** @return array<string, mixed>|null */
function websiteCornersStored(int $siteId = 1): ?array
{
    $value = app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->where('group_name', 'theme')->where('key', 'tokens')->value('value'));

    return is_array($value) ? $value : null;
}

function websiteCornersOnPage(User $admin, Closure $steps): void
{
    app(Tenancy::class)->enter(1, fn () => $steps(Livewire::actingAs($admin)->test(WebsiteAppearanceSettings::class)));
}

function websiteCornersHome(): string
{
    app(StorefrontSettings::class)->forget();

    return app(PageRenderer::class)->render('page', null, 'X', ['blocks' => []]);
}

/**
 * Every corner the storefront's stylesheets declare (the builder frame's own sheet aside).
 *
 * @return list<array{at: string, value: string}> `at` is "sheet selector"
 */
function websiteCornersDeclared(): array
{
    $found = [];
    foreach ([resource_path('css/storefront.css'), ...glob(resource_path('css/sf-*.css'))] as $path) {
        $sheet = basename($path, '.css');
        if ($sheet === 'sf-builder-bridge') {
            continue;
        }
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($path));
        preg_match_all('~([^{};]+)\{([^{}]*)\}~', $css, $rules, PREG_SET_ORDER);
        foreach ($rules as [, $selector, $body]) {
            preg_match_all('~(?<![\w-])border(?:-[a-z]+)*-radius\s*:\s*([^;]+)~', $body, $values);
            foreach ($values[1] as $value) {
                $found[] = ['at' => $sheet.' '.trim((string) preg_replace('~\s+~', ' ', $selector)), 'value' => trim($value)];
            }
        }
    }

    return $found;
}

/** The corner a selector ends up with: its last declaration in the sheet wins over the earlier ones. */
function websiteCornersLast(string $at): ?string
{
    $values = array_column(array_filter(websiteCornersDeclared(), fn (array $corner): bool => $corner['at'] === $at), 'value');

    return $values === [] ? null : $values[count($values) - 1];
}

it('shows "Bo nhẹ" for a site with nothing stored, not counted as changed, not written and not printed', function (): void {
    websiteCornersOnPage(websiteCornersAdmin(), function ($page): void {
        $page->assertSet('corners', 'soft')->assertSeeHtml('data-corners="soft"')->assertSee('Kiểu bo góc')->assertSee('Trẻ trung, thân thiện')
            ->assertSee('3 mục')->assertSeeHtml('data-unsaved-count="0"')->call('save')->assertHasNoErrors();

        expect(websiteCornersHome())->not->toContain('--rc:')->not->toContain('--rb:')->not->toContain('--rl:')->not->toContain('--corners');
    });

    expect(websiteCornersStored())->toBeNull();
});

it('saves the choice, reads it back, keeps the other tokens and prints its roles', function (): void {
    websiteCornersStore(['density' => 'airy', 'primary' => '#0a7d33']);
    $admin = websiteCornersAdmin();

    websiteCornersOnPage($admin, function ($page): void {
        $page->set('corners', 'round')->assertSeeHtml('data-corners="round"')->assertSeeHtml('data-unsaved-count="1"')
            ->call('save')->assertHasNoErrors()->assertSet('savedCorners', 'round')->assertSeeHtml('data-unsaved-count="0"');

        expect(websiteCornersHome())->toContain('--rc:999px;')->toContain('--rb:14px;')->not->toContain('--rl:')->not->toContain('--corners');
    });
    expect(websiteCornersStored())->toEqualCanonicalizing(['density' => 'airy', 'primary' => '#0a7d33', 'corners' => 'round']);

    websiteCornersOnPage($admin, function ($page): void {
        $page->assertSet('corners', 'round')->set('corners', 'square')->call('save')->assertHasNoErrors();

        expect(websiteCornersHome())->toContain('--rc:0px;')->toContain('--rb:0px;')->toContain('--rl:0px;');
    });

    websiteCornersOnPage($admin, function ($page): void {
        $page->assertSet('corners', 'square')->set('corners', 'soft')->call('save')->assertHasNoErrors();

        expect(websiteCornersHome())->not->toContain('--rc:')->not->toContain('--rb:')->not->toContain('--rl:');
    });
    expect(websiteCornersStored())->toEqualCanonicalizing(['density' => 'airy', 'primary' => '#0a7d33']);
});

it('discards the draft with "Bỏ thay đổi"', function (): void {
    websiteCornersStore(['corners' => 'square']);

    websiteCornersOnPage(websiteCornersAdmin(), function ($page): void {
        $page->set('corners', 'round')->call('resetChanges')->assertSet('corners', 'square')->assertSeeHtml('data-unsaved-count="0"');
    });
});

it('shows a stored value outside the choices as the default, prints nothing and leaves it on another save', function (): void {
    websiteCornersStore(['corners' => 'pill', 'rc' => '40px']);

    websiteCornersOnPage(websiteCornersAdmin(), function ($page): void {
        $page->assertSet('corners', 'soft')->assertSeeHtml('data-unsaved-count="0"');
        expect(websiteCornersHome())->not->toContain('--rc:')->not->toContain('--corners');
        $page->set('density', 'compact')->call('save')->assertHasNoErrors();
    });

    expect(websiteCornersStored())->toEqualCanonicalizing(['corners' => 'pill', 'rc' => '40px', 'density' => 'compact']);
});

it('refuses a tampered value with a message that the next choice takes away', function (mixed $value): void {
    websiteCornersStore(['corners' => 'round']);

    websiteCornersOnPage(websiteCornersAdmin(), function ($page) use ($value): void {
        $page->set('corners', $value)->call('save')->assertOk()->assertHasErrors('corners')->assertDispatched('look-first-error')
            ->assertSee('Lựa chọn này không có trong danh sách.')
            ->set('corners', 'square')->assertHasNoErrors();
    });

    expect(websiteCornersStored())->toBe(['corners' => 'round']);
})->with([
    'an unknown word' => ['pill'],
    'a list' => [['square']],
    'a number' => [0],
]);

it('does not write untouched corners over newer ones saved from another tab', function (): void {
    websiteCornersStore(['corners' => 'square']);

    websiteCornersOnPage(websiteCornersAdmin(), function ($page): void {
        // Already inside the site's transaction: another tab's save, past the page.
        SiteSetting::query()->where('group_name', 'theme')->where('key', 'tokens')->update(['value' => ['corners' => 'round']]);
        $page->set('density', 'airy')->call('save')->assertHasNoErrors();
    });

    expect(websiteCornersStored())->toEqualCanonicalizing(['corners' => 'round', 'density' => 'airy']);
});

it('is refused without settings.manage, and refuses an unknown name in the action', function (): void {
    $admin = websiteCornersAdmin();

    websiteCornersOnPage($admin, function ($page) use ($admin): void {
        expect(fn () => app(SetDensityMotion::class)->handle(null, null, 'pill'))->toThrow(SettingsChangeRejected::class);

        $admin->syncPermissions([]);
        $admin->syncRoles([]);
        app(TeamContext::class)->forget();
        $page->call('save')->assertForbidden();
        expect(fn () => app(SetDensityMotion::class)->handle(null, null, 'square'))->toThrow(AuthorizationException::class);
    });

    expect(websiteCornersStored())->toBeNull();
});

it('changes this website only', function (): void {
    websiteCornersStore(['corners' => 'square'], 2);

    websiteCornersOnPage(websiteCornersAdmin(), fn ($page) => $page->set('corners', 'round')->call('save')->assertHasNoErrors());

    expect(websiteCornersStored(2))->toBe(['corners' => 'square'])
        ->and(websiteCornersStored())->toBe(['corners' => 'round']);
});

it('draws the preview\'s corners with the board\'s numbers', function (string $choice, string $box, string $control): void {
    $css = (string) file_get_contents(resource_path('css/admin-website-look.css'));
    $selector = '[data-look-preview]'.($choice === 'soft' ? '' : '[data-corners="'.$choice.'"]');
    preg_match_all('~^'.preg_quote($selector, '~').' \{(.*?)\}~ms', $css, $blocks);

    expect(implode($blocks[1]))->toContain("--pv-box: {$box};")->toContain("--pv-ctl: {$control};")
        ->and($css)->toContain('border-radius: var(--pv-box);')->toContain('border-radius: var(--pv-ctl);');
})->with([
    'square' => ['square', '0', '0'],
    'soft' => ['soft', '0.375rem', '0.375rem'],
    'round' => ['round', '0.875rem', '999px'],
]);

it('has every storefront corner follow the choice, or says why it does not', function (): void {
    $circle = 'a circle';
    $mark = 'a decoration or text mark';
    $floating = 'the floating contact bar';
    $exceptions = [
        'storefront .sf-lang__link' => $mark,
        'storefront .sf-fs' => $mark,
        'storefront .sf-nav--mob :is(.sf-nav__link:not(.sf-nav__link--cta), .sf-nav__sublink)[aria-current="page"]::before' => $mark,
        'storefront .sf-section-head__rule' => $mark,
        'storefront .sf-sform__x' => $circle,
        'storefront .sf-drawer__close' => $circle,
        'storefront .sf-drawer__social' => $circle,
        'storefront .sf-rot__arrow::before' => $circle,
        'storefront .sf-rot__go[aria-current="true"] .sf-rot__dot' => 'a slider dot',
        'storefront .page-band__mark' => $circle,
        'storefront .sf-s--corner-soft' => 'the corner the editor chose for the section',
        'sf-blocks .sf-qlinks__list--pill .sf-qlinks__tile' => 'the "pill" look the editor chose for the links',
        'sf-blocks .sf-quote__avatar' => $circle,
        'sf-blocks .sf-member__photo' => $circle,
        'sf-blocks .sf-step::before' => $circle,
        'sf-cards .sf-card__eye' => $circle,
        'sf-chat .sf-chat__btn' => $floating,
        'sf-consent .sf-cookie-sw__track' => 'a switch',
        'sf-floating .sf-fc__tip' => $floating,
        'sf-floating .sf-fc__label-in' => $floating,
        'sf-floating .sf-fc__copy' => $floating,
        'sf-form .lead-form__spin' => 'a spinner',
        'sf-form .lead-form__sent-icon' => $circle,
        'sf-lists .sf-feature__icon' => $circle,
        'sf-lists .sf-hcard__icon' => $circle,
        'sf-media .sf-video__icon' => $circle,
        'sf-post .post-related__rule' => $mark,
        'sf-post .post-band__avatar' => $circle,
        'sf-post .post-share__btn' => 'a round icon button',
        'sf-product .product-toc__arrow' => $circle,
        'sf-rail .sf-rail__btn::before' => $circle,
        'sf-rail .sf-rail__dots > span' => 'a slider dot',
        'sf-rows .sf-rw__btn--pill' => 'the round look the editor chose for this button',
        'sf-rows .sf-rw__lang img' => $mark,
        'sf-rows .sf-rw__phones--btn > li > .sf-rw__phone, .sf-rw__phones--btn summary.sf-rw__phone' => 'the "pill" look the editor chose for the phone numbers',
        'sf-search .sf-ssug__bar' => $mark,
        'sf-search .sf-ssug__keys kbd' => $mark,
        'sf-slider .sf-slider__btn' => $circle,
        'sf-slider .sf-slider__dot-mark' => 'a slider dot',
    ];
    // The fallback is a literal, or a block's own corner variable around one (`var(--about-corner, …)`, `var(--radius-soft, …)`).
    $literal = '(?:\d*\.?\d+(?:px|rem|em))';
    $role = "(?:var\(--r[cbl], {$literal}\)|var\(--r[cbl], var\(--radius-(?:soft|round), {$literal}\)\)|var\(--about-(?:corner|inner), var\(--r[cbl], {$literal}\)\))";
    // A control's corner may be capped, so a tall one is no egg.
    $follows = "~\A(?:min\({$role}, {$literal}\)|(?:0|inherit|50%|{$role})(?: (?:0|{$role}))*)\z~";

    $declared = websiteCornersDeclared();
    $fixed = [];
    foreach ($declared as ['at' => $at, 'value' => $value]) {
        if (preg_match($follows, $value) !== 1) {
            $fixed[$at] = $value;
        }
    }

    expect(count($declared))->toBeGreaterThan(200)
        ->and(array_diff_key($fixed, $exceptions))->toBe([])
        // An exception nothing needs any more is removed from the list.
        ->and(array_diff_key($exceptions, $fixed))->toBe([]);
});

it('gives each shape of control or box the corner that suits it', function (string $at, string $value): void {
    expect(websiteCornersLast($at))->toBe($value);
})->with([
    'a tile with its icon over the label' => ['sf-about .about__link', 'var(--rb, 0.5rem)'],
    'the menu button, an icon over a word' => ['storefront .sf-burger', 'var(--rb, 10px)'],
    'the menu\'s button item, which wraps' => ['storefront .sf-nav--mob .sf-nav__link--cta', 'var(--rb, 12px)'],
    'the menu\'s "all" link, which wraps' => ['storefront .sf-drawer__all', 'var(--rb, 10px)'],
    'the menu\'s call and Zalo buttons, which wrap' => ['storefront .sf-drawer__call, .sf-drawer__zalo', 'var(--rb, 12px)'],
    'the language and text size control, whose labels wrap' => ['storefront .sf-seg', 'var(--rb, 10px)'],
    'a choice of that control' => ['storefront .sf-seg__s', 'var(--rb, 10px)'],
    'a slide\'s button, a pill in every style but the square one' => ['sf-slider .sf-slide__cta', 'var(--rc, 9999px)'],
    'a fact of the post band, which wraps' => ['sf-post .post-band__fact', 'var(--rb, 0.25rem)'],
    'the footer\'s map link' => ['storefront .sf-factory__map', 'min(var(--rc, 0.375rem), 1.75rem)'],
    'the chat panel\'s buttons' => ['sf-chat .sf-chat__b', 'min(var(--rc, var(--radius-soft, 0.5rem)), 1.75rem)'],
    'a search count' => ['sf-search .sf-search__cnt', 'var(--rc, 999px)'],
]);

it('caps the corner of a control with a label of any length', function (string $at): void {
    expect(websiteCornersLast($at))->toMatch('~\Amin\(var\(--rc, .+\), (?:1\.75|2)rem\)\z~');
})->with([
    'sf-hero .hero__cta', 'sf-cta .cta__button', 'sf-about .about__cta', 'sf-cards .sf-view-all__link',
    'sf-cards .sf-card__chip', 'sf-cards .sf-card__tag', 'sf-cards .sf-card__fact', 'sf-post .post-band__chip',
    'sf-lists .sf-empty-state__button', 'sf-lists .pagination__prev, .pagination__next', 'sf-lists .pagination__first',
    'sf-lists .sf-zigzag__more', 'sf-lists .sf-cap__more', 'sf-lists .sf-tabs__tab', 'sf-404 .error-page__cta',
    'sf-404 .sf-404__btn', 'sf-form .lead-form__submit', 'sf-form .lead-form__fail-retry', 'sf-form .sf-map__btn',
    'sf-consent .sf-cookie__btn', 'sf-search .sf-search__more', 'sf-search .sf-search__btn',
    'sf-search .sf-search .sf-bnr .sf-btn', 'sf-search .sf-ssug__all', 'sf-blocks .sf-branch__chip',
    'sf-trial .sf-ad__link', 'storefront .sf-bar__quote',
]);

it('keeps the language screen\'s back button the same shape under keyboard focus', function (): void {
    $focused = array_filter(websiteCornersDeclared(), fn (array $corner): bool => str_contains($corner['at'], '.sf-lang-back:focus'));

    expect($focused)->toBe([]);
});

it('keeps a menu panel\'s first and last row clear of its rounded corners', function (string $panel, string $padding): void {
    $css = (string) file_get_contents(resource_path('css/storefront.css'));
    preg_match('~^'.preg_quote($panel, '~').' \{(.*?)\}~ms', $css, $rule);

    expect($rule[1] ?? '')->toContain('border-radius: var(--rb, 0.375rem);')
        ->toContain("padding: max({$padding}, var(--rb, 0px)) 0;");
})->with([
    'the desktop menu' => ['.sf-nav--desk .sf-nav__panel', '0.25rem'],
    'the plain menu' => ['.site-nav__list--level-1', '0.375rem'],
]);
