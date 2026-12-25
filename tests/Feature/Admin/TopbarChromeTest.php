<?php

use App\Modules\Admin\Navigation\NavItem;
use App\Modules\Admin\Navigation\NavSection;
use App\Modules\Admin\Navigation\PlatformNav;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Spatie\Permission\PermissionRegistrar;

/*
 * Velzon-parity admin topbar chrome (V-A2 branding): the shared tools partial
 * (language · fullscreen · light/dark · notifications) + the user area (avatar +
 * name + primary-role line) with an account menu wired to REAL routes only. The
 * platform console reuses the tools but carries no tenant account links.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

it('shows the user name, primary-role label, and a real-flag language switcher', function (): void {
    $user = User::factory()->create(['name' => 'Topbar Tester']);
    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        // A provisioned site's built-in roles are system roles, shown by their translated name.
        Role::query()->where('name', 'editor')->update(['is_system' => true]);
    });

    $this->actingAs($user->fresh())->withSession(['locale' => 'vi'])->get('http://a.test/admin/content')
        ->assertOk()
        ->assertSee('Topbar Tester', false)          // user area shows the name
        ->assertSee('>Biên tập</span>', false)       // primary-role label in the reader's language
        ->assertDontSee('>Editor</span>', false)
        ->assertSee('langOpen', false)               // language switcher rendered
        ->assertSee('images/admin/flags/', false);   // a vendored flag image, not an emoji
});

it('wires the user menu to real routes and puts the notification bell in the website\'s top bar', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $this->actingAs($user->fresh())->get('http://a.test/admin/content')
        ->assertOk()
        ->assertSee(route('admin.account', absolute: false), false) // "My Account" → the own-account page
        ->assertSee(route('admin.logout', absolute: false), false)            // sign-out posts to the real logout route
        ->assertSee('data-bs-lazy="bsBell"', false)                           // the bell (NotificationBellTest)
        ->assertDontSee('ntf-badge', false)                                   // nothing unread: no badge
        ->assertSee("adminTheme.set('scheme'", false)                         // light/dark toggle shares the Customizer store
        ->assertSee('requestFullscreen', false)                               // fullscreen toggle present
        ->assertSee('$store.adminTheme.open = true', false)                   // "Giao diện" opens the Customizer
        ->assertDontSee('customizer-gear', false);                            // the floating launcher is gone
});

it('renders the sidebar logo at the reference sizes (48px full, 22px collapsed mark)', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $this->actingAs($user->fresh())->get('http://a.test/admin/content')
        ->assertOk()
        ->assertSee('brand-logo--light h-12', false)   // full logo = 48px
        ->assertSee('brand-logo--sm h-[22px]', false); // collapsed rail mark = 22px
});

it('gives the platform console the shared tools and its own account link, never a website\'s', function (): void {
    $host = (string) config('tenancy.platform_host');
    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    $this->actingAs($operator->fresh())->get("http://{$host}/tenants")
        ->assertOk()
        ->assertSee('langOpen', false)                                            // shared topbar tools present
        ->assertSee("adminTheme.set('scheme'", false)
        ->assertSee('data-bs-lazy="bsBell"', false)                               // the same bell panel as a website's…
        ->assertDontSee('ntf-note', false)                                        // …without the canvas's "Chờ backend" annotation,
        ->assertDontSee('Chờ backend', false)
        ->assertDontSee('wire:name="admin.notification-bell"', false)            // the console's own bell, never a website's
        ->assertSee('wire:name="admin.platform.notification-bell"', false)
        ->assertDontSee('ntf-badge', false)                                       // nothing unread: no badge
        ->assertDontSee('notifOpen', false)                                       // the old placeholder is gone
        ->assertSee('>Quản trị nền tảng</span>', false)                           // operator's primary-role label
        ->assertDontSee('Super Admin', false)
        ->assertSee(route('platform.logout', absolute: false), false)            // platform sign-out
        ->assertSee('href="'.route('platform.account').'"', false)              // "Tài khoản của tôi" → the console's own page
        ->assertDontSee(route('admin.account', absolute: false), false); // no tenant account link on the operator plane
});

/** The page as an HTML5 document, so a test can check the shell's structure and attributes. */
function platformShellDom(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

/** One element the test needs; fails the test when it is missing. */
function platformShellOne(HTMLDocument $dom, string $selector): Element
{
    $element = $dom->querySelector($selector);
    expect($element)->toBeInstanceOf(Element::class, "missing: {$selector}");
    assert($element instanceof Element);

    return $element;
}

/** @return list<string> */
function platformShellClasses(Element $element): array
{
    return array_values(array_filter(explode(' ', (string) $element->getAttribute('class'))));
}

it('gives the platform console a menu button that drives the drawer, the laid-over menu and the collapse', function (): void {
    $host = (string) config('tenancy.platform_host');
    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    $dom = platformShellDom((string) $this->actingAs($operator->fresh())->get("http://{$host}/tenants")->assertOk()->getContent());

    // One menu button, inside the topbar, pointing at the sidebar. It stays at every width (no
    // xl:hidden): from 1280px it collapses the sidebar to the rail. Its name is fixed; the title
    // and aria-expanded follow the state (drawer/laid-over menu open, or the sidebar size from 1280px).
    expect($dom->querySelectorAll('[aria-controls="platform-sidebar"]'))->toHaveCount(1);
    $button = platformShellOne($dom, 'header > button[aria-controls="platform-sidebar"]');
    expect($button->getAttribute('type'))->toBe('button')
        ->and($button->getAttribute('aria-label'))->toBe(__('admin.menu'))
        ->and($button->getAttribute('aria-expanded'))->toBe('false')
        ->and($button->getAttribute('@click'))->toBe('toggle()')
        ->and($button->getAttribute(':aria-expanded'))->toBe("expanded ? 'true' : 'false'")
        ->and((string) $button->getAttribute(':title'))->toContain(__('admin.collapse_menu'))->toContain(__('admin.expand_menu'))
        ->and(platformShellClasses($button))->not->toContain('xl:hidden');

    // The shell's state lives on its wrapper: Esc closes; the toggle saves the shared sidebar size.
    $shell = platformShellOne($dom, 'div.platform-shell');
    expect($shell->getAttribute('@keydown.escape.window'))->toBe('close()')
        ->and((string) $shell->getAttribute('x-data'))->toContain("\$watch('\$store.adminTheme.open'")
        ->and((string) $shell->getAttribute('x-data'))->toMatch('/else if \(this\.open\) \{\s*this\.close\(\);/')
        ->and((string) $shell->getAttribute('x-data'))->not->toContain('defaultPrevented')
        ->and($shell->getAttribute(':data-nav-open'))->toBe("open ? '' : null")
        ->and((string) $shell->getAttribute('x-data'))->toContain('$store.adminTheme.toggleSidebar()');

    // The open drawer / laid-over menu is a dialog: Tab stays inside and the page does not scroll,
    // but the page is never hidden from screen readers — the drawer has no close button of its own,
    // so the menu button must stay reachable. The closed phone drawer is inert.
    $aside = platformShellOne($dom, 'aside#platform-sidebar');
    expect($aside->getAttribute('x-trap.noscroll.noautofocus'))->toBe('open && ! wide')
        ->and(array_filter($aside->getAttributeNames(), fn (string $name): bool => str_contains($name, 'aria-modal')))->toBe([])
        ->and($aside->getAttribute(':role'))->toBe("open && ! wide ? 'dialog' : null")
        ->and((string) $aside->getAttribute(':aria-label'))->toContain(__('admin.menu'))
        ->and($aside->getAttribute('x-effect'))->toBe('$el.inert = mobile && ! open')
        ->and($aside->querySelector('nav[aria-label] a[href]'))->toBeInstanceOf(Element::class);

    // The backdrop closes the menu and fades through the layout's own class (none for reduced motion).
    $backdrop = platformShellOne($dom, 'div.platform-shell > div[aria-hidden="true"]');
    expect($backdrop->getAttribute('@click'))->toBe('close()')
        ->and($backdrop->getAttribute('x-transition:enter'))->toBe('platform-fade')
        ->and($backdrop->getAttribute('x-transition:leave'))->toBe('platform-fade');

    // With a sidebar, the topbar logo is the phone/tablet way home; the sidebar carries it from 1024px.
    $home = platformShellOne($dom, 'header > a[href="'.route('platform.dashboard').'"]');
    expect(platformShellClasses($home))->toContain('lg:hidden')
        ->and($aside->querySelector('a.sidebar-brand-link[href="'.route('platform.dashboard').'"]'))->toBeInstanceOf(Element::class);
});

it('keeps the logo and a way home in the topbar at every width when the member has no console menu', function (): void {
    $host = (string) config('tenancy.platform_host');
    $operator = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(function () use ($operator): void {
        $operator->assignRole('billing');
        // billing's screens are the customers, the plans with their price board, the payments received and the AI screen: take them all away
        $operator->roles()->firstOrFail()->revokePermissionTo('platform.tenants.view');
        $operator->roles()->firstOrFail()->revokePermissionTo('platform.billing.manage');
        $operator->roles()->firstOrFail()->revokePermissionTo('platform.billing.view');
        $operator->roles()->firstOrFail()->revokePermissionTo('platform.ai.view');
    });
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(PlatformAccess::class)->forgetMemo();
    // the right to handle customers' requests for more AI still opens the AI screen, and no other
    $items = fn (NavSection $s): array => array_map(fn (NavItem $i): string => $i->key, $s->items);
    expect(array_merge(...array_map($items, app(PlatformNav::class)->sections($operator->fresh(), null))))->toBe(['dashboard', 'ai']);

    app(PlatformAccess::class)->onPlatform(fn () => $operator->roles()->firstOrFail()->revokePermissionTo('platform.ai.requests'));
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(PlatformAccess::class)->forgetMemo();
    $operator = $operator->fresh();

    // Still an operator (the console lets them in): «Tổng quan», open to all of the staff, is all they have.
    expect(app(PlatformAccess::class)->isOperator($operator))->toBeTrue()
        ->and(array_map(fn (NavSection $s): string => $s->key, app(PlatformNav::class)->sections($operator, null)))->toBe(['top']);

    // Someone who is not staff has no menu at all; no console screen opens for them, so the layout is
    // rendered on a probe route.
    $operator = User::factory()->create();
    expect(app(PlatformNav::class)->sections($operator, null))->toBe([]);
    Route::domain($host)->middleware(['web', 'auth'])
        ->get('/__shell-probe', fn () => view('admin::layouts.platform', ['slot' => new HtmlString('<p>probe</p>')]));

    $dom = platformShellDom((string) $this->actingAs($operator)->get("http://{$host}/__shell-probe")->assertOk()->getContent());

    expect($dom->querySelector('aside#platform-sidebar'))->toBeNull()
        ->and($dom->querySelector('[aria-controls="platform-sidebar"]'))->toBeNull()
        ->and($dom->querySelector('div.platform-shell'))->toBeNull(); // no rail padding on the content

    $home = platformShellOne($dom, 'header > a[href="'.route('platform.dashboard').'"]');
    expect(platformShellClasses($home))->not->toContain('lg:hidden')
        ->and($home->firstElementChild)->toBeInstanceOf(Element::class); // the logo (or the initials chip)
});

/** Classes of every element matching a selector. @return list<list<string>> */
function shellClassesOf(HTMLDocument $dom, string $selector): array
{
    $out = [];
    foreach ($dom->querySelectorAll($selector) as $element) {
        $out[] = platformShellClasses($element);
    }

    return $out;
}

it('sizes the shell text by the text roles and gives its small links a 44px hit area', function (): void {
    $user = User::factory()->create(['name' => 'Topbar Tester']);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $dom = platformShellDom((string) $this->actingAs($user->fresh())->get('http://a.test/admin/content')->assertOk()->getContent());

    // footer: caption-size text; the company link keeps its look, one box, with the transparent 44 extension
    $footer = platformShellClasses(platformShellOne($dom, 'div.admin-content > footer'));
    $link = platformShellClasses(platformShellOne($dom, 'div.admin-content > footer a[href]'));
    expect($footer)->toContain('text-caption')->not->toContain('text-xs')
        ->and($link)->toContain('hit-area', 'inline-block')
        ->and(platformShellClasses(platformShellOne($dom, 'div.admin-content > footer > div')))->toContain('gap-y-3.5');

    // user block: name at the small size over the role at the caption size, never fixed pixels
    $name = platformShellOne($dom, 'header.admin-topbar span.text-topbar-fg-strong');
    expect(trim((string) $name->textContent))->toBe('Topbar Tester')
        ->and(platformShellClasses($name))->toContain('text-small')
        ->and(platformShellClasses($name->nextElementSibling ?? $name))->toContain('text-caption')
        ->and(array_merge(...shellClassesOf($dom, 'header.admin-topbar span')))->not->toContain('text-[13px]', 'text-[11px]');

    // the Customizer opens from the user menu's "Giao diện" item; no floating launcher sits on the pages' save bars
    $items = array_values(array_filter(
        iterator_to_array($dom->querySelectorAll('div[role="menu"] button[role="menuitem"]')),
        fn (Element $b): bool => str_starts_with(trim(preg_replace('/\s+/', ' ', (string) $b->textContent)), __('admin.appearance')),
    ));
    expect($items)->toHaveCount(1)
        ->and((string) $items[0]->getAttribute('@click'))->toContain('$store.adminTheme.open = true')
        ->and(platformShellClasses($items[0]))->toContain('min-h-menu-row', 'any-pointer-coarse:min-h-menu-row-touch')
        ->and($dom->querySelectorAll('button.fixed[aria-label="'.__('admin.customize_theme').'"]')->length)->toBe(0);
});

it('gives the platform console logo and footer link a 44px hit area and caption-size footer text', function (): void {
    $host = (string) config('tenancy.platform_host');
    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    $dom = platformShellDom((string) $this->actingAs($operator->fresh())->get("http://{$host}/tenants")->assertOk()->getContent());

    expect(platformShellClasses(platformShellOne($dom, 'header a[href="'.route('platform.dashboard').'"]')))->toContain('hit-area')
        ->and(platformShellClasses(platformShellOne($dom, 'div.admin-content > footer')))->toContain('text-caption')->not->toContain('text-xs')
        ->and(platformShellClasses(platformShellOne($dom, 'div.admin-content > footer a[href]')))->toContain('hit-area', 'inline-block');
});

it('sizes the kit badge at the caption size, so it follows the reader\'s text size', function (): void {
    $html = (string) $this->blade('<x-bs-admin::badge color="warning" soft pill>Hỗ trợ</x-bs-admin::badge>');

    preg_match('/<span class="([^"]*)">Hỗ trợ<\/span>/', $html, $m);
    expect($m)->not->toBeEmpty()
        ->and(explode(' ', $m[1]))->toContain('text-caption')->not->toContain('text-xs');
});

it('keeps the website menu button at its full size when the top bar is crowded', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $dom = platformShellDom((string) $this->actingAs($user->fresh())->get('http://a.test/admin/content')->assertOk()->getContent());

    // A flex item shrinks to its content (the 36px tile) unless told not to: on a touch tablet the
    // 44px target became 36 wide when the bar filled up.
    $buttons = shellClassesOf($dom, 'header.admin-topbar button[aria-controls="admin-sidebar"]');
    expect($buttons)->toHaveCount(1)
        ->and($buttons[0])->toContain('shrink-0', 'any-pointer-coarse:size-hit');
});

