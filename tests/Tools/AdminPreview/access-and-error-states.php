<?php

use App\Modules\Admin\Support\ScreenLock;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\ModuleNotEnabled;
use App\Modules\Tenancy\Http\Middleware\SetCurrentSite;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;
    $filed = $preview->filed;

    // The admin's error pages (design board 25): in the frame for a member — no permission, not
    // found, a fault with its reference, too many requests — and on a page of their own: the
    // session that ended, a website that is not open. Faults come from preview-only routes.
    config(['app.debug' => false, 'support.phone' => '0900 000 111', 'support.zalo' => '0900000111']);
    Route::middleware(['web', SetCurrentSite::class, 'site.active', 'auth', 'auth.session', 'tenant.member'])
        ->prefix('admin/_preview-fault')->group(function (): void {
            Route::get('/boom', fn () => throw new RuntimeException('preview fault'));
            Route::get('/busy', fn () => throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => 30]));
            Route::get('/locked', fn () => throw new ModuleNotEnabled('catalog'));
        });
    $viewer = User::factory()->create(['name' => 'Lê Văn Xem']);
    app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'media-viewer', ['media.view']));
    $errors = [
        'error-noperm' => [$viewer, '/admin/menus', 403],
        'error-notfound' => [$owner, '/admin/content/01JZZZZZZZZZZZZZZZZZZZZZZZ/edit', 404],
        'error-e500' => [$owner, '/admin/_preview-fault/boom', 500],
        'error-rate' => [$owner, '/admin/_preview-fault/busy', 429],
    ];
    foreach ($errors as $name => [$who, $path, $status]) {
        $this->flushSession(); // a new member each time: their own session, as in a browser
        $html = $this->actingAs($who)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertStatus($status)->getContent();
        expect($html)->toContain('data-te-page=');
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    // A section outside the plan while the platform invites upgrades: the lock, its benefit and «Xem gói nâng cấp»
    $invited = app(UpgradeInvitation::class)->isOn();
    $mailbox = config('support.mailbox');
    try {
        app(UpgradeInvitation::class)->set(true);
        config(['support.mailbox' => 'help@example.test']);
        $this->flushSession();
        $html = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/_preview-fault/locked')->assertForbidden()->getContent();
        expect($html)->toContain('data-te-page="lock"', e(__('admin.plan_lock.cta')));
        file_put_contents($dir.'/error-lock-offer.html', $html);
    } finally {
        app(UpgradeInvitation::class)->set($invited);
        config(['support.mailbox' => $mailbox]);
    }
    // "Nhờ cấp quyền" pressed: the button reads "Đã gửi yêu cầu" and the green line says who was told
    $this->flushSession();
    $this->actingAs($viewer)->post('http://'.ADMIN_PREVIEW_HOST.'/admin/access-requests', ['screen' => 'admin.settings.general', 'back' => '/admin/settings/general'])->assertStatus(303);
    $html = $this->actingAs($viewer)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/general')->assertForbidden()->getContent();
    expect($html)->toContain('class="te-ok"');
    file_put_contents($dir.'/error-noperm-sent.html', $html);
    // The content list for a member whose role may not see it: the screen's own no-permission card, not a 403
    $this->flushSession();
    $html = $this->actingAs($viewer)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content')->assertOk()->getContent();
    expect($html)->toContain('data-state="noperm"');
    file_put_contents($dir.'/list-noperm.html', $html);
    // The platform's websites list for the billing group, which may not see websites: the console card
    $billing = User::factory()->withAuthenticatorApp()->create(['name' => 'Phạm Thu Ngân']);
    app(PlatformAccess::class)->onPlatform(fn () => $billing->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();
    $this->flushSession();
    $platform = 'http://'.config('tenancy.platform_host');
    $html = $this->actingAs($billing)->get($platform.'/sites')->assertOk()->getContent();
    expect($html)->toContain('data-state="noperm"');
    file_put_contents($dir.'/sites-noperm.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    // «Tạo website mới» for the support group, which may see websites but not create one: the locked card
    $support = User::factory()->withAuthenticatorApp()->create(['name' => 'Lê Minh Hỗ']);
    app(PlatformAccess::class)->onPlatform(fn () => $support->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $this->flushSession();
    $html = $this->actingAs($support)->get($platform.'/sites/new')->assertOk()->getContent();
    expect($html)->toContain('data-state="noperm"');
    file_put_contents($dir.'/site-create-noperm.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    // The product editor read only, for a member who may only see products (no new member: the plan's limit).
    app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'cat-viewer', ['catalog.view']));
    $this->flushSession();
    $html = $this->actingAs($viewer)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/catalog/'.$filed.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-state="readonly"', 'ped-strip')->not->toContain('wire:click="publish"');
    file_put_contents($dir.'/product-editor-readonly.html', $html);
    // The product list, the editor and the news section's categories on a plan that gives neither products
    // nor the news section: the «Chỉ xem» strip, for the owner. The website's own values are put back.
    app('auth')->forgetGuards();
    $this->flushSession();
    config(['tenancy.writes_by_plan' => true]);
    $features = ['module.catalog', 'sections.news'];
    $before = app(Tenancy::class)->enter(1, fn (): array => SiteFeature::query()->whereIn('feature_key', $features)->pluck('value', 'feature_key')->all());
    app(Tenancy::class)->enter(1, function () use ($features): void {
        foreach ($features as $feature) {
            SiteFeature::query()->updateOrCreate(['feature_key' => $feature], ['value' => false]);
        }
    });
    foreach (['product-list-plan' => '/admin/catalog', 'product-editor-plan' => '/admin/catalog/'.$filed.'/edit', 'categories-plan' => '/admin/taxonomies?section=posts'] as $name => $path) {
        app()->forgetScopedInstances();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        expect($html)->toContain('data-read-only-strip');
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    app(Tenancy::class)->enter(1, function () use ($features, $before): void {
        foreach ($features as $feature) {
            array_key_exists($feature, $before)
                ? SiteFeature::query()->updateOrCreate(['feature_key' => $feature], ['value' => $before[$feature]])
                : SiteFeature::query()->where('feature_key', $feature)->delete();
        }
    });
    config(['tenancy.writes_by_plan' => false]);
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $this->flushSession();
    $html = $this->get('http://'.ADMIN_PREVIEW_HOST.'/admin/session-expired')->assertOk()->getContent();
    file_put_contents($dir.'/error-expired.html', $html);
    // Its states on a device that keeps unsaved text, as admin-session.js (expiredExit) shows them: the
    // page is drawn with them hidden, so each is opened here by its `hidden` attribute alone.
    $show = static function (string $html, array $open, array $close = []): string {
        foreach ($open as $marker) {
            $at = strpos($html, $marker);
            expect($at)->not->toBeFalse();
            $end = (int) strpos($html, '>', (int) $at);
            $html = substr($html, 0, (int) $at).str_replace([' hidden="hidden"', ' hidden'], '', substr($html, (int) $at, $end - (int) $at)).substr($html, $end);
        }
        foreach ($close as $marker) {
            $html = preg_replace('/(<[^<>]*'.preg_quote($marker, '/').'[^<>]*)>/', '$1 hidden>', $html, 1) ?? $html;
        }

        return $html;
    };
    $kept = $show($html, ['data-te-exit-ask', 'data-te-restore']);
    file_put_contents($dir.'/error-expired-kept.html', $kept);
    file_put_contents($dir.'/error-expired-ask.html', $show($kept, ['data-te-ask'], ['data-te-login', 'data-te-exit-ask']));
    // the red line waits in a <template>, inserted on a failure: here it takes the template's place
    $failed = (string) preg_replace('#<template data-te-ask-err>(.*?)</template>#s', '$1', $show($kept, ['data-te-ask'], ['data-te-login', 'data-te-exit-ask']), 1);
    file_put_contents($dir.'/error-expired-failed.html', $failed);
    file_put_contents($dir.'/error-expired-wiped.html', $show($html, ['data-te-open-login', 'data-te-wiped'], ['data-te-login']));
    expect(file_get_contents($dir.'/error-expired-failed.html'))->not->toContain('data-te-ask-err')->toContain('<p class="te-werr" role="alert">')
        ->not->toMatch('/<[^<>]*data-te-ask[ "=][^<>]*hidden/')
        ->toMatch('/<[^<>]*data-te-login[^<>]*hidden/')
        ->and(file_get_contents($dir.'/error-expired-wiped.html'))->not->toMatch('/<[^<>]*data-te-open-login[^<>]*hidden/')->not->toMatch('/<[^<>]*data-te-wiped[^<>]*hidden/')
        ->and(file_get_contents($dir.'/error-expired-kept.html'))->not->toMatch('/<[^<>]*data-te-exit-ask[^<>]*hidden/')->not->toMatch('/<[^<>]*data-te-restore[ "=][^<>]*hidden/');
    // «Màn hình đã khóa»: what a locked session gets for any page, then the box in each of its states
    // (admin-screen-lock.js sets them; here an x-init does).
    $sid = Str::random(40);
    app(ScreenLock::class)->lock($owner, $sid);
    $html = $this->withCookie(config('session.cookie'), $sid)->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/account')->assertStatus(423)->getContent();
    app(ScreenLock::class)->unlock($owner, $sid);
    $this->withCookie(config('session.cookie'), '');   // the later screens have a session each again
    expect($html)->toContain('<dialog x-data="bsScreenLock(')->not->toContain('admin-sidebar');
    foreach ([
        'password' => 'hasApp = true',
        'code' => 'hasApp = true; chosenCode = true',
        'wrong' => "hasApp = true; value = 'x'; state = 'wrong'",
        'code-wrong' => "hasApp = true; chosenCode = true; value = '123 456'; state = 'wrong'",
        'throttled' => 'wait(287)',
        'busy' => "value = 'x'; state = 'busy'",
        'offline' => "value = 'x'; state = 'offline'",
        'no-password' => 'hasPassword = false; hasApp = true',
        'no-way' => 'hasPassword = false; hasApp = false',
        'sign-out' => 'wipe = true',
    ] as $state => $set) {
        file_put_contents($dir.'/screen-lock-'.$state.'.html', str_replace('<dialog x-data="bsScreenLock(', '<dialog x-init="'.$set.'" x-data="bsScreenLock(', $html));
    }

    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);
    $html = $this->get('http://'.ADMIN_PREVIEW_HOST.'/admin/login')->assertForbidden()->getContent();
    expect($html)->toContain('data-te-page="suspended"');
    file_put_contents($dir.'/error-suspended.html', $html);
    // the website's admin limited to an office network, opened from elsewhere: the page on its own
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'active']);
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'admin_access', 'key' => 'ip_limit'], ['value' => ['on' => true, 'entries' => [['address' => '203.0.113.0/24', 'note' => '']]]]));
    $html = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])->get('http://'.ADMIN_PREVIEW_HOST.'/admin/login')->assertForbidden()->getContent();
    expect($html)->toContain('data-te-page="ipblock"')->not->toContain('203.0.113');
    file_put_contents($dir.'/error-ipblock.html', $html);
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'admin_access')->first()?->delete());
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);
};
