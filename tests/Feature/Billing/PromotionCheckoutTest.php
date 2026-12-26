<?php

use App\Modules\Billing\Actions\AddPromotionAccounts;
use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ChangeSitePlan;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\DecidePromotion;
use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\OpenRenewal;
use App\Modules\Billing\Actions\QuoteOrder;
use App\Modules\Billing\Actions\QuotePromotion;
use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\StopPromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\OpenedCheckout;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Billing\Support\PromotionUses;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\CheckoutSession;
use App\Modules\Shared\Contracts\BillingGateway;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/*
 * A promotion's code on a checkout: what it takes off the bill, the use recorded and counted with it, every
 * refusal leaving nothing behind, the use given back when the order is cancelled, and the plan renewing at its
 * full price. The pricing itself is tested without a database in PromotionPricingTest, two orders at the same
 * moment in tests/Concurrency/PromotionOrderRaceTest.
 */

const PCO_SITE = 'SITEA000000000000000000001';

const PCO_RETURN = 'https://a.test/admin/thanh-toan';

const PCO_FEATURES = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1];       // 349 000

beforeEach(function (): void {
    pcoReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Cache::flush();
    (new BillingCatalogSeeder)->run();
    // on sale as the plans' screen puts them: the plan, and its item with it
    DB::connection('pgsql_admin')->table('plans')->whereIn('key', ['lpk', 'biz', 'ind'])->update(['is_active' => true]);
    DB::connection('pgsql_admin')->table('billing_items')->whereIn('code', ['plan.lpk', 'plan.biz', 'plan.ind'])->update(['is_sold' => true]);
    CatalogSettings::bumpVersion();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
    pcoCost('plan.biz', 50_000);
});

afterEach(function (): void {
    pcoReset();
});

function pcoReset(): void
{
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_promotions, audit_logs restart identity cascade');
    deleteAllPlans();
    $admin->statement('truncate billing_discount_groups restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function pcoStaff(string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** What the AI of item $code costs from now on. */
function pcoCost(string $code, int $vnd): void
{
    DB::connection('pgsql_admin')->table('billing_item_costs')->insert([
        'item_id' => DB::table('billing_items')->where('code', $code)->value('id'), 'effective_from' => DB::raw('clock_timestamp()'), 'cost_vnd' => $vnd,
    ]);
}

/** A promotion with code CHAOHE, running since yesterday: 10 % off every plan unless $with says otherwise. */
function pcoPromotion(mixed ...$with): Promotion
{
    $basis = array_key_exists('legalBasis', $with) ? $with['legalBasis'] : 'Căn cứ đã lưu hồ sơ';
    unset($with['legalBasis']);
    $staff = pcoStaff();
    $ulid = app(SavePromotion::class)->handle($staff, null, PromotionTerms::from(...[
        'name' => 'Chào hè', 'startsAt' => now()->subDay(), 'budgetVnd' => 50_000_000, 'code' => 'CHAOHE',
        'benefits' => [['item' => null, 'percent_bp' => 1_000]], ...$with,
    ]), null);
    if (($with['audience'] ?? null) === Promotion::ACCOUNTS) {
        app(AddPromotionAccounts::class)->handle($staff, $ulid, [pcoCustomer()]);
    }
    app(SubmitPromotion::class)->handle($staff, $ulid, pcoRow($ulid)->updated_at);
    if (pcoRow($ulid)->status === Promotion::PENDING) {
        app(DecidePromotion::class)->approve(pcoStaff('super_admin'), $ulid, pcoRow($ulid)->submitted_at ?? now(), $basis);
    }

    return pcoRow($ulid);
}

function pcoRow(string $ulid): Promotion
{
    return Promotion::query()->where('ulid', $ulid)->firstOrFail();
}

/** Another customer, not on any list. */
function pcoCustomer(): string
{
    $ulid = (string) Str::ulid();
    DB::connection('pgsql_admin')->table('tenants')->insert(['ulid' => $ulid, 'name' => 'Khách khác', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);

    return $ulid;
}

function pcoPlan(?string $code = 'CHAOHE', string $cycle = 'monthly', ?User $by = null): OpenedCheckout
{
    return app(OpenCheckout::class)->plan($by ?? pcoStaff(), PCO_SITE, 'plan.biz', $cycle, PCO_RETURN, promotionCode: $code);
}

/** @param array<string, int> $items */
function pcoServices(array $items, ?string $code = 'CHAOHE', ?User $by = null): OpenedCheckout
{
    return app(OpenCheckout::class)->services($by ?? pcoStaff(), PCO_SITE, $items, null, PCO_RETURN, promotionCode: $code);
}

function pcoRefusal(Closure $run): ?string
{
    try {
        $run();
    } catch (CheckoutRefused $e) {
        expect($e->text())->not->toStartWith('billing.refusal.');

        return $e->reason;
    }

    return null;
}

/** @return array{0: int, 1: int, 2: int, 3: int} uses and money counted on the promotion, uses recorded, uses given back */
function pcoUses(Promotion $promotion): array
{
    $row = pcoRow($promotion->ulid);

    return [$row->used_count, $row->used_vnd, DB::table('billing_promotion_redemptions')->where('promotion_id', $row->id)->count(), DB::table('billing_promotion_reversals')->count()];
}

/** The order $ulid as time passing would leave it: its time to pay ended $ago (an interval) ago. */
function pcoPast(string $ulid, string $ago): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($ulid, $ago): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update("update billing_checkouts set created_at = now() - interval '7 days' - interval '{$ago}', expires_at = now() - interval '{$ago}' where ulid = ?", [$ulid]);
    });
}

