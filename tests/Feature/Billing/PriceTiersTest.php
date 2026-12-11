<?php

use App\Modules\Billing\Support\HeldPeriod;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Billing\Support\PriceTiers;
use App\Modules\Billing\Support\QuoteCatalog;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Prices that fall from a later unit (billing_item_price_tiers): a price row of a feature or a service
 * may say that from unit N on each unit costs less (an extra language: 199 000 ₫, then 149 000 ₫ from the
 * second), or, for a service, that from unit N on it is quoted by hand. The tiers are written with their
 * price row, in its transaction, and never change; billing_tier_amount() and PriceTiers::amount() price a
 * quantity alike, each unit at its band. A line keeps the unit price of its row, and the part of its
 * discount the tiers take off (tier_saving_vnd); a renewal works that part out again from the row it
 * renews at, and carries the rest of its discount.
 */

beforeEach(function (): void {
    seedTenancy();
    ptReset();
});

afterEach(function (): void {
    ptReset();
});

function ptReset(): void
{
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
    DB::connection('pgsql_admin')->table('plans')->where('key', 'custom')->orWhere('key', 'like', 'pt-%')->delete();
}

/** A monthly website feature (or what $with makes of it); its id. */
function ptItem(array $with = []): int
{
    return (int) DB::table('billing_items')->insertGetId([
        'code' => 'pt.'.Str::lower(Str::random(10)), 'kind' => 'feature', 'recurrence' => 'monthly', 'scope' => 'site', ...$with,
    ]);
}

/**
 * A price row of $item, in force from the start of its transaction unless $from says otherwise, with its
 * tiers ([from unit, unit price]) written in the same transaction, as the app writes them; its id.
 *
 * @param  list<array{0: int, 1: int|null}>  $tiers
 */
function ptPrice(int $item, int $vnd, array $tiers = [], ?string $from = null, string $applyTo = 'renewal'): int
{
    return DB::transaction(function () use ($item, $vnd, $tiers, $from, $applyTo): int {
        $id = (int) DB::table('billing_item_prices')->insertGetId([
            'item_id' => $item, 'effective_from' => DB::raw($from === null ? 'now()' : "now() + interval '{$from}'"), 'price_vnd' => $vnd, 'apply_to' => $applyTo,
        ]);
        foreach ($tiers as [$at, $unit]) {
            DB::table('billing_item_price_tiers')->insert(['price_id' => $id, 'from_unit' => $at, 'unit_price_vnd' => $unit]);
        }

        return $id;
    });
}

/** The SQLSTATE $run fails with, or null when it does not fail. */
function ptFailure(Closure $run): ?string
{
    try {
        $run();
    } catch (PDOException $e) {
        $state = $e->errorInfo[0] ?? $e->getCode();

        return is_string($state) && $state !== '' ? $state : 'unknown';
    }

    return null;
}

/** The message $run fails with, or '' when it does not fail. */
function ptMessage(Closure $run): string
{
    try {
        $run();
    } catch (PDOException $e) {
        return $e->getMessage();
    }

    return '';
}

/** Adds tier [$from, $unit] to price $price in a transaction of its own. */
function ptTierLater(int $price, int $from, ?int $unit): Closure
{
    return fn () => DB::transaction(fn () => DB::table('billing_item_price_tiers')->insert(['price_id' => $price, 'from_unit' => $from, 'unit_price_vnd' => $unit]));
}

/** @return array<int, int|null> quantity → billing_tier_amount(), or null where the database refuses it */
function ptSqlAmounts(int $price, array $quantities): array
{
    $amounts = [];
    foreach ($quantities as $n) {
        $amounts[$n] = ptFailure(fn () => DB::transaction(fn () => DB::scalar('select billing_tier_amount(?, ?)', [$price, $n]))) === null
            ? (int) DB::scalar('select billing_tier_amount(?, ?)', [$price, $n])
            : null;
    }

    return $amounts;
}

/** @return array<int, int|null> quantity → PriceTiers::amount() of price $price */
function ptPhpAmounts(int $price, array $quantities): array
{
    $unit = (int) DB::table('billing_item_prices')->where('id', $price)->value('price_vnd');
    $tiers = PriceTiers::of([$price])[$price] ?? [];

    return array_combine($quantities, array_map(fn (int $n): ?int => PriceTiers::amount($unit, $tiers, $n), $quantities));
}

