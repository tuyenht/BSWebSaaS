<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Support\EntryTags;
use App\Modules\Forms\Models\Form;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\StorefrontCards;

/*
 * /llms.txt is one short text that tells AI tools what the website is and where its pages are: one per
 * public language, listing only what a visitor can open, each list bounded, in a fixed number of queries.
 */

const LLMS_HOST = 'http://mau.platform.test';

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    Cache::flush();
});

/** The next request starts as Octane starts one: no scoped instance and no cached controller carried over. */
function llmsFresh(): void
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
}

function llmsGet(string $path = '/llms.txt', string $host = LLMS_HOST): TestResponse
{
    llmsFresh();

    return test()->get($host.$path);
}

/** A website with $posts posts and $products products, a category tree, a tag and a page. */
function llmsSite(int $posts = 3, int $products = 2, string $name = 'Xưởng Mẫu', string $host = 'mau.platform.test', string $mark = ''): int
{
    $siteId = StorefrontCards::site($name, $host);
    app(Tenancy::class)->enter($siteId, function () use ($posts, $products, $mark): void {
        $at = CarbonImmutable::parse('2026-09-01 08:00', 'UTC');
        $news = StorefrontCards::news();
        foreach (range(1, $posts) as $n) {
            $post = StorefrontCards::post($news, "{$mark}Tin {$n}", "tin-{$n}", $at->addDays($n));
            if ($n <= 2) {
                app(EntryTags::class)->assign($post, 'vi', ['CNC']);
            }
        }
        $catalog = StorefrontCards::category($mark.'Sản phẩm', 'san-pham');
        StorefrontCards::catalog($catalog);
        StorefrontCards::category($mark.'Đồ gá', 'do-ga', $catalog)->translations()->update(['description' => 'Đồ gá theo bản vẽ.']);
        StorefrontCards::category($mark.'Dự án', 'du-an'); // nothing to read yet
        foreach (range(1, $products) as $n) {
            StorefrontCards::product("{$mark}Hàng {$n}", "hang-{$n}", $catalog, null, $at->addDays($n));
        }
        StorefrontCards::page('/bao-gia', $mark.'Báo giá [mới] <b>', []);
    });
    Cache::flush();

    return $siteId;
}

/** @param array<string, mixed> $value */
function llmsSeo(int $siteId, array $value): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'seo', 'key' => 'config'], ['value' => $value]));
    Cache::flush();
}

it('names the website, tells how to read a page, and lists its pages, categories, posts and products', function (): void {
    $siteId = llmsSite();
    llmsSeo($siteId, ['indexable' => true, 'descriptions' => ['vi' => 'Gia công cơ khí.']]);
    $response = llmsGet()->assertOk();
    $text = (string) $response->getContent();

    expect($text)->toStartWith("# Xưởng Mẫu\n\n> ")->toContain('`?format=markdown`')->toContain('`?format=llms`')
        ->toContain("\n## Trang chính\n\n- [")->toContain('('.LLMS_HOST.'/)')->toContain('- [Báo giá \[mới\] \<b>]('.LLMS_HOST.'/bao-gia)')
        ->toContain("\n## Danh mục\n")->toContain('- [Đồ gá]('.LLMS_HOST.'/do-ga)')
        ->toContain("\n## Bài viết mới\n\n- [Tin 3](".LLMS_HOST."/tin-tuc/tin-3)\n- [Tin 2]")
        ->toContain("\n## Sản phẩm mới\n\n- [Hàng 2](".LLMS_HOST."/hang-2)\n- [Hàng 1]")
        ->toContain("\n## Sơ đồ website\n\n- [sitemap.xml](".LLMS_HOST.'/sitemap.xml)')
        ->not->toContain('/the/cnc')->not->toContain('/du-an')
        ->and($response->headers->get('Content-Type'))->toBe('text/plain; charset=utf-8')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Language'))->toBe('vi')
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('s-maxage=')
        ->and($response->headers->getCookies())->toBe([]);

    preg_match_all('/\]\((\S+)\)/', $text, $links);
    foreach (array_unique($links[1]) as $url) {
        llmsGet(substr($url, strlen(LLMS_HOST)))->assertOk();
    }
});