function pcoCheckout(string $ulid): object
{
    return DB::table('billing_checkouts')->where('ulid', $ulid)->firstOrFail();
}

/** @return list<object> the lines of order $ulid */
function pcoLines(string $ulid): array
{
    return DB::table('billing_checkout_lines')->where('checkout_id', pcoCheckout($ulid)->id)->orderBy('item_id')->get()->all();
}

/** How many queries $run makes. */
function pcoQueries(Closure $run): int
{
    $n = 0;
    $on = true;
    DB::listen(function (QueryExecuted $q) use (&$n, &$on): void {
        $n += $on ? 1 : 0;
    });
    $run();
    $on = false;

    return $n;
}

it('compares the amount the buyer was shown after the promotion, and writes nothing at any other', function (): void {
    $promotion = pcoPromotion();
    $open = fn (int $shown, ?string $code): OpenedCheckout => app(OpenCheckout::class)->plan(pcoStaff(), PCO_SITE, 'plan.biz', 'monthly', PCO_RETURN, shownVnd: $shown, promotionCode: $code);

    expect(pcoRefusal(fn () => $open(328_900, 'CHAOHE')))->toBe(CheckoutRefused::TOTAL_CHANGED) // the price without the code
        ->and(pcoRefusal(fn () => $open(296_010, null)))->toBe(CheckoutRefused::TOTAL_CHANGED) // the price with it, no code sent
        ->and(DB::table('billing_checkouts')->count())->toBe(0)
        ->and(DB::table('subscriptions')->count())->toBe(0)
        ->and(pcoUses($promotion))->toBe([0, 0, 0, 0])
        ->and(pcoCheckout($open(296_010, 'CHAOHE')->ulid)->amount_vnd)->toBe(296_010);
});

it('takes the promotion off a plan\'s order, records its use and counts it, all in one order', function (): void {
    $promotion = pcoPromotion();
    $opened = pcoPlan('  chaohe ');
    $order = pcoCheckout($opened->ulid);
    $line = pcoLines($opened->ulid)[0];
    $use = DB::table('billing_promotion_redemptions')->first();

    expect([$order->net_vnd, $order->vat_vnd, $order->amount_vnd])->toBe([269_100, 26_910, 296_010])
        ->and($opened->amountVnd)->toBe(296_010)
        ->and([$line->unit_price_vnd, $line->discount_vnd, $line->tier_saving_vnd, $line->promotion_discount_vnd, $line->net_vnd])->toBe([299_000, 29_900, 0, 29_900, 269_100])
        ->and([$use->promotion_id, $use->tenant_id, $use->checkout_id, $use->discount_vnd])->toBe([$promotion->id, 1, $order->id, 29_900])
        ->and(json_decode($use->offer, true))->toEqual(['name' => 'Chào hè', 'code' => 'CHAOHE', 'ends_at' => null, 'starts_at' => $promotion->starts_at?->utc()->format('Y-m-d\TH:i:s.uP'),
            'items' => [['item' => 'plan.biz', 'percent_bp' => 1_000, 'discount_vnd' => 29_900]]])
        ->and(pcoUses($promotion))->toBe([1, 29_900, 1, 0])
        // counting a use is no change of the terms: what staff read of the promotion is still what it is
        ->and(pcoRow($promotion->ulid)->updated_at)->toEqual($promotion->updated_at)
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.opened')->value('meta'))->toContain('"promotion_code": "CHAOHE"');
});

it('takes a year\'s promotion off the yearly figure, never below twelve months of the plan\'s AI', function (): void {
    pcoPromotion(benefits: [['item' => 'plan.biz', 'percent_bp' => 5_000]]);
    pcoCost('plan.biz', 200_000);

    // 2 990 000 less half is 1 495 000; the AI of the year costs 2 400 000
    expect(pcoCheckout(pcoPlan(cycle: 'yearly')->ulid)->net_vnd)->toBe(2_400_000);
});

it('refuses a code that would sell a plan below its AI cost, or whose AI cost is not known, and counts nothing', function (): void {
    $promotion = pcoPromotion();
    pcoCost('plan.biz', 299_000);
    expect(pcoRefusal(fn () => pcoPlan()))->toBe('promotion_not_for_this');

    Log::spy();
    $admin = DB::connection('pgsql_admin');
    $admin->transaction(function () use ($admin): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('billing_item_costs')->delete();
        $admin->table('billing_items')->where('code', 'plan.biz')->update(['ai_words_monthly' => 50_000]);
    });
    expect(pcoRefusal(fn () => pcoPlan()))->toBe('promotion_not_for_this')
        ->and(pcoUses($promotion))->toBe([0, 0, 0, 0])
        ->and(DB::table('billing_checkouts')->count())->toBe(0)
        ->and(DB::table('subscriptions')->count())->toBe(0);
    Log::shouldHaveReceived('warning')->once();
});

