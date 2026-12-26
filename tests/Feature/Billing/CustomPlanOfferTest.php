<?php

use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\AiCosting;
use App\Modules\Billing\Support\CustomPlanOffer;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * What a customer may put together as a plan of its own (CustomPlanOffer): which features, how many of each,
 * what they cost beside the ready plans, and why a choice is refused. On the starting catalog, with the plans
 * lpk, biz and ind open.
 */

const CPO_CHOICE = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1];       // 377 000, 2 tasks → 349 000

beforeEach(function (): void {
    cpoReset();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->whereIn('key', ['lpk', 'biz', 'ind'])->update(['is_active' => true]);
});

afterEach(function (): void {
    cpoReset();
});

function cpoReset(): void
{
    seedTenancy();
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->whereIn('key', ['ai_costing', 'catalog_version'])->delete();
}

function cpoOffer(string $locale = 'vi'): CustomPlanOffer
{
    return CustomPlanOffer::read($locale);
}

/** @return array<string, array<string, mixed>> */
function cpoRows(): array
{
    return array_column(cpoOffer()->features, null, 'code');
}

it('offers what is sold on its own, with its price, its unit and how many can be taken', function (): void {
    $offer = cpoOffer();
    $rows = cpoRows();

    expect($offer->sellable)->toBeTrue()
        ->and($offer->name)->toBe('Gói tùy chỉnh')
        ->and($offer->onePageBase)->toBe('feature.lp')
        ->and($offer->severalPagesBase)->toBe('feature.intro')
        // neither one in every plan already nor one not sold yet
        ->and(array_intersect(['feature.seo', 'feature.vb', 'feature.cart'], array_keys($rows)))->toBe([])
        ->and($rows['feature.lang'])->toBe(['code' => 'feature.lang', 'name' => 'Thêm ngôn ngữ', 'note' => null, 'price' => 199_000, 'second' => 149_000,
            'unit' => ['key' => 'locales.extra', 'size' => 1], 'max' => 20, 'base' => false, 'needs_pages' => false])
        ->and($rows['feature.pg10'])->toMatchArray(['second' => null, 'unit' => ['key' => 'site.pages_max', 'size' => 10], 'max' => 20])
        // it adds storage too, but a second one would switch nothing on
        ->and($rows['feature.prod'])->toMatchArray(['unit' => null, 'max' => 1])
        ->and(array_keys(array_filter($rows, fn (array $row): bool => $row['base'])))->toBe(['feature.lp', 'feature.intro'])
        ->and(collect($rows)->where('needs_pages', true)->keys()->sort()->values()->all())
        ->toBe(['feature.docs', 'feature.jobs', 'feature.news', 'feature.pg10', 'feature.prod', 'feature.proj', 'feature.svc'])
        ->and(cpoOffer('en')->features[0]['name'])->not->toBe($offer->features[0]['name']);
});

it('starts from the features of a ready plan for sale', function (): void {
    expect(cpoOffer()->startFrom('PLAN.BIZ'))->toBe(['feature.intro' => 1, 'feature.news' => 1, 'feature.proj' => 1, 'feature.svc' => 1])
        ->and(cpoOffer()->startFrom('plan.shop'))->toBeNull()
        ->and(cpoOffer()->startFrom('plan.free'))->toBeNull()
        ->and(cpoOffer()->startFrom('khong-co'))->toBeNull();
});

it('tells the price beside the features one by one, the step reached and the next', function (): void {
    expect(cpoOffer()->quote(CPO_CHOICE)['figures'])->toBe([
        'price' => 349_000, 'retail' => 377_000, 'saved' => 28_000, 'tasks' => 2, 'step_bp' => 500, 'next' => ['tasks' => 3, 'bp' => 800],
        'exact' => null, 'via' => null,
    ]);
});

it('names the ready plan it is, or is priced through, by the price an order takes', function (array $features, ?string $exact, ?string $via): void {
    $figures = cpoOffer()->quote($features)['figures'];

    expect($figures['exact']['code'] ?? null)->toBe($exact)
        ->and($figures['via']['code'] ?? null)->toBe($via)
        ->and($figures['next'])->toBeNull()
        ->and($figures['price'])->toBe(app(QuoteSiteComposition::class)->composition($features)->totals['net']);
})->with([
    'exactly' => [[...CPO_CHOICE, 'feature.proj' => 1], 'plan.biz', null],
    'through' => [[...CPO_CHOICE, 'feature.proj' => 1, 'feature.jobs' => 1], null, 'plan.biz'],
]);

it('points to the ready plan that gives more for no more', function (): void {
    $offer = cpoOffer();

    expect($offer->quote(CPO_CHOICE)['tip'])->toBe([
        'features' => ['feature.intro' => 1, 'feature.news' => 1, 'feature.proj' => 1, 'feature.svc' => 1],
        'plan' => ['code' => 'plan.biz', 'name' => 'Website doanh nghiệp, tổ chức'], 'adds' => [cpoRows()['feature.proj']['name']],
        'price' => 299_000, 'saved' => 50_000,
    ])
        ->and($offer->quote(['feature.intro' => 1, 'feature.lang' => 1])['tip'])->toBeNull()   // every plan joined costs more
        ->and($offer->quote([...CPO_CHOICE, 'feature.proj' => 1])['tip'])->toBeNull();         // a ready plan already
});

