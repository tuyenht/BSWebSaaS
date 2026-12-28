<?php

use App\Modules\Admin\Livewire\Platform\Sites\Detail;
use App\Modules\Admin\Livewire\Platform\Sites\Index;
use App\Modules\Admin\Livewire\Platform\Sites\ReopenDialog;
use App\Modules\Admin\Support\Sites\SiteDirectory;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Billing\Actions\ResumeIdleSite;
use App\Modules\Billing\Support\ResumeOutcome;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Models\TenantHistory;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * A free trial left unused is paused (status `paused`). The console shows it as such, says since when and
 * why, and lets staff who may change websites open it again with a reason. The trial is judged by the same
 * rules as when its owner signs in, so staff open nothing the trial does not allow.
 */

beforeEach(function (): void {
    truncateRbac();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate audit_logs, trial_claims, trial_claim_keys restart identity cascade');
    seedTenancy(); // customer T1 (id 1) with websites A (a.test) and B (b.test)
    deleteAllPlans();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    $this->app->instance('request', Request::create(rpHost().'/sites'));
    config(['trial.idle_pause_enabled' => true, 'trial.idle_pause_days' => 60, 'billing.trial_claim_keys' => ['current' => ['version' => 0, 'key' => ''], 'previous' => ['version' => 0, 'key' => '']]]);

    // T1 is on a free plan that allows one website; B belongs to another customer, so A's place is free
    $plan = (int) $admin->table('plans')->insertGetId(['key' => 'rp-free', 'name' => 'Dùng thử', 'is_active' => true, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('tenants')->where('id', 1)->update(['ulid' => (string) Str::ulid(), 'plan_id' => $plan]);
    $other = (int) $admin->table('tenants')->insertGetId(['ulid' => (string) Str::ulid(), 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->where('id', 1)->update(['ulid' => (string) Str::ulid(), 'name' => 'Tiệm bánh An']);
    $admin->table('sites')->where('id', 2)->update(['ulid' => (string) Str::ulid(), 'tenant_id' => $other]);
});

function rpHost(): string
{
    return 'http://'.config('tenancy.platform_host');
}

function rpStaff(string $role = 'super_admin'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

function rpSite(string $column, int $id = 1): mixed
{
    return DB::connection('pgsql_admin')->table('sites')->where('id', $id)->value($column);
}

/** An administrator of website A, with nothing on the platform. */
function rpMember(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'rp-admin', ['entries.view', 'settings.manage']));
    app(TeamContext::class)->forget();

    return $user;
}

/** @param array<string, mixed> $values */
function rpSet(array $values, int $id = 1): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', $id)->update($values);
}

/** Website A paused by the nightly pass: nobody opened it for 61 days. */
function rpPause(): void
{
    rpSet(['last_admin_seen_at' => now()->subDays(61)]);
    rpSet(['last_admin_seen_at' => now()], 2);
    expect(app(PauseIdleTrialSites::class)->handle())->toBe(1)->and(rpSite('status'))->toBe('paused');
}

/** The audit rows of a website opened again. */
function rpResumed(): array
{
    return AuditLog::query()->where('action', ResumeIdleSite::AUDIT)->orderBy('id')->get()->all();
}

/** Another website of the same customer takes the trial's place. */
function rpOverLimit(): void
{
    rpSet(['tenant_id' => 1], 2);
}

/** The customer's owner used their trial on website B of another customer. */
function rpTrialUsed(): void
{
    config(['billing.trial_claim_keys.current' => ['version' => 1, 'key' => str_repeat('k', 40)]]);
    $owner = User::factory()->create();
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->id]);
    expect(DB::transaction(fn (): bool => app(TrialClaims::class)->claim(TrialClaimKind::Email, $owner->email, 2, true)))->toBeTrue();
}

/** The key the trial claims are read with is gone. */
function rpUnchecked(): void
{
    rpTrialUsed();
    config(['billing.trial_claim_keys.current' => ['version' => 0, 'key' => '']]);
}

// ── who may ───────────────────────────────────────────────────────────────────────────────────

