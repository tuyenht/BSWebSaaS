<?php

use App\Modules\Admin\Livewire\Platform\Sites\Detail;
use App\Modules\Admin\Livewire\Platform\Sites\Index;
use App\Modules\Admin\Livewire\Platform\Sites\ReopenDialog;
use App\Modules\Admin\Livewire\Platform\Sites\StatusDialog;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Billing\Actions\ResumeIdleSite;
use App\Modules\Billing\Actions\SuspendSite;
use App\Modules\Billing\Support\ResumeOutcome;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * Platform staff suspend an open website and open a suspended one again, one or several at a time, with a
 * reason kept on record. Only these two statuses change hands here: a free trial paused by itself opens by the
 * trial's own rules, as does a suspended website whose paid plan ended meanwhile, and nothing else of the
 * website (its plan, its data) is touched.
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
    $this->app->instance('request', Request::create(suspHost().'/sites'));
    config(['trial.idle_pause_enabled' => true, 'trial.idle_pause_days' => 60, 'billing.trial_claim_keys' => ['current' => ['version' => 0, 'key' => ''], 'previous' => ['version' => 0, 'key' => '']]]);

    $plan = (int) $admin->table('plans')->insertGetId(['key' => 'su-free', 'name' => 'Dùng thử', 'is_active' => true, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('tenants')->where('id', 1)->update(['ulid' => (string) Str::ulid(), 'plan_id' => $plan]);
    $other = (int) $admin->table('tenants')->insertGetId(['ulid' => (string) Str::ulid(), 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->where('id', 1)->update(['ulid' => (string) Str::ulid(), 'name' => 'Tiệm bánh An', 'last_admin_seen_at' => now()->subDays(3)]);
    $admin->table('sites')->where('id', 2)->update(['ulid' => (string) Str::ulid(), 'name' => 'Nha khoa Bình', 'tenant_id' => $other, 'last_admin_seen_at' => now()->subDays(3)]);
});

function suspHost(): string
{
    return 'http://'.config('tenancy.platform_host');
}

function suspStaff(string $role = 'super_admin'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

function suspMember(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'su-admin', ['entries.view', 'settings.manage']));
    app(TeamContext::class)->forget();

    return $user;
}

function suspSite(string $column, int $id = 1): mixed
{
    return DB::connection('pgsql_admin')->table('sites')->where('id', $id)->value($column);
}

/** @param array<string, mixed> $values */
function suspSet(array $values, int $id = 1): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', $id)->update($values);
}

/** Another website, of a customer of its own. */
function suspMore(string $name, string $status = 'active'): int
{
    $admin = DB::connection('pgsql_admin');
    $tenant = (int) $admin->table('tenants')->insertGetId(['ulid' => (string) Str::ulid(), 'name' => 'Khách '.$name, 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);

    return (int) $admin->table('sites')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => $tenant, 'name' => $name, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
}

/** A paid plan of website $id in $status, its last change at $changedAt. */
function suspPlan(string $status, CarbonInterface $changedAt, int $id = 1): void
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId(['key' => 'su-'.Str::lower(Str::random(8)), 'name' => 'Doanh nghiệp', 'is_active' => true, 'is_free' => false, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $item = (int) $admin->table('billing_items')->insertGetId(['code' => 'plan.su'.Str::lower(Str::random(6)), 'kind' => 'plan', 'recurrence' => 'monthly', 'scope' => 'site', 'plan_id' => $plan]);
    $price = (int) $admin->table('billing_item_prices')->insertGetId(['item_id' => $item, 'effective_from' => DB::raw("clock_timestamp() - interval '1 day'"), 'price_vnd' => 100_000, 'apply_to' => 'renewal']);
    $admin->table('subscriptions')->insert([
        'ulid' => (string) Str::ulid(), 'tenant_id' => suspSite('tenant_id', $id), 'site_id' => $id, 'item_id' => $item, 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => $price, 'status' => $status, 'current_period_start' => now()->subDays(30), 'current_period_end' => now(), 'updated_at' => $changedAt,
    ]);
}

/** Another website of customer T1, a free trial. */
function suspOtherTrial(string $status = 'active'): int
{
    $id = suspMore('Thử hai', $status);
    suspSet(['tenant_id' => 1], $id);

    return $id;
}

/** The trial of customer T1's owner went to website 2, of another customer. */
function suspTrialUsed(): void
{
    config(['billing.trial_claim_keys.current' => ['version' => 1, 'key' => str_repeat('k', 40)]]);
    $owner = User::factory()->create();
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->id]);
    expect(DB::transaction(fn (): bool => app(TrialClaims::class)->claim(TrialClaimKind::Email, $owner->email, 2, true)))->toBeTrue();
}

/** @return list<AuditLog> what was put on record about websites suspended and opened again */
function suspRecords(): array
{
    return AuditLog::query()->whereIn('action', [SuspendSite::SUSPENDED, SuspendSite::OPENED])->orderBy('id')->get()->all();
}

/** @param list<int> $ids */
function suspDialog(User $staff, string $mode, array $ids): mixed
{
    return Livewire::actingAs($staff)->test(StatusDialog::class)->call('open', $mode, array_map(fn (int $id): string => suspSite('ulid', $id), $ids));
}

/** The audit store refuses rows (the service is final: swap the facade's object), all or only those about website $only. */
function suspAuditDown(?int $only = null): void
{
    Audit::swap(new class($only, Audit::getFacadeRoot())
    {
        public function __construct(private ?int $only, private object $real) {}

        /** @param array<string, mixed> $context */
        public function recordOrFail(string $action, array $context = []): string
        {
            if ($this->only === null || $context['site_id'] === $this->only) {
                throw new RuntimeException('audit down');
            }

            return $this->real->recordOrFail($action, $context);
        }

        /** @param array<int, mixed> $args */
        public function __call(string $method, array $args): mixed
        {
            return $this->real->{$method}(...$args);
        }
    });
}

// ── who may ───────────────────────────────────────────────────────────────────────────────────

it('answers nobody without the right to change websites', function (string $who): void {
    $dialog = suspDialog(suspStaff(), 'suspend', [1])->assertSet('isOpen', true)->set('reason', 'Quá hạn');
    $user = $who === 'member of a website' ? suspMember() : suspStaff($who);

    Livewire::actingAs($user)->test(StatusDialog::class)->assertForbidden();
    // the same dialog, taken over by someone who may not
    $this->actingAs($user);
    app(PlatformAccess::class)->forgetMemo();
    $dialog->call('submit')->assertForbidden();

    expect(suspSite('status'))->toBe('active')->and(suspRecords())->toBe([]);
})->with(['support', 'billing', 'member of a website']);

