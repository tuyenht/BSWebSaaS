<?php

use App\Modules\Admin\Errors\ErrorReference;
use App\Modules\Admin\Http\Middleware\EnforceSupportSession;
use App\Modules\Admin\Http\Middleware\RecordAdminVisit;
use App\Modules\Admin\Http\Middleware\RequireConsoleAuthenticator;
use App\Modules\Admin\Http\Middleware\RestrictAdminAddress;
use App\Modules\Admin\Http\Middleware\ResumePausedSite;
use App\Modules\Admin\Http\Middleware\TrackSignedInDevice;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Http\Middleware\SetCurrentSite;
use App\Modules\Tenancy\Models\SiteSetting;
use Dom\HTMLDocument;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Js;
use Illuminate\Support\Str;

/*
 * The admin's error pages (design board 25 "Trang lỗi quản trị"): every fault on the admin plane
 * shows one plain state in the member's admin language — inside the admin frame for a member, on a
 * page of its own otherwise — with no exception text, stack or raw id; the storefront keeps its own.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    config(['app.debug' => false]);

    // Faults on demand, behind the tenant admin's own middleware (non-fallback routes, so they win
    // over the unknown-address catch-all).
    $stack = ['web', SetCurrentSite::class, 'site.active', 'auth', 'auth.session', 'tenant.member'];
    Route::middleware($stack)->prefix('admin/_fault')->group(function (): void {
        Route::get('/boom', fn () => throw new RuntimeException('secret detail: SQLSTATE users.id=4242 /app/Secret.php'));
        Route::get('/token', fn () => throw new TokenMismatchException('CSRF token mismatch.'));
        Route::get('/busy', fn () => throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => 42]));
        Route::get('/down', fn () => abort(503));
        Route::get('/shop', fn () => 'never')->middleware('module:catalog');
    });
});

function errorMember(string $role = 'editor', array $permissions = ['entries.view']): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, $role, $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** The headers a browser sends when the member opens an address (a top-level navigation). */
function navigation(): array
{
    return ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'];
}

/** The short reference a 500 page shows. */
function shownReference(string $html): string
{
    $set = ErrorReference::ALPHABET;
    expect(preg_match('/<b aria-label="[^"]+">(['.$set.']{3}-['.$set.']{3})<\/b>/u', $html, $match))->toBe(1);

    return $match[1];
}

function siteStatus(string $status): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $status]);
}

/** Nothing of the fault's own text, the code path or a raw id reaches the page. */
function assertNoLeak(string $html): void
{
    foreach (['secret detail', 'SQLSTATE', 'Secret.php', 'RuntimeException', 'Stack trace', '#0 /'] as $internal) {
        expect($html)->not->toContain($internal);
    }
    // as a number of its own: the page also carries the time in milliseconds, which may hold the four digits
    expect($html)->not->toMatch('/(?<!\d)4242(?!\d)/');
}

/** The page without the support link of the «website paused» box, which every page of the admin's frame carries. */
function errorPageWithoutSiteClosedBox(string $html): string
{
    return (string) preg_replace('#<template x-if="kind === \'closed\'">.*?</template>#s', '', $html);
}

it('shows "no permission" inside the admin frame with the member\'s role and who may', function (): void {
    $this->travelTo('2026-12-28 02:17:30'); // a time whose digits hold the id the leak check looks for
    errorMember('editor', ['menus.manage']);
    $member = errorMember('media-only', ['media.view']);

    $html = $this->actingAs($member)->get('http://a.test/admin/menus')
        ->assertForbidden()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->getContent();

    expect($html)
        ->toContain('data-te-page="noperm"')
        ->toContain(e(__('errors.noperm.title', ['screen' => __('admin.menu_builder')])))
        ->toContain(e(__('errors.noperm.line', ['role' => 'media-only'])))
        ->toContain('te-chip')
        ->toContain('editor')
        ->toContain(__('errors.back_dashboard'))
        ->toContain('href="'.route('admin.dashboard').'"')
        ->toContain('bsSession(')           // the admin frame is drawn around it
        ->toContain('data-brand-at="17984242')
        ->not->toContain('te-out');
    assertNoLeak($html);
});

it('shows a stranger "no permission" on a page of its own, naming nobody', function (): void {
    errorMember('editor', ['entries.view']);
    $stranger = User::factory()->create();

    $html = $this->actingAs($stranger)->get('http://a.test/admin')->assertForbidden()->getContent();

    expect($html)
        ->toContain('te-out')
        ->toContain('data-te-page="noperm"')
        ->toContain(e(__('errors.noperm.line_plain')))
        ->not->toContain('te-chip')
        ->not->toContain('bsSession(');
});

it('keeps sending a guest to the sign-in', function (): void {
    $this->get('http://a.test/admin/content')->assertRedirect('http://a.test/admin/login');
});

it('speaks the member\'s admin language', function (): void {
    $member = errorMember('media-only', ['media.view']);

    $html = $this->actingAs($member)->withSession(['locale' => 'en'])->get('http://a.test/admin/menus')
        ->assertForbidden()->getContent();

    $en = json_decode((string) file_get_contents(lang_path('en.json')), true);
    expect($html)->toContain(e(str_replace(':screen', $en['admin.menu_builder'], $en['errors.noperm.title'])));
});

it('shows "not found" with the trash and the list for a member who may delete', function (): void {
    $member = errorMember('editor', ['entries.view', 'entries.edit.any', 'entries.delete.any']);

    $html = $this->actingAs($member)->get('http://a.test/admin/content/01JZZZZZZZZZZZZZZZZZZZZZZZ/edit')
        ->assertNotFound()->getContent();

    expect($html)
        ->toContain('data-te-page="notfound"')
        ->toContain(e(__('errors.notfound.title')))
        ->toContain(__('errors.notfound.trash'))
        ->toContain('tab=trash')
        ->toContain(__('errors.notfound.list'))
        ->toContain('bsSession(')
        ->not->toContain('01JZZZZZZZZZZZZZZZZZZZZZZZ');
});