it('answers nobody without the right to change websites, method by method', function (string $who): void {
    rpPause();
    $allowed = rpStaff();
    $dialog = Livewire::actingAs($allowed)->test(ReopenDialog::class)->call('open', rpSite('ulid'))->set('reason', 'Khách gọi')->assertSet('isOpen', true);

    $user = $who === 'member of a website' ? rpMember() : rpStaff($who);
    Livewire::actingAs($user)->test(ReopenDialog::class)->assertForbidden();
    // the same dialog, taken over by someone who may not: neither method answers
    $this->actingAs($user);
    app(PlatformAccess::class)->forgetMemo();
    $dialog->call('submit')->assertForbidden();
    $second = Livewire::actingAs($allowed)->test(ReopenDialog::class);
    $this->actingAs($user);
    $second->call('open', rpSite('ulid'))->assertForbidden();

    expect(rpSite('status'))->toBe('paused')->and(rpResumed())->toBe([]);
})->with(['support', 'billing', 'member of a website']);

it('checks the right inside each method too, whatever ran before it', function (string $method, array $args): void {
    rpPause();
    $this->actingAs(rpStaff('support'));

    expect(fn () => app(ReopenDialog::class)->{$method}(...$args))
        ->toThrow(HttpException::class);
    expect(rpSite('status'))->toBe('paused');
})->with(['open' => ['open', ['x']], 'submit' => ['submit', []]]);

it('answers no support session, even of somebody who may change websites', function (string $method, array $args): void {
    rpPause();
    $staff = rpStaff();
    $this->actingAs($staff);
    $request = Request::create(rpHost().'/sites');
    $request->setLaravelSession(app('session.store'));
    $this->app->instance('request', $request);
    $dialog = app(ReopenDialog::class);
    $dialog->boot();                                                             // answered without a support session
    $request->session()->put('support_session', ['member_id' => $staff->getKey(), 'staff_id' => 99, 'site_id' => 1, 'expires_at' => now()->addHour()->getTimestamp()]);

    expect(fn () => $dialog->{$method}(...$args))->toThrow(HttpException::class);
    expect(rpSite('status'))->toBe('paused')->and(rpResumed())->toBe([]);
})->with(['boot' => ['boot', []], 'open' => ['open', ['x']], 'submit' => ['submit', []]]);

it('is not there on a website\'s own address, nor does a dialog opened on the console answer there', function (): void {
    rpPause();
    $staff = rpStaff();
    $dialog = Livewire::actingAs($staff)->test(ReopenDialog::class)->call('open', rpSite('ulid'))->set('reason', 'Khách gọi');
    $this->app->instance('request', Request::create('http://b.test/admin'));

    $dialog->call('submit')->assertNotFound();
    Livewire::actingAs($staff)->test(ReopenDialog::class)->assertNotFound();
    expect(rpSite('status'))->toBe('paused');
});

