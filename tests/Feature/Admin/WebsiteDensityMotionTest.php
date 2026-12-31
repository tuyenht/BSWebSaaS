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
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Fixtures\StorefrontCss;

/*
 * "Giao diện website", "Bố cục & chuyển động": the density and the motion switch are the seeds
 * `density` and `motion` of `theme.tokens`, kept in the page's draft and saved through
 * SetDensityMotion; the storefront prints the density's spacing and, with the motion off, marks <html>.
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

function densityMotionAdmin(): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

/** @param  array<string, string>  $value */
function densityMotionStore(array $value, int $siteId = 1): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => $value]));
}

/** @return array<string, mixed>|null */
function densityMotionStored(int $siteId = 1): ?array
{
    $value = app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->where('group_name', 'theme')->where('key', 'tokens')->value('value'));

    return is_array($value) ? $value : null;
}

function densityMotionOnPage(User $admin, Closure $steps): void
{
    app(Tenancy::class)->enter(1, fn () => $steps(Livewire::actingAs($admin)->test(WebsiteAppearanceSettings::class)));
}

function densityMotionHome(): string
{
    app(StorefrontSettings::class)->forget();

    return app(PageRenderer::class)->render('page', null, 'X', ['blocks' => []]);
}

/**
 * The plain selectors a selector list stands for, every :is() written out.
 *
 * @return list<string>
 */
function densityMotionSelectors(string $list): array
{
    $parts = [];
    $depth = 0;
    $part = '';
    foreach (str_split($list) as $char) {
        $depth += $char === '(' ? 1 : ($char === ')' ? -1 : 0);
        if ($char === ',' && $depth === 0) {
            $parts[] = $part;
            $part = '';

            continue;
        }
        $part .= $char;
    }
    $parts[] = $part;

    $plain = [];
    foreach ($parts as $selector) {
        $selector = trim((string) preg_replace('~\s+~', ' ', $selector));
        if (preg_match('~:is(\(((?:[^()]++|(?1))*)\))~', $selector, $is, PREG_OFFSET_CAPTURE) !== 1) {
            $plain[] = $selector;

            continue;
        }
        foreach (densityMotionSelectors($is[2][0]) as $choice) {
            array_push($plain, ...densityMotionSelectors(substr_replace($selector, $choice, $is[0][1], strlen($is[0][0]))));
        }
    }

    return $plain;
}

/**
 * Each compound of a selector as its classes and pseudo-classes; an element with a modifier class
 * ("sf-card--news") carries the base class too.
 *
 * @return list<list<string>>
 */
function densityMotionCompounds(string $selector): array
{
    return array_map(function (string $compound): array {
        preg_match_all('~[.:][\w-]+~', $compound, $found);
        $names = $found[0];
        foreach ($found[0] as $name) {
            $names[] = explode('--', $name)[0];
        }

        return array_values(array_unique($names));
    }, preg_split('~\s*[>+\~]\s*|\s+~', $selector) ?: []);
}

/** Whether every element matched by $selector is matched by $covering too. */
function densityMotionCovers(string $covering, string $selector): bool
{
    $wanted = densityMotionCompounds($covering);
    $given = densityMotionCompounds($selector);
    if (array_diff(array_pop($wanted) ?? [], array_pop($given) ?? []) !== []) {
        return false;
    }
    foreach ($given as $compound) {
        if ($wanted !== [] && array_diff($wanted[0], $compound) === []) {
            array_shift($wanted);
        }
    }

    return $wanted === [];
}

it('shows "Vừa" and motion on for a site with nothing stored, not counted as changed and not written', function (): void {
    densityMotionOnPage(densityMotionAdmin(), function ($page): void {
        $page->assertSet('density', 'normal')->assertSet('motion', true)->assertSeeHtml('data-unsaved-count="0"')
            ->assertSeeHtml('data-density="normal"')
            ->assertSeeInOrder(['Màu &amp; phông chữ', 'Bố cục &amp; chuyển động', 'Mật độ', 'Thoáng', 'Vừa', 'Gọn', 'Hiệu ứng chuyển động', 'Logo &amp; ảnh nhận diện'], false)
            ->assertSee('Chuyển động: bật — hiệu ứng nhẹ khi cuộn và rê chuột.')
            ->call('save')->assertHasNoErrors();
    });

    expect(densityMotionStored())->toBeNull();
});

