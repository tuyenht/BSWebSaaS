<?php

use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Theming\BrandPalette;
use App\Modules\Theme\Theming\ReadableColor;
use App\Modules\Theme\Theming\StorefrontSettings;
use App\Modules\Theme\Theming\ThemeResolver;
use Tests\Fixtures\StorefrontCss;

beforeEach(fn () => seedTenancy());

it('returns the six safe defaults when a site has no theme setting', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        expect(app(ThemeResolver::class)->tokens())->toBe([
            'primary' => '#3b82f6',
            'surface' => '#ffffff',
            'font' => 'Inter, Inter-Fallback, system-ui, sans-serif',
            'ink' => '#111111',
            'body' => '#333333',
        ]);
    });
});

it('overrides only the keys a site actually customized', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create([
            'group_name' => 'theme',
            'key' => 'tokens',
            'value' => ['primary' => '#f59e0b', 'ink' => '#0f172a'],
        ]);

        $tokens = app(ThemeResolver::class)->tokens();

        expect($tokens['primary'])->toBe('#f59e0b')
            ->and($tokens['ink'])->toBe('#0f172a')
            // Untouched keys keep the default — a partial override is not a reset.
            ->and($tokens['surface'])->toBe('#ffffff')
            ->and($tokens['body'])->toBe('#333333');
    });
});

it('drops a token value that could break out of the CSS custom property', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create([
            'group_name' => 'theme',
            'key' => 'tokens',
            // `}` would close the :root block; the rest would land as raw CSS/JS.
            'value' => ['primary' => '#fff;}body{background:url(javascript:alert(1))'],
        ]);

        expect(app(ThemeResolver::class)->tokens()['primary'])->toBe('#3b82f6');
    });
});

it('drops a token key that is not a plain CSS custom property name', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create([
            'group_name' => 'theme',
            'key' => 'tokens',
            'value' => ['primary; --evil' => '#000000'],
        ]);

        expect(app(ThemeResolver::class)->tokens())->toHaveKey('primary', '#3b82f6')
            ->not->toHaveKey('primary; --evil');
    });
});

it('falls back to safe defaults with no site context at all', function (): void {
    expect(app(ThemeResolver::class)->tokens())->toBe([
        'primary' => '#3b82f6',
        'surface' => '#ffffff',
        'font' => 'Inter, Inter-Fallback, system-ui, sans-serif',
        'ink' => '#111111',
        'body' => '#333333',
    ]);
});

it('prints the seeds plus a brand text color that stays readable on the surface', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create([
            'group_name' => 'theme',
            'key' => 'tokens',
            // A light brand, and an attempt to pin the derived role from settings.
            'value' => ['primary' => '#f59e0b', 'primary-text' => '#f59e0b'],
        ]);

        $variables = app(ThemeResolver::class)->cssVariables();

        expect($variables['primary'])->toBe('#f59e0b') // fills and borders keep the brand as chosen
            ->and($variables['primary-text'])->not->toBe('#f59e0b') // the role is always derived
            ->and(ReadableColor::ratio($variables['primary-text'], $variables['surface']))
            ->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
});

it('keeps the brand text color readable on the page background too, where breadcrumb and contact details sit', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create([
            'group_name' => 'theme',
            'key' => 'tokens',
            'value' => ['primary' => '#f59e0b', 'ink' => '#0f172a'],
        ]);

        $variables = app(ThemeResolver::class)->cssVariables();
        $page = (string) ReadableColor::mix($variables['surface'], $variables['ink'], ThemeResolver::PAGE_SURFACE_SHARE);

        expect($page)->toBe('#f8f8f9')
            ->and(ReadableColor::ratio($variables['primary-text'], $variables['surface']))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT)
            ->and(ReadableColor::ratio($variables['primary-text'], $page))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
});

it('lifts a dark brand to read as text on the dark ink surface (footer, hero, sub-menu)', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        // A dark brand: its own primary fails on the dark ink, so primary-on-ink must lighten it.
        SiteSetting::query()->create([
            'group_name' => 'theme',
            'key' => 'tokens',
            'value' => ['primary' => '#1e3a5f', 'ink' => '#0f172a'],
        ]);

        $variables = app(ThemeResolver::class)->cssVariables();

        expect(ReadableColor::ratio($variables['primary'], $variables['ink']))->toBeLessThan(ReadableColor::AA_NORMAL_TEXT)
            ->and($variables['primary-on-ink'])->not->toBe($variables['primary'])
            ->and(ReadableColor::ratio($variables['primary-on-ink'], $variables['ink']))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
});

it('keeps brand text readable on the footer card as well as on the ink (factory area, chip, map hover)', function (): void {
    // The default blue reads 5.1:1 on the ink but 3.7:1 on the raised card (88% ink + white) the
    // factory cards are drawn on; axe flagged the card's map button in its hover color.
    $default = app(Tenancy::class)->enter(1, fn (): array => app(ThemeResolver::class)->cssVariables());
    $card = ReadableColor::mix($default['ink'], '#ffffff', 0.88);

    expect($card)->not->toBeNull()
        ->and(ReadableColor::ratio($default['primary'], (string) $card))->toBeLessThan(ReadableColor::AA_NORMAL_TEXT)
        ->and(ReadableColor::ratio($default['color-primary-on-dark'], (string) $card))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT)
        ->and(ReadableColor::ratio($default['color-primary-on-dark'], $default['ink']))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);

    // A site's own card color is the one measured; a value that is not a hex color is left out.
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create([
            'group_name' => 'theme',
            'key' => 'tokens',
            'value' => ['primary' => '#2563eb', 'ink' => '#0f172a', 'color-dark-raised' => '#334155'],
        ]);
    });
    $own = app(Tenancy::class)->enter(1, fn (): array => app(ThemeResolver::class)->cssVariables());
    expect(ReadableColor::ratio($own['color-primary-on-dark'], '#334155'))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);

    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->where('group_name', 'theme')->where('key', 'tokens')->firstOrFail()
            ->update(['value' => ['primary' => '#2563eb', 'ink' => '#0f172a', 'color-dark-raised' => 'var(--x)']]);
    });
    $unreadable = app(Tenancy::class)->enter(1, fn (): array => app(ThemeResolver::class)->cssVariables());
    expect($unreadable['color-primary-on-dark'])->toBe(ReadableColor::onAll('#2563eb', ['#0f172a']) ?? $unreadable['surface']);
});

