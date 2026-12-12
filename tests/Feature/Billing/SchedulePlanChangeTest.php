<?php

use App\Modules\Billing\Actions\ChangeSitePlan;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Actions\SchedulePlanChange;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\HeldPeriod;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * A website's running plan set to change from its next period (SchedulePlanChange): a smaller ready plan,
 * fewer features of the custom plan, the other cycle, or the change dropped; no money now, nothing of the
 * running plan or the website moves; what the renewal run will read (HeldPeriod::forNextPeriod) is what
 * was asked. Staff set it by hand with a reason. Run with the tenant assertion strict, on the starting
 * catalog with lpk, biz and ind open, a bank account and the customer's invoice details.
 */

const NXP_SITE = 'SITEA000000000000000000001';

const NXP_RETURN = 'https://a.test/admin/thanh-toan';

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    nxpReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->whereIn('key', ['lpk', 'biz', 'ind'])->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
});

afterEach(function (): void {
    nxpReset();
});

function nxpReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function nxpStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function nxpItem(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

/** Website 1's ready plan $code running $cycle, in a period of 30 days with 20 left; its id. */
function nxpRunning(string $code, string $cycle = 'monthly'): int
{
    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => nxpItem($code), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => $cycle, 'status' => 'active',
        'price_id' => (int) DB::table('billing_item_prices')->where('item_id', nxpItem($code))->whereRaw('effective_from <= clock_timestamp()')
            ->orderByDesc('effective_from')->orderByDesc('id')->value('id'),
        'current_period_start' => DB::raw("now() - interval '10 days'"), 'current_period_end' => DB::raw("now() + interval '20 days'"),
    ]);
}

