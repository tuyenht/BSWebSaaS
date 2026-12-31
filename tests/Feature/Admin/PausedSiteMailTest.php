<?php

declare(strict_types=1);

use App\Modules\Admin\Listeners\MailPausedSiteOwners;
use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Notifications\MemberInvitationNotification;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Billing\Events\IdleSitesPaused;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\PlanFeature;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/*
 * A free-trial website paused because nobody opened its admin: its customer's owner gets one mail, after
 * the pause, through the platform's outbox. The job reads the website again when it runs, and only says
 * that signing in opens it when that is so.
 */

beforeEach(function (): void {
    config([
        'tenancy.assert' => 'strict',
        'trial.idle_pause_days' => 60,
        'trial.idle_pause_enabled' => true,
        'admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef'),
        'support.phone' => '0900 123 456',
        'support.mailbox' => 'ho-tro@nen-tang.test',
        'app.fallback_locale' => 'vi',
    ]);
    psmReset();
    Cache::flush();
    $plan = Plan::query()->create(['key' => 'psm-'.strtolower((string) Str::ulid()), 'name' => 'Dùng thử', 'is_active' => true, 'sort_order' => 1, 'is_free' => true]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $plan->getKey()]);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['name' => 'An Vinh', 'last_admin_seen_at' => now()->subDays(61)]);
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['last_admin_seen_at' => now(), 'deleted_at' => now()]);

    $this->psmTransport = new ArrayTransport;
    $transport = $this->psmTransport;
    Mail::extend('smtp', fn (): ArrayTransport => $transport);
    Mail::extend('site_smtp', fn (): ArrayTransport => $transport);
    app(PlatformSettings::class)->put('email', 'config', [
        'method' => 'smtp_password',
        'from_address' => 'no-reply@nen-tang.test',
        'smtp' => ['host' => 'smtp.nen-tang.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'relay', 'password' => SecretCipher::encrypt('pw')],
    ]);
});

afterEach(function (): void {
    psmReset();
});

function psmReset(): void
{
    DB::connection('pgsql_admin')->statement('truncate users, model_has_roles, site_settings, platform_settings, mail_logs, audit_logs, tenant_history, trial_claims, trial_claim_keys restart identity cascade');
    seedTenancy();
    deleteAllPlans();
}

/** The owner of customer T1, holding the built-in role $role on website 1. */
function psmOwner(?string $role = 'owner', array $preferences = []): User
{
    $owner = User::factory()->create(['name' => 'Lan']);
    $owner->forceFill(['preferences' => $preferences])->save();
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->id]);
    if ($role !== null) {
        app(Tenancy::class)->enter(1, function () use ($owner, $role): void {
            $made = Role::findOrCreate($role, PermissionRegistry::GUARD);
            $made->forceFill(['level' => 90, 'is_system' => true])->save();
            $owner->assignRole($made);
        });
        app(TeamContext::class)->forget();
    }

    return $owner;
}

/** Sets the clock, and site 1's last visit with it: a visit counted from the real today is no longer old enough on that day. */
function psmTravelTo(string $utc): void
{
    test()->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['last_admin_seen_at' => now()->subDays(61)]);
}

/** Runs the idle pass with the queue held back: the mail jobs it queued. */
function psmPause(int $expected = 1): array
{
    Queue::fake([SendQueuedNotifications::class]);
    expect(app(PauseIdleTrialSites::class)->handle())->toBe($expected);

    return Queue::pushed(SendQueuedNotifications::class)->all();
}

/** Runs a queued mail job as a worker does: through its middleware. */
function psmRun(SendQueuedNotifications $job): void
{
    app()->forgetScopedInstances();
    app(Pipeline::class)->send($job)->through($job->middleware)->then(fn (SendQueuedNotifications $job) => app()->call([$job, 'handle']));
}

