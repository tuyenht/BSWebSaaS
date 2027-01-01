<?php

use App\Modules\Admin\Livewire\WebsiteAppearanceSettings;
use App\Modules\Admin\Support\Settings\SetDensityMotion;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Rendering\PageRenderer;
use App\Modules\Theme\Theming\StorefrontSettings;
use App\Modules\Theme\Theming\ThemeResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

/*
 * "Giao diện website", "Cặp phông chữ": the `fonts` seed of `theme.tokens` (`bvp` or `lora`, removed for
 * "Inter"), saved through SetDensityMotion. The storefront prints `--font-heading` and preloads the
 * pair's file only for those two; storefront.css gives that face to headings and to the titles that are
 * not headings.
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

function fontPairAdmin(): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

/** @param  array<string, string>  $value */
function fontPairStore(array $value, int $siteId = 1): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => $value]));
}

/** @return array<string, mixed>|null */
function fontPairStored(int $siteId = 1): ?array
{
    $value = app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->where('group_name', 'theme')->where('key', 'tokens')->value('value'));

    return is_array($value) ? $value : null;
}

function fontPairOnPage(User $admin, Closure $steps): void
{
    app(Tenancy::class)->enter(1, fn () => $steps(Livewire::actingAs($admin)->test(WebsiteAppearanceSettings::class)));
}

function fontPairHome(string $layout = 'page'): string
{
    app(StorefrontSettings::class)->forget();

    return app(PageRenderer::class)->render($layout, null, 'X', ['blocks' => []]);
}

/** @return list<string> the font files the page asks for early, in order */
function fontPairPreloads(string $html): array
{
    preg_match_all('~<link rel="preload" href="/fonts/([^"]+)" as="font" type="font/woff2" crossorigin>~', $html, $links);

    return $links[1];
}

/** @return array<string, list<array{selectors: list<string>, body: string}>> the storefront's sheets and inline style partials by name (the builder frame's own aside) */
function fontPairSheets(): array
{
    $sheets = [];
    $inline = glob(base_path('themes/default/partials/*-styles.blade.php'));
    foreach ([resource_path('css/storefront.css'), ...glob(resource_path('css/sf-*.css')), ...$inline] as $path) {
        $name = basename(basename($path, '.css'), '.blade.php');
        if ($name === 'sf-builder-bridge') {
            continue;
        }
        $css = (string) file_get_contents($path);
        if (str_ends_with($path, '.blade.php')) {
            preg_match_all('~<style[^>]*>(.*?)</style>~s', $css, $styles);
            $css = implode("\n", $styles[1]);
        }
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        preg_match_all('~([^{};]+)\{([^{}]*)\}~', $css, $rules, PREG_SET_ORDER);
        $sheets[$name] = array_map(fn (array $rule): array => [
            'selectors' => array_map('trim', explode(',', (string) preg_replace('~\s+~', ' ', $rule[1]))),
            'body' => $rule[2],
        ], $rules);
    }

    return $sheets;
}

it('shows "Inter" for a site with nothing stored, not counted as changed, not written, with no heading face', function (): void {
    fontPairOnPage(fontPairAdmin(), function ($page): void {
        $page->assertSet('fonts', 'inter')->assertSeeHtml('data-fonts="inter"')->assertSeeHtml('data-unsaved-count="0"')
            ->assertSeeInOrder(['Màu &amp; phông chữ', '2 mục', 'Cặp phông chữ', 'Inter', 'Hiện đại, dễ đọc trên điện thoại', 'Be Vietnam Pro + Inter', 'Tiêu đề tròn, thân thiện', 'Lora + Inter', 'Tiêu đề có chân, trang trọng'], false)
            ->assertDontSeeHtml('look-fonts-err')->assertDontSeeHtml('aria-describedby=""')
            ->call('save')->assertHasNoErrors();

        $html = fontPairHome();
        expect($html)->toContain('--font-body:Inter, Inter-Fallback, system-ui, sans-serif;')->not->toContain('--font-heading')->not->toContain('--fonts')
            ->and(fontPairPreloads($html))->toBe(['inter-latin-vi.woff2']);
    });

    expect(fontPairStored())->toBeNull();
});