it('sends an unknown admin address to Tổng quan with a notice', function (): void {
    $member = errorMember();

    $this->actingAs($member)->withHeaders(navigation())->get('http://a.test/admin/khong-co-trang-nay')
        ->assertRedirect(route('admin.dashboard'))
        ->assertSessionHas('admin.notice', __('errors.unknown_address'));
    $this->flushHeaders();

    $this->actingAs($member)->withSession(['admin.notice' => __('errors.unknown_address')])
        ->get('http://a.test/admin')->assertOk()
        // The notice rides in the guard's @js config (JSON.parse('{…}')): look for its "notice" pair.
        ->assertSee(substr(Js::from(['notice' => __('errors.unknown_address')])->toHtml(), strlen("JSON.parse('{"), -strlen("}')")), false);
});

it('answers an unknown admin address with "not found" for a guest and "no permission" for a stranger', function (): void {
    errorMember();

    $html = $this->withHeaders(navigation())->get('http://a.test/admin/khong-co-trang-nay')->assertNotFound()->getContent();
    expect($html)->toContain('data-te-page="notfound"')->toContain('href="'.route('admin.login').'"');

    $this->actingAs(User::factory()->create())->get('http://a.test/admin/khong-co-trang-nay')->assertForbidden();
});

it('treats a wire:navigate click to an unknown address as a page the member opened', function (): void {
    $member = errorMember();

    $this->actingAs($member)->withHeaders(['X-Livewire-Navigate' => '1', 'Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty'])
        ->get('http://a.test/admin/khong-co-trang-nay')
        ->assertRedirect(route('admin.dashboard'))
        ->assertSessionHas('admin.notice', __('errors.unknown_address'));
});

