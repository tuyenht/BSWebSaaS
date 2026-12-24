<?php

use App\Modules\Billing\Support\CustomPlan;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * What a website on the custom plan holds and pays (billing custom plan, sets of features): one catalog
 * item stands for every custom plan (billing_items.is_composition: a plan item with no price), a
 * subscription on it names no price, and what it pays is the set of features it holds in force
 * (subscription_item_sets + subscription_items, each line at a live price row with its unit price, discount
 * and tax). The database keeps a set to a running plan subscription, born in the transaction that writes
 * its lines; what a set holds never changes and its state moves only forward; an upgrade waits on a
 * checkout of the same subscription and takes effect only once that checkout is paid; at commit every set
 * holds a feature, a running custom plan holds exactly one set in force, and a move to it exactly one next
 * set. A renewal keeps the quantity and the discount it held, and its price unless a newer renewal price
 * is in force.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
    DB::connection('pgsql_admin')->table('plans')->where('key', 'custom')->delete();
});

afterEach(function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_accounts, billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
    $admin->table('plans')->where('key', 'like', 'cps-%')->orWhere('key', 'custom')->delete();
});

/** The SQLSTATE $run fails with (a statement, or a commit a deferred check stops), or null when it does not fail. */
function cpsFailure(Closure $run): ?string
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
function cpsMessage(Closure $run): string
{
    try {
        $run();
    } catch (PDOException $e) {
        return $e->getMessage();
    }

    return '';
}

/**
 * A small catalog, added as the app: a ready plan with a price, the custom plan (no price), two monthly
 * website features with a price each (100 000 ₫ and 50 000 ₫, 10 % tax), a monthly service with a price.
 *
 * @return array<string, int>
 */
function cpsCatalog(): array
{
    $admin = DB::connection('pgsql_admin');
    $planRow = fn (): int => (int) $admin->table('plans')->insertGetId([
        'key' => 'cps-'.Str::lower(Str::random(8)), 'name' => 'Gói thử', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $item = fn (array $with): int => (int) DB::table('billing_items')->insertGetId([
        'code' => 'cps.'.Str::lower(Str::random(10)), 'kind' => 'feature', 'recurrence' => 'monthly', 'scope' => 'site', ...$with,
    ]);
    $price = fn (int $item, int $vnd): int => (int) DB::table('billing_item_prices')->insertGetId([
        'item_id' => $item, 'effective_from' => now(), 'price_vnd' => $vnd,
    ]);

    $c = [
        'plan' => $item(['kind' => 'plan', 'plan_id' => $planRow()]),
        'custom' => $item(['kind' => 'plan', 'plan_id' => $planRow(), 'is_composition' => true]),
        'feature' => $item([]), 'feature2' => $item([]),
        'service' => $item(['kind' => 'service']),
        'account_feature' => $item(['scope' => 'account']),
    ];
    $c['plan_price'] = $price($c['plan'], 300_000);
    $c['feature_price'] = $price($c['feature'], 100_000);
    $c['feature2_price'] = $price($c['feature2'], 50_000);
    $c['service_price'] = $price($c['service'], 20_000);
    $c['account_feature_price'] = $price($c['account_feature'], 10_000);

    return $c;
}

/**
 * Adds a plan subscription of website A as the app: on the ready plan, pending, unless $with says otherwise.
 *
 * @param  array<string, int>  $c
 * @param  array<string, mixed>  $with
 */
function cpsSubscription(array $c, array $with = []): int
{
    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $c['plan'], 'kind' => 'plan',
        'quantity' => 1, 'cycle' => 'monthly', 'price_id' => $c['plan_price'], 'status' => 'pending', ...$with,
    ]);
}

/** @return array{current_period_start: mixed, current_period_end: mixed} */
function cpsPeriod(): array
{
    return ['current_period_start' => now(), 'current_period_end' => now()->addMonth()];
}

/**
 * Writes a set of $subscription as the app (in force, written by hand, unless $with says otherwise); returns its id.
 *
 * @param  array<string, mixed>  $with
 */
function cpsSet(int $subscription, array $with = []): int
{
    $state = $with['state'] ?? 'current';

    return (int) DB::table('subscription_item_sets')->insertGetId([
        'subscription_id' => $subscription, 'state' => $state, 'reason' => 'manual', 'ai_words' => 0, 'ai_images' => 0,
        'current_from' => $state === 'current' ? now() : null, ...$with,
    ]);
}

/**
 * Adds a line to set $set as the app: the first feature × 1 at its price unless $with says otherwise; its
 * net follows from its unit price, quantity and discount unless given.
 *
 * @param  array<string, int>  $c
 * @param  array<string, mixed>  $with
 */
function cpsLine(array $c, int $subscription, int $set, array $with = []): int
{
    $line = [
        'subscription_id' => $subscription, 'set_id' => $set, 'feature_item_id' => $c['feature'], 'price_id' => $c['feature_price'],
        'qty' => 1, 'unit_price_vnd' => 100_000, 'discount_vnd' => 0, 'tax_code' => 'vat', 'vat_rate_bp' => 1000, ...$with,
    ];

    return (int) DB::table('subscription_items')->insertGetId([
        'net_vnd' => $line['unit_price_vnd'] * $line['qty'] - $line['discount_vnd'], ...$line,
    ]);
}

/**
 * A subscription of website A on the custom plan, with a set in force holding $lines (the first feature ×
 * 1 unless given), all in one transaction; returns [subscription, set].
 *
 * @param  array<string, int>  $c
 * @param  array<string, mixed>  $with
 * @param  list<array<string, mixed>>|null  $lines
 * @return array{0: int, 1: int}
 */
function cpsCustom(array $c, array $with = [], ?array $lines = null): array
{
    return DB::transaction(function () use ($c, $with, $lines): array {
        $sub = cpsSubscription($c, ['item_id' => $c['custom'], 'price_id' => null, ...$with]);
        $set = cpsSet($sub);
        foreach ($lines ?? [[]] as $line) {
            cpsLine($c, $sub, $set, $line);
        }

        return [$sub, $set];
    });
}

/**
 * Opens a checkout of $subscription as the app, inside the caller's transaction, for $purpose: one line of
 * the first feature at 100 000 ₫ + 10 % tax. Returns its id.
 */
function cpsCheckout(array $c, int $subscription, string $purpose = 'upgrade'): int
{
    $id = (int) DB::table('billing_checkouts')->insertGetId([
        'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'tenant_id' => 1,
        'site_id' => DB::table('subscriptions')->where('id', $subscription)->value('site_id'), 'subscription_id' => $subscription,
        'purpose' => $purpose, 'cycle' => 'monthly', 'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1,
        'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3),
    ]);
    DB::table('billing_checkout_lines')->insert([
        'checkout_id' => $id, 'item_id' => $c['feature'], 'price_id' => $c['feature_price'], 'label' => 'Tiện ích', 'quantity' => 1,
        'unit_price_vnd' => 100_000, 'discount_vnd' => 0, 'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
    ]);

    return $id;
}

/** Pays checkout $id as the conditional apply does. */
function cpsPay(int $id): int
{
    return DB::update(<<<'SQL'
        update billing_checkouts
        set status = 'paid', gateway_ref = ?, received_vnd = amount_vnd, paid_at = now(), applied_at = now(), updated_at = now()
        where id = ? and status in ('open', 'expired') and applied_at is null
        SQL, ['FT'.Str::upper(Str::random(8)), $id]);
}