it('prices a quantity alike in the database and in PHP, each unit at its band, up to a tier quoted by hand', function (): void {
    $lang = ptPrice(ptItem(), 199_000, [[2, 149_000]]);
    // moving a website: the first 100 items free, 3 000 ₫ each up to 1 000, 2 000 ₫ each up to 5 000, then quoted
    $move = ptPrice(ptItem(['kind' => 'service', 'recurrence' => 'once']), 0, [[101, 3_000], [1_001, 2_000], [5_001, null]]);
    $plain = ptPrice(ptItem(), 50_000);

    expect(ptSqlAmounts($lang, range(0, 20)))->toBe(ptPhpAmounts($lang, range(0, 20)))
        ->and(ptPhpAmounts($lang, [1, 2, 3, 20]))->toBe([1 => 199_000, 2 => 348_000, 3 => 497_000, 20 => 199_000 + 19 * 149_000])
        ->and(ptSqlAmounts($move, [100, 101, 1_000, 1_001, 5_000, 5_001]))->toBe(ptPhpAmounts($move, [100, 101, 1_000, 1_001, 5_000, 5_001]))
        ->and(ptPhpAmounts($move, [100, 101, 1_000, 1_001, 5_000, 5_001]))
        ->toBe([100 => 0, 101 => 3_000, 1_000 => 2_700_000, 1_001 => 2_702_000, 5_000 => 10_700_000, 5_001 => null])
        ->and(ptSqlAmounts($plain, [0, 1, 7]))->toBe([0 => 0, 1 => 50_000, 7 => 350_000])
        // the move fee's bands are stored on one service price row (the fee itself comes with the services step)
        ->and(PriceTiers::of([$move, $plain]))->toBe([$move => [['from' => 101, 'vnd' => 3_000], ['from' => 1_001, 'vnd' => 2_000], ['from' => 5_001, 'vnd' => null]]])
        ->and(ptFailure(fn () => DB::transaction(fn () => DB::scalar('select billing_tier_amount(?, ?)', [$lang, -1]))))->toBe('23514');
});

it('takes tiers only with their price row, in the transaction that wrote it, savepoints included', function (): void {
    $feature = ptItem();
    $older = ptPrice($feature, 100_000);

    // a price row of an earlier transaction: customers may hold it already
    expect(ptMessage(ptTierLater($older, 2, 90_000)))->toContain("price {$older} was written by an earlier transaction")
        // in a savepoint of the transaction that wrote the row: the same transaction
        ->and(ptFailure(fn () => DB::transaction(function () use ($feature): void {
            $id = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $feature, 'effective_from' => now()->addDay(), 'price_vnd' => 100_000]);
            DB::transaction(fn () => DB::table('billing_item_price_tiers')->insert(['price_id' => $id, 'from_unit' => 2, 'unit_price_vnd' => 90_000]));
        })))->toBeNull()
        // cancelled, or its customers told, in the same transaction
        ->and(ptMessage(fn () => DB::transaction(function () use ($feature): void {
            $id = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $feature, 'effective_from' => now()->addDays(2), 'price_vnd' => 100_000]);
            DB::table('billing_item_prices')->where('id', $id)->update(['cancelled_at' => now()]);
            DB::table('billing_item_price_tiers')->insert(['price_id' => $id, 'from_unit' => 2, 'unit_price_vnd' => 90_000]);
        })))->toContain('is cancelled or its customers told already')
        ->and(ptMessage(fn () => DB::transaction(function () use ($feature): void {
            $id = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $feature, 'effective_from' => now()->addDays(3), 'price_vnd' => 100_000]);
            DB::table('billing_item_prices')->where('id', $id)->update(['notified_at' => now()]);
            DB::table('billing_item_price_tiers')->insert(['price_id' => $id, 'from_unit' => 2, 'unit_price_vnd' => 90_000]);
        })))->toContain('is cancelled or its customers told already');
});

