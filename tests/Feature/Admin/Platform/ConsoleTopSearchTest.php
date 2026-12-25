<?php

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\Element;
use Dom\HTMLDocument;

/*
 * The top bar's search (design board 01) on the platform console: the part the website admin has, with the
 * console's own addresses and words, for whoever the console's results page lets in. What the part itself
 * draws is TopbarSearchQuickTest's, what it does in the browser tests/js/admin-search-quick.test.mjs's, and
 * what the console's search answers PlatformSearchTest's.
 */

/**
 * «Thông báo» on the console, a cold request on warm caches: 3 for the frame, as before the bar had a search,
 * and 2 for the page: its list, and its tab counts in one statement (the bell takes its number from them).
 */
const CTS_BUDGET_PAGE = 5;

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
});

function ctsUrl(string $path): string
{
    return 'http://'.config('tenancy.platform_host').$path;
}

function ctsOperator(string $role = 'super_admin', bool $withApp = true): User
{
    $factory = User::factory();
    $user = ($withApp ? $factory->withAuthenticatorApp() : $factory)->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function ctsDom(object $test, User $user, string $path, string $locale = 'vi'): HTMLDocument
{
    return HTMLDocument::createFromString(
        (string) $test->actingAs($user)->withSession(['locale' => $locale])->get(ctsUrl($path))->assertOk()->getContent(),
        LIBXML_NOERROR,
    );
}

function ctsOne(HTMLDocument $dom, string $selector): Element
{
    $element = $dom->querySelector($selector);
    expect($element)->toBeInstanceOf(Element::class, "missing: {$selector}");
    assert($element instanceof Element);

    return $element;
}

it('puts the search on the console\'s bar, at the console\'s own addresses', function (string $role): void {
    $dom = ctsDom($this, ctsOperator($role), '/notifications');

    $root = ctsOne($dom, 'header [x-data="bsTopSearch"]');
    expect($dom->querySelectorAll('[x-data="bsTopSearch"]'))->toHaveCount(1)
        ->and($root->getAttribute('data-quick'))->toBe(route('platform.search.quick'))
        ->and($root->getAttribute('data-all'))->toBe(route('platform.search'));

    // the magnifier of phones leads the right cluster, as on a website's admin
    $trigger = ctsOne($dom, 'header #admin-search-trigger');
    expect((string) $trigger->getAttribute('class'))->toContain('sm:hidden')->toContain('any-pointer-coarse:size-hit')
        ->and($trigger->previousElementSibling)->toBeNull();
})->with(['super_admin', 'support', 'billing']);

it('speaks of what the console searches: customers, websites, staff and screens', function (): void {
    $dom = ctsDom($this, ctsOperator(), '/notifications');

    $input = ctsOne($dom, 'header input[x-ref="input"]');
    expect($input->getAttribute('placeholder'))->toBe('Ví dụ: tên khách hàng, tên miền')
        ->and(explode('|', (string) $input->getAttribute('data-placeholders')))->toBe(['Ví dụ: tên khách hàng, tên miền', 'Tìm kiếm…', 'Tìm…']);

    $hint = ctsOne($dom, 'header [x-show="drop"] [x-show="status === \'hint\'"]');
    expect(trim((string) $hint->textContent))->toBe('Tìm trong khách hàng, website, nhân sự vận hành và các màn của nền tảng. Ví dụ: tên khách hàng, tên miền.');

    $words = json_decode((string) ctsOne($dom, '[x-data="bsTopSearch"]')->getAttribute('data-quick-text'), true);
    expect($words['sites'])->toBe([
        'active' => 'Đang chạy', 'provisioning' => 'Đang chuẩn bị', 'suspended' => 'Tạm ngưng', 'archived' => 'Lưu trữ', 'paused' => __('admin.psites.status_paused', [], 'vi'),
    ])->and($words)->toHaveKeys(['found', 'none', 'error', 'wait'])
        // no website content is searched here, so none of its words is sent
        ->and($words)->not->toHaveKey('status')->not->toHaveKey('post');

    // every tile and state icon a console row can ask for is drawn once
    foreach (['screen', 'customer', 'site', 'staff', 'loading', 'offline', 'retry', 'wait'] as $kind) {
        expect($dom->querySelectorAll('symbol#admin-search-ic-'.$kind.' > path')->length)->toBeGreaterThan(0, $kind);
    }
});

it('speaks the reader\'s language', function (): void {
    $input = ctsOne(ctsDom($this, ctsOperator(), '/notifications', 'en'), 'header input[x-ref="input"]');

    expect($input->getAttribute('placeholder'))->toBe('E.g. a customer\'s name, a domain name');
});

it('keeps the search inside the console\'s frame on an error page too', function (): void {
    $html = (string) $this->actingAs(ctsOperator())->get(ctsUrl('/sites/01JZZZZZZZZZZZZZZZZZZZZZZZ'))->assertNotFound()->getContent();

    expect($html)->toContain('id="platform-sidebar"')->toContain('data-quick="'.route('platform.search.quick').'"');
});

it('shows no search on the console\'s sign-in screen', function (): void {
    $html = (string) $this->get(ctsUrl('/login'))->assertOk()->getContent();

    expect($html)->not->toContain('bsTopSearch')->not->toContain('admin-search-trigger')->not->toContain(route('platform.search.quick'));
});

it('shows no search to staff the results page sends away: the authenticator app is not on yet', function (): void {
    $html = (string) $this->actingAs(ctsOperator(withApp: false))->get(ctsUrl('/account'))->assertOk()->getContent();

    expect($html)->toContain('id="platform-sidebar"')
        ->not->toContain('bsTopSearch')->not->toContain('admin-search-trigger');
});

it('shows no search to a member with no platform role, on the refusal page or in the frame itself', function (): void {
    $member = User::factory()->withAuthenticatorApp()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'admin', ['users.manage', 'entries.view']));
    $member = $member->fresh();

    $refused = (string) $this->actingAs($member)->get(ctsUrl('/notifications'))->assertForbidden()->getContent();
    app(PlatformAccess::class)->forgetMemo();
    $frame = view('admin::layouts.platform', ['slot' => ''])->render();

    expect($frame)->toContain('<header')
        ->and($refused.$frame)->not->toContain('bsTopSearch')->not->toContain('admin-search-trigger')
        ->and($frame)->toContain('data-bs-lazy="bsBell"')->not->toContain('admin.platform.notification-bell'); // the bell is still: it asks a server nothing
});

it('leaves a website\'s bar on the website\'s own addresses', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $html = (string) $this->actingAs($user->fresh())->get('http://a.test/admin/content')->assertOk()->getContent();
    $root = ctsOne(HTMLDocument::createFromString($html, LIBXML_NOERROR), 'header.admin-topbar [x-data="bsTopSearch"]');

    expect($root->getAttribute('data-quick'))->toBe(route('admin.search.quick'))
        ->and($root->getAttribute('data-all'))->toBe(route('admin.search'))
        ->and($html)->not->toContain(route('platform.search'));
});

it('reads nothing more for the search when a console page opens', function (): void {
    $operator = ctsOperator();
    $this->actingAs($operator)->get(ctsUrl('/notifications'))->assertOk(); // warm the shared caches
    app(PlatformAccess::class)->forgetMemo();

    $queries = countQueries(fn () => $this->actingAs($operator)->get(ctsUrl('/notifications'))->assertOk());

    expect($queries)->toBeLessThanOrEqual(CTS_BUDGET_PAGE);
});