it('takes no website, name or verdict from the browser', function (string $property, mixed $value): void {
    rpPause();
    $dialog = Livewire::actingAs(rpStaff())->test(ReopenDialog::class)->call('open', rpSite('ulid'));

    expect(fn () => $dialog->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([['siteUlid', 'x'], ['siteName', 'x'], ['blocked', ''], ['failure', ''], ['customerUrl', 'https://x.test'], ['idleDays', 1], ['pausedAt', 'x'], ['max', 9]]);

// ── opening it ────────────────────────────────────────────────────────────────────────────────

it('opens the website again with the reason and who gave it on record, and starts counting the quiet days anew', function (): void {
    rpPause();
    $staff = rpStaff();
    $told = [];
    Event::listen(PublicSiteChanged::class, function (PublicSiteChanged $event) use (&$told): void {
        $told[] = [$event->siteId, DB::transactionLevel()];
    });

    Livewire::actingAs($staff)->test(ReopenDialog::class)
        ->call('open', rpSite('ulid'))
        ->assertSet('isOpen', true)->assertSet('blocked', '')->assertSet('failure', '')
        ->assertSee(__('admin.psites.reopen_title', ['name' => 'Tiệm bánh An']))
        ->assertSee('Khách vào lại được ngay, mọi nội dung như trước khi tạm dừng.')
        ->assertSee('Thêm 60 ngày không ai mở trang quản trị thì website lại tạm dừng.')
        ->set('reason', '  Khách gọi nhờ mở lại để sửa tiếp  ')
        ->call('submit')
        ->assertDispatched('bs-toast', text: 'Đã mở lại “Tiệm bánh An”.')
        ->assertDispatched(ReopenDialog::CHANGED)
        ->assertSet('isOpen', false)->assertSet('reason', '')->assertSet('tried', false)->assertSet('siteUlid', '')
        // a second click finds nothing to do
        ->call('submit')->assertNotDispatched('bs-toast');

    $rows = rpResumed();
    expect(rpSite('status'))->toBe('active')
        ->and(now()->diffInSeconds(rpSite('last_admin_seen_at'), true))->toBeLessThan(30)
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]->actor_id)->toBe($staff->id)
        ->and($rows[0]->actor_label)->toBe($staff->email)
        ->and($rows[0]->site_id)->toBe(1)
        ->and($rows[0]->meta)->toEqual(['from' => 'paused', 'reason' => 'Khách gọi nhờ mở lại để sửa tiếp', 'by_platform' => true])
        ->and($told)->toBe([[1, 0]]);                                            // once, after the commit
});

it('asks for the reason, and changes nothing without one', function (string $reason): void {
    rpPause();

    Livewire::actingAs(rpStaff())->test(ReopenDialog::class)
        ->call('open', rpSite('ulid'))->set('reason', $reason)->call('submit')
        ->assertSet('isOpen', true)->assertSet('tried', true)
        ->assertSee(__('admin.psites.reopen_reason_error', ['ph' => __('admin.psites.reopen_reason_ph')]))
        ->assertNotDispatched('bs-toast');

    expect(rpSite('status'))->toBe('paused')->and(rpResumed())->toBe([]);
})->with(['nothing' => '', 'only spaces' => "  \n "]);

it('keeps at most five hundred characters of the reason', function (): void {
    rpPause();
    Livewire::actingAs(rpStaff())->test(ReopenDialog::class)
        ->call('open', rpSite('ulid'))->set('reason', str_repeat('đ', 600))->call('submit');

    expect(rpResumed()[0]->meta['reason'])->toBe(str_repeat('đ', 500));
});

it('takes no reopening by staff without a proper reason, whoever calls it', function (string $reason): void {
    rpPause();
    $staff = rpStaff();

    expect(fn () => app(ResumeIdleSite::class)->reopenForStaff(1, $staff, $reason))->toThrow(InvalidArgumentException::class);
    expect(rpSite('status'))->toBe('paused');
})->with(['blank' => '   ', 'too long' => str_repeat('a', 501)]);

it('says nothing about pausing again when no rule would', function (string $case): void {
    rpPause();
    $case === 'rule off' ? config(['trial.idle_pause_enabled' => false]) : DB::connection('pgsql_admin')->table('plans')->update(['is_free' => false]);

    Livewire::actingAs(rpStaff())->test(ReopenDialog::class)->call('open', rpSite('ulid'))
        ->assertSet('isOpen', true)->assertSet('idleDays', null)
        ->assertDontSee('thì website lại tạm dừng');
})->with(['rule off', 'no free plan']);

// ── the trial does not allow it ───────────────────────────────────────────────────────────────

it('says why the trial does not open it before a reason is written, and where the plan is changed', function (string $case, string $sentence): void {
    rpPause();
    $case === 'over limit' ? rpOverLimit() : rpTrialUsed();
    $claims = DB::connection('pgsql_admin')->table('trial_claims')->count();

    $dialog = Livewire::actingAs(rpStaff())->test(ReopenDialog::class)->call('open', rpSite('ulid'))
        ->assertSet('isOpen', true)
        ->assertSee('Website tạm dừng từ '.app(SiteTime::class)->now()->format('d/m/Y').'. Dữ liệu giữ nguyên.')
        ->assertSee($sentence)
        ->assertDontSeeHtml('id="wn-reason"')
        ->assertSee('Đổi gói ở trang khách hàng')
        ->assertSeeHtml('/tenants/'.DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('ulid'));
    $dialog->set('reason', 'Vẫn mở')->call('submit')->assertNotDispatched('bs-toast');

    expect(rpSite('status'))->toBe('paused')->and(rpResumed())->toBe([])
        ->and(DB::connection('pgsql_admin')->table('trial_claims')->count())->toBe($claims);
})->with([
    'over limit' => ['over limit', 'mỗi khách chỉ được 1 website dùng thử cùng lúc'],
    'trial used' => ['trial used', 'Chủ của khách này đã dùng lượt dùng thử rồi'],
]);

it('offers no way to the customer\'s page to staff who may not open it', function (): void {
    rpPause();
    rpOverLimit();
    $staff = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => grantRole($staff, 'rp-sites', ['platform.sites.view', 'platform.sites.manage']));
    app(PlatformAccess::class)->forgetMemo();

    Livewire::actingAs($staff->fresh())->test(ReopenDialog::class)->call('open', rpSite('ulid'))
        ->assertSet('blocked', 'over_limit')->assertSet('customerUrl', '')
        ->assertDontSee('Đổi gói ở trang khách hàng')->assertDontSeeHtml('/tenants/');
});