it('refuses tiers no price can have', function (): void {
    $feature = ptItem();
    $service = ptItem(['kind' => 'service', 'recurrence' => 'once']);
    $plan = ptItem(['kind' => 'plan', 'plan_id' => (int) DB::connection('pgsql_admin')->table('plans')->insertGetId(['key' => 'pt-'.Str::lower(Str::random(6)), 'name' => 'pt', 'created_at' => now(), 'updated_at' => now()])]);
    $with = fn (int $item, int $vnd, array $tiers): Closure => fn () => ptPrice($item, $vnd, $tiers, (string) random_int(1, 999_999).' seconds');

    expect(ptMessage($with($plan, 300_000, [[2, 200_000]])))->toContain('only a feature or a service is priced by tier')
        ->and(ptMessage($with($feature, 100_000, [[2, null]])))->toContain('only a service is quoted by hand')
        ->and(ptMessage($with($feature, 100_000, [[2, 120_000]])))->toContain('costs at most its price row\'s unit')
        ->and(ptFailure($with($feature, 100_000, [[1, 90_000]])))->toBe('23514')                     // a tier starts from the second unit
        ->and(ptFailure($with($service, 100_000, [[2, -1]])))->toBe('23514')
        ->and(ptFailure($with($feature, 100_000, [[2, 90_000], [2, 80_000]])))->toBe('23505')
        ->and(ptMessage($with($service, 0, [[101, 3_000], [5_001, null], [6_000, 1_000]])))->toContain('no tier comes after it')
        ->and(ptMessage($with($service, 0, [[101, 3_000], [5_001, 1_000], [1_001, null]])))->toContain('a tier quoted by hand is the last')
        ->and(ptMessage($with($feature, 100_000, array_map(fn (int $n): array => [$n, 100_000 - $n], range(2, 10)))))->toContain('has 8 tiers')
        ->and(ptFailure($with($feature, 100_000, array_map(fn (int $n): array => [$n, 100_000 - $n], range(2, 9)))))->toBeNull()
        // a service may cost more from a later unit, and be quoted from one on
        ->and(ptFailure($with($service, 0, [[101, 3_000], [1_001, 2_000], [5_001, null]])))->toBeNull();
});

it('never changes or removes a tier, for the app or the migrator', function (): void {
    $price = ptPrice(ptItem(), 100_000, [[2, 90_000]]);

    expect(ptFailure(fn () => DB::table('billing_item_price_tiers')->update(['unit_price_vnd' => 1])))->toBe('42501')
        ->and(ptFailure(fn () => DB::table('billing_item_price_tiers')->delete()))->toBe('42501')
        ->and(ptMessage(fn () => DB::connection('pgsql_admin')->table('billing_item_price_tiers')->update(['unit_price_vnd' => 1])))->toContain('is never changed or removed')
        ->and(ptMessage(fn () => DB::connection('pgsql_admin')->table('billing_item_price_tiers')->delete()))->toContain('is never changed or removed')
        ->and(PriceTiers::of([$price])[$price])->toBe([['from' => 2, 'vnd' => 90_000]]);
});

it('keeps the table platform-wide: no website column, no row security, the app may only read and add', function (): void {
    $admin = DB::connection('pgsql_admin');

    expect($admin->scalar("select relrowsecurity from pg_class where oid = 'public.billing_item_price_tiers'::regclass"))->toBeFalse()
        ->and((int) $admin->scalar("select count(*) from information_schema.columns where table_name = 'billing_item_price_tiers' and column_name = 'site_id'"))->toBe(0)
        ->and(collect(['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE'])->mapWithKeys(fn (string $p): array => [
            $p => (bool) $admin->scalar("select has_table_privilege('app_user', 'public.billing_item_price_tiers', ?)", [$p]),
        ])->all())->toBe(['SELECT' => true, 'INSERT' => true, 'UPDATE' => false, 'DELETE' => false, 'TRUNCATE' => false]);
});

/**
 * The custom plan, website A on it (active, its period ending in 20 days), holding each of $features × 3 at
 * 199 000 ₫ with tiers from the second at 149 000 ₫: 100 000 ₫ off by the tiers and 20 000 ₫ of the plan's
 * own discount; [subscription, set, price row of each feature].
 *
 * @param  list<int>  $features
 * @return array{0: int, 1: int, 2: array<int, int>}
 */
function ptHeld(array $features): array
{
    $custom = ptCustom();
    $prices = [];
    foreach ($features as $feature) {
        $prices[$feature] = ptPrice($feature, 199_000, [[2, 149_000]]);
    }

    return DB::transaction(function () use ($custom, $features, $prices): array {
        [$sub, $set] = ptSubscribe($custom);
        foreach ($features as $feature) {
            ptLine($sub, $set, $feature, $prices[$feature], 199_000, 120_000, 100_000);
        }

        return [$sub, $set, $prices];
    });
}