/**
 * An upgrade of $subscription waiting on its checkout: the checkout and a staged set holding the first
 * feature, in one transaction. Returns [checkout, set].
 *
 * @return array{0: int, 1: int}
 */
function cpsStaged(array $c, int $subscription, string $purpose = 'upgrade'): array
{
    return DB::transaction(function () use ($c, $subscription, $purpose): array {
        $checkout = cpsCheckout($c, $subscription, $purpose);
        $set = cpsSet($subscription, ['state' => 'staged', 'reason' => 'upgrade', 'checkout_id' => $checkout]);
        cpsLine($c, $subscription, $set);

        return [$checkout, $set];
    });
}

it('marks one plan item at most as the custom plan, which has no price of its own and stays the custom plan', function (): void {
    $c = cpsCatalog();
    $admin = DB::connection('pgsql_admin');
    $item = fn (array $with): Closure => fn () => DB::table('billing_items')->insert([
        'code' => 'cps.'.Str::lower(Str::random(10)), 'recurrence' => 'monthly', 'scope' => 'site', ...$with,
    ]);

    $plan = (int) $admin->table('plans')->insertGetId(['key' => 'cps-second', 'name' => 'Gói thứ hai', 'created_at' => now(), 'updated_at' => now()]);

    expect(cpsFailure($item(['kind' => 'plan', 'plan_id' => $plan, 'is_composition' => true])))->toBe('23505')  // one only
        ->and(cpsFailure($item(['kind' => 'feature', 'is_composition' => true])))->toBe('23514')           // a plan item
        ->and(cpsFailure(fn () => DB::table('billing_item_prices')->insert(['item_id' => $c['custom'], 'effective_from' => now()->addDay(), 'price_vnd' => 1])))->toBe('23514')
        ->and(cpsFailure(fn () => $admin->table('billing_item_prices')->insert(['item_id' => $c['custom'], 'effective_from' => now()->addDay(), 'price_vnd' => 1])))->toBe('23514')
        ->and(cpsFailure(fn () => DB::table('billing_items')->where('id', $c['custom'])->update(['is_composition' => false])))->toBe('23514')
        ->and(cpsFailure(fn () => $admin->table('billing_items')->where('id', $c['plan'])->update(['is_composition' => true])))->toBe('23514')
        ->and(DB::table('billing_items')->where('is_composition', true)->pluck('id')->all())->toBe([$c['custom']])
        ->and(DB::table('billing_items')->where('id', $c['feature'])->value('is_composition'))->toBeFalse();   // false unless set
});

it('runs a subscription on the custom plan with no price, monthly, and only with a set in force', function (): void {
    $c = cpsCatalog();

    expect(cpsFailure(fn () => cpsSubscription($c, ['item_id' => $c['custom'], 'price_id' => $c['plan_price']])))->toBe('23514')
        ->and(cpsFailure(fn () => cpsSubscription($c, ['price_id' => null])))->toBe('23514')                   // a ready plan names its price
        ->and(cpsFailure(fn () => cpsCustom($c, ['cycle' => 'yearly'])))->toBe('23514')
        ->and(cpsMessage(fn () => cpsSubscription($c, ['item_id' => $c['custom'], 'price_id' => null])))
        ->toContain('holds a set in force exactly when it is on the custom plan')                       // at commit
        ->and(DB::table('subscriptions')->count())->toBe(0);

    [$sub, $set] = cpsCustom($c, ['status' => 'active', ...cpsPeriod()], [[], ['feature_item_id' => $c['feature2'], 'price_id' => $c['feature2_price'], 'unit_price_vnd' => 50_000, 'qty' => 3]]);
    expect(DB::table('subscription_items')->where('set_id', $set)->orderBy('feature_item_id')->pluck('net_vnd')->all())->toBe([100_000, 150_000])
        ->and(cpsFailure(fn () => DB::table('subscriptions')->where('id', $sub)->update(['price_id' => $c['plan_price']])))->toBe('23514')
        ->and(cpsFailure(fn () => DB::table('subscriptions')->where('id', $sub)->update(['cycle' => 'yearly'])))->toBe('23514')
        // leaving the custom plan for the ready one at once: its set in force must go too
        ->and(cpsMessage(fn () => DB::table('subscriptions')->where('id', $sub)->update(['item_id' => $c['plan'], 'price_id' => $c['plan_price']])))
        ->toContain('holds a set in force exactly when it is on the custom plan')
        ->and(cpsFailure(fn () => DB::transaction(function () use ($c, $sub, $set): void {
            DB::table('subscription_item_sets')->where('id', $set)->update(['state' => 'retired', 'retired_at' => now()]);
            DB::table('subscriptions')->where('id', $sub)->update(['item_id' => $c['plan'], 'price_id' => $c['plan_price']]);
        })))->toBeNull();

    // an ended subscription keeps the sets it had, and needs none
    $ended = cpsCustom($c, ['site_id' => 2, 'status' => 'active', ...cpsPeriod()])[0];
    expect(cpsFailure(fn () => DB::table('subscriptions')->where('id', $ended)->update(['status' => 'cancelled'])))->toBeNull()
        ->and(DB::table('subscription_item_sets')->where('subscription_id', $ended)->value('state'))->toBe('current');
});

it('moves a plan to the custom plan at the next period only with a next set, monthly', function (): void {
    $c = cpsCatalog();
    $sub = cpsSubscription($c, ['status' => 'active', ...cpsPeriod()]);
    $next = fn (array $values, bool $withSet = true): Closure => fn () => DB::transaction(function () use ($c, $sub, $values, $withSet): void {
        DB::table('subscriptions')->where('id', $sub)->update($values);
        if ($withSet) {
            cpsLine($c, $sub, cpsSet($sub, ['state' => 'next', 'reason' => 'downgrade']));
        }
    });

    expect(cpsMessage($next(['next_item_id' => $c['custom']], false)))->toContain('holds a next set exactly when it moves to the custom plan')
        ->and(cpsFailure($next(['next_item_id' => $c['custom'], 'next_cycle' => 'yearly'])))->toBe('23514')
        ->and(cpsMessage(fn () => DB::transaction(fn () => cpsLine($c, $sub, cpsSet($sub, ['state' => 'next', 'reason' => 'downgrade'])))))
        ->toContain('does not move to the custom plan')                                                // no next item yet
        ->and(cpsFailure($next(['next_item_id' => $c['custom']])))->toBeNull()
        ->and(DB::table('subscription_item_sets')->where('subscription_id', $sub)->pluck('state')->all())->toBe(['next'])
        ->and(cpsFailure(fn () => DB::transaction(fn () => cpsLine($c, $sub, cpsSet($sub, ['state' => 'next', 'reason' => 'downgrade'])))))->toBe('23505'); // one next set
});