it('leaves no notice behind for an address the browser asks for on its own', function (array $headers): void {
    $member = errorMember();

    $this->actingAs($member)->withHeaders($headers)->get('http://a.test/admin/apple-touch-icon.png')
        ->assertNotFound()
        ->assertSessionMissing('admin.notice');
})->with([
    'no fetch headers' => [[]],
    'a fetch()' => [['Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty']],
    'an image' => [['Sec-Fetch-Mode' => 'no-cors', 'Sec-Fetch-Dest' => 'image']],
    'a frame' => [['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'iframe']],
]);

it('leaves existing routes to their own handlers ahead of the unknown-address pages', function (): void {
    $match = fn (string $url, string $method = 'GET') => app('router')->getRoutes()->match(Request::create($url, $method))->getName();
    $platform = 'http://'.config('tenancy.platform_host');

    expect($match('http://a.test/admin'))->toBe('admin.dashboard')
        ->and($match('http://a.test/admin/content'))->toBe('admin.entries.index')
        ->and($match('http://a.test/admin/nothing/here'))->toBe('admin.unknown')
        ->and($match($platform.'/tenants'))->toBe('platform.tenants.index')
        ->and($match($platform.'/nothing/here'))->toBe('platform.unknown')
        ->and($match('http://a.test/tin-tuc'))->not->toBe('admin.unknown');
});

it('shows a website that is not open as a page of its own, before sign-in too', function (string $status, string $key, string $title): void {
    $member = errorMember();
    siteStatus($status);

    // A guest is sent to the sign-in first, which is closed the same way.
    $guest = $this->get('http://a.test/admin/login')->assertForbidden()->getContent();
    $signedIn = $this->actingAs($member)->get('http://a.test/admin')->assertForbidden()->getContent();

    foreach ([$guest, $signedIn] as $html) {
        expect($html)
            ->toContain('te-out')
            ->toContain('data-te-page="'.$key.'"')
            ->toContain(e(__($title)));
        assertNoLeak($html);
    }
})->with([
    'suspended' => ['suspended', 'suspended', 'errors.suspended.title'],
    'archived' => ['archived', 'archived', 'errors.archived.title'],
    'provisioning' => ['provisioning', 'provisioning', 'errors.provisioning.title'],
]);

it('offers reload and support while a website is being set up', function (): void {
    siteStatus('provisioning');
    config(['support.phone' => '0900 000 111', 'support.zalo' => '0900000111', 'support.mailbox' => 'help@example.test']);

    $html = $this->get('http://a.test/admin/login')->assertForbidden()->getContent();

    expect($html)
        ->toContain('data-te-action="reload"')
        ->toContain('id="ho-tro"')
        ->toContain('href="tel:0900000111"')
        ->toContain('https://zalo.me/0900000111')
        ->toContain('mailto:help@example.test');
});

it('shows a module that is not on for this website', function (): void {
    $member = errorMember();

    $html = $this->actingAs($member)->get('http://a.test/admin/_fault/shop')->assertForbidden()->getContent();

    expect($html)
        ->toContain('data-te-page="lock"')
        ->toContain(e(__('errors.lock.title', ['module' => 'Sản phẩm'])))
        ->toContain('bsSession(');
});

it('shows "session expired" and comes back to the page after signing in', function (): void {
    $member = errorMember();

    $html = $this->actingAs($member)->withHeader('Referer', 'http://a.test/admin/content')
        ->get('http://a.test/admin/_fault/token')
        ->assertStatus(419)
        ->assertSessionHas('url.intended', 'http://a.test/admin/content')
        ->getContent();

    expect($html)
        ->toContain('te-out')
        ->toContain('data-te-page="expired"')
        ->toContain(e(__('errors.expired.title')))
        ->toContain('href="'.route('admin.login').'"')
        ->not->toContain('CSRF');
});

it('draws "session expired" for a device with no kept text, with the dialog\'s other states hidden for the browser to show', function (): void {
    $member = errorMember();

    $pages = [
        'form' => (string) $this->actingAs($member)->get('http://a.test/admin/_fault/token')->assertStatus(419)->getContent(),
        'livewire' => (string) $this->get('http://a.test/admin/session-expired')->assertOk()->getContent(),
    ];
    foreach ($pages as $html) {
        $flat = (string) preg_replace('/\s+/', ' ', $html);
        // the exit's addresses: the session's state, the user menu's sign-out, the sign-in with no page to come back to
        expect($flat)
            ->toContain('data-te-exit-state="'.route('admin.session.state').'"')
            ->toContain('data-te-exit-logout="'.route('admin.logout').'"')
            ->toContain('data-te-line-kept="'.e(__('errors.warn.ended_line_kept')).'"')
            ->toContain('data-te-line-wiped="'.e(__('errors.expired.wiped_line')).'"')
            // as for no kept text: the plain line, «Đăng nhập lại» shown, everything else hidden
            ->toContain('data-te-line>'.e(__('errors.expired.line')).'</p>')
            ->toMatch('/<a href="'.preg_quote(route('admin.login'), '/').'"[^>]*data-te-login(="")?[^>]*>/')
            ->not->toMatch('/<a href="'.preg_quote(route('admin.login'), '/').'"[^>]*\shidden/')
            ->toMatch('/<a href="'.preg_quote(route('admin.session.expired').'?signin=1', '/').'"[^>]*data-te-open-login[^>]*hidden/')
            ->toMatch('/<button[^>]*data-te-exit-ask[^>]*hidden[^>]*>.*?'.preg_quote(e(__('errors.warn.wipe_exit')), '/').'/')
            ->toMatch('/<div class="te-ask" role="group" aria-labelledby="te-ask-q" data-te-ask hidden>/')
            ->toContain('<b>'.e(__('errors.warn.wipe_exit_ask')).'</b> '.e(__('errors.warn.wipe_exit_note')))
            // the red line waits in a <template>: the browser inserts it on a failure, so it is announced
            ->toMatch('/<template data-te-ask-err><p class="te-werr" role="alert">.*?'.preg_quote(e(__('errors.warn.wipe_exit_failed')), '/').'.*?<\/p><\/template>/')
            ->not->toMatch('/<p[^>]*data-te-ask-err/')
            // the «Khôi phục» preview's time as the editor shows it: the site's zone and day format
            ->toContain('data-te-kept-zone="Asia/Ho_Chi_Minh" data-te-kept-format="auto"')
            ->toContain(e(__('admin.back')))
            ->toContain('data-te-idle="'.e(__('errors.warn.wipe_exit_go')).'" data-te-busy="'.e(__('errors.warn.wipe_busy')).'"')
            ->toMatch('/<div class="te-box" data-te-wiped hidden>.*?'.preg_quote(e(__('errors.warn.wiped')), '/').'/')
            ->toMatch('/<div class="te-box" data-te-restore hidden>.*?'.preg_quote(e(__('entries.ed.kept_restore')), '/').'/')
            ->toContain('data-te-tpl="'.e(__('errors.expired.restore_line', ['time' => '__T__'])).'"')
            // the red button is the danger one, «Quay lại» the plain one, «Xoá chữ và thoát» the quiet ghost
            ->toMatch('/<button[^>]*class="[^"]*bg-admin-danger-solid[^"]*"[^>]*data-te-ask-go/')
            ->not->toContain('CSRF');
        // the step that asks comes after the buttons, the previews after it
        expect(strpos($flat, 'data-te-ask '))->toBeGreaterThan((int) strpos($flat, 'data-te-exit-ask'))
            ->and(strpos($flat, 'data-te-wiped '))->toBeGreaterThan((int) strpos($flat, 'data-te-ask '))
            ->and(strpos($flat, 'data-te-restore '))->toBeGreaterThan((int) strpos($flat, 'data-te-wiped '));
    }

    // only "Phiên đã hết hạn" carries the exit
    $other = (string) $this->actingAs($member)->get('http://a.test/admin/_fault/busy')->getContent();
    expect($other)->not->toContain('data-te-exit-state')->not->toContain('data-te-ask');
});

it('gives "session expired" the website\'s own zone and day format for the «Khôi phục» preview\'s time', function (): void {
    errorMember();
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'timezone'], ['value' => ['tz' => 'America/New_York']]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'date_format'], ['value' => ['format' => 'mdy']]);
    });
    app()->forgetInstance(SiteTime::class);

    expect((string) $this->get('http://a.test/admin/session-expired')->assertOk()->getContent())
        ->toContain('data-te-kept-zone="America/New_York" data-te-kept-format="mdy"');
    // the console has no website: the platform's own zone, the storefront's own day format
    app()->forgetInstance(SiteTime::class);
    expect((string) $this->get('http://'.config('tenancy.platform_host').'/session-expired')->assertOk()->getContent())
        ->toContain('data-te-kept-zone="'.SiteTime::DEFAULT_ZONE.'" data-te-kept-format="auto"');
});

it('forgets the page to come back to when «Xoá và thoát» hears "signed out", so the next person here starts at the first page without opening the sign-in', function (): void {
    $member = errorMember();
    $url = 'http://a.test/admin/session/state';

    // the 419 page kept the member's page; the session then ended (signed out elsewhere, or it timed
    // out); the exit asks, the server says signed out (the text then goes)
    $this->actingAs($member)->withHeader('Referer', 'http://a.test/admin/content')->get('http://a.test/admin/_fault/token')
        ->assertStatus(419)->assertSessionHas('url.intended', 'http://a.test/admin/content');
    auth()->logout();
    $this->withHeaders(['X-Bs-Exit' => '1'])->getJson($url)->assertOk()->assertExactJson(['signedIn' => false, 'token' => null])
        ->assertSessionMissing('url.intended');
    // ?signin=1 is never opened: the next sign-in on this device lands on the first page
    $this->get('http://a.test/admin/login')->assertOk();
    expect(session('url.intended'))->toBeNull();

    // a plain read (no exit header: a link, a form, another tab's request) changes nothing
    $this->flushHeaders();
    session()->put('url.intended', 'http://a.test/admin/content');
    $this->getJson($url)->assertOk()->assertExactJson(['signedIn' => false, 'token' => null])
        ->assertSessionHas('url.intended', 'http://a.test/admin/content');
    $this->withHeaders(['X-Bs-Exit' => '0'])->getJson($url)->assertSessionHas('url.intended', 'http://a.test/admin/content');

    // still signed in: the answer forgets nothing (the sign-out that follows ends the whole session)
    $this->actingAs($member)->withHeaders(['X-Bs-Exit' => '1'])->getJson($url)->assertOk()->assertJson(['signedIn' => true])
        ->assertSessionHas('url.intended', 'http://a.test/admin/content');

    // the console's exit too
    auth()->logout();
    $platform = 'http://'.config('tenancy.platform_host');
    session()->put('url.intended', $platform.'/tenants');
    $this->withHeaders(['X-Bs-Exit' => '1'])->getJson($platform.'/session/state')->assertOk()->assertSessionMissing('url.intended');
});