it('saves both, reads them back and keeps every other token', function (): void {
    densityMotionStore(['primary' => '#d1242a', 'ink' => '#0f172a']);
    $admin = densityMotionAdmin();

    densityMotionOnPage($admin, function ($page): void {
        $page->set('density', 'compact')->call('toggleMotion')
            ->assertSeeHtml('data-density="compact"')->assertSee('Chuyển động: tắt — trang đứng yên.')->assertSeeHtml('data-unsaved-count="2"')
            ->call('save')->assertHasNoErrors()->assertSet('savedDensity', 'compact')->assertSet('savedMotion', false)->assertSeeHtml('data-unsaved-count="0"');
    });

    expect(densityMotionStored())->toEqualCanonicalizing(['primary' => '#d1242a', 'ink' => '#0f172a', 'density' => 'compact', 'motion' => 'off']);

    // Read back, then switched on again: the key goes, the rest stays.
    densityMotionOnPage($admin, function ($page): void {
        $page->assertSet('density', 'compact')->assertSet('motion', false)
            ->call('toggleMotion')->call('save')->assertHasNoErrors();
    });

    expect(densityMotionStored())->toEqualCanonicalizing(['primary' => '#d1242a', 'ink' => '#0f172a', 'density' => 'compact']);
});

it('discards the draft with "Bỏ thay đổi"', function (): void {
    densityMotionStore(['density' => 'airy', 'motion' => 'off']);

    densityMotionOnPage(densityMotionAdmin(), function ($page): void {
        $page->set('density', 'compact')->call('toggleMotion')->call('resetChanges')
            ->assertSet('density', 'airy')->assertSet('motion', false)->assertSeeHtml('data-unsaved-count="0"');
    });
});

it('shows a stored value outside the choices as the default and leaves it on a save that did not touch it', function (): void {
    densityMotionStore(['density' => 'huge', 'motion' => 'maybe']);

    densityMotionOnPage(densityMotionAdmin(), function ($page): void {
        $page->assertSet('density', 'normal')->assertSet('motion', true)->assertSeeHtml('data-unsaved-count="0"')
            ->set('brand', '#0a7d33')->call('save')->assertHasNoErrors();
    });

    expect(densityMotionStored())->toEqualCanonicalizing(['density' => 'huge', 'motion' => 'maybe', 'primary' => '#0a7d33']);
});

it('refuses a tampered value with a message and writes nothing', function (string $field, mixed $value): void {
    densityMotionStore(['density' => 'airy']);

    densityMotionOnPage(densityMotionAdmin(), function ($page) use ($field, $value): void {
        $page->set($field, $value)->call('save')->assertOk()->assertHasErrors($field)->assertDispatched('look-first-error')
            ->assertSee('Lựa chọn này không có trong danh sách.');
    });

    expect(densityMotionStored())->toBe(['density' => 'airy']);
})->with([
    'an unknown density' => ['density', 'huge'],
    'a list as density' => ['density', ['compact']],
    'a number as density' => ['density', 3],
    'a word as motion' => ['motion', 'off'],
    'a list as motion' => ['motion', [false]],
]);

it('takes a refused choice\'s message away as soon as another choice is made', function (string $field, string $chosen): void {
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => 'storefront', 'key' => 'header'],
        ['value' => ['drawer_tone' => 'light', 'drawer_accent' => 'neutral']],
    ));

    densityMotionOnPage(densityMotionAdmin(), function ($page) use ($field, $chosen): void {
        $page->set($field, 'huge')->call('save')->assertHasErrors($field)->assertSee('Lựa chọn này không có trong danh sách.')
            ->set($field, $chosen)->assertHasNoErrors()->assertDontSee('Lựa chọn này không có trong danh sách.');
    });
})->with([
    'the density' => ['density', 'compact'],
    'the menu tone' => ['tone', 'dark'],
    'the menu accent' => ['accent', 'brand'],
]);

it('does not write an untouched value over a newer one saved from another tab', function (): void {
    densityMotionStore(['density' => 'airy']);

    densityMotionOnPage(densityMotionAdmin(), function ($page): void {
        // Already inside the site's transaction: another tab's save, past the page.
        SiteSetting::query()->where('group_name', 'theme')->where('key', 'tokens')->update(['value' => ['density' => 'compact']]);
        $page->call('toggleMotion')->call('save')->assertHasNoErrors();
    });

    expect(densityMotionStored())->toEqualCanonicalizing(['density' => 'compact', 'motion' => 'off']);
});

