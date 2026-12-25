<?php

use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Signup\Actions\CompleteSignup;
use App\Modules\Signup\Actions\RetrySignupWebsite;
use App\Modules\Signup\Data\SignupCompletion;
use App\Modules\Signup\Jobs\ProvisionSignupWebsite;
use App\Modules\Signup\Notifications\SignupWelcomeNotification;
use App\Modules\Signup\Notifications\WebsiteReadyNotification;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupProgress;
use App\Modules\Signup\Support\SignupStore;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantHistory;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * The customer provisioner behind /dang-ky step 3: a proved sign-up becomes, exactly once, an account
 * (its password hashed here and nowhere else), a customer it owns on the free trial plan and that
 * customer's history row; its first website is made by a queued job that reuses the account (never a
 * second hash), records the trial claim through the trial guard (a race pauses the website, never a
 * second trial) and reports its progress, with a throttled retry for a run that failed.
 */

require_once __DIR__.'/SignupProvisionerHelpers.php';

beforeEach(function (): void {
    spSetUp();
});

afterEach(function (): void {
    spReset();
});

it('dates the email by its proof and the terms by the making of the account', function (): void {
    Queue::fake();
    $token = spProved();
    $provedAt = app(PendingSignups::class)->provedAt($token);
    $this->travel(20)->minutes();

    $result = spComplete($token);

    $user = User::query()->findOrFail($result->user);
    expect($provedAt)->toBeInt()
        ->and($user->email_verified_at?->getTimestamp())->toBe($provedAt)
        ->and($user->terms_accepted_at?->getTimestamp())->toBe($result->at)
        ->and($result->at)->toBeGreaterThanOrEqual($provedAt + 20 * 60);
});