it('compares the total a buyer was shown for a custom plan after the promotion', function (): void {
    pcoPromotion(benefits: [['item' => null, 'percent_bp' => 2_000]]);
    $staff = pcoStaff();
    $open = fn (int $shown): OpenedCheckout => app(OpenCheckout::class)->composition($staff, PCO_SITE, PCO_FEATURES, null, 'monthly', PCO_RETURN, promotionCode: 'CHAOHE', shownVnd: $shown);

    // 349 000 less 69 800, and 10 % tax; the total before the promotion is not what was shown
    expect(fn () => $open(383_900))->toThrow(CheckoutRefused::class, CheckoutRefused::TOTAL_CHANGED)
        ->and(DB::table('billing_checkouts')->count())->toBe(0)
        ->and($open(307_120)->amountVnd)->toBe(307_120);
});

it('compares the total shown for a custom plan with the price after the promotion that is ordered, not the one first read', function (): void {
    pcoPromotion(benefits: [['item' => null, 'percent_bp' => 2_000]]);
    $staff = pcoStaff();
    $raised = false;
    DB::listen(function (QueryExecuted $query) use (&$raised): void {
        if (! $raised && str_contains($query->sql, '"is_composition" = ? limit 1')) {
            $raised = true;
            DB::connection('pgsql_admin')->table('billing_item_prices')->insert(['item_id' => DB::table('billing_items')->where('code', 'feature.news')->value('id'),
                'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'price_vnd' => 199_000, 'apply_to' => 'renewal']);
        }
    });

    expect(fn () => app(OpenCheckout::class)->composition($staff, PCO_SITE, PCO_FEATURES, null, 'monthly', PCO_RETURN, promotionCode: 'CHAOHE', shownVnd: 307_120))
        ->toThrow(CheckoutRefused::class, CheckoutRefused::TOTAL_CHANGED)
        ->and($raised)->toBeTrue()
        ->and(DB::table('billing_checkouts')->count())->toBe(0);
});

it('discounts a custom plan once over all its features, holds them undiscounted, and renews them at the full price', function (): void {
    $promotion = pcoPromotion(benefits: [['item' => null, 'percent_bp' => 2_000]]);
    $staff = pcoStaff();
    $opened = app(OpenCheckout::class)->composition($staff, PCO_SITE, PCO_FEATURES, null, 'monthly', PCO_RETURN, promotionCode: 'CHAOHE');
    $order = pcoCheckout($opened->ulid);
    $lines = pcoLines($opened->ulid);
    $held = DB::table('subscription_items')->orderBy('feature_item_id')->get()->all();

    expect($order->net_vnd)->toBe(279_200)                                                             // 349 000 less 69 800
        ->and(array_sum(array_column($lines, 'promotion_discount_vnd')))->toBe(69_800)
        ->and(array_sum(array_column($held, 'net_vnd')))->toBe(349_000)
        ->and(count($held))->toBe(count($lines));
    foreach ($held as $i => $item) {
        expect([$item->discount_vnd, $item->net_vnd])->toBe([$lines[$i]->discount_vnd - $lines[$i]->promotion_discount_vnd, $lines[$i]->net_vnd + $lines[$i]->promotion_discount_vnd]);
    }
    expect(json_decode(DB::table('billing_promotion_redemptions')->value('offer'), true)['items'])
        ->toEqual([['item' => DB::table('billing_items')->where('is_composition', true)->value('code'), 'percent_bp' => 2_000, 'discount_vnd' => 69_800]]);

    expect(app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTPCO1', now())->result)->toBe(ConfirmedPayment::APPLIED);
    $renewal = pcoRenewal((int) $order->subscription_id);
    expect($renewal->net_vnd)->toBe(349_000)
        ->and(array_sum(array_column(pcoLines($renewal->ulid), 'promotion_discount_vnd')))->toBe(0)
        ->and(pcoUses($promotion))->toBe([1, 69_800, 1, 0]);
});

/** The first renewal order of subscription $sub, its period planted to end in five days; checkout is switched on. */
function pcoRenewal(int $sub): object
{
    DB::table('platform_settings')->updateOrInsert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY], ['value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($sub): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update("update subscriptions set current_period_start = now() - interval '25 days', current_period_end = now() + interval '5 days' where id = ?", [$sub]);
    });
    $opened = app(OpenRenewal::class)->handle($sub);

    return pcoCheckout($opened->ulid ?? '');
}

it('renews a ready plan at its full price', function (): void {
    pcoPromotion();
    $opened = pcoPlan();
    app(ConfirmPayment::class)->handle(pcoStaff(), $opened->ulid, $opened->amountVnd, 'FTPCO2', now());

    expect(pcoRenewal((int) pcoCheckout($opened->ulid)->subscription_id)->net_vnd)->toBe(299_000);
});

it('counts the credit of a plan bought with a promotion from its full price, a gain never above what the promotion gave', function (): void {
    $promotion = pcoPromotion(benefits: [['item' => 'plan.biz', 'percent_bp' => 5_000]]);
    $staff = pcoStaff();
    $first = pcoPlan(cycle: 'yearly');
    expect($first->amountVnd)->toBe(1_644_500)                                                         // 2 990 000 less half, and its tax
        ->and(app(ConfirmPayment::class)->handle($staff, $first->ulid, $first->amountVnd, 'FTPCO3', now())->result)->toBe(ConfirmedPayment::APPLIED);

    $change = app(ChangeSitePlan::class)->plan($staff, PCO_SITE, 'plan.ind', PCO_RETURN);
    $order = pcoCheckout($change->ulid);
    $snapshot = json_decode($order->composition, true);
    ['left' => $left, 'total' => $total] = $snapshot['days'];
    // at the full prices: the old plan until the change, the new one for the days left
    $worth = (int) round((2_990_000 * ($total - $left) + 4_990_000 * $left) / $total);

    expect($snapshot['from']['net_vnd'])->toBe(2_990_000)
        ->and($snapshot['credit_vnd'])->toBeGreaterThan(1_495_000)
        ->and($worth - (pcoCheckout($first->ulid)->net_vnd + $order->net_vnd))->toBe(1_495_000)
        ->and(pcoUses($promotion))->toBe([1, 1_495_000, 1, 0]);
});

it('gives each service of an order its own benefit, after the quantity step, and leaves the rest', function (): void {
    $items = ['service.write' => 1, 'service.content.1' => 60];
    $full = [];
    foreach (app(QuoteOrder::class)->handle($items, null, 'vi')->lines as $line) {
        $full[$line->line->itemCode] = $line->line;
    }
    pcoPromotion(benefits: [['item' => 'service.write', 'percent_bp' => 10_000], ['item' => 'service.content.1', 'percent_bp' => 2_000]]);
    $lines = array_column(pcoLines(pcoServices($items)->ulid), null, 'label');
    $free = $lines[$full['service.write']->label];
    $fifth = $lines[$full['service.content.1']->label];

    expect([$free->net_vnd, $free->promotion_discount_vnd])->toBe([0, $full['service.write']->netVnd])
        ->and($fifth->promotion_discount_vnd)->toBe(intdiv($full['service.content.1']->netVnd * 2_000 + 5_000, 10_000))
        ->and($fifth->net_vnd)->toBe($full['service.content.1']->netVnd - $fifth->promotion_discount_vnd);
});

it('refuses a code that applies to nothing in the order, and one that leaves nothing to pay', function (): void {
    pcoPromotion(benefits: [['item' => null, 'percent_bp' => 1_000]]);
    pcoPromotion(code: 'MIENPHI', benefits: [['item' => 'service.write', 'percent_bp' => 10_000]]);

    expect(pcoRefusal(fn () => pcoServices(['service.write' => 1])))->toBe('promotion_not_for_this')
        ->and(pcoRefusal(fn () => pcoPlan('MIENPHI')))->toBe('promotion_not_for_this')
        ->and(pcoRefusal(fn () => pcoServices(['service.write' => 1], 'MIENPHI')))->toBe('zero_total')
        ->and(DB::table('billing_checkouts')->count())->toBe(0);
});

it('holds an amount to the ceiling when a person approved it, and also to the approval threshold when nobody did', function (): void {
    // approved on submission under today's numbers, then the ceiling is raised
    $atOnce = pcoPromotion(benefits: [['item' => null, 'amount_vnd' => 1_000_000]]);
    config(['billing.promotions.ceiling_bp' => 8_000]);
    $decided = pcoPromotion(code: 'DUYET', benefits: [['item' => null, 'amount_vnd' => 1_000_000]]);
    $quote = fn (string $code): int => app(QuotePromotion::class)->plan(pcoStaff(), PCO_SITE, 'plan.biz', 'monthly', $code)->discountVnd;

    expect([$atOnce->decided_by, $decided->decided_by === null])->toBe([null, false])
        ->and($quote('CHAOHE'))->toBe(149_500)
        ->and($quote('DUYET'))->toBe(239_200);
    config(['billing.promotions.approval_over_bp' => null]);
    expect(pcoRefusal(fn () => $quote('CHAOHE')))->toBe('promotion_not_for_this');
});

it('holds a percent without a legal basis to the ceiling of the day, whoever approved it, and never to the approval threshold', function (array $with): void {
    $promotion = pcoPromotion(...$with, legalBasis: null, perAccountLimit: 9, benefits: [['item' => 'service.write', 'percent_bp' => 3_000]]);
    $full = app(QuoteOrder::class)->handle(['service.write' => 1], null, 'vi')->totals['net'];
    $order = function (): array {
        $id = pcoCheckout(pcoServices(['service.write' => 1])->ulid)->id;

        return json_decode(DB::table('billing_promotion_redemptions')->where('checkout_id', $id)->value('offer'), true)['items'];
    };
    $stored = fn (int $discount): array => [['item' => 'service.write', 'percent_bp' => 3_000, 'discount_vnd' => $discount]];
    expect([$promotion->needs_approval, $promotion->legal_basis])->toBe([$with !== [], null])
        ->and($full)->toBe(1_490_000)
        ->and($order())->toEqual($stored(447_000));

    config(['billing.promotions.approval_over_bp' => 1_000]);
    expect($order())->toEqual($stored(447_000));
    config(['billing.promotions.approval_over_bp' => null]);
    expect($order())->toEqual($stored(447_000));

    config(['billing.promotions.ceiling_bp' => 1_000]);
    expect($order())->toEqual($stored(149_000));
    config(['billing.promotions.ceiling_bp' => null]);
    expect(pcoRefusal(fn () => pcoServices(['service.write' => 1])))->toBe('promotion_not_for_this')
        ->and(pcoUses($promotion))->toBe([4, 1_490_000, 4, 0]);
})->with([
    'run on submission' => [[]],
    'approved by a person' => [['budgetVnd' => 60_000_000]],
]);

it('keeps the price of an approved promotion when the account of the person who approved it is deleted', function (): void {
    config(['billing.promotions.ceiling_bp' => 8_000]);
    $amount = pcoPromotion(benefits: [['item' => null, 'amount_vnd' => 1_000_000]]);
    $percent = pcoPromotion(code: 'BAYMUOI', benefits: [['item' => null, 'percent_bp' => 7_000]]);
    $quote = fn (string $code): int => app(QuotePromotion::class)->plan(pcoStaff(), PCO_SITE, 'plan.biz', 'monthly', $code)->discountVnd;
    $before = [$quote('CHAOHE'), $quote('BAYMUOI')];

    DB::connection('pgsql_admin')->table('users')->whereIn('id', [$amount->decided_by, $percent->decided_by])->delete();

    expect($before)->toBe([239_200, 209_300])
        ->and([pcoRow($amount->ulid)->decided_by, pcoRow($percent->ulid)->decided_by])->toBe([null, null])
        ->and([$quote('CHAOHE'), $quote('BAYMUOI')])->toBe($before);
});

it('stops at its number of uses and at its budget, to the đồng', function (): void {
    $promotion = pcoPromotion(budgetVnd: 29_899);
    expect(pcoRefusal(fn () => pcoPlan()))->toBe('promotion_used_up')
        ->and(pcoUses($promotion))->toBe([0, 0, 0, 0])
        ->and(DB::table('subscriptions')->count())->toBe(0);

    $exact = pcoPromotion(code: 'VUADU', budgetVnd: 29_900, maxUses: 1, perAccountLimit: 5);
    pcoPlan('VUADU');
    expect(pcoUses($exact))->toBe([1, 29_900, 1, 0]);

    $once = pcoPromotion(code: 'MOTLUOT', maxUses: 1, perAccountLimit: 5, benefits: [['item' => 'service.write', 'percent_bp' => 1_000]]);
    pcoServices(['service.write' => 1], 'MOTLUOT');
    expect(pcoRefusal(fn () => pcoServices(['service.write' => 1], 'MOTLUOT')))->toBe('promotion_used_up')
        ->and(pcoUses($once)[0])->toBe(1);
});

it('is used by one customer as often as each may, whichever website orders', function (): void {
    $promotion = pcoPromotion(perAccountLimit: 2, benefits: [['item' => 'service.write', 'percent_bp' => 1_000]]);
    $first = pcoServices(['service.write' => 1]);
    pcoServices(['service.write' => 1]);

    expect(pcoRefusal(fn () => pcoServices(['service.write' => 1])))->toBe('promotion_already_used')
        ->and(pcoUses($promotion)[0])->toBe(2);
    app(CancelCheckout::class)->handle(pcoStaff(), $first->ulid);
    expect(pcoRefusal(fn () => pcoServices(['service.write' => 1])))->toBeNull()
        ->and(pcoUses($promotion)[0])->toBe(2);
});

it('answers a code that does not exist, is not running yet or is for others with the same words', function (): void {
    $staff = pcoStaff();
    app(SavePromotion::class)->handle($staff, null, PromotionTerms::from('Bản nháp', startsAt: now()->subDay(), budgetVnd: 1_000_000, code: 'BANNHAP', benefits: [['item' => null, 'percent_bp' => 1_000]]), null);
    pcoPromotion(code: 'SAPTOI', startsAt: now()->addHour());
    $others = pcoPromotion(code: 'NGUOIKHAC', audience: Promotion::ACCOUNTS);
    app(StopPromotion::class)->handle($staff, pcoPromotion(code: 'DADUNG', audience: Promotion::ACCOUNTS)->ulid);

    $texts = [];
    foreach (['KHONGCO', 'BANNHAP', 'SAPTOI', 'NGUOIKHAC', 'DADUNG', 'x', "CHAO'HE", 'ĐẶC BIỆT'] as $code) {
        try {
            pcoPlan($code);
        } catch (CheckoutRefused $e) {
            $texts[$code] = [$e->reason, $e->text(), $e->params];
        }
    }
    expect($texts)->toHaveCount(8)
        ->and(array_unique($texts, SORT_REGULAR))->toHaveCount(1)
        ->and($texts['KHONGCO'][0])->toBe('promotion_invalid')
        ->and(DB::table('audit_logs')->where('action', 'like', 'billing.checkout%')->count())->toBe(0);

    app(AddPromotionAccounts::class)->handle($staff, $others->ulid, [DB::table('tenants')->where('id', 1)->value('ulid')]);
    expect(pcoRefusal(fn () => pcoPlan('NGUOIKHAC')))->toBeNull();
});

it('says that a promotion ended once its end is reached or it was stopped', function (): void {
    $stopped = pcoPromotion();
    app(StopPromotion::class)->handle(pcoStaff(), $stopped->ulid);
    $over = pcoPromotion(code: 'HETHAN', endsAt: now()->addDay());
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($over): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update('update billing_promotions set ends_at = clock_timestamp() where id = ?', [$over->id]);
    });

    expect(pcoRefusal(fn () => pcoPlan()))->toBe('promotion_ended')
        ->and(pcoRefusal(fn () => pcoPlan('HETHAN')))->toBe('promotion_ended');
});

