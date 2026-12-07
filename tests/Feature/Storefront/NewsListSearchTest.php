<?php

use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Storefront\Search\SiteSearch;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\StorefrontCards;

/*
 * A news list's own search box (beside the category chips): a plain GET form to the list itself. With
 * words to look for, the list shows the posts of this category and those below it that match them,
 * accents or not, ranked as the site search ranks them, with no featured card; the page is kept out
 * of search engines (the plain list is the one indexed) and its next page keeps the words. Nothing
 * found says so. Other card lists (projects, products, jobs) have no box.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
});

/** Tin tức (news cards) with two child categories and a category beside it; returns the categories by slug. */
function newsSearchSite(int $extraInternal = 0): array
{
    $siteId = StorefrontCards::site();

    return app(Tenancy::class)->enter($siteId, function () use ($extraInternal): array {
        $news = StorefrontCards::news();
        $news->update(['list_template' => 'grid-news']);
        $internal = StorefrontCards::category('Tin nội bộ', 'tin-noi-bo', $news, 'grid-news');
        $industry = StorefrontCards::category('Tin ngành', 'tin-nganh', $news, 'grid-news', 1);
        $other = StorefrontCards::category('Năng lực', 'nang-luc', null, 'grid-project');
        $at = fn (int $day): CarbonImmutable => CarbonImmutable::parse('2026-11-01 08:00', 'UTC')->addDays($day);
        StorefrontCards::post($internal, 'Khánh thành nhà máy số 3', 'khanh-thanh', $at(1));
        StorefrontCards::post($industry, 'Xu hướng tự động hóa trong cơ khí', 'xu-huong', $at(2));
        StorefrontCards::post($industry, 'Công nghệ in 3D kim loại', 'in-3d', $at(3));
        StorefrontCards::post($internal, 'Đào tạo an toàn lao động', 'dao-tao', $at(4));
        StorefrontCards::post($other, 'Nhà máy CNC mới', 'nha-may-cnc', $at(5));
        for ($i = 1; $i <= $extraInternal; $i++) {
            StorefrontCards::post($internal, "Bản tin nhà máy số {$i}", "ban-tin-{$i}", $at(10 + $i));
        }

        return ['tin-tuc' => $news, 'tin-noi-bo' => $internal, 'tin-nganh' => $industry, 'nang-luc' => $other];
    });
}

function newsSearchGet(string $uri): string
{
    app()->forgetScopedInstances();

    return test()->get('http://mau.platform.test'.$uri)->assertOk()->getContent();
}

it('shows the search box beside the chips on a news list, and the plain list stays indexed with its featured card', function (): void {
    newsSearchSite();
    $html = newsSearchGet('/tin-tuc');

    expect($html)->toContain('<form class="sf-list-search" role="search" aria-label="Tìm bài viết" action="http://mau.platform.test/tin-tuc" method="get">')
        ->and($html)->toContain('name="q" value=""')
        ->and($html)->toContain('placeholder="Tìm bài viết..."')
        ->and($html)->toContain('<span class="sr-only">Tìm bài viết</span>')
        ->and(strpos($html, 'class="sf-chips"'))->toBeLessThan(strpos($html, 'class="sf-list-search"'))
        ->and($html)->toContain('sf-card--featured')
        ->and($html)->not->toContain('noindex');
});

it('lists the posts of the category and those below it that match the words, accents or not, with no featured card', function (): void {
    newsSearchSite();
    $html = newsSearchGet('/tin-tuc?q=nha+may');

    expect($html)->toContain('Khánh thành nhà máy số 3')
        ->and($html)->not->toContain('Xu hướng tự động hóa')
        ->and($html)->not->toContain('Công nghệ in 3D')
        // a post of a category outside this one is never listed here
        ->and($html)->not->toContain('Nhà máy CNC mới')
        ->and($html)->not->toContain('sf-card--featured')
        ->and($html)->toContain('name="q" value="nha may"')
        ->and($html)->toContain('<meta name="robots" content="noindex,follow">')
        ->and($html)->toContain('<link rel="canonical" href="http://mau.platform.test/tin-tuc">');
});

it('searches a child category alone and says when nothing matches', function (): void {
    newsSearchSite();

    $words = '?q='.rawurlencode('đào tạo');

    expect($internal = newsSearchGet('/tin-noi-bo'.$words))->toContain('Đào tạo an toàn lao động')
        ->and($internal)->not->toContain('Khánh thành nhà máy')
        ->and($industry = newsSearchGet('/tin-nganh'.$words))->not->toContain('Đào tạo an toàn lao động')
        ->and($industry)->toContain('Không tìm thấy bài viết phù hợp.')
        ->and($industry)->toContain('name="q" value="đào tạo"');
});

