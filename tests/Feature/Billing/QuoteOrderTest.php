<?php

use App\Modules\Billing\Actions\QuoteOrder;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\CatalogSettings;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;

/*
 * The server's price of an order of services (billing-pricing-spec §13.4 item 4): the items of one discount
 * group counted together, the highest step per basis, the bases added, the cap bounding the sum, the
 * group's minimum order refused below it. Run on the starting catalog the seeder copies from the canvas.
 */

beforeEach(function (): void {
    qoReset();
    (new BillingCatalogSeeder)->run();
});

afterEach(function (): void {
    qoReset();
});

function qoReset(): void
{
    seedTenancy();
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->whereIn('key', ['ai_costing', 'catalog_version'])->delete();
}

function qoRefusal(Closure $run): ?array
{
    try {
        $run();
    } catch (QuoteRefused $e) {
        return [$e->reason, $e->details];
    }

    return null;
}

/** @return list<array{0: string, 1: int, 2: int, 3: int, 4: int}> code, quantity, unit, discount, net */
function qoLines(array $items, ?int $months = null, ?CarbonImmutable $renewalAt = null): array
{
    return array_map(
        fn ($l): array => [$l->line->itemCode, $l->line->quantity, $l->line->unitPriceVnd, $l->line->discountVnd, $l->line->netVnd],
        app(QuoteOrder::class)->handle($items, $months, 'vi', $renewalAt)->lines,
    );
}

/** A discount step in force from a minute ago (the privileged role may date a row in the past). */
function qoStep(string $basis, int $min, int $bp, string $applyTo = 'renewal'): void
{
    DB::connection('pgsql_admin')->table('billing_discount_rules')->insert([
        'group_key' => 'content_updates', 'basis' => $basis, 'min_value' => $min, 'discount_bp' => $bp,
        'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'apply_to' => $applyTo,
    ]);
}

it('gives 35 articles on a 12-month contract 15 %, and 10 % without the contract', function (): void {
    expect(qoLines(['service.content.1' => 35], 12))->toBe([['service.content.1', 35, 220_000, 1_155_000, 6_545_000]])   // 10 + 5, the cap
        ->and(qoLines(['service.content.1' => 35]))->toBe([['service.content.1', 35, 220_000, 770_000, 6_930_000]])
        ->and(qoLines(['service.content.1' => 9]))->toBe([['service.content.1', 9, 220_000, 0, 1_980_000]])
        ->and(qoLines(['service.content.1' => 10]))->toBe([['service.content.1', 10, 220_000, 110_000, 2_090_000]]);
});

it('counts the items of one group together, and gives an item in no group no discount', function (): void {
    $quote = app(QuoteOrder::class)->handle(['service.content.3' => 15, 'SERVICE.CONTENT.1' => 20, 'service.write' => 1], null, 'en');

    expect(array_map(fn ($l): array => [$l->line->itemCode, $l->line->quantity, $l->line->discountVnd, $l->line->netVnd, $l->line->label], $quote->lines))->toBe([
        ['service.write', 1, 0, 1_490_000, '10 starter articles'],
        ['service.content.1', 20, 440_000, 3_960_000, 'New article (Vietnamese)'],
        ['service.content.3', 15, 150_000, 1_350_000, 'Add an English version'],
    ])
        ->and($quote->totals)->toBe(['net' => 6_800_000, 'vat' => 680_000, 'amount' => 7_480_000])
        ->and($quote->composition)->toBe([
            'kind' => 'order',
            'items' => ['service.content.1' => 20, 'service.content.3' => 15, 'service.write' => 1],
            'commitment_months' => null,
            'discount_bp' => ['content_updates' => 1_000],
            'renewal' => false,
        ])
        ->and($quote->pricingVersion)->toBe(CatalogSettings::version());
});

it('refuses fewer items of a group than its minimum order', function (): void {
    expect(qoRefusal(fn () => qoLines(['service.content.1' => 1, 'service.content.2' => 1])))->toBe([QuoteRefused::BELOW_MINIMUM, ['group' => 'content_updates', 'min' => 3]])
        ->and(qoLines(['service.content.1' => 2, 'service.content.2' => 1]))->toHaveCount(2);
});

it('lets the cap bound the bases added together', function (): void {
    qoStep('quantity', 30, 1_200);

    expect(qoLines(['service.content.1' => 35], 12)[0][3])->toBe(1_155_000)                   // 12 + 5 = 17 %, capped at 15 %
        ->and(qoLines(['service.content.1' => 35])[0][3])->toBe(924_000);                    // 12 %
});

it('renews with the steps meant for renewals, never a step for new buyers only', function (): void {
    qoStep('quantity', 10, 1_500, 'new_only');

    expect(qoLines(['service.content.1' => 12])[0][3])->toBe(396_000)                       // a new buyer: 15 %
        ->and(qoLines(['service.content.1' => 12], null, CarbonImmutable::now()->addDay())[0][3])->toBe(132_000);   // a renewal: 5 %
});

it('refuses an order that cannot be bought, in plain words', function (): void {
    $order = fn (array $items, ?int $months = null): ?array => qoRefusal(fn () => app(QuoteOrder::class)->handle($items, $months));

    expect($order([]))->toBe([QuoteRefused::EMPTY, []])
        ->and($order(['service.nope' => 1]))->toBe([QuoteRefused::UNKNOWN_ITEM, ['items' => ['service.nope']]])
        ->and($order(['feature.news' => 1]))->toBe([QuoteRefused::UNKNOWN_ITEM, ['items' => ['feature.news']]])
        ->and($order(['service.domain' => 1]))->toBe([QuoteRefused::NOT_ON_SALE, ['items' => ['service.domain']]])       // quote only
        ->and($order(['service.adsetup' => 1]))->toBe([QuoteRefused::NOT_ON_SALE, ['items' => ['service.adsetup']]])     // coming soon
        ->and($order(['service.move.2' => 1]))->toBe([QuoteRefused::NOT_ON_SALE, ['items' => ['service.move.2']]])       // a level quoted on request
        ->and($order(['service.build' => 1]))->toBe([QuoteRefused::NOT_PRICED, ['items' => ['service.build']]])         // «Từ»: its levels carry the prices
        ->and($order(['service.write' => 0]))->toBe([QuoteRefused::INVALID, ['items' => ['service.write']]])
        ->and($order(['service.write' => 10_001]))->toBe([QuoteRefused::INVALID, ['items' => ['service.write']]])
        ->and($order(['service.write' => 1], 0))->toBe([QuoteRefused::INVALID, ['field' => 'commitment_months']])
        ->and(__('billing.quote.refusal.below_minimum', ['min' => 3]))->toContain('3');
});