it('asks for the state, dates and limits again when the use is counted', function (): void {
    $promotion = pcoPromotion();
    app(StopPromotion::class)->handle(pcoStaff(), $promotion->ulid);

    expect(pcoRefusal(fn () => BillingLocks::run(fn (BillingLocks $locks) => $locks->promotionUsed($promotion->id, 1, 1, 100))))->toBe('promotion_ended')
        ->and(pcoUses($promotion))->toBe([0, 0, 0, 0]);
});

it('limits the codes that do not work by person and by customer, and never counts one that does', function (): void {
    config(['billing.promotions.code_attempts' => 3]);
    pcoPromotion();
    [$one, $two] = [pcoStaff(), pcoStaff()];
    $ask = fn (User $by, string $code): ?string => pcoRefusal(fn () => app(QuotePromotion::class)->plan($by, PCO_SITE, 'plan.biz', 'monthly', $code));
    for ($i = 0; $i < 5; $i++) {
        expect($ask($one, 'CHAOHE'))->toBeNull();
    }
    expect([$ask($one, 'SAI1'), $ask($one, 'SAI2'), $ask($two, 'SAI3')])->each->toBe('promotion_invalid')
        // three for the customer: nobody goes on for it, not with a code that works either
        ->and($ask($one, 'CHAOHE'))->toBe('promotion_throttled')
        ->and($ask($two, 'SAI4'))->toBe('promotion_throttled');

    RateLimiter::clear('billing-promotion-code:customer:1');
    RateLimiter::clear('billing-promotion-code:user:'.$two->id);
    expect($ask($two, 'CHAOHE'))->toBeNull()
        ->and($ask($one, 'SAI5'))->toBe('promotion_throttled');                                        // the person's own
    try {
        pcoPlan('CHAOHE', by: $one);
    } catch (CheckoutRefused $e) {
        expect((int) $e->params['seconds'])->toBeGreaterThan(0)->toBeLessThanOrEqual(900)
            ->and($e->text())->toContain($e->params['minutes'].' ');
    }
    expect(DB::table('billing_checkouts')->count())->toBe(0);
});

