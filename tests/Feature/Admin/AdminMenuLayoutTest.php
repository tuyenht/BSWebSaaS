<?php

declare(strict_types=1);

use App\Modules\Admin\Theme\AdminChromeResolver;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;

/*
 * The menu's three layouts (vertical, horizontal, twocolumn): the website's default, the member's own choice over
 * it, and one menu in the page whatever the layout. The shapes themselves are CSS and tests/js/admin-menu-layouts.
 * The website is provisioned as a real one: its content sections are the menu's lists, «Thành viên» an entry without one.
 */
beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement(
        'truncate tenant_probes, site_profile_translations, site_profiles, site_settings,
         platform_settings, site_locales, site_modules, content_sections, domains, sites, tenants,
         tenant_users, users restart identity cascade'
    );
    truncateRbac();
    $this->artisan('rbac:sync')->assertSuccessful();

    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'Demo', siteName: 'Demo', hostname: 'demo.platform.test',
        ownerEmail: 'owner@demo.test', ownerName: 'Demo Owner',
        ownerPassword: 'a-strong-password', locales: ['vi'], modules: ['cms', 'media', 'users'],
    ));
    app(TeamContext::class)->forget();
});

function amlOwner(?string $layout = null): User
{
    $owner = User::query()->where('email', 'owner@demo.test')->firstOrFail();
    if ($layout !== null) {
        $owner->forceFill(['preferences' => ['theme' => ['layout' => $layout]]])->save();
    }

    return $owner->fresh();
}

/** The entries of the menu that have a list of their own. */
function amlLists(HTMLDocument $dom): int
{
    return $dom->querySelectorAll('#admin-nav > ul > li > div > ul')->length;
}