it('sizes the site menu labels by the text roles, so they follow the reader\'s text size', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $dom = platformShellDom((string) $this->actingAs($user->fresh())->get('http://a.test/admin/content')->assertOk()->getContent());

    $links = shellClassesOf($dom, 'aside.admin-sidebar nav a, aside.admin-sidebar nav button');
    expect($links)->not->toBeEmpty();
    foreach ($links as $classes) {
        expect(array_intersect($classes, ['text-body', 'text-small']))->not->toBeEmpty()
            ->and($classes)->not->toContain('text-sm', 'text-[13px]');
    }
    expect(array_merge(...shellClassesOf($dom, 'aside.admin-sidebar span')))->not->toContain('text-[10.5px]');

    // the collapsed rail's flyout starts just under the label line at every text size
    $chrome = (string) file_get_contents(resource_path('css/admin-chrome.css'));
    expect($chrome)->toContain('top: calc(1.25rem + var(--text-body) * 1.5 - 0.2rem);')
        ->not->toContain('top: 2.35rem;');
});

it('names the fullscreen button for what it does now, and shows it only where the browser can', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $dom = platformShellDom((string) $this->actingAs($user->fresh())->withSession(['locale' => 'vi'])->get('http://a.test/admin/content')->assertOk()->getContent());

    $button = null;
    foreach ($dom->querySelectorAll('header.admin-topbar button') as $candidate) {
        if (str_contains((string) $candidate->getAttribute('@click'), 'requestFullscreen')) {
            $button = $candidate;
        }
    }
    expect($button)->not->toBeNull()
        ->and($button->getAttribute('aria-label'))->toBe('Toàn màn hình')     // before Alpine: the name it starts with
        ->and($button->getAttribute('title'))->toBe('Toàn màn hình')          // a tip for the icon-only button
        ->and($button->getAttribute('aria-pressed'))->toBe('false')
        ->and((string) $button->getAttribute(':aria-label'))->toContain('Thoát toàn màn hình')
        ->and((string) $button->getAttribute(':title'))->toContain('Thoát toàn màn hình')
        ->and((string) $button->getAttribute(':aria-pressed'))->toContain('full')
        ->and($button->getAttribute('x-show'))->toBe('can')                   // hidden where fullscreen is not offered (iPhone)
        ->and((string) $button->getAttribute('x-data'))->toContain('document.fullscreenEnabled');
});