it('keeps a line to a live price in force of a monthly website feature, at its unit price and tax', function (): void {
    $c = cpsCatalog();
    $soon = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $c['feature2'], 'effective_from' => now()->addDays(3), 'price_vnd' => 70_000]);
    $cancelled = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $c['feature2'], 'effective_from' => now()->addDays(4), 'price_vnd' => 80_000]);
    DB::table('billing_item_prices')->where('id', $cancelled)->update(['cancelled_at' => now()]);
    $line = fn (array $with): Closure => fn () => cpsCustom($c, [], [$with]);

    expect(cpsFailure($line([])))->toBeNull();
    DB::connection('pgsql_admin')->statement('truncate subscriptions restart identity cascade');

    expect(cpsFailure($line(['feature_item_id' => $c['service'], 'price_id' => $c['service_price'], 'unit_price_vnd' => 20_000])))->toBe('23514')       // not a feature
        ->and(cpsFailure($line(['feature_item_id' => $c['account_feature'], 'price_id' => $c['account_feature_price'], 'unit_price_vnd' => 10_000])))->toBe('23514') // not a website's
        ->and(cpsFailure($line(['price_id' => $c['feature2_price']])))->toBe('23514')                                      // another item's price
        ->and(cpsFailure($line(['feature_item_id' => $c['feature2'], 'price_id' => $soon, 'unit_price_vnd' => 70_000])))->toBe('23514') // not in force
        ->and(cpsFailure($line(['feature_item_id' => $c['feature2'], 'price_id' => $cancelled, 'unit_price_vnd' => 80_000])))->toBe('23514')
        ->and(cpsFailure($line(['unit_price_vnd' => 90_000])))->toBe('23514')                                              // not the price's unit
        ->and(cpsFailure($line(['vat_rate_bp' => 800])))->toBe('23514')                                                     // not the price's tax
        ->and(cpsFailure($line(['tax_code' => 'exempt', 'vat_rate_bp' => 0])))->toBe('23514')
        ->and(cpsFailure($line(['net_vnd' => 99_000])))->toBe('23514')                                                      // net = unit × qty − discount
        ->and(cpsFailure($line(['discount_vnd' => 100_001])))->toBe('23514')
        ->and(cpsFailure($line(['qty' => 0])))->toBe('23514')
        ->and(cpsFailure($line(['qty' => 21])))->toBe('23514')
        ->and(cpsFailure(fn () => cpsCustom($c, [], [[], []])))->toBe('23505')                                              // one line per feature
        ->and(cpsFailure(fn () => cpsCustom($c, [], [])))->toBe('23514')                                                    // a set holds a feature
        ->and(DB::table('subscriptions')->count())->toBe(0);
});

it('adds lines only in the transaction that writes their set, and never changes or removes one', function (): void {
    $c = cpsCatalog();
    [$sub, $set] = cpsCustom($c, ['status' => 'active', ...cpsPeriod()]);
    $admin = DB::connection('pgsql_admin');
    $lines = fn ($connection = null) => DB::connection($connection)->table('subscription_items')->where('set_id', $set);

    expect(cpsMessage(fn () => cpsLine($c, $sub, $set, ['feature_item_id' => $c['feature2'], 'price_id' => $c['feature2_price'], 'unit_price_vnd' => 50_000])))
        ->toContain('was written by an earlier transaction')
        ->and(cpsFailure(fn () => $lines()->update(['qty' => 2])))->toBe('42501')
        ->and(cpsFailure(fn () => $lines()->update(['updated_at' => now()])))->toBe('42501')
        ->and(cpsFailure(fn () => $lines('pgsql_admin')->update(['qty' => 2, 'net_vnd' => 200_000])))->toBe('23514')   // for every writer
        ->and(cpsFailure(fn () => $lines()->delete()))->toBe('42501')
        ->and(cpsFailure(fn () => $lines('pgsql_admin')->delete()))->toBe('23514')
        ->and(cpsFailure(fn () => $admin->table('subscription_item_sets')->where('id', $set)->delete()))->toBe('23514')
        ->and($lines()->count())->toBe(1);

    // a line names its set's own subscription
    $other = cpsCustom($c, ['site_id' => 2, 'status' => 'active', ...cpsPeriod()])[0];
    expect(cpsMessage(fn () => DB::transaction(function () use ($c, $sub, $other): void {
        DB::table('subscription_item_sets')->where('subscription_id', $sub)->update(['state' => 'retired', 'retired_at' => now()]);
        cpsLine($c, $other, cpsSet($sub));
    })))->toContain('is not a set of subscription');

    $admin->table('subscriptions')->where('id', $sub)->delete();                                        // they go with it
    expect(DB::table('subscription_item_sets')->where('subscription_id', $sub)->count())->toBe(0)
        ->and(DB::table('subscription_items')->where('subscription_id', $sub)->count())->toBe(0);
});

it('adds a line neither to a set retired in its own transaction nor to a set in force under a ready plan', function (): void {
    $c = cpsCatalog();
    [$sub] = cpsCustom($c, ['status' => 'active', ...cpsPeriod()]);
    $ready = cpsSubscription($c, ['site_id' => 2, 'status' => 'active', ...cpsPeriod()]);
    $retired = 0;

    $message = cpsMessage(function () use ($c, $sub, &$retired): void {
        DB::transaction(function () use ($c, $sub, &$retired): void {
            DB::table('subscription_item_sets')->where('subscription_id', $sub)->update(['state' => 'retired', 'retired_at' => now()]);
            $retired = cpsSet($sub);
            cpsLine($c, $sub, $retired);
            DB::table('subscription_item_sets')->where('id', $retired)->update(['state' => 'retired', 'retired_at' => now()]);
            cpsLine($c, $sub, $retired, ['feature_item_id' => $c['feature2'], 'price_id' => $c['feature2_price'], 'unit_price_vnd' => 50_000]);
        });
    });

    expect($retired)->toBeGreaterThan(0)
        ->and($message)->toContain("set {$retired} is retired, its items are fixed")
        ->and(cpsMessage(fn () => DB::transaction(fn () => cpsLine($c, $ready, cpsSet($ready)))))
        ->toContain("subscription {$ready} is not on the custom plan, set")
        ->and(DB::table('subscription_item_sets')->count())->toBe(1)
        ->and(DB::table('subscription_items')->count())->toBe(1);
});

