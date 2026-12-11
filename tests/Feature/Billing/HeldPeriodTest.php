<?php

use App\Modules\Billing\Support\HeldPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * What a running plan subscription pays for its next period (HeldPeriod): what it holds, never a quote. On
 * the custom plan, each feature of the set the next period holds keeps its price row, unit price, discount
 * and tax, unless a newer price of that feature meant for renewals is in force when the period ends: then
 * it pays that price, the discount kept and capped. A price for new buyers only, or one starting after the
 * period ends, reaches nobody who renews. A ready plan keeps its price the same way.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
    DB::connection('pgsql_admin')->table('plans')->where('key', 'custom')->orWhere('key', 'like', 'hp-%')->delete();
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
    DB::connection('pgsql_admin')->table('plans')->where('key', 'custom')->orWhere('key', 'like', 'hp-%')->delete();
});

/**
 * A ready plan at 300 000 ₫ (10 months for a year), the custom plan, and two monthly website features at
 * 100 000 ₫ and 50 000 ₫ (10 % tax), each price in force from a day ago.
 *
 * @return array<string, int>
 */
function hpCatalog(): array
{
    $admin = DB::connection('pgsql_admin');
    $plan = fn (string $key): int => (int) $admin->table('plans')->insertGetId(['key' => $key, 'name' => $key, 'created_at' => now(), 'updated_at' => now()]);
    $item = fn (string $code, array $with = []): int => (int) DB::table('billing_items')->insertGetId([
        'code' => $code, 'kind' => 'feature', 'recurrence' => 'monthly', 'scope' => 'site', ...$with,
    ]);
    $c = [
        'plan' => $item('plan.hp', ['kind' => 'plan', 'plan_id' => $plan('hp-'.Str::lower(Str::random(6)))]),
        'custom' => $item('plan.custom', ['kind' => 'plan', 'plan_id' => $plan('custom'), 'is_composition' => true]),
        'a' => $item('feature.hpa'),
        'b' => $item('feature.hpb'),
    ];
    $c['plan_price'] = hpPrice($c['plan'], 300_000, '-1 day', 'renewal', 10);
    $c['a_price'] = hpPrice($c['a'], 100_000, '-1 day');
    $c['b_price'] = hpPrice($c['b'], 50_000, '-1 day');

    return $c;
}

/** A price row of item $item starting $when from now (a Postgres interval); its id. */
function hpPrice(int $item, int $vnd, string $when, string $applyTo = 'renewal', ?int $yearly = null): int
{
    return (int) DB::connection('pgsql_admin')->table('billing_item_prices')->insertGetId([
        'item_id' => $item, 'effective_from' => DB::raw("clock_timestamp() + interval '{$when}'"), 'price_vnd' => $vnd,
        'apply_to' => $applyTo, 'yearly_months' => $yearly,
    ]);
}

/**
 * Website A on the custom plan, active, its period ending in 20 days, holding feature a × 2 (20 000 ₫ off)
 * and feature b × 1; [subscription, set].
 *
 * @param  array<string, int>  $c
 * @return array{0: int, 1: int}
 */
function hpCustom(array $c): array
{
    return DB::transaction(function () use ($c): array {
        $sub = (int) DB::table('subscriptions')->insertGetId([
            'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $c['custom'], 'kind' => 'plan', 'quantity' => 1,
            'cycle' => 'monthly', 'price_id' => null, 'status' => 'active',
            'current_period_start' => now()->subDays(10), 'current_period_end' => now()->addDays(20),
        ]);
        $set = (int) DB::table('subscription_item_sets')->insertGetId([
            'subscription_id' => $sub, 'state' => 'current', 'reason' => 'manual', 'ai_words' => 7_000, 'ai_images' => 7, 'current_from' => now(),
        ]);
        hpLine($sub, $set, $c['a'], $c['a_price'], 2, 100_000, 20_000);
        hpLine($sub, $set, $c['b'], $c['b_price'], 1, 50_000, 0);

        return [$sub, $set];
    });
}

function hpLine(int $sub, int $set, int $feature, int $price, int $qty, int $unit, int $discount): void
{
    DB::table('subscription_items')->insert([
        'subscription_id' => $sub, 'set_id' => $set, 'feature_item_id' => $feature, 'price_id' => $price, 'qty' => $qty,
        'unit_price_vnd' => $unit, 'discount_vnd' => $discount, 'net_vnd' => $unit * $qty - $discount, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
    ]);
}

/** @return list<array{0: string, 1: int, 2: int, 3: int, 4: int, 5: int}> code, quantity, unit, discount, net, price row */
function hpLines(HeldPeriod $period): array
{
    return array_map(fn ($l): array => [$l->line->itemCode, $l->line->quantity, $l->line->unitPriceVnd, $l->line->discountVnd, $l->line->netVnd, $l->priceId],
        $period->lines);
}