it('gives the use back once when staff cancel the order, the promotion stopped meanwhile or not', function (): void {
    $promotion = pcoPromotion();
    $opened = pcoPlan();
    app(StopPromotion::class)->handle(pcoStaff(), $promotion->ulid);
    $staff = pcoStaff();
    app(CancelCheckout::class)->handle($staff, $opened->ulid);
    $back = DB::table('billing_promotion_reversals')->first();

    expect(pcoUses($promotion))->toBe([0, 0, 1, 1])
        ->and([$back->kind, $back->discount_vnd, $back->created_by])->toBe(['released', 29_900, $staff->id]);
    app(CancelCheckout::class)->handle($staff, $opened->ulid);
    expect(pcoUses($promotion))->toBe([0, 0, 1, 1]);
});

it('gives the use back when the gateway refuses the order', function (): void {
    $promotion = pcoPromotion();
    app()->instance(BillingGateway::class, new class implements BillingGateway
    {
        public function key(): string
        {
            return 'self';
        }

        public function ensureCustomer(BillingCustomer $customer): string
        {
            return $customer->customerUlid;
        }

        public function openCheckout(CheckoutRequest $request): CheckoutSession
        {
            throw new CheckoutRefused(CheckoutRefused::GATEWAY_NOT_SUPPORTED);
        }

        public function cancelCheckout(string $checkoutUlid): void {}
    });

    expect(pcoRefusal(fn () => pcoPlan()))->toBe('gateway_not_supported')
        ->and(pcoUses($promotion))->toBe([0, 0, 1, 1]);
});