it('checks the right inside each method, and answers no support session', function (string $method, array $args): void {
    $this->actingAs(suspStaff('support'));
    expect(fn () => app(StatusDialog::class)->{$method}(...$args))->toThrow(HttpException::class);

    $staff = suspStaff();
    $this->actingAs($staff);
    $request = Request::create(suspHost().'/sites');
    $request->setLaravelSession(app('session.store'));
    $this->app->instance('request', $request);
    $dialog = app(StatusDialog::class);
    $dialog->boot();                                                             // answered without a support session
    $request->session()->put('support_session', ['member_id' => $staff->getKey(), 'staff_id' => 99, 'site_id' => 1, 'expires_at' => now()->addHour()->getTimestamp()]);
    expect(fn () => $dialog->{$method}(...$args))->toThrow(HttpException::class);
})->with(['boot' => ['boot', []], 'open' => ['open', ['suspend', ['x']]], 'submit' => ['submit', []], 'undo' => ['undo', []], 'dismissed' => ['dismissed', []], 'dismissToast' => ['dismissToast', [1]]]);

it('is not there on a website\'s own address', function (): void {
    $staff = suspStaff();
    $dialog = suspDialog($staff, 'suspend', [1])->set('reason', 'Quá hạn');
    $this->app->instance('request', Request::create('http://b.test/admin'));

    $dialog->call('submit')->assertNotFound();
    Livewire::actingAs($staff)->test(StatusDialog::class)->assertNotFound();
    expect(suspSite('status'))->toBe('active');
});