it('asks before signing out, in plain words, and signs out only on «Đăng xuất»', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $dom = platformShellDom((string) $this->actingAs($user->fresh())->withSession(['locale' => 'vi'])->get('http://a.test/admin/content')->assertOk()->getContent());

    $ask = (string) platformShellOne($dom, 'form[data-bs-signout] button[type="submit"]')->getAttribute('x-on:click.prevent');
    expect($ask)->toContain('$bsConfirm(')
        ->toContain("icon: 'logout'")
        ->toContain('Đăng xuất khỏi '.config('admin.brand.name').'?')
        ->toContain('Bạn sẽ cần đăng nhập lại để tiếp tục chỉnh sửa. Mọi thay đổi đã lưu vẫn được giữ nguyên.')
        ->toContain('userOpen = false; $refs.userButton.focus(); $bsConfirm(')   // «Hủy» returns focus to the avatar
        ->toContain('.catch(() => true)')                 // a dialog that cannot load still lets the member out
        ->toContain('ok && $el.form.requestSubmit()');   // the real submit, so the kept drafts are cleared too

    // the session-expiry dialog signs out on its own button, without a second question
    expect((string) file_get_contents(app_path('Modules/Admin/resources/views/partials/session-guard.blade.php')))->not->toContain('$bsConfirm');
});