/** The custom plan's item (and its plans row); its id. */
function ptCustom(): int
{
    return ptItem(['kind' => 'plan', 'is_composition' => true, 'plan_id' => (int) DB::connection('pgsql_admin')->table('plans')->insertGetId(['key' => 'custom', 'name' => 'custom', 'created_at' => now(), 'updated_at' => now()])]);
}

/**
 * Website A on the custom plan, active, its period ending in 20 days, with its set in force and no line
 * yet; inside the caller's transaction, which adds the lines; [subscription, set].
 *
 * @return array{0: int, 1: int}
 */
function ptSubscribe(int $custom): array
{
    $sub = (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $custom, 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'price_id' => null, 'status' => 'active',
        'current_period_start' => now()->subDays(10), 'current_period_end' => now()->addDays(20),
    ]);
    $set = (int) DB::table('subscription_item_sets')->insertGetId([
        'subscription_id' => $sub, 'state' => 'current', 'reason' => 'manual', 'ai_words' => 5_000, 'ai_images' => 5, 'current_from' => now(),
    ]);

    return [$sub, $set];
}

function ptLine(int $sub, int $set, int $feature, int $price, int $unit, int $discount, int $saving, int $qty = 3): void
{
    DB::table('subscription_items')->insert([
        'subscription_id' => $sub, 'set_id' => $set, 'feature_item_id' => $feature, 'price_id' => $price, 'qty' => $qty,
        'unit_price_vnd' => $unit, 'discount_vnd' => $discount, 'tier_saving_vnd' => $saving, 'net_vnd' => $unit * $qty - $discount,
        'tax_code' => 'vat', 'vat_rate_bp' => 1000,
    ]);
}

/** Writes the renewal set of $sub replacing $held with $lines ([feature, price, unit, discount, tier saving]) in one transaction. */
function ptRenew(int $sub, int $held, array $lines): Closure
{
    return fn () => DB::transaction(function () use ($sub, $held, $lines): void {
        DB::table('subscription_item_sets')->where('id', $held)->update(['state' => 'retired', 'retired_at' => now()]);
        $set = (int) DB::table('subscription_item_sets')->insertGetId([
            'subscription_id' => $sub, 'state' => 'current', 'reason' => 'renewal', 'replaces_set_id' => $held, 'ai_words' => 5_000, 'ai_images' => 5, 'current_from' => now(),
        ]);
        foreach ($lines as [$feature, $price, $unit, $discount, $saving]) {
            ptLine($sub, $set, $feature, $price, $unit, $discount, $saving);
        }
    });
}

it('stores the part of a line\'s discount the tiers take off, and only that part', function (): void {
    $lang = ptItem();
    $custom = ptCustom();
    $price = ptPrice($lang, 199_000, [[2, 149_000]]);
    // each line written with its subscription, then rolled back: what the database says of it
    $line = fn (int $discount, int $saving, int $qty = 3): string => ptMessage(fn () => DB::transaction(function () use ($custom, $lang, $price, $discount, $saving, $qty): void {
        [$sub, $set] = ptSubscribe($custom);
        ptLine($sub, $set, $lang, $price, 199_000, $discount, $saving, $qty);
        expect(DB::table('subscription_items')->where('set_id', $set)->value('net_vnd'))->toBe(199_000 * $qty - $discount);
        throw new PDOException('written');
    }));

    expect($line(100_000, 100_000))->toBe('written')
        ->and($line(120_000, 100_000))->toBe('written')                                           // with 20 000 of the plan's own discount
        ->and($line(0, 0, 1))->toBe('written')                                                     // one unit: no tier reached
        ->and($line(100_000, 50_000))->toContain('take 100000 off 3 units, not 50000')
        ->and($line(100_000, 0))->toContain('take 100000 off 3 units, not 0')
        ->and($line(40_000, 50_000, 2))->toContain('subscription_items_tier_saving_check');             // never more than the discount
});

