<?php

use App\Modules\Admin\Livewire\AdvancedSettings;
use App\Modules\Admin\Support\Settings\RefreshWebsite;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Shared\Contracts\EdgeCache;
use App\Modules\Storefront\EdgeCache\NullEdgeCache;
use App\Modules\Storefront\EdgeCache\PurgeEdgeLine;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Cài đặt › «Bảo mật & Nâng cao», «Làm mới website ngay»: the owner (or a platform operator) has the
 * website's pages refreshed through PublicSiteChanged, once in five minutes for each website. It is no
 * part of the screen's draft, and a press is recorded in the activity log.
 */

beforeEach(function (): void {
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
        expect($page->html())->toMatch('/<button[^>]*disabled="disabled"[^>]*data-adv-refresh-go/');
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
        expect($page->html())->not->toMatch('/<button[^>]*disabled="disabled"[^>]*data-adv-refresh-go/');
    });

    expect(__('admin.set.sd.advanced'))->toContain('làm mới website');
});
