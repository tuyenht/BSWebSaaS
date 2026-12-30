<?php

use App\Modules\Admin\Http\Controllers\PricePageController;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\PricePage;
use App\Modules\Billing\Actions\QuoteOrder;
use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\IncludedFeatureStates;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Billing\Support\PublicPriceList;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Shared\Support\ReleaseStamp;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

/*
 * The platform's public price page. Every price on it is the one a quote charges, nothing that cannot be
 * bought carries a price, nothing is said that the product does not do today, and one visitor's request leaves
 * no trace on the page the next one is given.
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
    $admin->table('platform_settings')->where('group_name', 'billing')->whereIn('key', ['ai_costing', 'catalog_version', CheckoutSwitch::KEY])->delete();
    $admin->table('platform_settings')->where('group_name', PlatformBrand::GROUP)->where('key', PlatformBrand::KEY)->delete();
    app(PlatformBrand::class)->forget();
}

function pricePageGet(string $path = '/bang-gia', array $headers = []): TestResponse
{
    return test()->get('http://'.config('tenancy.platform_host').$path, $headers);
}

function pricePageList(string $locale = 'vi'): PublicPriceList
{
    return PublicPriceList::at(Catalog::now(), $locale);
}

it('draws the logo staff uploaded for the platform', function (): void {
    config(['media.driver' => 'cloudflare', 'media.cloudflare.base' => 'https://files.test']);
    app(PlatformSettings::class)->put(PlatformBrand::GROUP, PlatformBrand::KEY, ['logo' => 'sys/logo-0123456789ab.png']);
    app(PlatformBrand::class)->forget();

    expect((string) pricePageGet()->assertOk()->getContent())->toMatch('~class="bp-top__logo[^>]*>\s*<img src="https://files\.test/sys/logo-0123456789ab\.png\?w=640"~');
});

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

/** The platform switch that lets customers pay by themselves. */
function pricePageCheckout(bool $on): void
{
    DB::connection('pgsql_admin')->table('platform_settings')->updateOrInsert(
        ['group_name' => CatalogSettings::GROUP, 'key' => CheckoutSwitch::KEY], ['value' => json_encode($on)]);
}

