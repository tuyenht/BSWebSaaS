<?php

declare(strict_types=1);

use App\Modules\Billing\Support\OrderSubject;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * What an order buys, in one wording for every screen (OrderSubject): a plan bought, renewed or moved up to
 * by its catalog name, a custom plan as such, an add-on by what it adds to the features held, services by
 * their lines; many orders with a fixed number of queries.
 */

beforeEach(function (): void {
    osuReset();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->where('key', 'biz')->update(['is_active' => true]);
});

afterEach(function (): void {
    osuReset();
});

function osuReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
}

/** The catalog's item with this code: its id and its name in Vietnamese. */
function osuItem(string $code): object
{
    return DB::table('billing_items as i')->join('billing_item_translations as t', fn ($j) => $j->on('t.item_id', '=', 'i.id')->where('t.locale', 'vi'))
        ->where('i.code', $code)->first(['i.id', 't.name']) ?? throw new LogicException($code);
}

/**
 * An open order for website 1 of customer 1 (website 2: a second plan), of $purpose, with one line per
 * [item code => quantity].
 *
 * @param  array<string, int>  $items
 */
function osuOrder(string $purpose, array $items, ?int $subscription = null, ?string $cycle = null, ?array $composition = null): int
{
    return DB::transaction(function () use ($purpose, $items, $subscription, $cycle, $composition): int {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => 'OS'.Str::upper(Str::random(8)), 'tenant_id' => 1, 'site_id' => 1, 'subscription_id' => $subscription,
            'purpose' => $purpose, 'cycle' => $cycle, 'net_vnd' => 100_000 * count($items), 'vat_vnd' => 0, 'amount_vnd' => 100_000 * count($items),
            'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(7),
            ...($composition === null ? [] : ['composition' => json_encode($composition)]),
        ]);
        foreach ($items as $code => $quantity) {
            DB::table('billing_checkout_lines')->insert([
                'checkout_id' => $id, 'item_id' => osuItem($code)->id, 'label' => 'Chữ lúc đặt', 'quantity' => $quantity, 'unit_price_vnd' => 100_000,
                'discount_vnd' => 100_000 * ($quantity - 1), 'net_vnd' => 100_000, 'tax_code' => 'none', 'vat_rate_bp' => 0,
            ]);
        }

        return $id;
    });
}

function osuSubscription(): int
{
    $item = osuItem('plan.biz')->id;

    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $item, 'kind' => 'plan', 'quantity' => 1, 'cycle' => 'monthly',
        'price_id' => DB::table('billing_item_prices')->where('item_id', $item)->orderByDesc('effective_from')->value('id'), 'status' => 'pending',
    ]);
}

it('names the plan an order buys and the period it pays for, from the catalog', function (): void {
    $id = osuOrder('new', ['plan.biz' => 1], osuSubscription(), 'yearly');

    expect(OrderSubject::of([$id], 'vi'))->toBe([$id => ['title' => 'Mua gói '.osuItem('plan.biz')->name, 'term' => 'yearly']]);
});

it('words a renewal and a move up, a move up without a period', function (string $purpose, string $says, ?string $term): void {
    $id = osuOrder($purpose, ['plan.biz' => 1], osuSubscription(), 'monthly');

    expect(OrderSubject::of([$id], 'vi')[$id])->toBe(['title' => $says.osuItem('plan.biz')->name, 'term' => $term]);
})->with([['renew', 'Gia hạn gói ', 'monthly'], ['upgrade', 'Nâng gói · ', null]]);

it('says a plan put together from features is a custom plan', function (): void {
    $id = osuOrder('new', ['feature.intro' => 1, 'feature.roles' => 1], osuSubscription(), 'monthly');

    expect(OrderSubject::of([$id], 'vi')[$id])->toBe(['title' => 'Mua gói tùy chỉnh', 'term' => 'monthly']);
});

it('lists the lines of services with their quantities, for many orders in the same number of queries', function (): void {
    $a = osuOrder('service', ['feature.intro' => 2, 'feature.roles' => 1]);
    DB::enableQueryLog();
    $one = OrderSubject::of([$a], 'vi');
    $queries = count(DB::getQueryLog());
    $b = osuOrder('service', ['feature.roles' => 3]);
    DB::flushQueryLog();
    $two = OrderSubject::of([$a, $b], 'vi');
    $both = count(DB::getQueryLog());

    expect($one[$a])->toBe(['title' => 'Mua thêm 2 '.osuItem('feature.intro')->name.', 1 '.osuItem('feature.roles')->name, 'term' => null])
        ->and($two[$b]['title'])->toBe('Mua thêm 3 '.osuItem('feature.roles')->name)
        ->and($both)->toBe($queries)
        ->and(OrderSubject::of([]))->toBe([]);
});