it('gives the search box the long hint and its shorter forms, and the Ctrl/⌘K shortcut now that it searches', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $dom = platformShellDom((string) $this->actingAs($user->fresh())->withSession(['locale' => 'vi'])->get('http://a.test/admin/content')->assertOk()->getContent());

    $input = platformShellOne($dom, 'header.admin-topbar input[type="search"]');
    expect($input->getAttribute('placeholder'))->toBe('Tìm trang, bài viết, sản phẩm, cài đặt…')
        ->and($input->getAttribute('aria-keyshortcuts'))->toBe('Control+K Meta+K')
        ->and(explode('|', (string) $input->getAttribute('data-placeholders')))->toBe([
            'Tìm trang, bài viết, sản phẩm, cài đặt…', 'Tìm trang, bài viết, sản phẩm…', 'Tìm trang, bài viết…', 'Tìm kiếm…', 'Tìm…',
        ])
        // the board's key mark, shown by CSS only from 1024px with a mouse (never on touch)
        ->and(platformShellClasses(platformShellOne($dom, 'header.admin-topbar .admin-search-kbd')))->toContain('hidden', 'any-pointer-coarse:!hidden', 'lg:[@media(hover:hover)_and_(pointer:fine)]:block')
        // below 640px the magnifier opens the full-screen search; from 640px a click outside closes the list
        ->and(platformShellClasses(platformShellOne($dom, '#admin-search-trigger')))->toContain('sm:hidden', 'size-control', 'any-pointer-coarse:size-hit')
        ->and(platformShellOne($dom, 'header.admin-topbar [x-data="bsTopSearch"]')->hasAttribute('@click.outside'))->toBeTrue()
        ->and($dom->querySelector('header.admin-topbar [x-data="bsTopSearch"]')?->hasAttribute('@keydown.window'))->toBeFalse();
});