/** Website 1 on the custom plan of $features, bought and paid now; its subscription id. */
function nxpBuyCustom(User $staff, array $features): int
{
    $opened = app(OpenCheckout::class)->composition($staff, NXP_SITE, $features, null, 'monthly', NXP_RETURN);
    expect(app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTNXP'.Str::upper(Str::random(6)))->result)
        ->toBe(ConfirmedPayment::APPLIED);

    return (int) DB::table('subscriptions')->where('site_id', 1)->value('id');
}

/** @return array{item: int, price: int|null, cycle: string, next_item: int|null, next_cycle: string|null} */
function nxpSub(int $id): array
{
    $s = DB::table('subscriptions')->where('id', $id)->first(['item_id', 'price_id', 'cycle', 'next_item_id', 'next_cycle']);

    return ['item' => (int) $s->item_id, 'price' => $s->price_id === null ? null : (int) $s->price_id, 'cycle' => $s->cycle,
        'next_item' => $s->next_item_id === null ? null : (int) $s->next_item_id, 'next_cycle' => $s->next_cycle];
}

/** @return list<string> subscription $id's sets as state:reason, in id order */
function nxpSets(int $id): array
{
    return DB::table('subscription_item_sets')->where('subscription_id', $id)->orderBy('id')->get(['state', 'reason'])
        ->map(fn (object $s): string => $s->state.':'.$s->reason)->all();
}

function nxpRefusal(Closure $run): ?CheckoutRefused
{
    try {
        $run();
    } catch (CheckoutRefused $e) {
        return $e;
    }

    return null;
}

/** @return list<array<string, mixed>> the Audit lines of next-period changes, oldest first (jsonb keeps no key order) */
function nxpAudits(): array
{
    return DB::table('audit_logs')->where('action', 'billing.subscription.next_set')->orderBy('id')->pluck('meta')
        ->map(fn (string $m): array => json_decode($m, true))->all();
}

/** @return array<string, mixed> what website 1 is given now */
function nxpGiven(): array
{
    return app(Tenancy::class)->enter(1, fn (): array => SiteFeature::query()->orderBy('feature_key')->pluck('value', 'feature_key')->all());
}

it('moves a ready plan down from the next period, with no money now, as the renewal run will read it', function (): void {
    $staff = nxpStaff();
    $sub = nxpRunning('plan.biz');
    $before = nxpSub($sub);

    $next = app(SchedulePlanChange::class)->plan($staff, NXP_SITE, 'plan.lpk');

    expect($next)->toBeInstanceOf(HeldPeriod::class)
        ->and([$next->itemId, $next->cycle, $next->setId, $next->totals['net']])->toBe([nxpItem('plan.lpk'), 'monthly', null, 129_000])
        ->and(HeldPeriod::forNextPeriod($sub)->itemId)->toBe(nxpItem('plan.lpk'))
        ->and(nxpSub($sub))->toBe(array_merge($before, ['next_item' => nxpItem('plan.lpk'), 'next_cycle' => null]))
        ->and(DB::table('billing_checkouts')->count())->toBe(0)
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBeNull()
        ->and(nxpAudits())->toHaveCount(1)
        ->and(nxpAudits()[0])->toMatchArray([
            'from' => ['item' => nxpItem('plan.biz'), 'cycle' => 'monthly'], 'next' => ['item' => nxpItem('plan.lpk'), 'cycle' => 'monthly', 'set' => null],
            'replaced' => null, 'reason' => null,
        ]);
});

it('changes the cycle from the next period both ways, and a smaller plan at the other cycle', function (): void {
    $staff = nxpStaff();
    $sub = nxpRunning('plan.biz');
    $schedule = app(SchedulePlanChange::class);

    $yearly = $schedule->plan($staff, NXP_SITE, 'plan.biz', 'yearly');
    $sameAgain = nxpSub($sub);
    $smallerYearly = $schedule->plan($staff, NXP_SITE, 'plan.lpk', 'yearly');
    $back = $schedule->plan($staff, NXP_SITE, 'plan.biz', 'monthly');

    expect([$yearly->itemId, $yearly->cycle, $yearly->totals['net']])->toBe([nxpItem('plan.biz'), 'yearly', 2_990_000])
        ->and([$sameAgain['next_item'], $sameAgain['next_cycle']])->toBe([null, 'yearly'])
        ->and([$smallerYearly->itemId, $smallerYearly->cycle, $smallerYearly->totals['net']])->toBe([nxpItem('plan.lpk'), 'yearly', 1_290_000])
        ->and([$back->itemId, $back->cycle])->toBe([nxpItem('plan.biz'), 'monthly'])
        ->and(nxpSub($sub))->toMatchArray(['cycle' => 'monthly', 'next_item' => null, 'next_cycle' => null])
        ->and(array_column(nxpAudits(), 'replaced'))->toEqual([
            null, ['item' => null, 'cycle' => 'yearly', 'set' => null], ['item' => nxpItem('plan.lpk'), 'cycle' => 'yearly', 'set' => null],
        ]);
});

it('drops features of the custom plan from the next period as a next set of today\'s quote, the website keeping them now', function (): void {
    $staff = nxpStaff();
    $sub = nxpBuyCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1, 'feature.news' => 1]);
    $given = nxpGiven();
    $quote = app(QuoteSiteComposition::class)->composition(['feature.intro' => 1, 'feature.lang' => 1]);

    $next = app(SchedulePlanChange::class)->composition($staff, NXP_SITE, ['feature.intro' => 1, 'feature.lang' => 1]);

    $set = (int) DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', 'next')->value('id');
    $lines = DB::table('subscription_items')->where('set_id', $set)->orderBy('feature_item_id')->get(['feature_item_id', 'price_id', 'net_vnd'])
        ->map(fn (object $l): array => [(int) $l->feature_item_id, (int) $l->price_id, (int) $l->net_vnd])->all();
    $quoted = collect($quote->lines)->sortBy('itemId')->map(fn ($l): array => [$l->itemId, $l->priceId, $l->line->netVnd])->values()->all();
    expect(nxpSets($sub))->toBe(['current:new', 'next:downgrade'])
        ->and($lines)->toBe($quoted)
        ->and(nxpSub($sub))->toMatchArray(['item' => nxpItem('plan.custom'), 'next_item' => nxpItem('plan.custom'), 'next_cycle' => null])
        ->and([$next->setId, $next->totals['net']])->toBe([$set, $quote->totals['net']])
        ->and(nxpGiven())->toBe($given)
        ->and(fn () => app(SchedulePlanChange::class)->plan($staff, NXP_SITE, 'plan.custom', 'yearly'))->toThrow(QuoteRefused::class)
        ->and(nxpAudits()[0]['next'])->toEqual(['item' => nxpItem('plan.custom'), 'cycle' => 'monthly', 'set' => $set]);
});