/** @return list<array{to: string, from: string, subject: string, text: string}> */
function psmMails(ArrayTransport $transport): array
{
    return $transport->messages()->map(fn ($sent): array => [
        'to' => $sent->getOriginalMessage()->getTo()[0]->getAddress(),
        'from' => $sent->getOriginalMessage()->getFrom()[0]->getAddress(),
        'subject' => (string) $sent->getOriginalMessage()->getSubject(),
        'text' => (string) $sent->getOriginalMessage()->getTextBody(),
    ])->values()->all();
}

it('writes once to the customer\'s owner, with the days, the sign-in address and the help line', function (): void {
    $owner = psmOwner();
    $jobs = psmPause();

    expect($jobs)->toHaveCount(1)
        ->and($jobs[0]->notification)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($this->psmTransport->messages())->toHaveCount(0);
    psmRun($jobs[0]);

    $mails = psmMails($this->psmTransport);
    expect($mails)->toHaveCount(1)
        ->and($mails[0]['to'])->toBe($owner->email)
        ->and($mails[0]['subject'])->toBe('Website «An Vinh» đang tạm dừng')
        ->and($mails[0]['text'])->toContain('Chào Lan,')
        ->toContain('Đã 60 ngày không ai mở trang quản trị của «An Vinh»')
        ->toContain('Bạn chỉ cần đăng nhập là website mở lại ngay, không mất phí.')
        ->toContain('Đăng nhập để mở lại')
        ->toContain('https://a.test/admin/login')
        ->toContain('Cần giúp: 0900 123 456 · ho-tro@nen-tang.test');

    // the same job run again, and the pass run again
    psmRun($jobs[0]);
    expect($this->psmTransport->messages())->toHaveCount(1)
        ->and(app(PauseIdleTrialSites::class)->handle())->toBe(0)
        ->and(Queue::pushed(SendQueuedNotifications::class))->toHaveCount(1);
});

it('leaves out the support channels that are not set', function (): void {
    config(['support.phone' => '', 'support.mailbox' => '']);
    psmOwner();
    psmRun(psmPause()[0]);

    expect(psmMails($this->psmTransport)[0]['text'])->toContain('bạn không cần làm gì.')->not->toContain('Cần giúp');
});

it('gives the support address the platform chose on its own screen before the server\'s', function (): void {
    app(PlatformSettings::class)->put(PlatformBrand::GROUP, PlatformBrand::KEY, ['support_email' => 'cham-soc@nen-tang.test']);
    psmOwner();
    psmRun(psmPause()[0]);

    expect(psmMails($this->psmTransport)[0]['text'])->toContain('Cần giúp: 0900 123 456 · cham-soc@nen-tang.test')->not->toContain('ho-tro@');
});

it('goes through the platform\'s outbox even when the website has its own', function (): void {
    psmOwner();
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('email', 'config', [
        'provider' => 'other', 'method' => 'smtp_password', 'from_address' => 'info@anvinh.test',
        'smtp' => ['host' => 'smtp.anvinh.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'u', 'password' => SecretCipher::encrypt('own')],
    ]));
    psmRun(psmPause()[0]);

    expect(psmMails($this->psmTransport)[0]['from'])->toBe('no-reply@nen-tang.test')
        ->and(DB::connection('pgsql_admin')->table('mail_logs')->value('via'))->toBe('platform');
});

it('sends nothing when the website is open again, or paused for another reason, by the time the job runs', function (string $then): void {
    psmOwner();
    $job = psmPause()[0];
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'active']);
    if ($then === 'paused by the trial guard') {
        $this->travel(1)->seconds();
        DB::transaction(fn (): bool => app(TrialSiteGuard::class)->pause(1, TrialSiteGuard::OVER_LIMIT));
    }
    psmRun($job);

    expect($this->psmTransport->messages())->toHaveCount(0);
})->with(['open again', 'paused by the trial guard']);

it('says nothing about a pause the trial guard made', function (): void {
    psmOwner();
    Notification::fake();
    DB::transaction(fn (): bool => app(TrialSiteGuard::class)->pause(1, TrialSiteGuard::OVER_LIMIT));

    Notification::assertNothingSent();
});