it('puts the brand mark after the menu button below 1024px and a chevron on the user block', function (): void {
    $user = User::factory()->create(['name' => 'Topbar Tester']);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $dom = platformShellDom((string) $this->actingAs($user->fresh())->get('http://a.test/admin/content')->assertOk()->getContent());

    $logo = platformShellOne($dom, 'header.admin-topbar a.topbar-logo');
    expect($logo->getAttribute('href'))->toBe(route('admin.dashboard'))
        ->and(platformShellClasses($logo))->toContain('lg:hidden', 'h-hit', 'min-w-hit')
        // owner rule 04/12/2026: the logo never changes background or colour on hover
        ->and(platformShellClasses($logo))->not->toContain('hover:bg-topbar-hover')
        ->and(platformShellClasses($logo))->not->toContain('transition-colors')
        ->and($logo->getAttribute('aria-label'))->toBe((string) config('admin.brand.name'));

    $userButton = platformShellOne($dom, 'header.admin-topbar button[aria-haspopup="true"][aria-label^="Topbar Tester"]');
    expect($userButton->querySelector('svg.lg\:block'))->not->toBeNull();
});

it('moves the language and light/dark choices into the user menu below 768px', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $dom = platformShellDom((string) $this->actingAs($user->fresh())->withSession(['locale' => 'vi'])->get('http://a.test/admin/content')->assertOk()->getContent());

    // the topbar buttons step out below 768px …
    expect(platformShellClasses(platformShellOne($dom, 'header.admin-topbar button[aria-label="'.__('admin.language').'"]')->parentElement))->toContain('hidden', 'md:block')
        ->and(platformShellClasses(platformShellOne($dom, 'header.admin-topbar button[aria-label="'.__('admin.theme_dark').'"]')))->toContain('hidden', 'md:grid');

    // … and the user menu carries both, at every width
    $labels = array_map(
        fn (Element $b): string => trim(preg_replace('/\s+/', ' ', (string) $b->textContent)),
        iterator_to_array($dom->querySelectorAll('div[role="menu"] button[role="menuitem"]')),
    );
    expect(implode(' | ', $labels))->toContain('Ngôn ngữ giao diện', 'Chuyển sang giao diện tối');
});