it('replaces a waiting change with a later one, and drops it on cancel, which changes nothing when none waits', function (): void {
    $staff = nxpStaff();
    $sub = nxpBuyCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1, 'feature.news' => 1]);
    $current = (int) DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', 'current')->value('id');
    $schedule = app(SchedulePlanChange::class);

    $schedule->composition($staff, NXP_SITE, ['feature.intro' => 1, 'feature.lang' => 1]);
    $first = (int) DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', 'next')->value('id');
    $later = $schedule->composition($staff, NXP_SITE, ['feature.intro' => 1, 'feature.news' => 1]);
    $second = (int) DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', 'next')->value('id');
    $setsBetween = nxpSets($sub);
    $lpk = $schedule->plan($staff, NXP_SITE, 'plan.lpk');
    $subBetween = nxpSub($sub);
    $kept = $schedule->cancel($staff, NXP_SITE);
    $again = $schedule->cancel($staff, NXP_SITE);

    expect($setsBetween)->toBe(['current:new', 'retired:downgrade', 'next:downgrade'])
        ->and($later->lines)->toHaveCount(2)
        ->and($lpk->itemId)->toBe(nxpItem('plan.lpk'))
        ->and([$subBetween['next_item'], $subBetween['next_cycle']])->toBe([nxpItem('plan.lpk'), null])
        ->and(nxpSets($sub))->toBe(['current:new', 'retired:downgrade', 'retired:downgrade'])
        ->and(nxpSub($sub))->toMatchArray(['next_item' => null, 'next_cycle' => null])
        ->and([$kept->itemId, $kept->setId, $again->setId])->toBe([nxpItem('plan.custom'), $current, $current])
        ->and(array_column(nxpAudits(), 'replaced'))->toEqual([
            null,
            ['item' => nxpItem('plan.custom'), 'cycle' => null, 'set' => $first],
            ['item' => nxpItem('plan.custom'), 'cycle' => null, 'set' => $second],
            ['item' => nxpItem('plan.lpk'), 'cycle' => null, 'set' => null],
        ]);
});

it('refuses what is not smaller, and a smaller plan while a commitment runs past the period, in plain words, writing nothing', function (): void {
    $staff = nxpStaff();
    $schedule = app(SchedulePlanChange::class);
    $none = nxpRefusal(fn () => $schedule->plan($staff, NXP_SITE, 'plan.lpk'));
    $sub = nxpBuyCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1]);

    $more = nxpRefusal(fn () => $schedule->composition($staff, NXP_SITE, ['feature.intro' => 1, 'feature.lang' => 1, 'feature.news' => 1]));
    $swap = nxpRefusal(fn () => $schedule->composition($staff, NXP_SITE, ['feature.intro' => 1, 'feature.news' => 1]));
    $same = nxpRefusal(fn () => $schedule->composition($staff, NXP_SITE, ['feature.intro' => 1, 'feature.lang' => 1]));
    $bigger = nxpRefusal(fn () => $schedule->plan($staff, NXP_SITE, 'plan.ind'));
    DB::table('subscriptions')->where('id', $sub)->update(['commitment_months' => 12, 'commitment_ends_at' => DB::raw("now() + interval '11 months'")]);
    $committed = nxpRefusal(fn () => $schedule->plan($staff, NXP_SITE, 'plan.lpk'));

    expect($none?->reason)->toBe(CheckoutRefused::PLAN_NOT_RUNNING)
        ->and($more?->reason)->toBe(CheckoutRefused::NOT_A_DOWNGRADE)
        ->and($more?->text())->toBe(__('billing.refusal.not_a_downgrade'))
        ->and($swap?->reason)->toBe(CheckoutRefused::NOT_A_DOWNGRADE)
        ->and($same?->reason)->toBe(CheckoutRefused::NOT_A_DOWNGRADE)
        ->and($bigger?->reason)->toBe(CheckoutRefused::NOT_A_DOWNGRADE)
        ->and($committed?->reason)->toBe(CheckoutRefused::COMMITTED)
        ->and($committed?->text())->toBe(__('billing.refusal.committed'))
        ->and(nxpSets($sub))->toBe(['current:new'])
        ->and(nxpSub($sub))->toMatchArray(['next_item' => null, 'next_cycle' => null])
        ->and(nxpAudits())->toBe([]);
});

