<?php

use App\Modules\Admin\Support\Sites\SiteWizard;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Billing\Actions\ResumeIdleSite;
use App\Modules\Billing\Actions\SuspendSite;
use App\Modules\Billing\Support\ResumeOutcome;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Exceptions\SiteLimitReachedException;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\PlanFeature;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/*
 * Free-site farming (customer sign-up, F2 + G):
 *  - the website limit (`sites.max`) counts every website but one paid up or waiting for its first
 *    payment (one past due counts), wherever it is read;
 *  - a website whose first plan was never paid falls back onto the free trial only while the customer has
 *    room for it (its other open trial websites under `sites.max`) and its owner's trial claim is free or
 *    already its own; otherwise it is paused (audited) — never a second trial. The claim is recorded then,
 *    in the same transaction;
 *  - the owner signing in reopens a paused trial only under the same rule.
 * Customer T1 (id 1) holds websites A (1) and B (2).
 */

const FG_SITE_A = 'SITEA000000000000000000001';

beforeEach(function (): void {
    fgReset();
    (new BillingCatalogSeeder)->run();
    fgKey();
});

afterEach(function (): void {
    fgReset();
});

function fgReset(): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_checkouts, subscriptions, billing_discount_groups, tenant_history, audit_logs, trial_claims, trial_claim_keys restart identity cascade');
    $admin->statement('truncate users restart identity cascade');
    seedTenancy();
    deleteAllPlans();
}

/** Sets the trial-claim key ('' leaves it unset). */
function fgKey(string $key = 'base64:'.'YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE='): void
{
    config(['billing.trial_claim_keys' => ['current' => ['version' => 1, 'key' => $key], 'previous' => ['version' => 0, 'key' => '']]]);
}

/** Puts customer T1 on a new plan (free or not), granting sites.max = $max when given; the plan's id. */
function fgPlan(bool $free = true, ?int $max = null): int
{
    $plan = Plan::query()->create([
        'key' => 'fg-'.strtolower((string) Str::ulid()), 'name' => $free ? 'Dùng thử' : 'Doanh nghiệp', 'is_active' => true, 'sort_order' => 1, 'is_free' => $free,
    ]);
    if ($max !== null) {
        PlanFeature::query()->create(['plan_id' => $plan->id, 'feature_key' => 'sites.max', 'value' => $max]);
    }
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $plan->id]);

    return (int) $plan->id;
}

/** The owner of customer T1: a new account with $email. */
function fgOwner(string $email = 'an@example.com', bool $verified = true): User
{
    $user = $verified ? User::factory()->create(['email' => $email]) : User::factory()->unverified()->create(['email' => $email]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => $user->id]);

    return $user;
}

function fgItem(string $code = 'plan.biz'): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

/** The id of plan.biz's price in force. */
function fgPriceNow(): int
{
    return (int) DB::table('billing_item_prices')->where('item_id', fgItem())->whereRaw('effective_from <= clock_timestamp()')
        ->orderByDesc('effective_from')->value('id');
}

/** A plan subscription of website $site in $status (pending ones made 20 days ago, past their time); its id. */
function fgSubscription(int $site, string $status = 'pending'): int
{
    $running = in_array($status, ['active', 'past_due'], true);

    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => $site, 'item_id' => fgItem(), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'status' => $status, 'created_at' => now()->subDays(20), 'price_id' => fgPriceNow(),
        'current_period_start' => $running ? now()->subDays(10) : null, 'current_period_end' => $running ? now()->addDays(20) : null,
    ]);
}

