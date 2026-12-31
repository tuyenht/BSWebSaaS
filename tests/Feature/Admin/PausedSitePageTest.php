<?php

use App\Modules\Admin\Http\Middleware\ResumePausedSite;
use App\Modules\Admin\Livewire\Dashboard;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Billing\Actions\ResumeIdleSite;
use App\Modules\Billing\Support\PauseReason;
use App\Modules\Billing\Support\ResumeOutcome;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\SiteNotActive;
use App\Modules\Tenancy\Http\Middleware\EnsureSiteActive;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * What a paused free-trial website tells the member who comes to its admin and does not open it:
 *  - its customer's owner, while their other unpaid websites take every place or their trial was used
 *    elsewhere: that, and how to go on; another owner or admin: only that the trial does not open it;
 *  - its owner or an admin, when opening it failed or could not be judged: «Thử lại»;
 *  - any other member: who can open it;
 *  - platform staff and a support session, and a website staff suspended: the plain page, as before.
 * And, once the owner or an admin did open it, one line on that website's «Tổng quan», once.
 * That nobody opened its admin for so many days is said only when the pause on record says so.
 */

const PZ_KEY = 'base64:'.'YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE=';
const PZ_UA = 'Mozilla/5.0 (support desk)';

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict', 'support.phone' => '0900 000 111', 'support.mailbox' => 'help@example.test']);
    pzReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Cache::flush();
    Notification::fake();
    Mail::fake();
    pzClaimKey(PZ_KEY);
});

afterEach(function (): void {
    pzReset();
});

function pzReset(): void
{
    truncateRbac();
    DB::connection('pgsql_admin')->statement('truncate site_notifications, users, site_settings, platform_settings, audit_logs, trial_claims, trial_claim_keys restart identity cascade');
    seedTenancy();
    deleteAllPlans();
}

function pzClaimKey(string $key): void
{
    config(['billing.trial_claim_keys' => ['current' => ['version' => 1, 'key' => $key], 'previous' => ['version' => 0, 'key' => '']]]);
}

/** A fresh user holding the corporate role template $name on website $site. */
function pzMember(string $name, int $site = 1, ?User $user = null): User
{
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
    $user ??= User::factory()->create();
    app(Tenancy::class)->enter($site, function () use ($name, $tpl, $user): void {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions($tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions']);
        $user->assignRole($role);
    });
    app(TeamContext::class)->forget();

    return $user;
}

/** @param array<string, mixed> $values */
function pzSite(int $site, array $values): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', $site)->update($values);
}

function pzStatus(int $site = 1): string
{
    return (string) DB::connection('pgsql_admin')->table('sites')->where('id', $site)->value('status');
}

/** Customer T1 (websites A and B) on the free plan. */
function pzTrial(): void
{
    $plan = Plan::query()->create(['key' => 'pz-'.strtolower((string) Str::ulid()), 'name' => 'Dùng thử', 'is_active' => true, 'sort_order' => 1, 'is_free' => true]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $plan->id]);
}

/** Website A paused by the nightly pass: nobody opened it for 61 days. */
function pzPausedIdle(): void
{
    config(['trial.idle_pause_enabled' => true]);
    pzSite(1, ['last_admin_seen_at' => now()->subDays(61)]);
    pzSite(2, ['last_admin_seen_at' => now()]);
    expect(app(PauseIdleTrialSites::class)->handle())->toBe(1)->and(pzStatus())->toBe('paused');
}

/** Website A paused because its plan ended and it may not be a trial. */
function pzPausedEnded(): void
{
    expect(DB::transaction(fn (): bool => app(TrialSiteGuard::class)->pause(1, TrialSiteGuard::OVER_LIMIT)))->toBeTrue();
}

/** $user is the owner of customer T1: the person the trial is judged for. */
function pzCustomerOf(User $user): User
{
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => $user->id]);

    return $user;
}

/** The owner's trial went to a website of another customer. */
function pzTrialUsedElsewhere(User $owner): void
{
    $admin = DB::connection('pgsql_admin');
    $other = (int) $admin->table('tenants')->insertGetId(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    pzSite(2, ['tenant_id' => $other]);
    $admin->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->id]);
    expect(DB::transaction(fn (): bool => app(TrialClaims::class)->claim(TrialClaimKind::Email, $owner->email, 2, true)))->toBeTrue();
}

/** The paused card of a page, from its key to its end. */
function pzCard(string $html, string $key): string
{
    expect(preg_match('#data-te-page="'.$key.'".*?</section>#s', $html, $card))->toBe(1);

    return $card[0];
}

