<?php

use App\Modules\Admin\Http\Controllers\PricePageController;
use App\Modules\Admin\Support\PricePage;
use App\Modules\Billing\Actions\QuoteOrder;
use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Billing\Support\PublicPriceList;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * The platform's public price page. Every price on it is the one a quote charges, nothing that cannot be
 * bought carries a price, and one visitor's request leaves no trace on the page the next one is given.
 * Run on the starting catalog, with the free plan and the plans lpk, biz and ind open.
 */

beforeEach(function (): void {
    pricePageReset();
    (new BillingCatalogSeeder)->run();
    $admin = DB::connection('pgsql_admin');
    $admin->table('plans')->whereIn('key', ['free', 'lpk', 'biz', 'ind'])->update(['is_active' => true]);
    PlanComposition::rederive($admin->table('billing_items')->whereIn('code', ['plan.free', 'plan.lpk', 'plan.biz', 'plan.ind'])
        ->pluck('id')->map(static fn (mixed $id): int => Cast::int($id))->values()->all());
    config([
        'billing.price_page.enabled' => true, 'signup.enabled' => false,
        'support.phone' => null, 'support.zalo' => null, 'support.mailbox' => 'support@platform.test',
    ]);
});

afterEach(function (): void {
    pricePageReset();
});

function pricePageReset(): void
{
    seedTenancy();
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->whereIn('key', ['ai_costing', 'catalog_version'])->delete();
}

function pricePageGet(string $path = '/bang-gia', array $headers = []): TestResponse
{
    return test()->get('http://'.config('tenancy.platform_host').$path, $headers);
}

function pricePageList(string $locale = 'vi'): PublicPriceList
{
    return PublicPriceList::at(Catalog::now(), $locale);
}

/** The page as text, tags out and spaces folded. */
function pricePageText(TestResponse $response): string
{
    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('/<(script|style)\b.*?<\/\1>/s', '', (string) $response->getContent())))));
}

/** A price of $code dated $when, a PostgreSQL interval from now (the privileged role may date one in the past). */
function pricePagePrice(string $code, int $vnd, string $when, ?int $yearlyMonths = 10): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('billing_item_prices')->insert([
        'item_id' => $admin->table('billing_items')->where('code', $code)->value('id'),
        'effective_from' => DB::raw("clock_timestamp() + interval '{$when}'"), 'price_vnd' => $vnd, 'yearly_months' => $yearlyMonths,
    ]);
}

function pricePageItem(string $code, array $values): void
{
    DB::connection('pgsql_admin')->table('billing_items')->where('code', $code)->update($values);
}

/** @return list<array<string, mixed>> the products of the page's structured data */
function pricePageProducts(TestResponse $response): array
{
    preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', (string) $response->getContent(), $found);

    return json_decode($found[1] ?? '', true, 32, JSON_THROW_ON_ERROR)['@graph'];
}

it('shows each plan at the price a quote charges, for a month and for a year', function (): void {
    $sale = array_filter(pricePageList()->plans, static fn (array $plan): bool => $plan['state'] === 'sale');
    $page = pricePageGet()->assertOk();

    expect(array_column($sale, 'code'))->toBe(['plan.lpk', 'plan.biz', 'plan.ind']);
    foreach ($sale as $plan) {
        $month = app(QuoteSiteComposition::class)->plan($plan['code'], 'monthly')->totals['net'];
        $year = app(QuoteSiteComposition::class)->plan($plan['code'], 'yearly')->totals['net'];
        expect([$plan['monthly'], $plan['yearly']])->toBe([$month, $year]);
        $page->assertSee(number_format($month, 0, ',', '.')."\u{A0}₫")->assertSee(number_format($year, 0, ',', '.')."\u{A0}₫");
    }

    $offers = array_map(static fn (array $product): array => array_column($product['offers'], 'price'), pricePageProducts($page));
    expect($offers)->toBe(array_values(array_map(static fn (array $plan): array => [$plan['monthly'], $plan['yearly']], $sale)));
});

it('shows a service at the price an order charges, and no price for one quoted by hand', function (): void {
    $checked = 0;
    foreach (pricePageList()->services as $service) {
        if ($service['state'] !== 'sale') {
            expect($service['price'])->toBeNull();

            continue;
        }
        if ($service['tiers'] === []) {
            $quote = app(QuoteOrder::class)->handle([$service['code'] => $service['minimum'] ?? 1]);
            expect($quote->lines[0]->line->unitPriceVnd)->toBe($service['price']);
            $checked++;
        }
    }

    expect($checked)->toBeGreaterThan(0);
    // the starting catalog holds a price of the email service, which is quoted by hand
    expect(pricePageText(pricePageGet()))->not->toContain('79.000');
});