it('renews each unit at its band of the newer renewal row, keeping the rest of the discount: what a customer holding three languages pays', function (): void {
    [$a, $b, $c, $d, $e] = [ptItem(), ptItem(), ptItem(), ptItem(), ptItem()];
    [$sub, $held] = ptHeld([$a, $b, $c, $d, $e]);
    // newer rows for renewals, in force before the period ends
    $new = [
        $a => ptPrice($a, 249_000, [[2, 149_000]]),                                                // the first unit rises, the next stay
        $b => ptPrice($b, 199_000, [[2, 169_000]]),                                                // the next units rise
        $c => ptPrice($c, 199_000, [[2, 129_000]]),                                                // the next units are cut
        $d => ptPrice($d, 229_000, [[2, 179_000]]),                                                // both rise by 30 000
    ];

    $next = HeldPeriod::forNextPeriod($sub);
    $lines = array_map(fn ($l): array => [$l->itemId, $l->line->unitPriceVnd, $l->line->discountVnd, $l->tierSavingVnd, $l->line->netVnd, $l->priceId], $next->lines);

    // each: the tiered amount of the row it renews at, less the plan's own 20 000
    expect($lines)->toBe([
        [$a, 249_000, 220_000, 200_000, 527_000, $new[$a]],                                       // 249 000 + 2 × 149 000 − 20 000
        [$b, 199_000, 80_000, 60_000, 517_000, $new[$b]],                                         // 199 000 + 2 × 169 000 − 20 000
        [$c, 199_000, 160_000, 140_000, 437_000, $new[$c]],                                       // 199 000 + 2 × 129 000 − 20 000
        [$d, 229_000, 120_000, 100_000, 567_000, $new[$d]],                                       // 229 000 + 2 × 179 000 − 20 000
        [$e, 199_000, 120_000, 100_000, 477_000, DB::table('subscription_items')->where('feature_item_id', $e)->value('price_id')],
    ])
        ->and($next->repriced)->toBe([$a, $b, $c, $d]);

    // the database takes that renewal, and refuses the old rule (the held discount carried whole) and a
    // tier saving not worked out again from the new row
    $wrote = array_map(fn (array $l): array => [$l[0], $l[5], $l[1], $l[2], $l[3]], $lines);
    $oldRule = $wrote;
    $oldRule[0] = [$a, $new[$a], 249_000, 120_000, 100_000];
    $keptSaving = $wrote;
    $keptSaving[0] = [$a, $new[$a], 249_000, 120_000 + 100_000, 100_000];
    $noShare = $wrote;
    $noShare[0] = [$a, $new[$a], 249_000, 200_000, 200_000];

    expect(ptMessage(ptRenew($sub, $held, $oldRule)))->toContain('take 200000 off 3 units, not 100000')
        ->and(ptMessage(ptRenew($sub, $held, $keptSaving)))->toContain('take 200000 off 3 units, not 100000')
        ->and(ptMessage(ptRenew($sub, $held, $noShare)))->toContain('a renewal keeps the discount 20000')
        ->and(ptFailure(ptRenew($sub, $held, $wrote)))->toBeNull()
        ->and((int) DB::table('subscription_items')->where('subscription_id', $sub)->sum('net_vnd'))->toBe(5 * 477_000 + 527_000 + 517_000 + 437_000 + 567_000 + 477_000);
});

it('caps the discount a renewal keeps at the new tiered amount', function (): void {
    $lang = ptItem();
    [$sub, $held] = ptHeld([$lang]);
    $cut = ptPrice($lang, 10_000, [[2, 1_000]]);                                                  // 12 000 for three

    $line = HeldPeriod::forNextPeriod($sub)->lines[0];

    expect([$line->line->unitPriceVnd, $line->line->discountVnd, $line->tierSavingVnd, $line->line->netVnd, $line->priceId])
        ->toBe([10_000, 12_000 + 18_000, 18_000, 0, $cut])
        ->and(ptFailure(ptRenew($sub, $held, [[$lang, $cut, 10_000, 30_000, 18_000]])))->toBeNull();
});

