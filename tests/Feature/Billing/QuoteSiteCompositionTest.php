<?php

use App\Modules\Billing\Actions\QuoteOrder;
use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\AiCosting;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteCatalog;
use App\Modules\Billing\Support\SiteCatalog;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;

/*
 * The server's price of a website's plan (billing-pricing-spec §12.8, §13.4.8): a ready plan at its price,
 * a custom composition by the canvas's PRICING.quote, refused under the price floor or a 60 % gross margin.
 * Run on the starting catalog the seeder copies from the canvas, with the plans lpk, biz and ind open.
 */

beforeEach(function (): void {
    qsReset();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->whereIn('key', ['lpk', 'biz', 'ind'])->update(['is_active' => true]);
});

afterEach(function (): void {
    qsReset();
});

function qsReset(): void
{
    seedTenancy();
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->whereIn('key', ['ai_costing', 'catalog_version'])->delete();
}

/** The reason (and details) $run is refused with, or null. */
function qsRefusal(Closure $run): ?array
{
    try {
        $run();
    } catch (QuoteRefused $e) {
        return [$e->reason, $e->details];
    }

    return null;
}

/** @return list<array{0: string, 1: int, 2: int, 3: int, 4: int}> code, quantity, unit, discount, net */
function qsLines(Quote $quote): array
{
    return array_map(fn ($l): array => [$l->line->itemCode, $l->line->quantity, $l->line->unitPriceVnd, $l->line->discountVnd, $l->line->netVnd], $quote->lines);
}

/** Adds a row in force for $code from a minute ago (the privileged role may date a row in the past). */
function qsPriceNow(string $code, int $vnd, string $applyTo = 'renewal'): void
{
    $item = (int) DB::table('billing_items')->where('code', $code)->value('id');
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
        'item_id' => $item, 'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'price_vnd' => $vnd, 'apply_to' => $applyTo,
    ]);
}

/** A discount step of the custom plans' group, in force from a minute ago. */
function qsStep(string $basis, int $min, int $bp): void
{
    DB::connection('pgsql_admin')->table('billing_discount_rules')->insert([
        'group_key' => 'custom_pack', 'basis' => $basis, 'min_value' => $min, 'discount_bp' => $bp,
        'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"),
    ]);
}

function qsCostNow(string $code, int $vnd): void
{
    $item = (int) DB::table('billing_items')->where('code', $code)->value('id');
    DB::connection('pgsql_admin')->table('billing_item_costs')->insert([
        'item_id' => $item, 'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'cost_vnd' => $vnd,
    ]);
}

it('sells a ready plan at its price, monthly or for a year', function (): void {
    $monthly = app(QuoteSiteComposition::class)->plan('plan.biz');
    $yearly = app(QuoteSiteComposition::class)->plan('PLAN.BIZ', 'yearly', 'en');

    expect(qsLines($monthly))->toBe([['plan.biz', 1, 299_000, 0, 299_000]])
        ->and($monthly->totals)->toBe(['net' => 299_000, 'vat' => 29_900, 'amount' => 328_900])
        ->and($monthly->composition)->toBeNull()
        ->and($monthly->lines[0]->line->label)->toBe('Website doanh nghiệp, tổ chức')
        ->and(qsLines($yearly))->toBe([['plan.biz', 1, 2_990_000, 0, 2_990_000]])           // 10 months' price for 12
        ->and($yearly->lines[0]->line->label)->toBe('Company & organisation website');
});

it('sells the one-line-base plan at its base price, as that plan', function (): void {
    $quote = app(QuoteSiteComposition::class)->composition(['feature.lp' => 1]);

    expect(qsLines($quote))->toBe([['plan.lpk', 1, 129_000, 0, 129_000]])                    // the retail price of its one base
        ->and($quote->composition['priced_as'])->toBe('plan.lpk')
        ->and($quote->composition['ai'])->toBe(['words' => 5_000, 'images' => 5]);
});