it('saves each pair, reads it back, keeps the other tokens and asks for exactly its file', function (string $pair, string $family, string $file): void {
    fontPairStore(['density' => 'airy', 'primary' => '#0a7d33']);
    $admin = fontPairAdmin();

    fontPairOnPage($admin, function ($page) use ($pair, $family, $file): void {
        $page->set('fonts', $pair)->assertSeeHtml('data-fonts="'.$pair.'"')->assertSeeHtml('data-unsaved-count="1"')
            ->call('save')->assertHasNoErrors()->assertSet('savedFonts', $pair)->assertSeeHtml('data-unsaved-count="0"');

        foreach (['page', 'grid-news'] as $layout) {
            $html = fontPairHome($layout);
            expect($html)->toContain("--font-heading:{$family}, Inter, Inter-Fallback, system-ui, sans-serif;")->not->toContain('--fonts')
                ->and(fontPairPreloads($html))->toBe(['inter-latin-vi.woff2', $file]);
        }
    });

    expect(fontPairStored())->toEqualCanonicalizing(['density' => 'airy', 'primary' => '#0a7d33', 'fonts' => $pair])
        ->and(public_path('fonts/'.$file))->toBeFile()
        ->and((string) file_get_contents(resource_path('css/storefront.css')))
        ->toMatch('~@font-face \{\s*font-family: "'.$family.'";[^}]*font-weight: 400 900;\s*font-display: optional;\s*src: url\("/fonts/'.preg_quote($file, '~').'"\)~');

    fontPairOnPage($admin, function ($page) use ($pair): void {
        $page->assertSet('fonts', $pair)->set('fonts', 'inter')->call('save')->assertHasNoErrors();

        expect(fontPairHome())->not->toContain('--font-heading')->not->toContain('heading-');
    });
    expect(fontPairStored())->toEqualCanonicalizing(['density' => 'airy', 'primary' => '#0a7d33']);
})->with([
    'bvp' => ['bvp', 'Website Heading Sans', 'heading-bvp.woff2'],
    'lora' => ['lora', 'Website Heading Serif', 'heading-serif.woff2'],
]);

it('keeps the body font a site stored itself, under the pair\'s headings', function (): void {
    fontPairStore(['font' => 'Roboto, sans-serif', 'fonts' => 'lora']);

    app(Tenancy::class)->enter(1, function (): void {
        $html = fontPairHome();
        expect($html)->toContain('--font-body:Roboto, sans-serif;')->toContain('--font-heading:Website Heading Serif, Roboto, sans-serif;')
            ->and(fontPairPreloads($html))->toBe(['heading-serif.woff2']);
    });
});

it('has the public page and its Link header show the new pair to a browser that holds the old one', function (): void {
    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'Xưởng', siteName: 'Xưởng', hostname: 'phong-chu.platform.test',
        ownerEmail: 'owner@phong-chu.test', ownerName: 'Owner', ownerPassword: 'a-strong-password',
    ));
    $siteId = Site::query()->where('name', 'Xưởng')->valueOrFail('id');
    $first = $this->get('http://phong-chu.platform.test/')->assertOk();
    expect($first->getContent())->not->toContain('--font-heading');

    app(Tenancy::class)->enter($siteId, function (): void {
        app(StorefrontSettings::class)->forget();
        $admin = User::factory()->create();
        grantRole($admin, 'font-admin', ['settings.manage']);
        Livewire::actingAs($admin->fresh())->test(WebsiteAppearanceSettings::class)->set('fonts', 'bvp')->call('save')->assertHasNoErrors();
    });
    app(StorefrontSettings::class)->forget();

    $next = $this->get('http://phong-chu.platform.test/', ['If-None-Match' => (string) $first->headers->get('ETag')])->assertOk();
    expect($next->getContent())->toContain('--font-heading:Website Heading Sans, ')
        ->and((string) $next->headers->get('Link'))->toContain('</fonts/heading-bvp.woff2>; rel="preload"; as="font"; type="font/woff2"; crossorigin');
});