it('draws brand text on the dark footer in the color derived for it, never the raw brand', function (): void {
    $css = (string) file_get_contents(resource_path('css/storefront.css'));

    foreach (['.sf-footer__heading a:hover', '.sf-factory__map:focus-visible', '.sf-factory__chip', '.sf-factory__area', '.sf-footer__bottom a:hover strong'] as $selector) {
        $start = strpos($css, $selector.' {');
        expect($start)->not->toBeFalse();
        $rule = substr($css, (int) $start, (int) strpos($css, '}', (int) $start) - (int) $start);
        expect($rule)->toContain('color: var(--color-primary-on-dark);')
            ->and($rule)->not->toMatch('/(?<!-)color: var\(--color-primary\);/');
    }
    expect($css)->toContain('background: var(--color-dark-line, var(--color-dark));');
});

it('draws brand text and icons on dark grounds in the color derived for them, not the painted fill', function (string $sheet, string $selector): void {
    expect(stylesheetRule($sheet, $selector))->toContain('color: var(--color-primary-on-dark);');
})->with([
    'footer link, hovered or focused' => ['storefront', '.site-footer__link:focus-visible'],
    'top bar icon' => ['storefront', '.sf-topbar__item .sf-icon'],
    'top bar link, hovered or focused' => ['storefront', '.sf-topbar__link:focus-visible'],
    'footer fact icon' => ['storefront', '.sf-footer__fact .sf-icon'],
    'factory icon' => ['storefront', '.sf-factory__icon'],
    'project card title on a dark band' => ['sf-cards', '.sf-band--dark .sf-card--project .sf-card__title'],
]);

it('puts brand text and icons only on dark grounds they read 4.5:1 on, a line colour of the site included', function (string $selector, string $primary, ?string $line): void {
    // Without a line colour of the site the ground is the dark fill itself: the 75% line mix is lighter than what the role is fitted on.
    expect(stylesheetRule('storefront', $selector))->toContain('background: var(--color-dark-line, var(--color-dark));')
        ->toContain('color: var(--color-primary-on-dark');

    app(Tenancy::class)->enter(1, function () use ($primary, $line): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => array_filter(['primary' => $primary, 'color-dark-line' => $line])]);
        $v = app(ThemeResolver::class)->cssVariables();

        expect(ReadableColor::ratio($v['color-primary-on-dark'], $line ?? $v['color-dark']))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
})->with([
    'factory icon' => ['.sf-factory__icon'],
    'factory chip' => ['.sf-factory__chip'],
    'sub-menu line, hovered or current' => [':where(.sf-nav--desk) .sf-nav__sublink[aria-current="page"]'],
])->with(['#3b82f6', '#16a34a', '#ec4899', '#2050a0'])->with(['no line colour' => [null], 'a line colour of the site' => ['#334155']]);

it('puts the number over a photo on the whole dark fill, whatever the photo shows', function (string $selector): void {
    expect(stylesheetRule('sf-lists', $selector))->toContain('background: var(--color-dark);')
        ->toContain('color: var(--color-primary-on-dark');
})->with(['alternating rows' => ['.sf-zigzag__no'], 'capability list' => ['.sf-cap__no']]);

it('leaves a line colour out when no brand shade reads on it and on the dark fills alike', function (?string $line): void {
    app(Tenancy::class)->enter(1, function () use ($line): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => array_filter(['primary' => '#3b82f6', 'color-dark-line' => $line])]);

        expect(app(ThemeResolver::class)->cssVariables()['color-primary-on-dark'])->toBe('#5895f7');
    });
})->with(['none set' => [null], 'a middle grey' => ['#94a3b8'], 'not a hex colour' => ['var(--x)']]);

it('gives the outline button of a plan its own dark text with the pale hover fill, on a dark band too', function (string $primary): void {
    $rule = stylesheetRule('sf-blocks', '.sf-plan__cta.sf-plan__cta--outline:hover');
    preg_match('~background: color-mix\(in srgb, var\(--color-primary\) (\d+)%, transparent\);~', $rule, $tint);
    expect($tint)->not->toBe([])
        ->and($rule)->toContain(' color: var(--color-text-strong);');

    $v = buttonVariables($primary);
    $ground = (string) ReadableColor::mix($v['color-primary'], $v['color-surface'], (int) $tint[1] / 100);
    expect(ReadableColor::ratio($v['color-text-strong'], $ground))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
})->with(['#3b82f6', '#16a34a', '#ea580c', '#ec4899', '#2050a0']);

it('draws the mark of a page band in the text colour of its disc', function (): void {
    expect(stylesheetRule('storefront', '.page-band__mark .icon'))->toContain('color: inherit;')
        ->and(stylesheetRule('storefront', '.page-band__mark'))->toContain('color: var(--color-on-primary);');
});

