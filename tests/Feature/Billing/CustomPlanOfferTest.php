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

/** Changes the stored catalog, past what its own checks take one step at a time. */
function cpoCatalog(Closure $change): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->transaction(function () use ($admin, $change): void {
        $admin->statement('set local session_replication_role = replica');
        $change($admin);
    });
}

function cpoItem(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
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
        ->and($offer->onePageBases)->toBe(['feature.lp'])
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

it('starts from no ready plan whose features cannot be bought as they are', function (string $plan, Closure $change): void {
    expect(cpoOffer()->startFrom($plan))->not->toBeNull();
    cpoCatalog($change);
    expect(cpoOffer()->startFrom($plan))->toBeNull();
})->with([
    'one no longer sold on its own' => ['plan.biz', fn ($admin) => $admin->table('billing_items')->where('code', 'feature.news')->update(['is_sold' => false])],
    'two of what is held once' => ['plan.biz', fn ($admin) => $admin->table('billing_plan_items')->where(['plan_item_id' => cpoItem('plan.biz'), 'feature_item_id' => cpoItem('feature.news')])->update(['qty' => 2])],
    'one that needs several pages, on one' => ['plan.lpk', fn ($admin) => $admin->table('billing_plan_items')->insert(['plan_item_id' => cpoItem('plan.lpk'), 'feature_item_id' => cpoItem('feature.news'), 'qty' => 1])],
]);

it('neither offers nor sells a plan sold by quote only, and prices what is exactly that plan by its features', function (): void {
    cpoCatalog(fn ($admin) => $admin->table('billing_items')->where('code', 'plan.biz')->update(['is_quote_only' => true]));
    $offer = cpoOffer();

    expect($offer->quote(CPO_CHOICE)['tip'])->toBeNull()
        ->and($offer->startFrom('plan.biz'))->toBeNull()
        ->and($offer->quote([...CPO_CHOICE, 'feature.proj' => 1]))->toMatchArray(['refusal' => null, 'tip' => null])
        ->and($offer->quote([...CPO_CHOICE, 'feature.proj' => 1])['figures'])->toMatchArray(['price' => 389_000, 'tasks' => 3, 'step_bp' => 800, 'exact' => null, 'via' => null]);
});

it('points to a plan by what is paid with tax', function (int $rate, bool $told): void {
    // the choice is 349 000 and taxed at nothing, the plan 299 000 before its own tax
    cpoCatalog(function ($admin) use ($rate): void {
        $admin->table('billing_item_prices')->update(['vat_rate_bp' => 0]);
        $admin->table('billing_item_prices')->where('item_id', cpoItem('plan.biz'))->update(['vat_rate_bp' => $rate]);
    });

    expect(cpoOffer()->quote(CPO_CHOICE)['tip'] !== null)->toBe($told);
})->with(['328 900' => [1_000, true], '358 800' => [2_000, false]]);

it('points to no plan that would leave fewer AI words or images', function (string $column): void {
    cpoCatalog(fn ($admin) => $admin->table('billing_items')->where('code', 'plan.biz')->update([$column => 1]));

    expect(cpoOffer()->quote(CPO_CHOICE)['tip'])->toBeNull();
})->with(['ai_words_monthly', 'ai_images_monthly']);

it('promises the next step only when every way of reaching it gives it', function (): void {
    expect(cpoOffer()->quote(CPO_CHOICE)['figures']['next'])->toBe(['tasks' => 3, 'bp' => 800]);
    // one of the features that can be added costs the platform more than it is sold for
    DB::connection('pgsql_admin')->table('billing_item_costs')->insert(['item_id' => cpoItem('feature.jobs'),
        'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'cost_vnd' => 900_000]);

    expect(cpoOffer()->quote(CPO_CHOICE)['figures'])->toMatchArray(['price' => 349_000, 'step_bp' => 500, 'next' => null]);
});

it('promises no step that two dear features together would be refused at', function (): void {
    $choice = [...CPO_CHOICE, 'feature.jobs' => 1];
    $cost = fn (string $code, int $vnd) => DB::connection('pgsql_admin')->table('billing_item_costs')->insert(['item_id' => cpoItem($code),
        'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'cost_vnd' => $vnd]);
    $cost('feature.roles', 250_000);
    expect(cpoOffer()->quote($choice)['figures']['next'])->toBe(['tasks' => 5, 'bp' => 1200]);
    $cost('feature.flow', 200_000);
    $offer = cpoOffer();

    expect($offer->quote([...$choice, 'feature.roles' => 1, 'feature.docs' => 1])['refusal'])->toBeNull()
        ->and($offer->quote([...$choice, 'feature.flow' => 1, 'feature.docs' => 1])['refusal'])->toBeNull()
        ->and($offer->quote([...$choice, 'feature.roles' => 1, 'feature.flow' => 1])['refusal'])->not->toBeNull()
        ->and($offer->quote($choice)['figures']['next'])->toBeNull();
});

it('promises no step that completing a ready plan would be refused at', function (): void {
    $choice = ['feature.intro' => 1, 'feature.news' => 1, 'feature.prod' => 1, 'feature.flow' => 1];
    expect(cpoOffer()->quote($choice)['figures']['next'])->toBe(['tasks' => 5, 'bp' => 1200]);
    DB::connection('pgsql_admin')->table('billing_item_costs')->insert(['item_id' => cpoItem('feature.flow'),
        'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'cost_vnd' => 239_400]);

    expect(cpoOffer()->quote([...$choice, 'feature.svc' => 1, 'feature.proj' => 1])['refusal'])->not->toBeNull()
        ->and(cpoOffer()->quote($choice)['figures']['next'])->toBeNull();
});

it('calls a ready plan the best price only while its features cost no less without it', function (): void {
    $biz = [...CPO_CHOICE, 'feature.proj' => 1];
    expect(cpoOffer()->quote($biz)['figures'])->toMatchArray(['price' => 299_000, 'best' => true]);
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert(['item_id' => cpoItem('plan.biz'),
        'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'price_vnd' => 420_000, 'yearly_months' => 10, 'apply_to' => 'renewal']);

    expect(cpoOffer()->quote($biz)['figures'])->toMatchArray(['price' => 420_000, 'best' => false])
        // nor is the next step's percent promised to who would complete that plan
        ->and(cpoOffer()->quote(CPO_CHOICE)['figures']['next'])->toBeNull();
});

it('calls no ready plan the best price while more costs less, in a larger plan or joined with another', function (array $holds, bool $docsAlone, int $biz, int $ind): void {
    $choice = [...CPO_CHOICE, 'feature.proj' => 1];
    cpoCatalog(function ($admin) use ($holds, $docsAlone, $biz, $ind): void {
        $admin->table('plans')->where('key', 'ind')->update(['is_active' => true]);
        $admin->table('billing_items')->where('code', 'plan.ind')->update(['is_sold' => true, 'is_coming_soon' => false]);
        $admin->table('billing_plan_items')->where('plan_item_id', cpoItem('plan.ind'))->delete();
        foreach ($holds as $feature) {
            $admin->table('billing_plan_items')->insert(['plan_item_id' => cpoItem('plan.ind'), 'feature_item_id' => cpoItem('feature.'.$feature), 'qty' => 1]);
        }
        $admin->table('billing_item_prices')->where('item_id', cpoItem('plan.ind'))->update(['price_vnd' => $ind]);
        $admin->table('billing_item_prices')->where('item_id', cpoItem('plan.biz'))->update(['price_vnd' => $biz]);
        $admin->table('billing_items')->where('code', 'feature.docs')->update(['is_sold' => $docsAlone]);
    });

    expect(cpoOffer()->quote($choice)['figures'])->toMatchArray(['price' => $biz, 'best' => false]);
})->with([
    'a larger plan' => [['intro', 'news', 'svc', 'proj', 'docs'], true, 299_000, 289_000],
    'a larger plan sold only whole' => [['intro', 'news', 'svc', 'proj', 'docs'], false, 299_000, 289_000],
    'joined with a plan that lacks one of them' => [['intro', 'news', 'svc', 'docs'], true, 379_000, 289_000],
]);

it('calls a ready plan the best price only by what is paid with tax too', function (): void {
    // one by one 389 000, taxed at nothing; the plan 379 000 before its own tax
    cpoCatalog(function ($admin): void {
        $admin->table('billing_item_prices')->update(['vat_rate_bp' => 0]);
        $admin->table('billing_item_prices')->where('item_id', cpoItem('plan.biz'))->update(['price_vnd' => 379_000]);
    });
    $choice = [...CPO_CHOICE, 'feature.proj' => 1];
    expect(cpoOffer()->quote($choice)['figures'])->toMatchArray(['price' => 379_000, 'best' => true]);
    cpoCatalog(fn ($admin) => $admin->table('billing_item_prices')->where('item_id', cpoItem('plan.biz'))->update(['vat_rate_bp' => 1_000]));

    expect(cpoOffer()->quote($choice)['figures'])->toMatchArray(['price' => 379_000, 'best' => false]);
});

it('knows every base of one page', function (): void {
    cpoCatalog(fn ($admin) => $admin->table('billing_item_grants')->where(['item_id' => cpoItem('feature.intro'), 'feature_key' => 'site.pages_max'])->update(['value' => '1']));
    $offer = cpoOffer();

    expect($offer->onePageBases)->toBe(['feature.lp', 'feature.intro'])
        ->and($offer->quote(['feature.intro' => 1, 'feature.news' => 1])['refusal'])->toContain('Tin tức')
        ->and($offer->quote(['feature.lp' => 1, 'feature.news' => 1])['refusal'])->toContain('Tin tức');
});

it('sells once what adds only to the AI of all the customer’s websites', function (string $key, int $max): void {
    cpoCatalog(function ($admin) use ($key): void {
        $admin->table('billing_item_grants')->where('item_id', cpoItem('feature.lang'))->delete();
        $admin->table('billing_item_grants')->insert(['item_id' => cpoItem('feature.lang'), 'feature_key' => $key, 'value' => '1000']);
    });

    expect(cpoRows()['feature.lang'])->toMatchArray(['max' => $max, 'unit' => $max === 1 ? null : ['key' => $key, 'size' => 1000]]);
})->with([['ai.words_monthly', 1], ['media.storage_mb', 20]]);

it('names a feature by its short name when it refuses it', function (): void {
    expect(cpoRows()['feature.proj']['name'])->toContain(' · ')
        ->and(cpoOffer()->quote(['feature.lp' => 1, 'feature.proj' => 1])['refusal'])->not->toContain(' · ');
});

it('tells the price beside the features one by one, the step reached and the next', function (): void {
    expect(cpoOffer()->quote(CPO_CHOICE)['figures'])->toBe([
        'price' => 349_000, 'retail' => 377_000, 'saved' => 28_000, 'tasks' => 2, 'step_bp' => 500, 'next' => ['tasks' => 3, 'bp' => 800],
        'exact' => null, 'best' => false, 'via' => null,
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