/** @return ArrayObject<int, KeyWritten> each page kept from here on */
function pricePageKept(): ArrayObject
{
    $kept = new ArrayObject;
    Event::listen(KeyWritten::class, function (KeyWritten $event) use ($kept): void {
        if (str_starts_with($event->key, 'price-page:')) {
            $kept->append($event);
        }
    });

    return $kept;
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

it('gives a service or a level of it a price exactly while an order of it is quoted', function (): void {
    pricePageItem('service.build.2', ['is_coming_soon' => true]);
    $services = array_column(pricePageList()->services, null, 'code');
    $rows = DB::connection('pgsql_admin')->table('billing_items as i')->leftJoin('billing_items as p', 'p.id', '=', 'i.parent_item_id')
        ->join('billing_item_translations as t', fn ($join) => $join->on('t.item_id', '=', 'i.id')->where('t.locale', 'vi'))
        ->where('i.kind', 'service')->get(['i.code', 'p.code as parent', 't.name']);

    $priced = ['alone' => 0, 'level' => 0];
    foreach ($rows as $row) {
        $service = $services[$row->parent ?? $row->code] ?? null;
        if ($service === null || ($row->parent === null && $service['tiers'] !== [])) {
            continue; // not shown, or priced by its levels
        }
        try {
            $charged = app(QuoteOrder::class)->handle([$row->code => $service['minimum'] ?? 1])->lines[0]->line->unitPriceVnd;
        } catch (QuoteRefused) {
            $charged = null;
        }
        $shown = $row->parent === null ? $service['price'] : (array_column($service['tiers'], 'price', 'name')[$row->name] ?? null);
        expect($shown)->toBe($charged, $row->code);
        $priced[$row->parent === null ? 'alone' : 'level'] += $charged === null ? 0 : 1;
    }

    expect($priced['alone'])->toBeGreaterThan(0)->and($priced['level'])->toBeGreaterThan(0);
    expect(array_column($services['service.build']['tiers'], 'soon'))->toBe([false, true, false])
        ->and($services['service.build']['tiers'][1]['price'])->toBeNull();
    // the starting catalog holds a price of the email service, which is quoted by hand
    expect(pricePageText(pricePageGet()))->not->toContain('79.000');
});

it('lists no AI pack, and says nothing of topping up, while an order takes none', function (): void {
    pricePageCheckout(true);
    $packs = DB::connection('pgsql_admin')->table('billing_items')->where('kind', 'ai_pack')->where('is_sold', true)->pluck('code');

    expect($packs)->not->toBeEmpty()->and(pricePageList()->packs)->toBe([]);
    foreach ($packs as $code) {
        expect(fn () => app(QuoteOrder::class)->handle([$code => 1]))->toThrow(QuoteRefused::class);
    }
    pricePageGet()->assertOk()->assertDontSee(__('price_page.ai', [], 'vi'))->assertDontSee(__('price_page.faq.words_more', [], 'vi'));
});

it('sells nothing by itself until customers can pay by themselves', function (): void {
    config(['signup.enabled' => true]);
    $page = pricePageGet()->assertOk();
    $page->assertDontSee('goi=')->assertDontSee(__('price_page.button.choose', [], 'vi'))
        ->assertSee(__('price_page.faq.missing_contact', [], 'vi'))->assertDontSee(__('price_page.faq.missing_a', [], 'vi'))
        ->assertSee(__('price_page.add_lead_contact', [], 'vi'));
    foreach (pricePageProducts($page) as $product) {
        expect(array_column($product['offers'], 'availability'))->toBe([])->and($product['offers'][0]['price'])->toBeInt();
    }

    pricePageCheckout(true); // read on the next visit, though the page was kept
    $page = pricePageGet()->assertOk();
    $page->assertSee('goi=plan.biz')->assertSee(__('price_page.button.choose', [], 'vi'))
        ->assertSee(__('price_page.faq.missing_a', [], 'vi'))->assertDontSee(__('price_page.faq.missing_contact', [], 'vi'))
        ->assertDontSee(__('price_page.add_lead_contact', [], 'vi'));
    foreach (pricePageProducts($page) as $product) {
        expect(array_unique(array_column($product['offers'], 'availability')))->toBe(['https://schema.org/InStock']);
    }

    pricePageCheckout(false);
    pricePageGet()->assertDontSee('goi=');
});

it('says of the free trial only the limits a trial website has', function (): void {
    $fit = (string) DB::connection('pgsql_admin')->table('billing_item_translations')->where('locale', 'vi')
        ->where('item_id', DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.free')->value('id'))->value('fit');
    $text = pricePageText(pricePageGet()->assertOk());

    expect($text)->toContain('30 trang và bài viết')->toContain('30 sản phẩm')->toContain((string) __('price_page.trial.where', [], 'vi'))
        ->and($fit)->not->toBe('')
        ->and($text)->not->toContain($fit)->not->toContain('quảng cáo nền tảng')->not->toContain('xem trước');
});

it('rounds what is saved down, and says a plan with added features is paid by the month', function (): void {
    $page = pricePageGet()->assertOk();
    $text = pricePageText($page);

    expect($text)->toContain('−16%')->not->toContain('−17%') // two months of twelve
        ->and(substr_count($text, (string) __('price_page.monthly_only', [], 'vi')))->toBe(2);
    $checked = 0;
    foreach (pricePageList()->plans as $plan) {
        if ($plan['separately'] !== null && $plan['monthly'] !== null && $plan['separately'] > $plan['monthly']) {
            $save = intdiv(($plan['separately'] - $plan['monthly']) * 100, $plan['separately']);
            $page->assertSee(__('price_page.separately', ['price' => number_format($plan['separately'], 0, ',', '.')."\u{A0}₫/tháng", 'save' => $save.'%'], 'vi'));
            $checked++;
        }
    }
    expect($checked)->toBeGreaterThan(0);
});

it('never tells more room than a plan gives', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('plan_features')->where('feature_key', 'media.storage_mb')->update(['value' => json_encode(1960)]);
    CatalogSettings::bumpVersion();

    expect(pricePageText(pricePageGet()->assertOk()))->toContain('1,9 GB')->not->toContain('2 GB');
});

it('says no VAT is added while every price is under a 0 % rate', function (): void {
    pricePageGet()->assertSee(__('price_page.vat', ['vat' => '10% VAT'], 'vi'));

    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_item_prices cascade');
    $admin->table('billing_item_prices')->insert(['item_id' => $admin->table('billing_items')->where('code', 'plan.ind')->value('id'),
        'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'price_vnd' => 499_000, 'tax_code' => 'none', 'vat_rate_bp' => 0]);
    CatalogSettings::bumpVersion();

    expect(pricePageList()->vatBp)->toBe(0);
    pricePageGet()->assertOk()->assertSee(__('price_page.vat_zero', [], 'vi'))->assertDontSee('chưa gồm');
});

it('shows no discount step above what its group gives at most', function (): void {
    DB::connection('pgsql_admin')->table('billing_discount_rules')->insert(['group_key' => 'content_updates', 'basis' => 'cap', 'min_value' => 0,
        'discount_bp' => 700, 'effective_from' => DB::raw("clock_timestamp() - interval '1 second'")]);

    $content = array_column(pricePageList()->services, null, 'code')['service.content'];
    expect($content['quantity_steps'])->toBe([[10, 500], [30, 700]])->and($content['commitment_steps'])->toBe([[12, 500]]);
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
    pricePageCheckout(true);
    $page = pricePageGet()->assertOk();
    $shop = array_values(array_filter(pricePageList()->plans, static fn (array $plan): bool => $plan['code'] === 'plan.shop'))[0];

    expect($shop['state'])->toBe('soon')
        ->and([$shop['monthly'], $shop['yearly'], $shop['separately']])->toBe([null, null, null]);
    $page->assertSee($shop['name'])->assertSee(__('price_page.soon_badge'))->assertDontSee('goi=plan.shop')->assertDontSee('649.000');
    expect(array_column(pricePageProducts($page), 'name'))->not->toContain($shop['name']);
});

it('says «sắp có» of a feature in every plan that does not run yet, as of one the catalog marks as coming', function (): void {
    pricePageItem('feature.mail', ['is_coming_soon' => true]);
    $page = pricePageText(pricePageGet()->assertOk());
    $included = array_filter(pricePageList()->features, static fn (array $feature): bool => $feature['everywhere']);

    expect(array_column($included, 'code'))->toContain('feature.export', 'feature.mail', 'feature.float');
    foreach ($included as $feature) {
        $soon = $feature['code'] === 'feature.mail' || IncludedFeatureStates::runs($feature['code']) === false;
        $marked = $feature['name'].' ('.__('price_page.soon').')';

        expect($feature['state'])->toBe($soon ? 'soon' : 'held', $feature['code'])
            ->and($feature['price'])->toBeNull()
            ->and($page)->toContain($feature['name']);
        $soon ? expect($page)->toContain($marked) : expect($page)->not->toContain($marked);
    }
});

it('shows a scheduled price once it starts and keeps no page past that moment', function (): void {
    $at = CarbonImmutable::parse('2026-12-24 10:00:00');

    expect(PricePageController::secondsToKeep($at, null))->toBe(3600)
        ->and(PricePageController::secondsToKeep($at, $at->addDays(2)))->toBe(3600)
        ->and(PricePageController::secondsToKeep($at, $at->addSeconds(90), 0.4))->toBe(89)
        ->and(PricePageController::secondsToKeep($at, $at->addMilliseconds(500)))->toBe(0)
        ->and(PricePageController::secondsToKeep($at, $at->addSeconds(2), 5.0))->toBe(0);

    $kept = pricePageKept();
    pricePageGet()->assertOk();
    pricePagePrice('plan.ind', 519_000, '90 seconds');
    CatalogSettings::bumpVersion(); // as its writer does
    pricePageGet()->assertOk();
    expect($kept)->toHaveCount(2)->and($kept[0]->seconds)->toBe(3600)
        ->and($kept[1]->seconds)->toBeGreaterThan(30)->toBeLessThanOrEqual(90);
    DB::connection('pgsql_admin')->statement('delete from billing_item_prices where effective_from > clock_timestamp()');

    pricePagePrice('plan.biz', 319_000, '2 days');
    CatalogSettings::bumpVersion();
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

it('shows the name and the support contact the platform chose, and a change of them at once', function (): void {
    $text = pricePageText(pricePageGet()->assertOk());
    expect($text)->toContain((string) config('admin.brand.name'))->not->toContain('Nền tảng Mới');

    app(PlatformSettings::class)->put(PlatformBrand::GROUP, PlatformBrand::KEY, ['name' => 'Nền tảng Mới', 'support_email' => 'cham-soc@nen-tang.test']);
    $page = pricePageGet()->assertOk()->assertSee('cham-soc@nen-tang.test', false)->assertDontSee('support@platform.test', false);
    expect(pricePageText($page))->toContain('Nền tảng Mới')
        ->and((string) $page->getContent())->toMatch('~<title>[^<]*Nền tảng Mới[^<]*</title>~u');
});

it('is drawn again by a release that changes its words or its code', function (): void {
    pricePageGet()->assertOk();
    expect(countQueries(fn () => pricePageGet()))->toBe(1);

    $stamp = new ReflectionProperty(ReleaseStamp::class, 'current');
    $running = ReleaseStamp::current();
    try {
        $stamp->setValue(null, 'the next release');
        expect(countQueries(fn () => pricePageGet()->assertOk()))->toBeGreaterThan(1);
        $stamp->setValue(null, $running); // rolled back: its own page, still kept
        expect(countQueries(fn () => pricePageGet()->assertOk()))->toBe(1);
    } finally {
        $stamp->setValue(null, $running);
    }
});

it('is drawn by one visitor while the others wait for it', function (): void {
    $kept = pricePageKept();
    pricePageGet()->assertOk();
    $key = $kept[0]->key;
    Cache::forget($key);

    Sleep::fake();
    $other = Cache::lock(PricePageController::drawingKey('vi'), 15);
    expect($other->get())->toBeTrue();
    Sleep::whenFakingSleep(function () use ($key, $other): void {
        Cache::put($key, 'drawn by the other visitor', 60);
        $other->release();
    });

    expect(pricePageGet()->assertOk()->getContent())->toBe('drawn by the other visitor');
    Cache::forget($key);
    pricePageGet()->assertSee('<h1', false);
    expect(Cache::lock(PricePageController::drawingKey('vi'), 1)->get())->toBeTrue(); // given back
});

it('costs one query when kept and a fixed number when not', function (): void {
    warmPlatformBrand(); // in production a request of the last minute has filled the shared copy of the platform's name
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
    foreach (['/bang-gia', '/en/pricing'] as $path) { // a customer's website has no such page
        test()->get('http://a.test'.$path)->assertNotFound()->assertDontSee('bp-cards')->assertDontSee(__('price_page.off_heading', [], 'vi'));
    }
});

it('answers not found, out of search, while switched off or with no plan to show', function (): void {
    config(['billing.price_page.enabled' => false]);
    foreach (['/bang-gia' => 'vi', '/en/pricing' => 'en'] as $path => $locale) {
        pricePageGet($path)->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex')
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertSee(__('price_page.off_heading', [], $locale))->assertDontSee('299.000')
            ->assertSee('href="mailto:support@platform.test?subject=', false)->assertSee(__('price_page.button.talk', [], $locale));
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
    pricePageCheckout(true);
    pricePageGet()->assertDontSee('signup.test')->assertSee('mailto:support@platform.test?subject=', false)
        ->assertDontSee(__('price_page.button.choose', [], 'vi'))->assertDontSee(__('price_page.button.try', [], 'vi').'</a>', false);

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