it('writes to nobody when the customer has no owner', function (): void {
    Exceptions::fake();
    Notification::fake();

    expect(app(PauseIdleTrialSites::class)->handle())->toBe(1);
    Notification::assertNothingSent();
    Exceptions::assertNothingReported();
});

it('keeps the website paused, and reports, when the mail cannot be queued', function (): void {
    psmOwner();
    Exceptions::fake();
    app()->instance(Dispatcher::class, new class implements Dispatcher
    {
        public function send($notifiables, $notification): void
        {
            throw new RuntimeException('queue down');
        }

        public function sendNow($notifiables, $notification, ?array $channels = null): void
        {
            throw new RuntimeException('queue down');
        }
    });

    expect(app(PauseIdleTrialSites::class)->handle())->toBe(1)
        ->and(DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('status'))->toBe('paused');
    Exceptions::assertReported(RuntimeException::class);
});

it('does not promise that signing in opens it while another trial website of theirs is open', function (): void {
    psmOwner();
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['deleted_at' => null]);
    psmRun(psmPause()[0]);

    expect(psmMails($this->psmTransport)[0]['text'])
        ->toContain('mỗi người chỉ được 1 website dùng thử cùng lúc. Đăng nhập trang quản trị để xem cách mở lại.')
        ->not->toContain('mở lại ngay')
        ->and(DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('status'))->toBe('paused');
});

it('does not promise it to an owner whose sign-in would not open this website', function (): void {
    psmOwner(role: null);
    psmRun(psmPause()[0]);

    expect(psmMails($this->psmTransport)[0]['text'])
        ->toContain('Đăng nhập trang quản trị để mở lại hoặc xem cách mở lại.')
        ->not->toContain('mở lại ngay');
});

it('writes in the owner\'s language, else the platform\'s default', function (array $preferences, string $subject): void {
    config(['app.fallback_locale' => $preferences === [] ? 'zh' : 'vi']);
    psmOwner(preferences: $preferences);
    psmRun(psmPause()[0]);

    expect(psmMails($this->psmTransport)[0]['subject'])->toBe($subject);
})->with([
    'vi' => [['locale' => 'vi'], 'Website «An Vinh» đang tạm dừng'],
    'en' => [['locale' => 'en'], 'Your website «An Vinh» is paused'],
    'ja' => [['locale' => 'ja'], 'ウェブサイト「An Vinh」は一時停止中です'],
    'zh' => [['locale' => 'zh'], '您的网站「An Vinh」已暂停'],
    'none saved' => [[], '您的网站「An Vinh」已暂停'],
]);

/** Websites A and B of customer T1, both left idle and on the free plan. */
function psmTwoIdle(): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['deleted_at' => null, 'last_admin_seen_at' => now()->subDays(61)]);
}

function psmClaimKey(string $key): void
{
    config(['billing.trial_claim_keys' => ['current' => ['version' => 1, 'key' => $key], 'previous' => ['version' => 0, 'key' => '']]]);
}

/** A dispatcher that fails for the first mail and keeps the ids of the websites of the others. */
function psmFirstMailFails(): object
{
    $dispatcher = new class implements Dispatcher
    {
        /** @var list<int|null> */
        public array $sent = [];

        private bool $failed = false;

        public function send($notifiables, $notification): void
        {
            if (! $this->failed) {
                $this->failed = true;
                throw new RuntimeException('queue down');
            }
            $this->sent[] = $notification->tenantSiteId;
        }

        public function sendNow($notifiables, $notification, ?array $channels = null): void
        {
            $this->send($notifiables, $notification);
        }
    };
    app()->instance(Dispatcher::class, $dispatcher);

    return $dispatcher;
}

it('announces the pauses only once they are committed', function (): void {
    Queue::fake([SendQueuedNotifications::class]);
    $levels = [];
    Event::listen(IdleSitesPaused::class, function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });
    app(PauseIdleTrialSites::class)->handle();

    expect($levels)->toBe([0]);
});