it('treats a word too short to look for as the plain list', function (): void {
    newsSearchSite();
    $html = newsSearchGet('/tin-tuc?q=a');

    expect($html)->toContain('Xu hướng tự động hóa')
        ->and($html)->toContain('sf-card--featured')
        ->and($html)->not->toContain('noindex')
        ->and($html)->toContain('name="q" value="a"');
});

it('pages the results and keeps the words on the next page, which leads back to the first results', function (): void {
    newsSearchSite(12);
    $first = newsSearchGet('/tin-tuc?q=nha+may');

    // thirteen posts match: twelve on the first page, the next one after them
    expect(preg_match('~href="(http://mau\.platform\.test/tin-tuc\?q=nha\+may&amp;sau=[0-9A-Z]{26})"~', $first, $next))->toBe(1)
        ->and(substr_count($first, 'class="sf-card '))->toBe(12);

    $second = newsSearchGet(html_entity_decode(substr($next[1], strlen('http://mau.platform.test'))));

    expect(substr_count($second, 'class="sf-card '))->toBe(1)
        ->and($second)->toContain('href="http://mau.platform.test/tin-tuc?q=nha+may"')
        ->and($second)->toContain('<meta name="robots" content="noindex,follow">');
});

it('gives no search box to project, product or job card lists', function (): void {
    $categories = newsSearchSite();

    expect(newsSearchGet('/nang-luc'))->not->toContain('sf-list-search')
        ->and(newsSearchGet('/nang-luc?q=nha+may'))->toContain('Nhà máy CNC mới')
        ->and($categories['nang-luc'])->toBeInstanceOf(Taxonomy::class);
});

it('reads the results in a fixed number of reads, however many posts match', function (): void {
    // a warm look first: per-site reads that outlive a request (settings, identity) are then loaded
    $count = function (int $extra): int {
        StorefrontCards::reset();
        newsSearchSite($extra);
        newsSearchGet('/tin-tuc?q=nha+may');

        return countQueries(fn () => newsSearchGet('/tin-tuc?q=nha+may'));
    };
    $few = $count(0);
    $many = $count(12);

    expect($many)->toBe($few);
});

it('reads on past the newest posts of a large site until the page holds the older matches of a small category', function (): void {
    newsSearchSite();
    $siteId = (int) DB::table('sites')->where('name', 'Xưởng Mẫu')->value('id');
    // more uncategorized posts with the words than the search gathers, all newer than the category's posts:
    // the search walks the newest posts a window at a time, and the first window holds none of Tin ngành's
    $at = CarbonImmutable::parse('2026-12-01 08:00', 'UTC');
    $rows = [];
    foreach (range(1, SiteSearch::EXAMINE + 5) as $n) {
        $rows[] = ['site_id' => $siteId, 'ulid' => (string) Str::ulid(), 'type' => 'post', 'status' => 'published', 'published_at' => $at->subMinutes($n), 'meta' => '{}', 'created_at' => now(), 'updated_at' => now()];
    }
    app(Tenancy::class)->enter($siteId, function () use ($rows, $siteId): void {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('entries')->insert($chunk);
        }
        $ids = DB::table('entries')->whereIn('ulid', array_column($rows, 'ulid'))->pluck('id');
        $translations = [];
        $words = [];
        foreach ($ids as $id) {
            $translations[] = ['site_id' => $siteId, 'entry_id' => $id, 'locale' => 'vi', 'title' => 'Nhà máy chung', 'slug' => 'chung-'.$id, 'status' => 'published', 'body' => '{}', 'created_at' => now(), 'updated_at' => now()];
            foreach (['nha', 'may'] as $word) {
                $words[] = ['site_id' => $siteId, 'locale' => 'vi', 'word' => $word, 'entry_id' => $id, 'weight' => 1];
            }
        }
        foreach (array_chunk($translations, 500) as $chunk) {
            DB::table('entry_translations')->insert($chunk);
        }
        foreach (array_chunk($words, 1000) as $chunk) {
            DB::table('entry_search_words')->insert($chunk);
        }
        $industry = Taxonomy::query()->where('parent_id', StorefrontCards::news()->id)->where('position', 1)->firstOrFail();
        StorefrontCards::post($industry, 'Nhà máy thép mới mở', 'nha-may-thep', CarbonImmutable::parse('2026-11-10 08:00', 'UTC'));
    });

    $html = newsSearchGet('/tin-nganh?q=nha+may');

    expect($html)->toContain('Nhà máy thép mới mở')
        ->and($html)->not->toContain('Nhà máy chung')
        ->and($html)->not->toContain('Không tìm thấy bài viết phù hợp.');
});