it('gives the console\'s "session expired" the console\'s own exit addresses', function (): void {
    $platform = 'http://'.config('tenancy.platform_host');
    $html = (string) $this->get($platform.'/session-expired')->assertOk()->getContent();

    expect($html)
        ->toContain('data-te-exit-state="'.route('platform.session.state').'"')
        ->toContain('data-te-exit-logout="'.route('platform.logout').'"')
        ->toContain('href="'.route('platform.session.expired').'?signin=1"');
});

it('opens "session expired" for a Livewire 419 and keeps only this admin\'s own pages to return to', function (): void {
    $this->get('http://a.test/admin/session-expired?to=/admin/content')
        ->assertOk()
        ->assertSee(e(__('errors.expired.title')), false)
        ->assertSessionHas('url.intended', 'http://a.test/admin/content');

    foreach (['//evil.test/admin', 'https://evil.test/admin', '/tin-tuc', '/admin/login', '/admin/../x\\y',
        '/admin/content?x=\\evil.test', "/admin/content?x=\r\nLocation:%20//evil.test", '/admin/content?x=1#frag',
        '/admin/content?x=a b', '/admin/login?tab=trash', 'https://evil.test/admin/content?tab=trash'] as $to) {
        $this->flushSession();
        $this->get('http://a.test/admin/session-expired?to='.urlencode($to))->assertOk()->assertSessionMissing('url.intended');
    }
});

it('opens the sign-in straight from the ended-session dialog, still coming back to the page', function (): void {
    $this->get('http://a.test/admin/session-expired?to='.urlencode('/admin/content?section=pages').'&signin=1')
        ->assertRedirect(route('admin.login'))
        ->assertSessionHas('url.intended', 'http://a.test/admin/content?section=pages');

    $this->flushSession();
    $this->get('http://a.test/admin/session-expired?to='.urlencode('//evil.test/admin').'&signin=1')
        ->assertRedirect(route('admin.login'))
        ->assertSessionMissing('url.intended');
});

it('opens the sign-in with no page to come back to after «Xoá và thoát», which sends no `to`', function (): void {
    $this->get('http://a.test/admin/session-expired?signin=1')
        ->assertRedirect(route('admin.login'))
        ->assertSessionMissing('url.intended');

    // nor one left from earlier (a page opened after the session ended)
    $this->withSession(['url.intended' => 'http://a.test/admin/entries/e1/edit'])
        ->get('http://a.test/admin/session-expired?signin=1')
        ->assertRedirect(route('admin.login'))
        ->assertSessionMissing('url.intended');
});

it('keeps the query of the page to come back to (a list\'s filter, the trash tab)', function (): void {
    $this->get('http://a.test/admin/session-expired?to='.urlencode('/admin/content?tab=trash&q=b%C3%A0n'))
        ->assertOk()
        ->assertSessionHas('url.intended', 'http://a.test/admin/content?tab=trash&q=b%C3%A0n');

    $this->flushSession();
    $member = errorMember();
    $this->actingAs($member)->withHeader('Referer', 'http://a.test/admin/content?tab=trash')
        ->get('http://a.test/admin/_fault/token')
        ->assertStatus(419)
        ->assertSessionHas('url.intended', 'http://a.test/admin/content?tab=trash');
});

it('counts down a 429 and keeps "Thử lại" off until then', function (): void {
    $member = errorMember();

    $html = $this->actingAs($member)->get('http://a.test/admin/_fault/busy')
        ->assertStatus(429)
        ->assertHeader('Retry-After', '42')
        ->getContent();

    expect($html)
        ->toContain('data-te-page="rate"')
        ->toContain('data-te-retry="42"')
        ->toContain(e(__('errors.rate.wait', ['seconds' => 42])))
        ->toContain('data-te-action="retry"')
        ->toContain('aria-disabled="true"')
        ->toContain(e(__('errors.rate.why')));
});

it('shows a fault with a short reference and support, and nothing internal', function (): void {
    $member = errorMember();
    config(['support.mailbox' => 'help@example.test']);

    $html = errorPageWithoutSiteClosedBox((string) $this->actingAs($member)->get('http://a.test/admin/_fault/boom')->assertStatus(500)->getContent());

    expect($html)
        ->toContain('data-te-page="e500"')
        ->toContain(e(__('errors.e500.title')))
        ->toContain('data-te-copy=')
        ->toContain('mailto:help@example.test')
        ->toContain('bsSession(')
        ->toMatch('/<b aria-label="[^"]+">['.ErrorReference::ALPHABET.']{3}-['.ErrorReference::ALPHABET.']{3}<\/b>/u');
    assertNoLeak($html);
});