it('never washes a brand fill out with white or black in the stylesheet: a hover takes the fitted role', function (): void {
    $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) StorefrontCss::all());

    // A faint tint (under half brand) carries dark text; a mix that is mostly brand is a fill under white.
    preg_match_all('~background(?:-color)?:\s*color-mix\(in srgb, var\(--color-primary\) (?:[5-9]\d)%, (?:white|black|#fff|#000)\)~', $css, $washed);

    expect($washed[0])->toBe([])
        ->and(stylesheetRule('sf-post', '.slot-consult__button:hover'))->toContain('background: var(--color-primary-hover, var(--color-primary));');
});

it('keeps small brand words on a brand tint at 4.5:1, whatever the brand and the body colour', function (string $sheet, string $selector, string $grounded, string $primary): void {
    preg_match('~color-mix\(in srgb, var\(--color-primary-text\) (\d+)%, var\(--color-text-strong\)\)~', stylesheetRule($sheet, $selector), $mix);
    preg_match('~background: color-mix\(in srgb, var\(--color-primary\) (\d+)%, var\(--color-surface\)\);~', stylesheetRule($sheet, $grounded), $tint);
    expect($mix)->not->toBe([])->and($tint)->not->toBe([]);

    app(Tenancy::class)->enter(1, function () use ($primary, $tint, $mix): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['primary' => $primary, 'body' => '#64748b']]);
        $v = app(ThemeResolver::class)->cssVariables();

        $text = ReadableColor::mix($v['color-primary-text'], $v['color-text-strong'], (int) $mix[1] / 100);
        $ground = ReadableColor::mix($v['color-primary'], $v['color-surface'], (int) $tint[1] / 100);

        expect(ReadableColor::ratio((string) $text, (string) $ground))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
})->with([
    "a quote's initial" => ['sf-blocks', '.sf-quote__avatar--initial', '.sf-member__photo--initial'],
    'a dragged-over file field' => ['sf-form', '.lead-form__pick--over :is(.lead-form__drop strong, .lead-form__swap)', '.lead-form__pick--over :is(.lead-form__drop, .lead-form__chosen)'],
    "a card's accented fact" => ['sf-cards', '.sf-card__fact--accent', '.sf-card__fact--accent'],
])->with(['#3b82f6', '#387a68', '#df001d']);

it('leaves a light brand unchanged on the ink surface', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create([
            'group_name' => 'theme',
            'key' => 'tokens',
            'value' => ['primary' => '#f59e0b', 'ink' => '#0f172a'],
        ]);

        $variables = app(ThemeResolver::class)->cssVariables();

        // Amber already clears 4.5 on the dark ink, so on-ink stays the seed.
        expect($variables['primary-on-ink'])->toBe('#f59e0b')
            ->and(ReadableColor::ratio($variables['primary-on-ink'], $variables['ink']))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
});

it('measures the page background the storefront stylesheet actually paints', function (): void {
    $share = (int) round(ThemeResolver::PAGE_SURFACE_SHARE * 100);

    expect((string) StorefrontCss::all())
        ->toMatch("/body \\{[^}]*background: var\\(--page, color-mix\\(in srgb, var\\(--color-surface\\) {$share}%, var\\(--color-dark\\)\\)\\);/");
});

it('measures the brand text against the site’s own page colour when it sets one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create([
            'group_name' => 'theme',
            'key' => 'tokens',
            'value' => ['primary' => '#f59e0b', 'ink' => '#0f172a', 'page' => '#e2e8f0'],
        ]);

        $variables = app(ThemeResolver::class)->cssVariables();

        expect($variables['page'])->toBe('#e2e8f0')
            ->and(ReadableColor::ratio($variables['primary-text'], '#e2e8f0'))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT)
            ->and(ReadableColor::ratio($variables['primary-text'], $variables['surface']))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
});

it('makes brand text readable on the tinted band too, as a side box\'s current category needs', function (array $tokens, string $tint): void {
    app(Tenancy::class)->enter(1, function () use ($tokens, $tint): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => $tokens]);

        $variables = app(ThemeResolver::class)->cssVariables();
        $tint = $tint !== '' ? $tint : (string) ReadableColor::mix($variables['surface'], $variables['ink'], ThemeResolver::TINT_SURFACE_SHARE);

        $page = $variables['page'] ?? (string) ReadableColor::mix($variables['surface'], $variables['ink'], ThemeResolver::PAGE_SURFACE_SHARE);
        foreach ([$variables['surface'], $page, $tint] as $background) {
            expect(ReadableColor::ratio($variables['color-primary-text'], $background))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
        }
        expect($variables['primary-text'])->toBe($variables['color-primary-text']);
    });
})->with([
    // An Vinh's tokens: the amber brand read 4.21:1 on the derived tint (#f1f1f2) as #9f6707 (PageSpeed 97, 08/12)
    'an amber brand on a light page, as on An Vinh' => [['primary' => '#f59e0b', 'ink' => '#0f172a', 'page' => '#f8fafc'], ''],
    'the default blue brand' => [['primary' => '#3b82f6'], ''],
    'a tint the site set itself' => [['primary' => '#f59e0b', 'ink' => '#0f172a', 'color-surface-tint' => '#e2e8f0'], '#e2e8f0'],
]);

it('keeps brand text off a tint it cannot read, rather than failing', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => ['primary' => '#f59e0b', 'color-surface-tint' => 'whitesmoke']]);

        $variables = app(ThemeResolver::class)->cssVariables();

        expect($variables['primary-text'])->toMatch('/^#[0-9a-f]{6}$/')
            ->and(ReadableColor::ratio($variables['primary-text'], $variables['surface']))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
});