it('takes no website, name or record from the browser', function (string $property, mixed $value): void {
    $dialog = suspDialog(suspStaff(), 'suspend', [1]);

    expect(fn () => $dialog->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([['mode', 'resume'], ['sites', []], ['name', 'x'], ['failure', ''], ['done', []], ['changed', 1], ['kept', 1], ['blocked', 'refused'], ['byTrial', true], ['trials', 1],
    ['undoable', [['ulid' => 'x', 'record' => 'x']]], ['undoMode', 'resume'], ['undoName', 'x'], ['toast', 'x'], ['toastTone', 'error'], ['toastSeq', 9]]);

// ── one website ───────────────────────────────────────────────────────────────────────────────

it('suspends an open website with the reason and who gave it on record, and touches nothing else of it', function (): void {
    $staff = suspStaff();
    $was = (array) DB::connection('pgsql_admin')->table('sites')->where('id', 1)->first();
    $told = [];
    Event::listen(PublicSiteChanged::class, function (PublicSiteChanged $event) use (&$told): void {
        $told[] = [$event->siteId, DB::transactionLevel()];
    });

    $dialog = suspDialog($staff, 'suspend', [1])
        ->assertSet('isOpen', true)
        ->assertSee('Tạm ngưng website “Tiệm bánh An”?')
        ->assertSee('Khách không vào được website, dữ liệu giữ nguyên. Mở lại bất cứ lúc nào; riêng website hết gói trong lúc tạm ngưng có thể chưa mở lại được theo luật dùng thử.')
        ->assertSeeHtml('placeholder="Quá hạn thanh toán 45 ngày"')
        ->set('reason', '  Quá hạn thanh toán 45 ngày  ')
        ->call('submit')
        ->assertSet('toast', 'Đã tạm ngưng “Tiệm bánh An”.')->assertSee('Hoàn tác')
        ->assertDispatched(ReopenDialog::CHANGED)
        ->assertSet('isOpen', false)->assertSet('reason', '')->assertSet('tried', false)->assertSet('sites', []);
    $dialog->call('submit');                                                     // a second click finds nothing to do

    $rows = suspRecords();
    expect((array) DB::connection('pgsql_admin')->table('sites')->where('id', 1)->first())->toBe([...$was, 'status' => 'suspended'])
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]->action)->toBe('billing.site.suspended')
        ->and($rows[0]->actor_id)->toBe($staff->id)
        ->and($rows[0]->actor_label)->toBe($staff->email)
        ->and($rows[0]->site_id)->toBe(1)
        ->and($rows[0]->meta)->toEqual(['from' => 'active', 'to' => 'suspended', 'reason' => 'Quá hạn thanh toán 45 ngày', 'by_platform' => true])
        ->and($told)->toBe([[1, 0]]);                                            // once, after the commit
});

it('opens a suspended website again with its reason on record', function (): void {
    suspSet(['status' => 'suspended']);
    $staff = suspStaff();

    suspDialog($staff, 'resume', [1])
        ->assertSee('Mở lại website “Tiệm bánh An”?')
        ->assertSee('Khách vào lại được ngay, mọi nội dung như trước khi tạm ngưng.')
        ->assertDontSee('một website dùng thử khác')
        ->set('reason', 'Khách đã thanh toán đủ')->call('submit')
        ->assertSet('toast', 'Đã mở lại “Tiệm bánh An”.')->assertDispatched(ReopenDialog::CHANGED);

    $rows = suspRecords();
    expect(suspSite('status'))->toBe('active')->and($rows)->toHaveCount(1)
        ->and($rows[0]->action)->toBe('billing.site.unsuspended')->and($rows[0]->actor_id)->toBe($staff->id)
        ->and($rows[0]->meta)->toEqual(['from' => 'suspended', 'to' => 'active', 'reason' => 'Khách đã thanh toán đủ', 'by_platform' => true]);
});

it('really closes the website and its admin, and really brings them back', function (): void {
    $member = suspMember();
    $staff = suspStaff();
    $public = $this->get('http://a.test/')->getStatusCode();
    expect($public)->toBeLessThan(500);
    $this->actingAs($member)->get('http://a.test/admin')->assertOk();

    app(SuspendSite::class)->suspend(1, $staff, 'Quá hạn');
    $this->get('http://a.test/')->assertStatus(503)->assertSee(__('storefront.site_state.suspended_title'));
    $this->actingAs($member)->get('http://a.test/admin')->assertForbidden();

    app(SuspendSite::class)->open(1, $staff, 'Đã trả');
    $this->get('http://a.test/')->assertStatus($public);
    $this->actingAs($member)->get('http://a.test/admin')->assertOk();
});

it('does not let the nightly pass pause a free trial only because it stood suspended', function (): void {
    suspSet(['last_admin_seen_at' => now()->subDays(50)]);
    $staff = suspStaff();
    app(SuspendSite::class)->suspend(1, $staff, 'Kiểm tra nội dung');
    suspSet(['last_admin_seen_at' => now()->subDays(70)]);                       // twenty days on: nobody could open its admin meanwhile
    expect(app(PauseIdleTrialSites::class)->handle())->toBe(0)->and(suspSite('status'))->toBe('suspended');

    app(SuspendSite::class)->open(1, $staff, 'Xong');
    expect(app(PauseIdleTrialSites::class)->handle())->toBe(0)->and(suspSite('status'))->toBe('active');

    // its quiet days count from the opening, which its page does not take for a visit
    $this->travel(61)->days();
    suspSet(['last_admin_seen_at' => now()], 2);
    expect(app(PauseIdleTrialSites::class)->handle())->toBe(1);
    suspSet(['last_admin_seen_at' => now()->subDays(200)], 2);
    Livewire::actingAs($staff)->test(Detail::class, ['ulid' => suspSite('ulid')])
        ->assertSee('vì 60 ngày không ai mở trang quản trị')->assertDontSee('lần cuối');
});

it('changes only an open website to suspended and only a suspended one to open', function (string $mode, array $change, string $said): void {
    suspSet(['status' => $mode === 'suspend' ? 'active' : 'suspended']);
    $staff = suspStaff();
    $open = suspDialog($staff, $mode, [1])->set('reason', 'Lý do rõ ràng');
    suspSet($change);
    $was = (array) DB::connection('pgsql_admin')->table('sites')->where('id', 1)->first();

    // changed while the dialog was open, then opened on a list read before the change
    $open->call('submit')->assertSet('isOpen', false)->assertSet('toast', __($said, ['name' => 'Tiệm bánh An']))->assertSet('undoable', [])->assertDispatched(ReopenDialog::CHANGED);
    suspDialog($staff, $mode, [1])->assertSet('isOpen', false)->assertSet('toast', __($said, ['name' => 'Tiệm bánh An']))->assertDispatched(ReopenDialog::CHANGED);

    expect((array) DB::connection('pgsql_admin')->table('sites')->where('id', 1)->first())->toBe($was)->and(suspRecords())->toBe([])
        ->and(app(SuspendSite::class)->{$mode === 'suspend' ? 'suspend' : 'open'}(1, $staff, 'Lý do'))->toBeNull();
})->with([
    'suspended by a colleague' => ['suspend', ['status' => 'suspended'], 'admin.psites.st_suspend_already'],
    'paused meanwhile' => ['suspend', ['status' => 'paused'], 'admin.psites.st_suspend_not_active'],
    'archived' => ['suspend', ['status' => 'archived'], 'admin.psites.st_suspend_not_active'],
    'being set up' => ['suspend', ['status' => 'provisioning'], 'admin.psites.st_suspend_not_active'],
    'removed' => ['suspend', ['deleted_at' => '2026-12-24 00:00:00+00'], 'admin.psites.notfound_title'],
    'opened by a colleague' => ['resume', ['status' => 'active'], 'admin.psites.reopen_already'],
    'archived while suspended' => ['resume', ['status' => 'archived'], 'admin.psites.st_resume_not_suspended'],
    'removed while suspended' => ['resume', ['deleted_at' => '2026-12-24 00:00:00+00'], 'admin.psites.notfound_title'],
]);

it('asks for a reason in words, and changes nothing without one', function (string $reason): void {
    suspDialog(suspStaff(), 'suspend', [1])->set('reason', $reason)->call('submit')
        ->assertSet('isOpen', true)->assertSet('tried', true)
        ->assertSee('Cần ghi lý do, ví dụ "Quá hạn thanh toán 45 ngày". Lý do lưu vào nhật ký nền tảng.');

    expect(suspSite('status'))->toBe('active')->and(suspRecords())->toBe([]);
    $staff = suspStaff();
    foreach (['suspend', 'open'] as $method) {
        expect(fn () => app(SuspendSite::class)->{$method}(1, $staff, $reason))->toThrow(InvalidArgumentException::class);
    }
})->with(['nothing' => '', 'only spaces' => "  \n ", 'signs' => '...', 'blank letters' => "\u{3164}\u{115F}"]);

it('keeps at most five hundred characters of the reason', function (): void {
    suspDialog(suspStaff(), 'suspend', [1])->set('reason', str_repeat('đ', 600))->call('submit');

    expect(suspRecords()[0]->meta['reason'])->toBe(str_repeat('đ', ResumeIdleSite::REASON_MAX));
    expect(fn () => app(SuspendSite::class)->open(1, suspStaff(), str_repeat('a', 501)))->toThrow(InvalidArgumentException::class);
});

it('says it failed, keeps the website and the reason, and does it on another try', function (string $mode, string $from, string $to, string $said): void {
    suspSet(['status' => $from]);
    $real = Audit::getFacadeRoot();
    suspAuditDown();

    $dialog = suspDialog(suspStaff(), $mode, [1])->set('reason', 'Lý do rõ ràng')->call('submit')
        ->assertSet('isOpen', true)->assertSet('reason', 'Lý do rõ ràng')->assertSee($said)->assertSee(__('admin.list.retry'))
        ->assertSet('toast', '')->assertNotDispatched(ReopenDialog::CHANGED);
    expect(suspSite('status'))->toBe($from)->and(DB::transactionLevel())->toBe(0);

    Audit::swap($real);
    $dialog->call('submit')->assertSet('isOpen', false)->assertDispatched(ReopenDialog::CHANGED);
    expect(suspSite('status'))->toBe($to)->and(suspRecords())->toHaveCount(1);
})->with([
    'suspending' => ['suspend', 'active', 'suspended', 'Chưa tạm ngưng được. Website vẫn đang hoạt động, lý do bạn ghi còn nguyên. Bấm «Thử lại».'],
    'opening' => ['resume', 'suspended', 'active', 'Chưa mở lại được. Website vẫn đang tạm ngưng, lý do bạn ghi còn nguyên. Bấm «Thử lại».'],
]);

it('says it is done when only what follows the change failed', function (): void {
    Event::listen(PublicSiteChanged::class, fn () => throw new RuntimeException('queue down'));

    suspDialog(suspStaff(), 'suspend', [1])->set('reason', 'Quá hạn')->call('submit')
        ->assertSet('isOpen', false)->assertSet('toast', 'Đã tạm ngưng “Tiệm bánh An”.')->assertCount('undoable', 1);

    expect(suspSite('status'))->toBe('suspended')->and(suspRecords())->toHaveCount(1);
});

// ── a plan that ended while the website was suspended ──────────────────────────────────────────

it('pauses a website whose plan ended while it was suspended when the trial\'s rules refuse it, and says so', function (Closure $given, string $why, string $said): void {
    $staff = suspStaff();
    app(SuspendSite::class)->suspend(1, $staff, 'Quá hạn');
    suspPlan('cancelled', now());
    $given();
    $seen = suspSite('last_admin_seen_at');
    $claims = DB::connection('pgsql_admin')->table('trial_claims')->count();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = [$log->level, $log->context];
    });

    suspDialog($staff, 'resume', [1])->set('reason', 'Khách gọi')->call('submit')
        ->assertSet('isOpen', false)->assertSet('toast', $said)->assertSet('toastTone', 'error')->assertSet('undoable', [])
        ->assertSet('blocked', '')->assertDispatched(ReopenDialog::CHANGED);

    // as when its plan ends while it is open: a plan paid for opens a paused website, and no suspended one takes an order
    $pause = AuditLog::query()->where('action', TrialSiteGuard::AUDIT)->sole();
    $ended = suspRecords()[1];
    expect(suspSite('status'))->toBe('paused')->and(suspSite('last_admin_seen_at'))->toBe($seen)
        ->and(suspRecords())->toHaveCount(2)->and($ended->actor_id)->toBe($staff->id)
        ->and($ended->meta)->toMatchArray(['from' => 'suspended', 'to' => 'paused', 'reason' => 'Khách gọi'])
        ->and($pause->meta['reason'])->toBe($why)->and($pause->id)->toBeGreaterThan($ended->id)
        ->and(app(SuspendSite::class)->reasonOf(1))->toBeNull()
        ->and(DB::connection('pgsql_admin')->table('trial_claims')->count())->toBe($claims)
        ->and(in_array(['warning', ['site_id' => 1]], $logged, true))->toBe($why === TrialSiteGuard::UNCHECKED);
})->with([
    'another trial open' => [fn () => suspOtherTrial(), TrialSiteGuard::OVER_LIMIT, '“Tiệm bánh An” đã hết tạm ngưng nhưng chưa mở lại được: website không có gói trả phí, mà luật dùng thử chưa cho mở. Website chuyển sang tạm dừng và tự mở lại khi có gói trả phí. Bấm «Mở lại» để xem lý do.'],
    'the owner\'s trial used' => [fn () => suspTrialUsed(), TrialSiteGuard::CLAIMED, '“Tiệm bánh An” đã hết tạm ngưng nhưng chưa mở lại được: website không có gói trả phí, mà luật dùng thử chưa cho mở. Website chuyển sang tạm dừng và tự mở lại khi có gói trả phí. Bấm «Mở lại» để xem lý do.'],
    'the claims cannot be read' => [function (): void {
        suspTrialUsed();
        config(['billing.trial_claim_keys.current' => ['version' => 0, 'key' => '']]);
    }, TrialSiteGuard::UNCHECKED, '“Tiệm bánh An” đã hết tạm ngưng nhưng chưa mở lại được: chưa kiểm tra được khách này còn lượt dùng thử hay không, nên website chuyển sang tạm dừng. Thử mở lại sau ít phút. Vẫn chưa được thì báo bộ phận kỹ thuật.'],
]);