/** How many main (filled) buttons a piece of page holds. */
function pzMain(string $html): int
{
    return substr_count($html, 'bg-admin-primary text-white');
}

/** The sentence about the days nobody came, as it opens the line of a paused page. */
function pzIdle(string $rest): string
{
    return e(__('errors.paused.because_idle', ['days' => 60, 'rest' => $rest]));
}

// ── the trial does not open it ────────────────────────────────────────────────────────────────

it('tells the customer\'s owner that another unpaid website of theirs takes the place, and how this one opens again', function (string $role): void {
    pzTrial();
    pzPausedIdle();
    app(UpgradeInvitation::class)->set(true);

    $html = (string) $this->actingAs(pzCustomerOf(pzMember($role)))->get('http://a.test/admin/content')->assertForbidden()
        ->assertHeader('Cache-Control', 'no-store, private')->getContent();

    $card = pzCard($html, 'paused-trial');
    expect($card)->toContain(e(__('errors.paused.title')), pzIdle('Bạn đang có website khác chưa trả phí, mà mỗi người chỉ được 1 website dùng thử cùng lúc.'), e(__('errors.paused.plan')))
        ->toContain('data-plan-lock-cta', 'href="mailto:help@example.test"', 'href="tel:0900000111"', e(__('errors.paused.call', ['phone' => '0900 000 111'])))
        // no screen of a paused website opens, the plans' own included: the button asks the support desk and says so
        ->toContain(e(__('admin.pu.contact')))->not->toContain(e(__('admin.plan_lock.cta')))->not->toContain('#pu-plans')
        ->not->toContain('data-te-action')
        ->and(pzMain($card))->toBe(1)
        ->and(substr_count($card, '<h1'))->toBe(1)
        ->and($html)->toContain('<title>'.e(__('errors.paused.title')), 'bsSession(')   // in the admin frame, titled
        ->not->toContain('data-te-page="suspended"')
        ->and(pzStatus())->toBe('paused');
})->with(['owner', 'admin']);                                                    // the person counts, not the role

it('says how many trial websites the customer\'s plan allows, and no number when it allows none', function (int $max): void {
    pzTrial();
    pzPausedIdle();
    $admin = DB::connection('pgsql_admin');
    $admin->table('plan_features')->insert(['plan_id' => $admin->table('tenants')->where('id', 1)->value('plan_id'), 'feature_key' => 'sites.max', 'value' => json_encode($max)]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 1, 'code' => 'cccccc', 'name' => 'C', 'status' => 'suspended', 'created_at' => now(), 'updated_at' => now()]);

    $card = pzCard((string) $this->actingAs(pzCustomerOf(pzMember('owner')))->get('http://a.test/admin')->assertForbidden()->getContent(), 'paused-trial');

    expect($card)->toContain(pzIdle($max === 0 ? __('errors.paused.admin') : __('errors.paused.other_owner', ['max' => 2])));
})->with(['two' => 2, 'none' => 0]);

it('says only that the trial does not open it when the number of trial websites cannot be read', function (): void {
    pzTrial();
    pzPausedIdle();
    $owner = pzCustomerOf(pzMember('owner'));
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = $log->level;
    });
    $broken = true;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings, $connection) use (&$broken): void {
        if ($broken && str_starts_with($sql, 'select "tenant_id" from "sites"')) {
            $broken = false;
            try {
                $connection->getPdo()->exec('select 1/0');
            } catch (PDOException) {
                // PostgreSQL now refuses the read itself, until its savepoint is rolled back
            }
        }
    });

    $html = (string) $this->actingAs($owner)->get('http://a.test/admin')->assertForbidden()->getContent();

    expect($broken)->toBeFalse()
        ->and(pzCard($html, 'paused-trial'))->toContain(pzIdle(__('errors.paused.admin')))->not->toContain('website khác')
        ->and($html)->toContain('bsSession(')   // the frame reads the database: the request goes on
        ->and($logged)->toContain('error')
        ->and(pzStatus())->toBe('paused');
});