it('lists nothing a visitor cannot open', function (): void {
    $siteId = llmsSite(posts: 6, products: 5);
    app(Tenancy::class)->enter($siteId, function (): void {
        $entry = fn (int $n): Entry => Entry::query()->findOrFail(SiteRoute::query()->where('path', "/tin-tuc/tin-{$n}")->value('entry_id'));
        $entry(1)->forceFill(['status' => 'draft'])->save();
        $entry(2)->delete();
        $entry(3)->forceFill(['status' => 'scheduled', 'published_at' => now()->addDay()])->save();
        $entry(4)->forceFill(['expires_at' => now()->subHour()])->save();
        $entry(5)->translations()->firstOrFail()->update(['status' => 'draft']);
        $product = fn (int $n) => Product::query()->findOrFail(SiteRoute::query()->where('path', "/hang-{$n}")->value('product_id'));
        $product(1)->forceFill(['status' => 'draft'])->save();
        $product(2)->delete();
        $product(3)->forceFill(['expires_at' => now()->subHour()])->save();
        $thanks = StorefrontCards::page('/cam-on', 'Cảm ơn', []);
        Form::query()->where('key', 'contact')->update(['settings' => json_encode(['redirect_entry' => $thanks->ulid])]);
    });
    Cache::flush();
    $text = (string) llmsGet()->assertOk()->getContent();

    expect($text)->toContain('/tin-tuc/tin-6)')->toContain('/hang-5)')->not->toContain('cam-on');
    foreach (range(1, 5) as $n) {
        expect($text)->not->toContain("/tin-{$n})");
    }
    foreach (range(1, 3) as $n) {
        expect($text)->not->toContain("/hang-{$n})");
    }
});

it('lists one website only', function (): void {
    llmsSite();
    llmsSite(name: 'Xưởng Khác', host: 'khac.platform.test', mark: 'Của khác ');

    expect(llmsGet()->getContent())->not->toContain('khac')->not->toContain('Khác')
        ->and(llmsGet(host: 'http://khac.platform.test')->getContent())->toContain('Của khác Tin 1')->not->toContain('mau.platform.test');
});

it('asks the database at most eleven questions of its own, however much the website holds, and lists twenty of the newest', function (): void {
    $siteId = llmsSite(posts: 24, products: 23);
    app(Tenancy::class)->enter($siteId, fn () => SiteProfile::query()->updateOrCreate(['site_id' => $siteId], ['brand_name' => 'Xưởng Mẫu']));
    $count = function (string $path): int {
        llmsGet($path);
        llmsFresh();
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->get(LLMS_HOST.$path)->assertOk();
        DB::disableQueryLog();

        // the tenant guard's own check runs in development only
        return count(array_filter(DB::getQueryLog(), static fn (array $query): bool => ! str_contains($query['query'], 'current_setting')));
    };
    $text = (string) llmsGet()->getContent();

    // finding the website and its state (two) comes before any address of it
    expect($count('/llms.txt') - 2)->toBeLessThanOrEqual(11)
        ->and(substr_count($text, '/tin-tuc/tin-'))->toBe(20)->and($text)->toContain('/tin-24)')->not->toContain('/tin-4)')
        ->and(substr_count($text, '/hang-'))->toBe(20);
});

it('lists a language\'s few old posts on a website with thousands of newer ones, the newest first', function (): void {
    $siteId = llmsSite(posts: 1, products: 1);
    app(Tenancy::class)->enter($siteId, function () use ($siteId): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        // 1,200 posts, a day newer each; English words for the newest and for one past the newest thousand
        DB::statement("insert into entries (ulid, site_id, type, status, published_at, created_at, updated_at)
            select 'LLMS'||lpad(n::text, 22, '0'), ?, 'post', 'published', timestamptz '2020-01-01' + n * interval '1 day', now(), now() from generate_series(1, 1200) n", [$siteId]);
        foreach ([[1200, 'newest'], [100, 'old']] as [$n, $slug]) {
            $entry = Entry::query()->where('ulid', 'LLMS'.str_pad((string) $n, 22, '0', STR_PAD_LEFT))->firstOrFail();
            $entry->translations()->create(['locale' => 'en', 'title' => $slug, 'slug' => $slug, 'status' => 'published', 'body' => ['blocks' => []]]);
            SiteRoute::query()->create(['locale' => 'en', 'path' => '/'.$slug, 'entry_id' => $entry->id]);
        }
    });
    Cache::flush();

    expect(llmsGet('/en/llms.txt')->assertOk()->getContent())->toMatch('~/en/newest\)\n[^\n]*/en/old\)~');
});

it('reads at most a thousand rows of each table a list starts from', function (): void {
    llmsSite();
    llmsGet();
    llmsFresh();
    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->get(LLMS_HOST.'/llms.txt')->assertOk();
    DB::disableQueryLog();
    $reads = [];
    foreach (array_column(DB::getQueryLog(), 'query') as $query) {
        if (str_contains($query, 'as "candidates"')) {
            preg_match('/from "(entries|taxonomies|products)".*?(?:type = \'(\w+)\'|$)/s', $query, $list);
            $reads[$list[2] ?? $list[1]] = substr_count($query, 'limit 1000');
        }
    }

    // pages: the top ones, those under another page, those with words in the language
    expect($reads)->toBe(['page' => 3, 'taxonomies' => 1, 'post' => 2, 'products' => 2]);
});