it('changes only the cycle while a commitment runs, and refuses a cycle the catalog does not sell', function (): void {
    $staff = nxpStaff();
    $sub = nxpRunning('plan.biz', 'yearly');
    DB::table('subscriptions')->where('id', $sub)->update(['commitment_months' => 12, 'commitment_ends_at' => DB::raw("now() + interval '11 months'")]);
    $schedule = app(SchedulePlanChange::class);

    $monthly = $schedule->plan($staff, NXP_SITE, 'plan.biz', 'monthly');
    DB::table('subscriptions')->where('id', $sub)->update(['commitment_months' => null, 'commitment_ends_at' => null]);
    // lpk sold monthly only from now on
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
        'item_id' => nxpItem('plan.lpk'), 'effective_from' => DB::raw('now()'), 'price_vnd' => 129_000, 'yearly_months' => null, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
    ]);
    CatalogSettings::bumpVersion();

    expect([$monthly->cycle, $monthly->totals['net']])->toBe(['monthly', 299_000])
        ->and(fn () => $schedule->plan($staff, NXP_SITE, 'plan.lpk', 'yearly'))->toThrow(QuoteRefused::class)
        ->and(nxpSub($sub))->toMatchArray(['next_item' => null, 'next_cycle' => 'monthly']);
});

it('keeps a downgrade waiting while an upgrade waits for payment, and drops it once the upgrade is paid', function (): void {
    $staff = nxpStaff();
    $sub = nxpRunning('plan.biz');
    $upgrade = app(ChangeSitePlan::class)->plan($staff, NXP_SITE, 'plan.ind', NXP_RETURN);

    app(SchedulePlanChange::class)->plan($staff, NXP_SITE, 'plan.lpk', 'yearly');
    $waiting = nxpSub($sub);
    $paid = app(ConfirmPayment::class)->handle($staff, $upgrade->ulid, $upgrade->amountVnd, 'FTNXPUP1');

    $meta = json_decode(DB::table('audit_logs')->where('action', 'billing.subscription.changed')->value('meta'), true);
    expect([$waiting['next_item'], $waiting['next_cycle']])->toBe([nxpItem('plan.lpk'), 'yearly'])
        ->and($paid->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(nxpSub($sub))->toMatchArray(['item' => nxpItem('plan.ind'), 'next_item' => null, 'next_cycle' => null])
        ->and($meta['dropped_next'])->toBe(['item' => nxpItem('plan.lpk'), 'cycle' => 'yearly']);
});

it('lets staff set the next period by hand, any plan, with a reason in the Audit and the set, never without one', function (): void {
    $staff = nxpStaff();
    $sub = nxpBuyCustom($staff, ['feature.intro' => 1, 'feature.lang' => 1]);
    $schedule = app(SchedulePlanChange::class);

    $blank = nxpRefusal(fn () => $schedule->byHand($staff, NXP_SITE, ['plan' => 'plan.ind'], "  \n "));
    $long = nxpRefusal(fn () => $schedule->byHand($staff, NXP_SITE, ['plan' => 'plan.ind'], str_repeat('a', 501)));
    $more = $schedule->byHand($staff, NXP_SITE, ['features' => ['feature.intro' => 1, 'feature.lang' => 1, 'feature.news' => 1]], ' Khách xin  thêm tin tức từ kỳ sau ');

    expect($blank?->reason)->toBe(CheckoutRefused::REASON_REQUIRED)
        ->and($blank?->text())->toBe(__('billing.refusal.reason_required'))
        ->and($long?->reason)->toBe(CheckoutRefused::REASON_REQUIRED)
        ->and($more->lines)->toHaveCount(3)
        ->and(nxpSets($sub))->toBe(['current:new', 'next:manual'])
        ->and(nxpAudits())->toHaveCount(1)
        ->and(nxpAudits()[0]['reason'])->toBe('Khách xin thêm tin tức từ kỳ sau')
        ->and((int) DB::table('audit_logs')->where('action', 'billing.subscription.next_set')->value('actor_id'))->toBe($staff->id);
});

it('lets a member who may pay set the next period while checkout is switched on, never a stranger, an editor, nor in a support session, and staff only by hand', function (): void {
    nxpRunning('plan.biz');
    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    $owner = blockLibraryUser(1, 'owner');
    $schedule = app(SchedulePlanChange::class);
    $down = fn (User $actor) => $schedule->plan($actor, NXP_SITE, 'plan.lpk');

    expect(fn () => $down(User::factory()->create()))->toThrow(AuthorizationException::class)
        ->and(fn () => $down(blockLibraryUser(1, 'editor')))->toThrow(AuthorizationException::class)
        ->and(fn () => $schedule->cancel(blockLibraryUser(1, 'editor'), NXP_SITE))->toThrow(AuthorizationException::class)
        ->and(fn () => $schedule->byHand($owner, NXP_SITE, ['plan' => 'plan.lpk'], 'Tự đổi'))->toThrow(AuthorizationException::class);

    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($owner);
    $agent = nxpStaff();
    app(SupportSession::class)->start(User::factory()->create(), $owner, 1, 'Hỗ trợ kiểm tra thanh toán', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    expect(fn () => $down($owner))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(fn () => $schedule->byHand($agent, NXP_SITE, ['plan' => 'plan.lpk'], 'Sửa sai'))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(nxpAudits())->toBe([]);

    app(SupportSession::class)->end();
    $next = $down($owner);

    expect($next->itemId)->toBe(nxpItem('plan.lpk'))
        ->and((int) DB::table('audit_logs')->where('action', 'billing.subscription.next_set')->value('actor_id'))->toBe((int) $owner->getKey());
});

it('refuses a change whose waiting change moved between the first read and its lock', function (): void {
    $staff = nxpStaff();
    $sub = nxpRunning('plan.biz');
    $moved = false;
    // another change from the next period lands inside this one's transaction, once its items are locked
    // and before the subscription is read again
    DB::listen(function ($query) use ($sub, &$moved): void {
        if (! $moved && str_contains($query->sql, 'from billing_items where id in') && str_contains($query->sql, 'FOR KEY SHARE')) {
            $moved = true;
            DB::table('subscriptions')->where('id', $sub)->update(['next_cycle' => 'yearly']);
        }
    });

    $refused = nxpRefusal(fn () => app(SchedulePlanChange::class)->plan($staff, NXP_SITE, 'plan.lpk'));

    expect($moved)->toBeTrue()
        ->and($refused?->reason)->toBe(CheckoutRefused::PLAN_CHANGED)
        ->and(nxpSub($sub))->toMatchArray(['next_item' => null, 'next_cycle' => null])
        ->and(nxpAudits())->toBe([]);
});