it('is refused without settings.manage, on the page and on the action', function (): void {
    $admin = densityMotionAdmin();

    densityMotionOnPage($admin, function ($page) use ($admin): void {
        $admin->syncPermissions([]);
        $admin->syncRoles([]);
        app(TeamContext::class)->forget();
        $page->call('toggleMotion')->assertForbidden();
        expect(fn () => app(SetDensityMotion::class)->handle('compact', false))->toThrow(AuthorizationException::class);
    });

    expect(densityMotionStored())->toBeNull();
});

it('refuses an unknown density in the action', function (): void {
    densityMotionOnPage(densityMotionAdmin(), function (): void {
        expect(fn () => app(SetDensityMotion::class)->handle('huge', false))->toThrow(SettingsChangeRejected::class);
    });

    expect(densityMotionStored())->toBeNull();
});

it('changes this website only', function (): void {
    densityMotionStore(['density' => 'airy'], 2);

    densityMotionOnPage(densityMotionAdmin(), fn ($page) => $page->set('density', 'compact')->call('toggleMotion')->call('save')->assertHasNoErrors());

    expect(densityMotionStored(2))->toBe(['density' => 'airy'])
        ->and(densityMotionStored())->toEqualCanonicalizing(['density' => 'compact', 'motion' => 'off']);
});

it('marks the storefront page only while motion is off and prints the spacing of the density', function (): void {
    $admin = densityMotionAdmin();

    densityMotionOnPage($admin, function ($page): void {
        $before = densityMotionHome();
        expect($before)->not->toContain('data-motion')->not->toContain('@view-transition')->toContain('--space-m:16px;')->toContain('--motion-duration:250ms;');

        $page->set('density', 'airy')->call('toggleMotion')->call('save')->assertHasNoErrors();
        $off = densityMotionHome();
        expect($off)->toContain('<html lang="vi" data-motion="off">')->toContain('<style>@view-transition{navigation:none}</style>')->toContain('--space-m:20px;')
            ->toContain('--motion-duration:250ms;')->toContain('--motion-distance:24px;')->not->toContain('--motion:');

        $page->set('density', 'normal')->call('toggleMotion')->call('save')->assertHasNoErrors();
        expect(densityMotionHome())->not->toContain('data-motion')->toContain('<html lang="vi">')->toContain('--space-m:16px;');
    });
});

it('marks every page the theme draws, and the category grids, while motion is off', function (): void {
    $shells = [];
    foreach (File::allFiles(base_path('themes/default')) as $file) {
        preg_match_all('~<html\b.*$~m', $file->getContents(), $tags);
        foreach ($tags[0] as $tag) {
            $shells[$file->getRelativePathname()] = str_contains($tag, 'empty($motionOff)');
        }
    }
    expect(count($shells))->toBeGreaterThan(9)
        ->and(array_keys($shells, false, true))->toBe([]);

    densityMotionStore(['motion' => 'off']);
    app(Tenancy::class)->enter(1, function (): void {
        app(StorefrontSettings::class)->forget();
        foreach (['grid-product', 'grid-project', 'grid-news', 'grid-job'] as $layout) {
            expect(app(PageRenderer::class)->render($layout, null, 'X', ['blocks' => []]))->toContain('<html lang="vi" data-motion="off">');
        }
    });
});