/** Website B handed to a second customer (T2), with no plan of its own: a claim made for it is another customer's. */
function fgSiteBElsewhere(): void
{
    $admin = DB::connection('pgsql_admin');
    $customer = (int) $admin->table('tenants')->insertGetId([
        'ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin->table('sites')->where('id', 2)->update(['tenant_id' => $customer]);
}

function fgSite(int $site, array $values): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', $site)->update($values);
}

/** @return array<int, string> website id => status */
function fgStatuses(): array
{
    return DB::connection('pgsql_admin')->table('sites')->orderBy('id')->pluck('status', 'id')->all();
}

/** A verified claim of $email for website $site, as the sign-up records one. */
function fgClaim(string $email, ?int $site): bool
{
    return DB::transaction(fn (): bool => app(TrialClaims::class)->claim(TrialClaimKind::Email, $email, $site, true));
}

/** @return list<array{kind: string, site: int|null, verified: bool}> */
function fgClaims(): array
{
    return DB::connection('pgsql_admin')->table('trial_claims')->orderBy('id')->get(['kind', 'site_id', 'verified'])
        ->map(fn (object $r): array => ['kind' => $r->kind, 'site' => $r->site_id === null ? null : (int) $r->site_id, 'verified' => (bool) $r->verified])->all();
}

/** @return array<string, mixed> the meta of the one audit line $action */
function fgAudit(string $action): array
{
    return AuditLog::query()->where('action', $action)->sole()->meta ?? [];
}

function fgExpire(): int
{
    return app(ExpireBilling::class)->pendingSubscriptions();
}

// ── an unpaid first plan falling back onto the trial ───────────────────────────────────────────────

it('lets an unpaid website fall back onto the trial when the customer has room, and records its owner\'s claim with it', function (): void {
    fgPlan();
    fgOwner();
    fgSubscription(2, 'active');                                                 // B pays: not a trial
    $sub = fgSubscription(1);

    expect(fgExpire())->toBe(1)
        ->and(DB::table('subscriptions')->where('id', $sub)->value('status'))->toBe('expired')
        ->and(fgStatuses())->toBe([1 => 'active', 2 => 'active'])
        ->and(fgClaims())->toBe([['kind' => 'email', 'site' => 1, 'verified' => true]])
        ->and(app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'AN@example.com'))->toBeTrue()
        ->and(fgAudit('billing.subscription.expired'))->toMatchArray(['trial' => 'open', 'claim' => 'recorded'])
        ->and(AuditLog::query()->where('action', 'billing.site.paused_unpaid')->exists())->toBeFalse();
});

it('pauses an unpaid website instead of a second trial when the customer already has its trial website, audited', function (): void {
    Event::fake([PublicSiteChanged::class]);
    fgPlan();
    fgOwner();
    $sub = fgSubscription(1);

    expect(fgExpire())->toBe(1)
        ->and(fgStatuses())->toBe([1 => 'paused', 2 => 'active'])
        ->and(fgClaims())->toBe([]);                                              // a paused website starts no trial

    $row = AuditLog::query()->where('action', 'billing.site.paused_unpaid')->sole();
    expect((int) $row->site_id)->toBe(1)
        ->and($row->actor_label)->toBe('system')
        ->and($row->meta)->toMatchArray(['reason' => 'over_limit', 'subscription' => DB::table('subscriptions')->where('id', $sub)->value('ulid')])
        ->and(fgAudit('billing.subscription.expired'))->toMatchArray(['trial' => 'over_limit']);
    Event::assertDispatched(PublicSiteChanged::class, fn (PublicSiteChanged $e): bool => $e->siteId === 1);
});

it('pauses an unpaid website whose owner\'s trial went to another customer\'s website', function (): void {
    fgPlan();
    fgOwner('an.nguyen+shop@gmail.com');
    fgSiteBElsewhere();
    expect(fgClaim('annguyen@gmail.com', 2))->toBeTrue();                          // the same person, as normalised
    fgSubscription(1);

    fgExpire();

    expect(fgStatuses())->toBe([1 => 'paused', 2 => 'active'])
        ->and(fgAudit('billing.site.paused_unpaid'))->toMatchArray(['reason' => 'claimed'])
        ->and(fgClaims())->toBe([['kind' => 'email', 'site' => 2, 'verified' => true]]);
});

/*
 * The claim's contract with whoever writes it (the sign-up): a claim is written with the id of the trial
 * website it was made for, in the transaction that makes that website; a claim of one customer's website
 * (in the trash or not) is that customer's, and its other websites are held to the limit alone. A claim
 * with no website (site_id NULL: never written so; its website row deleted) cannot be told apart from
 * another customer's and refuses the trial.
 */
it('lets the claim of another website of the same customer go on, in the trash too: the limit alone holds', function (bool $trashed): void {
    fgPlan();
    fgOwner();
    fgSubscription(2, 'active');
    fgClaim('an@example.com', 2);
    if ($trashed) {
        fgSite(2, ['deleted_at' => now()]);
    }
    fgSubscription(1);

    fgExpire();

    expect(fgStatuses()[1])->toBe('active')
        ->and(fgClaims())->toBe([['kind' => 'email', 'site' => 2, 'verified' => true]])
        ->and(fgAudit('billing.subscription.expired'))->toMatchArray(['trial' => 'open', 'claim' => 'held']);
})->with(['kept' => false, 'in the trash' => true]);

it('refuses the trial for a claim that names no website, as for another customer\'s', function (): void {
    fgPlan();
    fgOwner();
    fgSubscription(2, 'active');
    fgClaim('an@example.com', null);
    fgSubscription(1);

    fgExpire();

    expect(fgStatuses()[1])->toBe('paused')
        ->and(fgAudit('billing.site.paused_unpaid'))->toMatchArray(['reason' => 'claimed']);
});