it('tells an owner or admin who is not the customer\'s owner only that the trial does not open it', function (string $role, bool $used): void {
    pzTrial();
    pzPausedIdle();
    $customer = pzMember('owner');
    $used ? pzTrialUsedElsewhere($customer) : pzCustomerOf($customer);
    app(UpgradeInvitation::class)->set(true);

    $html = (string) $this->actingAs(pzMember($role))->get('http://a.test/admin')->assertForbidden()->getContent();

    $card = pzCard($html, 'paused-trial');
    expect($card)->toContain(pzIdle('Website này chưa mở lại được ở gói dùng thử.'))
        // both read what a paid plan does; it is offered to who may pay for it, and the admin reads whom to ask
        ->and($card)->toContain(e(__('errors.paused.plan')))
        ->and(str_contains($card, 'data-plan-lock-cta'))->toBe($role === 'owner')
        ->and(str_contains($card, 'mailto:'))->toBe($role === 'owner')
        ->and(str_contains($card, 'data-plan-lock-ask'))->toBe($role === 'admin')
        ->and(str_contains($card, '>Nhờ người quản lý thanh toán của website chọn gói trả phí.</p>'))->toBe($role === 'admin')
        ->and($card)->not->toContain('Bạn')->not->toContain('hủ website')->not->toContain('website khác')
        ->and(pzStatus())->toBe('paused');
})->with(['owner', 'admin'])->with(['another website takes the place' => false, 'trial used elsewhere' => true]);

it('tells the customer\'s owner that their trial was used on another website', function (string $role): void {
    pzTrial();
    pzPausedIdle();
    $customer = pzMember($role);
    pzTrialUsedElsewhere($customer);
    app(UpgradeInvitation::class)->set(true);

    $html = (string) $this->actingAs($customer)->get('http://a.test/admin')->assertForbidden()->getContent();

    $card = pzCard($html, 'paused-trial');
    expect($card)->toContain(pzIdle(__('errors.paused.used_owner')))->and(pzMain($card))->toBe(1)->and(pzStatus())->toBe('paused');
})->with(['owner', 'admin']);

it('offers no plan while the platform invites no upgrade, and names the support desk instead', function (): void {
    pzTrial();
    pzPausedIdle();

    $card = pzCard((string) $this->actingAs(pzMember('owner'))->get('http://a.test/admin')->assertForbidden()->getContent(), 'paused-trial');

    expect($card)->toContain(e(__('errors.paused.plan_ask')), 'href="tel:0900000111"')
        ->not->toContain('data-plan-lock-cta')->not->toContain('data-plan-lock-ask')->not->toContain(e(__('errors.paused.plan')));
});

it('leaves the sixty days out when the website was paused for another reason, or none is on record', function (string $case): void {
    pzTrial();
    if ($case === 'idle before, plan ended since') {
        pzPausedIdle();
        pzSite(1, ['status' => 'active']);
        $this->travel(1)->minutes();
    }
    $case === 'nothing on record' ? pzSite(1, ['status' => 'paused']) : pzPausedEnded();

    $card = pzCard((string) $this->actingAs(pzCustomerOf(pzMember('owner')))->get('http://a.test/admin')->assertForbidden()->getContent(), 'paused-trial');

    expect($card)->toContain('>'.e(__('errors.paused.other_owner', ['max' => 1])).'</p>');           // the whole line: nothing before it
})->with(['plan ended', 'idle before, plan ended since', 'nothing on record']);

it('takes the number of days from the pause on record, and from the rule only when none is recorded', function (bool $recorded, int $rule, ?int $days): void {
    config(['trial.idle_pause_days' => 45]);
    pzTrial();
    pzPausedIdle();
    if (! $recorded) {
        DB::connection('pgsql_admin')->table('audit_logs')->where('action', PauseIdleTrialSites::AUDIT)->update(['meta' => '{}']);
    }
    config(['trial.idle_pause_days' => $rule]);                                  // the rule changed since

    expect(app(PauseReason::class)->idleDays(1))->toBe($days);
    if ($days === null) {
        return;
    }
    $this->actingAs(pzMember('editor'))->get('http://a.test/admin')->assertForbidden()
        ->assertSee(__('errors.paused.because_idle', ['days' => $days, 'rest' => __('errors.paused.member')]));
})->with([
    'recorded, the rule shorter now' => [true, 30, 45],
    'recorded, the rule off now' => [true, 0, 45],
    'none recorded' => [false, 30, 30],
    'none recorded, the rule off now' => [false, 0, null],
]);