it('prices a custom plan at the retail total less its task discount, rounded down to 9 000', function (): void {
    $quote = app(QuoteSiteComposition::class)->composition(['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1]);

    // 229 000 + 99 000 + 49 000 = 377 000; 2 tasks → 5 % → 358 150 → 349 000; no open plan inside it
    expect(array_sum(array_map(fn ($l): int => $l->line->netVnd, $quote->lines)))->toBe(349_000)
        ->and(qsLines($quote))->toBe([
            ['feature.intro', 1, 229_000, 17_008, 211_992],
            ['feature.news', 1, 99_000, 7_353, 91_647],
            ['feature.svc', 1, 49_000, 3_639, 45_361],
        ])
        ->and($quote->totals)->toBe(['net' => 349_000, 'vat' => 34_900, 'amount' => 383_900])
        ->and($quote->composition)->toBe([
            'kind' => 'custom',
            'features' => ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1],
            'commitment_months' => null,
            'cycle' => 'monthly',
            'tasks' => 2,
            'discount_bp' => 500,
            'priced_as' => null,
            'floor_raised' => false,
            'ai' => ['words' => 7_000, 'images' => 7],
        ]);
});

it('prices through an open plan the composition holds when that is cheaper, with that plan\'s AI', function (): void {
    $features = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1, 'feature.jobs' => 1];
    $quote = app(QuoteSiteComposition::class)->composition($features);

    // retail 465 000, 4 tasks → 8 % → 419 000; «biz» 299 000 + jobs 39 000 (1 task, no step) → 329 000
    expect($quote->totals['net'])->toBe(329_000)
        ->and($quote->composition['priced_as'])->toBe('plan.biz')
        ->and($quote->composition['tasks'])->toBe(4)
        ->and($quote->composition['discount_bp'])->toBe(0)                                  // the step of the path taken, not the retail path's 8 %
        ->and($quote->composition['ai'])->toBe(['words' => 10_000, 'images' => 10])         // biz's AI is more than 9 000 / 9
        ->and(count($quote->lines))->toBe(5);
});

it('records the step of the path taken when the extras over a plan reach one', function (): void {
    // biz + news… already in it; jobs + docs + lang: 3 tasks over biz → 8 %, retail path 6 tasks → 12 %
    $features = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1, 'feature.jobs' => 1, 'feature.docs' => 1, 'feature.lang' => 1];
    $p = app(QuoteSiteComposition::class)->price(SiteCatalog::at(CarbonImmutable::now()), $features);

    expect($p['via'])->toBe('plan.biz')
        ->and($p['tasks'])->toBe(6)
        ->and($p['tier_bp'])->toBe(800);
});

it('counts as tasks the features so marked, each extra language included, never the capacity add-ons', function (): void {
    $catalog = SiteCatalog::at(CarbonImmutable::now());
    $action = app(QuoteSiteComposition::class);

    expect($action->price($catalog, ['feature.intro' => 1, 'feature.news' => 1, 'feature.lang' => 2]))->toMatchArray(['tasks' => 3, 'tier_bp' => 800])
        ->and($action->price($catalog, ['feature.intro' => 1, 'feature.news' => 1, 'feature.pg10' => 2, 'feature.dom' => 1]))->toMatchArray(['tasks' => 1, 'tier_bp' => 0]);
});

it('shares the discount over the lines so they add up to the price, never more than a line', function (): void {
    $quote = app(QuoteSiteComposition::class)->composition(['feature.lp' => 1, 'feature.news' => 1]);

    // 228 000 → 219 000: 9 000 off, 5 092.1 / 3 907.9 → the larger remainder takes the last VND
    expect(qsLines($quote))->toBe([
        ['feature.lp', 1, 129_000, 5_092, 123_908],
        ['feature.news', 1, 99_000, 3_908, 95_092],
    ]);
});