it('counts one use when an expired order is replaced by a new one with the same code, its limits at one', function (): void {
    $promotion = pcoPromotion(maxUses: 1, budgetVnd: 29_900);
    $first = pcoPlan();
    pcoPast($first->ulid, '1 hour');
    app(ExpireBilling::class)->checkouts();
    expect(pcoUses($promotion))->toBe([1, 29_900, 1, 0])                                               // expired: a late transfer may still pay it
        ->and(pcoRefusal(fn () => app(QuotePromotion::class)->plan(pcoStaff(), PCO_SITE, 'plan.biz', 'monthly', 'CHAOHE')))->toBeNull();

    pcoPlan();
    expect(pcoCheckout($first->ulid)->status)->toBe('cancelled')
        ->and(pcoUses($promotion))->toBe([1, 29_900, 2, 1]);
});

it('leaves an expired order and the use it holds as they were when a new one is refused at another amount', function (): void {
    $promotion = pcoPromotion(maxUses: 1);
    $first = pcoPlan();
    pcoPast($first->ulid, '1 hour');
    app(ExpireBilling::class)->checkouts();
    $open = fn (int $shown): OpenedCheckout => app(OpenCheckout::class)->plan(pcoStaff(), PCO_SITE, 'plan.biz', 'monthly', PCO_RETURN, shownVnd: $shown, promotionCode: 'CHAOHE');

    expect(pcoRefusal(fn () => $open(328_900)))->toBe(CheckoutRefused::TOTAL_CHANGED)
        ->and(pcoCheckout($first->ulid)->status)->toBe('expired')
        ->and(DB::table('billing_checkouts')->count())->toBe(1)
        ->and(pcoUses($promotion))->toBe([1, 29_900, 1, 0]);

    $open(296_010);
    expect(pcoCheckout($first->ulid)->status)->toBe('cancelled')
        ->and(pcoUses($promotion))->toBe([1, 29_900, 2, 1]);
});