it('records no trial claim by asking: opening the dialog leaves nothing behind', function (): void {
    rpPause();
    config(['billing.trial_claim_keys.current' => ['version' => 1, 'key' => str_repeat('k', 40)]]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => User::factory()->create()->id]);

    $dialog = Livewire::actingAs(rpStaff())->test(ReopenDialog::class)->call('open', rpSite('ulid'))->assertSet('blocked', '');
    expect(DB::connection('pgsql_admin')->table('trial_claims')->count())->toBe(0)->and(DB::transactionLevel())->toBe(0);

    $dialog->set('reason', 'Khách gọi')->call('submit');
    expect(DB::connection('pgsql_admin')->table('trial_claims')->count())->toBe(1)->and(rpSite('status'))->toBe('active');
});

it('keeps the website paused when the trial stopped allowing it while the dialog was open', function (string $case, string $blocked, string $failure): void {
    rpPause();
    $dialog = Livewire::actingAs(rpStaff())->test(ReopenDialog::class)->call('open', rpSite('ulid'))
        ->assertSet('blocked', '')->assertSet('failure', '')->set('reason', 'Khách gọi');
    match ($case) {
        'over limit' => rpOverLimit(),
        'trial used' => rpTrialUsed(),
        'not checked' => rpUnchecked(),
    };
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = [$log->level, $log->context];
    });

    $dialog->call('submit')->assertSet('isOpen', true)->assertSet('blocked', $blocked)->assertSet('failure', $failure)
        ->assertNotDispatched('bs-toast')->assertNotDispatched(ReopenDialog::CHANGED);

    expect(rpSite('status'))->toBe('paused')->and(rpResumed())->toBe([]);
    if ($failure === 'unchecked') {
        $dialog->assertSet('reason', 'Khách gọi')->assertSee(__('admin.psites.reopen_unchecked'))->assertSee(__('admin.list.retry'));
        expect($logged)->toContain(['warning', ['site_id' => 1]]);
    }
})->with([
    'over limit' => ['over limit', 'over_limit', ''],
    'trial used' => ['trial used', 'trial_used', ''],
    'not checked' => ['not checked', '', 'unchecked'],
]);

it('names no number when the customer\'s plan allows no website', function (): void {
    rpPause();
    $admin = DB::connection('pgsql_admin');
    $admin->table('plan_features')->insert(['plan_id' => $admin->table('tenants')->where('id', 1)->value('plan_id'), 'feature_key' => 'sites.max', 'value' => '0']);

    Livewire::actingAs(rpStaff())->test(ReopenDialog::class)->call('open', rpSite('ulid'))
        ->assertSet('blocked', 'over_limit')->assertSet('max', null)
        // the customer has no other website, and the sentence speaks of none
        ->assertSee('Gói của khách này hiện không cho mở thêm website dùng thử, nên website này vẫn tạm dừng. Muốn mở lại, khách cần chọn gói trả phí cho website này.')
        ->assertDontSee('website khác');
});