it('draws no trail on an error page inside the frame, so nothing repeats its heading', function (): void {
    errorMember('editor', ['entries.view']);
    $member = errorMember('media-only', ['media.view']);
    $trails = fn (string $html): int => count(HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('nav[aria-label="'.__('admin.breadcrumb').'"]'));

    $fault = (string) $this->actingAs($member)->get('http://a.test/admin/_fault/boom')->assertStatus(500)->getContent();
    $busy = (string) $this->actingAs($member)->get('http://a.test/admin/_fault/busy')->assertStatus(429)->getContent();
    $noperm = (string) $this->actingAs($member)->get('http://a.test/admin/menus')->assertForbidden()->getContent();

    foreach (['e500' => $fault, 'rate' => $busy, 'noperm' => $noperm] as $page => $html) {
        expect($html)->toContain('data-te-page="'.$page.'"')->toContain('bsSession(') // inside the frame…
            ->and($trails($html))->toBe(0, $page);                                     // …with no trail
    }
});

it('writes the reference on the page to the log, and gives a later abort(500) its own', function (): void {
    $member = errorMember();
    $earlier = null;
    Route::middleware(['web', SetCurrentSite::class, 'site.active', 'auth', 'auth.session', 'tenant.member'])
        ->get('admin/_fault/after-handled', function () use (&$earlier): never {
            report(new RuntimeException('a handled fault'));
            $earlier = Context::get('error_ref');
            abort(500);
        });
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
        // What the log context holds when the line is written (the line carries it).
        $lines[] = ['message' => $line->message, 'context' => $line->context, 'ref' => Context::get('error_ref')];
    });

    // A fault that is logged: its own log line carries the code on the page.
    $shown = shownReference($this->actingAs($member)->get('http://a.test/admin/_fault/boom')->assertStatus(500)->getContent());
    $logged = collect($lines)->firstWhere('message', 'secret detail: SQLSTATE users.id=4242 /app/Secret.php');
    expect($logged)->not->toBeNull()->and($logged['ref'])->toBe($shown);

    // An abort(500) after a handled, logged fault: a code of its own, written to a line of its own.
    $lines = [];
    $shown = shownReference($this->actingAs($member)->get('http://a.test/admin/_fault/after-handled')->assertStatus(500)->getContent());
    $own = collect($lines)->firstWhere('message', 'Admin error page shown');
    expect($earlier)->toBeString()
        ->and($shown)->not->toBe($earlier)
        ->and($own)->not->toBeNull()
        ->and($own['context']['error_ref'])->toBe($shown)
        ->and($own['ref'])->toBe($shown);
});

it('keeps Laravel\'s own page for a fault while debugging', function (): void {
    config(['app.debug' => true]);
    $member = errorMember();

    $html = $this->actingAs($member)->get('http://a.test/admin/_fault/boom')->assertStatus(500)->getContent();

    expect($html)->not->toContain('class="te-v"');
});

it('shows maintenance as a page of its own with reload', function (): void {
    $member = errorMember();

    $html = $this->actingAs($member)->get('http://a.test/admin/_fault/down')->assertStatus(503)->getContent();

    expect($html)
        ->toContain('te-out')
        ->toContain('data-te-page="maint"')
        ->toContain(e(__('errors.maint.line_plain')))
        ->toContain('data-te-action="reload"');
});

it('answers a Livewire update with the page alone and leaves JSON callers their own answer', function (): void {
    $member = errorMember();

    $html = $this->actingAs($member)->withHeaders(['X-Livewire' => '1'])
        ->get('http://a.test/admin/_fault/boom')->assertStatus(500)->getContent();
    expect($html)->toContain('te-out')->toContain('data-te-page="e500"');
    assertNoLeak($html);

    $this->flushHeaders();
    $json = $this->actingAs($member)->getJson('http://a.test/admin/_fault/boom');
    // A fetch() caller keeps what it had (the app renders JSON only under api/*): not this page.
    $json->assertStatus(500);
    expect((string) $json->getContent())->not->toContain('data-te-page');
    assertNoLeak((string) $json->getContent());
});

it('leaves the storefront\'s own error pages alone', function (): void {
    $html = $this->get('http://a.test/khong-co-trang-nay')->assertNotFound()->getContent();

    expect($html)->not->toContain('data-te-page');
});

it('puts the session guard and the expired address in the admin frame', function (): void {
    $member = errorMember();

    $this->actingAs($member)->get('http://a.test/admin')->assertOk()
        ->assertSee('bsSession(', false)
        ->assertSee('<meta name="bs-session-expired" content="'.route('admin.session.expired').'">', false)
        ->assertSee(e(__('errors.warn.title')), false);
});