it('still writes to the others when one mail cannot be queued', function (): void {
    Exceptions::fake();
    psmOwner();
    psmTwoIdle();
    $dispatcher = psmFirstMailFails();

    expect(app(PauseIdleTrialSites::class)->handle())->toBe(2)
        ->and($dispatcher->sent)->toBe([2]);
    Exceptions::assertReported(RuntimeException::class);
});

it('keeps the pause when whatever hears of it fails', function (): void {
    Exceptions::fake();
    Event::listen(IdleSitesPaused::class, fn () => throw new RuntimeException('listener down'));

    expect(app(PauseIdleTrialSites::class)->handle())->toBe(1)
        ->and(DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('status'))->toBe('paused');
    Exceptions::assertReported(RuntimeException::class);
});

it('promises nothing when websites paused together do not all fit under the limit', function (): void {
    psmOwner();
    psmTwoIdle();
    foreach (psmPause(2) as $job) {
        psmRun($job);
    }

    $mails = psmMails($this->psmTransport);
    expect($mails)->toHaveCount(2);
    foreach ($mails as $mail) {
        expect($mail['text'])->toContain('để mở lại hoặc xem cách mở lại.')->not->toContain('mở lại ngay');
    }
});

it('promises nothing when the same owner has another customer with a website paused', function (): void {
    psmOwner();
    $admin = DB::connection('pgsql_admin');
    $job = psmPause()[0];
    $other = $admin->table('tenants')->insertGetId(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'plan_id' => $admin->table('tenants')->where('id', 1)->value('plan_id'), 'owner_user_id' => $admin->table('tenants')->where('id', 1)->value('owner_user_id'), 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->where('id', 2)->update(['tenant_id' => $other, 'deleted_at' => null, 'status' => 'paused']);
    psmRun($job);

    expect(psmMails($this->psmTransport)[0]['text'])->not->toContain('mở lại ngay');
});

it('says the trial was used, or how to see it, when the trial will not open the website', function (string $case, string $line): void {
    $owner = psmOwner();
    $admin = DB::connection('pgsql_admin');
    $other = $admin->table('tenants')->insertGetId(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $job = psmPause()[0];
    psmClaimKey(str_repeat('k', 40));
    $admin->table('sites')->where('id', 2)->update(['tenant_id' => $other]);
    expect(DB::transaction(fn (): bool => app(TrialClaims::class)->claim(TrialClaimKind::Email, $owner->email, 2, true)))->toBeTrue();
    match ($case) {
        'used' => null,
        'cannot be checked' => psmClaimKey(''),
        'fault' => psmClaimKey('short'),
    };
    Exceptions::fake();
    psmRun($job);

    expect(psmMails($this->psmTransport)[0]['text'])->toContain($line)->not->toContain('mở lại ngay');
})->with([
    'used' => ['used', 'Bạn đã dùng lượt dùng thử rồi. Đăng nhập trang quản trị để xem cách mở lại.'],
    'cannot be checked' => ['cannot be checked', 'Đăng nhập trang quản trị để mở lại hoặc xem cách mở lại.'],
    'fault' => ['fault', 'Đăng nhập trang quản trị để mở lại hoặc xem cách mở lại.'],
]);

it('sends a later pause its own mail', function (): void {
    psmOwner();
    psmRun(psmPause()[0]);
    $this->travel(1)->days();
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'active', 'last_admin_seen_at' => now()->subDays(61)]);
    $jobs = psmPause();
    psmRun($jobs[count($jobs) - 1]);

    expect($this->psmTransport->messages())->toHaveCount(2);
});

it('leaves a name that could carry a link out of the subject and the sentences', function (): void {
    psmOwner()->forceFill(['name' => 'Xem evil.example.com'])->save();
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['name' => 'shop.example.com']);
    psmRun(psmPause()[0]);

    $mail = psmMails($this->psmTransport)[0];
    expect($mail['subject'])->toBe('Website của bạn đang tạm dừng')
        ->and($mail['text'])->toContain('Chào bạn,')
        ->toContain('mở trang quản trị website của bạn')
        ->not->toContain('evil.example.com')
        ->not->toContain('«shop');
});

