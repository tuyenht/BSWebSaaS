<?php

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\HTMLDocument;

/*
 * «Đang mở trang…» while a wire:navigate page is on its way (design board 01, nvb-): both admin frames
 * draw the bar and the status line above the content area and the frosted layer as the first thing
 * inside it (<main data-nav-area>), with the platform's mark, «Đang mở trang…», a place for the page's
 * name and the slow-connection line. Livewire's own progress bar is off, so the board's bar is the only
 * one. The timings live in resources/js/admin-nav-loading.js (tests/js/admin-nav-loading.test.mjs).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function navLoadingWebsiteHtml(): string
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    return (string) test()->actingAs($user->fresh())->get('http://a.test/admin/content')->assertOk()->getContent();
}

function navLoadingConsoleHtml(): string
{
    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    return (string) test()->actingAs($operator->fresh())->get('http://'.config('tenancy.platform_host').'/sites')
        ->assertOk()->assertSee('id="platform-sidebar"', false)->getContent();
}

it('draws the bar, the status line and the layer in each admin frame', function (string $frame): void {
    $html = $frame === 'website' ? navLoadingWebsiteHtml() : navLoadingConsoleHtml();
    $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    $mains = $doc->querySelectorAll('main');
    expect($mains)->toHaveCount(1);
    $main = $mains->item(0);
    expect($main?->hasAttribute('data-nav-area'))->toBeTrue()
        ->and($main?->hasAttribute('aria-busy'))->toBeFalse();

    // The bar and the status line sit just above the content area: the status line is outside it, since a
    // screen reader may hold back what changes inside an aria-busy region.
    $bar = $doc->querySelector('.nvb-bar');
    $live = $doc->querySelector('[data-nvb-live]');
    expect($bar?->getAttribute('aria-hidden'))->toBe('true')
        ->and($bar?->nextElementSibling)->toBe($main)
        ->and($live?->nextElementSibling)->toBe($bar)
        ->and($live?->getAttribute('role'))->toBe('status')
        ->and($live?->getAttribute('aria-live'))->toBe('polite')
        ->and(trim((string) $live?->textContent))->toBe('')
        ->and($live?->getAttribute('data-opening'))->toBe('Đang mở trang…')
        ->and($live?->getAttribute('data-opening-named'))->toBe('Đang mở trang :name…')
        ->and($live?->getAttribute('data-slow'))->toBe('Mạng chậm, vẫn đang mở trang…');

    // The layer: the first thing inside the content area, hidden from screen readers (the status line speaks).
    $veil = $main?->firstElementChild;
    expect($veil?->getAttribute('class'))->toBe('nvb-veil')
        ->and($veil?->getAttribute('aria-hidden'))->toBe('true')
        ->and($veil?->querySelector('.nvb-ring img.nvb-logo')?->getAttribute('src'))->toEndWith((string) config('admin.brand.logo.sm'))
        ->and($veil?->querySelector('.nvb-ring img.nvb-logo')?->getAttribute('alt'))->toBe('')
        ->and(trim((string) $veil?->querySelector('.nvb-t1')?->textContent))->toBe('Đang mở trang…')
        ->and($veil?->querySelector('.nvb-t2')?->hasAttribute('data-nvb-to'))->toBeTrue()
        ->and(trim((string) $veil?->querySelector('.nvb-t2')?->textContent))->toBe('')
        ->and(trim((string) $veil?->querySelector('.nvb-slow')?->textContent))->toBe('Mạng chậm, vẫn đang mở…');

    // The failed card: an alert whose words the script writes in, what happened, and the two buttons.
    $alert = $veil?->querySelector('.nvb-fail [role="alert"]');
    expect($alert?->hasAttribute('data-nvb-failed'))->toBeTrue()
        ->and($alert?->getAttribute('data-text'))->toBe('Chưa mở được trang')
        ->and(trim((string) $alert?->textContent))->toBe('')
        ->and(trim((string) $veil?->querySelector('.nvb-fail .nvb-t2')?->textContent))->toBe('Mất kết nối hoặc máy chủ chưa trả lời. Trang đang xem vẫn giữ nguyên.');
    $retry = $veil?->querySelector('.nvb-acts button[type="button"][data-nvb-retry]');
    expect(trim((string) $retry?->textContent))->toBe('Thử lại')
        ->and($retry?->querySelector('svg'))->not->toBeNull()
        ->and($retry?->getAttribute('class'))->toContain('bg-admin-primary', 'min-h-control', 'hit-area');
    $stay = $veil?->querySelector('.nvb-acts button[type="button"][data-nvb-stay]');
    expect(trim((string) $stay?->textContent))->toBe('Ở lại trang này')
        ->and($stay?->getAttribute('class'))->toContain('border-border-input', 'min-h-control', 'hit-area');

    // A link that starts opening another page closes what board 01's _navTo closes: the drawer (and the menu
    // laid over the console's rail), the top bar's drop-downs and, on a website, the search's result list. Focus
    // inside a top bar menu goes back to its button first, so the keyboard is not left on the page's body.
    expect($html)->toContain('@bs-nav-start.window="close()"')
        ->and($html)->toContain('x-data="{ langOpen: false }" @bs-nav-start.window="if (langOpen) { $el.contains(document.activeElement) && $refs.langButton.focus(); langOpen = false }"')
        ->and($html)->toContain('@bs-nav-start.window="if (userOpen) { $el.contains(document.activeElement) && $refs.userButton.focus(); userOpen = false; langOpen = false }"');
    // The user menu's x-data may also carry the security reminder's state, so the close listener is checked on the
    // menu's own root: the nearest x-data around its button.
    $userRoot = $doc->querySelector('button[x-ref="userButton"]')?->closest('[x-data]');
    expect($userRoot?->getAttribute('x-data'))->toStartWith('{ userOpen: false, langOpen: false')
        ->and($userRoot?->getAttribute('@bs-nav-start.window'))->toBe('if (userOpen) { $el.contains(document.activeElement) && $refs.userButton.focus(); userOpen = false; langOpen = false }');
    expect($doc->querySelectorAll('button[x-ref="langButton"]'))->toHaveCount(1)
        ->and($doc->querySelectorAll('button[x-ref="userButton"]'))->toHaveCount(1);
    if ($frame === 'website') {
        expect($html)->toContain('@bs-nav-start.window="drop = false; active = -1"');
    }
})->with(['website', 'console']);

it('closes the lists\' and editors\' menus and popovers when another page starts opening', function (): void {
    // board 01's _navTo closes its open drop-down; these would otherwise stay over the layer (z 20–31 against 18)
    $views = app_path('Modules/Admin/resources/views/');
    $view = fn (string $path): string => (string) file_get_contents($views.$path);
    $closes = 'x-on:bs-nav-start.window="open && close($el.contains(document.activeElement))"';
    foreach (['components/list/actions.blade.php', 'components/list/actions-kit.blade.php', 'components/list/langs.blade.php',
        'components/editor-frame.blade.php', 'livewire/roles/create-menu.blade.php', 'livewire/entries/index.blade.php'] as $path) {
        expect($view($path))->toContain($closes);
    }
    $pill = 'x-on:bs-nav-start.window="if (open) { $el.contains(document.activeElement) && $refs.pill.focus(); open = false }"';
    expect(substr_count($view('livewire/entries/index.blade.php'), $pill))->toBe(2)
        ->and($view('livewire/categories/index.blade.php'))->toContain('x-on:bs-nav-start.window="langOpen && langClose($el.contains(document.activeElement))"')
        ->and($view('partials/topbar-user.blade.php'))->toContain('userOpen = false; langOpen = false }');
    expect($view('components/list/langs.blade.php'))->toContain('x-on:bs-nav-start.window="pop = null"')
        ->and($view('components/list/lock-tip.blade.php'))->toContain('x-on:bs-nav-start.window="tip = false; sticky = false"')
        ->and($view('livewire/entries/editor.blade.php'))->toContain('x-on:click.outside="q = false" x-on:bs-nav-start.window="q = false"');
});

it('names the page a logo link opens, not the brand', function (): void {
    $doc = HTMLDocument::createFromString(navLoadingWebsiteHtml(), LIBXML_NOERROR);
    $logos = $doc->querySelectorAll('a.sidebar-brand-link, a.topbar-logo');
    expect($logos)->toHaveCount(2);
    foreach ($logos as $logo) {
        expect($logo->getAttribute('data-nav-title'))->toBe(__('admin.dashboard'));
    }

    $console = HTMLDocument::createFromString(navLoadingConsoleHtml(), LIBXML_NOERROR);
    $logos = $console->querySelectorAll('a[data-nav-title]');
    expect($logos)->toHaveCount(2);
    foreach ($logos as $logo) {
        expect($logo->getAttribute('href'))->toBe(route('platform.tenants.index'))
            ->and($logo->getAttribute('data-nav-title'))->toBe(__('admin.platform_tenants'));
    }
});

it('turns Livewire\'s own navigation bar off, so the board\'s bar is the only one', function (): void {
    expect(config('livewire.navigate.show_progress_bar'))->toBeFalse();
    expect(navLoadingWebsiteHtml())->toContain('data-no-progress-bar');
});

it('has the words in every admin language', function (string $locale): void {
    $lines = json_decode((string) file_get_contents(lang_path($locale.'.json')), true, flags: JSON_THROW_ON_ERROR);
    expect($lines)->toHaveKey('admin.list.retry');
    foreach (['opening', 'opening_named', 'slow', 'slow_live', 'failed_title', 'failed_text', 'stay'] as $key) {
        expect($lines)->toHaveKey('admin.nav_loading.'.$key);
        expect(trim((string) $lines['admin.nav_loading.'.$key]))->not->toBe('');
    }
    expect($lines['admin.nav_loading.opening_named'])->toContain(':name');
})->with(['vi', 'en', 'ja', 'zh']);

it('styles the parts with tokens only, motion only for readers who did not ask for less', function (): void {
    $css = (string) file_get_contents(resource_path('css/admin-nav-loading.css'));
    $rules = (string) preg_replace('#/\*.*?\*/#s', '', $css);

    expect($rules)->not->toMatch('/#[0-9a-fA-F]{3,8}\b/')
        // sizes in rem (a breakpoint keeps the px of the rule it follows, admin-editor.css)
        ->and((string) preg_replace('/^@media.*$/m', '', $rules))->not->toMatch('/\dpx\b/')
        ->and($rules)->toContain('var(--color-primary)', 'var(--color-bg)', 'var(--color-surface)', 'var(--color-text)', 'var(--color-text-muted)')
        ->and($rules)->toContain('backdrop-filter: blur(0.375rem) saturate(0.9)')
        ->and($rules)->toContain('color-mix(in srgb, var(--color-bg) 88%, transparent)')
        ->and($rules)->toContain('color-mix(in srgb, var(--color-bg) 62%, transparent)')
        // the bar stays under the top bar (z-20) and the drop-downs it holds
        ->and($rules)->toMatch('/\.nvb-bar \{[^}]*z-index: 19;/')
        // the layer under the bar, and no stacking layer on <main>: a dialog open inside it stays on top
        ->and($rules)->toMatch('/\.nvb-veil \{[^}]*z-index: 18;/')
        ->and($rules)->not->toContain('isolation');

    // every animation sits inside the no-preference block
    $motion = strpos($rules, '@media (prefers-reduced-motion: no-preference)');
    expect($motion)->not->toBeFalse();
    expect(substr_count(substr($rules, 0, (int) $motion), 'animation:'))->toBe(0);

    expect((string) file_get_contents(resource_path('css/app.css')))->toContain("@import './admin-nav-loading.css';");
    expect((string) file_get_contents(resource_path('js/app.js')))->toContain("import './admin-nav-loading.js';");
});
