<?php

/*
 * Shared by the sign-up provisioner tests (SignupProvisionerTest, SignupWebsiteRoutesTest): a proved
 * sign-up, the free trial plan, and readers of the queued job and its progress.
 */

use App\Modules\Signup\Actions\CompleteSignup;
use App\Modules\Signup\Data\SignupCompletion;
use App\Modules\Signup\Data\SignupWebsite;
use App\Modules\Signup\Jobs\ProvisionSignupWebsite;
use App\Modules\Signup\Notifications\SignupCodeNotification;
use App\Modules\Signup\Support\PendingSignup;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupProgress;
use App\Modules\Signup\Support\SignupStore;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\PlanFeature;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

const SP_PASSWORD = 'mot cau de nho 2026';

const SP_IP = '203.0.113.9';

/** The state every provisioner test starts from. */
function spSetUp(): void
{
    Cache::flush();
    Notification::fake();
    fakePwnedVerifier();
    config([
        'signup.enabled' => true,
        'signup.store' => null,
        'signup.per_ip_per_hour' => 100,
        'signup.mails_per_ip_per_hour' => 100,
        'signup.terms_version' => '2026-12',
        'billing.trial_claim_keys' => [
            'current' => ['version' => 1, 'key' => 'base64:'.base64_encode(str_repeat('s', 32))],
            'previous' => ['version' => 0, 'key' => ''],
        ],
    ]);
    spReset();
    $GLOBALS['spPlan'] = spFreePlan();
}

function spReset(): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate trial_claims, trial_claim_keys, tenant_history, audit_logs restart identity cascade');
    $admin->statement('truncate users restart identity cascade');
    seedTenancy();
    deleteAllPlans();
    truncateRbac();
}

/** The free trial plan on sale, one website per customer. */
function spFreePlan(): int
{
    $plan = Plan::query()->create(['key' => 'sp-free', 'name' => 'Dùng thử', 'is_active' => true, 'sort_order' => 1, 'is_free' => true]);
    PlanFeature::query()->create(['plan_id' => $plan->id, 'feature_key' => 'sites.max', 'value' => 1]);

    return (int) $plan->id;
}

function spEmail(): string
{
    return 'an'.strtolower(Str::random(8)).'@cokhitanphat.vn';
}

/** A sign-up whose code was proved (step 2 done): its token. */
function spProved(?string $email = null): string
{
    $email ??= spEmail();
    $signups = app(PendingSignups::class);
    $token = $signups->start(
        name: 'Nguyễn Văn An', email: $email, phone: '0901 234 567', password: SP_PASSWORD, plan: null, cycle: null,
        termsVersion: '2026-12', marketingOptIn: true, ip: SP_IP,
    );
    expect($token)->toBeString();
    assert(is_string($token));
    expect($signups->sendCode($token, SP_IP))->toBeNull();

    $code = null;
    Notification::assertSentOnDemand(SignupCodeNotification::class, function (SignupCodeNotification $mail, array $channels, object $notifiable) use (&$code, $email): bool {
        if (($notifiable->routes['mail'] ?? null) === $email) {
            $code = (fn (): string => $this->code)->call($mail);
        }

        return true;
    });
    expect($signups->verify($token, (string) $code))->toBeInstanceOf(PendingSignup::class);

    return $token;
}

function spWebsite(string $slug = 'tanphat'): SignupWebsite
{
    return new SignupWebsite(name: 'Cơ khí Tân Phát', slug: $slug, siteType: 'corporate');
}

function spComplete(string $token, string $slug = 'tanphat', string $ip = SP_IP): SignupCompletion
{
    return app(CompleteSignup::class)->handle($token, spWebsite($slug), $ip);
}

/** The queued website job of $customer (Queue::fake()). */
function spJob(string $customer): ProvisionSignupWebsite
{
    $job = Queue::pushed(ProvisionSignupWebsite::class, fn (ProvisionSignupWebsite $job): bool => $job->customer === $customer)->last();
    expect($job)->toBeInstanceOf(ProvisionSignupWebsite::class);
    assert($job instanceof ProvisionSignupWebsite);

    return $job;
}

function spRun(ProvisionSignupWebsite $job): void
{
    app()->call([$job, 'handle']);
}

/** @return array{state: string, reason: string|null, site: string|null, hostname: string|null}|null */
function spProgress(string $customer): ?array
{
    $record = app(SignupProgress::class)->get($customer);

    return $record === null ? null : array_intersect_key($record, array_flip(['state', 'reason', 'site', 'hostname']));
}

/**
 * The record of a run that made its website and then failed (a judgement that threw on every try, say):
 * written as such, since SignupProgress never turns a ready record into a failed one.
 */
function spFailedAfterRun(string $customer, string $reason): void
{
    $record = app(SignupProgress::class)->get($customer);
    expect($record)->not->toBeNull();
    SignupStore::repository()->put('signup:progress:'.$customer, array_replace((array) $record, [
        'state' => SignupProgress::FAILED, 'reason' => $reason, 'at' => now()->getTimestamp(),
    ]), now()->addHours(24));
}