it('tries again, rather than drop the mail, when the pause record cannot be read', function (): void {
    psmOwner();
    $job = psmPause()[0];
    DB::listen(function (QueryExecuted $query): void {
        // reads only: the clean-up after the test names the table too
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'audit_logs')) {
            throw new QueryException('pgsql', $query->sql, [], new PDOException('read failed'));
        }
    });

    expect(fn () => psmRun($job))->toThrow(QueryException::class);
    expect($this->psmTransport->messages())->toHaveCount(0);
});

it('links to the platform\'s own address even when the website has a primary domain', function (): void {
    psmOwner();
    $admin = DB::connection('pgsql_admin');
    $admin->table('domains')->where('site_id', 1)->update(['is_primary' => false]);
    $admin->table('domains')->insert(['site_id' => 1, 'hostname' => 'cong-ty.test', 'kind' => 'custom', 'is_primary' => true, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    psmRun(psmPause()[0]);

    expect(psmMails($this->psmTransport)[0]['text'])->toContain('https://a.test/admin/login')->not->toContain('cong-ty.test');
});

it('spreads the mails of a run, ten a minute, into the following days when it is that large', function (): void {
    psmTravelTo('2027-01-10 02:40:00');
    psmOwner();
    psmTwoIdle();
    $due = array_map(fn (SendQueuedNotifications $job): CarbonImmutable => CarbonImmutable::instance($job->notification->delay), psmPause(2));
    expect((int) $due[0]->diffInSeconds($due[1]))->toBe(6);

    $later = function (int $before): CarbonImmutable {
        Queue::fake([SendQueuedNotifications::class]);
        app(MailPausedSiteOwners::class)->handle(new IdleSitesPaused([1], CarbonImmutable::now(), 60, $before));

        return CarbonImmutable::instance(Queue::pushed(SendQueuedNotifications::class)->first()->notification->delay);
    };
    expect($later(500)->format('Y-m-d H:i'))->toBe('2027-01-10 03:30')
        ->and($later(12_800)->format('Y-m-d H:i'))->toBe('2027-01-11 00:00')
        ->and($later(1_000_000)->format('Y-m-d H:i'))->toBe('2027-03-20 13:20');
});

it('waits for the next day once the platform\'s daily ceiling is reached, and is judged again then', function (): void {
    psmTravelTo('2027-01-10 02:40:00');
    psmOwner();
    config(['mail.quota.platform_daily_cap' => 0]);
    $job = psmPause()[0];
    $job->connection = 'database';
    psmRun($job);

    $copies = Queue::pushed(SendQueuedNotifications::class);
    expect($this->psmTransport->messages())->toHaveCount(0)->and($copies)->toHaveCount(2)
        ->and($copies->last()->delay->betweenIncluded(CarbonImmutable::parse('2027-01-11 00:00:00', 'UTC'), CarbonImmutable::parse('2027-01-11 23:59:59', 'UTC')))->toBeTrue();

    // held again and again, it is not given the same time each day
    foreach (range(1, 4) as $again) {
        psmRun(Queue::pushed(SendQueuedNotifications::class)->last());
    }
    expect(Queue::pushed(SendQueuedNotifications::class)->skip(1)->map(fn (SendQueuedNotifications $held): int => $held->delay->getTimestamp())->unique()->count())->toBeGreaterThan(1);

    config(['mail.quota.platform_daily_cap' => null]);
    $this->travel(1)->days();
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'active']);
    psmRun($copies->last());
    expect($this->psmTransport->messages())->toHaveCount(0);

    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'paused']);
    psmRun($copies->last());
    expect($this->psmTransport->messages())->toHaveCount(1);
});

/** An ordinary mail of the platform's outbox that no list names. */
final class PsmUnlistedMail extends Illuminate\Notifications\Notification implements ShouldQueue
{
    use Queueable;
    use QueuesTenantMail;

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->applyPlatformMailer();

        return (new MailMessage)->line('unlisted');
    }

    public function failed(Throwable $e): void
    {
        report($e);
    }

    protected function platformOutboxOnly(): bool
    {
        return true;
    }
}