it('judges only a website whose plan ended while it was suspended, or whose suspension is not on record', function (bool $onRecord, ?string $plan, int $minutesAgo, bool $otherTrial, string $ends): void {
    $staff = suspStaff();
    $onRecord ? app(SuspendSite::class)->suspend(1, $staff, 'Quá hạn') : suspSet(['status' => 'suspended']);
    if ($plan !== null) {
        suspPlan($plan, now()->subMinutes($minutesAgo));
    }
    if ($otherTrial) {
        suspOtherTrial();
    }

    $answer = app(SuspendSite::class)->open(1, $staff, 'Khách gọi');
    expect(suspSite('status'))->toBe($ends === 'refused' ? 'paused' : 'active');
    // opened by the trial's rules, which may have used the trial up: no record to undo it by
    $ends === 'as it was' ? expect($answer)->toBeString() : expect($answer)->toBe($ends === 'refused' ? ResumeOutcome::OverLimit : ResumeOutcome::Opened);
})->with([
    'ended meanwhile, room for a trial' => [true, 'cancelled', 0, false, 'as a trial'],
    'ended meanwhile unpaid, another trial open' => [true, 'expired', 0, true, 'refused'],
    'still paid' => [true, 'active', 0, true, 'as it was'],
    'past due' => [true, 'past_due', 0, true, 'as it was'],
    'ended twenty minutes before the suspension' => [true, 'cancelled', 20, true, 'as it was'],
    'never had a plan' => [true, null, 0, true, 'as it was'],
    'suspension not on record' => [false, 'cancelled', 1800, true, 'refused'],
    'suspension not on record, never had a plan' => [false, null, 0, true, 'as it was'],
]);

it('lets one of two websites suspended together open when the plans of both ended meanwhile, and not the other beside it', function (): void {
    $staff = suspStaff();
    suspSet(['tenant_id' => 1], 2);
    foreach ([1, 2] as $id) {
        app(SuspendSite::class)->suspend($id, $staff, 'Quá hạn');
        suspPlan('cancelled', now(), $id);
    }

    expect(app(SuspendSite::class)->open(2, $staff, 'Khách gọi'))->toBe(ResumeOutcome::Opened)
        ->and(app(SuspendSite::class)->open(1, $staff, 'Khách gọi'))->toBe(ResumeOutcome::OverLimit)
        ->and([suspSite('status'), suspSite('status', 2)])->toBe(['paused', 'active']);
});

it('counts a suspended free website that opens as it was among the open ones', function (): void {
    $staff = suspStaff();
    suspSet(['tenant_id' => 1], 2);
    foreach ([1, 2] as $id) {
        app(SuspendSite::class)->suspend($id, $staff, 'Quá hạn');
    }
    suspPlan('cancelled', now());

    expect(app(SuspendSite::class)->open(1, $staff, 'Khách gọi'))->toBe(ResumeOutcome::OverLimit)
        ->and(app(SuspendSite::class)->open(2, $staff, 'Khách gọi'))->toBeString();
});

it('says beforehand that a website opens by the trial\'s rules, and offers no undo once it did', function (): void {
    $staff = suspStaff();
    $says = 'Website đang tạm dừng hoặc không có gói trả phí có thể chưa mở lại được theo luật dùng thử';
    app(SuspendSite::class)->suspend(1, $staff, 'Quá hạn');
    suspDialog($staff, 'resume', [1])->assertSet('byTrial', false)->assertDontSee($says);
    suspPlan('cancelled', now());

    suspDialog($staff, 'resume', [1])->assertSet('byTrial', true)->assertSee($says)
        ->set('reason', 'Khách gọi')->call('submit')
        ->assertSet('toast', 'Đã mở lại “Tiệm bánh An”.')->assertSet('undoable', [])->assertDontSee('Hoàn tác');
    expect(suspSite('status'))->toBe('active')->and(suspRecords())->toHaveCount(2);
});

it('does not read the trial\'s rules again after a try that failed', function (): void {
    $staff = suspStaff();
    app(SuspendSite::class)->suspend(1, $staff, 'Quá hạn');
    suspPlan('cancelled', now());
    $dialog = suspDialog($staff, 'resume', [1])->assertSet('byTrial', true);
    suspAuditDown();
    // what the dialog said when it came up stays: one more read here could fail and lose what was already done
    DB::connection('pgsql_admin')->table('subscriptions')->where('site_id', 1)->delete();

    $dialog->set('reason', 'Khách gọi')->call('submit')->assertSet('failure', 'failed')->assertSet('byTrial', true);
});

it('undoes no suspension of a website whose plan ended since when the trial\'s rules allow no other trial', function (): void {
    $dialog = suspDialog(suspStaff(), 'suspend', [1])->set('reason', 'Nhầm')->call('submit');
    suspPlan('cancelled', now());
    suspOtherTrial();

    $dialog->call('undo')->assertSet('toastTone', 'error')
        ->assertSet('toast', 'Chưa hoàn tác được gì. Còn 1 website vẫn chưa mở vì chưa có gói trả phí và chưa mở được bằng lượt dùng thử. Bấm «Mở lại» ở từng website để xem lý do.');
    expect(suspSite('status'))->toBe('suspended')->and(suspRecords())->toHaveCount(1);
});