it('keeps open a website that holds its owner\'s claim itself, writing nothing more', function (): void {
    fgPlan();
    fgOwner();
    fgSubscription(2, 'active');
    fgClaim('an@example.com', 1);
    fgSubscription(1);

    fgExpire();

    expect(fgStatuses())->toBe([1 => 'active', 2 => 'active'])
        ->and(fgClaims())->toBe([['kind' => 'email', 'site' => 1, 'verified' => true]])
        ->and(fgAudit('billing.subscription.expired'))->toMatchArray(['trial' => 'open', 'claim' => 'held']);
});

it('counts neither a paused nor a trashed website as the customer\'s open trial', function (string $other): void {
    fgPlan();
    fgOwner();
    fgSite(2, $other === 'paused' ? ['status' => 'paused'] : ['deleted_at' => now()]);
    fgSubscription(1);

    fgExpire();

    expect(fgStatuses()[1])->toBe('active')
        ->and(fgClaims())->toBe([['kind' => 'email', 'site' => 1, 'verified' => true]]);
})->with(['paused', 'trashed']);

it('lets an unpaid website fall back while the plan allows more trial websites', function (): void {
    fgPlan(max: 2);
    fgOwner();
    fgSubscription(1);

    fgExpire();

    expect(fgStatuses())->toBe([1 => 'active', 2 => 'active']);
});

it('judges only a fall back onto the free plan: a paid or no customer plan is no trial', function (?bool $free): void {
    if ($free === false) {
        fgPlan(false);
    }
    fgOwner();
    fgSubscription(1);

    fgExpire();

    expect(fgStatuses())->toBe([1 => 'active', 2 => 'active'])
        ->and(fgClaims())->toBe([])
        ->and(fgAudit('billing.subscription.expired'))->toMatchArray(['trial' => null]);
})->with(['a paid customer plan' => false, 'no plan' => null]);

it('gives a trashed website whose plan expired no claim and no pause', function (): void {
    fgPlan();
    fgOwner();
    fgSubscription(2, 'active');
    fgSite(1, ['deleted_at' => now()]);
    fgSubscription(1);

    expect(fgExpire())->toBe(1)
        ->and(fgStatuses()[1])->toBe('active')
        ->and(fgClaims())->toBe([]);
});

it('never pauses a website staff suspended, over the limit or not', function (): void {
    fgPlan();
    fgOwner();
    fgSite(1, ['status' => 'suspended']);
    fgSubscription(1);

    fgExpire();

    expect(fgStatuses())->toBe([1 => 'suspended', 2 => 'active'])
        ->and(AuditLog::query()->where('action', 'billing.site.paused_unpaid')->exists())->toBeFalse();
});

it('judges a website whose plan expired while staff had it suspended once they open it again', function (bool $room): void {
    fgPlan();
    fgOwner();
    $staff = User::factory()->create();
    fgSubscription(1);
    if ($room) {
        fgSubscription(2, 'active');
    }
    app(SuspendSite::class)->suspend(1, $staff, 'Quá hạn');
    expect(fgExpire())->toBe(1)->and(fgStatuses()[1])->toBe('suspended')->and(fgClaims())->toBe([]);

    $answer = app(SuspendSite::class)->open(1, $staff, 'Khách gọi');
    expect($room ? is_string($answer) : $answer)->toBe($room ? true : ResumeOutcome::OverLimit)
        ->and(fgStatuses()[1])->toBe($room ? 'active' : 'suspended')
        ->and(fgClaims())->toBe($room ? [['kind' => 'email', 'site' => 1, 'verified' => true]] : []);
})->with(['another trial open' => false, 'room' => true]);

it('claims for no one when the customer has no owner, and still holds the limit', function (bool $room): void {
    fgPlan();
    if ($room) {
        fgSubscription(2, 'active');
    }
    fgSubscription(1);

    fgExpire();

    expect(fgStatuses()[1])->toBe($room ? 'active' : 'paused')
        ->and(fgClaims())->toBe([])
        ->and(fgAudit('billing.subscription.expired'))->toMatchArray($room ? ['trial' => 'open', 'claim' => 'no_owner'] : ['trial' => 'over_limit']);
})->with(['room' => true, 'no room' => false]);