it('says it failed, keeps the reason, and opens the website on another try', function (): void {
    rpPause();
    $keys = config('billing.trial_claim_keys');
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => User::factory()->create()->id]);
    config(['billing.trial_claim_keys.current' => ['version' => 1, 'key' => 'short']]); // refused where it is used

    $dialog = Livewire::actingAs(rpStaff())->test(ReopenDialog::class)->call('open', rpSite('ulid'))
        ->assertSet('isOpen', true)->assertSet('failure', '')
        ->set('reason', 'Khách gọi')->call('submit')
        ->assertSet('failure', 'failed')->assertSet('isOpen', true)->assertSet('reason', 'Khách gọi')
        ->assertSee(__('admin.psites.reopen_failed'))->assertSee(__('admin.list.retry'))
        ->assertSeeHtml('x-effect="if (! $wire.isOpen) left = false"');   // the browser knows the property through $wire only
    expect(rpSite('status'))->toBe('paused')->and(rpResumed())->toBe([]);

    config(['billing.trial_claim_keys' => $keys]);
    $dialog->call('submit')->assertSet('isOpen', false)->assertDispatched('bs-toast', text: 'Đã mở lại “Tiệm bánh An”.');
    expect(rpSite('status'))->toBe('active')->and(rpResumed())->toHaveCount(1);
});

it('keeps the website paused and says so when the reason cannot be put on record', function (): void {
    rpPause();
    $dialog = Livewire::actingAs(rpStaff())->test(ReopenDialog::class)->call('open', rpSite('ulid'))->set('reason', 'Khách gọi');
    // the audit store refuses the row (the service is final: swap the facade's object)
    Audit::swap(new class
    {
        public function recordOrFail(): never
        {
            throw new RuntimeException('audit down');
        }

        /** @param  array<int, mixed>  $args */
        public function __call(string $method, array $args): mixed
        {
            return null;
        }
    });

    $dialog->call('submit')->assertSet('failure', 'failed')->assertSet('isOpen', true)->assertSet('reason', 'Khách gọi')->assertNotDispatched('bs-toast');

    expect(rpSite('status'))->toBe('paused')->and(DB::transactionLevel())->toBe(0);
});

it('says the website is open when only what follows the opening failed', function (): void {
    rpPause();
    $dialog = Livewire::actingAs(rpStaff())->test(ReopenDialog::class)->call('open', rpSite('ulid'))->set('reason', 'Khách gọi');
    Event::listen(PublicSiteChanged::class, fn () => DB::afterCommit(fn () => throw new RuntimeException('queue down')));

    $dialog->call('submit')->assertSet('isOpen', false)->assertSet('failure', '')
        ->assertDispatched('bs-toast', text: '“Tiệm bánh An” không còn tạm dừng nữa.')->assertDispatched(ReopenDialog::CHANGED);

    expect(rpSite('status'))->toBe('active')->and(rpResumed())->toHaveCount(1);
});

it('says the same when somebody else opened it while its own try failed', function (): void {
    rpPause();
    $dialog = Livewire::actingAs(rpStaff())->test(ReopenDialog::class)->call('open', rpSite('ulid'))->set('reason', 'Khách gọi');
    expect(app(ResumeIdleSite::class)->attempt(1))->toBe(ResumeOutcome::Opened);
    DB::listen(function ($query): void {
        if (str_starts_with($query->sql, "update sites set status = 'active'")) {
            throw new RuntimeException('connection lost');
        }
    });

    $dialog->call('submit')->assertSet('isOpen', false)
        ->assertDispatched('bs-toast', text: '“Tiệm bánh An” không còn tạm dừng nữa.')->assertDispatched(ReopenDialog::CHANGED);

    expect(rpResumed())->toHaveCount(1);
});

it('says what became of the website when it changed while the try failed', function (array $change, string $said): void {
    rpPause();
    $dialog = Livewire::actingAs(rpStaff())->test(ReopenDialog::class)->call('open', rpSite('ulid'))->set('reason', 'Khách gọi');
    app()->bind(ResumeIdleSite::class, function () use ($change): never {
        rpSet($change);

        throw new RuntimeException('connection lost');
    });

    $dialog->call('submit')->assertSet('isOpen', false)->assertSet('failure', '')
        ->assertDispatched('bs-toast', text: __($said, ['name' => 'Tiệm bánh An']))->assertDispatched(ReopenDialog::CHANGED);

    expect(rpResumed())->toBe([]);
})->with([
    'suspended' => [['status' => 'suspended'], 'admin.psites.reopen_not_paused'],
    'archived' => [['status' => 'archived'], 'admin.psites.reopen_not_paused'],
    'removed' => [['deleted_at' => '2026-12-24 00:00:00+00'], 'admin.psites.notfound_title'],
]);