it('discards the draft with "Bỏ thay đổi"', function (): void {
    fontPairStore(['fonts' => 'bvp']);

    fontPairOnPage(fontPairAdmin(), function ($page): void {
        $page->set('fonts', 'lora')->call('resetChanges')->assertSet('fonts', 'bvp')->assertSeeHtml('data-unsaved-count="0"');
    });
});

it('takes the "Hoàn tác" offer away when a pair is chosen after "Khôi phục mặc định"', function (): void {
    fontPairOnPage(fontPairAdmin(), function ($page): void {
        $page->call('restoreDefaults')->assertNotSet('undo', null)
            ->set('fonts', 'bvp')->assertSet('undo', null)
            ->call('undoRestore')->assertSet('fonts', 'bvp');
    });
});

it('shows a stored value outside the choices as the default, prints nothing and leaves it on another save', function (): void {
    fontPairStore(['fonts' => 'comic', 'font-heading' => 'Comic Sans MS']);

    fontPairOnPage(fontPairAdmin(), function ($page): void {
        $page->assertSet('fonts', 'inter')->assertSeeHtml('data-unsaved-count="0"');
        expect(fontPairHome())->not->toContain('--font-heading')->not->toContain('--fonts');
        $page->set('density', 'compact')->call('save')->assertHasNoErrors();
    });

    expect(fontPairStored())->toEqualCanonicalizing(['fonts' => 'comic', 'font-heading' => 'Comic Sans MS', 'density' => 'compact']);
});

it('refuses a tampered value with a message that the next choice takes away', function (mixed $value): void {
    fontPairStore(['fonts' => 'bvp']);

    fontPairOnPage(fontPairAdmin(), function ($page) use ($value): void {
        $page->set('fonts', $value)->call('save')->assertOk()->assertHasErrors('fonts')->assertDispatched('look-first-error')
            ->assertSee('Lựa chọn này không có trong danh sách.')->assertSeeHtml('aria-describedby="look-fonts-err"')
            ->set('fonts', 'lora')->assertHasNoErrors()->assertDontSeeHtml('look-fonts-err');
    });

    expect(fontPairStored())->toBe(['fonts' => 'bvp']);
})->with([
    'an unknown word' => ['comic'],
    'a list' => [['bvp']],
    'a number' => [1],
]);

it('does not write an untouched pair over a newer one saved from another tab', function (): void {
    fontPairStore(['fonts' => 'bvp']);

    fontPairOnPage(fontPairAdmin(), function ($page): void {
        // Already inside the site's transaction: another tab's save, past the page.
        SiteSetting::query()->where('group_name', 'theme')->where('key', 'tokens')->update(['value' => ['fonts' => 'lora']]);
        $page->set('density', 'airy')->call('save')->assertHasNoErrors();
    });

    expect(fontPairStored())->toEqualCanonicalizing(['fonts' => 'lora', 'density' => 'airy']);
});

it('is refused without settings.manage, and refuses an unknown name in the action', function (): void {
    $admin = fontPairAdmin();

    fontPairOnPage($admin, function ($page) use ($admin): void {
        expect(fn () => app(SetDensityMotion::class)->handle(null, null, null, 'comic'))->toThrow(SettingsChangeRejected::class);

        $admin->syncPermissions([]);
        $admin->syncRoles([]);
        app(TeamContext::class)->forget();
        $page->call('save')->assertForbidden();
        expect(fn () => app(SetDensityMotion::class)->handle(null, null, null, 'bvp'))->toThrow(AuthorizationException::class);
    });

    expect(fontPairStored())->toBeNull();
});

it('changes this website only', function (): void {
    fontPairStore(['fonts' => 'lora'], 2);

    fontPairOnPage(fontPairAdmin(), fn ($page) => $page->set('fonts', 'bvp')->call('save')->assertHasNoErrors());

    expect(fontPairStored(2))->toBe(['fonts' => 'lora'])
        ->and(fontPairStored())->toBe(['fonts' => 'bvp']);
});