it('prints exactly the same variables as before for a site with no settings', function (): void {
    $variables = app(Tenancy::class)->enter(1, fn (): array => app(ThemeResolver::class)->cssVariables());

    $expected = [
        'primary' => '#3b82f6', 'surface' => '#ffffff', 'font' => 'Inter, Inter-Fallback, system-ui, sans-serif',
        'ink' => '#111111', 'body' => '#333333', 'primary-text' => '#2f68c5', 'primary-on-ink' => '#5895f7',
        'color-primary' => '#2b72e5', 'color-on-primary' => '#ffffff', 'color-primary-hover' => '#2561c3', 'color-primary-text' => '#2f68c5',
        'color-primary-on-dark' => '#5895f7', 'color-surface' => '#ffffff', 'color-text' => '#333333', 'color-text-secondary' => '#5c5c5c',
        'color-text-strong' => '#111111', 'color-dark' => '#111111', 'font-body' => 'Inter, Inter-Fallback, system-ui, sans-serif',
    ];
    $palette = ['50' => '#f0f6ff', '100' => '#deebff', '200' => '#c4dbff', '300' => '#9cc2ff', '400' => '#659fff',
        '500' => '#3b82f6', '600' => '#226adb', '700' => '#1b5abd', '800' => '#12499e', '900' => '#103e86'];
    foreach ($palette as $step => $color) {
        $expected["brand-{$step}"] = $color;
        $expected["color-brand-{$step}"] = $color;
    }
    $expected += [
        'space-unit' => '1', 'space-s' => '8px', 'space-m' => '16px', 'space-l' => '32px', 'space-xl' => '64px',
        'radius-soft' => '16px', 'radius-round' => '9999px',
        'shadow-soft' => '0 16px 36px -18px color-mix(in srgb, var(--color-dark) 35%, transparent)',
        'shadow-medium' => '0 6px 16px color-mix(in srgb, var(--color-dark) 16%, transparent)',
        'gradient-1' => 'linear-gradient(135deg, var(--color-primary), color-mix(in srgb, var(--color-primary) 55%, var(--color-dark)))',
        'gradient-2' => 'linear-gradient(135deg, var(--color-primary), color-mix(in srgb, var(--color-primary) 55%, white))',
        'gradient-3' => 'linear-gradient(135deg, var(--color-dark), var(--color-primary))',
        'motion-duration' => '250ms', 'motion-distance' => '24px',
        'sch-soft-bg' => '#f0f6ff', 'sch-soft-head' => '#111111', 'sch-soft-body' => '#333333', 'sch-soft-link' => '#2f68c5',
        'sch-soft-pri-bg' => '#2b72e5', 'sch-soft-pri-fg' => '#ffffff', 'sch-soft-sec-fg' => '#111111', 'sch-soft-pri-hover' => '#2561c3',
        'sch-brand-bg' => '#2b72e5', 'sch-brand-head' => '#ffffff', 'sch-brand-body' => '#ffffff', 'sch-brand-link' => '#ffffff',
        'sch-brand-pri-bg' => '#ffffff', 'sch-brand-pri-fg' => '#296cda', 'sch-brand-sec-fg' => '#ffffff', 'sch-brand-pri-hover' => '#f7f7f7',
        'sch-dark-bg' => '#111111', 'sch-dark-head' => '#ffffff', 'sch-dark-body' => '#cbcbcb', 'sch-dark-link' => '#3b82f6',
        'sch-dark-pri-bg' => '#2b72e5', 'sch-dark-pri-fg' => '#ffffff', 'sch-dark-sec-fg' => '#ffffff', 'sch-dark-pri-hover' => '#2561c3',
    ];

    expect($variables)->toBe($expected);
});

it('accepts the optional size and dark-scale tokens but not one that breaks out of its value', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create([
            'group_name' => 'theme',
            'key' => 'tokens',
            'value' => ['text-base' => '1.0625rem', 'color-dark-raised' => '#1e293b', 'color-on-dark' => '17px;}'],
        ]);

        $tokens = app(ThemeResolver::class)->tokens();

        expect($tokens['text-base'])->toBe('1.0625rem')
            ->and($tokens['color-dark-raised'])->toBe('#1e293b')
            ->and($tokens)->not->toHaveKey('color-on-dark');
    });
});

it('falls back to the ink color when the brand seed is not a hex color', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['primary' => 'rebeccapurple']]);

        expect(app(ThemeResolver::class)->cssVariables()['primary-text'])->toBe('var(--ink)');
    });
});

it('prints the ten-step brand palette derived from the brand seed, never read from settings', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['primary' => '#f59e0b', 'brand-500' => '#000000']]);

        $variables = app(ThemeResolver::class)->cssVariables();

        foreach ([50, 100, 200, 300, 400, 500, 600, 700, 800, 900] as $step) {
            expect($variables)->toHaveKey("brand-{$step}")
                ->and($variables["brand-{$step}"])->toBe(BrandPalette::from('#f59e0b')[$step]);
        }
        expect($variables['brand-500'])->not->toBe('#000000');
    });
});

it('prints no brand palette when the brand seed is not a hex color', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['primary' => 'rebeccapurple']]);

        expect(array_filter(array_keys(app(ThemeResolver::class)->cssVariables()), fn (string $key): bool => str_starts_with($key, 'brand-') || str_starts_with($key, 'color-brand-')))->toBe([]);
    });
});