it('uses the buyer\'s language, else the source text, with control characters made one space', function (): void {
    $news = (int) DB::table('billing_items')->where('code', 'feature.news')->value('id');
    DB::connection('pgsql_admin')->table('billing_item_translations')->where('item_id', $news)->where('locale', 'vi')
        ->update(['name' => "Tin\t\ttức \n mới"]);
    DB::connection('pgsql_admin')->table('billing_item_translations')->insert([
        'item_id' => $news, 'locale' => 'ja', 'name' => 'ニュース', 'status' => 'ai_draft',
    ]);
    $label = fn (string $locale): string => app(QuoteSiteComposition::class)
        ->composition(['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1], null, 'monthly', $locale)->lines[1]->line->label;

    expect($label('en'))->toBe('News')
        ->and($label('vi'))->toBe('Tin tức mới')
        ->and($label('ja'))->toBe('Tin tức mới')                                                 // an AI draft is never printed on a bill
        ->and(QuoteCatalog::tidy("  a\x00\x1f b\r\n"))->toBe('a b');
});

it('refuses a composition that cannot be bought, in plain words', function (): void {
    $quote = fn (array $features, ?int $months = null, string $cycle = 'monthly'): ?array => qsRefusal(fn () => app(QuoteSiteComposition::class)->composition($features, $months, $cycle));

    expect($quote([]))->toBe([QuoteRefused::EMPTY, []])
        ->and($quote(['feature.nope' => 1]))->toBe([QuoteRefused::UNKNOWN_ITEM, ['items' => ['feature.nope']]])
        ->and($quote(['plan.biz' => 1]))->toBe([QuoteRefused::UNKNOWN_ITEM, ['items' => ['plan.biz']]])
        ->and($quote(['feature.intro' => 1, 'feature.seo' => 1]))->toBe([QuoteRefused::INCLUDED_EVERYWHERE, ['items' => ['feature.seo']]])
        ->and($quote(['feature.intro' => 1, 'feature.vb' => 1]))->toBe([QuoteRefused::NOT_ON_SALE, ['items' => ['feature.vb']]])
        ->and($quote(['feature.intro' => 1, 'feature.lang' => 21]))->toBe([QuoteRefused::INVALID, ['items' => ['feature.lang']]])
        ->and($quote(['feature.intro' => 0]))->toBe([QuoteRefused::INVALID, ['items' => ['feature.intro']]])
        ->and($quote(['feature.intro' => '1']))->toBe([QuoteRefused::INVALID, ['items' => ['feature.intro']]])
        ->and($quote(['feature.intro' => 1, 'FEATURE.INTRO' => 1]))->toBe([QuoteRefused::INVALID, ['items' => ['FEATURE.INTRO']]])
        ->and($quote(['feature.intro' => 1], 37))->toBe([QuoteRefused::INVALID, ['field' => 'commitment_months']])
        ->and($quote(['feature.intro' => 1, 'feature.news' => 1], 12))->toBe([QuoteRefused::INVALID, ['field' => 'commitment_months']])   // no commitment step offered
        ->and($quote(['feature.intro' => 1, 'feature.news' => 1], -1))->toBe([QuoteRefused::INVALID, ['field' => 'commitment_months']])
        ->and($quote(['feature.news' => 1]))->toBe([QuoteRefused::ONE_BASE, []])                                         // no website base
        ->and($quote(['feature.news' => 1, 'feature.svc' => 1, 'feature.lang' => 2]))->toBe([QuoteRefused::ONE_BASE, []])
        ->and($quote(['feature.lp' => 1, 'feature.intro' => 1]))->toBe([QuoteRefused::ONE_BASE, []])                      // two bases
        ->and($quote(['feature.lp' => 1, 'feature.intro' => 1, 'feature.news' => 1]))->toBe([QuoteRefused::ONE_BASE, []])
        ->and($quote(['feature.intro' => 2, 'feature.news' => 1]))->toBe([QuoteRefused::ONE_BASE, []])                    // two of one base
        ->and($quote(['feature.intro' => 1], null, 'weekly'))->toBe([QuoteRefused::INVALID, ['field' => 'cycle']])
        ->and($quote(['feature.intro' => 1, 'feature.news' => 1], null, 'yearly'))->toBe([QuoteRefused::YEARLY_NOT_OFFERED, []])
        ->and(qsLines(app(QuoteSiteComposition::class)->composition(['feature.lp' => 1], null, 'yearly')))->toBe([['plan.lpk', 1, 1_290_000, 0, 1_290_000]])
        ->and(__('billing.quote.refusal.included_everywhere'))->not->toBe('billing.quote.refusal.included_everywhere')
        ->and((new QuoteRefused(QuoteRefused::ONE_BASE))->text())->toContain('one website base');
});

it('takes a plan sold by quote only as one off sale for an order, and prices it for staff', function (): void {
    $biz = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1];
    $more = [...$biz, 'feature.jobs' => 1];
    $quotes = app(QuoteSiteComposition::class);
    expect($quotes->sold($more)->totals['net'])->toBe(329_000);
    DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.biz')->update(['is_quote_only' => true]);

    expect(qsRefusal(fn () => $quotes->plan('plan.biz')))->toBe([QuoteRefused::NOT_ON_SALE, ['items' => ['plan.biz']]])
        ->and($quotes->plan('plan.biz', byStaff: true)->totals['net'])->toBe(299_000)
        ->and($quotes->composition($biz)->totals['net'])->toBe($quotes->sold($biz)->totals['net'])->toBeGreaterThan(299_000)
        ->and($quotes->composition($biz)->composition['priced_as'] ?? null)->toBeNull()
        // retail 465 000, 4 tasks → 8 % → 419 000
        ->and($quotes->composition($more)->totals['net'])->toBe(419_000)
        ->and($quotes->composition($more)->composition['priced_as'] ?? null)->toBeNull()
        // what a website holds is priced by the same rule, so an add-on to it costs what it adds
        ->and($quotes->sold($more)->totals['net'])->toBe(419_000)
        ->and($quotes->sold($biz)->composition['priced_as'] ?? null)->toBeNull();
});

it('refuses a ready plan that is free, not open or not priced', function (): void {
    $plan = fn (string $code): ?array => qsRefusal(fn () => app(QuoteSiteComposition::class)->plan($code));
    DB::connection('pgsql_admin')->table('plans')->where('key', 'free')->update(['is_active' => true]);

    expect($plan('plan.free'))->toBe([QuoteRefused::FREE_PLAN, ['items' => ['plan.free']]])
        ->and($plan('plan.shop'))->toBe([QuoteRefused::NOT_ON_SALE, ['items' => ['plan.shop']]])
        ->and($plan('plan.nope'))->toBe([QuoteRefused::UNKNOWN_ITEM, ['items' => ['plan.nope']]]);

    DB::connection('pgsql_admin')->table('plans')->where('key', 'ind')->update(['is_active' => false]);
    expect($plan('plan.ind'))->toBe([QuoteRefused::NOT_ON_SALE, ['items' => ['plan.ind']]]);
});

it('refuses a custom plan while no AI costing is set, and still sells a ready plan', function (): void {
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', 'ai_costing')->delete();

    expect(qsRefusal(fn () => app(QuoteSiteComposition::class)->composition(['feature.intro' => 1, 'feature.news' => 1])))
        ->toBe([QuoteRefused::AI_COSTING_MISSING, []])
        ->and(app(QuoteSiteComposition::class)->composition(['feature.lp' => 1])->totals['net'])->toBe(129_000);

    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => 'ai_costing', 'value' => '{"word_micro_vnd": "1.06"}']);
    expect(qsRefusal(fn () => app(QuoteSiteComposition::class)->composition(['feature.intro' => 1, 'feature.news' => 1])))
        ->toBe([QuoteRefused::AI_COSTING_MISSING, []]);
});