it('promises no other member that a sign-in opens the website, whatever it was paused for', function (string $case): void {
    pzTrial();
    $case === 'idle' ? pzPausedIdle() : pzPausedEnded();

    $card = pzCard((string) $this->actingAs(pzMember('editor'))->get('http://a.test/admin')->assertForbidden()->getContent(), 'paused-member');

    expect($card)->toContain('Hãy nhờ chủ website hoặc người có vai trò Quản trị đăng nhập để mở lại hoặc xem cách mở lại. Dữ liệu giữ nguyên.')
        ->not->toContain('mở lại ngay');
})->with(['idle', 'plan ended']);

// ── another member ────────────────────────────────────────────────────────────────────────────

it('tells any other member who can open the website, a role the website itself named «owner» included', function (string $case): void {
    pzTrial();
    pzPausedIdle();
    if ($case === 'own role named owner') {
        $member = User::factory()->create();
        app(Tenancy::class)->enter(1, function () use ($member): void {
            $role = Role::findOrCreate('owner', PermissionRegistry::GUARD);
            $role->forceFill(['level' => 10, 'is_system' => false])->save();
            $role->syncPermissions(['entries.view']);
            $member->assignRole($role);
        });
        app(TeamContext::class)->forget();
    } else {
        $member = pzMember('editor');
    }

    $html = (string) $this->actingAs($member)->get('http://a.test/admin')->assertForbidden()->getContent();

    $card = pzCard($html, 'paused-member');
    expect($card)->toContain(e(__('errors.paused.title')), pzIdle(__('errors.paused.member')), e(__('errors.paused.member_ask')), 'href="tel:0900000111"')
        ->not->toContain('data-plan-lock-cta')->not->toContain('data-te-action')
        ->and(pzMain($card))->toBe(0)                                             // as drawn: the support desk is all there is to press
        ->and(substr_count($card, 'href='))->toBe(1)
        ->and($html)->toContain('bsSession(')
        ->and(pzStatus())->toBe('paused')
        ->and(AuditLog::query()->where('action', ResumeIdleSite::AUDIT)->exists())->toBeFalse();
})->with(['editor', 'own role named owner']);

it('stays closed to a member whose owner role is another website\'s', function (): void {
    $member = pzMember('owner', 2, pzMember('editor'));
    $admin = DB::connection('pgsql_admin');
    $admin->table('model_has_roles')->insert(['site_id' => 1] + (array) $admin->table('model_has_roles')->where(['site_id' => 2, 'model_id' => $member->id])->first(['role_id', 'model_type', 'model_id']));

    pzSite(1, ['status' => 'paused']);

    $html = (string) $this->actingAs($member)->get('http://a.test/admin')->assertForbidden()->getContent();
    expect($html)->toContain('data-te-page="paused-member"');
    expect(pzStatus())->toBe('paused');
});

it('escapes what the configuration puts on the page, and falls back to another channel without a phone', function (): void {
    pzSite(1, ['status' => 'paused']);
    $editor = pzMember('editor');

    config(['support.phone' => '0900<b>1</b>"']);
    $card = pzCard((string) $this->actingAs($editor)->get('http://a.test/admin')->assertForbidden()->getContent(), 'paused-member');
    expect($card)->toContain('0900&lt;b&gt;1&lt;/b&gt;&quot;')->not->toContain('0900<b>');

    config(['support.phone' => '', 'support.zalo' => '']);
    $card = pzCard((string) $this->actingAs($editor)->get('http://a.test/admin')->assertForbidden()->getContent(), 'paused-member');
    expect($card)->toContain('href="mailto:help@example.test"')->not->toContain('tel:');
});

it('speaks the member\'s language', function (string $locale): void {
    pzTrial();
    pzPausedIdle();

    $html = (string) $this->actingAs(pzMember('editor'))->withSession(['locale' => $locale])->get('http://a.test/admin')->assertForbidden()->getContent();

    $words = json_decode((string) file_get_contents(lang_path($locale.'.json')), true);
    expect($html)->toContain(e($words['errors.paused.title']), e(strtr($words['errors.paused.because_idle'], [':days' => '60', ':rest' => $words['errors.paused.member']])));
})->with(['vi', 'en', 'ja', 'zh']);

// ── opening it failed ─────────────────────────────────────────────────────────────────────────