it('draws the session dialog\'s steps for text kept on this device, the exit asking the server first', function (): void {
    $member = errorMember();

    $html = (string) $this->actingAs($member)->get('http://a.test/admin')->assertOk()->getContent();
    $start = (int) strpos($html, 'id="te-w-t"');
    $dialog = substr($html, $start, (int) strpos($html, 'x-ref="logoutForm"') - $start);
    // the exit asks the session's state, then signs out through the user menu's own address
    foreach (['state' => route('admin.session.state'), 'logout' => route('admin.logout')] as $key => $address) {
        expect($html)->toContain(substr(Js::from([$key => $address])->toHtml(), strlen("JSON.parse('{"), -strlen("}')")));
    }

    expect($dialog)
        // the second button: "Đăng xuất" before the end, «Xoá chữ và thoát» after it only when text is kept
        ->toContain('<template x-if="! ended || kept">')
        ->toContain('x-on:click="secondary()"')
        ->toContain(e(__('errors.warn.wipe_exit')))
        ->not->toContain('x-on:click="logout()"')
        // the line says the text is kept only when it is
        ->toContain('x-show="ended && ! kept">'.e(__('errors.warn.ended_line')).'</span>')
        ->toContain('x-show="ended && kept">'.e(__('errors.warn.ended_line_kept')).'</span>')
        // the step that asks: «Quay lại» takes the focus, the red button clears
        ->toContain('<template x-if="asking">')
        ->toContain(e(__('errors.warn.wipe_ask')))
        ->toContain(e(__('errors.warn.wipe_exit_ask')))
        ->toContain(e(__('errors.warn.wipe_exit_note')))
        ->toContain('x-on:click="wipe()"')
        ->toContain(e(__('errors.warn.wipe_exit_go')))
        // busy while the exit waits for the server; nothing changes how it looks
        ->toContain('x-on:click="wipe()" x-bind:aria-busy="exiting ? \'true\' : null"')
        ->toContain(e(__('admin.back')));
    // a failed exit: the red line inside the dialog, above its two buttons, said by a screen reader as it appears
    $line = (int) strpos($dialog, '<template x-if="asking && exitFailed">');
    expect($line)->toBeGreaterThan((int) strpos($dialog, e(__('errors.warn.wipe_exit_note'))))
        ->and($line)->toBeLessThan((int) strpos($dialog, 'x-on:click="back()"'));
    expect((string) preg_replace('/\s+/', ' ', substr($dialog, $line, (int) strpos($dialog, 'x-on:click="back()"') - $line)))
        ->toContain('<p class="te-werr" role="alert">')
        ->toContain('<span>'.e(__('errors.warn.wipe_exit_failed')).'</span>');
    // «Tiếp tục làm việc» that could not be confirmed: the same red line, above the first step's buttons
    $line = (int) strpos($dialog, '<template x-if="! asking && ! ended && extendFailed">');
    expect($line)->toBeGreaterThan(0)->toBeLessThan((int) strpos($dialog, 'x-on:click="extend()"'));
    expect((string) preg_replace('/\s+/', ' ', substr($dialog, $line, (int) strpos($dialog, 'x-on:click="extend()"') - $line)))
        ->toContain('<p class="te-werr" role="alert">')
        ->toContain('<span>'.e(__('errors.warn.continue_failed')).'</span>');
    expect(substr_count($dialog, 'data-te-first="data-te-first"'))->toBe(2); // one per step, each step in its own x-if
    expect(preg_match('/<button[^>]*data-te-first[^>]*x-on:click="back\(\)"|<button[^>]*x-on:click="back\(\)"[^>]*data-te-first/', $dialog))->toBe(1);
    // «Quay lại» is described by the question, so a screen reader says it as the step appears
    expect(preg_match('/<button[^>]*aria-describedby="te-w-d"[^>]*x-on:click="back\(\)"/', $dialog))->toBe(1);
});

it('leaves a place on the sign-in for the one-time «text cleared» notice, read in the browser only', function (): void {
    $this->get('http://a.test/admin/login')->assertOk()
        ->assertSee('style="margin-bottom:14px;display:none" x-data="bsWiped" x-show="on || false" wire:ignore.self>'.e(__('errors.warn.wiped')).'</div>', false);
});

it('shows a step\'s confirmation in that box over the «text cleared» notice when both arrive', function (): void {
    // an e-mail address confirmed in this tab after «Xoá và thoát»: the box says the address is confirmed
    // (the flag is still read and dropped, so the cleared-text words do not come back later)
    $done = __('auth.email_verified');
    $this->withSession(['status' => $done])->get('http://a.test/admin/login')->assertOk()
        ->assertSee('style="margin-bottom:14px" x-data="bsWiped" x-show="on || true" wire:ignore.self>'.e($done).'</div>', false)
        ->assertDontSee(e(__('errors.warn.wiped')), false);
});

it('leaves the session-ending dialog out while support is signed in as the member', function (): void {
    $member = errorMember();
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $support = ['support_session' => [
        'staff_id' => $staff->getKey(), 'staff_label' => 'Hỗ trợ', 'member_id' => $member->getKey(), 'reason' => 'Kiểm tra',
        'site_id' => 1, 'expires_at' => now()->addMinutes(30)->getTimestamp(), 'session_ulid' => null,
    ]];
    $warnPair = substr(Js::from(['warn' => false])->toHtml(), strlen("JSON.parse('{"), -strlen("}')"));

    $this->actingAs($member)->withSession($support)->get('http://a.test/admin')->assertOk()
        ->assertSee('bsSession(', false)
        ->assertSee($warnPair, false)
        ->assertDontSee(e(__('errors.warn.title')), false)
        ->assertDontSee('x-ref="logoutForm"', false);
});

it('keeps the session alive for a member and not for a guest', function (): void {
    $member = errorMember();

    $this->actingAs($member)->post('http://a.test/admin/session/ping')->assertNoContent();
    auth()->logout();
    $this->post('http://a.test/admin/session/ping')->assertRedirect('http://a.test/admin/login');
});

it('tells «Xoá và thoát» whether the session is still signed in here, with the form token only then', function (): void {
    $member = errorMember();
    $url = 'http://a.test/admin/session/state';

    // a guest: an answer, not a redirect to the sign-in, with or without asking for JSON
    $this->get($url)->assertOk()->assertExactJson(['signedIn' => false, 'token' => null]);
    $this->getJson($url)->assertOk()->assertExactJson(['signedIn' => false, 'token' => null])
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $this->getJson($url)->headers->get('Cache-Control'))->toContain('no-store');

    // signed in: the session's own form token, which the sign-out request then carries
    $answer = $this->actingAs($member)->getJson($url)->assertOk()->assertJson(['signedIn' => true]);
    expect($answer->json('token'))->toBe(session()->token())->not->toBe('');
    expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store');
    $this->post('http://a.test/admin/logout', ['_token' => $answer->json('token')])->assertRedirect(route('admin.login'));
    expect(auth()->check())->toBeFalse();
    $this->getJson($url)->assertExactJson(['signedIn' => false, 'token' => null]);
});

it('limits how often the session\'s state can be asked, like the other small requests of the admin', function (): void {
    foreach (['admin.session.state', 'platform.session.state'] as $name) {
        expect(Route::getRoutes()->getByName($name)?->gatherMiddleware())->toContain('throttle:60,1,session-state');
    }
});

