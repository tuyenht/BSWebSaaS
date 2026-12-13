<?php

use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Identity\Models\User;
use App\Modules\Signup\Actions\CompleteSignup;
use App\Modules\Signup\Actions\RetrySignupWebsite;
use App\Modules\Signup\Data\SignupCompletion;
use App\Modules\Signup\Jobs\ProvisionSignupWebsite;
use App\Modules\Signup\Notifications\WebsiteReadyNotification;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupProgress;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
    spRun($job);
    expect($seen)->toBe(SignupProgress::RUNNING)
        ->and(spProgress($customer)['state'] ?? null)->toBe(SignupProgress::READY);

    // a run that failed every try
    $job->failed(new RuntimeException('down'));
    expect(spProgress($customer))->toMatchArray(['state' => SignupProgress::FAILED, 'reason' => 'error']);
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

    $progress->failed($customer, 'error');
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