it('never shows a plan that is closed, or one whose first price has not started', function (): void {
    DB::connection('pgsql_admin')->table('plans')->where('key', 'lpk')->update(['is_active' => false]);
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_item_prices cascade');
    pricePagePrice('plan.ind', 499_000, '-1 minute');
    pricePagePrice('plan.biz', 299_000, '3 days');

    expect(array_column(pricePageList()->plans, 'code'))->toBe(['plan.ind', 'plan.shop'])
        ->and(pricePageProducts(pricePageGet()->assertOk()))->toHaveCount(1);
});

it('gives a plan not open yet no price, no offer and no way to buy it', function (): void {
    config(['signup.enabled' => true]);
    $page = pricePageGet()->assertOk();
    $shop = array_values(array_filter(pricePageList()->plans, static fn (array $plan): bool => $plan['code'] === 'plan.shop'))[0];

    expect($shop['state'])->toBe('soon')
        ->and([$shop['monthly'], $shop['yearly'], $shop['separately']])->toBe([null, null, null]);
    $page->assertSee($shop['name'])->assertSee(__('price_page.soon_badge'))->assertDontSee('goi=plan.shop')->assertDontSee('649.000');
    expect(array_column(pricePageProducts($page), 'name'))->not->toContain($shop['name']);
});

it('shows a scheduled price once it starts and keeps no page past that moment', function (): void {
    $at = CarbonImmutable::parse('2026-12-24 10:00:00');

    expect(PricePageController::secondsToKeep($at, null))->toBe(3600)
        ->and(PricePageController::secondsToKeep($at, $at->addDays(2)))->toBe(3600)
        ->and(PricePageController::secondsToKeep($at, $at->addSeconds(90), 0.4))->toBe(89)
        ->and(PricePageController::secondsToKeep($at, $at->addMilliseconds(500)))->toBe(0)
        ->and(PricePageController::secondsToKeep($at, $at->addSeconds(2), 5.0))->toBe(0);

    pricePagePrice('plan.biz', 319_000, '2 days');
    $list = pricePageList();
    $later = PublicPriceList::at(Catalog::now()->addDays(3), 'vi');
    $biz = static fn (PublicPriceList $list): array => array_column($list->plans, null, 'code')['plan.biz'];

    expect($biz($list)['monthly'])->toBe(299_000)
        ->and(abs($list->at->addDays(2)->diffInSeconds($list->changesAt)))->toBeLessThan(60)
        ->and($biz($list)['until'])->toEqual($list->changesAt)
        ->and($biz($later)['monthly'])->toBe(319_000);
    $offer = array_column(pricePageProducts(pricePageGet()), null, 'name')[$biz($list)['name']]['offers'][0];
    expect($offer['priceValidUntil'])->toBe($list->changesAt->setTimezone('Asia/Ho_Chi_Minh')->subDay()->format('Y-m-d'))
        ->and($offer['priceSpecification']['valueAddedTaxIncluded'])->toBeFalse();
});

