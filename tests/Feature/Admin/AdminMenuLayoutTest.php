<?php

declare(strict_types=1);

use App\Modules\Admin\Theme\AdminChromeResolver;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * The menu's three layouts (vertical, horizontal, twocolumn): the website's default, the member's own choice over
 * it, and one menu in the page whatever the layout. The shapes themselves are CSS and tests/js/admin-menu-layouts.
 */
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
        ->and($dom->querySelector('fieldset.cz-side')?->getAttribute(':disabled'))->toContain("=== 'horizontal'")
        ->and($dom->querySelector('fieldset.cz-side [aria-labelledby="cz-size-h"]'))->not->toBeNull()
        ->and($dom->querySelector('fieldset.cz-side [aria-labelledby="cz-sidebar-h"]'))->not->toBeNull();
});