// The same fixture holds scripts/contrast-check.mjs to these values (tests/js/storefront-contrast-table.test.mjs).
it('prints for the contrast table’s sample brands the roles the table shows', function (): void {
    $samples = json_decode((string) file_get_contents(base_path('tests/fixtures/storefront-brand-roles.json')), true, flags: JSON_THROW_ON_ERROR);

    foreach ($samples as $sample) {
        $v = app(Tenancy::class)->enter(1, function () use ($sample): array {
            SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => array_intersect_key($sample, array_flip(['primary', 'ink', 'body']))]);
            app(StorefrontSettings::class)->forget();

            return app(ThemeResolver::class)->cssVariables();
        });

        expect([$v['color-primary-text'], $v['color-primary-on-dark'], $v['color-on-primary'], $v['color-primary']])
            ->toBe([$sample['text'], $sample['onDark'], $sample['onPrimary'], $sample['fill']], $sample['primary']);
    }
});

/*
 * docs/notes/design-tokens.md §7: during the rename the storefront prints the standard names AND
 * the old ones storefront.css still reads, each pair with the very same value.
 */
dataset('brand seeds', [
    'the defaults' => [[]],
    'a light brand on a dark ink' => [['primary' => '#f59e0b', 'ink' => '#0f172a', 'body' => '#334155']],
    'a dark brand' => [['primary' => '#1e3a5f', 'surface' => '#fafafa']],
]);

it('prints every standard token name next to its old name, with the same value', function (array $seeds): void {
    app(Tenancy::class)->enter(1, function () use ($seeds): void {
        if ($seeds !== []) {
            SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => $seeds]);
        }

        $variables = app(ThemeResolver::class)->cssVariables();

        // the painted fill is the brand itself, or the brand deepened under white (brandFill)
        expect($variables['color-primary'])->toBe(ReadableColor::ratio('#ffffff', $variables['primary']) >= 3.0 ? ReadableColor::underWhite($variables['primary']) : $variables['primary'])
            ->and($variables['color-primary-text'])->toBe($variables['primary-text'])
            ->and($variables['color-primary-on-dark'])->toBe($variables['primary-on-ink'])
            ->and($variables['color-surface'])->toBe($variables['surface'])
            ->and($variables['color-text'])->toBe($variables['body'])
            ->and($variables['color-dark'])->toBe($variables['ink'])
            ->and($variables['color-text-strong'])->toBe($variables['ink'])
            ->and($variables['font-body'])->toBe($variables['font']);

        foreach ([50, 100, 200, 300, 400, 500, 600, 700, 800, 900] as $step) {
            expect($variables["color-brand-{$step}"])->toBe($variables["brand-{$step}"]);
        }
    });
})->with('brand seeds');

it('puts white on a brand fill where white reads 3:1, else a dark shade of the brand hue on the fill as chosen', function (string $primary, ?string $expected, string $painted): void {
    app(Tenancy::class)->enter(1, function () use ($primary, $expected, $painted): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['primary' => $primary, 'ink' => '#111111']]);

        $variables = app(ThemeResolver::class)->cssVariables();

        expect($variables['color-on-primary'])->when($expected !== null, fn ($e) => $e->toBe($expected))
            ->and($variables['primary'])->toBe($primary)
            ->and($variables['color-primary'])->toBe($painted)
            ->and(ReadableColor::ratio($variables['color-on-primary'], $painted))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
})->with([
    'the default blue, where white reads 3.7:1, is deepened under white' => ['#3b82f6', '#ffffff', '#2b72e5'],
    'an amber brand takes a deep brown' => ['#f59e0b', null, '#f59e0b'],
    'a dark blue brand takes white' => ['#1e3a8a', '#ffffff', '#1e3a8a'],
    'a navy brand takes white' => ['#1e3a5f', '#ffffff', '#1e3a5f'],
    'a mid-tone grey brand is deepened under white' => ['#7a7a7a', '#ffffff', '#767676'],
]);

it('derives the standard names even when settings try to pin them', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => [
            'primary' => '#f59e0b',
            'color-primary-text' => '#f59e0b',
            'color-on-primary' => '#ffffff',
            'color-brand-500' => '#000000',
        ]]);

        $variables = app(ThemeResolver::class)->cssVariables();

        expect($variables['color-primary-text'])->toBe($variables['primary-text'])->not->toBe('#f59e0b')
            ->and($variables['color-on-primary'])->toBe('#452c03')
            ->and($variables['color-brand-500'])->toBe(BrandPalette::from('#f59e0b')[500]);
    });
});

it('falls back to the ink and surface colours themselves when the brand seed is not a hex color', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['primary' => 'rebeccapurple', 'ink' => '#0f172a']]);

        $variables = app(ThemeResolver::class)->cssVariables();

        // The old names keep var(--ink) / var(--surface); the new ones carry the same colour without
        // pointing back at an old name.
        expect($variables['primary-text'])->toBe('var(--ink)')
            ->and($variables['color-primary-text'])->toBe('#0f172a')
            ->and($variables['primary-on-ink'])->toBe('var(--surface)')
            ->and($variables['color-primary-on-dark'])->toBe('#ffffff')
            ->and($variables['color-on-primary'])->toBe('#0f172a');
    });
});

it('reads only roles in the storefront stylesheet, never a seed', function (): void {
    $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) StorefrontCss::all());

    expect(preg_match_all('/var\(--(?:primary|primary-text|primary-on-ink|ink|body|surface|font)[,)]/', $css, $seeds))->toBe(0, implode(', ', $seeds[0]));
});