it('keeps a set to a running plan subscription, born staged, next or current, and what it holds for good', function (): void {
    $c = cpsCatalog();
    [$sub, $set] = cpsCustom($c, ['status' => 'active', ...cpsPeriod()]);
    $admin = DB::connection('pgsql_admin');
    $service = (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $c['service'], 'kind' => 'service',
        'quantity' => 1, 'cycle' => 'monthly', 'price_id' => $c['service_price'], 'status' => 'pending',
    ]);
    $ended = cpsSubscription($c, ['site_id' => 2, 'status' => 'cancelled', ...cpsPeriod()]);
    $born = fn (int $subscription, array $with): Closure => fn () => DB::transaction(fn () => cpsLine($c, $subscription, cpsSet($subscription, $with)));
    $set1 = fn (array $values, $connection = null): Closure => fn () => DB::connection($connection)->table('subscription_item_sets')->where('id', $set)->update($values);

    expect(cpsFailure($born($service, [])))->toBe('23514')                                              // not a plan
        ->and(cpsFailure($born($ended, [])))->toBe('23514')                                             // ended
        ->and(cpsFailure($born($sub, ['state' => 'retired', 'retired_at' => now()])))->toBe('23514')
        ->and(cpsFailure($born($sub, ['state' => 'next', 'current_from' => now()])))->toBe('23514')
        ->and(cpsFailure($born($sub, ['state' => 'staged'])))->toBe('23514')                            // only an upgrade waits
        ->and(cpsFailure($born($sub, ['reason' => 'renewal'])))->toBe('23514')                          // a renewal names the set it replaces
        ->and(cpsFailure($born($sub, ['ai_words' => -1])))->toBe('23514')
        ->and(cpsFailure($born($sub, ['state' => 'next', 'reason' => 'upgrade', 'checkout_id' => null])))->toBe('23514')
        ->and(cpsMessage($born($sub, ['state' => 'next', 'reason' => 'renewal', 'replaces_set_id' => $set])))->toContain('a renewal set is born current, not next')
        ->and(cpsMessage($born($sub, ['reason' => 'downgrade'])))->toContain('a downgrade set is born next, not current')
        ->and(cpsFailure($set1(['ai_words' => 5])))->toBe('42501')
        ->and(cpsFailure($set1(['ai_words' => 5], 'pgsql_admin')))->toBe('23514')
        ->and(cpsFailure($set1(['reason' => 'downgrade'], 'pgsql_admin')))->toBe('23514')
        ->and(cpsFailure($set1(['subscription_id' => $ended], 'pgsql_admin')))->toBe('23514')
        ->and(cpsFailure($set1(['state' => 'next'])))->toBe('23514')                                    // only forward
        ->and(cpsFailure($set1(['current_from' => now()->addDay()])))->toBe('23514')
        ->and(cpsMessage($set1(['state' => 'retired', 'retired_at' => now()])))->toContain('holds a set in force exactly when'); // at commit

    // the set it replaces is one of its own subscription's, whatever it is born for (the set in force
    // retired first, so nothing else stops it)
    $otherSet = cpsCustom($c, ['site_id' => 2])[1];
    $replacing = fn (array $with): Closure => fn () => DB::transaction(function () use ($c, $sub, $with): void {
        DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', 'current')->update(['state' => 'retired', 'retired_at' => now()]);
        cpsLine($c, $sub, cpsSet($sub, $with));
    });
    expect(cpsMessage($replacing(['replaces_set_id' => $otherSet])))->toContain("set {$otherSet} is not a set of subscription {$sub}")
        ->and(cpsMessage($replacing(['reason' => 'renewal', 'replaces_set_id' => $otherSet])))->toContain("set {$otherSet} is not a set of subscription {$sub}");

    // created_xact, created_at, and the marks of the transaction that retires a set, are the database's,
    // whatever the writer sends
    [$xact, $start, $id] = DB::transaction(function () use ($c, $sub): array {
        DB::table('subscription_item_sets')->where('subscription_id', $sub)->update(['state' => 'retired', 'retired_at' => now()->subYear()]);
        $id = cpsSet($sub, ['created_xact' => '1', 'created_at' => now()->subYear()]);
        cpsLine($c, $sub, $id);

        return [DB::scalar('select pg_current_xact_id()::text'), DB::scalar('select now()::text'), $id];
    });
    expect(DB::selectOne('select created_xact::text as xact, created_at::text as at from subscription_item_sets where id = ?', [$id]))
        ->toEqual((object) ['xact' => $xact, 'at' => $start])
        ->and(DB::selectOne('select retired_xact::text as xact, retired_at::text as at from subscription_item_sets where id = ?', [$set]))
        ->toEqual((object) ['xact' => $xact, 'at' => $start])
        ->and(cpsFailure(fn () => DB::table('subscription_item_sets')->where('id', $id)->update(['retired_xact' => $xact])))->toBe('42501')
        ->and(cpsFailure(fn () => DB::connection('pgsql_admin')->table('subscription_item_sets')->where('id', $id)->update(['retired_xact' => $xact])))->toBe('23514')
        ->and(cpsFailure($set1(['state' => 'current', 'retired_at' => null, 'current_from' => now()])))->toBe('23514')  // retired for good
        ->and(cpsFailure($set1(['updated_at' => now()])))->toBeNull()
        ->and(DB::table('subscription_item_sets')->where('subscription_id', $sub)->orderBy('id')->pluck('state')->all())->toBe(['retired', 'current']);
});

it('waits for an upgrade\'s payment on a checkout of the same subscription opened with it, in force only once paid', function (): void {
    $c = cpsCatalog();
    $sub = cpsSubscription($c, ['status' => 'active', ...cpsPeriod()]);
    $other = cpsSubscription($c, ['site_id' => 2]);
    $stagedOn = fn (int $checkout): Closure => fn () => DB::transaction(function () use ($c, $sub, $checkout): void {
        cpsLine($c, $sub, cpsSet($sub, ['state' => 'staged', 'reason' => 'upgrade', 'checkout_id' => $checkout]));
    });
    // still open and the subscription's own, but opened by an earlier transaction
    $open = DB::transaction(fn () => cpsCheckout($c, $sub));
    $earlier = cpsMessage($stagedOn($open));
    DB::table('billing_checkouts')->where('id', $open)->update(['status' => 'cancelled']);              // one open checkout at a time

    expect($earlier)->toContain("checkout {$open} is not a checkout of subscription {$sub} opened in this transaction")
        ->and(cpsMessage(fn () => cpsStaged($c, $sub, 'renew')))->toContain('a upgrade set is not paid by a renew checkout')
        ->and(cpsMessage(fn () => DB::transaction(function () use ($c, $sub, $other): void {
            $checkout = cpsCheckout($c, $other);
            cpsLine($c, $sub, cpsSet($sub, ['state' => 'staged', 'reason' => 'upgrade', 'checkout_id' => $checkout]));
        })))->toContain("is not a checkout of subscription {$sub} opened in this transaction")     // another subscription's
        ->and(cpsMessage(fn () => DB::transaction(function () use ($c, $sub): void {
            $checkout = cpsCheckout($c, $sub);
            cpsLine($c, $sub, cpsSet($sub, ['state' => 'current', 'reason' => 'upgrade', 'checkout_id' => $checkout]));
        })))->toContain('a set waits for a payment exactly when it is an upgrade');                    // an upgrade is born staged

    [$checkout, $set] = cpsStaged($c, $sub, 'addon');
    $intoForce = fn (): Closure => fn () => DB::transaction(function () use ($c, $sub, $set, $checkout): void {
        cpsPay($checkout);
        DB::table('subscription_item_sets')->where('id', $set)->update(['state' => 'current', 'current_from' => now()]);
        DB::table('subscriptions')->where('id', $sub)->update(['item_id' => $c['custom'], 'price_id' => null]);
    });

    expect(DB::table('subscription_item_sets')->where('id', $set)->value('state'))->toBe('staged')
        ->and(cpsMessage(fn () => DB::table('subscription_item_sets')->where('id', $set)->update(['state' => 'current', 'current_from' => now()])))
        ->toContain('only once checkout')
        ->and(cpsMessage(fn () => cpsPay($checkout)))->toContain('waits on a checkout that is no longer to be paid')       // paid: it takes effect then
        ->and(cpsMessage(fn () => DB::table('billing_checkouts')->where('id', $checkout)->update(['status' => 'cancelled'])))
        ->toContain('waits on a checkout that is no longer to be paid')
        ->and(cpsFailure($intoForce()))->toBeNull()
        ->and(DB::table('subscriptions')->where('id', $sub)->first(['item_id', 'price_id']))->toEqual((object) ['item_id' => $c['custom'], 'price_id' => null])
        ->and(DB::table('subscription_item_sets')->where('id', $set)->value('state'))->toBe('current');

    // a checkout given up retires the set it carried, in the same transaction
    DB::table('subscriptions')->where('id', $other)->update(['status' => 'cancelled']);
    $later = cpsCustom($c, ['site_id' => 2, 'status' => 'active', ...cpsPeriod()])[0];
    [$checkout2, $set2] = cpsStaged($c, $later);
    expect(cpsFailure(fn () => DB::transaction(function () use ($checkout2, $set2): void {
        DB::table('billing_checkouts')->where('id', $checkout2)->update(['status' => 'cancelled']);
        DB::table('subscription_item_sets')->where('id', $set2)->update(['state' => 'retired', 'retired_at' => now()]);
    })))->toBeNull();
});

