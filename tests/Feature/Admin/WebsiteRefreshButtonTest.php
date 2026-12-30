<?php

use App\Modules\Admin\Livewire\AdvancedSettings;
use App\Modules\Admin\Support\Settings\RefreshWebsite;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Contracts\EdgeCache;
use App\Modules\Storefront\EdgeCache\NullEdgeCache;
use App\Modules\Storefront\EdgeCache\PurgeEdgeLine;
use App\Modules\Storefront\Support\SiteEmbedCode;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Cài đặt › «Bảo mật & Nâng cao», «Làm mới website ngay»: the owner (or a platform operator) has the
 * website's pages refreshed through PublicSiteChanged, once in five minutes for each website. It is no
 * part of the screen's draft, and a press is recorded in the activity log.
 */

beforeEach(function (): void {
    $this->freezeSecond();
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    // the website ids restart with every test: a press of an earlier one must not count
    foreach ([1, 2] as $site) {
        RateLimiter::clear(RefreshWebsite::limiterKey($site));
    }
    forgetEdgePurgeLine();
});

/** @param  Closure(Testable): mixed  $do */
function refreshScreen(User $user, Closure $do, int $site = 1): void
{
    app(Tenancy::class)->enter($site, function () use ($user, $do): void {
        $do(Livewire::actingAs($user)->test(AdvancedSettings::class));
    });
}

/** The opening tag of «Làm mới ngay» (its click handler holds a ">", so a pattern over the tag would miss it). */
function refreshButtonTag(Testable $page): string
{
    $before = Str::before($page->html(), 'data-adv-refresh-go');

    return '<button'.Str::afterLast($before, '<button');
}

function refreshAudits(int $site = 1): int
{
    return app(Tenancy::class)->enter($site, fn () => AuditLog::query()
        ->where('site_id', $site)->where('action', 'settings.website_refreshed')->count());
}

it('announces the website once and records it when the owner presses', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $owner = blockLibraryUser(1, 'owner');

    refreshScreen($owner, fn (Testable $page) => $page->call('refreshWebsite')
        ->assertOk()
        ->assertSet('toastTone', 'success')
        ->assertSee('Đang làm mới website. Khách thấy nội dung mới sau ít phút.'));

    Event::assertDispatchedTimes(PublicSiteChanged::class, 1);
    Event::assertDispatched(fn (PublicSiteChanged $event): bool => $event->siteId === 1 && $event->alsoHosts === []);
    expect(refreshAudits())->toBe(1)
        ->and(app(Tenancy::class)->enter(1, fn () => AuditLog::query()->where('action', 'settings.website_refreshed')->firstOrFail()->meta))->toBeEmpty();
});

it('gives a member who is not the owner a disabled button, and refuses the press on the server', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $admin = blockLibraryUser(1, 'admin');

    refreshScreen($admin, function (Testable $page): void {
        expect(refreshButtonTag($page))->toContain('disabled="disabled"');
        $page->call('refreshWebsite')->assertForbidden();
    });
    expect(fn () => app(Tenancy::class)->enter(1, fn () => app(RefreshWebsite::class)->handle($admin)))
        ->toThrow(AuthorizationException::class);

    Event::assertNotDispatched(PublicSiteChanged::class);
    expect(refreshAudits())->toBe(0)
        ->and(RateLimiter::attempts(RefreshWebsite::limiterKey(1)))->toBe(0); // a refusal uses up no press
});

it('refuses a member without the settings permission', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $member = blockLibraryUser(1, 'editor', []);

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($member)->test(AdvancedSettings::class)->assertForbidden());

    // a page opened while the permission was still there: the press itself is refused
    $owner = blockLibraryUser(1, 'owner');
    refreshScreen($owner, function (Testable $page) use ($member): void {
        auth()->login($member);
        $page->call('refreshWebsite')->assertForbidden();
    });

    Event::assertNotDispatched(PublicSiteChanged::class);
});