it('locks the customer before the website whenever it opens one', function (string $method): void {
    $staff = suspStaff();
    $record = app(SuspendSite::class)->suspend(1, $staff, 'Quá hạn');
    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        $sql = str_replace('"', '', strtolower($query->sql));
        if (str_contains($sql, 'for no key update') || str_starts_with($sql, 'update sites')) {
            $locks[] = str_contains($sql, 'from tenants') ? 'customer' : 'website';
        }
    });

    $method === 'open' ? app(SuspendSite::class)->open(1, $staff, 'Đã trả') : app(SuspendSite::class)->undo(1, (string) $record, $staff);

    expect(suspSite('status'))->toBe('active')->and($locks[0])->toBe('customer')->and($locks)->toContain('website');
})->with(['open', 'undo']);

// ── several websites ──────────────────────────────────────────────────────────────────────────

it('suspends several websites, each in a transaction of its own and in the order of their age', function (): void {
    $third = suspMore('Quán Ba');
    $open = [];
    Event::listen(PublicSiteChanged::class, function (PublicSiteChanged $event) use (&$open): void {
        $open[] = [$event->siteId, DB::transactionLevel(), suspSite('status', $event->siteId)];
    });

    suspDialog(suspStaff(), 'suspend', [$third, 1, 2])
        ->assertSee('Tạm ngưng 3 website?')->assertSee('Khách không vào được website nào trong số này, dữ liệu giữ nguyên. Mở lại bất cứ lúc nào; riêng website hết gói trong lúc tạm ngưng có thể chưa mở lại được theo luật dùng thử.')
        ->assertSee('Tiệm bánh An · Nha khoa Bình · Quán Ba')->assertSee('Tạm ngưng 3 website')
        ->set('reason', 'Quá hạn')->call('submit')
        ->assertSet('toast', 'Đã tạm ngưng 3 website.');

    // each is committed (read on another connection) before the next one begins
    expect($open)->toBe([[1, 0, 'suspended'], [2, 0, 'suspended'], [$third, 0, 'suspended']])
        ->and(array_map(fn (AuditLog $row): int => $row->site_id, suspRecords()))->toBe([1, 2, $third]);
});

it('counts the websites that changed meanwhile instead of touching them', function (): void {
    $third = suspMore('Quán Ba');
    $fourth = suspMore('Bốn mùa', 'paused');
    $dialog = suspDialog(suspStaff(), 'suspend', [1, 2, $third, $fourth])->assertSee('Tạm ngưng 3 website?')->assertDontSee('Bốn mùa')->set('reason', 'Quá hạn');
    suspSet(['status' => 'archived'], 2);

    $dialog->call('submit')->assertSet('toast', 'Đã tạm ngưng 2 website. Giữ nguyên 2 website vì trạng thái đã khác trước.');
    expect(suspSite('status', 2))->toBe('archived')->and(suspSite('status', $fourth))->toBe('paused')->and(suspRecords())->toHaveCount(2);
});

it('opens a mixed selection each by its own rule', function (): void {
    suspSet(['status' => 'paused', 'last_admin_seen_at' => now()->subDays(80)]);
    suspSet(['status' => 'suspended'], 2);
    // a paused trial whose customer has another one open: the trial does not allow it
    $held = suspMore('Thử hai', 'paused');
    suspSet(['tenant_id' => 1], $held);

    suspDialog(suspStaff(), 'resume', [1, 2, $held])
        ->assertSee('Mở lại 3 website?')
        ->assertSee('Website đang tạm dừng hoặc không có gói trả phí có thể chưa mở lại được theo luật dùng thử, ví dụ khi khách đang mở một website dùng thử khác. Khi đó website ở trạng thái tạm dừng.')
        ->set('reason', 'Khách đã thanh toán đủ')->call('submit')
        ->assertSet('toast', 'Đã mở lại 2 website. Còn 1 website vẫn chưa mở vì chưa có gói trả phí và chưa mở được bằng lượt dùng thử, đang ở trạng thái tạm dừng. Bấm «Mở lại» ở từng website để xem lý do.')
        // opening a trial may use it up, which no undo gives back: none is offered
        ->assertSet('undoable', [])->assertDontSee('Hoàn tác');

    expect(suspSite('status'))->toBe('active')->and(suspSite('status', 2))->toBe('active')->and(suspSite('status', $held))->toBe('paused')
        ->and(AuditLog::query()->where('action', ResumeIdleSite::AUDIT)->pluck('site_id')->all())->toBe([1])
        ->and(array_map(fn (AuditLog $row): int => $row->site_id, suspRecords()))->toBe([2]);
});

it('opens the others when the trial\'s rules refuse one of them', function (): void {
    $staff = suspStaff();
    foreach ([1, 2] as $id) {
        app(SuspendSite::class)->suspend($id, $staff, 'Quá hạn');
    }
    suspPlan('cancelled', now());
    suspOtherTrial();

    suspDialog($staff, 'resume', [1, 2])->set('reason', 'Khách gọi')->call('submit')
        ->assertSet('toast', 'Đã mở lại 1 website. Còn 1 website vẫn chưa mở vì chưa có gói trả phí và chưa mở được bằng lượt dùng thử, đang ở trạng thái tạm dừng. Bấm «Mở lại» ở từng website để xem lý do.')
        ->assertCount('undoable', 1);
    expect(suspSite('status'))->toBe('paused')->and(suspSite('status', 2))->toBe('active');
});

it('hands a single paused trial to its own dialog, which judges the trial first', function (): void {
    suspSet(['status' => 'paused']);

    suspDialog(suspStaff(), 'resume', [1])->assertSet('isOpen', false)->assertSet('toast', '')->assertDispatched('open-site-reopen', ulid: suspSite('ulid'));
    expect(suspSite('status'))->toBe('paused');
});

it('names the websites that failed, and the next try takes only those', function (): void {
    $real = Audit::getFacadeRoot();
    $third = suspMore('Quán Ba');
    suspAuditDown(only: 2);

    $dialog = suspDialog(suspStaff(), 'suspend', [1, 2, $third])->set('reason', 'Quá hạn')->call('submit')
        ->assertSet('isOpen', true)->assertSet('reason', 'Quá hạn')->assertSet('toast', '')
        ->assertSee('Đã tạm ngưng 2 website.')->assertSee('Chưa tạm ngưng được. Website vẫn đang hoạt động')
        ->assertSee('Tạm ngưng website “Nha khoa Bình”?')
        ->assertDispatched(ReopenDialog::CHANGED);
    expect(suspSite('status'))->toBe('suspended')->and(suspSite('status', 2))->toBe('active')->and(suspSite('status', $third))->toBe('suspended');

    // two left: what went wrong comes first, the names it speaks of under it
    suspSet(['status' => 'active'], $third);
    suspAuditDown();
    $html = suspDialog(suspStaff(), 'suspend', [2, $third])->set('reason', 'Quá hạn')->call('submit')->html();
    $at = array_map(static fn (string $part): int|false => strpos($html, $part), ['id="wn-status-fail"', 'Nha khoa Bình · Quán Ba', 'id="wn-status-reason"']);
    $sorted = $at;
    sort($sorted);
    expect($at)->not->toContain(false)->and($at)->toBe($sorted);
    suspSet(['status' => 'suspended'], $third);

    Audit::swap($real);
    $dialog->call('submit')->assertSet('isOpen', false)->assertSet('toast', 'Đã tạm ngưng 3 website.')->assertCount('undoable', 3);
    expect(suspRecords())->toHaveCount(3);
});