it('takes no reason without a word in it, and says so', function (string $spaces): void {
    rpPause();
    Livewire::actingAs(rpStaff())->test(ReopenDialog::class)->call('open', rpSite('ulid'))
        ->set('reason', $spaces)->call('submit')->assertSet('isOpen', true)->assertSet('tried', true)
        ->assertSeeHtml('x-show="(true || left) && empty"');

    expect(rpSite('status'))->toBe('paused')->and(rpResumed())->toBe([])
        ->and(fn () => app(ResumeIdleSite::class)->reopenForStaff(1, rpStaff(), $spaces))->toThrow(InvalidArgumentException::class);
})->with(['plain' => '   ', 'no-break' => "\u{00A0}\u{00A0}", 'zero width' => "\u{200B}", 'wide' => "\u{3000}", 'signs' => '...', 'blank letters' => "\u{3164}\u{115F}\u{1160}\u{FFA0}"]);

it('asks the browser the same about a reason as the server', function (): void {
    rpPause();
    Livewire::actingAs(rpStaff())->test(ReopenDialog::class)->call('open', rpSite('ulid'))
        ->assertSeeHtml('return ! /(?![\u115F\u1160\u3164\uFFA0])[\p{L}\p{N}]/u.test(this.$wire.reason ?? \'\');');

    expect(array_map(ResumeIdleSite::saysSomething(...), ['Khách gọi', '再開', '7', "\u{3164}a", '…', "\u{3164}"]))
        ->toBe([true, true, true, true, false, false]);
});

// ── a website that is not paused ──────────────────────────────────────────────────────────────

it('never opens a website that is not paused, and has the page read it again', function (string $status, string $key): void {
    rpSet(['status' => $status]);
    $was = rpSite('last_admin_seen_at');
    $staff = rpStaff();

    Livewire::actingAs($staff)->test(ReopenDialog::class)->call('open', rpSite('ulid'))
        ->assertSet('isOpen', false)
        ->assertDispatched('bs-toast', text: __($key, ['name' => 'Tiệm bánh An']))
        ->assertDispatched(ReopenDialog::CHANGED);

    // and when it changed while the dialog was open
    rpSet(['status' => 'active']);
    rpPause();
    $dialog = Livewire::actingAs($staff)->test(ReopenDialog::class)->call('open', rpSite('ulid'))->set('reason', 'Khách gọi');
    rpSet(['status' => $status, 'last_admin_seen_at' => $was]);
    $dialog->call('submit')->assertSet('isOpen', false)
        ->assertDispatched('bs-toast', text: __($key, ['name' => 'Tiệm bánh An']))
        ->assertDispatched(ReopenDialog::CHANGED);

    expect(rpSite('status'))->toBe($status)->and(rpSite('last_admin_seen_at'))->toBe($was)->and(rpResumed())->toBe([]);
})->with([
    'suspended' => ['suspended', 'admin.psites.reopen_not_paused'],
    'archived' => ['archived', 'admin.psites.reopen_not_paused'],
    'open' => ['active', 'admin.psites.reopen_already'],
]);

it('says so when the owner opened it meanwhile, and leaves one record of it', function (): void {
    rpPause();
    $dialog = Livewire::actingAs(rpStaff())->test(ReopenDialog::class)->call('open', rpSite('ulid'))->set('reason', 'Khách gọi');
    expect(app(ResumeIdleSite::class)->attempt(1))->toBe(ResumeOutcome::Opened);

    $dialog->call('submit')->assertSet('isOpen', false)
        ->assertDispatched('bs-toast', text: '“Tiệm bánh An” đã được mở lại trước đó.');

    // the owner's record: no reason of the staff member's (who is the signed-in user of this test, hence by_platform)
    expect(rpResumed())->toHaveCount(1)->and(rpResumed()[0]->meta)->toEqual(['from' => 'paused', 'by_platform' => true]);
});