it('renews a custom plan at what its set holds: the price rows, quantities, discount and AI it was sold with', function (): void {
    $c = hpCatalog();
    [$sub, $set] = hpCustom($c);
    // today's catalog moved on for new buyers only, and a cut starts after the period ends
    hpPrice($c['a'], 150_000, '-1 hour', 'new_only');
    hpPrice($c['b'], 30_000, '40 days');

    $next = HeldPeriod::forNextPeriod($sub);

    expect(hpLines($next))->toBe([
        ['feature.hpa', 2, 100_000, 20_000, 180_000, $c['a_price']],
        ['feature.hpb', 1, 50_000, 0, 50_000, $c['b_price']],
    ])
        ->and($next->setId)->toBe($set)
        ->and($next->itemId)->toBe($c['custom'])
        ->and($next->cycle)->toBe('monthly')
        ->and($next->repriced)->toBe([])
        ->and([$next->aiWords, $next->aiImages])->toBe([7_000, 7])
        ->and($next->totals)->toBe(['net' => 230_000, 'vat' => 23_000, 'amount' => 253_000]);
});

it('moves a feature to a newer price for renewals in force when the period ends: a cut, or a noticed rise of (new − held) × quantity', function (): void {
    $c = hpCatalog();
    [$sub] = hpCustom($c);
    $rise = hpPrice($c['a'], 120_000, '5 days');                                            // noticed: starts before the period ends
    $cut = hpPrice($c['b'], 10_000, '1 day');
    hpPrice($c['b'], 5_000, '1 hour', 'new_only');                                        // never reaches a renewal

    $next = HeldPeriod::forNextPeriod($sub);

    expect(hpLines($next))->toBe([
        ['feature.hpa', 2, 120_000, 20_000, 220_000, $rise],                                // 180 000 + (120 000 − 100 000) × 2
        ['feature.hpb', 1, 10_000, 0, 10_000, $cut],
    ])
        ->and($next->repriced)->toBe([$c['a'], $c['b']]);
});

it('caps the discount a feature keeps at its amount when its renewal price is cut below it', function (): void {
    $c = hpCatalog();
    [$sub] = hpCustom($c);
    $cut = hpPrice($c['a'], 5_000, '1 day');

    expect(hpLines(HeldPeriod::forNextPeriod($sub))[0])->toBe(['feature.hpa', 2, 5_000, 10_000, 0, $cut]);
});

it('prices the next set when the customer moves to another custom plan at the next period', function (): void {
    $c = hpCatalog();
    [$sub] = hpCustom($c);
    $next = DB::transaction(function () use ($c, $sub): int {
        DB::table('subscriptions')->where('id', $sub)->update(['next_item_id' => $c['custom']]);
        $next = (int) DB::table('subscription_item_sets')->insertGetId([
            'subscription_id' => $sub, 'state' => 'next', 'reason' => 'manual', 'ai_words' => 3_000, 'ai_images' => 3,
        ]);
        hpLine($sub, $next, $c['b'], $c['b_price'], 3, 50_000, 5_000);

        return $next;
    });

    $period = HeldPeriod::forNextPeriod($sub);

    expect($period->setId)->toBe($next)
        ->and(hpLines($period))->toBe([['feature.hpb', 3, 50_000, 5_000, 145_000, $c['b_price']]])
        ->and([$period->aiWords, $period->aiImages])->toBe([3_000, 3]);
});

it('renews a ready plan at its held price, or a newer price for renewals; yearly at the months the row gives', function (): void {
    $c = hpCatalog();
    $sub = (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $c['plan'], 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'yearly', 'price_id' => $c['plan_price'], 'status' => 'active',
        'current_period_start' => now()->subDays(10), 'current_period_end' => now()->addDays(20),
    ]);
    hpPrice($c['plan'], 200_000, '1 hour', 'new_only', 10);

    expect(hpLines(HeldPeriod::forNextPeriod($sub)))->toBe([['plan.hp', 1, 3_000_000, 0, 3_000_000, $c['plan_price']]]);

    $rise = hpPrice($c['plan'], 330_000, '5 days', 'renewal', 11);

    expect(hpLines(HeldPeriod::forNextPeriod($sub)))->toBe([['plan.hp', 1, 3_630_000, 0, 3_630_000, $rise]]);
});

it('reads no subscription that is not running', function (): void {
    $c = hpCatalog();
    $sub = (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $c['plan'], 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => $c['plan_price'], 'status' => 'pending',
    ]);

    expect(fn () => HeldPeriod::forNextPeriod($sub))->toThrow(LogicException::class, 'is not a running plan subscription');
});