it('offers «Thử lại» when opening the website fails or cannot be judged, reports it, and leaves it paused', function (string $case): void {
    pzTrial();
    $owner = pzMember('owner');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = $log->level;
    });
    if ($case === 'no claim key') {
        pzTrialUsedElsewhere($owner);
        pzClaimKey('');
    } else {
        pzSite(2, ['status' => 'paused']);
        DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->id]);
    }
    if ($case === 'refused claim key') {
        pzClaimKey('short');
    }
    pzSite(1, ['status' => 'paused']);
    $broken = $case === 'the record cannot be written';
    if ($broken) {
        // a statement PostgreSQL refuses, after the website was opened inside the savepoint
        DB::connection()->beforeExecuting(function (string $sql, array $bindings, $connection) use (&$broken): void {
            if ($broken && str_starts_with($sql, 'insert into "audit_logs"')) {
                $broken = false;
                $connection->getPdo()->exec('select 1/0');
            }
        });
    }

    $html = (string) $this->actingAs($owner)->get('http://a.test/admin/content')->assertForbidden()->getContent();

    $card = pzCard($html, 'paused-failed');
    expect($card)->toContain(e(__('errors.paused.failed_title')), e(__('errors.paused.failed')), e(__('errors.paused.failed_next')), 'data-te-action="reload"', e(__('errors.retry')), 'href="tel:0900000111"')
        ->and(pzMain($card))->toBe(1)
        ->and($html)->toContain('bsSession(')->not->toContain('SQLSTATE')->not->toContain('division')   // the frame reads the database: the request goes on
        ->and($logged)->toContain($case === 'no claim key' ? 'warning' : 'error')
        ->and(pzStatus())->toBe('paused')
        ->and(AuditLog::query()->where('action', ResumeIdleSite::AUDIT)->exists())->toBeFalse()
        ->and(session()->has('admin.site_reopened'))->toBeFalse();

    if ($case === 'the record cannot be written') {
        // pressed again once the fault is gone, it opens
        $this->get('http://a.test/admin/content')->assertOk();
        expect(pzStatus())->toBe('active');
    }
})->with(['no claim key', 'refused claim key', 'the record cannot be written']);

it('gives a Livewire update, a JSON caller and a sent form the fault itself when opening the website fails', function (string $caller): void {
    pzSite(1, ['status' => 'paused']);
    $owner = pzMember('owner');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = $log->level;
    });
    $broken = true;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings, $connection) use (&$broken): void {
        if ($broken && str_starts_with($sql, 'insert into "audit_logs"')) {
            $broken = false;
            $connection->getPdo()->exec('select 1/0');
        }
    });
    $this->actingAs($owner);

    $answer = match ($caller) {
        'json' => $this->getJson('http://a.test/admin'),
        'livewire' => $this->get('http://a.test/admin', ['X-Livewire' => '1']),
        default => $this->post('http://a.test/admin/theme-preference', ['theme' => 'dark']),
    };

    $html = (string) $answer->assertStatus(500)->getContent();
    expect($broken)->toBeFalse()
        ->and($html)->not->toContain('data-te-page="paused')->not->toContain('data-te-page="suspended"')
        ->and(array_count_values($logged)['error'] ?? 0)->toBeGreaterThan(0)
        ->and(pzStatus())->toBe('paused')
        ->and(session()->has('admin.site_reopened'))->toBeFalse();
})->with(['livewire', 'json', 'form']);

// ── unchanged ─────────────────────────────────────────────────────────────────────────────────

it('keeps the plain page for platform staff, one who also edits the website included', function (string $role): void {
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();
    if ($role === 'support') {
        pzMember('editor', 1, $staff);
    }
    pzSite(1, ['status' => 'paused']);

    $html = (string) $this->actingAs($staff)->get('http://a.test/admin')->assertForbidden()->getContent();

    expect($html)->toContain('data-te-page="suspended"', e(__('errors.suspended.title')))->not->toContain('data-te-page="paused')
        ->and(pzStatus())->toBe('paused');
})->with(['super_admin', 'support']);

it('keeps a support session out of a paused website with nothing about its trial', function (): void {
    $owner = pzMember('owner');
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $token = app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail(1), $owner, 'Khách nhờ sửa trang chủ', 30, PZ_UA);
    $this->withHeader('User-Agent', PZ_UA)->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);
    pzSite(1, ['status' => 'paused']);

    $html = (string) $this->withHeader('User-Agent', PZ_UA)->get('http://a.test/admin')->getContent();

    expect($html)->not->toContain('data-te-page="paused')->and(pzStatus())->toBe('paused')
        ->and(session()->has('admin.site_reopened'))->toBeFalse();
});

it('keeps the plain page on a website staff suspended, for its owner and any member', function (string $role): void {
    pzSite(1, ['status' => 'suspended']);

    $html = (string) $this->actingAs(pzMember($role))->get('http://a.test/admin')->assertForbidden()->getContent();

    expect($html)->toContain('data-te-page="suspended"')->not->toContain('data-te-page="paused')->and(pzStatus())->toBe('suspended');
})->with(['owner', 'editor']);