it('sells a new custom plan on a checkout opened with its set, for a subscription not yet paid', function (): void {
    $c = cpsCatalog();
    $new = fn (array $with, string $purpose = 'new'): Closure => fn () => DB::transaction(function () use ($c, $with, $purpose): void {
        $sub = cpsSubscription($c, ['item_id' => $c['custom'], 'price_id' => null, ...$with]);
        $checkout = cpsCheckout($c, $sub, $purpose);
        cpsLine($c, $sub, cpsSet($sub, ['reason' => 'new', 'checkout_id' => $checkout]));
    });

    expect(cpsFailure($new([], 'upgrade')))->toBe('23514')
        ->and(cpsFailure($new(['status' => 'active', ...cpsPeriod()])))->toBe('23514')                    // already paid
        ->and(cpsFailure(fn () => DB::transaction(function () use ($c): void {                            // a new sale names its checkout
            $sub = cpsSubscription($c, ['item_id' => $c['custom'], 'price_id' => null]);
            cpsLine($c, $sub, cpsSet($sub, ['reason' => 'new']));
        })))->toBe('23514')
        ->and(cpsFailure($new([])))->toBeNull()
        ->and(DB::table('subscription_item_sets')->value('reason'))->toBe('new');
});

it('renews a set at the quantity and discount it held, and at its price unless a newer renewal price is in force', function (): void {
    $c = cpsCatalog();
    [$sub, $held] = cpsCustom($c, ['status' => 'active', ...cpsPeriod()], [['qty' => 2, 'discount_vnd' => 30_000]]);
    $renew = fn (array $line, ?int $replaces = null): Closure => fn () => DB::transaction(function () use ($c, $sub, $held, $line, $replaces): void {
        DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', 'current')->update(['state' => 'retired', 'retired_at' => now()]);
        cpsLine($c, $sub, cpsSet($sub, ['reason' => 'renewal', 'replaces_set_id' => $replaces ?? $held]), ['qty' => 2, 'discount_vnd' => 30_000, ...$line]);
    });
    // to the microsecond: the catalog's prices started at the whole second (a date binding drops the fraction)
    $newOnly = (int) DB::connection('pgsql_admin')->table('billing_item_prices')->insertGetId(['item_id' => $c['feature'], 'effective_from' => now()->format('Y-m-d H:i:s.uP'), 'price_vnd' => 90_000, 'apply_to' => 'new_only']);

    expect(cpsFailure($renew(['qty' => 3])))->toBe('23514')
        ->and(cpsFailure($renew(['discount_vnd' => 0])))->toBe('23514')
        ->and(cpsFailure($renew(['discount_vnd' => 20_000])))->toBe('23514')
        ->and(cpsFailure($renew(['feature_item_id' => $c['feature2'], 'price_id' => $c['feature2_price'], 'unit_price_vnd' => 50_000])))->toBe('23514') // not held
        ->and(cpsFailure($renew(['price_id' => $newOnly, 'unit_price_vnd' => 90_000])))->toBe('23514')              // a price for new sales only
        ->and(cpsFailure($renew([])))->toBeNull();

    // a newer renewal price is taken, the discount capped at the new amount
    $renewal = (int) DB::connection('pgsql_admin')->table('billing_item_prices')->insertGetId(['item_id' => $c['feature'], 'effective_from' => now()->format('Y-m-d H:i:s.uP'), 'price_vnd' => 10_000]);
    $current = (int) DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', 'current')->value('id');
    expect(cpsFailure($renew(['price_id' => $renewal, 'unit_price_vnd' => 10_000, 'discount_vnd' => 30_000], $current)))->toBe('23514')
        ->and(cpsFailure($renew(['price_id' => $renewal, 'unit_price_vnd' => 10_000, 'discount_vnd' => 20_000], $current)))->toBeNull()
        ->and(DB::table('subscription_items')->where('subscription_id', $sub)->orderBy('id')->pluck('net_vnd')->all())->toBe([170_000, 170_000, 0])
        // the first set again, retired two renewals ago: it would undo the 10 000 renewal price at 100 000
        ->and(cpsMessage($renew([], $held)))->toContain("a renewal replaces the set in force or the next set, retired in its own transaction, not set {$held}")
        ->and(cpsMessage($renew([], $current)))->toContain("not set {$current}");
    // the set in force, not retired first
    $inForce = (int) DB::table('subscription_item_sets')->where('subscription_id', $sub)->where('state', 'current')->value('id');
    expect(cpsMessage(fn () => DB::transaction(fn () => cpsSet($sub, ['reason' => 'renewal', 'replaces_set_id' => $inForce]))))
        ->toContain("not set {$inForce}")
        ->and(DB::table('subscription_item_sets')->where('subscription_id', $sub)->count())->toBe(3);
});

it('renews the set in force or the next one, retired in the same transaction, with every feature it holds', function (): void {
    $c = cpsCatalog();
    $two = [[], ['feature_item_id' => $c['feature2'], 'price_id' => $c['feature2_price'], 'unit_price_vnd' => 50_000]];
    [$sub, $held] = cpsCustom($c, ['status' => 'active', ...cpsPeriod()], $two);
    $renewal = fn (int $replaces, array $lines, array $leaving = ['current', 'next']): Closure => fn () => DB::transaction(function () use ($c, $sub, $replaces, $lines, $leaving): void {
        DB::table('subscription_item_sets')->where('subscription_id', $sub)->whereIn('state', $leaving)->update(['state' => 'retired', 'retired_at' => now()]);
        DB::table('subscriptions')->where('id', $sub)->update(['next_item_id' => null]);
        $set = cpsSet($sub, ['reason' => 'renewal', 'replaces_set_id' => $replaces]);
        foreach ($lines as $line) {
            cpsLine($c, $sub, $set, $line);
        }
    });

    expect(cpsMessage($renewal($held, [[]])))->toContain('drops a feature the set it replaces holds')                 // at commit
        ->and(cpsFailure($renewal($held, $two)))->toBeNull();

    // a downgrade waiting for the next period: the renewal that opens that period holds what it holds
    $next = DB::transaction(function () use ($c, $sub): int {
        DB::table('subscriptions')->where('id', $sub)->update(['next_item_id' => $c['custom']]);
        $set = cpsSet($sub, ['state' => 'next', 'reason' => 'downgrade']);
        cpsLine($c, $sub, $set);

        return $set;
    });
    expect(cpsMessage($renewal($next, $two)))->toContain("at the quantity set {$next} holds")                     // not in the next set
        ->and(cpsFailure($renewal($next, [[]])))->toBeNull()
        ->and(DB::table('subscription_item_sets')->where('subscription_id', $sub)->orderBy('id')->pluck('state')->all())
        ->toBe(['retired', 'retired', 'retired', 'current'])
        ->and(DB::table('subscription_item_sets')->where('state', 'retired')->whereNull('retired_xact')->count())->toBe(0);

    // an upgrade never paid is not a set to renew, even retired in the same transaction
    [$checkout, $staged] = cpsStaged($c, $sub);
    expect(cpsMessage($renewal($staged, [[]], ['current', 'staged'])))->toContain("not set {$staged}")
        ->and(DB::table('subscription_item_sets')->where('id', $staged)->value('state'))->toBe('staged')
        ->and(DB::table('billing_checkouts')->where('id', $checkout)->value('status'))->toBe('open');
});

