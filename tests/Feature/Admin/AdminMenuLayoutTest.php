<?php

declare(strict_types=1);

use App\Modules\Admin\Theme\AdminChromeResolver;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\Element;
use Dom\HTMLDocument;

/*
 * The menu's three layouts (vertical, horizontal, twocolumn): the website's default, the member's own choice over
 * it, and one menu in the page whatever the layout. The shapes themselves are CSS and tests/js/admin-menu-layouts.
 */
beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

function amlOwner(?string $layout = null): User
{
    $owner = User::factory()->create($layout === null ? [] : ['preferences' => ['theme' => ['layout' => $layout]]]);
    app(Tenancy::class)->enter(1, fn () => grantRole($owner, 'owner', ['settings.manage', 'entries.view', 'entries.create', 'users.manage']));

    return $owner->fresh();
}

function amlPage(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

it('prints the member\'s layout on the page, else the default for a value it does not know', function (string $stored, string $shown): void {
    $this->actingAs(amlOwner($stored))->get('http://a.test/admin')->assertOk()->assertSee('data-layout="'.$shown.'"', false);
})->with([
    ['horizontal', 'horizontal'],
    ['twocolumn', 'twocolumn'],
    ['diagonal', 'vertical'],
]);

it('saves a member\'s own layout and refuses an unknown one', function (): void {
    $owner = amlOwner();

    $this->actingAs($owner)->postJson('http://a.test/admin/theme-preference', ['layout' => 'horizontal'])
        ->assertOk()->assertJsonPath('attributes.data-layout', 'horizontal');
    $this->postJson('http://a.test/admin/theme-preference', ['layout' => 'diagonal'])->assertUnprocessable();

    expect($owner->fresh()->preferences['theme']['layout'])->toBe('horizontal');
});

it('has no layout on the platform console', function (): void {
    expect(AdminChromeResolver::FIELDS['layout'])->toBe(['vertical', 'horizontal', 'twocolumn'])
        ->and(AdminChromeResolver::PLATFORM_FIELDS)->not->toContain('layout');
});

it('draws every entry once in every layout', function (string $layout): void {
    $dom = amlPage((string) $this->actingAs(amlOwner($layout))->get('http://a.test/admin/users')->assertOk()->getContent());
    $links = array_map(static fn (Element $a): string => (string) $a->getAttribute('href'), iterator_to_array($dom->querySelectorAll('#admin-sidebar nav a[href]')));

    expect($links)->not->toBeEmpty()->toBe(array_values(array_unique($links)))
        ->and($dom->querySelectorAll('#admin-sidebar [aria-current]')->length)->toBe(1)
        ->and($dom->querySelectorAll('[data-nav-more] li')->length)->toBe(0);
})->with(['vertical', 'horizontal', 'twocolumn']);

it('opens the second column on a page whose entry has a list, with that entry chosen and named', function (): void {
    $dom = amlPage((string) $this->actingAs(amlOwner('twocolumn'))->get('http://a.test/admin/content')->assertOk()->getContent());
    $chosen = $dom->querySelectorAll('#admin-sidebar nav > ul > li[data-chosen]');

    expect($dom->querySelector('#admin-sidebar')?->hasAttribute('data-column'))->toBeTrue()
        ->and($chosen->length)->toBe(1)
        ->and($chosen[0]->querySelector('ul a[aria-current]'))->not->toBeNull()
        ->and(trim((string) $dom->querySelector('.nav-column-title')?->textContent))->toBe($chosen[0]->querySelector('button')?->getAttribute('aria-label'));
});

it('leaves the second column out on a page whose entry has no list', function (): void {
    $dom = amlPage((string) $this->actingAs(amlOwner('twocolumn'))->get('http://a.test/admin/users')->assertOk()->getContent());

    expect($dom->querySelector('#admin-sidebar')?->hasAttribute('data-column'))->toBeFalse()
        ->and($dom->querySelectorAll('#admin-sidebar li[data-chosen]')->length)->toBe(0)
        ->and($dom->querySelector('#admin-sidebar nav > ul > li > a[aria-current]'))->not->toBeNull();
});

it('offers the three layouts in the member\'s look panel, and holds the side menu\'s choices for the layouts that have one', function (): void {
    $dom = amlPage((string) $this->actingAs(amlOwner())->get('http://a.test/admin')->assertOk()->getContent());

    expect($dom->querySelector('[role="radiogroup"][aria-labelledby="cz-layout-h"] template')?->getAttribute('x-for'))->toContain('vertical')->toContain('horizontal')->toContain('twocolumn')
        ->and($dom->querySelector('fieldset.cz-side')?->getAttribute(':disabled'))->toBe('$store.adminTheme.sideHeld')
        ->and($dom->querySelector('fieldset.cz-side [aria-labelledby="cz-size-h"]'))->not->toBeNull()
        ->and($dom->querySelector('fieldset.cz-side [aria-labelledby="cz-sidebar-h"]'))->not->toBeNull();
});

it('says on the menu button whether the menu or the second column is open, and what a press does', function (array $theme, string $page, string $expanded, string $name): void {
    $owner = amlOwner();
    $owner->forceFill(['preferences' => ['theme' => $theme]])->save();
    $dom = amlPage((string) $this->actingAs($owner->fresh())->withSession(['locale' => 'vi'])->get('http://a.test'.$page)->assertOk()->getContent());
    $button = $dom->querySelector('header .topbar-fold');

    expect($button?->getAttribute('aria-expanded'))->toBe($expanded)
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
    $this->actingAs($owner)->postJson('http://a.test/admin/theme-preference', ['sidebar_size' => 'sm'])->assertOk();

    $this->actingAs($owner->fresh())->get('http://a.test/admin/content')->assertOk()
        ->assertSee('data-layout="twocolumn"', false)->assertSee('data-sidebar-size="sm"', false);

    // the second column stands beside the page only at full size
    $css = (string) file_get_contents(resource_path('css/admin-chrome.css'));
    expect(substr_count($css, "[data-layout='twocolumn']:not([data-sidebar-size='sm'], [data-sidebar-fold]) .admin-"))->toBe(3)
        ->and($css)->not->toContain("[data-layout='twocolumn'] .admin-sidebar[data-column] ");
});

it('marks the menu button for a member whose menu has no list, so two columns leave it out', function (): void {
    $member = User::factory()->create(['preferences' => ['theme' => ['layout' => 'twocolumn']]]);
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'members-only', ['users.manage']));
    $dom = amlPage((string) $this->actingAs($member->fresh())->get('http://a.test/admin/users')->assertOk()->getContent());

    expect($dom->querySelectorAll('#admin-nav > ul > li')->length)->toBeGreaterThan(0)
        ->and($dom->querySelectorAll('#admin-nav > ul > li > div > button')->length)->toBe(0)
        ->and($dom->querySelector('header .topbar-fold')?->hasAttribute('data-no-lists'))->toBeTrue()
        ->and((string) file_get_contents(resource_path('css/admin-chrome.css')))->toContain('.topbar-fold[data-no-lists] { display: none; }');
});