function amlPage(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

it('prints the member\'s layout on the page, else the default for a value it does not know', function (string $stored, string $shown): void {
    $this->actingAs(amlOwner($stored))->get('http://demo.platform.test/admin')->assertOk()->assertSee('data-layout="'.$shown.'"', false);
})->with([
    ['horizontal', 'horizontal'],
    ['twocolumn', 'twocolumn'],
    ['diagonal', 'vertical'],
]);

it('saves a member\'s own layout and refuses an unknown one', function (): void {
    $owner = amlOwner();

    $this->actingAs($owner)->postJson('http://demo.platform.test/admin/theme-preference', ['layout' => 'horizontal'])
        ->assertOk()->assertJsonPath('attributes.data-layout', 'horizontal');
    $this->postJson('http://demo.platform.test/admin/theme-preference', ['layout' => 'diagonal'])->assertUnprocessable();

    expect($owner->fresh()->preferences['theme']['layout'])->toBe('horizontal');
});

it('has no layout on the platform console', function (): void {
    expect(AdminChromeResolver::FIELDS['layout'])->toBe(['vertical', 'horizontal', 'twocolumn'])
        ->and(AdminChromeResolver::PLATFORM_FIELDS)->not->toContain('layout');
});

it('draws every entry once in every layout', function (string $layout): void {
    $dom = amlPage((string) $this->actingAs(amlOwner($layout))->get('http://demo.platform.test/admin/users')->assertOk()->getContent());
    $links = array_map(static fn (Element $a): string => (string) $a->getAttribute('href'), iterator_to_array($dom->querySelectorAll('#admin-sidebar nav a[href]')));

    expect($links)->not->toBeEmpty()->toBe(array_values(array_unique($links)))
        ->and(amlLists($dom))->toBeGreaterThan(1)
        ->and($dom->querySelectorAll('#admin-sidebar [aria-current]')->length)->toBe(1)
        ->and($dom->querySelectorAll('[data-nav-more] li')->length)->toBe(0);
})->with(['vertical', 'horizontal', 'twocolumn']);

it('opens the second column on a page whose entry has a list, with that entry chosen and named', function (): void {
    $dom = amlPage((string) $this->actingAs(amlOwner('twocolumn'))->get('http://demo.platform.test/admin/content')->assertOk()->getContent());
    $chosen = $dom->querySelectorAll('#admin-sidebar nav > ul > li[data-chosen]');

    expect($dom->querySelector('#admin-sidebar')?->hasAttribute('data-column'))->toBeTrue()
        ->and($chosen->length)->toBe(1)
        ->and($chosen[0]->querySelector('ul a[aria-current]'))->not->toBeNull()
        ->and(trim((string) $dom->querySelector('.nav-column-title')?->textContent))->toBe($chosen[0]->querySelector('button')?->getAttribute('aria-label'));
});

it('closes a second column over the page by a second press where the menu button was, never by going to the dashboard', function (): void {
    $dom = amlPage((string) $this->actingAs(amlOwner('twocolumn'))->get('http://demo.platform.test/admin')->assertOk()->getContent());
    $column = $dom->querySelector('#admin-sidebar .nav-column');

    // the logo and the name fill what lies over the top bar, with or without a band above it; the list is outside
    expect($column?->getAttribute('@click'))->toBe('column && close()')
        ->and(array_map(static fn (Element $part): string => (string) $part->getAttribute('class'), iterator_to_array($column->children)))->toBe(['nav-column-logo', 'nav-column-title'])
        ->and($column->querySelector('.nav-column-logo > a'))->not->toBeNull()
        ->and(file_get_contents(resource_path('css/admin-chrome.css')))->toContain('.admin-sidebar[data-column-over] .nav-column-logo > a { pointer-events: none; }');
});

it('leaves the second column out on a page whose entry has no list', function (): void {
    $dom = amlPage((string) $this->actingAs(amlOwner('twocolumn'))->get('http://demo.platform.test/admin/users')->assertOk()->getContent());

    expect(amlLists($dom))->toBeGreaterThan(1)
        ->and($dom->querySelector('#admin-sidebar')?->hasAttribute('data-column'))->toBeFalse()
        // no list is chosen, so no room is kept for one until the member asks for it
        ->and($dom->querySelector('#admin-sidebar')?->getAttribute(':data-column'))->toBe("group !== '' ? '' : null")
        ->and($dom->querySelectorAll('#admin-sidebar li[data-chosen]')->length)->toBe(0)
        ->and($dom->querySelector('#admin-sidebar nav > ul > li > a[aria-current]'))->not->toBeNull();
});

it('offers the three layouts in the member\'s look panel, and holds the side menu\'s choices for the layouts that have one', function (): void {
    $dom = amlPage((string) $this->actingAs(amlOwner())->get('http://demo.platform.test/admin')->assertOk()->getContent());

    expect($dom->querySelector('[role="radiogroup"][aria-labelledby="cz-layout-h"] template')?->getAttribute('x-for'))->toContain('vertical')->toContain('horizontal')->toContain('twocolumn')
        ->and($dom->querySelector('fieldset.cz-side')?->getAttribute(':disabled'))->toBe('$store.adminTheme.sideHeld')
        ->and($dom->querySelector('fieldset.cz-side [aria-labelledby="cz-size-h"]'))->not->toBeNull()
        ->and($dom->querySelector('fieldset.cz-side [aria-labelledby="cz-sidebar-h"]'))->not->toBeNull();
});

it('says on the menu button whether the menu or the second column is open, and what a press does', function (array $theme, string $page, string $expanded, string $name): void {
    $owner = amlOwner();
    $owner->forceFill(['preferences' => ['theme' => $theme]])->save();
    $dom = amlPage((string) $this->actingAs($owner->fresh())->withSession(['locale' => 'vi'])->get('http://demo.platform.test'.$page)->assertOk()->getContent());
    $button = $dom->querySelector('header .topbar-fold');

    expect(amlLists($dom))->toBeGreaterThan(1)
        ->and($button?->getAttribute('aria-expanded'))->toBe($expanded)
        ->and($button?->getAttribute(':aria-expanded'))->toBe("menuShown ? 'true' : 'false'")
        ->and($button?->getAttribute('aria-label'))->toBe($name)
        ->and((string) $button?->getAttribute(':aria-label'))->toStartWith('menuShown ? ')
        ->and($dom->querySelectorAll('#'.$button?->getAttribute('aria-controls'))->length)->toBe(1)
        ->and($button?->hasAttribute('data-no-lists'))->toBeFalse();
})->with([
    'full menu' => [['layout' => 'vertical'], '/admin/content', 'true', 'Thu gọn menu'],
    'compact menu' => [['layout' => 'vertical', 'sidebar_size' => 'sm'], '/admin/content', 'false', 'Mở rộng menu'],
    'second column' => [['layout' => 'twocolumn'], '/admin/content', 'true', 'Thu gọn menu'],
    'second column on a compact menu' => [['layout' => 'twocolumn', 'sidebar_size' => 'sm'], '/admin/content', 'false', 'Mở rộng menu'],
    'a page whose entry has no list' => [['layout' => 'twocolumn'], '/admin/users', 'false', 'Mở rộng menu'],
]);

it('keeps the compact size on the next page in two columns, so the first paint shows icons only', function (): void {
    $owner = amlOwner('twocolumn');
    $this->actingAs($owner)->postJson('http://demo.platform.test/admin/theme-preference', ['sidebar_size' => 'sm'])->assertOk();

    $this->actingAs($owner->fresh())->get('http://demo.platform.test/admin/content')->assertOk()
        ->assertSee('data-layout="twocolumn"', false)->assertSee('data-sidebar-size="sm"', false);

    // the second column stands beside the page only at full size
    $css = (string) file_get_contents(resource_path('css/admin-chrome.css'));
    expect(substr_count($css, "[data-layout='twocolumn']:not([data-sidebar-size='sm'], [data-sidebar-fold]) .admin-"))->toBe(3)
        ->and($css)->not->toContain("[data-layout='twocolumn'] .admin-sidebar[data-column] ");
});

it('marks the menu button for a member whose menu has no list, so two columns leave it out', function (): void {
    $member = User::factory()->create(['preferences' => ['theme' => ['layout' => 'twocolumn']]]);
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'members-only', ['users.manage']));
    $dom = amlPage((string) $this->actingAs($member->fresh())->get('http://demo.platform.test/admin/users')->assertOk()->getContent());
    $this->flushSession(); // another person signs in: nothing of the member's session stays
    app('livewire')->flushState();
    app(TeamContext::class)->forget();
    $owners = amlPage((string) $this->actingAs(amlOwner('twocolumn'))->get('http://demo.platform.test/admin/users')->assertOk()->getContent());

    // the same page of the same website: the owner's menu has lists, this member's has none
    expect(amlLists($owners))->toBeGreaterThan(1)
        ->and($owners->querySelector('header .topbar-fold')?->hasAttribute('data-no-lists'))->toBeFalse()
        ->and($dom->querySelectorAll('#admin-nav > ul > li')->length)->toBeGreaterThan(0)
        ->and(amlLists($dom))->toBe(0)
        ->and($dom->querySelector('header .topbar-fold')?->hasAttribute('data-no-lists'))->toBeTrue()
        ->and((string) file_get_contents(resource_path('css/admin-chrome.css')))->toContain('.topbar-fold[data-no-lists] { display: none; }');
});