it('answers a JSON caller and a Livewire update on a paused website as before', function (): void {
    pzTrial();
    pzPausedIdle();
    $this->actingAs(pzMember('owner'));

    // the app renders JSON only under api/*: a fetch() caller keeps the framework's own page
    $json = (string) $this->getJson('http://a.test/admin')->assertForbidden()->getContent();
    expect($json)->not->toContain('data-te-page');
    $html = (string) $this->get('http://a.test/admin', ['X-Livewire' => '1'])->assertForbidden()->getContent();
    expect($html)->toContain('data-te-page="suspended"')->not->toContain('data-te-page="paused');
});

// ── it is open again ──────────────────────────────────────────────────────────────────────────

// ── leaving for another website of theirs ──

it('lets an owner whom the page refuses go to their other website, and leaves this one paused', function (): void {
    pzTrial();
    pzPausedIdle();
    $owner = pzCustomerOf(pzMember('owner', 2, pzMember('owner')));
    $before = DB::connection('pgsql_admin')->table('sites')->where('id', 1)->first();

    $html = (string) $this->actingAs($owner)->get('http://a.test/admin')->assertForbidden()->getContent();
    expect(pzCard($html, 'paused-trial'))->not->toBe('')
        ->and($html)->toContain('data-bs-lazy="bsSiteSwitcher"', 'data-bs-lazy="bsSiteButton"');

    $answer = $this->actingAs($owner)->getJson('http://a.test/admin/websites/mine')->assertOk();
    expect(array_map(fn (array $row): array => [$row['domain'], $row['current']], $answer->json('sites')))->toBe([['a.test', true], ['b.test', false]])
        ->and($answer->json('create'))->toBeNull()   // the order page of a paused website does not open
        ->and(DB::connection('pgsql_admin')->table('sites')->where('id', 1)->first())->toEqual($before);   // no visit noted either
});

it('does not reopen a website for its owner by listing where else they may go', function (string $role): void {
    $member = pzMember($role, 2, pzMember($role));
    pzSite(1, ['status' => 'paused']);

    $this->actingAs($member)->getJson('http://a.test/admin/websites/mine')->assertOk()->assertJsonCount(2, 'sites');
    expect(pzStatus())->toBe('paused')
        ->and(AuditLog::query()->where('action', 'billing.site.resumed')->exists())->toBeFalse()
        ->and(DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('last_admin_seen_at'))->toBeNull();

    $this->actingAs($member)->get('http://a.test/admin')->assertOk();   // opening a page does
    expect(pzStatus())->toBe('active');
})->with(['owner', 'admin']);

it('shows the way to another website to any other member, and none to a member of this one alone', function (): void {
    $both = pzMember('editor', 2, pzMember('editor'));
    $here = pzMember('editor');
    pzSite(1, ['status' => 'paused']);

    $html = (string) $this->actingAs($both)->get('http://a.test/admin')->assertForbidden()->getContent();
    expect(pzCard($html, 'paused-member'))->not->toBe('')->and($html)->toContain('data-bs-lazy="bsSiteSwitcher"');
    $this->actingAs($both)->getJson('http://a.test/admin/websites/mine')->assertOk()->assertJsonPath('sites.*.domain', ['a.test', 'b.test']);
    // from the other website the paused one opens for them as little as before, so it is not listed there
    $this->actingAs($both)->getJson('http://b.test/admin/websites/mine')->assertOk()->assertJsonPath('sites.*.domain', ['b.test']);

    $html = (string) $this->actingAs($here)->get('http://a.test/admin')->assertForbidden()->getContent();
    expect(pzCard($html, 'paused-member'))->not->toBe('')->and($html)->not->toContain('bsSiteSwitcher')->not->toContain('bsSiteButton');
    expect(pzStatus())->toBe('paused');
});