it('rounds every spacing step to the 4px grid at each density', function (string $density, array $expected, string $unit): void {
    app(Tenancy::class)->enter(1, function () use ($density, $expected, $unit): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['density' => $density]]);

        $variables = app(ThemeResolver::class)->cssVariables();

        expect($variables['space-unit'])->toBe($unit);
        foreach ($expected as $step => $px) {
            expect($variables["space-{$step}"])->toBe("{$px}px")
                ->and($px % ThemeResolver::SPACE_GRID)->toBe(0);
        }
    });
})->with([
    'compact' => ['compact', ['s' => 8, 'm' => 12, 'l' => 28, 'xl' => 56], '0.85'],
    'normal' => ['normal', ['s' => 8, 'm' => 16, 'l' => 32, 'xl' => 64], '1'],
    'airy' => ['airy', ['s' => 8, 'm' => 20, 'l' => 40, 'xl' => 76], '1.2'],
    'an unknown value means normal' => ['huge', ['s' => 8, 'm' => 16, 'l' => 32, 'xl' => 64], '1'],
]);

it('derives the scales even when settings try to pin them, and keeps motion within 250ms', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['space-m' => '99px', 'motion-duration' => '2s']]);

        $variables = app(ThemeResolver::class)->cssVariables();

        expect($variables['space-m'])->toBe('16px')
            ->and($variables['motion-duration'])->toBe('250ms');
    });
});

it('derives a deep shade of the brand hue for text on a light brand, readable on it and under its hover fill', function (string $primary, float $hue): void {
    app(Tenancy::class)->enter(1, function () use ($primary, $hue): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['primary' => $primary, 'ink' => '#111111']]);

        $variables = app(ThemeResolver::class)->cssVariables();
        $text = $variables['color-on-primary'];
        [$r, $g, $b] = array_map('hexdec', str_split(ltrim($text, '#'), 2));
        $max = max($r, $g, $b);
        $delta = $max - min($r, $g, $b);
        $shadeHue = fmod(60 * ($max === $r ? ($g - $b) / $delta : ($max === $g ? ($b - $r) / $delta + 2 : ($r - $g) / $delta + 4)) + 360, 360);

        expect($text)->not->toBe('#ffffff')->not->toBe('#111111')
            ->and($shadeHue)->toBeGreaterThan($hue - 12)->toBeLessThan($hue + 12)
            ->and(ReadableColor::ratio($text, $primary))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT)
            ->and(ReadableColor::ratio($text, $variables['color-primary-hover']))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
})->with([
    'amber' => ['#f59e0b', 38.0],
    'sky blue' => ['#0ea5e9', 199.0],
    'a mid green' => ['#22c55e', 142.0],
]);

it('keeps white on a dark brand and its hover fill still reads', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['primary' => '#1e3a8a', 'ink' => '#111111']]);

        $variables = app(ThemeResolver::class)->cssVariables();

        expect($variables['color-on-primary'])->toBe('#ffffff')
            ->and(ReadableColor::ratio($variables['color-on-primary'], $variables['color-primary-hover']))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
});

it('makes secondary text readable on the surface, the page and the tinted band, whatever the body color', function (string $body): void {
    app(Tenancy::class)->enter(1, function () use ($body): void {
        SiteSetting::query()->updateOrCreate(
            ['group_name' => 'theme', 'key' => 'tokens'],
            ['value' => ['primary' => '#f59e0b', 'ink' => '#0f172a', 'body' => $body]],
        );

        $variables = app(ThemeResolver::class)->cssVariables();
        $page = (string) ReadableColor::mix($variables['surface'], $variables['ink'], ThemeResolver::PAGE_SURFACE_SHARE);
        $tint = (string) ReadableColor::mix($variables['surface'], $variables['ink'], ThemeResolver::TINT_SURFACE_SHARE);
        $secondary = $variables['color-text-secondary'];

        foreach ([$variables['surface'], $page, $tint, '#f8fafc'] as $background) {
            expect(ReadableColor::ratio($secondary, $background))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
        }
        // Still a step lighter than body copy where the body color leaves room for one.
        expect($secondary)->not->toBe($variables['body']);
    });
})->with([
    'a light body color, as on An Vinh (lightened a fifth it reads 4.3:1 on the page)' => ['#4b5563'],
    'the default body color' => ['#333333'],
    'a dark slate body color' => ['#334155'],
]);

it('paints no secondary text by lightening the body color in the stylesheet', function (): void {
    $css = dirname(__DIR__, 3).'/resources/css';
    foreach ([$css.'/storefront.css', ...glob($css.'/sf-*.css') ?: []] as $file) {
        foreach (preg_split('/\R/', (string) file_get_contents($file)) ?: [] as $number => $line) {
            if (preg_match('/^\s*color:/', $line) === 1) {
                expect($line)->not->toMatch('/color-mix\(in srgb, var\(--color-text\) \d+%, white\)/', basename($file).':'.($number + 1));
            }
        }
    }
});

it('reads secondary text against a tint the site set itself', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->updateOrCreate(
            ['group_name' => 'theme', 'key' => 'tokens'],
            ['value' => ['ink' => '#0f172a', 'body' => '#4b5563', 'color-surface-tint' => '#e2e8f0', 'color-text-secondary' => '#eeeeee']],
        );
        $variables = app(ThemeResolver::class)->cssVariables();

        // A stored value never wins over the derived one.
        expect($variables['color-text-secondary'])->not->toBe('#eeeeee')
            ->and(ReadableColor::ratio($variables['color-text-secondary'], '#e2e8f0'))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
});

it('falls back to the body color when it cannot read the body color it would lighten', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => ['body' => 'slategray']]);

        expect(app(ThemeResolver::class)->cssVariables()['color-text-secondary'])->toBe('slategray');
    });
});