it('puts a list\'s selection bar under a menu that lies over the page, in the drawer and the second column alike', function (): void {
    $aside = amlPage((string) $this->actingAs(amlOwner('twocolumn'))->get('http://demo.platform.test/admin/content')->assertOk()->getContent())->querySelector('.admin-shell-wrapper > .admin-sidebar');

    // the menu is a dialog exactly while it lies over the page; the stylesheet follows that
    expect($aside?->getAttribute(':role'))->toBe("(open && mobile) || column ? 'dialog' : null")
        ->and((string) file_get_contents(resource_path('css/admin-chrome.css')))
        ->toContain(".admin-shell-wrapper:has(> .admin-sidebar[role='dialog']) [data-bulk-bar] { z-index: 19; }");
});

it('draws the chosen entry of the horizontal menu as a line under it, not as the bar of the vertical menu', function (): void {
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(resource_path('css/admin-chrome.css'))), $found, PREG_SET_ORDER);
    // The declarations of the horizontal layout's rules whose selector ends as asked.
    $rules = static fn (string $end): string => implode(' ', array_column(array_filter($found, static fn (array $rule): bool => str_contains($rule[1], "data-layout='horizontal'") && str_ends_with(trim($rule[1]), $end)), 2));
    $chosen = '.nav-more > button):is(.is-trail, a[aria-current])';

    expect($rules($chosen))->toContain('box-shadow: none')->toContain('background-color: transparent')
        ->and($rules($chosen.'::before'))->toContain('border-block-end: 3px solid')->toContain('var(--row-pad)')
        // The fill of an open entry stops at the row: a group's name inside «Khác» is no control.
        ->and($rules(':is(ul > li[data-drop] > div > button, .nav-more[data-drop] > button)'))->toContain('background-color: var(--color-sidebar-active)')
        // The list opens clear of the line, and the pointer can cross to it.
        ->and($rules(':is(li[data-drop] > div, .nav-more[data-drop]) > ul'))->toContain('calc(100% + 10px)')
        ->and($rules('[data-drop]::after'))->toContain('height: 12px')
        // A list's chosen entry: bold, without the bar.
        ->and($rules('nav :is(ul ul, .nav-more) a[aria-current]'))->toContain('box-shadow: none')->toContain('font-weight: 600');
});