it('answers anyone signed in on this website\'s host as signed in, member or not, and lets them sign out', function (): void {
    // a member of another website only, or a member whose role here was taken away while signed in:
    // still a session to end, so the exit gets its own token and the sign-out takes it
    $other = User::factory()->create();
    app(Tenancy::class)->enter(2, fn () => grantRole($other, 'editor', ['entries.view']));
    app(TeamContext::class)->forget();
    $url = 'http://a.test/admin/session/state';

    $answer = $this->actingAs($other)->getJson($url)->assertOk()->assertJson(['signedIn' => true]);
    expect($answer->json('token'))->toBe(session()->token())->not->toBe('');
    $this->get('http://a.test/admin')->assertForbidden(); // still no admin page here
    $this->post('http://a.test/admin/logout', ['_token' => $answer->json('token')])->assertRedirect(route('admin.login'));
    $this->assertGuest();
    $this->getJson($url)->assertOk()->assertExactJson(['signedIn' => false, 'token' => null]);
});

it('signs a member out from the user menu as before, and leaves the sign-out open to anyone signed in, whatever the website\'s state or the address', function (): void {
    $member = errorMember();
    $this->actingAs($member)->post('http://a.test/admin/logout')->assertRedirect(route('admin.login'));
    $this->assertGuest();

    // a guest is sent to the sign-in, as before
    $this->post('http://a.test/admin/logout')->assertRedirect('http://a.test/admin/login');

    $logout = Route::getRoutes()->getByName('admin.logout')?->gatherMiddleware() ?? [];
    expect($logout)->toContain('auth', 'auth.session', SetCurrentSite::class, EnforceSupportSession::class, TrackSignedInDevice::class)
        ->not->toContain('tenant.member', ResumePausedSite::class, RecordAdminVisit::class, RestrictAdminAddress::class, 'site.active', 'site.active:paused');
    $console = Route::getRoutes()->getByName('platform.logout')?->gatherMiddleware() ?? [];
    expect($console)->toContain('auth', 'auth.session', TrackSignedInDevice::class)
        ->not->toContain('platform', RequireConsoleAuthenticator::class);

    // a website that is no longer open still lets its signed-in member out
    siteStatus('suspended');
    $this->actingAs($member)->post('http://a.test/admin/logout')->assertRedirect(route('admin.login'));
    $this->assertGuest();
});

it('answers on the console for anyone signed in there, operator or not, and lets them sign out', function (): void {
    $platform = 'http://'.config('tenancy.platform_host');
    $operator = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    $this->getJson($platform.'/session/state')->assertOk()->assertExactJson(['signedIn' => false, 'token' => null]);
    $this->actingAs($operator)->getJson($platform.'/session/state')->assertOk()->assertJson(['signedIn' => true]);
    auth()->logout();

    // no platform role (taken away while signed in): still a session to end
    $answer = $this->actingAs(errorMember())->getJson($platform.'/session/state')->assertOk()->assertJson(['signedIn' => true]);
    expect($answer->json('token'))->toBe(session()->token());
    $this->post($platform.'/logout', ['_token' => $answer->json('token')])->assertRedirect(route('platform.login'));
    $this->assertGuest();
    $this->getJson($platform.'/session/state')->assertOk()->assertExactJson(['signedIn' => false, 'token' => null]);
});

it('changes nothing when asked for the session\'s state, and no other website can read it', function (): void {
    $member = errorMember();
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    $this->actingAs($member)->withHeaders(['Origin' => 'https://evil.test'])
        ->getJson('http://a.test/admin/session/state')->assertOk()
        ->assertHeaderMissing('Access-Control-Allow-Origin')
        ->assertHeaderMissing('Access-Control-Allow-Credentials');
    expect($writes)->toBe([]);
    expect(auth()->check())->toBeTrue();

    // a preflight from another website is not answered with leave to read it either
    $this->withHeaders(['Origin' => 'https://evil.test', 'Access-Control-Request-Method' => 'GET'])
        ->call('OPTIONS', 'http://a.test/admin/session/state')
        ->assertHeaderMissing('Access-Control-Allow-Origin');
    expect(collect((array) config('cors.paths'))->contains(fn ($path): bool => Str::is((string) $path, 'admin/session/state')))->toBeFalse();
});

it('sends a console operator\'s unknown address to «Tổng quan»', function (): void {
    $operator = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    $platform = 'http://'.config('tenancy.platform_host');

    $this->actingAs($operator)->withHeaders(navigation())->get($platform.'/khong-co')
        ->assertRedirect(route('platform.dashboard'))
        ->assertSessionHas('admin.notice', __('errors.unknown_address'));
    $this->flushHeaders();

    // The browser's own requests get "not found" and leave no notice.
    $this->actingAs($operator)->get($platform.'/.well-known/appspecific/com.chrome.devtools.json')
        ->assertNotFound()
        ->assertSessionMissing('admin.notice');
});

it('answers an unknown console address with "not found" for a guest and "no permission" for a non-operator', function (): void {
    config(['admin.brand.name' => 'Nền Tảng Thử']);
    $platform = 'http://'.config('tenancy.platform_host');

    $html = $this->withHeaders(navigation())->get($platform.'/khong-co')->assertNotFound()->getContent();
    expect($html)->toContain('data-te-page="notfound"')->toContain('Nền Tảng Thử');
    $this->assertGuest();
    expect(session('url.intended'))->toBeNull();

    $this->actingAs(User::factory()->create())->get($platform.'/khong-co')->assertForbidden();
});