it('finds no website by its number, nor one that is gone', function (string $case): void {
    rpPause();
    $dialog = Livewire::actingAs(rpStaff())->test(ReopenDialog::class);
    $dialog->call('open', $case === 'number' ? '1' : (string) Str::ulid())
        ->assertSet('isOpen', false)->assertDispatched('bs-toast', text: __('admin.psites.notfound_title'));

    expect(rpSite('status'))->toBe('paused');
})->with(['number', 'unknown']);

// ── the pages ─────────────────────────────────────────────────────────────────────────────────

it('shows a paused website in its own group of the list, with «Mở lại» in its menu', function (): void {
    rpPause();
    $page = app(SiteDirectory::class)->page('', '', [], [], 20, '', '');
    expect($page['groups'])->toMatchArray(['all' => 2, 'active' => 1, 'suspended' => 0, 'paused' => 1])
        ->and(array_keys($page['groups']))->toBe(['all', 'active', 'provisioning', 'suspended', 'paused', 'archived']);

    Livewire::actingAs(rpStaff())->test(Index::class)
        ->set('tab', 'paused')->assertSet('tab', 'paused')
        ->assertSee('Tiệm bánh An')->assertSee('Tạm dừng')
        ->assertDontSee((string) rpSite('name', 2).'</a>', false)
        ->assertSeeHtml('open-site-reopen')->assertSeeHtml((string) rpSite('ulid'))
        ->set('tab', 'active')->assertDontSeeHtml("\$dispatch('open-site-reopen'");
});

it('reads the list again once the website is open: it leaves the group it was in', function (): void {
    rpPause();
    $list = Livewire::actingAs(rpStaff())->test(Index::class)->set('tab', 'paused')->assertSee('Tiệm bánh An');
    app(ResumeIdleSite::class)->attempt(1);

    $list->dispatch(ReopenDialog::CHANGED)->assertDontSee('Tiệm bánh An');
});

it('locks «Mở lại» with its reason for staff who may only look, and draws no dialog for them', function (): void {
    rpPause();
    $staff = rpStaff('support');
    $lock = 'việc này do Quản trị nền tảng làm.';

    foreach ([Livewire::actingAs($staff)->test(Index::class), Livewire::actingAs($staff)->test(Detail::class, ['ulid' => rpSite('ulid')])] as $page) {
        $page->assertSee('Mở lại')->assertSee($lock)
            ->assertDontSeeHtml('open-site-reopen')->assertDontSeeHtml('platform.sites.reopen-dialog');
    }
});

it('says on the website\'s page since when and why it is paused, as its pause recorded it', function (): void {
    config(['trial.idle_pause_days' => 45]);
    $this->travelTo('2026-12-01 03:00:00');
    rpSet(['last_admin_seen_at' => '2026-10-10 03:00:00+00']);
    rpSet(['last_admin_seen_at' => now()], 2);
    expect(app(PauseIdleTrialSites::class)->handle())->toBe(1);
    rpSet(['last_admin_seen_at' => '2026-10-09 03:00:00+00'], 2);
    config(['trial.idle_pause_days' => 30]); // the rule changed since

    $page = Livewire::actingAs(rpStaff())->test(Detail::class, ['ulid' => rpSite('ulid')])
        ->assertSeeHtml('Website dùng thử đang tạm dừng từ 01/12/2026</b> vì 45 ngày không ai mở trang quản trị (lần cuối 10/10/2026).')
        ->assertSee('đăng nhập là tự mở lại, nếu khách còn được dùng thử.')
        ->assertSeeHtml('open-site-reopen');

    app(ResumeIdleSite::class)->attempt(1);
    $page->dispatch(ReopenDialog::CHANGED)
        ->assertDontSee('Website dùng thử đang tạm dừng')->assertSee(__('admin.psites.status_active'))
        ->assertDontSeeHtml("\$dispatch('open-site-reopen'");
});