it('without a claim key, falls back on the limit alone while no claim is stored, and pauses once claims exist it cannot read', function (): void {
    fgPlan();
    fgOwner();
    fgSubscription(2, 'active');
    fgSubscription(1);
    fgKey('');

    fgExpire();
    expect(fgStatuses()[1])->toBe('active')
        ->and(fgClaims())->toBe([])
        ->and(fgAudit('billing.subscription.expired'))->toMatchArray(['trial' => 'open', 'claim' => 'no_key']);

    // a claim stored under a key that is no longer set: it cannot be compared, so the website pauses
    fgKey();
    fgClaim('someone@example.com', null);
    fgKey('');
    fgSubscription(1);                                                           // a second first plan, never paid either
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');

    fgExpire();
    expect(fgStatuses()[1])->toBe('paused')
        ->and(fgAudit('billing.site.paused_unpaid'))->toMatchArray(['reason' => 'unchecked']);
});

it('writes an unverified owner\'s claim unverified, but still pauses for a verified claim of the same email at another customer', function (): void {
    fgPlan();
    fgOwner('an@example.com', verified: false);
    fgSubscription(2, 'active');
    fgSubscription(1);

    fgExpire();
    expect(fgStatuses()[1])->toBe('active')
        ->and(fgClaims())->toBe([['kind' => 'email', 'site' => 1, 'verified' => false]]);

    // the same email proven since for a website of another customer: website A's next lapse is a second trial
    fgSiteBElsewhere();
    fgClaim('an@example.com', 2);
    fgSubscription(1);

    fgExpire();
    expect(fgStatuses()[1])->toBe('paused');
});

it('records the customer\'s phone as an unverified claim beside the email', function (): void {
    fgPlan();
    fgOwner();
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['contact_phone' => '+84901234567']);
    fgSubscription(2, 'active');
    fgSubscription(1);

    fgExpire();

    expect(fgStatuses()[1])->toBe('active')
        ->and(array_map(fn (array $c): string => $c['kind'].':'.($c['verified'] ? 'v' : 'u'), fgClaims()))->toBe(['email:v', 'phone:u']);
});

it('changes nothing on a second pass', function (): void {
    fgPlan();
    fgOwner();
    fgSubscription(1);

    expect(fgExpire())->toBe(1)->and(fgExpire())->toBe(0)
        ->and(AuditLog::query()->where('action', 'billing.site.paused_unpaid')->count())->toBe(1);
});

it('locks the customer (FOR NO KEY UPDATE) before it reads the plan, counts the other websites or claims', function (): void {
    fgPlan();
    fgOwner();
    fgSubscription(2, 'active');
    fgSubscription(1);
    /** @var list<string> $queries */
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = str_replace('"', '', strtolower($query->sql));
    });

    fgExpire();

    $at = fn (Closure $matches): int|false => collect($queries)->search(fn (string $sql): bool => $matches($sql));
    $lock = $at(fn (string $sql): bool => str_contains($sql, 'from tenants') && str_contains($sql, 'for no key update'));
    $count = $at(fn (string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, 'from sites'));
    $claim = $at(fn (string $sql): bool => str_contains($sql, 'insert into trial_claims'));
    $expire = $at(fn (string $sql): bool => str_starts_with($sql, "update subscriptions set status = 'expired'"));

    expect($expire)->toBeInt()
        ->and($lock)->toBeGreaterThan($expire)
        ->and($count)->toBeGreaterThan($lock)
        ->and($claim)->toBeGreaterThan($count);
});

// ── the owner signing in to a paused trial ─────────────────────────────────────────────────────────

it('keeps a paused trial shut at its owner\'s sign-in while another trial of the customer is open', function (): void {
    fgPlan();
    fgOwner();
    fgSite(1, ['status' => 'paused']);

    expect(app(ResumeIdleSite::class)->handle(1))->toBeFalse()
        ->and(fgStatuses())->toBe([1 => 'paused', 2 => 'active'])
        ->and(AuditLog::query()->where('action', ResumeIdleSite::AUDIT)->exists())->toBeFalse();
});

it('reopens a paused trial at sign-in once it is the customer\'s only open trial, recording the owner\'s claim', function (string $other): void {
    fgPlan();
    fgOwner();
    fgSite(1, ['status' => 'paused']);
    match ($other) {
        'paid' => fgSubscription(2, 'active'),
        'paused' => fgSite(2, ['status' => 'paused']),
    };

    expect(app(ResumeIdleSite::class)->handle(1))->toBeTrue()
        ->and(fgStatuses()[1])->toBe('active')
        ->and(fgClaims())->toBe([['kind' => 'email', 'site' => 1, 'verified' => true]]);
})->with(['paid', 'paused']);