it('makes nothing from a proof nobody can date', function (): void {
    Queue::fake();
    $token = spProved();
    SignupStore::repository()->forget('signup:proved-at:'.hash('sha256', $token));

    expect(spComplete($token)->refusal)->toBe(SignupCompletion::GONE)
        ->and(User::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('makes the account, its customer on the free trial and a history row from a proved sign-up, then queues the website', function (): void {
    Queue::fake();
    // person names repeat: a customer with the same name already exists
    Tenant::query()->create(['name' => 'Nguyễn Văn An']);
    $token = spProved();

    $result = spComplete($token);

    expect($result->ok())->toBeTrue();
    $user = User::query()->findOrFail($result->user);
    $customer = Tenant::query()->where('ulid', $result->customer)->firstOrFail();
    expect($user->email_verified_at)->not->toBeNull()
        ->and(Hash::check(SP_PASSWORD, $user->password))->toBeTrue()
        ->and($user->getAttribute('terms_version'))->toBe('2026-12')
        ->and($user->getAttribute('terms_accepted_at'))->not->toBeNull()
        ->and($user->getAttribute('marketing_opt_in_at'))->not->toBeNull()
        ->and($customer->name)->toBe('Nguyễn Văn An')
        ->and((int) $customer->getAttribute('owner_user_id'))->toBe($user->id)
        ->and($customer->contact_phone)->toBe('+84901234567')
        ->and($customer->plan_id)->toBe($GLOBALS['spPlan'])
        ->and(Tenant::query()->where('name', 'Nguyễn Văn An')->count())->toBe(2);

    $history = TenantHistory::query()->where('tenant_id', $customer->id)->get();
    expect($history)->toHaveCount(1)
        ->and($history[0]->kind)->toBe(TenantHistory::KIND_CUSTOMER_CREATED)
        ->and($history[0]->to_plan_id)->toBe($GLOBALS['spPlan'])
        ->and($history[0]->actor_user_id)->toBe($user->id);

    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
    $job = spJob($customer->ulid);
    expect($job->hostname)->toBe('tanphat.platform.test')
        ->and($job->userId)->toBe($user->id)
        ->and(spProgress($customer->ulid))->toMatchArray(['state' => SignupProgress::QUEUED, 'hostname' => 'tanphat.platform.test'])
        // the proved sign-up is used up
        ->and(app(PendingSignups::class)->proved($token))->toBeNull();
});

it('answers a second press with the first one\'s result: one account, one customer, one job', function (): void {
    Queue::fake();
    $token = spProved();

    $first = spComplete($token);
    $again = spComplete($token);

    expect($again->ok())->toBeTrue()
        ->and($again->customer)->toBe($first->customer)
        ->and($again->user)->toBe($first->user)
        ->and(User::query()->count())->toBe(1)
        ->and(Tenant::query()->whereNotNull('owner_user_id')->count())->toBe(1);
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
});

it('lets only one of two parallel presses make the account: the other waits for its result, and makes nothing', function (): void {
    Queue::fake();
    app()->instance(CompleteSignup::class, app()->make(CompleteSignup::class, ['waitMilliseconds' => 0]));
    $token = spProved();

    // the second press arrives while the first is inside its transaction
    $second = null;
    User::creating(function () use (&$second, $token): void {
        if ($second === null) {
            $second = spComplete($token);
        }
    });

    $first = spComplete($token);

    expect($first->ok())->toBeTrue()
        ->and($second)->toBeInstanceOf(SignupCompletion::class)
        ->and($second?->refusal)->toBe(SignupCompletion::BUSY)
        ->and(User::query()->count())->toBe(1)
        ->and(Tenant::query()->whereNotNull('owner_user_id')->count())->toBe(1);
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
    // once the first is done, pressing again reads its result
    expect(spComplete($token)->customer)->toBe($first->customer);
});

it('lets the sign-up be finished again when its transaction failed midway: one account in the end', function (): void {
    Queue::fake();
    $token = spProved();
    $fail = true;
    Tenant::creating(function () use (&$fail): void {
        if ($fail) {
            $fail = false;

            throw new RuntimeException('database hiccup');
        }
    });

    expect(fn () => spComplete($token))->toThrow(RuntimeException::class, 'database hiccup');
    expect(User::query()->count())->toBe(0);

    $result = spComplete($token);

    expect($result->ok())->toBeTrue()
        ->and(User::query()->count())->toBe(1)
        ->and(Tenant::query()->whereNotNull('owner_user_id')->count())->toBe(1);
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
});

it('refuses an email that got an account after its code was proved, before the insert', function (): void {
    Queue::fake();
    $email = spEmail();
    $token = spProved($email);
    User::factory()->create(['email' => $email]);

    $result = spComplete($token);

    expect($result->refusal)->toBe(SignupCompletion::EMAIL_TAKEN)
        ->and(User::query()->count())->toBe(1)
        ->and(Tenant::query()->whereNotNull('owner_user_id')->count())->toBe(0)
        ->and(app(PendingSignups::class)->proved($token))->toBeNull();
    Queue::assertNothingPushed();
    Notification::assertSentTimes(SignupWelcomeNotification::class, 0);
});

it('refuses an email taken at the very moment of the insert, under the unique key', function (): void {
    Queue::fake();
    $email = spEmail();
    $token = spProved($email);
    // another account with the same email commits between the check and the insert
    $raced = false;
    User::creating(function () use (&$raced, $email): void {
        if (! $raced) {
            $raced = true;
            DB::connection('pgsql_admin')->table('users')->insert([
                'ulid' => (string) Str::ulid(), 'name' => 'Khác', 'email' => $email, 'password' => 'x', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    });

    $result = spComplete($token);

    expect($result->refusal)->toBe(SignupCompletion::EMAIL_TAKEN)
        ->and(User::query()->count())->toBe(1)
        ->and(Tenant::query()->whereNotNull('owner_user_id')->count())->toBe(0);
    Queue::assertNothingPushed();
    Notification::assertSentTimes(SignupWelcomeNotification::class, 0);
});

it('makes nothing from a sign-up whose code was never proved, or that is gone', function (): void {
    Queue::fake();
    $signups = app(PendingSignups::class);
    $unproved = (string) $signups->start(
        name: 'An', email: spEmail(), phone: null, password: SP_PASSWORD, plan: null, cycle: null, termsVersion: '1', marketingOptIn: false, ip: SP_IP,
    );

    expect(spComplete($unproved)->refusal)->toBe(SignupCompletion::GONE)
        ->and(spComplete(str_repeat('ab', 20))->refusal)->toBe(SignupCompletion::GONE)
        ->and(User::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('makes the website for the account it was given, never hashing a password, and records the trial claim', function (): void {
    Queue::fake();
    $email = spEmail();
    $result = spComplete(spProved($email));
    $user = User::query()->findOrFail($result->user);
    $hash = $user->password;
    $job = spJob((string) $result->customer);

    Hash::spy();
    spRun($job);
    Hash::shouldNotHaveReceived('make');

    $site = Site::query()->where('tenant_id', Tenant::query()->where('ulid', $result->customer)->value('id'))->sole();
    expect($site->status)->toBe('active')
        ->and(Domain::query()->where('site_id', $site->id)->value('hostname'))->toBe('tanphat.platform.test')
        ->and($user->refresh()->password)->toBe($hash)
        ->and(User::query()->count())->toBe(1)
        ->and(app(Tenancy::class)->enter($site->id, fn (): bool => $user->hasRole('owner')))->toBeTrue()
        ->and(app(TrialClaims::class)->heldBy(TrialClaimKind::Email, $email, (int) $site->tenant_id))->toBeTrue()
        ->and(spProgress((string) $result->customer))->toBe([
            'state' => SignupProgress::READY, 'reason' => null, 'site' => $site->ulid, 'hostname' => 'tanphat.platform.test',
        ]);
    Notification::assertSentTo($user, WebsiteReadyNotification::class);
});

it('finishes a re-run of the website job on the same website: its own trial claim is held, never refused', function (): void {
    Queue::fake();
    $email = spEmail();
    $result = spComplete(spProved($email));
    $job = spJob((string) $result->customer);

    spRun($job);
    spRun($job);

    $customer = (int) Tenant::query()->where('ulid', $result->customer)->value('id');
    expect(Site::query()->where('tenant_id', $customer)->count())->toBe(1)
        ->and(Site::query()->where('tenant_id', $customer)->value('status'))->toBe('active')
        ->and(DB::table('trial_claims')->where('kind', 'email')->count())->toBe(1)
        ->and(spProgress((string) $result->customer)['state'] ?? null)->toBe(SignupProgress::READY);
});

it('pauses the website and fails the run as trial_used when the email\'s trial was taken meanwhile', function (): void {
    Queue::fake();
    $email = spEmail();
    $result = spComplete(spProved($email));
    // another customer's website took this email's trial after the code was proved
    DB::transaction(fn () => app(TrialClaims::class)->claim(TrialClaimKind::Email, $email, 1, true));

    spRun(spJob((string) $result->customer));

    $site = Site::query()->where('tenant_id', Tenant::query()->where('ulid', $result->customer)->value('id'))->sole();
    expect($site->status)->toBe('paused')
        ->and(spProgress((string) $result->customer))->toMatchArray(['state' => SignupProgress::FAILED, 'reason' => 'trial_used']);
    Notification::assertNotSentTo(User::query()->findOrFail($result->user), WebsiteReadyNotification::class);
});

it('makes no website for an account that no longer owns the customer', function (): void {
    Queue::fake();
    $result = spComplete(spProved());
    $job = spJob((string) $result->customer);
    $other = User::factory()->create();
    Tenant::query()->where('ulid', $result->customer)->update(['owner_user_id' => $other->id]);

    spRun($job);

    expect(Site::query()->where('tenant_id', Tenant::query()->where('ulid', $result->customer)->value('id'))->exists())->toBeFalse()
        ->and(spProgress((string) $result->customer))->toMatchArray(['state' => SignupProgress::FAILED, 'reason' => 'account_gone']);
});

it('reports queued, running, ready and failed', function (): void {
    Queue::fake();
    $result = spComplete(spProved());
    $customer = (string) $result->customer;
    expect(spProgress($customer)['state'] ?? null)->toBe(SignupProgress::QUEUED);

    $seen = null;
    Event::listen(PublicSiteChanged::class, function () use (&$seen, $customer): void {
        $seen ??= spProgress($customer)['state'] ?? null;
    });
    $job = spJob($customer);
    // a run that failed every try
    $job->failed(new RuntimeException('down'));
    expect(spProgress($customer))->toMatchArray(['state' => SignupProgress::FAILED, 'reason' => 'error']);

    spRun($job);
    expect($seen)->toBe(SignupProgress::RUNNING)
        ->and(spProgress($customer)['state'] ?? null)->toBe(SignupProgress::READY);

    // its tries spent after the website opened (the guide mail could not be sent): it is still ready
    $job->failed(new RuntimeException('mail down'));
    expect(spProgress($customer)['state'] ?? null)->toBe(SignupProgress::READY);
});

it('retries only a failed run, for its own account, a few times per account and per network', function (): void {
    Queue::fake();
    $result = spComplete(spProved());
    $customer = (string) $result->customer;
    $user = (int) $result->user;
    $retry = app(RetrySignupWebsite::class);
    $progress = app(SignupProgress::class);

    // still queued: nothing to retry
    expect($retry->handle($customer, $user, SP_IP))->toBe(RetrySignupWebsite::REFUSED);

    // the website exists: only a reason a new run may get past is tried again
    spRun(spJob($customer));
    spFailedAfterRun($customer, 'error');
    // someone else's account
    expect($retry->handle($customer, $user + 1, SP_IP))->toBe(RetrySignupWebsite::REFUSED);
    expect($retry->handle($customer, $user, SP_IP))->toBe(RetrySignupWebsite::QUEUED)
        ->and(spProgress($customer)['state'] ?? null)->toBe(SignupProgress::QUEUED);
    Queue::assertPushed(ProvisionSignupWebsite::class, 2);

    // a refusal no retry can change
    $progress->failed($customer, 'trial_used');
    expect($retry->handle($customer, $user, SP_IP))->toBe(RetrySignupWebsite::REFUSED);

    $progress->failed($customer, 'error');
    expect($retry->handle($customer, $user, SP_IP))->toBe(RetrySignupWebsite::QUEUED);
    $progress->failed($customer, 'error');
    expect($retry->handle($customer, $user, SP_IP))->toBe(RetrySignupWebsite::QUEUED);
    $progress->failed($customer, 'error');
    // the fourth in ten minutes for one account
    expect($retry->handle($customer, $user, '198.51.100.20'))->toBe(RetrySignupWebsite::THROTTLED);
    Queue::assertPushed(ProvisionSignupWebsite::class, 4);
});

it('caps retries from one network across accounts', function (): void {
    Queue::fake();
    $retry = app(RetrySignupWebsite::class);
    $progress = app(SignupProgress::class);
    $answers = [];
    for ($i = 0; $i < 4; $i++) {
        $result = spComplete(spProved(), 'tanphat'.$i);
        for ($n = 0; $n < RetrySignupWebsite::PER_ACCOUNT; $n++) {
            $progress->failed((string) $result->customer, 'error');
            $answers[] = $retry->handle((string) $result->customer, (int) $result->user, SP_IP);
        }
    }

    expect(array_count_values($answers))->toBe([
        RetrySignupWebsite::QUEUED => RetrySignupWebsite::PER_NETWORK,
        RetrySignupWebsite::THROTTLED => 4 * RetrySignupWebsite::PER_ACCOUNT - RetrySignupWebsite::PER_NETWORK,
    ]);
});

it('opens the website only once its trial is judged: a judge that throws leaves it closed, never public', function (): void {
    Queue::fake();
    $result = spComplete(spProved());
    // a claim key the claim rule refuses: judging throws
    config(['billing.trial_claim_keys.current.key' => 'too-short']);
    $seen = [];
    DB::listen(function (QueryExecuted $query) use (&$seen, $result): void {
        // the customer's row locked by the judge: what anyone else sees of the website at that moment
        if (str_contains($query->sql, 'for no key update')) {
            $seen[] = DB::connection('pgsql_admin')->table('sites')->join('tenants', 'tenants.id', '=', 'sites.tenant_id')
                ->where('tenants.ulid', $result->customer)->value('sites.status');
        }
    });

    expect(fn () => spRun(spJob((string) $result->customer)))->toThrow(RuntimeException::class);

    $site = Site::query()->where('tenant_id', Tenant::query()->where('ulid', $result->customer)->value('id'))->sole();
    expect($seen)->not->toBeEmpty()
        ->and(array_unique($seen))->toBe(['provisioning'])
        ->and($site->status)->toBe('provisioning')
        ->and(DB::table('trial_claims')->count())->toBe(0);
});

it('pauses a website already open when judging it again fails, and lets the error through', function (): void {
    Queue::fake();
    $result = spComplete(spProved());
    $job = spJob((string) $result->customer);
    spRun($job);
    config(['billing.trial_claim_keys.current.key' => 'too-short']);

    expect(fn () => spRun($job))->toThrow(RuntimeException::class);

    $site = Site::query()->where('tenant_id', Tenant::query()->where('ulid', $result->customer)->value('id'))->sole();
    expect($site->status)->toBe('paused')
        ->and(DB::table('audit_logs')->where('action', 'billing.site.paused_unpaid')->where('site_id', $site->id)->exists())->toBeTrue()
        // it was reported ready: the record now says the run failed, so the page never offers a closed website,
        // nor a retry that could only find it paused
        ->and(spProgress((string) $result->customer))->toMatchArray(['state' => SignupProgress::FAILED, 'reason' => 'paused']);

    // its tries spent: the reason stays one no retry can change
    $job->failed(new RuntimeException('judge down'));
    expect(spProgress((string) $result->customer))->toMatchArray(['state' => SignupProgress::FAILED, 'reason' => 'paused'])
        ->and(app(RetrySignupWebsite::class)->handle((string) $result->customer, (int) $result->user, SP_IP))->toBe(RetrySignupWebsite::REFUSED);
});

it('lets the error through when the store fails while a website closed after a failed judgement is recorded', function (): void {
    Queue::fake();
    Exceptions::fake();
    $result = spComplete(spProved());
    $customer = (string) $result->customer;
    $job = spJob($customer);
    spRun($job);
    config(['billing.trial_claim_keys.current.key' => 'too-short']);
    Event::listen(KeyWritten::class, function (KeyWritten $event) use ($customer): void {
        if ($event->key === 'signup:progress:'.$customer && is_array($event->value) && ($event->value['reason'] ?? null) === 'paused') {
            throw new LogicException('store down');
        }
    });

    expect(fn () => spRun($job))->toThrow(RuntimeException::class, 'must be at least 32 bytes');

    Exceptions::assertReported(fn (LogicException $e): bool => $e->getMessage() === 'store down');
    expect(Site::query()->where('tenant_id', Tenant::query()->where('ulid', $customer)->value('id'))->value('status'))->toBe('paused');
});

it('keeps a website paused after a failed judgement reported paused, when a later try of the run fails before judging', function (): void {
    Queue::fake();
    $result = spComplete(spProved());
    $customer = (string) $result->customer;
    $job = spJob($customer);
    spRun($job);
    spFailedAfterRun($customer, 'paused');

    // the next try starts, then fails before it judges again, and its tries are spent
    app(SignupProgress::class)->running($customer);
    $job->failed(new RuntimeException('database down'));

    expect(spProgress($customer))->toMatchArray(['state' => SignupProgress::FAILED, 'reason' => 'paused'])
        ->and(app(RetrySignupWebsite::class)->handle($customer, (int) $result->user, SP_IP))->toBe(RetrySignupWebsite::REFUSED);
});

it('turns a retryable failure into an error once its tries are spent', function (): void {
    Queue::fake();
    $result = spComplete(spProved());
    $customer = (string) $result->customer;
    $job = spJob($customer);
    // a run stopped on an address it could not take, and its record was never moved on (a lost write)
    spFailedAfterRun($customer, 'address');

    $job->failed(new RuntimeException('down'));

    expect(spProgress($customer))->toMatchArray(['state' => SignupProgress::FAILED, 'reason' => 'error']);
});

it('never opens again a website a refusal paused, when its run is tried again', function (): void {
    Queue::fake();
    $email = spEmail();
    $result = spComplete(spProved($email));
    DB::transaction(fn () => app(TrialClaims::class)->claim(TrialClaimKind::Email, $email, 1, true));
    $job = spJob((string) $result->customer);
    spRun($job);
    // the other claim is gone: a new judgement would let the website open
    DB::connection('pgsql_admin')->table('trial_claims')->delete();

    spRun($job);

    $site = Site::query()->where('tenant_id', Tenant::query()->where('ulid', $result->customer)->value('id'))->sole();
    expect($site->status)->toBe('paused')
        ->and(spProgress((string) $result->customer))->toMatchArray(['state' => SignupProgress::FAILED, 'reason' => 'paused']);
    // and a retry is refused: nothing a new run can change
    expect(app(RetrySignupWebsite::class)->handle((string) $result->customer, (int) $result->user, SP_IP))->toBe(RetrySignupWebsite::REFUSED);
});

it('lets a run that lost its address be tried again with a new one', function (): void {
    Queue::fake();
    $result = spComplete(spProved());
    $customer = (string) $result->customer;
    // another customer's website takes the address before the job runs
    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'Khác', siteName: 'Khác', hostname: 'tanphat.platform.test', ownerEmail: 'khac@cokhi.test', ownerName: 'Khác', newTenantName: 'Khác',
    ));

    spRun(spJob($customer));
    expect(spProgress($customer))->toMatchArray(['state' => SignupProgress::FAILED, 'reason' => 'address']);

    expect(app(RetrySignupWebsite::class)->handle($customer, (int) $result->user, SP_IP, spWebsite('tanphat2')))->toBe(RetrySignupWebsite::QUEUED);
    $job = spJob($customer);
    expect($job->hostname)->toBe('tanphat2.platform.test');
    spRun($job);

    $site = Site::query()->where('tenant_id', Tenant::query()->where('ulid', $customer)->value('id'))->sole();
    expect($site->status)->toBe('active')
        ->and(spProgress($customer))->toMatchArray(['state' => SignupProgress::READY, 'hostname' => 'tanphat2.platform.test'])
        ->and(app(SignupProgress::class)->input($customer)['slug'] ?? null)->toBe('tanphat2');
});

it('keeps the address of a website that exists: a retry never makes a second one', function (): void {
    Queue::fake();
    $result = spComplete(spProved());
    $customer = (string) $result->customer;
    spRun(spJob($customer));
    spFailedAfterRun($customer, 'error');

    expect(app(RetrySignupWebsite::class)->handle($customer, (int) $result->user, SP_IP, spWebsite('khac')))->toBe(RetrySignupWebsite::QUEUED)
        ->and(spJob($customer)->hostname)->toBe('tanphat.platform.test');
});

it('recovers a customer with no website: a lost record or a run stuck ten minutes may be tried again, a fresh one may not', function (): void {
    Queue::fake();
    $result = spComplete(spProved());
    $customer = (string) $result->customer;
    $user = (int) $result->user;
    $retry = app(RetrySignupWebsite::class);
    $progress = app(SignupProgress::class);

    $progress->running($customer);
    expect($retry->handle($customer, $user, SP_IP, spWebsite()))->toBe(RetrySignupWebsite::REFUSED);

    $this->travel(11)->minutes();
    // a run only thought lost may still be in the queue: the retry keeps its address, not a new one typed
    expect($retry->handle($customer, $user, SP_IP, spWebsite('khac')))->toBe(RetrySignupWebsite::QUEUED)
        ->and(spJob($customer)->hostname)->toBe('tanphat.platform.test');

    // the record lapsed: the input comes from the request
    SignupStore::repository()->forget('signup:progress:'.$customer);
    expect($retry->handle($customer, $user, SP_IP, spWebsite('tanphat3')))->toBe(RetrySignupWebsite::QUEUED)
        ->and(spJob($customer)->hostname)->toBe('tanphat3.platform.test')
        ->and(spProgress($customer)['state'] ?? null)->toBe(SignupProgress::QUEUED);
    Queue::assertPushed(ProvisionSignupWebsite::class, 3);

    // and with neither a record nor an input there is nothing to make
    SignupStore::repository()->forget('signup:progress:'.$customer);
    expect($retry->handle($customer, $user, SP_IP))->toBe(RetrySignupWebsite::REFUSED);
});

it('forgets a press whose transaction rolled back after it wrote its result or progress: pressing again finishes it', function (string $prefix): void {
    Queue::fake();
    $token = spProved();
    $fail = true;
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$fail, $prefix): void {
        if ($fail && str_starts_with($event->key, $prefix)) {
            $fail = false;

            throw new RuntimeException('store hiccup');
        }
    });

    expect(fn () => spComplete($token))->toThrow(RuntimeException::class, 'store hiccup');
    expect(User::query()->count())->toBe(0);
    Queue::assertNothingPushed();

    $result = spComplete($token);

    expect($result->ok())->toBeTrue()
        ->and(User::query()->count())->toBe(1)
        ->and(Tenant::query()->where('ulid', $result->customer)->exists())->toBeTrue()
        ->and(spProgress((string) $result->customer)['state'] ?? null)->toBe(SignupProgress::QUEUED);
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
})->with(['result' => 'signup:completed:', 'progress' => 'signup:progress:']);

it('holds the claim of a press for a minute at most', function (): void {
    Queue::fake();
    $token = spProved();
    spComplete($token);
    $claim = 'signup:completing:'.hash('sha256', $token);

    expect(SignupStore::repository()->has($claim))->toBeTrue();
    $this->travel(61)->seconds();
    expect(SignupStore::repository()->has($claim))->toBeFalse();
});

it('tells a press that lost the claim the account is being made after about a second, not longer', function (): void {
    Queue::fake();
    $token = spProved();
    // another press holds the claim and has no result yet
    SignupStore::repository()->add('signup:completing:'.hash('sha256', $token), 1, 60);

    $start = microtime(true);
    $result = app(CompleteSignup::class)->handle($token, spWebsite(), SP_IP);
    $took = microtime(true) - $start;

    expect($result->refusal)->toBe(SignupCompletion::BUSY)
        ->and($took)->toBeGreaterThanOrEqual(0.9)
        ->and($took)->toBeLessThan(2.0)
        ->and(User::query()->count())->toBe(0);
});

it('caps finished sign-ups per network: past the cap nothing is made, and the claim is let go', function (): void {
    Queue::fake();
    $first = spProved();
    $second = spProved();
    config(['signup.per_ip_per_hour' => 1]);

    expect(spComplete($first)->ok())->toBeTrue()
        ->and(spComplete($second, 'tanphat2')->refusal)->toBe(SignupCompletion::IP_LIMIT)
        ->and(User::query()->count())->toBe(1);
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);

    // from another network the same sign-up goes on
    expect(spComplete($second, 'tanphat2', '198.51.100.20')->ok())->toBeTrue();
});

it('fails the run as over_limit when the customer has no room for another website, and makes none', function (): void {
    Queue::fake();
    $result = spComplete(spProved());
    $user = User::query()->findOrFail($result->user);
    $customer = (int) Tenant::query()->where('ulid', $result->customer)->value('id');
    // the customer's one website is already taken
    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'Nguyễn Văn An', siteName: 'Khác', hostname: 'khac.platform.test', ownerEmail: $user->email, ownerName: $user->name, tenantId: $customer,
    ));

    spRun(spJob((string) $result->customer));

    expect(Site::query()->where('tenant_id', $customer)->count())->toBe(1)
        ->and(Domain::query()->where('hostname', 'tanphat.platform.test')->exists())->toBeFalse()
        ->and(spProgress((string) $result->customer))->toMatchArray(['state' => SignupProgress::FAILED, 'reason' => 'over_limit']);
});

it('keeps the account when the website job cannot be queued: the run is failed and may be tried again', function (): void {
    $token = spProved();
    config(['queue.default' => 'nowhere']);

    $result = spComplete($token);

    expect($result->ok())->toBeTrue()
        ->and(User::query()->count())->toBe(1)
        ->and(spProgress((string) $result->customer))->toMatchArray(['state' => SignupProgress::FAILED, 'reason' => 'error']);
});

it('keeps a website reported ready when another run of the same sign-up starts or fails after it', function (): void {
    Queue::fake();
    $result = spComplete(spProved());
    $customer = (string) $result->customer;
    spRun(spJob($customer));
    expect(spProgress($customer)['state'] ?? null)->toBe(SignupProgress::READY);

    // a second run for another address: the customer has no room for it
    spRun(new ProvisionSignupWebsite($customer, (int) $result->user, 'Khác', 'khac.platform.test'));

    expect(spProgress($customer))->toMatchArray(['state' => SignupProgress::READY, 'hostname' => 'tanphat.platform.test'])
        ->and(Domain::query()->where('hostname', 'khac.platform.test')->exists())->toBeFalse();
});

it('forgets a result kept for a customer that was never committed, once its claim has lapsed: pressing again finishes the sign-up', function (): void {
    Queue::fake();
    $token = spProved();
    $key = hash('sha256', $token);
    $ghost = SignupCompletion::made((string) Str::ulid(), 999_999_999, 'stamp', now()->getTimestamp());
    // the process was killed after it wrote its result, before its commit
    SignupStore::repository()->put('signup:completed:'.$key, $ghost->toArray(), now()->addHours(24));
    SignupStore::repository()->put('signup:completing:'.$key, 1, 60);

    // while the claim stands the press may still be committing: its result is left alone
    expect(spComplete($token)->customer)->toBe($ghost->customer);

    $this->travel(61)->seconds();
    $result = spComplete($token);

    expect($result->ok())->toBeTrue()
        ->and($result->customer)->not->toBe($ghost->customer)
        ->and(Tenant::query()->where('ulid', $result->customer)->exists())->toBeTrue()
        ->and(User::query()->count())->toBe(1);
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
});

it('keeps a committed result once its claim has lapsed: a later press answers it, and makes nothing more', function (): void {
    Queue::fake();
    $token = spProved();
    $first = spComplete($token);

    $this->travel(61)->seconds();
    $again = spComplete($token);

    expect($again->ok())->toBeTrue()
        ->and($again->customer)->toBe($first->customer)
        ->and(User::query()->count())->toBe(1)
        ->and(spProgress((string) $first->customer)['state'] ?? null)->toBe(SignupProgress::QUEUED);
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
});

it('answers a kept result whose customer was committed just before the lock was taken', function (): void {
    Queue::fake();
    $made = spComplete(spProved());
    $token = spProved();
    $key = hash('sha256', $token);
    $kept = SignupCompletion::made((string) Str::ulid(), (int) $made->user, (string) $made->stamp, (int) $made->at);
    SignupStore::repository()->put('signup:completed:'.$key, $kept->toArray(), now()->addHours(24));
    // the press that kept the result commits its customer between the first look and the lock
    DB::listen(function (QueryExecuted $query) use ($made, $kept): void {
        if (str_contains($query->sql, 'pg_try_advisory_xact_lock')) {
            DB::connection('pgsql_admin')->table('tenants')->where('ulid', $made->customer)->update(['ulid' => $kept->customer]);
        }
    });

    $again = spComplete($token);

    expect($again->ok())->toBeTrue()
        ->and($again->customer)->toBe($kept->customer)
        ->and(SignupStore::repository()->get('signup:completed:'.$key))->toBe($kept->toArray())
        ->and(User::query()->count())->toBe(1);
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
});

it('holds the sign-up lock while it makes the account, so no other press can judge its result lapsed', function (): void {
    Queue::fake();
    $token = spProved();
    $key = hash('sha256', $token);
    config(['database.connections.signup_other' => config('database.connections.'.config('database.default'))]);
    $taken = [];
    DB::listen(function (QueryExecuted $query) use ($key, &$taken): void {
        if ($query->connectionName !== 'signup_other' && str_starts_with($query->sql, 'insert into "users"')) {
            $other = DB::connection('signup_other');
            $other->beginTransaction();
            $taken[] = (bool) $other->scalar("select pg_try_advisory_xact_lock(hashtext('signup-complete'), hashtext(?))", [$key]);
            $other->rollBack();
        }
    });

    try {
        expect(spComplete($token)->ok())->toBeTrue();
    } finally {
        DB::purge('signup_other');
    }

    expect($taken)->toBe([false]);
});

it('answers the result another press put while this one waited for the lock, and never forgets it', function (): void {
    Queue::fake();
    $made = spComplete(spProved());
    $token = spProved();
    $key = hash('sha256', $token);
    $kept = SignupCompletion::made((string) Str::ulid(), (int) $made->user, (string) $made->stamp, (int) $made->at);
    SignupStore::repository()->put('signup:completed:'.$key, $kept->toArray(), now()->addHours(24));
    // another press of the same sign-up forgot the lapsed result and finished first
    DB::listen(function (QueryExecuted $query) use ($made, $key): void {
        if (str_contains($query->sql, 'pg_try_advisory_xact_lock')) {
            SignupStore::repository()->put('signup:completed:'.$key, $made->toArray(), now()->addHours(24));
        }
    });

    $again = spComplete($token);

    expect($again->ok())->toBeTrue()
        ->and($again->customer)->toBe($made->customer)
        ->and(SignupStore::repository()->get('signup:completed:'.$key))->toBe($made->toArray())
        ->and(User::query()->count())->toBe(1);
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
});

it('reports a website found closed by a run after it was reported ready as failed, not ready', function (): void {
    Queue::fake();
    $result = spComplete(spProved());
    $customer = (string) $result->customer;
    $job = spJob($customer);
    spRun($job);
    expect(spProgress($customer)['state'] ?? null)->toBe(SignupProgress::READY);
    // staff closed it meanwhile
    $siteId = (int) Site::query()->where('tenant_id', Tenant::query()->where('ulid', $customer)->value('id'))->value('id');
    DB::connection('pgsql_admin')->table('sites')->where('id', $siteId)->update(['status' => 'paused']);

    spRun($job);

    expect(spProgress($customer))->toMatchArray(['state' => SignupProgress::FAILED, 'reason' => 'paused']);
});

it('answers busy, and keeps the result, while the press that kept it is still inside its transaction past its claim', function (): void {
    Queue::fake();
    $token = spProved();
    $key = hash('sha256', $token);
    $kept = SignupCompletion::made((string) Str::ulid(), 999_999_999, 'stamp', now()->getTimestamp());
    // a press wrote its result and still holds its transaction open, past its one-minute claim
    SignupStore::repository()->put('signup:completed:'.$key, $kept->toArray(), now()->addHours(24));
    config(['database.connections.signup_other' => config('database.connections.'.config('database.default'))]);
    $other = DB::connection('signup_other');
    $other->beginTransaction();
    $other->select("select pg_advisory_xact_lock(hashtext('signup-complete'), hashtext(?))", [$key]);

    try {
        expect(spComplete($token)->refusal)->toBe(SignupCompletion::BUSY)
            ->and(SignupStore::repository()->get('signup:completed:'.$key))->toBe($kept->toArray())
            ->and(User::query()->count())->toBe(0);
    } finally {
        $other->rollBack();
        DB::purge('signup_other');
    }

    // that press is gone without a commit: the next press finishes the sign-up
    $result = spComplete($token);
    expect($result->ok())->toBeTrue()
        ->and($result->customer)->not->toBe($kept->customer)
        ->and(User::query()->count())->toBe(1);
});