it('refuses the list of a paused website to a stranger, a guest and a support session', function (): void {
    $owner = pzMember('owner', 2, pzMember('owner'));
    $stranger = pzMember('owner', 2);
    pzSite(1, ['status' => 'paused']);
    $this->getJson('http://a.test/admin/websites/mine')->assertRedirect('http://a.test/admin/login');
    $this->actingAs($stranger)->getJson('http://a.test/admin/websites/mine')->assertForbidden();

    $request = Request::create('http://a.test/admin/websites/mine');
    $request->setLaravelSession(app('session.store'));
    $request->setUserResolver(fn () => $owner);
    $request->setRouteResolver(fn () => app('router')->getRoutes()->getByName('admin.websites.mine'));
    $request->attributes->set(EnsureSiteActive::PAUSED, true);
    app()->instance('request', $request);
    $this->actingAs($owner);
    $request->session()->put('support_session', ['member_id' => $owner->getKey(), 'staff_id' => 1, 'site_id' => 1, 'expires_at' => now()->addHour()->getTimestamp()]);
    expect(fn () => app(Tenancy::class)->enter(1, fn () => app(ResumePausedSite::class)->handle($request, fn () => response('open'))))
        ->toThrow(SiteNotActive::class);
    expect(pzStatus())->toBe('paused');
});

it('answers platform staff without a role on a paused website with an empty list', function (): void {
    pzSite(1, ['status' => 'paused']);
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('super_admin'));

    $this->actingAs($staff)->getJson('http://a.test/admin/websites/mine')->assertOk()->assertExactJson(['sites' => [], 'create' => null]);
    expect(pzStatus())->toBe('paused');
});

it('says once on «Tổng quan» that the website is open again, whichever page the sign-in came to first', function (string $role): void {
    pzTrial();
    pzPausedIdle();
    pzSite(2, ['status' => 'paused']);                                           // room for A
    $member = pzMember($role);

    $this->actingAs($member)->get('http://a.test/admin/content')->assertOk()->assertDontSee('data-state="site-reopened"', false);
    expect(pzStatus())->toBe('active');

    $html = (string) $this->get('http://a.test/admin')->assertOk()->getContent();
    expect($html)->toContain('data-state="site-reopened"', e(__('dash.reopened')), e(__('dash.reopened_text')), e(__('dash.reopened_idle', ['days' => 60])), 'wire:click="ackReopened"', e(__('admin.hint.ok')));

    $this->get('http://a.test/admin')->assertOk()->assertDontSee('data-state="site-reopened"', false);
})->with(['owner', 'admin']);

it('says it on the visit that opened the website, without the sixty days when that was not why', function (): void {
    pzTrial();
    pzPausedEnded();
    pzSite(2, ['status' => 'paused']);

    $html = (string) $this->actingAs(pzMember('owner'))->get('http://a.test/admin')->assertOk()->getContent();

    expect($html)->toContain('data-state="site-reopened"', e(__('dash.reopened')))->not->toContain(e(__('dash.reopened_idle', ['days' => 60])));
});

it('never says it on another website of the same member', function (): void {
    $owner = pzMember('owner', 2, pzMember('owner'));
    pzSite(1, ['status' => 'paused']);

    $this->actingAs($owner)->get('http://a.test/admin/content')->assertOk();
    $this->get('http://b.test/admin')->assertOk()->assertDontSee('data-state="site-reopened"', false);
    $this->get('http://a.test/admin')->assertOk()->assertSee('data-state="site-reopened"', false);
});

it('says it to nobody when another request had opened the website first', function (): void {
    pzSite(1, ['status' => 'paused']);
    expect(app(ResumeIdleSite::class)->attempt(1))->toBe(ResumeOutcome::Opened)
        ->and(app(ResumeIdleSite::class)->attempt(1))->toBe(ResumeOutcome::AlreadyOpen);
    pzSite(1, ['status' => 'suspended']);
    expect(app(ResumeIdleSite::class)->attempt(1))->toBe(ResumeOutcome::NotPaused)
        ->and(app(ResumeIdleSite::class)->handle(1))->toBeFalse();
    pzSite(1, ['status' => 'active']);

    $this->actingAs(pzMember('owner'))->get('http://a.test/admin')->assertOk()->assertDontSee('data-state="site-reopened"', false);
});

it('says it to nobody when another request opens the website while this one is judged', function (): void {
    pzSite(1, ['status' => 'paused']);
    $waiting = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$waiting): void {
        if ($waiting && str_starts_with($sql, "update sites set status = 'active'")) {
            $waiting = false;
            pzSite(1, ['status' => 'active']);
        }
    });

    $this->actingAs(pzMember('owner'))->get('http://a.test/admin')->assertOk()->assertDontSee('data-state="site-reopened"', false);

    expect($waiting)->toBeFalse()
        ->and(pzStatus())->toBe('active')
        ->and(AuditLog::query()->where('action', ResumeIdleSite::AUDIT)->exists())->toBeFalse();
});