it('refuses in words that tell nothing of a cost, and quotes nothing then', function (array $features, string $reason): void {
    $quote = cpoOffer()->quote($features);

    expect($quote)->toBe(['refusal' => (new QuoteRefused($reason, ['items' => ['Tin tức']]))->text(), 'figures' => null, 'tip' => null])
        ->and(fn () => cpoOffer()->assertSold($features))->toThrow(QuoteRefused::class, $reason);
})->with([
    'nothing chosen' => [[], QuoteRefused::EMPTY],
    'no base' => [['feature.news' => 1], QuoteRefused::ONE_BASE],
    'one page, and news' => [['feature.lp' => 1, 'FEATURE.NEWS' => 1], QuoteRefused::NEEDS_PAGES],
    'news twice' => [['feature.intro' => 1, 'feature.news' => 2], QuoteRefused::INVALID],
    'over the most' => [['feature.intro' => 1, 'feature.lang' => 21], QuoteRefused::INVALID],
    'not sold yet' => [['feature.intro' => 1, 'feature.vb' => 1], QuoteRefused::NOT_ON_SALE],
    'not a code' => [['feature.intro' => 1, 'x' => 1], QuoteRefused::UNKNOWN_ITEM],
]);

it('sells no custom plan while the catalog has none or its AI is not costed, and still the ready ones', function (Closure $without): void {
    $without();
    $offer = cpoOffer();

    expect($offer->sellable)->toBeFalse()
        ->and($offer->quote(CPO_CHOICE)['refusal'])->toBe(__('billing.quote.refusal.custom_not_sold'))
        ->and($offer->quote(['feature.lp' => 1])['figures']['exact']['code'] ?? null)->toBe('plan.lpk');
})->with([
    'no custom plan' => [fn () => DB::connection('pgsql_admin')->table('billing_items')->where('is_composition', true)->delete()],
    'no AI costing' => [fn () => DB::table('platform_settings')->where('group_name', 'billing')->where('key', 'ai_costing')->delete()],
]);

it('promises no step for a price no step gave', function (): void {
    // nothing costs the platform but 7 000 ₫ of AI, no plan is open, and one task takes 50 % off
    $admin = DB::connection('pgsql_admin');
    $admin->table('plans')->update(['is_active' => false]);
    $past = DB::raw("clock_timestamp() - interval '1 minute'");
    foreach (DB::table('billing_items')->where('kind', 'feature')->pluck('id', 'code') as $code => $id) {
        $admin->table('billing_item_costs')->insert(['item_id' => $id, 'effective_from' => $past, 'cost_vnd' => 0]);
        if (in_array($code, ['feature.intro', 'feature.news'], true)) {
            $admin->table('billing_item_prices')->insert(['item_id' => $id, 'effective_from' => $past, 'price_vnd' => $code === 'feature.intro' ? 20_000 : 10_000, 'apply_to' => 'new_only']);
        }
    }
    $admin->table('billing_discount_rules')->insert(['group_key' => 'custom_pack', 'basis' => 'task_count', 'min_value' => 1, 'discount_bp' => 5_000, 'effective_from' => $past]);
    AiCosting::fromArray(['word_micro_vnd' => 1, 'image_vnd' => 1_000, 'fee_multiplier_bp' => 10_000, 'base_words' => 0,
        'words_per_task' => 0, 'base_images' => 7, 'images_per_task' => 0])->save('console');

    expect(cpoOffer()->quote(['feature.intro' => 1, 'feature.news' => 1])['figures'])
        ->toMatchArray(['price' => 19_000, 'retail' => 30_000, 'saved' => 11_000, 'step_bp' => 0, 'next' => null]);
});

it('reads the catalog once, in as many queries whatever it holds, and quotes with none', function (): void {
    $count = 0;
    DB::listen(function (QueryExecuted $query) use (&$count): void {
        $count++;
    });
    $offer = cpoOffer();
    [$few, $offered] = [$count, count($offer->features)];
    $offer->quote(CPO_CHOICE);
    expect($count)->toBe($few);

    DB::connection('pgsql_admin')->table('billing_items')->where('kind', 'feature')->update(['is_coming_soon' => false, 'is_sold' => true]);
    DB::connection('pgsql_admin')->table('plans')->where('key', 'shop')->update(['is_active' => true]);
    $count = 0;
    $offer = cpoOffer();
    expect($count)->toBe($few)->and(count($offer->features))->toBeGreaterThan($offered);

    // the price, and the tip with every ready plan on sale joined: 0.1 ms measured on this whole catalog
    $count = 0;
    expect($offer->quote(CPO_CHOICE)['tip'])->not->toBeNull()->and($count)->toBe(0);
});