it('draws the preview\'s name and titles in the draft pair\'s face', function (): void {
    $css = (string) file_get_contents(resource_path('css/admin-website-look.css'));

    foreach (ThemeResolver::FONT_PAIRS as $pair => ['family' => $family, 'file' => $file]) {
        expect($css)->toContain('src: url("/fonts/'.$file.'")')
            ->toMatch('~\[data-look-preview\]\[data-fonts="'.$pair.'"\] \{\s*--pv-head: "'.$family.'",~');
    }
    expect($css)->toMatch('~\.look-pv-logo,\s*\.look-pv-h,\s*\.look-pv-title \{\s*font-family: var\(--pv-head, inherit\);~')
        ->and(substr_count($css, 'var(--pv-head'))->toBe(1)
        // A character the face lacks is drawn as the site draws it, never in another serif.
        ->and(preg_match_all('~--pv-head: "[^"]+", Inter, sans-serif;~', $css))->toBe(count(ThemeResolver::FONT_PAIRS));
});

it('asks for the same code points in every copy of the heading faces\' range', function (): void {
    $ranges = [];
    foreach (['css/storefront.css', 'css/admin-website-look.css'] as $sheet) {
        preg_match_all('~url\("/fonts/heading-[\w-]+\.woff2"\)[^}]*?unicode-range:\s*([^;]+);~', (string) file_get_contents(resource_path($sheet)), $found);
        $ranges = [...$ranges, ...$found[1]];
    }
    preg_match('~^RANGES = \((.*?)^\)~ms', (string) file_get_contents(base_path('scripts/build-heading-fonts.py')), $script);
    preg_match_all('~"([^"]*)"~', $script[1] ?? '', $parts);
    $ranges[] = implode('', $parts[1]);

    expect($ranges)->toHaveCount(5)->and(array_unique($ranges))->toHaveCount(1);
});