it('keeps a paused trial shut at sign-in while the customer\'s other open website only waits for a payment or stopped paying', function (string $status): void {
    fgPlan();
    fgOwner();
    fgSite(1, ['status' => 'paused']);
    fgSubscription(2, $status);

    // an order that is never paid must not free the trial's place: switching the order from one website
    // to the other each time one runs out would keep both open without paying
    expect(app(ResumeIdleSite::class)->handle(1))->toBeFalse()
        ->and(fgStatuses())->toBe([1 => 'paused', 2 => 'active']);
})->with(['pending', 'past_due']);

it('keeps a paused trial shut at sign-in when its owner\'s trial went to another website', function (): void {
    fgPlan();
    fgOwner();
    fgSite(1, ['status' => 'paused']);
    fgSiteBElsewhere();
    fgClaim('an@example.com', 2);

    expect(app(ResumeIdleSite::class)->handle(1))->toBeFalse()
        ->and(fgStatuses()[1])->toBe('paused');
});

it('reopens at sign-in a paused website off the free plan, or paying for its own plan, as before', function (string $case): void {
    $case === 'paid customer plan' ? fgPlan(false) : fgPlan();
    fgOwner();
    fgSite(1, ['status' => 'paused']);
    if ($case !== 'paid customer plan') {
        fgSubscription(1, $case);
    }

    expect(app(ResumeIdleSite::class)->handle(1))->toBeTrue()
        ->and(fgStatuses()[1])->toBe('active')
        ->and(fgClaims())->toBe([]);
})->with(['paid customer plan', 'active', 'past_due']);

it('judges at sign-in a paused trial waiting for its first payment: an unpaid order never reopens it', function (bool $room): void {
    fgPlan();
    fgOwner();
    fgSite(1, ['status' => 'paused']);
    fgSubscription(1);
    if ($room) {
        fgSubscription(2, 'active');
    }

    expect(app(ResumeIdleSite::class)->handle(1))->toBe($room)
        ->and(fgStatuses()[1])->toBe($room ? 'active' : 'paused')
        ->and(fgClaims())->toBe($room ? [['kind' => 'email', 'site' => 1, 'verified' => true]] : []);
})->with(['another trial open' => false, 'room' => true]);

it('locks the customer before it counts the other websites at sign-in', function (): void {
    fgPlan();
    fgOwner();
    fgSite(1, ['status' => 'paused']);
    /** @var list<string> $queries */
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = str_replace('"', '', strtolower($query->sql));
    });

    app(ResumeIdleSite::class)->handle(1);

    $at = fn (Closure $matches): int|false => collect($queries)->search(fn (string $sql): bool => $matches($sql));
    $lock = $at(fn (string $sql): bool => str_contains($sql, 'from tenants') && str_contains($sql, 'for no key update'));
    $count = $at(fn (string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, 'from sites'));
    $reopen = $at(fn (string $sql): bool => str_starts_with($sql, "update sites set status = 'active'"));

    expect($lock)->toBeInt()
        ->and($count)->toBeGreaterThan($lock)
        ->and($reopen)->toBe(false);                                                  // website B is the open trial
});

// ── the website limit counts trial websites only ───────────────────────────────────────────────────

it('counts toward sites.max only the websites not paid up and not waiting for a first payment', function (?string $status, int $counted): void {
    if ($status !== null) {
        fgSubscription(2, $status);
    }

    expect(app(SiteLimit::class)->counted(1))->toBe($counted)
        ->and(app(SiteWizard::class)->usage(Tenant::query()->findOrFail(1))['count'])->toBe($counted);
})->with([
    'no subscription' => [null, 2],
    'pending' => ['pending', 1],
    'active' => ['active', 1],
    // one that stopped paying holds its place until its plan ends: never a free slot beside it
    'past due' => ['past_due', 2],
    'expired' => ['expired', 2],
    'cancelled' => ['cancelled', 2],
]);

it('counts the websites toward sites.max in one query, without reading the subscribed ones first', function (): void {
    fgSubscription(2, 'pending');
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    expect(app(SiteLimit::class)->counted(1))->toBe(1)
        ->and($queries)->toBe(1);
});

it('lets a customer whose other website pays or waits for payment provision a new one, and refuses once that plan expired', function (): void {
    fgSite(2, ['deleted_at' => now()]);
    $sub = fgSubscription(1, 'active');
    $provision = fn (string $host) => app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'T1', siteName: $host, hostname: $host, ownerEmail: 'owner@'.$host, ownerName: 'Owner', ownerPassword: 'a-strong-password', tenantId: 1,
    ));

    expect($provision('c.platform.test')->status)->toBe('active');

    DB::table('subscriptions')->where('id', $sub)->update(['status' => 'expired']);
    expect(fn () => $provision('d.platform.test'))->toThrow(SiteLimitReachedException::class);
});