it('is kept by the edge no longer than the first end time among the items it lists', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-20 02:00', 'UTC'));
    $siteId = llmsSite();
    $kept = fn (): string => (string) llmsGet()->assertOk()->headers->get('Cache-Control');
    expect($kept())->toContain('stale-while-revalidate=60');

    app(Tenancy::class)->enter($siteId, function (): void {
        Product::query()->findOrFail(SiteRoute::query()->where('path', '/hang-1')->value('product_id'))->forceFill(['expires_at' => now()->addSeconds(90)])->save();
        Entry::query()->findOrFail(SiteRoute::query()->where('path', '/tin-tuc/tin-1')->value('entry_id'))->forceFill(['expires_at' => now()->addSeconds(200)])->save();
    });

    expect($kept())->toContain('s-maxage=90')->toContain('stale-while-revalidate=0');
});

it('lists the pages under another page with the top ones, the home page first', function (): void {
    $siteId = llmsSite();
    app(Tenancy::class)->enter($siteId, function (): void {
        $parent = StorefrontCards::page('/gioi-thieu-chung', 'Giới thiệu', []);
        StorefrontCards::page('/gioi-thieu-chung/doi-ngu', 'Đội ngũ', [])->forceFill(['parent_id' => $parent->id])->save();
    });
    Cache::flush();
    $text = (string) llmsGet()->assertOk()->getContent();

    expect($text)->toMatch('~## Trang chính\n\n- \[[^\]]+\]\('.preg_quote(LLMS_HOST, '~').'/\)\n~')
        ->and(strpos($text, '/gioi-thieu-chung)'))->toBeLessThan((int) strpos($text, '/gioi-thieu-chung/doi-ngu)'));
});

it('has one address: with a query string it answers with the plain one', function (): void {
    llmsSite();

    foreach (['x=1', 'format=markdown', '=1', '&&'] as $query) {
        llmsGet('/llms.txt?'.$query)->assertStatus(301)->assertRedirect(LLMS_HOST.'/llms.txt');
    }
});

it('has one text per public language, and one address for each', function (): void {
    $siteId = llmsSite();
    app(Tenancy::class)->enter($siteId, function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        SiteLocale::query()->create(['locale' => 'ja', 'is_default' => false, 'enabled' => true, 'is_public' => false]);
        $entry = StorefrontCards::page('/ve-chung-toi', 'Về chúng tôi', []);
        $entry->translations()->create(['locale' => 'en', 'title' => 'About us', 'slug' => 'about-us', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'en', 'path' => '/about-us', 'entry_id' => $entry->id]);
    });
    Cache::flush();
    $response = llmsGet('/en/llms.txt')->assertOk();

    expect($response->getContent())->toContain("\n## Main pages\n")->toContain('- [About us]('.LLMS_HOST.'/en/about-us)')->not->toContain('Tin 1')
        ->and($response->headers->get('Content-Language'))->toBe('en')
        ->and(llmsGet()->getContent())->not->toContain('About us');
    llmsGet('/vi/llms.txt')->assertStatus(301)->assertRedirect(LLMS_HOST.'/llms.txt');
    foreach (['/EN/llms.txt', '/En/llms.txt', '/en/llms.txt?=1'] as $spelling) {
        llmsGet($spelling)->assertStatus(301)->assertRedirect(LLMS_HOST.'/en/llms.txt');
    }
    llmsGet('/ja/llms.txt')->assertNotFound();
    llmsGet('/xx/llms.txt')->assertNotFound();
});

it('has none while the website is hidden from search engines or closed to AI tools, and names no sitemap that is off', function (): void {
    $siteId = llmsSite();
    llmsSeo($siteId, ['indexable' => false]);
    llmsGet()->assertNotFound();
    llmsSeo($siteId, ['indexable' => true, 'ai_bots' => false]);
    expect(llmsGet()->assertNotFound()->headers->get('Cache-Control'))->toContain('no-store');
    llmsSeo($siteId, ['indexable' => true, 'sitemap' => false]);
    expect(llmsGet()->assertOk()->getContent())->not->toContain('sitemap');
});

it('prints no empty list', function (): void {
    StorefrontCards::site();

    expect(llmsGet()->assertOk()->getContent())->toStartWith('# Xưởng Mẫu')->toContain('## Trang chính')->not->toContain('## Bài viết mới')->not->toContain('## Sản phẩm mới');
});