it('refuses a price under the floor, and one over it with a gross margin under 60 %', function (): void {
    $features = ['feature.intro' => 1, 'feature.news' => 1];
    // 328 000 → 319 000. With news costing 150 000: cost 170 000, AI 20 955 → floor 209 000 is met,
    // but (170 000 + 20 955) / 319 000 = 60 % of cost: the margin is 40 %
    qsCostNow('feature.news', 150_000);
    $margin = qsRefusal(fn () => app(QuoteSiteComposition::class)->composition($features));
    $catalog = SiteCatalog::at(CarbonImmutable::now());
    $figures = qsRefusal(fn () => app(QuoteSiteComposition::class)->price($catalog, $features));

    // costing 300 000: cost 320 000 + 1.5 × 20 955 → floor 359 000 is over the most it may cost (319 000)
    qsCostNow('feature.news', 300_000);
    $floor = qsRefusal(fn () => app(QuoteSiteComposition::class)->composition($features));

    // costing 100 000: cost 120 000 + AI 20 955 = 44 % of 319 000, a margin of 56 %
    qsCostNow('feature.news', 100_000);
    $close = qsRefusal(fn () => app(QuoteSiteComposition::class)->composition($features));

    // costing 50 000: cost 70 000 + AI 20 955 = 28.5 %, sold
    qsCostNow('feature.news', 50_000);

    expect($margin)->toBe([QuoteRefused::BELOW_FLOOR, ['rule' => 'margin']])
        ->and($figures)->toBe($margin)
        ->and($floor)->toBe([QuoteRefused::BELOW_FLOOR, ['rule' => 'floor']])
        ->and($close)->toBe([QuoteRefused::BELOW_FLOOR, ['rule' => 'margin']])
        ->and(app(QuoteSiteComposition::class)->composition($features)->totals['net'])->toBe(319_000);
});