it('stops every animation, transition and hover movement of the storefront while motion is off', function (): void {
    $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) StorefrontCss::all());
    preg_match_all('~([^{};]+)\{([^{}]*)\}~', $css, $rules, PREG_SET_ORDER);

    $off = [];
    $moving = ['transform' => [], 'scale' => []];
    foreach ($rules as [, $list, $body]) {
        // translate(-50%, 0) is where an opened menu panel rests (centred under its item), not a lift.
        preg_match_all('~(?<![\w-])(transform|scale|translate):(?!\s*(?:none|translate\(-50%, 0\)))~', $body, $moves);
        foreach (densityMotionSelectors($list) as $selector) {
            if (str_starts_with($selector, 'html[data-motion="off"]')) {
                $off[trim(substr($selector, strlen('html[data-motion="off"]')))][] = trim((string) preg_replace('~\s+~', ' ', $body));
            } elseif (preg_match('~:(?:hover|focus)~', $selector) === 1) {
                foreach ($moves[1] as $property) {
                    $moving[$property][] = $selector;
                }
            }
        }
    }

    expect($off[''] ?? [])->toContain('scroll-behavior: auto;')
        ->and($off['*'] ?? [])->toContain('animation: none !important; transition: none !important;')
        ->and($off['*::before'] ?? [])->toContain('animation: none !important; transition: none !important;')
        ->and($off['*::after'] ?? [])->toContain('animation: none !important; transition: none !important;')
        ->and($off['::view-transition-group(*)'] ?? [])->toContain('animation: none !important;')
        ->and($off['.sf-gallery__img'] ?? [])->toContain('scale: none !important;')
        ->and($off['.sf-stat__value [data-count]'] ?? [])->toContain('opacity: 1;');

    // A hover rule that moves by a property is met by a motion-off rule that takes the same one back.
    $left = [];
    foreach ($moving as $property => $selectors) {
        $still = array_keys(array_filter($off, fn (array $bodies): bool => in_array("{$property}: none !important;", $bodies, true)));
        foreach ($selectors as $selector) {
            if (array_filter($still, fn (string $cover): bool => densityMotionCovers($cover, $selector)) === []) {
                $left[] = $selector;
            }
        }
    }

    expect(count($moving['transform']))->toBeGreaterThan(10)
        ->and($moving['scale'])->not->toBe([])
        ->and($left)->toBe([]);
});

it('keeps the entry grid card still for a visitor who asked for less motion', function (): void {
    $css = (string) file_get_contents(resource_path('css/sf-cards.css'));
    preg_match_all('~@media \(prefers-reduced-motion: reduce\) \{(.*?)\n\}~s', $css, $blocks);
    $reduced = implode("\n", $blocks[1]);

    expect($reduced)->toContain('.entry-grid__card:hover,')
        ->and($reduced)->toMatch('~\.entry-grid__card \{\s*transition: none;~');
});

it('takes the "Hoàn tác" offer away when a choice is made after "Khôi phục mặc định"', function (string $action, array $args, string $property, mixed $chosen): void {
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => 'storefront', 'key' => 'header'],
        ['value' => ['drawer_tone' => 'dark', 'drawer_accent' => 'brand']],
    ));

    densityMotionOnPage(densityMotionAdmin(), function ($page) use ($action, $args, $property, $chosen): void {
        $page->call('restoreDefaults')->assertNotSet('undo', null)
            ->{$action}(...$args)->assertSet('undo', null)
            ->call('undoRestore')->assertSet($property, $chosen);
    });
})->with([
    'the density' => ['set', ['density', 'compact'], 'density', 'compact'],
    'the corners' => ['set', ['corners', 'round'], 'corners', 'round'],
    'the motion switch' => ['call', ['toggleMotion'], 'motion', false],
    'the search switch' => ['call', ['toggleSearch'], 'search', false],
    'the menu tone' => ['set', ['tone', 'dark'], 'tone', 'dark'],
    'the menu accent' => ['set', ['accent', 'brand'], 'accent', 'brand'],
]);

it('spaces the preview by the board\'s numbers, rounded to whole pixels', function (): void {
    $css = (string) file_get_contents(resource_path('css/admin-website-look.css'));

    foreach (['[data-look-preview]' => [15, 10], '[data-look-preview][data-density="airy"]' => [22, 14], '[data-look-preview][data-density="compact"]' => [10, 7]] as $selector => [$pad, $gap]) {
        preg_match('~^'.preg_quote($selector, '~').' \{(.*?)\}~ms', $css, $block);
        $numbers = [
            'pad' => $pad, 'gap' => $gap, 'hdr-y' => round($pad * 0.7), 'btn-y' => round($pad * 0.45),
            'btn-x' => round($pad * 0.9), 'hero-y' => round($pad * 1.4), 'card' => round($pad * 0.8),
        ];
        foreach ($numbers as $name => $px) {
            expect($block[1] ?? '')->toContain("--pv-{$name}: ".($px / 16).'rem;');
        }
    }
    expect($css)->not->toContain('calc(var(--pv-pad)');
});

it('links the motion switch to its error and prints no empty description', function (): void {
    densityMotionOnPage(densityMotionAdmin(), function ($page): void {
        $page->assertDontSeeHtml('aria-describedby=""')->assertDontSeeHtml('look-motion-err')
            ->set('motion', 'off')->call('save')->assertHasErrors('motion')
            ->assertSeeHtml('aria-describedby="look-motion-err"')->assertDontSeeHtml('aria-describedby=""');
    });
});