it('writes the footer from the brand config and drops the built-by line when it is switched off', function (): void {
    config([
        'admin.brand.name' => 'Nền Tảng Ví Dụ',
        'admin.brand.kit' => 'Bộ Khung Thử',
        'admin.brand.version' => '2.3',
        'admin.brand.built_by' => ['show' => true, 'name' => 'Đội Phát Triển', 'url' => 'https://example.test/doi'],
    ]);
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $this->actingAs($user->fresh())->withSession(['locale' => 'vi'])->get('http://a.test/admin/content')
        ->assertOk()
        ->assertSeeInOrder(['Nền Tảng Ví Dụ', 'Xây dựng trên nền tảng', 'Bộ Khung Thử', 'v2.3.', 'Phát triển bởi', 'Đội Phát Triển'], false)
        ->assertDontSee('Bảo lưu mọi quyền', false);

    config(['admin.brand.built_by.show' => false]);
    $this->actingAs($user->fresh())->withSession(['locale' => 'vi'])->get('http://a.test/admin/content')
        ->assertOk()
        ->assertSee('Bộ Khung Thử', false)
        ->assertDontSee('Phát triển bởi', false);
});

it('shows the board\'s two initials on the account button and on every avatar, diacritics kept', function (): void {
    $user = User::factory()->create(['name' => 'Nguyễn Ngọc Ánh']);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $dom = platformShellDom((string) $this->actingAs($user->fresh())->get('http://a.test/admin/content')->assertOk()->getContent());
    $chip = platformShellOne($dom, 'header button[x-ref="userButton"] > span');
    expect(trim((string) $chip->textContent))->toBe('NÁ')
        ->and(trim(Blade::render('<x-bs-admin::avatar name="trần thị ổi" />')))->toContain('<span aria-hidden="true">TỔ</span>')
        ->and(Blade::render('<x-bs-admin::avatar name="" />'))->toContain('<span aria-hidden="true">U</span>');
});