it('takes a late transfer at the discounted total after the promotion ended', function (): void {
    $promotion = pcoPromotion();
    $opened = pcoPlan();
    app(StopPromotion::class)->handle(pcoStaff(), $promotion->ulid);
    pcoPast($opened->ulid, '1 hour');
    app(ExpireBilling::class)->checkouts();

    expect(app(ConfirmPayment::class)->handle(pcoStaff(), $opened->ulid, $opened->amountVnd, 'FTPCO3', now())->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(pcoUses($promotion))->toBe([1, 29_900, 1, 0])
        ->and(pcoRefusal(fn () => app(CancelCheckout::class)->handle(pcoStaff(), $opened->ulid)))->toBe('not_cancellable')
        ->and(pcoUses($promotion))->toBe([1, 29_900, 1, 0]);
});

it('gives the use back when a first plan is never paid', function (): void {
    $promotion = pcoPromotion();
    $opened = pcoPlan();
    // past its late days and the days staff have after them
    pcoPast($opened->ulid, '12 days');
    DB::connection('pgsql_admin')->transaction(function ($admin): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update("update subscriptions set created_at = now() - interval '19 days'");
    });

    expect(app(ExpireBilling::class)->pendingSubscriptions())->toBe(1)
        ->and(pcoUses($promotion))->toBe([0, 0, 1, 1]);
});

it('cancels an order of services that holds a use once staff had their days after its late days, and leaves one without', function (): void {
    $promotion = pcoPromotion(benefits: [['item' => 'service.write', 'percent_bp' => 1_000]]);
    [$with, $without] = [pcoServices(['service.write' => 1]), pcoServices(['service.write' => 1], null)];
    // the first moment of the last day staff still have, in Vietnam, then a minute earlier
    $last = CarbonImmutable::now('Asia/Ho_Chi_Minh')->startOfDay()->subDays(ExpireBilling::LATE_DAYS + ExpireBilling::CONFIRM_DAYS);
    $ago = fn (CarbonImmutable $at): string => (int) $at->diffInSeconds(now()).' seconds';
    pcoPast($with->ulid, $ago($last));
    pcoPast($without->ulid, '30 days');
    expect(app(ExpireBilling::class)->changeCheckouts())->toBe(0)
        ->and(pcoCheckout($with->ulid)->status)->toBe('open');

    pcoPast($with->ulid, $ago($last->subMinute()));
    expect(app(ExpireBilling::class)->changeCheckouts())->toBe(1)
        ->and(pcoCheckout($with->ulid)->status)->toBe('cancelled')
        ->and(pcoCheckout($without->ulid)->status)->toBe('open')
        ->and(pcoUses($promotion))->toBe([0, 0, 1, 1])
        ->and(app(ExpireBilling::class)->changeCheckouts())->toBe(0);
});

it('counts several promotions of one transaction in ascending id, one UPDATE each', function (): void {
    [$low, $high] = [pcoPromotion(code: 'THAP'), pcoPromotion(code: 'CAO1')];
    $order = [];
    DB::listen(function (QueryExecuted $q) use (&$order): void {
        if (str_starts_with($q->sql, 'update billing_promotions')) {
            $order[] = $q->bindings[2];
        }
    });
    BillingLocks::run(function (BillingLocks $locks) use ($low, $high): void {
        $locks->promotionUsed($high->id, 1, 1, 200);
        $locks->promotionUsed($low->id, 1, 1, 100);
    });
    BillingLocks::run(function (BillingLocks $locks) use ($low, $high): void {
        $locks->promotionReleased($high->id, 200);
        $locks->promotionReleased($low->id, 100);
        $locks->site(1);
        expect(fn () => $locks->promotionReleased($low->id, 100))->toThrow(LogicException::class);
    });

    expect($order)->toBe([$low->id, $high->id, $low->id, $high->id]);
});