it('sends nothing within five minutes of a press, and says in how many minutes it works again', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $owner = blockLibraryUser(1, 'owner');

    refreshScreen($owner, fn (Testable $page) => $page->call('refreshWebsite')
        ->call('refreshWebsite')
        ->assertSet('toastTone', 'info')
        ->assertSee('Website vừa được làm mới. Bạn bấm lại được sau 5 phút.'));

    // another tab, later: the wait is rounded up, and a refused press does not start it again
    $this->travel(61)->seconds();
    refreshScreen($owner, fn (Testable $page) => $page->call('refreshWebsite')->assertSee('Bạn bấm lại được sau 4 phút.'));
    $this->travel(238)->seconds();
    refreshScreen($owner, fn (Testable $page) => $page->call('refreshWebsite')->assertSee('Bạn bấm lại được sau 1 phút.'));
    Event::assertDispatchedTimes(PublicSiteChanged::class, 1);
    expect(refreshAudits())->toBe(1);

    $this->travel(2)->seconds();
    refreshScreen($owner, fn (Testable $page) => $page->call('refreshWebsite')->assertSet('toastTone', 'success'));
    Event::assertDispatchedTimes(PublicSiteChanged::class, 2);
    expect(refreshAudits())->toBe(2);
});

it('counts one press for the whole website, whoever presses', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $first = blockLibraryUser(1, 'owner');
    $second = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => $second->assignRole('owner'));
    app(TeamContext::class)->forget();

    refreshScreen($first, fn (Testable $page) => $page->call('refreshWebsite')->assertSet('toastTone', 'success'));
    refreshScreen($second->fresh(), fn (Testable $page) => $page->call('refreshWebsite')->assertSet('toastTone', 'info'));

    Event::assertDispatchedTimes(PublicSiteChanged::class, 1);
    expect(refreshAudits())->toBe(1);
});

it('sends nothing for the second of two presses at the same moment', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $owner = blockLibraryUser(1, 'owner');
    // both looked before either was counted: only the count itself tells them apart
    RateLimiter::shouldReceive('tooManyAttempts')->andReturnFalse();
    RateLimiter::shouldReceive('attempts')->andReturn(0);
    RateLimiter::shouldReceive('availableIn')->andReturn(RefreshWebsite::EVERY);
    RateLimiter::shouldReceive('hit')->once()->andReturn(2);

    expect(app(Tenancy::class)->enter(1, fn () => app(RefreshWebsite::class)->handle($owner)))->toBe(5);

    Event::assertNotDispatched(PublicSiteChanged::class);
    expect(refreshAudits())->toBe(0);
});

it('works again at once when the request that pressed is rolled back', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $owner = blockLibraryUser(1, 'owner');

    $answer = 0;
    try {
        app(Tenancy::class)->enter(1, function () use ($owner, &$answer): void {
            $answer = app(RefreshWebsite::class)->handle($owner);
            throw new RuntimeException('broken');
        });
    } catch (RuntimeException) {
        // the request failed after the press
    }

    expect($answer)->toBeNull()
        ->and(refreshAudits())->toBe(0)
        ->and(RateLimiter::attempts(RefreshWebsite::limiterKey(1)))->toBe(0);
    refreshScreen($owner, fn (Testable $page) => $page->call('refreshWebsite')->assertSet('toastTone', 'success'));
});

it('lets a platform operator press, and platform staff in a support session', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $operator = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    refreshScreen($operator->fresh(), fn (Testable $page) => $page->call('refreshWebsite')->assertSet('toastTone', 'success'));

    RateLimiter::clear(RefreshWebsite::limiterKey(1));
    $owner = blockLibraryUser(1, 'owner');
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($owner);
    app(SupportSession::class)->start($operator, $owner, 1, 'Kiểm tra', now()->addMinutes(30));
    // Livewire's test requests skip the middleware: hand each one this session, as StartSession does
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    refreshScreen($owner, function (Testable $page): void {
        expect(app(SupportSession::class)->active())->toBeTrue();
        $page->call('refreshWebsite')->assertSet('toastTone', 'success');
    });

    Event::assertDispatchedTimes(PublicSiteChanged::class, 2);
});

it('says that visitors see the new content after maintenance while the website is closed', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $owner = blockLibraryUser(1, 'owner');

    // a colleague closes the website after this page was opened
    refreshScreen($owner, function (Testable $page): void {
        SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'maintenance', 'value' => ['on' => true, 'messages' => [], 'reopens_at' => null]]);
        $page->call('refreshWebsite')
            ->assertSet('toastTone', 'success')
            ->assertSee('khách thấy nội dung mới sau khi bạn tắt chế độ bảo trì')
            ->assertDontSee('sau ít phút');
    });

    Event::assertDispatchedTimes(PublicSiteChanged::class, 1);
});