it('renews the set due to hold the period it opens: the downgrade waiting, else the set that came into force last', function (): void {
    $c = cpsCatalog();
    $two = [[], ['feature_item_id' => $c['feature2'], 'price_id' => $c['feature2_price'], 'unit_price_vnd' => 50_000]];
    $renewal = fn (int $sub, int $replaces, array $leaving, array $lines): Closure => fn () => DB::transaction(function () use ($c, $sub, $replaces, $leaving, $lines): void {
        DB::table('subscription_item_sets')->where('subscription_id', $sub)->whereIn('state', $leaving)->update(['state' => 'retired', 'retired_at' => now()]);
        if (in_array('next', $leaving, true)) {
            DB::table('subscriptions')->where('id', $sub)->update(['next_item_id' => null]);
        }
        $set = cpsSet($sub, ['reason' => 'renewal', 'replaces_set_id' => $replaces]);
        foreach ($lines as $line) {
            cpsLine($c, $sub, $set, $line);
        }
    });

    // a downgrade waiting: the set in force holds two features, the next set one
    [$sub, $inForce] = cpsCustom($c, ['status' => 'active', ...cpsPeriod()], $two);
    $next = DB::transaction(function () use ($c, $sub): int {
        DB::table('subscriptions')->where('id', $sub)->update(['next_item_id' => $c['custom']]);
        $set = cpsSet($sub, ['state' => 'next', 'reason' => 'downgrade']);
        cpsLine($c, $sub, $set);

        return $set;
    });
    expect(cpsMessage($renewal($sub, $inForce, ['current'], $two)))                                        // the next set left waiting
        ->toContain("a renewal of subscription {$sub} waits until its next set {$next} is retired and named")
        ->and(cpsMessage($renewal($sub, $inForce, ['current', 'next'], $two)))                              // both retired: the feature removed billed again
        ->toContain("a renewal replaces set {$next}, the one due to hold the period it opens, not set {$inForce}")
        ->and(cpsFailure($renewal($sub, $next, ['current', 'next'], [[]])))->toBeNull()
        ->and(DB::table('subscription_item_sets')->where('subscription_id', $sub)->orderBy('id')->pluck('state')->all())
        ->toBe(['retired', 'retired', 'current']);

    // a paid upgrade over the set in force, both retired in the renewal's transaction: the upgrade holds two
    // features, the set it replaced one
    [$sub2, $replaced] = cpsCustom($c, ['site_id' => 2, 'status' => 'active', ...cpsPeriod()]);
    [$checkout, $upgrade] = DB::transaction(function () use ($c, $sub2, $two): array {
        $checkout = cpsCheckout($c, $sub2);
        $set = cpsSet($sub2, ['state' => 'staged', 'reason' => 'upgrade', 'checkout_id' => $checkout]);
        foreach ($two as $line) {
            cpsLine($c, $sub2, $set, $line);
        }

        return [$checkout, $set];
    });
    $afterUpgrade = fn (int $replaces, array $lines): Closure => fn () => DB::transaction(function () use ($c, $sub2, $checkout, $replaced, $upgrade, $replaces, $lines): void {
        cpsPay($checkout);
        DB::table('subscription_item_sets')->where('id', $replaced)->update(['state' => 'retired', 'retired_at' => now()]);
        DB::table('subscription_item_sets')->where('id', $upgrade)->update(['state' => 'current', 'current_from' => now()]);
        DB::table('subscription_item_sets')->where('id', $upgrade)->update(['state' => 'retired', 'retired_at' => now()]);
        $set = cpsSet($sub2, ['reason' => 'renewal', 'replaces_set_id' => $replaces]);
        foreach ($lines as $line) {
            cpsLine($c, $sub2, $set, $line);
        }
    });
    expect(cpsMessage($afterUpgrade($replaced, [[]])))                                                    // the feature the upgrade added dropped
        ->toContain("a renewal replaces set {$upgrade}, the one due to hold the period it opens, not set {$replaced}")
        ->and(DB::table('billing_checkouts')->where('id', $checkout)->value('status'))->toBe('open')
        ->and(cpsFailure($afterUpgrade($upgrade, $two)))->toBeNull()
        ->and(DB::table('subscription_item_sets')->where('subscription_id', $sub2)->orderBy('id')->pluck('state')->all())
        ->toBe(['retired', 'retired', 'current']);
});

it('never cancels a price a set of a running subscription holds', function (): void {
    $c = cpsCatalog();
    [$sub] = cpsCustom($c, ['status' => 'active', ...cpsPeriod()]);
    $admin = DB::connection('pgsql_admin');
    // a price in force is never cancelled (2110), so the dated-row guard goes for this one transaction
    $cancel = function () use ($admin, $c): ?string {
        $admin->beginTransaction();
        try {
            $admin->statement('alter table billing_item_prices disable trigger billing_item_prices_guard');

            return cpsMessage(fn () => $admin->table('billing_item_prices')->where('id', $c['feature_price'])->update(['cancelled_at' => now()]));
        } finally {
            $admin->rollBack();
        }
    };

    expect($cancel())->toContain('is held by a running subscription');
    DB::table('subscriptions')->where('id', $sub)->update(['status' => 'cancelled']);
    expect($cancel())->toBe('');                                                                         // an ended one does not hold it
});

it('locks the subscription a set is written under, so ending it waits', function (): void {
    $c = cpsCatalog();
    [$sub] = cpsCustom($c, ['status' => 'active', ...cpsPeriod()]);
    $admin = DB::connection('pgsql_admin');

    DB::beginTransaction();
    try {
        DB::table('subscription_item_sets')->where('subscription_id', $sub)->update(['state' => 'retired', 'retired_at' => now()]);
        cpsLine($c, $sub, cpsSet($sub));
        $failed = cpsFailure(fn () => $admin->transaction(function () use ($admin, $sub): void {
            $admin->statement("SET LOCAL lock_timeout = '300ms'");
            $admin->table('subscriptions')->where('id', $sub)->update(['status' => 'cancelled']);
        }));
    } finally {
        DB::rollBack();
    }

    expect($failed)->toBe('55P03');
});