it('reads secondary text on a form field even when the site paints its page and tint lighter than the field', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->updateOrCreate(
            ['group_name' => 'theme', 'key' => 'tokens'],
            ['value' => ['ink' => '#0f172a', 'body' => '#4b5563', 'page' => '#ffffff', 'color-surface-tint' => '#ffffff']],
        );
        $variables = app(ThemeResolver::class)->cssVariables();
        $field = (string) ReadableColor::mix($variables['surface'], '#0f172a', 0.97);

        expect(ReadableColor::ratio($variables['color-text-secondary'], $field))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
});

it('keeps the exact amber on the soft set button, whose text reads 4.5:1 (a labelled button needs no 3:1 on the band)', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['primary' => '#f59e0b', 'ink' => '#111111']]);

        $variables = app(ThemeResolver::class)->cssVariables();

        expect($variables['sch-soft-pri-bg'])->toBe('#f59e0b')
            ->and($variables['sch-soft-pri-fg'])->toBe('#111111')
            ->and(ReadableColor::ratio($variables['sch-soft-pri-fg'], $variables['sch-soft-pri-bg']))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
});

it('still shifts a mid-tone brand on the soft set button when neither white nor the ink reaches 4.5:1 on it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $primary = '#d9480f';
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['primary' => $primary, 'ink' => '#111111']]);

        $variables = app(ThemeResolver::class)->cssVariables();

        expect(ReadableColor::ratio('#ffffff', $primary))->toBeLessThan(ReadableColor::AA_NORMAL_TEXT)
            ->and(ReadableColor::ratio('#111111', $primary))->toBeLessThan(ReadableColor::AA_NORMAL_TEXT)
            ->and($variables['sch-soft-pri-bg'])->not->toBe($primary)
            ->and(ReadableColor::ratio($variables['sch-soft-pri-fg'], $variables['sch-soft-pri-bg']))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
    });
});

it('reads the main button text at 4.5:1 on its fill in every colour set, whatever the brand', function (string $primary): void {
    app(Tenancy::class)->enter(1, function () use ($primary): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['primary' => $primary, 'ink' => '#111111']]);

        $variables = app(ThemeResolver::class)->cssVariables();

        foreach (['soft', 'brand', 'dark'] as $set) {
            expect(ReadableColor::ratio($variables["sch-{$set}-pri-fg"], $variables["sch-{$set}-pri-bg"]))
                ->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT, "set {$set}, brand {$primary}");
        }
    });
})->with(['#2050a0', '#facc15', '#16a34a', '#e11d48', '#7dd3fc', '#f59e0b']);

it('gives the variables of another brand colour without storing it, and leaves its own as they were', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['primary' => '#d1242a', 'ink' => '#0f172a']]);
        $theme = app(ThemeResolver::class);
        $own = $theme->cssVariables();

        $other = $theme->cssVariablesFor('#f59e0b');

        expect($other['primary'])->toBe('#f59e0b')
            ->and($other['ink'])->toBe('#0f172a')
            ->and($other['brand-500'])->not->toBe($own['brand-500'])
            ->and($theme->cssVariablesFor('#d1242a'))->toBe($own)
            ->and($theme->cssVariables())->toBe($own)
            ->and($theme->tokens()['primary'])->toBe('#d1242a');
    });
});

/** The declarations of the first rule of a storefront stylesheet whose selector list ends with $selector. */
function stylesheetRule(string $sheet, string $selector): string
{
    $css = (string) file_get_contents(resource_path("css/{$sheet}.css"));
    $start = strpos($css, $selector.' {');
    expect($start)->not->toBeFalse("{$selector} in {$sheet}.css");

    return substr($css, (int) $start, (int) strpos($css, '}', (int) $start) - (int) $start);
}

dataset('button brands', [
    'default blue' => ['#3b82f6'], 'green' => ['#16a34a'], 'orange' => ['#ea580c'], 'pink' => ['#ec4899'],
    'sky' => ['#0ea5e9'], 'amber' => ['#f59e0b'], 'yellow' => ['#ffd400'], 'red' => ['#dc2626'], 'navy' => ['#2050a0'],
    'very light' => ['#fefce8'], 'very dark' => ['#0b1020'], 'grey' => ['#7a7a7a'], 'blue white reads 4.6:1 on' => ['#2b72e5'], 'grey white reads 4.5:1 on' => ['#767676'],
    'not a hex colour' => ['rebeccapurple'],
]);

/** @return array<string, string> */
function buttonVariables(string $primary): array
{
    return app(Tenancy::class)->enter(1, function () use ($primary): array {
        SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => ['primary' => $primary]]);
        app(StorefrontSettings::class)->forget();

        return app(ThemeResolver::class)->cssVariables();
    });
}

it('reads every brand button at 4.5:1 at rest and on hover, white wherever white read 3:1 on the chosen colour', function (string $primary): void {
    $v = buttonVariables($primary);
    $white = ReadableColor::ratio('#ffffff', $primary);

    expect($v['primary'])->toBe($primary);
    if ($white === null) {
        expect($v['color-primary'])->toBe($primary)->and($v['color-on-primary'])->toBe('#111111');

        return;
    }

    $buttons = ['page' => [$v['color-primary'], $v['color-on-primary'], $v['color-primary-hover']]];
    foreach (['soft', 'brand', 'dark'] as $set) {
        $buttons[$set] = [$v["sch-{$set}-pri-bg"], $v["sch-{$set}-pri-fg"], $v["sch-{$set}-pri-hover"]];
    }
    foreach ($buttons as $where => [$fill, $text, $hover]) {
        expect(ReadableColor::ratio($text, $fill))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT, "{$where} at rest")
            ->and(ReadableColor::ratio($text, $hover))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT, "{$where} hovered")
            ->and($hover)->not->toBe($fill, "{$where} hover shows");
    }

    expect(app(Tenancy::class)->enter(1, fn (): bool => app(ThemeResolver::class)->brandSetIsDark()))->toBe($v['sch-brand-head'] === '#ffffff');
    if ($white >= 3.0) {
        expect([$v['color-on-primary'], $v['sch-soft-pri-fg'], $v['sch-brand-head'], $v['sch-dark-pri-fg']])->each->toBe('#ffffff')
            ->and($v['sch-brand-bg'])->toBe($v['color-primary'])
            ->and($v['sch-soft-pri-bg'])->toBe($v['color-primary'])
            ->and(ReadableColor::ratio($v['sch-dark-pri-bg'], $v['sch-dark-bg']))->toBeGreaterThanOrEqual(3.0);
    } else {
        expect($v['color-primary'])->toBe($primary)->and($v['color-on-primary'])->not->toBe('#ffffff');
    }
})->with('button brands');