it('does not take another switch of the website for maintenance', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    refreshScreen($owner, function (Testable $page): void {
        SiteSetting::query()->create(['group_name' => 'storefront', 'key' => SiteEmbedCode::KEY, 'value' => ['on' => true]]);
        $page->call('refreshWebsite')->assertSee('Khách thấy nội dung mới sau ít phút.');
    });
});

it('counts each website on its own', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $owner = blockLibraryUser(1, 'owner');
    app(Tenancy::class)->enter(2, fn () => grantRole($owner, 'owner', PermissionRegistry::TENANT_PERMISSIONS));
    app(TeamContext::class)->forget();

    refreshScreen($owner, fn (Testable $page) => $page->call('refreshWebsite'));
    refreshScreen($owner, fn (Testable $page) => $page->call('refreshWebsite')->assertSet('toastTone', 'success'), 2);

    Event::assertDispatched(fn (PublicSiteChanged $event): bool => $event->siteId === 2);
    Event::assertDispatchedTimes(PublicSiteChanged::class, 2);
    expect(refreshAudits(2))->toBe(1);
});

it('leaves the screen’s unsaved edits as they are', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    refreshScreen($owner, fn (Testable $page) => $page->call('toggleMaintenance')
        ->set('messages.vi', 'Chúng tôi đang cập nhật.')
        ->call('refreshWebsite')
        ->assertSet('maintenanceOn', true)
        ->assertSet('savedOn', false)
        ->assertSet('messages.vi', 'Chúng tôi đang cập nhật.')
        ->assertViewHas('changes', 2));
});

it('puts the website in the purge line, and its hosts reach the edge', function (): void {
    $edge = edgeCacheRecorder();
    Bus::fake([PurgeEdgeLine::class]); // the website stays in the line until the job is run here
    config(['storefront.edge_cache.zone' => 'test']);
    $owner = blockLibraryUser(1, 'owner');

    refreshScreen($owner, fn (Testable $page) => $page->call('refreshWebsite')->assertOk());

    expect(edgeLineSites())->toBe([1]);
    app()->call([new PurgeEdgeLine, 'handle']);
    $hosts = array_merge(...array_column($edge->calls, 1));
    expect($hosts)->toContain('a.test')->not->toContain('b.test');
});

it('reaches the purge line with no transaction open, and after the commit of an open one', function (): void {
    edgeCacheRecorder();
    Bus::fake([PurgeEdgeLine::class]);

    expect(DB::transactionLevel())->toBe(0);
    event(new PublicSiteChanged(2));
    expect(edgeLineSites())->toBe([2]);

    forgetEdgePurgeLine();
    DB::transaction(function (): void {
        event(new PublicSiteChanged(2));
        expect(edgeLineSites())->toBe([]);
    });
    expect(edgeLineSites())->toBe([2]);
});

it('answers as usual when no edge is configured', function (): void {
    app()->instance(EdgeCache::class, new NullEdgeCache);
    Bus::fake([PurgeEdgeLine::class]);
    $owner = blockLibraryUser(1, 'owner');

    refreshScreen($owner, fn (Testable $page) => $page->call('refreshWebsite')
        ->assertOk()
        ->assertSet('toastTone', 'success'));

    expect(edgeLineSites())->toBe([])
        ->and(refreshAudits())->toBe(1);
});

it('shows the section after maintenance, and the settings search describes the screen with it', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    refreshScreen($owner, function (Testable $page): void {
        $page->assertSeeInOrder(['id="adv-mt"', 'id="adv-rf"', 'id="adv-ip"'], false)
            ->assertSee('Làm mới website ngay')
            ->assertSee('Dùng khi bạn vừa sửa nội dung mà khách chưa thấy.')
            ->assertSee('Làm mới ngay');
        // one press at a time: a click while the first is on its way does nothing
        expect(refreshButtonTag($page))->not->toContain('disabled="disabled"')
            ->toContain('if (busy) return; busy = true; $wire.refreshWebsite().catch(() => {}).finally(() => busy = false)');
    });

    expect(__('admin.set.sd.advanced'))->toContain('làm mới website');
});