it('says what became of every website when one of them failed, in the dialog and once it is closed', function (bool $anotherOpens): void {
    $staff = suspStaff();
    $ids = $anotherOpens ? [1, 2, suspMore('Quán Ba')] : [1, 2];
    foreach ($ids as $id) {
        app(SuspendSite::class)->suspend($id, $staff, 'Quá hạn');
    }
    suspPlan('cancelled', now());
    suspOtherTrial();                                                            // the trial's rules refuse website 1, which is paused now
    suspAuditDown(only: 2);

    $dialog = suspDialog($staff, 'resume', $ids)->set('reason', 'Khách gọi')->call('submit')
        ->assertSet('isOpen', true)->assertSee('Mở lại website “Nha khoa Bình”?')
        ->assertDispatched(ReopenDialog::CHANGED)
        ->assertSee('Chưa mở vì chưa có gói trả phí và chưa mở được bằng lượt dùng thử, đang ở trạng thái tạm dừng: Tiệm bánh An.')
        ->assertSee('Chưa mở lại được. Website vẫn đang tạm ngưng');
    expect([suspSite('status'), suspSite('status', 2)])->toBe(['paused', 'suspended']);

    // «Huỷ», ✕ and Escape close it in the browser, which then says so
    $dialog->set('isOpen', false)->call('dismissed')->assertDispatched(ReopenDialog::CHANGED)
        ->assertSet('toast', ($anotherOpens ? 'Đã mở lại 1 website.' : 'Không mở lại website nào.')
            .' Còn 1 website vẫn chưa mở vì chưa có gói trả phí và chưa mở được bằng lượt dùng thử, đang ở trạng thái tạm dừng. Bấm «Mở lại» ở từng website để xem lý do. 1 website gặp lỗi và vẫn như cũ.')
        ->assertSet('toastTone', 'error')->assertSet('sites', [])->assertCount('undoable', $anotherOpens ? 1 : 0);
    if ($anotherOpens) {
        $dialog->assertSee('Hoàn tác')->call('undo')->assertSet('toast', 'Đã hoàn tác: 1 website lại tạm ngưng như trước.');
        expect(suspSite('status', $ids[2]))->toBe('suspended');
    }
})->with(['and another opened' => [true], 'and none opened' => [false]]);

it('says nothing when it is closed before anything changed', function (): void {
    $staff = suspStaff();
    $paused = suspMore('Bốn mùa', 'paused');
    suspDialog($staff, 'suspend', [1, $paused])->assertSet('changed', 1)->set('isOpen', false)->call('dismissed')
        ->assertSet('toast', '')->assertNotDispatched(ReopenDialog::CHANGED);

    suspAuditDown();
    suspDialog($staff, 'suspend', [1, 2])->set('reason', 'Quá hạn')->call('submit')->assertSet('failure', 'failed')
        ->set('isOpen', false)->call('dismissed')->assertSet('toast', '')->assertNotDispatched(ReopenDialog::CHANGED);
    expect(suspSite('status'))->toBe('active')->and(suspSite('status', 2))->toBe('active');
});

it('counts a paused trial it opened as its own change when only what follows the change failed', function (): void {
    suspSet(['status' => 'paused']);
    suspSet(['status' => 'suspended'], 2);
    $staff = suspStaff();
    Event::listen(PublicSiteChanged::class, fn () => throw new RuntimeException('queue down'));

    // opening a trial may use it up, which no undo gives back: none is offered
    suspDialog($staff, 'resume', [1, 2])->set('reason', 'Khách gọi')->call('submit')
        ->assertSet('isOpen', false)->assertSet('toast', 'Đã mở lại 2 website.')->assertSet('undoable', []);

    expect(suspSite('status'))->toBe('active')->and(suspSite('status', 2))->toBe('active')
        ->and(AuditLog::query()->where('action', ResumeIdleSite::AUDIT)->sole()->actor_id)->toBe($staff->id);
});

it('does not take for its own a paused trial somebody else opened while its try failed', function (): void {
    suspSet(['status' => 'paused']);
    suspSet(['status' => 'suspended'], 2);
    $dialog = suspDialog(suspStaff(), 'resume', [1, 2])->set('reason', 'Khách gọi');
    expect(app(ResumeIdleSite::class)->attempt(1))->toBe(ResumeOutcome::Opened);
    DB::listen(function ($query): void {
        if (str_starts_with($query->sql, "update sites set status = 'active'") && $query->bindings === [1]) {
            throw new RuntimeException('connection lost');
        }
    });

    $dialog->call('submit')->assertSet('toast', 'Đã mở lại 1 website. Giữ nguyên 1 website vì trạng thái đã khác trước.')->assertCount('undoable', 1);
    expect(AuditLog::query()->where('action', ResumeIdleSite::AUDIT)->count())->toBe(1);
});