it('neither opens nor judges a paused website for a menu warm-up', function (): void {
    pzSite(1, ['status' => 'paused']);
    $this->actingAs(pzMember('owner'));
    $locks = 0;
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        $locks += str_contains($query->sql, 'for no key update') ? 1 : 0;
    });

    $this->get('http://a.test/admin', ['X-Bs-Nav-Warm' => '1'])->assertForbidden();

    expect(pzStatus())->toBe('paused')->and($locks)->toBe(0);

    $this->flushHeaders();
    $this->get('http://a.test/admin')->assertOk()->assertSee('data-state="site-reopened"', false);
    expect(pzStatus())->toBe('active')->and($locks)->toBeGreaterThan(0);
});

it('keeps the line through a menu warm-up, whose answer the browser drops', function (): void {
    pzSite(1, ['status' => 'paused']);
    $this->actingAs(pzMember('owner'))->get('http://a.test/admin/content')->assertOk();

    $this->get('http://a.test/admin/content', ['X-Bs-Nav-Warm' => '1'])->assertOk()->assertHeaderMissing('X-Bs-Nav-Warm');
    $this->get('http://a.test/admin', ['X-Bs-Nav-Warm' => '1'])->assertOk()->assertHeader('X-Bs-Nav-Warm', 'skip');
    $this->flushHeaders();
    $this->get('http://a.test/admin')->assertOk()->assertSee('data-state="site-reopened"', false);
    $this->get('http://a.test/admin', ['X-Bs-Nav-Warm' => '1'])->assertOk()->assertHeaderMissing('X-Bs-Nav-Warm');
});

it('leaves a warm-up of another website alone while the line waits', function (): void {
    $owner = pzMember('owner', 2, pzMember('owner'));
    pzSite(1, ['status' => 'paused']);
    $this->actingAs($owner)->get('http://a.test/admin/content')->assertOk();

    $this->get('http://b.test/admin', ['X-Bs-Nav-Warm' => '1'])->assertOk()->assertHeaderMissing('X-Bs-Nav-Warm');
    $this->get('http://a.test/admin', ['X-Bs-Nav-Warm' => '1'])->assertOk()->assertHeader('X-Bs-Nav-Warm', 'skip');
});

it('puts the line away with «Đã hiểu», for a signed-in member only', function (): void {
    $owner = pzMember('owner');
    session()->put('admin.site_reopened.1', true);

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $screen = Livewire::actingAs($owner)->test(Dashboard::class)
            ->assertSet('reopened', true)->assertSeeHtml('data-state="site-reopened"')
            ->call('ackReopened')
            ->assertDispatched('dash-focus', id: 'tq-h1')
            ->assertDontSeeHtml('data-state="site-reopened"');
        auth()->logout();
        $screen->call('ackReopened')->assertForbidden();
    });
});

// ── what it costs ─────────────────────────────────────────────────────────────────────────────

it('asks nothing more of the database on a website that is open', function (): void {
    $this->actingAs(pzMember('owner'))->get('http://a.test/admin')->assertOk();   // the caches fill
    $reasons = 0;
    DB::listen(function ($query) use (&$reasons): void {
        $reasons += str_contains($query->sql, 'audit_logs') ? 1 : 0;
    });
    $asked = fn (): int => countQueries(fn () => $this->get('http://a.test/admin')->assertOk());

    $with = $asked();
    $this->withoutMiddleware(ResumePausedSite::class);
    $without = $asked();

    expect($with)->toBe($without)->toBeGreaterThan(0)
        ->and($reasons)->toBe(0);                                                // «Tổng quan» itself: why it was paused is read only after opening one
});

it('reads why a website was paused in one statement, on the index of its own rows', function (): void {
    pzTrial();
    pzPausedIdle();
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = [$query->sql, $query->bindings];
    });

    expect(app(PauseReason::class)->idleDays(1))->toBe(60)
        ->and(app(PauseReason::class)->idleDays(2))->toBeNull();
    $reads = array_values(array_filter($sql, fn (array $q): bool => str_contains($q[0], 'audit_logs')));
    expect($reads)->toHaveCount(2);

    $plan = DB::transaction(function () use ($reads): string {
        DB::statement('set local enable_seqscan = off');

        return implode("\n", array_map(fn (object $row): string => (string) current((array) $row), DB::select('explain '.$reads[0][0], $reads[0][1])));
    });
    expect($plan)->toContain('site_id_created_at')->not->toContain('Seq Scan');
});
