<?php

use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Admin\Notifications\TrackingHelpRequestNotification;
use App\Modules\Admin\Support\AuditCatalog;
use App\Modules\Admin\Support\Mail\MailKinds;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Authorize;
use Livewire\Livewire;
use Tests\Fixtures\LastPlaceTaken;

/*
 * «Nhờ cài giúp» on «Tích hợp & Theo dõi» (board c-integrations-panel): the card under the tool
 * groups sends the platform's support mailbox a request to set tracking up for the website, on the
 * platform's own mail account. settings.manage, never on someone's behalf, a few requests an hour per
 * website, a line in the website's trail, and the mail names the website and the member, never an id
 * or a key.
 */

const IHR_SENT = 'Đã gửi yêu cầu — đội Bảo Sơn sẽ hỗ trợ cài đặt';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    config(['admin.brand.name' => 'Bảo Sơn', 'support.help_requests_per_hour' => 3]);
    RateLimiter::clear('tracking-help:1');
    RateLimiter::clear('tracking-help:2');
    Notification::fake();
});

function ihrAdmin(int $siteId = 1): User
{
    $admin = User::factory()->create(['name' => 'Chị Lan']);
    app(Tenancy::class)->enter($siteId, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

/** @return list<string> */
function ihrTrail(int $siteId = 1): array
{
    // the trail is platform-wide (no RLS): each line names its website
    return AuditLog::query()->orderBy('id')->where('site_id', $siteId)
        ->where('action', 'settings.integrations.help_requested')->pluck('action')->all();
}

it('shows the board card with its words and button', function (): void {
    $admin = ihrAdmin();

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(IntegrationsSettings::class)
        ->assertSeeHtml('wire:click="requestHelp"')
        ->assertSee('Không rành kỹ thuật? Để chúng tôi lo.')
        ->assertSee('Đội ngũ Bảo Sơn sẽ cài đặt & kết nối theo dõi giúp bạn — bạn chỉ cần cấp quyền truy cập tài khoản quảng cáo.')
        ->assertSee('Nhờ cài giúp'));
});

it('sends the support mailbox a request naming the website and the member, and notes it in the trail', function (): void {
    $admin = ihrAdmin();

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(IntegrationsSettings::class)
        ->call('requestHelp')
        ->assertSet('toast', IHR_SENT)
        ->assertSet('toastTone', 'success'));

    Notification::assertSentOnDemandTimes(TrackingHelpRequestNotification::class, 1);
    Notification::assertSentTo(new AnonymousNotifiable, TrackingHelpRequestNotification::class,
        fn (TrackingHelpRequestNotification $n, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'support@platform.test'
            && $n->site === 'A' && $n->memberName === 'Chị Lan' && $n->memberEmail === $admin->email
            // the website's address, so support knows which one (seeded: the platform subdomain)
            && $n->address !== '' && $n->address === app(SiteResolver::class)->primaryHostFor(1)
            // the platform's own mail account: never the customer's outbox
            && $n->tenantSiteId === null);
    expect(ihrTrail())->toBe(['settings.integrations.help_requested']);

    $mail = (new TrackingHelpRequestNotification('A', 'a.example.test', 'Chị Lan', 'lan@khach.test'))->toMail(new AnonymousNotifiable);
    expect($mail->subject)->toBe('Nhờ cài giúp theo dõi (website A)')
        ->and($mail->replyTo)->toBe([['lan@khach.test', 'Chị Lan']])
        ->and(implode(' ', $mail->introLines))->toContain('Chị Lan (lan@khach.test) ở website A (a.example.test)');
});

it('holds back a flood: a few requests an hour per website, each website its own', function (): void {
    $admin = ihrAdmin();

    $page = app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(IntegrationsSettings::class));
    foreach (range(1, 3) as $ignored) {
        app(Tenancy::class)->enter(1, fn () => $page->call('requestHelp')->assertSet('toast', IHR_SENT));
    }
    app(Tenancy::class)->enter(1, fn () => $page->call('requestHelp')
        ->assertSet('toast', 'Vừa gửi nhiều yêu cầu — hãy chờ đội hỗ trợ trả lời, hoặc thử lại sau một giờ.')
        ->assertSet('toastTone', 'error'));

    // another website's admin is not held by site 1's requests
    $other = ihrAdmin(2);
    app(Tenancy::class)->enter(2, fn () => Livewire::actingAs($other)->test(IntegrationsSettings::class)
        ->call('requestHelp')->assertSet('toast', IHR_SENT));

    Notification::assertSentOnDemandTimes(TrackingHelpRequestNotification::class, 4);
    expect(ihrTrail())->toHaveCount(3)->and(ihrTrail(2))->toHaveCount(1);
});

it('sends no request when another one at the same moment took the last of the hour', function (): void {
    $admin = ihrAdmin();
    LastPlaceTaken::on('tracking-help:1', 3);

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(IntegrationsSettings::class)
        ->call('requestHelp')->assertSet('toastTone', 'error'));

    Notification::assertNothingSent();
    expect(ihrTrail())->toBe([]);
});

it('is an endpoint that needs settings.manage', function (): void {
    $attributes = (new ReflectionMethod(IntegrationsSettings::class, 'requestHelp'))->getAttributes(Authorize::class);

    expect($attributes)->toHaveCount(1)->and($attributes[0]->getArguments())->toBe(['settings.manage']);

    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'plain-member', ['entries.view']));
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($member->fresh())->test(IntegrationsSettings::class)->assertForbidden());
    Notification::assertNothingSent();
});

it('is never sent on someone else\'s behalf by support staff', function (): void {
    $admin = ihrAdmin();
    $staff = User::factory()->create(['name' => 'Staff support']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();

    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($admin);
    app(SupportSession::class)->start($staff, $admin, 1, 'Kiểm tra', now()->addMinutes(30));
    // Livewire's test requests skip the middleware: hand each one this session, as StartSession does
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(IntegrationsSettings::class)
        ->call('requestHelp')->assertForbidden());

    Notification::assertNothingSent();
    expect(ihrTrail())->toBe([]);
});

it('is a held, named mail kind with an audit label in every language', function (): void {
    expect(MailKinds::of(TrackingHelpRequestNotification::class))->toBe('tracking_help')
        ->and(MailKinds::holdable('tracking_help'))->toBeTrue()
        ->and(app(AuditCatalog::class)->label('settings.integrations.help_requested'))->toBe('Nhờ hỗ trợ cài đặt theo dõi');

    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        foreach (['admin.em_rm_kind_tracking_help', 'admin.audit.act.settings.integrations.help_requested', 'admin.int.help_sent', 'notifications.mail.tracking_help_intro'] as $key) {
            expect(Lang::has($key, $locale, false))->toBeTrue("{$key} missing in {$locale}");
        }
    }
});

it('never lets a typed name become a link or an image in the support mail', function (): void {
    $mail = (new TrackingHelpRequestNotification('[Bấm vào đây](https://lua-dao.test)', 'a.example.test', '![x](https://lua-dao.test/p.png)', 'lan@khach.test'))
        ->toMail(new AnonymousNotifiable);
    $html = (string) $mail->render();

    expect($html)->not->toContain('href="https://lua-dao.test')
        ->and($html)->not->toContain('src="https://lua-dao.test')
        ->and($html)->toContain('[Bấm vào đây](https://lua-dao.test)')
        ->and($mail->subject)->toBe('Nhờ cài giúp theo dõi (website [Bấm vào đây](https://lua-dao.test))');
});