it('holds the bulk mail once half of the platform\'s day is used, and no other mail', function (): void {
    $owner = psmOwner();
    psmTwoIdle();
    config(['mail.quota.platform_daily_cap' => 10]);
    Cache::put('mail-platform-day:'.now('UTC')->toDateString(), 4, now()->addDay());
    [$below, $atHalf] = psmPause(2);
    $below->connection = $atHalf->connection = 'database';
    psmRun($below);
    expect($this->psmTransport->messages())->toHaveCount(1);
    psmRun($atHalf);
    expect($this->psmTransport->messages())->toHaveCount(1);

    $invitation = new MemberInvitationNotification('https://a.test/moi/abc', 'A', 'Chủ website', [['name' => 'viewer', 'system' => true]], null, '30/11/2027');
    foreach ([$invitation, new PsmUnlistedMail, new EmailOtpNotification('123456', 10)] as $mail) {
        app(Tenancy::class)->enter(1, fn () => $owner->notify($mail->forCurrentSite()));
        $job = Queue::pushed(SendQueuedNotifications::class)->last();
        $job->connection = 'database';
        psmRun($job);
    }
    expect($this->psmTransport->messages())->toHaveCount(4);
});

it('ships with half of the ceiling open to bulk mail', function (): void {
    expect((require config_path('mail.php'))['quota']['platform_bulk_percent'])->toBe(50);
});

it('takes the bulk share of the ceiling from the config, a blank one as half and a wrong one as none', function (mixed $percent, int $sent): void {
    psmOwner();
    config(['mail.quota.platform_daily_cap' => 10, 'mail.quota.platform_bulk_percent' => $percent]);
    Cache::put('mail-platform-day:'.now('UTC')->toDateString(), 4, now()->addDay());
    $job = psmPause()[0];
    $job->connection = 'database';
    psmRun($job);

    expect($this->psmTransport->messages())->toHaveCount($sent);
})->with([
    'half' => [50, 1],
    'as text' => ['50', 1],
    'blank' => ['', 1],
    'smaller' => [40, 0],
    'not a number' => ['half', 0],
    'over the whole' => [500, 0],
]);

it('keeps the promise when the websites paused together fit under the limit', function (): void {
    psmOwner();
    psmTwoIdle();
    $plan = DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('plan_id');
    PlanFeature::query()->create(['plan_id' => $plan, 'feature_key' => 'sites.max', 'value' => 2]);
    psmRun(psmPause(2)[0]);

    expect(psmMails($this->psmTransport)[0]['text'])->toContain('mở lại ngay');
});

it('calls a trial in Japanese what the pause screens call it', function (): void {
    expect(__('notifications.paused_mail.because', [], 'ja'))->toContain('お試し');
});

it('reads the owners of a batch in as many queries for 20 websites as for 2', function (): void {
    Queue::fake([SendQueuedNotifications::class]);
    $admin = DB::connection('pgsql_admin');
    $ids = [];
    foreach (range(1, 20) as $n) {
        $owner = User::factory()->create();
        $customer = $admin->table('tenants')->insertGetId(['ulid' => (string) Str::ulid(), 'name' => "C{$n}", 'settings' => '{}', 'owner_user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $ids[] = (int) $admin->table('sites')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => $customer, 'code' => sprintf('psm%03d', $n), 'name' => "S{$n}", 'status' => 'paused', 'created_at' => now(), 'updated_at' => now()]);
    }
    $queries = function (array $sites): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(MailPausedSiteOwners::class)->handle(new IdleSitesPaused($sites, CarbonImmutable::now(), 60));
        DB::disableQueryLog();
        // the owner's row is read without the secrets it also holds
        expect(collect(DB::getQueryLog())->pluck('query')->implode("\n"))->not->toContain('select * from "users"');

        return count(DB::getQueryLog());
    };

    $two = $queries(array_slice($ids, 0, 2));
    expect($two)->toBeGreaterThan(0)->and($queries($ids))->toBe($two);
    Queue::assertPushed(SendQueuedNotifications::class, 22);
});