it('is kept as a whole page per language and drawn again after any catalog write', function (): void {
    $vi = pricePageGet();
    $en = pricePageGet('/en/pricing');
    expect($vi->getContent())->toContain('<html lang="vi">')
        ->and($en->getContent())->toContain('<html lang="en">')
        ->and(pricePageGet()->getContent())->toBe($vi->getContent())
        ->and(pricePageGet('/en/pricing')->getContent())->toBe($en->getContent());

    // a text, written without raising the catalog's version
    DB::connection('pgsql_admin')->table('billing_item_translations')->where('locale', 'vi')
        ->where('item_id', DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.biz')->value('id'))
        ->update(['name' => 'Gói đổi tên']);
    pricePageGet()->assertSee('Gói đổi tên');

    // a price, as its writer does it: the row, then the version
    pricePagePrice('plan.biz', 309_000, '-1 second');
    DB::connection('pgsql_admin')->table('platform_settings')->updateOrInsert(
        ['group_name' => 'billing', 'key' => 'catalog_version'], ['value' => json_encode(['version' => 9_000])]);
    pricePageGet()->assertSee("309.000\u{A0}₫");

    DB::connection('pgsql_admin')->table('plans')->where('key', 'biz')->update(['is_active' => false]);
    pricePageGet()->assertDontSee('Gói đổi tên');
});

it('costs one query when kept and a fixed number when not', function (): void {
    expect(countQueries(fn () => pricePageGet()->assertOk()))->toBeLessThanOrEqual(22)
        ->and(countQueries(fn () => pricePageGet()->assertOk()))->toBe(1);
});

it('takes nothing of the request into the page', function (): void {
    $host = (string) config('tenancy.platform_host');
    $page = test()->get("http://{$host}:8443/bang-gia?x=probe-value", ['X-Forwarded-Host' => 'evil.test', 'Accept-Language' => 'en', 'Referer' => 'https://evil.test/'])->assertOk();

    $page->assertSee('<link rel="canonical" href="https://'.$host.'/bang-gia">', false)
        ->assertSee('<link rel="alternate" hreflang="en" href="https://'.$host.'/en/pricing">', false)
        ->assertSee('<link rel="alternate" hreflang="x-default" href="https://'.$host.'/bang-gia">', false)
        ->assertDontSee('8443')->assertDontSee('evil.test')->assertDontSee('probe-value');
    expect($page->headers->getCookies())->toBe([]);

    pricePageGet('/bang-gia', ['If-None-Match' => (string) $page->headers->get('ETag')])->assertStatus(304);
    test()->get('http://signup.test/bang-gia')->assertNotFound();
});

it('answers not found, out of search, while switched off or with no plan to show', function (): void {
    config(['billing.price_page.enabled' => false]);
    foreach (['/bang-gia' => 'vi', '/en/pricing' => 'en'] as $path => $locale) {
        pricePageGet($path)->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex')
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertSee(__('price_page.off_heading', [], $locale))->assertDontSee('299.000');
    }

    config(['billing.price_page.enabled' => true]);
    DB::connection('pgsql_admin')->table('plans')->update(['is_active' => false]);
    pricePageItem('plan.shop', ['is_coming_soon' => false]);
    pricePageGet()->assertNotFound()->assertSee(__('price_page.off_heading', [], 'vi'));
});

it('stays closed unless the setting says otherwise', function (): void {
    expect((require config_path('billing.php'))['price_page']['enabled'])->toBeFalse();
});

it('leads to sign-up only while sign-up is open, to the support desk otherwise', function (): void {
    pricePageGet()->assertDontSee('signup.test')->assertSee('mailto:support@platform.test?subject=', false);

    config(['signup.enabled' => true]);
    pricePageGet()
        ->assertSee('https://signup.test/dang-ky?goi=plan.biz&amp;ky=month', false)
        ->assertSee('https://signup.test/dang-ky?goi=plan.biz&amp;ky=year', false)
        ->assertSee('href="https://signup.test/dang-ky"', false)
        ->assertSee('mailto:support@platform.test?subject=', false); // the plan not open yet, and every service
    expect(PricePage::signupUrl('plan.biz', 'year'))->toBe('https://signup.test/dang-ky?goi=plan.biz&ky=year');
});

it('escapes what the catalog says, in the page and in its structured data', function (): void {
    DB::connection('pgsql_admin')->table('billing_item_translations')->where('locale', 'vi')
        ->where('item_id', DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.biz')->value('id'))
        ->update(['name' => 'A</script><img src=x onerror=1> & "B"']);
    $page = pricePageGet()->assertOk();

    $page->assertDontSee('<img src=x', false)->assertSee('A&lt;/script&gt;&lt;img src=x onerror=1&gt; &amp; &quot;B&quot;', false);
    expect(array_column(pricePageProducts($page), 'name'))->toContain('A</script><img src=x onerror=1> & "B"');
});

it('shows a text not approved yet in the source language', function (): void {
    $admin = DB::connection('pgsql_admin');
    $biz = $admin->table('billing_items')->where('code', 'plan.biz')->value('id');
    $name = static fn (string $locale): string => (string) $admin->table('billing_item_translations')->where('item_id', $biz)->where('locale', $locale)->value('name');

    pricePageGet('/en/pricing')->assertSee($name('en'));
    $admin->table('billing_item_translations')->where('item_id', $biz)->where('locale', 'en')->update(['status' => 'ai_draft']);
    pricePageGet('/en/pricing')->assertSee($name('vi'))->assertDontSee($name('en'));
});

it('has one main heading, a named table and both periods without any script', function (): void {
    $html = (string) pricePageGet()->assertOk()->getContent();

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toContain('role="region" tabindex="0"')
        ->and(substr_count($html, '<th scope="col">'))->toBe(1 + count(pricePageList()->plans))
        ->and($html)->toContain('<th scope="row">')
        ->and($html)->toContain('id="bp-month" value="month" autocomplete="off" checked')
        ->and(substr_count($html, 'data-bill="month"'))->toBe(substr_count($html, 'data-bill="year"'))
        ->and($html)->not->toContain('price_page.');
});