/** The top bar's icon buttons: the ones drawn by the shared x-bs-admin::topbar-button (board 01 .tb-ib). */
function topbarIconButtons(HTMLDocument $dom): array
{
    return array_values(array_filter(
        iterator_to_array($dom->querySelectorAll('header button')),
        fn (Element $b): bool => in_array('active:bg-topbar-press', platformShellClasses($b), true),
    ));
}

it('draws the top bar\'s icon buttons with one shared button on both planes', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));
    $site = platformShellDom((string) $this->actingAs($user->fresh())->get('http://a.test/admin/content')->assertOk()->getContent());

    $host = (string) config('tenancy.platform_host');
    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $console = platformShellDom((string) $this->actingAs($operator->fresh())->get("http://{$host}/tenants")->assertOk()->getContent());

    // a website: search (phone), language, fullscreen, light/dark, the bell (the phone search's ← is in its own
    // full-screen dialog; it is skipped because that dialog sits in a <template x-teleport> fragment, which the
    // DOM scan does not enter); the console: the same five, for an operator its search lets in
    expect(topbarIconButtons($site))->toHaveCount(5)
        ->and(topbarIconButtons($console))->toHaveCount(5);
    foreach ([$site, $console] as $dom) {
        foreach (topbarIconButtons($dom) as $button) {
            expect(platformShellClasses($button))->toContain('rounded-lg', 'text-topbar-fg-strong', 'hover:bg-topbar-button-hover', 'transition-colors');
        }
        // the bell is one of them, on the same frame on both planes
        expect(platformShellClasses(platformShellOne($dom, 'header button[x-ref="bell"]')))->toContain('active:bg-topbar-press', 'size-control');
    }
    // the language button is the wide one (.tb-lb)
    expect(platformShellClasses(platformShellOne($site, 'header button[title="'.__('admin.language').'"]')))->toContain('min-w-control', 'px-2');
});

it('gives the brand bar\'s icon buttons the board\'s white ink and black 12% hover, the menu tile keeping white 14%', function (): void {
    $chrome = (string) file_get_contents(resource_path('css/admin-chrome.css'));
    // the two brand-bar blocks: the chosen dark bar, and the automatic bar below 1024px
    preg_match_all('~:root\[data-topbar=\'(?:dark|auto)\'\](?::not\([^)]*\))?\s*\{([^}]*)\}~', $chrome, $blocks);
    expect($blocks[1])->toHaveCount(2);
    foreach ($blocks[1] as $block) {
        expect($block)->toMatch('~--color-topbar-fg-strong:\s*#ffffff;~')
            ->toMatch('~--color-topbar-button-hover:\s*rgb\(0 0 0 / 0\.12\);~')
            ->toMatch('~--color-topbar-hover:\s*rgb\(255 255 255 / 0\.14\);~')
            ->toMatch('~--color-topbar-press:\s*rgb\(0 0 0 / 0\.2\);~');
    }
    // the light bar's hover is the board's #f3f6f9, the dark scheme's white 8%
    expect((string) file_get_contents(resource_path('css/app.css')))->toMatch('~--color-topbar-button-hover:\s*#f3f6f9;~')
        ->and($chrome)->toMatch('~--color-topbar-button-hover:\s*rgb\(255 255 255 / 0\.08\);~');
});

/** The classes of the page's <main> and its shell trail (null when the shell draws none). */
function shellMainAndTrail(string $html): array
{
    $dom = platformShellDom($html);
    $trail = $dom->querySelector('main > nav[aria-label="'.__('admin.breadcrumb').'"]');

    return [platformShellClasses(platformShellOne($dom, 'main')), $trail];
}