it('takes websites by ulid only, and at most a page of them', function (): void {
    $staff = suspStaff();
    Livewire::actingAs($staff)->test(StatusDialog::class)->call('open', 'suspend', ['1', 1, null, (string) Str::ulid()])
        ->assertSet('isOpen', false)->assertSet('toast', __('admin.psites.notfound_title'));
    Livewire::actingAs($staff)->test(StatusDialog::class)->call('open', 'archive', [suspSite('ulid')])->assertSet('isOpen', false)->assertSet('sites', []);

    $rows = [];
    for ($i = 0; $i < 52; $i++) {
        $rows[] = ['ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'name' => 'Web '.$i, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()];
    }
    DB::connection('pgsql_admin')->table('sites')->insert($rows);
    Livewire::actingAs($staff)->test(StatusDialog::class)->call('open', 'suspend', array_column($rows, 'ulid'))->assertCount('sites', StatusDialog::MAX);
    expect(StatusDialog::MAX)->toBe(50);
});

// ── «Hoàn tác» ────────────────────────────────────────────────────────────────────────────────

it('undoes exactly the websites it changed, on record too', function (): void {
    $staff = suspStaff();
    $seen = suspSite('last_admin_seen_at');

    suspDialog($staff, 'suspend', [1, 2])->set('reason', 'Nhầm website')->call('submit')
        ->call('undo')->assertSet('toast', 'Đã hoàn tác: 2 website hoạt động lại.')->assertSet('undoable', [])->assertDispatched(ReopenDialog::CHANGED)
        ->call('undo');                                                          // a second press finds nothing to undo

    $rows = suspRecords();
    expect(suspSite('status'))->toBe('active')->and(suspSite('status', 2))->toBe('active')
        ->and(suspSite('last_admin_seen_at'))->toBe($seen)                         // as if it had not been suspended
        ->and($rows)->toHaveCount(4)
        ->and($rows[2]->action)->toBe(SuspendSite::OPENED)->and($rows[2]->actor_id)->toBe($staff->id)
        ->and($rows[2]->meta)->toEqual(['from' => 'suspended', 'to' => 'active', 'undo' => true, 'by_platform' => true]);
});

it('suspends again with the reason it had when an opening is undone', function (): void {
    $staff = suspStaff();
    app(SuspendSite::class)->suspend(1, $staff, 'Quá hạn thanh toán 45 ngày');

    suspDialog($staff, 'resume', [1])->set('reason', 'Nhầm')->call('submit')
        ->call('undo')->assertSet('toast', 'Đã hoàn tác: “Tiệm bánh An” lại tạm ngưng như trước.');

    expect(suspSite('status'))->toBe('suspended')->and(app(SuspendSite::class)->reasonOf(1))->toBe('Quá hạn thanh toán 45 ngày');
});

it('undoes nothing that somebody changed since', function (): void {
    $staff = suspStaff();
    $dialog = suspDialog($staff, 'suspend', [1, 2])->set('reason', 'Quá hạn')->call('submit');
    // a colleague opened website A and suspended it again for a reason of their own: the same status, another change
    app(SuspendSite::class)->open(1, $staff, 'Đã trả');
    app(SuspendSite::class)->suspend(1, $staff, 'Nội dung vi phạm');

    $dialog->call('undo')->assertSet('toast', 'Đã hoàn tác: 1 website hoạt động lại. Giữ nguyên 1 website vì trạng thái đã khác trước.');
    expect(suspSite('status'))->toBe('suspended')->and(app(SuspendSite::class)->reasonOf(1))->toBe('Nội dung vi phạm')->and(suspSite('status', 2))->toBe('active');

    // and alone it says so as a fault
    $dialog = suspDialog($staff, 'suspend', [2])->set('reason', 'Quá hạn')->call('submit');
    suspSet(['status' => 'archived'], 2);
    $dialog->call('undo')->assertSet('toastTone', 'error')->assertSet('toast', 'Chưa hoàn tác được gì. Giữ nguyên 1 website vì trạng thái đã khác trước.');
    expect(suspSite('status', 2))->toBe('archived');
});

it('says when an undo failed, and offers none once the message is closed', function (): void {
    $real = Audit::getFacadeRoot();
    $dialog = suspDialog(suspStaff(), 'suspend', [1])->set('reason', 'Quá hạn')->call('submit');
    suspAuditDown();
    $dialog->call('undo')->assertSet('toastTone', 'error')->assertSet('toast', 'Chưa hoàn tác được gì. 1 website gặp lỗi và vẫn như cũ.');
    expect(suspSite('status'))->toBe('suspended');
    Audit::swap($real);

    $dialog = suspDialog(suspStaff(), 'suspend', [2])->set('reason', 'Quá hạn')->call('submit');
    $dialog->call('dismissToast', $dialog->get('toastSeq') - 1)->assertCount('undoable', 1);   // an older message's timer
    $dialog->call('dismissToast', $dialog->get('toastSeq'))->assertSet('toast', '')->assertSet('undoable', [])->call('undo');
    expect(suspSite('status', 2))->toBe('suspended');
});

// ── the list and the website's page ───────────────────────────────────────────────────────────

it('ticks websites of the page, and counts on each button those it can take', function (): void {
    suspSet(['status' => 'suspended'], 2);
    $paused = suspMore('Ngủ quên', 'paused');
    $building = suspMore('Đang dựng', 'provisioning');
    $all = array_map(fn (int $id): string => suspSite('ulid', $id), [$building, $paused, 2, 1]);

    $list = Livewire::actingAs(suspStaff())->test(Index::class)
        ->assertDontSee('Đã chọn')->assertSee('Chọn tất cả')->assertSeeHtml('aria-label="Chọn Tiệm bánh An"')->assertSeeHtml('aria-label="Chọn mọi website trên trang này"')
        ->call('togglePick', $all)
        ->assertSee('Đã chọn 4')->assertSee('Tạm ngưng (1)…')->assertSee('Mở lại (2)…')
        ->assertSee('Bỏ qua 3 website khi tạm ngưng: chỉ tạm ngưng được website đang hoạt động.')
        ->assertSet('picked', $all);
    // all ticked: the same box clears them; one row's box takes one away
    $list->call('togglePick', [suspSite('ulid')])->assertSee('Đã chọn 3')->assertSee('Tạm ngưng (0)…')
        ->call('togglePick', $all)->assertSee('Đã chọn 4')->call('togglePick', $all)->assertDontSee('Đã chọn')
        ->call('togglePick', [suspSite('ulid')])->assertSee('Đã chọn 1')->assertDontSee('Bỏ qua')
        ->call('clearPicked')->assertSet('picked', []);
});

it('lets the ticks go whenever other rows come to be shown', function (string $method, array $args): void {
    $list = Livewire::actingAs(suspStaff())->test(Index::class)->call('togglePick', [suspSite('ulid')])->assertSee('Đã chọn 1');

    $list->{$method}(...$args)->assertSet('picked', [])->assertDontSee('Đã chọn');
})->with([
    'group' => ['set', ['tab', 'active']], 'search' => ['set', ['search', 'Tiệm']], 'type' => ['set', ['types', ['x']]], 'plan' => ['set', ['plans', ['x']]],
    'domain' => ['set', ['domains', ['sub']]], 'page size' => ['set', ['per', 10]], 'order' => ['call', ['setSort', 'az']],
    'next page' => ['call', ['older', '01ARZ3NDEKTSV4RRFFQ69G5FAV']], 'previous page' => ['call', ['newer', '01ARZ3NDEKTSV4RRFFQ69G5FAV']],
    'filters off' => ['call', ['clearFilters']], 'search off' => ['call', ['clearSearch']], 'types off' => ['call', ['clearTypes']],
    'plans off' => ['call', ['clearPlans']], 'domains off' => ['call', ['clearDomains']], 'one type off' => ['call', ['removeType', 'x']],
    'one plan off' => ['call', ['removePlan', 'x']], 'one domain off' => ['call', ['removeDomain', 'sub']],
    'a website changed' => ['dispatch', [ReopenDialog::CHANGED]],
]);

it('keeps the ticks when only the columns change, and takes none it does not show', function (): void {
    $list = Livewire::actingAs(suspStaff())->test(Index::class)->call('togglePick', [suspSite('ulid')])->set('cols', ['kh'])->assertSee('Đã chọn 1');
    expect(fn () => $list->set('picked', [suspSite('ulid', 2)]))->toThrow(CannotUpdateLockedPropertyException::class);

    // a ulid that is no row of the page is never counted nor sent on
    $stray = (string) Str::ulid();
    $list->call('togglePick', [$stray, '1', 7])->assertSee('Đã chọn 1')->assertDontSeeHtml($stray);
});

it('offers in each website\'s menu what its status allows', function (): void {
    suspSet(['status' => 'suspended'], 2);
    suspMore('Đang dựng', 'provisioning');
    $staff = suspStaff();
    $a = "mode: 'suspend', ulids: ['".suspSite('ulid')."']";
    $b = "mode: 'resume', ulids: ['".suspSite('ulid', 2)."']";

    Livewire::actingAs($staff)->test(Index::class)
        ->assertSee('Tạm ngưng website…')->assertSee($a, false)->assertSee($b, false)
        ->assertSee('Website đang khởi tạo — đợi khởi tạo xong rồi mới tạm ngưng được.');
    Livewire::actingAs($staff)->test(Detail::class, ['ulid' => suspSite('ulid')])->assertSee('Tạm ngưng website…')->assertSee($a, false)->assertDontSee("mode: 'resume'", false)->assertDontSee("\$dispatch('open-site-reopen'", false);
    suspSet(['status' => 'archived']);
    Livewire::actingAs($staff)->test(Detail::class, ['ulid' => suspSite('ulid')])->assertDontSee('Tạm ngưng website…')->assertDontSee("\$dispatch('open-site-", false);
});

it('says on the website\'s page why it is suspended, with «Mở lại»', function (): void {
    $staff = suspStaff();
    suspSet(['status' => 'suspended']);
    $page = fn () => Livewire::actingAs($staff)->test(Detail::class, ['ulid' => suspSite('ulid')]);
    // nothing on record says why
    $page()->assertSee('Website đang tạm ngưng. Khách không vào được, dữ liệu giữ nguyên.')->assertSeeHtml("\$dispatch('open-site-status'");

    suspSet(['status' => 'active']);
    app(SuspendSite::class)->suspend(1, $staff, 'Quá hạn <b>45</b> ngày.');
    $page()->assertSee('Website đang tạm ngưng: Quá hạn <b>45</b> ngày. Khách không vào được, dữ liệu giữ nguyên.');

    // a reason of before says nothing about a suspension that has none on record
    app(SuspendSite::class)->open(1, $staff, 'Đã trả');
    $page()->assertDontSee('Website đang tạm ngưng');
    suspSet(['status' => 'suspended']);
    expect(app(SuspendSite::class)->reasonOf(1))->toBeNull();
});

it('locks every entry with its reason for staff who may only look, and draws no dialog for them', function (): void {
    suspSet(['status' => 'suspended'], 2);
    $staff = suspStaff('support');
    $lock = 'việc này do Quản trị nền tảng làm.';

    $list = Livewire::actingAs($staff)->test(Index::class)->call('togglePick', [suspSite('ulid'), suspSite('ulid', 2)])
        ->assertSee('Tạm ngưng website…')->assertSee('Mở lại')->assertSee($lock)->assertSee('Tạm ngưng (1)…')->assertDontSee('Bỏ qua 1');
    $detail = Livewire::actingAs($staff)->test(Detail::class, ['ulid' => suspSite('ulid', 2)])->assertSee('Mở lại')->assertSee($lock);
    foreach ([$list, $detail] as $page) {
        $page->assertDontSeeHtml('open-site-status')->assertDontSeeHtml('platform.sites.status-dialog');
    }
});

it('reads the list in as many queries whatever is ticked and however many rows there are', function (): void {
    $staff = suspStaff();
    $count = function (array $ulids) use ($staff): int {
        $list = Livewire::actingAs($staff)->test(Index::class)->call('togglePick', $ulids);

        return countQueries(fn () => $list->call('$refresh'));
    };
    $one = $count([suspSite('ulid')]);
    foreach (range(1, 12) as $i) {
        suspMore('Web '.$i, $i % 2 === 0 ? 'active' : 'suspended');
    }

    expect($count(DB::connection('pgsql_admin')->table('sites')->pluck('ulid')->all()))->toBe($one);
});

it('gives every dialog of a page a title of its own, which the dialog is named by', function (string $page, array $args): void {
    $args = $args === [] ? [] : ['ulid' => suspSite('ulid')];
    $html = Livewire::actingAs(suspStaff())->test($page, $args)->html();
    preg_match_all('/id="(modal-title-[^"]+)"/', $html, $titles);
    preg_match_all('/aria-labelledby="(modal-title-[^"]+)"/', $html, $names);

    expect(count($titles[1]))->toBeGreaterThan(1)->and(array_unique($titles[1]))->toBe($titles[1])->and($names[1])->toEqualCanonicalizing($titles[1]);
})->with(['the list' => [Index::class, []], 'a website\'s page' => [Detail::class, ['ulid']]]);

it('puts no number of a website in the page', function (): void {
    $id = suspMore('Số lớn');
    DB::connection('pgsql_admin')->table('sites')->where('id', $id)->update(['id' => 987654321]);
    $staff = suspStaff();

    expect(suspDialog($staff, 'suspend', [987654321])->html().Livewire::actingAs($staff)->test(Index::class)->html())->not->toContain('987654321');
});

it('says it in each language, with every value filled in', function (string $locale): void {
    app()->setLocale($locale);
    suspSet(['status' => 'suspended'], 2);
    $staff = suspStaff();
    $html = Livewire::actingAs($staff)->test(Index::class)->call('togglePick', [suspSite('ulid'), suspSite('ulid', 2)])->html();
    $third = suspMore('Ba');
    $dialog = suspDialog($staff, 'suspend', [1, $third]);
    $html .= $dialog->html().$dialog->set('reason', 'x')->call('submit')->html().$dialog->call('undo')->html();
    suspPlan('cancelled', now(), 2);
    suspSet(['tenant_id' => suspSite('tenant_id', 2)], $third);
    suspSet(['status' => 'active'], $third);
    $free = DB::connection('pgsql_admin')->table('plans')->where('key', 'su-free')->value('id');
    DB::connection('pgsql_admin')->table('tenants')->where('id', suspSite('tenant_id', 2))->update(['plan_id' => $free]);
    $html .= suspDialog($staff, 'resume', [2])->html();
    $refused = suspDialog($staff, 'resume', [2])->set('reason', 'x')->call('submit')->assertSet('toast', __('admin.psites.st_resume_refused', ['name' => 'Nha khoa Bình']));
    $html .= $refused->html().__('admin.psites.st_resume_unchecked', ['name' => 'x']).__('admin.psites.st_left_trial', ['n' => 1])
        .__('admin.psites.st_left_paused', ['n' => 1]).__('admin.psites.st_left_paused_names', ['names' => 'x']);
    $html .= suspDialog($staff, 'resume', [2])->html().suspDialog($staff, 'suspend', [1])->html().Livewire::actingAs($staff)->test(Detail::class, ['ulid' => suspSite('ulid', 2)])->html();

    expect(strip_tags($html))->not->toContain('admin.psites.')->not->toContain('admin.undo')->not->toMatch('/:(n|name|names|why|ph|done)\b/')
        ->and(__('admin.audit.act.billing.site.suspended'))->not->toStartWith('admin.')
        ->and(__('admin.audit.act.billing.site.unsuspended'))->not->toStartWith('admin.');
})->with(['vi', 'en', 'ja', 'zh']);