it('shows the price a code gives with the same refusals as the order, and writes nothing', function (): void {
    $promotion = pcoPromotion(perAccountLimit: 1, benefits: [['item' => null, 'percent_bp' => 1_000], ['item' => 'service.write', 'percent_bp' => 1_000]]);
    $quotes = app(QuotePromotion::class);
    $staff = pcoStaff();
    $plan = $quotes->plan($staff, PCO_SITE, 'plan.biz', 'monthly', 'chaohe');
    $custom = $quotes->composition($staff, PCO_SITE, PCO_FEATURES, null, 'monthly', 'CHAOHE');

    expect([$plan->discountVnd, $plan->quote->totals['amount']])->toBe([29_900, 296_010])
        ->and($custom->discountVnd)->toBe(34_900)
        ->and($quotes->services($staff, PCO_SITE, ['service.write' => 1], null, 'CHAOHE')->discountVnd)->toBeGreaterThan(0)
        ->and(pcoRefusal(fn () => $quotes->plan($staff, PCO_SITE, 'plan.biz', 'monthly', ' ')))->toBe('promotion_invalid')
        ->and(fn () => $quotes->plan(User::factory()->create(), PCO_SITE, 'plan.biz', 'monthly', 'CHAOHE'))->toThrow(AuthorizationException::class)
        ->and(pcoUses($promotion))->toBe([0, 0, 0, 0])
        ->and(DB::table('billing_checkouts')->count())->toBe(0);

    pcoServices(['service.write' => 1]);
    expect(pcoRefusal(fn () => $quotes->plan($staff, PCO_SITE, 'plan.biz', 'monthly', 'CHAOHE')))->toBe('promotion_already_used');
});

it('refuses in the database a discounted line without a use, a use without its discount, and a line changed into more than its discount', function (): void {
    pcoPromotion(benefits: [['item' => 'service.write', 'percent_bp' => 1_000]], perAccountLimit: 9);
    $good = pcoCheckout(pcoServices(['service.write' => 1])->ulid);
    $line = (array) pcoLines($good->ulid)[0];
    $use = (array) DB::table('billing_promotion_redemptions')->first();
    $write = fn (array $lineWith, ?int $used): Closure => fn () => DB::transaction(function () use ($good, $line, $use, $lineWith, $used): void {
        $id = DB::table('billing_checkouts')->insertGetId([
            ...collect((array) $good)->only(['tenant_id', 'site_id', 'purpose', 'net_vnd', 'vat_vnd', 'amount_vnd', 'pricing_version', 'status', 'gateway'])->all(),
            'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'expires_at' => now()->addDay(),
        ]);
        DB::table('billing_checkout_lines')->insert([...collect($line)->except(['id', 'created_at', 'updated_at'])->all(), 'checkout_id' => $id, ...$lineWith]);
        if ($used !== null) {
            DB::table('billing_promotion_redemptions')->insert([...collect($use)->except(['id', 'created_at'])->all(), 'ulid' => (string) Str::ulid(), 'checkout_id' => $id, 'discount_vnd' => $used]);
        }
    });
    $off = $line['promotion_discount_vnd'];

    // the lines and the use are compared at the commit, which Laravel reports as the driver does
    expect($write([], $off))->not->toThrow(PDOException::class)
        ->and($write([], null))->toThrow(PDOException::class, 'its use records 0')
        ->and($write(['promotion_discount_vnd' => 0], $off))->toThrow(PDOException::class, 'take 0 off')
        ->and($write([], $off - 1))->toThrow(PDOException::class, 'its use records')
        ->and($write(['promotion_discount_vnd' => $line['discount_vnd'] + 1], $off))->toThrow(QueryException::class, 'billing_checkout_lines_promotion_discount_check')
        ->and($write(['promotion_discount_vnd' => -1], $off))->toThrow(QueryException::class, 'billing_checkout_lines_promotion_discount_check');
});

it('does not take the discount of the lines back once an order was discounted', function (): void {
    pcoPromotion();
    pcoPlan();

    expect(fn () => billingPromotionsDown())->toThrow(QueryException::class, 'its lines are not rolled back')
        ->and(DB::table('billing_checkout_lines')->sum('promotion_discount_vnd'))->toEqual(29_900);
});

it('costs an order without a code no query, and one with a code at most five more, whatever its lines', function (): void {
    pcoPromotion(perAccountLimit: 9, benefits: [['item' => 'service.write', 'percent_bp' => 1_000], ['item' => 'service.content.1', 'percent_bp' => 1_000]]);
    $staff = pcoStaff();
    pcoServices(['service.write' => 1], by: $staff);                                                   // what is read once per process is read
    $touches = 0;
    DB::listen(function (QueryExecuted $q) use (&$touches): void {
        $touches += str_contains($q->sql, 'billing_promotion') ? 1 : 0;
    });
    // the same order with and without the code: a service with quantity steps reads them in both
    [$one, $two] = [['service.write' => 1], ['service.write' => 1, 'service.content.1' => 60]];
    $plain = [pcoQueries(fn () => pcoServices($one, null, $staff)), pcoQueries(fn () => pcoServices($two, null, $staff))];
    expect($touches)->toBe(0);

    expect(pcoQueries(fn () => pcoServices($one, by: $staff)) - $plain[0])->toBeLessThanOrEqual(5)
        ->and(pcoQueries(fn () => pcoServices($two, by: $staff)) - $plain[1])->toBeLessThanOrEqual(5);
});

it('tells why a promotion takes no order, for the one customer asked about', function (): void {
    $listed = pcoPromotion(audience: Promotion::ACCOUNTS);
    $open = pcoPromotion(code: 'MOICHO');

    expect(PromotionUses::whyNot($listed->id, 1))->toBe('promotion_invalid')
        ->and(PromotionUses::whyNot($open->id, 1))->toBeNull()
        ->and(PromotionUses::whyNot(999_999, 1))->toBe('promotion_invalid');
});