it('keeps the library\'s trail on phones for a member who may not upload: no «Tải lên», not top-level', function (): void {
    $headTrail = fn (string $html) => platformShellDom($html)->querySelector('[data-screen-head] > nav[aria-label="'.__('admin.breadcrumb').'"]');
    $viewer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'media-looker', ['media.view']));
    $html = (string) $this->actingAs($viewer->fresh())->withSession(['locale' => 'vi'])->get('http://a.test/admin/media')->assertOk()->getContent();
    [$classes, $trail] = shellMainAndTrail($html);

    // the library draws its trail in its own head; the shell none, and <main> is not marked top-level
    expect($classes)->not->toContain('max-[599.98px]:pt-3')
        ->and($trail)->toBeNull()
        ->and($headTrail($html))->not->toBeNull()
        ->and(platformShellDom($html)->querySelector('main')?->hasAttribute('data-top-level'))->toBeFalse();

    // one who may upload gets the board's top-level head: 12px under the bar, the trail stepping aside on phones
    $uploader = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($uploader, 'media-sender', ['media.view', 'media.upload']));
    $html = (string) $this->actingAs($uploader->fresh())->withSession(['locale' => 'vi'])->get('http://a.test/admin/media')->assertOk()->getContent();
    [$classes] = shellMainAndTrail($html);
    expect($classes)->toContain('max-[599.98px]:pt-3', '[@media(max-height:500px)]:pt-3')
        ->and($headTrail($html))->not->toBeNull()
        ->and(platformShellDom($html)->querySelector('main')?->hasAttribute('data-top-level'))->toBeTrue();
});

it('leaves the console screens on the shared screen head to it, and hides the trail on phones on a top-level screen', function (): void {
    app()->setLocale('vi');
    $host = (string) config('tenancy.platform_host');
    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $get = fn (string $path): array => shellMainAndTrail((string) $this->actingAs($operator->fresh())->withSession(['locale' => 'vi'])->get("http://{$host}{$path}")->assertOk()->getContent());
    $top = ['max-[599.98px]:pt-3', '[@media(max-height:500px)]:pt-3'];

    // customers, websites, plans and the audit log draw their trail in their own head: the shell none,
    // so each page has exactly one trail
    foreach (['/tenants', '/sites', '/plans', '/audit'] as $path) {
        $html = (string) $this->actingAs($operator->fresh())->withSession(['locale' => 'vi'])->get("http://{$host}{$path}")->assertOk()->getContent();
        expect($get($path)[1])->toBeNull($path)
            ->and(platformShellDom($html)->querySelectorAll('nav[aria-label="'.__('admin.breadcrumb').'"]'))->toHaveCount(1, $path)
            ->and(platformShellDom($html)->querySelector('[data-screen-head] > nav[aria-label="'.__('admin.breadcrumb').'"]'))->not->toBeNull($path);
    }
    // customers and websites are the board's lvl1 screens; plans is one while it shows «Thêm gói»
    // (short form «+ Thêm», board 30); the log is not
    expect($get('/tenants')[0])->toContain(...$top)
        ->and($get('/sites')[0])->toContain(...$top)
        ->and($get('/plans')[0])->toContain(...$top)
        ->and($get('/audit')[0])->not->toContain('max-[599.98px]:pt-3');

    // the support sign-ins (lvl1): ⌂ › Đăng nhập hỗ trợ, stepping aside below 600px and on a short landscape screen
    [$classes, $support] = $get('/support');
    expect(trim((string) $support?->querySelector('[aria-current="page"]')?->textContent))->toBe(__('admin.platform_support'))
        ->and(platformShellClasses($support))->toContain('max-[599.98px]:hidden', '[@media(max-height:500px)]:hidden')
        ->and($classes)->toContain(...$top);

    // a page outside the menu is named by its title, at every width; a settings screen draws its own trail
    [$classes, $notifications] = $get('/notifications');
    expect(trim((string) $notifications?->querySelector('[aria-current="page"]')?->textContent))->toBe(__('admin.notifications'))
        ->and(platformShellClasses($notifications))->not->toContain('max-[599.98px]:hidden')
        ->and($classes)->not->toContain('max-[599.98px]:pt-3')
        ->and($get('/settings/email')[1])->toBeNull();
});

it('keeps the plans screen off the short head for an operator who cannot add a plan', function (): void {
    app()->setLocale('vi');
    $host = (string) config('tenancy.platform_host');
    $operator = User::factory()->withAuthenticatorApp()->create();
    // support may open the console but not edit plans
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $html = (string) $this->actingAs($operator->fresh())->withSession(['locale' => 'vi'])->get("http://{$host}/plans")->assertOk()->getContent();
    [$classes] = shellMainAndTrail($html);

    // no «Thêm gói» for this operator, so no «+ Thêm» short head (board 30, shell `(on && short) || lvl1`)
    expect($html)->not->toContain(route('platform.plans.create'))
        ->and($classes)->not->toContain('max-[599.98px]:pt-3');
});