it('takes a checkout line\'s tier saving only at its price row\'s unit and tiers', function (): void {
    $lang = ptItem();
    $price = ptPrice($lang, 199_000, [[2, 149_000]]);
    $open = fn (array $line): Closure => fn () => DB::transaction(function () use ($lang, $price, $line): void {
        $l = ['item_id' => $lang, 'price_id' => $price, 'label' => 'Thêm ngôn ngữ', 'quantity' => 3, 'unit_price_vnd' => 199_000,
            'discount_vnd' => 100_000, 'tier_saving_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000, ...$line];
        $net = $l['unit_price_vnd'] * $l['quantity'] - $l['discount_vnd'];
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
            'cycle' => 'monthly', 'net_vnd' => $net, 'vat_vnd' => intdiv($net, 10), 'amount_vnd' => $net + intdiv($net, 10), 'pricing_version' => 1,
            'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3),
        ]);
        DB::table('billing_checkout_lines')->insert(['checkout_id' => $id, 'net_vnd' => $net, ...$l]);
    });

    expect(ptFailure($open([])))->toBeNull()
        ->and(ptMessage($open(['tier_saving_vnd' => 90_000])))->toContain('takes off only what the tiers of its price row take off')
        ->and(ptMessage($open(['unit_price_vnd' => 149_000, 'quantity' => 2, 'discount_vnd' => 1_000, 'tier_saving_vnd' => 1_000])))->toContain('takes off only what the tiers')
        ->and(ptMessage($open(['price_id' => null])))->toContain('takes off only what the tiers')
        // a line billed at one band's price takes nothing off by tier
        ->and(ptFailure($open(['unit_price_vnd' => 149_000, 'quantity' => 2, 'discount_vnd' => 0, 'tier_saving_vnd' => 0])))->toBeNull();
});

it('prices a sale at the tiers of the price row in force only, never of a cancelled one', function (): void {
    $lang = ptItem();
    $plain = ptPrice($lang, 199_000);
    $cancelled = ptPrice($lang, 199_000, [[2, 99_000]], '1 day');
    DB::table('billing_item_prices')->where('id', $cancelled)->update(['cancelled_at' => now()]);
    $tiered = ptPrice($lang, 199_000, [[2, 149_000]], '2 days');

    // what a new buyer is quoted from (QuoteCatalog, as the custom plan and an order read it), at three instants
    $at = fn (string $when): array => array_intersect_key(QuoteCatalog::prices([$lang], CarbonImmutable::parse($when))[$lang] ?? [], ['id' => 0, 'tiers' => 0]);
    $amount = fn (string $when): ?int => PriceTiers::amount(199_000, $at($when)['tiers'], 3);

    expect($at('+1 hour'))->toBe(['id' => $plain, 'tiers' => []])
        ->and($at('+1 day +1 hour'))->toBe(['id' => $plain, 'tiers' => []])                       // the cancelled row's tiers never apply
        ->and($amount('+1 day +1 hour'))->toBe(597_000)
        ->and($at('+2 days +1 hour'))->toBe(['id' => $tiered, 'tiers' => [['from' => 2, 'vnd' => 149_000]]])
        ->and($amount('+2 days +1 hour'))->toBe(497_000);
});

it('refuses to roll back while a line was sold at a tier', function (): void {
    $lang = ptItem();
    ptHeld([$lang]);                                                                              // a line with 100 000 off by its tiers

    // down() run as the migrator inside a transaction then rolled back: what it says of the line
    $admin = DB::connection('pgsql_admin');
    $migration = require database_path('migrations/2130_01_01_000000_create_billing_item_price_tiers.php');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    $admin->beginTransaction();
    try {
        $refused = ptMessage(fn () => $migration->down());
    } finally {
        $admin->rollBack();
        DB::setDefaultConnection($default);
    }

    expect($refused)->toContain('a line was sold at a tier, the tiers are not rolled back')
        ->and(DB::table('subscription_items')->where('feature_item_id', $lang)->value('tier_saving_vnd'))->toBe(100_000);
});

it('declares the words of a bought language\'s first translation for one website, never on a plan', function (): void {
    $plan = ptItem(['kind' => 'plan', 'plan_id' => (int) DB::connection('pgsql_admin')->table('plans')->insertGetId(['key' => 'pt-'.Str::lower(Str::random(6)), 'name' => 'pt', 'created_at' => now(), 'updated_at' => now()])]);
    $lang = ptItem();
    DB::table('billing_item_grants')->insert([
        ['item_id' => $lang, 'feature_key' => 'locales.extra', 'value' => '1'],
        ['item_id' => $lang, 'feature_key' => 'ai.translation_first_words', 'value' => '50000'],
    ]);
    DB::table('billing_plan_items')->insert(['plan_item_id' => $plan, 'feature_item_id' => $lang, 'qty' => 2]);

    expect(FeatureRegistry::all()['ai.translation_first_words'] ?? null)->toMatchArray(['kind' => 'limit', 'default' => 0, 'scope' => 'site'])
        ->and(FeatureRegistry::onPlans())->not->toHaveKey('ai.translation_first_words')
        ->and(PlanComposition::derive($plan))->not->toHaveKey('ai.translation_first_words')->toMatchArray(['locales.max' => 3]);
});