it('quotes a new sale or a plan change only: the prices of the day for a new buyer, and no renewal date to ask for', function (): void {
    $features = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1];
    $news = (int) DB::table('billing_items')->where('code', 'feature.news')->value('id');
    DB::table('billing_item_prices')->insert(['item_id' => $news, 'effective_from' => now()->addDays(10), 'price_vnd' => 119_000]);
    qsPriceNow('feature.svc', 29_000, 'new_only');
    $parameters = fn (string $class, string $method): array => array_map(
        fn (ReflectionParameter $p): string => $p->getName(), (new ReflectionMethod($class, $method))->getParameters());

    // a renewal prices from the rows the subscription holds (billing-pricing-spec §5), never from a quote
    expect(array_column(qsLines(app(QuoteSiteComposition::class)->composition($features)), 2))->toBe([229_000, 99_000, 29_000])
        ->and($parameters(QuoteSiteComposition::class, 'plan'))->toBe(['planCode', 'cycle', 'locale', 'byStaff'])
        ->and($parameters(QuoteSiteComposition::class, 'composition'))->toBe(['features', 'commitmentMonths', 'cycle', 'locale'])
        ->and($parameters(QuoteOrder::class, 'handle'))->toBe(['items', 'commitmentMonths', 'locale'])
        ->and(app(QuoteSiteComposition::class)->composition($features)->composition)->not->toHaveKey('renewal');
});

it('gives a commitment the step its group offers for it, and a basis the quote does not give nothing', function (): void {
    $features = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1];               // 377 000, 2 tasks
    qsStep('commitment_months', 12, 300);
    qsStep('commitment_months', 0, 200);                                                    // a step from 0 months…
    qsStep('quantity', 0, 400);                                                             // …and one on a basis no composition gives
    $quote = fn (?int $months): array => [app(QuoteSiteComposition::class)->composition($features, $months)->totals['net'],
        app(QuoteSiteComposition::class)->composition($features, $months)->composition['commitment_months']];

    expect($quote(null))->toBe([349_000, null])                                             // 5 %: neither extra step applies
        ->and($quote(0))->toBe([349_000, null])                                             // 0 months is no commitment
        ->and($quote(12))->toBe([339_000, 12])                                              // 5 + 3 (the higher commitment step) = 8 % → 346 840 → 339 000
        ->and(qsRefusal(fn () => app(QuoteSiteComposition::class)->composition($features, 6)))->toBe([QuoteRefused::INVALID, ['field' => 'commitment_months']]);
});

it('no longer takes a commitment to a custom plan whose step in force now gives no discount', function (): void {
    $features = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1];
    qsStep('commitment_months', 12, 0);

    expect(qsRefusal(fn () => app(QuoteSiteComposition::class)->composition($features, 12)))->toBe([QuoteRefused::INVALID, ['field' => 'commitment_months']])
        ->and(app(QuoteSiteComposition::class)->composition($features, null)->totals['net'])->toBe(349_000);
});

it('raises a price under the floor to the floor when that still keeps a 60 % margin', function (): void {
    // a catalog built so the floor binds: no plan open, nothing costs the platform but 7 000 ₫ of AI, and
    // one task takes 50 % off
    DB::connection('pgsql_admin')->table('plans')->update(['is_active' => false]);
    foreach (DB::table('billing_items')->where('kind', 'feature')->pluck('code') as $code) {
        qsCostNow($code, 0);
    }
    qsPriceNow('feature.lp', 20_000, 'new_only');
    qsPriceNow('feature.news', 10_000, 'new_only');
    qsStep('task_count', 1, 5_000);
    AiCosting::fromArray(['word_micro_vnd' => 1, 'image_vnd' => 1_000, 'fee_multiplier_bp' => 10_000, 'base_words' => 0,
        'words_per_task' => 0, 'base_images' => 7, 'images_per_task' => 0])->save('console');
    $features = ['feature.lp' => 1, 'feature.news' => 1];

    // retail 30 000 less 50 % → 15 000 → 9 000; floor: AI 7 000 × 1.5 = 10 500 → 19 000, at most 29 000;
    // margin (19 000 − 7 000) / 19 000 = 63 %
    $p = app(QuoteSiteComposition::class)->price(SiteCatalog::at(CarbonImmutable::now()), $features);
    $quote = app(QuoteSiteComposition::class)->composition($features);

    expect($p)->toMatchArray(['price' => 19_000, 'retail' => 30_000, 'tier_bp' => 5_000, 'cost' => 0, 'ai_cost' => 7_000, 'floor' => 19_000,
        'floor_raised' => true])
        ->and(qsLines($quote))->toBe([['feature.lp', 1, 20_000, 7_333, 12_667], ['feature.news', 1, 10_000, 3_667, 6_333]])
        ->and($quote->totals['net'])->toBe(19_000)
        // the bill shows what is paid, never a 50 % worked back from the step the floor overrode
        ->and($quote->composition['floor_raised'])->toBeTrue()
        ->and($quote->composition['discount_bp'])->toBe(5_000);
});