it('sends the website admin address typed on the console host to the console', function (): void {
    $operator = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    $platform = 'http://'.config('tenancy.platform_host');

    // The console host carries no website, so «/admin» there means the console: signed in it opens
    // the console, a guest signs in and then lands on the console (not on a "not found" page).
    foreach (['/admin', '/admin/'] as $path) {
        $this->actingAs($operator)->get($platform.$path)->assertRedirect(route('platform.dashboard'));
    }
    // A deeper «/admin/…» there is an unknown console address: back to the console with a notice.
    foreach (['/admin/content', '/admin/login'] as $path) {
        $this->actingAs($operator)->withHeaders(navigation())->get($platform.$path)
            ->assertRedirect(route('platform.dashboard'))
            ->assertSessionHas('admin.notice', __('errors.unknown_address'));
    }
    $this->flushHeaders();

    auth()->logout();
    $this->flushSession();
    $this->get($platform.'/admin')->assertRedirect(route('platform.login'));
    expect(session('url.intended'))->toBe(route('platform.dashboard'));
    // …and a guest's deeper address is "not found", with no sign-in asked for.
    $this->flushSession();
    $this->withHeaders(navigation())->get($platform.'/admin/content')->assertNotFound();
    expect(session('url.intended'))->toBeNull();
    $this->flushHeaders();

    // A website's own /admin is untouched.
    $this->flushSession();
    $this->get('http://a.test/admin')->assertRedirect('http://a.test/admin/login');
    $this->get('http://a.test/admin/login')->assertOk();
});

it('speaks Vietnamese on an admin error page that has no website and no chosen language', function (): void {
    config(['app.locale' => 'en']);
    $vi = json_decode((string) file_get_contents(lang_path('vi.json')), true);

    // A signed-in admin address on a host that is no website: the fault comes before any language
    // was set (the console showed this page in English while the app's own default was 'en').
    $html = $this->actingAs(User::factory()->create())->withHeaders(navigation())->get('http://no-such-site.test/admin/content')
        ->assertNotFound()->getContent();

    expect($html)->toContain(e($vi['errors.notfound.title']));

    // The member's own saved language still wins over that default.
    $en = json_decode((string) file_get_contents(lang_path('en.json')), true);
    $html = $this->actingAs(User::factory()->create(['preferences' => ['locale' => 'en']]))->withHeaders(navigation())
        ->get('http://no-such-site.test/admin/content')->assertNotFound()->getContent();

    expect($html)->toContain(e($en['errors.notfound.title']));
});

it('keeps no page to come back to that walks out of the admin or into the sign-in pages', function (): void {
    foreach (['/admin/../tin-tuc', '/admin/./../tin-tuc', '/admin/%2e%2e/tin-tuc', '/admin/%2E%2E/tin-tuc', '/admin/%6cogin',
        '/admin/content/%2e%2e/%2e%2e/tin-tuc', '/admin/%2flogin', '/admin/%5cposts', '/admin/%2fposts', '/admin/%2e/posts'] as $to) {
        $this->flushSession();
        $this->get('http://a.test/admin/session-expired?to='.urlencode($to).'&signin=1')
            ->assertRedirect(route('admin.login'))
            ->assertSessionMissing('url.intended');
    }

    // A path with an encoded letter of its own (a Vietnamese slug) is still one to come back to.
    $this->flushSession();
    $this->get('http://a.test/admin/session-expired?to='.urlencode('/admin/x/b%C3%A0n').'&signin=1')
        ->assertSessionHas('url.intended', 'http://a.test/admin/x/b%C3%A0n');

    $platform = 'http://'.config('tenancy.platform_host');
    foreach (['//evil.test/tenants', '/login', '/../tenants/%2e%2e', '/%6cogin'] as $to) {
        $this->flushSession();
        $this->get($platform.'/session-expired?to='.urlencode($to).'&signin=1')
            ->assertRedirect(route('platform.login'))
            ->assertSessionMissing('url.intended');
    }
});

it('opens the platform sign-in straight from the ended-session dialog', function (): void {
    $platform = 'http://'.config('tenancy.platform_host');
    $this->get($platform.'/session-expired?to='.urlencode('/tenants').'&signin=1')
        ->assertRedirect(route('platform.login'))
        ->assertSessionHas('url.intended', $platform.'/tenants');
});

it('offers the upgrade on a section outside the plan only while the platform invites upgrades', function (array $permissions, bool $mayTake, bool $opensPlans): void {
    config(['support.mailbox' => 'help@example.test']);
    app(UpgradeInvitation::class)->set(true);
    $member = errorMember($mayTake ? 'manager' : 'editor', $permissions);
    errorMember('site-boss', ['billing.manage']);

    $html = errorPageWithoutSiteClosedBox((string) $this->actingAs($member)->get('http://a.test/admin/_fault/shop')->assertForbidden()->getContent());
    app(UpgradeInvitation::class)->set(false);

    expect($html)->toContain('data-te-page="lock"', e(__('errors.lock.up_title', ['module' => 'Sản phẩm'])), e(__('errors.lock.benefit_catalog')))
        ->not->toContain(e(__('errors.lock.line')))
        ->and(str_contains($html, e(__('admin.plan_lock.cta'))))->toBe($opensPlans)
        ->and(str_contains($html, 'href="http://a.test/admin/settings/plan-usage#pu-plans"'))->toBe($opensPlans)
        ->and(str_contains($html, 'href="mailto:help@example.test"'))->toBe($mayTake && ! $opensPlans)
        ->and(str_contains($html, e(__('admin.pu.contact'))))->toBe($mayTake && ! $opensPlans)
        ->and(str_contains($html, 'data-te-why'))->toBe(! $mayTake)
        // whoever may not take a plan reads which roles can
        ->and(str_contains($html, 'site-boss'))->toBe(! $mayTake);

    $off = (string) $this->actingAs($member)->get('http://a.test/admin/_fault/shop')->assertForbidden()->getContent();
    expect($off)->toContain(e(__('errors.lock.title', ['module' => 'Sản phẩm'])), e(__('errors.lock.line')))
        ->not->toContain(e(__('admin.plan_lock.cta')))->not->toContain('data-te-why');
})->with([
    'handles the payments and the settings' => [['billing.manage', 'settings.manage'], true, true],
    'handles the payments' => [['billing.manage'], true, false],
    'runs the settings only' => [['settings.manage'], false, false],
    'neither' => [['entries.view'], false, false],
]);