it('deepens a fill white reads 3:1 on only as far as it must, in the same hue', function (string $primary): void {
    $fill = buttonVariables($primary)['color-primary'];
    $white = ReadableColor::ratio('#ffffff', $primary);

    if ($white === null || $white < 3.0 || $white >= ReadableColor::AA_NORMAL_TEXT) {
        expect($fill)->toBe($primary);

        return;
    }

    [$lightness, $chroma, $hue] = ReadableColor::oklch($primary);
    $step = 1;
    while ($step < 200 && ReadableColor::fromOklch($lightness - $step * ReadableColor::DEEPEN_STEP, $chroma, $hue) !== $fill) {
        $step++;
    }
    expect($step)->toBeLessThan(200)
        ->and(ReadableColor::ratio('#ffffff', $fill))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT)
        ->and(ReadableColor::ratio('#ffffff', ReadableColor::fromOklch($lightness - ($step - 1) * ReadableColor::DEEPEN_STEP, $chroma, $hue)))->toBeLessThan(ReadableColor::AA_NORMAL_TEXT);
    // a grey has no hue to keep
    if ($chroma > 0.01) {
        $shift = abs(ReadableColor::oklch($fill)[2] - $hue);
        expect(min($shift, 360 - $shift))->toBeLessThanOrEqual(3.0);
    }
})->with('button brands');

it('prints for an amber website exactly the colours it printed before', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => ['primary' => '#f59e0b', 'ink' => '#0f172a', 'body' => '#4b5563', 'page' => '#f8fafc']]);

        $pinned = [
            'primary' => '#f59e0b',
            'primary-text' => '#935f07',
            'primary-on-ink' => '#f59e0b',
            'color-primary' => '#f59e0b',
            'color-on-primary' => '#452c03',
            'color-primary-hover' => '#f7ad30',
            'color-primary-text' => '#935f07',
            'color-primary-on-dark' => '#f59e0b',
            'sch-soft-bg' => '#fef4e8',
            'sch-soft-head' => '#0f172a',
            'sch-soft-body' => '#4b5563',
            'sch-soft-link' => '#935f07',
            'sch-soft-pri-bg' => '#f59e0b',
            'sch-soft-pri-fg' => '#0f172a',
            'sch-soft-sec-fg' => '#0f172a',
            'sch-soft-pri-hover' => '#f7ad30',
            'sch-brand-bg' => '#f59e0b',
            'sch-brand-head' => '#0f172a',
            'sch-brand-body' => '#0f172a',
            'sch-brand-link' => '#0f172a',
            'sch-brand-pri-bg' => '#0f172a',
            'sch-brand-pri-fg' => '#ffffff',
            'sch-brand-sec-fg' => '#0f172a',
            'sch-brand-pri-hover' => '#333a4a',
            'sch-dark-bg' => '#0f172a',
            'sch-dark-head' => '#ffffff',
            'sch-dark-body' => '#caccd0',
            'sch-dark-link' => '#f59e0b',
            'sch-dark-pri-bg' => '#f59e0b',
            'sch-dark-pri-fg' => '#0f172a',
            'sch-dark-sec-fg' => '#ffffff',
            'sch-dark-pri-hover' => '#f7ad30',
        ];

        expect(array_intersect_key(app(ThemeResolver::class)->cssVariables(), $pinned))->toEqual($pinned);
    });
});

it('keeps the fill and the text of a brand button white already read 4.5:1 on', function (string $primary, array $expected): void {
    $v = buttonVariables($primary);

    expect([$v['color-primary'], $v['color-on-primary'], $v['color-primary-hover']])->toBe($expected);
})->with([
    '#2050a0' => ['#2050a0', ['#2050a0', '#ffffff', '#1b4488']],
    '#dc2626' => ['#dc2626', ['#dc2626', '#ffffff', '#bb2020']],
]);

it('lightens the text of the menu\'s dark lists only where it does not read on them', function (array $tokens, bool $lightened): void {
    app(Tenancy::class)->enter(1, function () use ($tokens, $lightened): void {
        SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => $tokens + ['sf-menu-on-dark' => '#000000']]);

        $variables = app(ThemeResolver::class)->cssVariables();

        expect(array_key_exists('sf-menu-on-dark', $variables))->toBe($lightened);
        if ($lightened) {
            foreach ([$variables['ink'], (string) ReadableColor::mix($variables['ink'], '#ffffff', 0.88)] as $fill) {
                expect(ReadableColor::ratio($variables['sf-menu-on-dark'], $fill))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
            }
        }
    });
})->with([
    'the default dark colour' => [[], false],
    'a middle grey' => [['ink' => '#4a4a4a', 'body' => '#4a4a4a'], true],
    'a middle grey with a light text of its own' => [['ink' => '#4a4a4a', 'color-on-dark' => '#eeeeee'], false],
]);