it('records no commitment whose discount the floor took away', function (): void {
    // the floor catalog above, with a commitment step: 12 months take 3 % more off, which the floor raises away
    DB::connection('pgsql_admin')->table('plans')->update(['is_active' => false]);
    foreach (DB::table('billing_items')->where('kind', 'feature')->pluck('code') as $code) {
        qsCostNow($code, 0);
    }
    qsPriceNow('feature.lp', 20_000, 'new_only');
    qsPriceNow('feature.news', 10_000, 'new_only');
    qsStep('task_count', 1, 5_000);
    qsStep('commitment_months', 12, 300);
    AiCosting::fromArray(['word_micro_vnd' => 1, 'image_vnd' => 1_000, 'fee_multiplier_bp' => 10_000, 'base_words' => 0,
        'words_per_task' => 0, 'base_images' => 7, 'images_per_task' => 0])->save('console');
    $features = ['feature.lp' => 1, 'feature.news' => 1];
    $catalog = SiteCatalog::at(CarbonImmutable::now());

    // the commitment's step is reached (53 %), and the floor raises both prices to the same 19 000
    expect(app(QuoteSiteComposition::class)->price($catalog, $features, 12))->toMatchArray(['price' => 19_000, 'tier_bp' => 5_300, 'floor_raised' => true])
        ->and(app(QuoteSiteComposition::class)->price($catalog, $features))->toMatchArray(['price' => 19_000, 'tier_bp' => 5_000, 'floor_raised' => true]);

    $quote = app(QuoteSiteComposition::class)->composition($features, 12);
    expect($quote->composition['commitment_months'])->toBeNull()
        ->and($quote->totals['net'])->toBe(19_000);
});

it('shows at checkout a price saved after the customer\'s quote, with a newer catalog version', function (): void {
    $features = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1];
    $first = app(QuoteSiteComposition::class)->composition($features);

    qsPriceNow('feature.news', 79_000, 'new_only');
    CatalogSettings::bumpVersion();                                                     // as every price writer does
    $again = app(QuoteSiteComposition::class)->composition($features);

    expect($again->pricingVersion)->toBeGreaterThan($first->pricingVersion)
        ->and($again->pricingVersion)->toBe(CatalogSettings::version())
        ->and($again->lines[1]->line->unitPriceVnd)->toBe(79_000)
        ->and($again->lines[1]->priceId)->not->toBe($first->lines[1]->priceId)
        ->and($again->totals['net'])->toBe(339_000)                                     // 357 000 less 5 % → 339 150 → 339 000
        ->and($first->totals['net'])->toBe(349_000);
});

it('reads the catalog again when a write lands while it reads, and gives up after three tries', function (): void {
    $reads = 0;
    [$value, $version] = QuoteCatalog::consistent(function () use (&$reads): int {
        if (++$reads === 1) {
            CatalogSettings::bumpVersion();
        }

        return $reads;
    });

    expect([$value, $version])->toBe([2, CatalogSettings::version()])
        ->and(qsRefusal(fn () => QuoteCatalog::consistent(fn (): int => CatalogSettings::bumpVersion())))->toBe([QuoteRefused::CATALOG_CHANGING, []]);
});