it('is readable with no website context, and lets the app add sets and move their state only', function (): void {
    $c = cpsCatalog();
    cpsCustom($c, ['status' => 'active', ...cpsPeriod()]);
    $privileges = fn (string $table, string $privilege): array => collect(DB::connection('pgsql_admin')->select(
        'select column_name from information_schema.column_privileges where grantee = ? and table_name = ? and privilege_type = ? order by column_name',
        ['app_user', $table, $privilege],
    ))->pluck('column_name')->all();

    expect(DB::scalar("select coalesce(current_setting('app.current_site_id', true), '')"))->toBe('')
        ->and(DB::table('subscription_item_sets')->count())->toBe(1)
        ->and(DB::table('pg_class')->where('relname', 'subscription_item_sets')->value('relrowsecurity'))->toBeFalse()
        ->and($privileges('subscription_item_sets', 'UPDATE'))->toBe(['current_from', 'retired_at', 'state', 'updated_at'])
        ->and($privileges('subscription_items', 'UPDATE'))->toBe([])
        ->and(DB::connection('pgsql_admin')->scalar("select has_table_privilege('app_user', 'subscription_item_sets', 'DELETE')"))->toBeFalse()
        ->and(DB::connection('pgsql_admin')->scalar("select has_table_privilege('app_user', 'subscription_items', 'DELETE')"))->toBeFalse()
        ->and(DB::connection('pgsql_admin')->scalar("select has_table_privilege('app_user', 'subscription_item_sets', 'INSERT')"))->toBeTrue();
});

it('keeps the keys, indexes and guards it was built with', function (): void {
    $admin = DB::connection('pgsql_admin');
    $actions = collect($admin->select(<<<'SQL'
        select c.relname || '.' || a.attname || ' -> ' || p.relname as fk, con.confdeltype as action
        from pg_constraint con
        join pg_class c on c.oid = con.conrelid
        join pg_class p on p.oid = con.confrelid
        join pg_attribute a on a.attrelid = con.conrelid and a.attnum = con.conkey[1]
        where con.contype = 'f' and c.relname in ('subscription_item_sets', 'subscription_items')
        order by 1
        SQL))->pluck('action', 'fk')->all();
    $indexes = $admin->table('pg_indexes')->whereIn('tablename', ['subscription_item_sets', 'subscription_items'])->pluck('indexdef', 'indexname')->all();
    ksort($indexes);
    $config = $admin->table('pg_proc')->whereIn('proname', [
        'billing_item_price_composition_guard', 'billing_subscription_item_set_guard', 'billing_subscription_sets_complete',
        'billing_subscription_item_guard', 'billing_subscription_guard', 'billing_held_price_guard', 'billing_item_identity_guard',
    ])->orderBy('proname')->get(['proname', 'proconfig', 'prosecdef']);
    $deferred = $admin->table('pg_trigger')->where('tgdeferrable', true)->where('tginitdeferred', true)
        ->where('tgname', 'like', '%\\_complete')->pluck('tgname')->sort()->values()->all();

    expect($actions)->toBe([                                                                             // r = RESTRICT, c = CASCADE
        'subscription_item_sets.checkout_id -> billing_checkouts' => 'r',
        'subscription_item_sets.replaces_set_id -> subscription_item_sets' => 'r',
        'subscription_item_sets.subscription_id -> subscriptions' => 'c',
        'subscription_items.feature_item_id -> billing_items' => 'r',
        'subscription_items.price_id -> billing_item_prices' => 'r',
        'subscription_items.set_id -> subscription_item_sets' => 'c',
        'subscription_items.subscription_id -> subscriptions' => 'c',
    ])
        ->and(array_keys($indexes))->toBe([
            'subscription_item_sets_checkout_unique', 'subscription_item_sets_one_current', 'subscription_item_sets_one_next',
            'subscription_item_sets_pkey', 'subscription_item_sets_replaces_index', 'subscription_item_sets_subscription_index',
            'subscription_items_feature_index', 'subscription_items_pkey', 'subscription_items_price_index', 'subscription_items_set_unique',
            'subscription_items_subscription_index',
        ])
        ->and($indexes['subscription_items_set_unique'])->toBe('CREATE UNIQUE INDEX subscription_items_set_unique ON public.subscription_items USING btree (set_id, feature_item_id)')
        ->and((int) $admin->scalar("select count(*) from pg_constraint where conname = 'subscription_items_unique'"))->toBe(0)
        ->and($admin->scalar("select contype from pg_constraint where conname = 'subscription_items_set_unique'"))->toBe('u')
        ->and((int) $admin->scalar("select count(*) from pg_index i join pg_class c on c.oid = i.indexrelid where c.relname like 'subscription_item%' and not i.indisvalid"))->toBe(0)
        ->and($config->pluck('proconfig')->unique()->all())->toBe(['{"search_path=pg_catalog, pg_temp"}'])
        ->and($config->pluck('prosecdef')->unique()->all())->toBe([false])
        ->and($config->count())->toBe(7)
        ->and($deferred)->toBe(['billing_checkouts_sets_complete', 'subscription_item_sets_complete', 'subscription_items_complete', 'subscriptions_sets_complete']);
});