it('gives the heading face to every heading-like title of the storefront stylesheets, or says why not', function (): void {
    $sheets = fontPairSheets();

    $followers = [];
    foreach ($sheets as $sheet => $rules) {
        foreach ($rules as ['selectors' => $selectors, 'body' => $body]) {
            if (str_contains($body, '--font-heading')) {
                expect($sheet)->toBe('storefront')->and(trim($body))->toBe('font-family: var(--font-heading, inherit);');
                $followers = [...$followers, ...$selectors];
            }
        }
    }
    expect($followers)->toContain('h1', 'h2', 'h3', 'h4', 'h5', 'h6')
        // Titles whose class name does not say they are one.
        ->toContain('.sf-search__cta-t b', '.sf-faq__q', '.category__item a', '.latest-posts__item a')
        ->toContain('.post-toc-phone__summary', '.sf-legal__link', '.sf-legal__sum', '.sf-legal__annex-n b', '.sf-legal__sheet-h b')
        // A menu-like label.
        ->not->toContain('.sf-qlinks__label')
        // The searched words stand out by weight alone there, and a heading file holds one weight.
        ->not->toContain('.sf-search__t')
        ->not->toContain('.sf-ssug__t');

    $markup = '';
    foreach ([...File::allFiles(base_path('themes/default')), ...File::allFiles(app_path('Modules/Theme/Rendering')), ...File::allFiles(resource_path('views/errors'))] as $file) {
        $markup .= $file->getContents();
    }
    // The class is only ever on a heading element (h1-h6, or a tag chosen among them).
    $heading = function (string $class) use ($markup): bool {
        preg_match_all('~<(\{\{ \$\w+ \}\}|[a-z][a-z0-9]*)\s[^<>]*?class="[^"]*(?<![\w-])'.preg_quote($class, '~').'(?![\w-])~', $markup, $tags);

        return $tags[1] !== [] && array_filter($tags[1], fn (string $tag): bool => preg_match('~\A(?:h[1-6]|\{\{ \$(?:sfLevel|level|heading|sfTitleTag|sfFactoryTag) \}\})\z~', $tag) !== 1) === [];
    };

    $styled = [];
    $titles = [];
    foreach ($sheets as $rules) {
        foreach ($rules as ['selectors' => $selectors]) {
            preg_match_all('~\.([a-zA-Z][\w-]*)~', implode(' ', $selectors), $classes);
            $styled += array_fill_keys($classes[1], true);
            preg_match_all('~\.([\w-]+?(?:__|-)(?:title|name|heading|h|h1|company|brand))(?![\w-])~', implode(' ', $selectors), $classes);
            foreach ($classes[1] as $class) {
                if (! str_contains($class, '--')) {
                    $titles[$class] = true;
                }
            }
        }
    }
    $headingClasses = array_values(array_filter(array_keys($styled), $heading));
    expect($headingClasses)->toContain('sf-card__title', 'hero__heading', 'sf-section-head__title');

    // A later `font` or `font-family` on a follower or a heading's class would take the face away again.
    $ends = [];
    foreach ([...$followers, ...array_map(fn (string $class): string => '.'.$class, $headingClasses)] as $selector) {
        // An element name must not be the tail of a longer word; a class may follow its element.
        $ends[] = (str_starts_with($selector, '.') ? '' : '(?<![\w.#-])').preg_quote($selector, '~');
    }
    $overridden = [];
    foreach ($sheets as $sheet => $rules) {
        foreach ($rules as ['selectors' => $selectors, 'body' => $body]) {
            if (str_contains($body, '--font-heading') || preg_match('~(?<![\w-])font(?:-family)?\s*:~', $body) !== 1) {
                continue;
            }
            foreach ($selectors as $selector) {
                if (preg_match('~(?:'.implode('|', $ends).')(?::[\w-]+(?:\([^)]*\))?)*\z~', $selector) === 1) {
                    $overridden[] = $sheet.' '.$selector;
                }
            }
        }
    }
    // The language panel's title in the phone menu is an h2 that keeps the body face, as menus do.
    expect($overridden)->toBe(['storefront .sf-lang-sub__t'])
        ->and((string) file_get_contents(resource_path('css/storefront.css')))
        ->toMatch('~\.sf-lang-sub__t \{[^}]*font-family: var\(--font-body\);~');

    $exceptions = [
        'sf-bar__brand' => 'holds the logo picture',
        'site-header__brand' => 'holds the logo picture (the plain 404 writes a name there and prints no site variables)',
        'sf-footer__company' => 'the band around the legal name\'s heading',
        'sf-lang-h' => 'a button',
        'sf-lang-sub__h' => 'the row around the back button and the heading',
        'sf-legal__sheet-h' => 'the row around the sheet\'s title and close button',
        'sf-bmap__tab-name' => 'the words of a tab button',
        'sf-cookie-dlg__name' => 'the label of a switch',
        'lead-form__row-name' => 'the name of a chosen file',
        'sf-quote__name' => 'the signature under a quote',
        'sf-factory__name' => 'the company line under a factory\'s heading',
        'sf-trl__name' => 'the platform\'s name inside a line of text',
        'partners__name' => 'stands in for a partner\'s logo',
        'sf-hc__title' => 'the words on the list beside the slider, a menu: the body face, as menus do',
        'sf-hc__name' => 'the row\'s own name at the top of its panel in that menu, a link when it has a page',
    ];

    $missed = [];
    $needed = [];
    foreach (array_keys($titles) as $class) {
        if (in_array('.'.$class, $followers, true) || $heading($class)) {
            continue;
        }
        if (isset($exceptions[$class])) {
            $needed[$class] = true;

            continue;
        }
        $missed[] = $class;
    }

    expect(count($titles))->toBeGreaterThan(50)
        ->and($missed)->toBe([])
        // An exception nothing needs any more is removed from the list.
        ->and(array_keys(array_diff_key($exceptions, $needed)))->toBe([]);
});