it('keeps the snapshot within what a checkout holds', function (): void {
    expect(QuoteCatalog::bounded(['a' => 1]))->toBe(['a' => 1])
        ->and(qsRefusal(fn () => QuoteCatalog::bounded(['notes' => array_fill(0, 2_000, 'abcdefgh')])))->toBe([QuoteRefused::TOO_LARGE, []])
        // 16 000 bytes as PHP writes it, over 16 384 as jsonb prints it (a space after each comma)
        ->and(qsRefusal(fn () => QuoteCatalog::bounded(['n' => array_fill(0, 7_995, 1)])))->toBe([QuoteRefused::TOO_LARGE, []]);
});

it('prices 4 000 random compositions within retail, ending in 9 000, over the floor and the 60 % margin', function (): void {
    $catalog = SiteCatalog::at(CarbonImmutable::now());
    $action = app(QuoteSiteComposition::class);
    $pages = ['feature.news', 'feature.svc', 'feature.proj', 'feature.prod', 'feature.jobs', 'feature.docs', 'feature.rfq', 'feature.flow', 'feature.roles'];
    $scale = ['feature.lang' => 3, 'feature.pg10' => 5, 'feature.dom' => 3, 'feature.gb' => 10, 'feature.usr' => 3];
    mt_srand(1312);

    $minMargin = 1.0;
    $outcomes = [];
    for ($i = 0; $i < 4_000; $i++) {
        $features = [mt_rand(0, 1) === 0 ? 'feature.lp' : 'feature.intro' => 1];
        foreach ($pages as $code) {
            if (mt_rand(1, 100) <= 40) {
                $features[$code] = 1;
            }
        }
        foreach ($scale as $code => $most) {
            if (mt_rand(1, 100) <= 30) {
                $features[$code] = mt_rand(1, $most);
            }
        }

        try {
            $p = $action->price($catalog, $features);
        } catch (QuoteRefused $e) {
            $outcomes[$e->reason] = ($outcomes[$e->reason] ?? 0) + 1;

            continue;
        }
        $outcomes[$p['exact'] === null ? 'custom' : 'ready plan'] = ($outcomes[$p['exact'] === null ? 'custom' : 'ready plan'] ?? 0) + 1;

        expect($p['price'])->toBeLessThanOrEqual($p['retail'])
            ->and($p['price'] % 10_000)->toBe(9_000);
        if ($p['exact'] === null) {
            expect(2 * $p['price'])->toBeGreaterThanOrEqual(2 * $p['cost'] + 3 * $p['ai_cost'])
                ->and(($p['cost'] + $p['ai_cost']) * 10_000)->toBeLessThanOrEqual($p['price'] * 4_000);
            $minMargin = min($minMargin, ($p['price'] - $p['cost'] - $p['ai_cost']) / $p['price']);
        }
    }

    ksort($outcomes);
    fwrite(STDERR, sprintf("\n  4 000 compositions: %s; lowest gross margin %.1f %% (spec §12.8: 79 %%)\n",
        json_encode($outcomes), $minMargin * 100));
    expect(array_sum($outcomes))->toBe(4_000)
        ->and(array_diff(array_keys($outcomes), ['custom', 'ready plan']))->toBe([])          // none refused
        ->and($minMargin)->toBeGreaterThanOrEqual(0.6);
});