it('rolls back to the guards 2121, 2122, 2124 and 2126 wrote, file by file or 2127 alone, and builds again', function (): void {
    $admin = DB::connection('pgsql_admin');
    $guards = ['billing_held_price_guard', 'billing_item_identity_guard', 'billing_subscription_guard', 'billing_subscription_item_guard'];
    $bodies = fn (): array => $admin->table('pg_proc')->whereIn('proname', $guards)->orderBy('proname')->pluck('prosrc', 'proname')->all();
    $definitions = fn (): array => collect($guards)->mapWithKeys(fn (string $name): array => [
        $name => md5((string) $admin->scalar("select pg_get_functiondef('public.{$name}'::regproc)")),
    ])->all();
    // a body as the migration that wrote it defines it in up(), as Postgres keeps it (the heredoc's indent removed)
    $written = function (string $file, string $name): string {
        $source = (string) file_get_contents(database_path("migrations/{$file}.php"));
        expect(preg_match('/public function up\(\): void.*?FUNCTION public\.'.$name.'\(\) RETURNS trigger\n\s+LANGUAGE plpgsql[^\n]*AS \$fn\$(.*?)\$fn\$;/s', $source, $m))->toBe(1);

        return (string) preg_replace('/^ {12}/m', '', $m[1]);
    };
    $objects = fn (): array => [
        (int) $admin->scalar("select count(*) from pg_tables where schemaname = 'public' and tablename = 'subscription_item_sets'"),
        (int) $admin->scalar("select count(*) from pg_attribute where attrelid = 'public.subscription_items'::regclass and attname in ('set_id', 'price_id', 'unit_price_vnd', 'discount_vnd', 'net_vnd', 'tax_code', 'vat_rate_bp') and not attisdropped"),
        (int) $admin->scalar("select count(*) from pg_attribute where attrelid = 'public.billing_items'::regclass and attname = 'is_composition' and not attisdropped"),
        (int) $admin->scalar("select count(*) from pg_proc where proname in ('billing_item_price_composition_guard', 'billing_subscription_item_set_guard', 'billing_subscription_sets_complete')"),
        (string) $admin->scalar("select is_nullable from information_schema.columns where table_name = 'subscriptions' and column_name = 'price_id'"),
        (int) $admin->scalar("select count(*) from pg_constraint where conname = 'subscription_items_unique'"),
        $admin->scalar("select has_table_privilege('app_user', 'subscription_items', 'DELETE')"),
    ];
    $file = fn (string $name): object => require database_path("migrations/{$name}.php");
    $sets = $file('2127_01_01_000000_create_subscription_item_sets');
    $indexes = $file('2128_01_01_000000_index_subscription_items_by_set');
    $unique = $file('2129_01_01_000000_make_subscription_items_unique_per_set');
    $tiers = $file('2130_01_01_000000_create_billing_item_price_tiers');
    $run = function (object $migration, string $method): void {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_admin');
        try {
            $migration->withinTransaction ? DB::transaction(fn () => $migration->{$method}()) : $migration->{$method}();
        } finally {
            DB::setDefaultConnection($default);
        }
    };
    $built = [$definitions(), $objects()];

    // 2127's down() waits at most 5 s for its locks: read inside its transaction, which is then rolled back
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    $admin->beginTransaction();
    try {
        $sets->down();
        $timeout = $admin->scalar("select current_setting('lock_timeout')");
    } finally {
        $admin->rollBack();
        DB::setDefaultConnection($default);
    }

    // 2127 alone (what a test that rolls back an earlier file does), then each file as the migrator does
    try {
        customPlanSetsDown();
        $alone = [$bodies(), $definitions(), $objects()];
    } finally {
        customPlanSetsUp();
    }
    try {
        // first: the check of what a promotion took off a line reads the tiers' column, which would take it along
        billingPromotionsDown();
        $run($tiers, 'down');
        $run($unique, 'down');
        $run($indexes, 'down');
        $run($sets, 'down');
        $down = [$bodies(), $definitions(), $objects()];
    } finally {
        $run($sets, 'up');
    }

    // an index an interrupted CONCURRENTLY build left INVALID is dropped and built again
    $c = cpsCatalog();
    try {
        cpsCustom($c, [], [[], ['feature_item_id' => $c['feature2'], 'price_id' => $c['feature2_price'], 'unit_price_vnd' => 50_000]]);
        $interrupted = cpsFailure(fn () => $admin->statement('create unique index concurrently subscription_items_price_index on public.subscription_items ((true))'));
        $leftover = (int) $admin->scalar("select count(*) from pg_index where indexrelid = to_regclass('public.subscription_items_price_index') and not indisvalid");
    } finally {
        $run($indexes, 'up');
        $run($unique, 'up');
        $run($tiers, 'up');
        billingPromotionsUp();
    }

    expect($timeout)->toBe('5s')
        ->and($alone[0])->toBe([
            'billing_held_price_guard' => $written('2122_01_01_000000_create_billing_checkouts', 'billing_held_price_guard'),
            'billing_item_identity_guard' => $written('2126_01_01_000000_add_composition_role_to_billing_items', 'billing_item_identity_guard'),
            'billing_subscription_guard' => $written('2124_01_01_000000_harden_billing_guards', 'billing_subscription_guard'),
            'billing_subscription_item_guard' => $written('2121_01_01_000000_create_billing_accounts_and_subscriptions', 'billing_subscription_item_guard'),
        ])
        ->and($alone[2])->toBe([0, 0, 0, 0, 'NO', 1, true])
        ->and($down)->toBe($alone)
        ->and([$interrupted, $leftover])->toBe(['23505', 1])
        ->and((int) $admin->scalar("select count(*) from pg_index i join pg_class c on c.oid = i.indexrelid where c.relname like 'subscription_item%' and not i.indisvalid"))->toBe(0)
        ->and([$definitions(), $objects()])->toBe($built)
        ->and($built[1])->toBe([1, 7, 1, 3, 'YES', 0, false])
        ->and($admin->table('pg_constraint')->where('conname', 'billing_checkout_lines_promotion_discount_check')->count())->toBe(1)
        ->and(cpsFailure(fn () => cpsSubscription($c, ['site_id' => 2, 'item_id' => $c['custom'], 'price_id' => null])))->toBe('23514')   // the guards are back
        ->and(cpsFailure(fn () => cpsCustom($c, ['site_id' => 2])))->toBeNull();
});

it('takes the custom plan back with its sets, so the next build adds it again, and keeps it while a customer is on it', function (): void {
    $admin = DB::connection('pgsql_admin');
    $spec = CustomPlan::fromArray(BillingCatalogSeeder::data()['composition_plan']);
    $marker = fn (): array => [
        $admin->table('plans')->where('key', 'custom')->count(),
        $admin->table('billing_items')->where('code', 'plan.custom')->count(),
    ];
    // 2127's down() (what the rollback of the three files ends with), then the three up() again
    $round = function () use ($marker): array {
        try {
            customPlanSetsDown();

            return $marker();
        } finally {
            customPlanSetsUp();
        }
    };

    expect($spec->addIfMissing())->toBeTrue()
        ->and($round())->toBe([0, 0])
        ->and($spec->addIfMissing())->toBeTrue()                                                     // its key and code are free again
        ->and($marker())->toBe([1, 1])
        ->and($round())->toBe([0, 0])
        ->and($spec->addIfMissing())->toBeTrue();

    // it locks every table its check reads before checking, so nothing names the plan between the check
    // and the delete (each would be emptied or removed with the plans row); rolled back here
    $admin->beginTransaction();
    try {
        customPlanSetsDown();
        $locked = array_column($admin->select(<<<'SQL'
            select c.relname from pg_locks l join pg_class c on c.oid = l.relation
            where l.pid = pg_backend_pid() and l.granted and l.mode = 'ShareRowExclusiveLock'
                and c.relname in ('tenants', 'plan_features', 'ai_plan_economics', 'ai_task_routes')
            order by c.relname
            SQL), 'relname');
    } finally {
        $admin->rollBack();
    }
    expect($locked)->toBe(['ai_plan_economics', 'ai_task_routes', 'plan_features', 'tenants'])
        ->and($marker())->toBe([1, 1]);

    // a customer on it: the rollback stops, and takes nothing back
    $planId = (int) $admin->table('plans')->where('key', 'custom')->value('id');
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $planId]);
    try {
        $refused = cpsMessage(fn () => customPlanSetsDown());
    } finally {
        if (! Schema::connection('pgsql_admin')->hasTable('subscription_item_sets')) {
            customPlanSetsUp();
        }
        $admin->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    }

    expect($refused)->toContain("plan {$planId} (the custom plan) is in use, it is not rolled back")
        // nothing is taken back, the AI credit lots included: a later test in the same lane reads them
        ->and(Schema::connection('pgsql_admin')->hasTable('ai_credit_lots'))->toBeTrue()
        ->and($marker())->toBe([1, 1])
        ->and($admin->table('billing_items')->where('code', 'plan.custom')->value('is_composition'))->toBeTrue();
});

it('lets the release check prove subscription_items empty before the columns go NOT NULL', function (): void {
    // the release file's check, verbatim: 0 on an install with no line, so 2127 adds NOT NULL columns safely
    $sql = 'select count(*) from subscription_items';
    expect((int) DB::connection('pgsql_admin')->scalar($sql))->toBe(0);
    $c = cpsCatalog();
    cpsCustom($c);
    expect((int) DB::connection('pgsql_admin')->scalar($sql))->toBe(1);
});