it('names no last visit when its idle days started again without one', function (string $case, bool $named): void {
    rpPause();
    $staff = rpStaff();
    match ($case) {
        'staff reopened it' => app(ResumeIdleSite::class)->reopenForStaff(1, $staff, 'Khách gọi'),
        'its owner reopened it' => app(ResumeIdleSite::class)->attempt(1),
        'it came onto the trial' => (function (): void {
            rpSet(['status' => 'active', 'last_admin_seen_at' => now()]);
            TenantHistory::query()->create(['tenant_id' => 1, 'kind' => TenantHistory::KIND_PLAN_CHANGED, 'reason' => 'x']);
        })(),
        'another customer changed plan' => (function (): void {
            rpSet(['status' => 'active', 'last_admin_seen_at' => now()]);
            TenantHistory::query()->create(['tenant_id' => rpSite('tenant_id', 2), 'kind' => TenantHistory::KIND_PLAN_CHANGED, 'reason' => 'x']);
        })(),
        'the release that counts visits was its last' => rpSet(['status' => 'active', 'last_admin_seen_at' => now()]),
    };
    expect(rpSite('status'))->toBe('active');
    $counted = rpSite('last_admin_seen_at');
    $this->travel(61)->days();
    rpSet(['last_admin_seen_at' => now()], 2);
    expect(app(PauseIdleTrialSites::class)->handle())->toBe(1);
    // website B was visited before, or got its first value from the same release
    rpSet(['last_admin_seen_at' => $case === 'the release that counts visits was its last' ? $counted : now()->subDays(90)], 2);

    $page = Livewire::actingAs($staff)->test(Detail::class, ['ulid' => rpSite('ulid')])->assertSee('vì 60 ngày không ai mở trang quản trị');
    $named ? $page->assertSee('(lần cuối ') : $page->assertDontSee('lần cuối');
})->with([
    'staff reopened it' => ['staff reopened it', false],
    'its owner reopened it' => ['its owner reopened it', true],
    'it came onto the trial' => ['it came onto the trial', false],
    'another customer changed plan' => ['another customer changed plan', true],
    'the release that counts visits was its last' => ['the release that counts visits was its last', false],
]);

it('names no quiet days when the website was paused for another reason, and no day when none is on record', function (bool $recorded): void {
    $this->travelTo('2026-12-01 03:00:00');
    $recorded
        ? expect(DB::transaction(fn (): bool => app(TrialSiteGuard::class)->pause(1, TrialSiteGuard::OVER_LIMIT)))->toBeTrue()
        : rpSet(['status' => 'paused']);

    Livewire::actingAs(rpStaff())->test(Detail::class, ['ulid' => rpSite('ulid')])
        ->assertSeeHtml($recorded ? 'Website dùng thử đang tạm dừng từ 01/12/2026</b>.' : 'Website dùng thử đang tạm dừng</b>.')
        ->assertDontSee('không ai mở trang quản trị');
})->with(['plan ended' => true, 'nothing on record' => false]);

it('reads the list in as many queries with many paused websites as with one', function (): void {
    rpPause();
    $staff = rpStaff();
    $count = function () use ($staff): int {
        $this->actingAs($staff)->get(rpHost().'/sites?status=paused')->assertOk()->assertSee('Tạm dừng');

        return countQueries(fn () => $this->actingAs($staff)->get(rpHost().'/sites?status=paused')->assertOk());
    };
    $one = $count();
    for ($i = 0; $i < 12; $i++) {
        DB::connection('pgsql_admin')->table('sites')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'name' => 'Web nghỉ '.$i, 'status' => 'paused', 'created_at' => now(), 'updated_at' => now()]);
    }

    expect($count())->toBe($one);
});

it('says it in each language, with every value filled in', function (string $locale, string $label): void {
    app()->setLocale($locale);
    rpPause();
    rpOverLimit();
    $staff = rpStaff();

    $detail = Livewire::actingAs($staff)->test(Detail::class, ['ulid' => rpSite('ulid')])->assertSee($label)->html();
    $dialog = Livewire::actingAs($staff)->test(ReopenDialog::class)->call('open', rpSite('ulid'))->assertSet('blocked', 'over_limit')->html();

    expect(__('admin.psites.status_paused'))->toBe($label)->and(__('admin.psites.group_paused'))->toBe($label)
        ->and($label)->not->toBe(__('admin.psites.status_suspended'))
        ->and(strip_tags($detail.$dialog))->not->toContain('admin.psites.')->not->toContain('admin.customers_dlg')->not->toMatch('/:(date|days|seen|name|max|ph)\b/')->not->toContain('[[');
})->with([['vi', 'Tạm dừng'], ['en', 'Paused'], ['ja', '休止中'], ['zh', '休眠中']]);