it('prices extra languages as the canvas does: 199 000 for the first, 149 000 from the second, on every path', function (): void {
    // the canvas's PRICING.quote (ai-quota.js:362-397) for 0 to 3 extra languages
    $canvas = [
        'intro' => [['feature.intro' => 1], [229_000, 419_000, 539_000, 659_000]],
        'lp' => [['feature.lp' => 1], [129_000, 319_000, 449_000, 569_000]],
        'biz' => [['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1], [299_000, 489_000, 629_000, 749_000]],
        'ind' => [['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1, 'feature.proj' => 1, 'feature.prod' => 1, 'feature.docs' => 1, 'feature.rfq' => 1], [499_000, 689_000, 809_000, 939_000]],
        'intro+news' => [['feature.intro' => 1, 'feature.news' => 1], [319_000, 499_000, 619_000, 759_000]],
    ];
    $action = app(QuoteSiteComposition::class);
    $catalog = SiteCatalog::at(CarbonImmutable::now());

    $prices = [];
    $lines = [];
    foreach ($canvas as $name => [$features, $expected]) {
        foreach ([0, 1, 2, 3] as $n) {
            $with = $n === 0 ? $features : [...$features, 'feature.lang' => $n];
            $prices[$name][] = $action->price($catalog, $with)['price'];
            $quote = $action->composition($with);
            $lang = array_values(array_filter($quote->lines, fn ($l): bool => $l->line->itemCode === 'feature.lang'))[0] ?? null;
            $lines[$name][] = [
                array_sum(array_map(fn ($l): int => $l->line->netVnd, $quote->lines)) === $quote->totals['net'] && $quote->totals['net'] === $prices[$name][$n],
                array_filter($quote->lines, fn ($l): bool => $l->line->discountVnd < $l->tierSavingVnd || $l->line->netVnd < 0) === [],
                $lang === null ? null : [$lang->line->unitPriceVnd, $lang->tierSavingVnd],
            ];
        }
    }

    expect($prices)->toBe(array_map(fn (array $c): array => $c[1], $canvas))
        // the lines add up to the price, each line's discount holds its tier saving: 50 000 a language after the first
        ->and($lines)->toBe(array_map(fn (): array => [
            [true, true, null], [true, true, [199_000, 0]], [true, true, [199_000, 50_000]], [true, true, [199_000, 100_000]],
        ], $canvas));
});

it('takes a commitment\'s step off the tiered retail, with the tiers\' saving outside the steps', function (): void {
    $features = ['feature.intro' => 1, 'feature.news' => 1, 'feature.lang' => 3];               // 229 000 + 99 000 + 497 000 = 825 000, 4 tasks
    qsStep('commitment_months', 12, 300);
    $lang = fn (Quote $q): array => array_values(array_map(fn ($l): array => [$l->line->unitPriceVnd, $l->line->quantity, $l->tierSavingVnd],
        array_filter($q->lines, fn ($l): bool => $l->line->itemCode === 'feature.lang')));
    $without = app(QuoteSiteComposition::class)->composition($features);
    $with = app(QuoteSiteComposition::class)->composition($features, 12);

    expect([$without->totals['net'], $without->composition['commitment_months'], $without->composition['discount_bp']])->toBe([759_000, null, 800])   // 8 % → 759 000
        ->and([$with->totals['net'], $with->composition['commitment_months'], $with->composition['discount_bp']])->toBe([729_000, 12, 1_100])           // 11 % → 734 250 → 729 000
        ->and($lang($without))->toBe([[199_000, 3, 100_000]])
        ->and($lang($with))->toBe([[199_000, 3, 100_000]]);
});

it('records no commitment that lowers nothing, the tiers\' saving notwithstanding', function (): void {
    // 1 basis point more off for 12 months: 676 000 less the step for 3 tasks, rounded down to 9 000, is the same price
    $features = ['feature.intro' => 1, 'feature.news' => 1, 'feature.lang' => 2];               // 229 000 + 99 000 + 348 000 = 676 000
    qsStep('commitment_months', 12, 1);
    $catalog = SiteCatalog::at(CarbonImmutable::now());
    $without = app(QuoteSiteComposition::class)->price($catalog, $features);
    $with = app(QuoteSiteComposition::class)->price($catalog, $features, 12);
    $quote = app(QuoteSiteComposition::class)->composition($features, 12);
    $lang = array_values(array_filter($quote->lines, fn ($l): bool => $l->line->itemCode === 'feature.lang'))[0];

    expect([$with['retail'], $with['tier_bp']])->toBe([676_000, $without['tier_bp'] + 1])
        ->and($with['price'])->toBe($without['price'])
        ->and($quote->composition['commitment_months'])->toBeNull()
        ->and($quote->totals['net'])->toBe($without['price'])
        ->and([$lang->line->quantity, $lang->tierSavingVnd])->toBe([2, 50_000]);
});

it('does not take an order for a service priced by tier yet', function (): void {
    $write = (int) DB::table('billing_items')->where('code', 'service.write')->value('id');
    $before = app(QuoteOrder::class)->handle(['service.write' => 1])->totals['net'];
    DB::transaction(function () use ($write, $before): void {
        $id = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $write, 'effective_from' => DB::raw('now()'), 'price_vnd' => $before]);
        DB::table('billing_item_price_tiers')->insert(['price_id' => $id, 'from_unit' => 2, 'unit_price_vnd' => intdiv($before, 2)]);
    });

    expect(qsRefusal(fn () => app(QuoteOrder::class)->handle(['service.write' => 1])))->toBe([QuoteRefused::NOT_ON_SALE, ['items' => ['service.write']]]);
});
