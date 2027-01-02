<?php

use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Storefront\Support\PageGroup;
use App\Modules\Storefront\Support\TermsPageLink;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Rendering\PageFrame;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Tests\Fixtures\StorefrontCards;

/*
 * «Khung trang»: a page may leave out the website's header or footer, show a bar of links to its sections
 * and keep a column beside its text. A page that says nothing is drawn as before, and a page without a
 * footer still carries the links a visitor must always find.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $this->swap(Vite::class, new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null): HtmlString
        {
            return new HtmlString(collect((array) $entrypoints)->map(fn (string $entry): string => '<script type="module" src="/'.$entry.'"></script>')->implode(''));
        }
    });
});

/**
 * A website with one page holding $blocks in the frame $frame.
 *
 * @param  array<string, mixed>|null  $frame
 * @param  list<array<string, mixed>>  $blocks
 */
function pageFrameSite(?array $frame, array $blocks, string $path = '/rieng', ?callable $with = null): int
{
    $siteId = StorefrontCards::site('Xưởng Mẫu', 'mau.platform.test');
    app(Tenancy::class)->enter($siteId, function () use ($frame, $blocks, $path, $with): void {
        SiteRoute::query()->where('path', $path)->delete(); // a new website already has a home page
        $page = StorefrontCards::page($path, 'Trang riêng', $blocks);
        $page->update(['meta' => $frame === null ? [] : ['frame' => $frame]]);
        $with !== null && $with($page);
    });

    return $siteId;
}

function pageFrameHtml(string $path = '/rieng'): string
{
    return (string) test()->get('http://mau.platform.test'.$path)->assertOk()->getContent();
}

/** A published page under $parent. */
function pageFrameChild(?Entry $parent, string $slug, string $title, int $position, string $status = 'published'): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => $status, 'published_at' => now(), 'parent_id' => $parent?->id, 'position' => $position]);
    $page->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => $status, 'body' => ['blocks' => []]]);
    SiteRoute::query()->create(['locale' => 'vi', 'path' => '/'.$slug, 'entry_id' => $page->id]);

    return $page;
}

$features = ['type' => 'features', 'props' => ['heading' => 'Ưu điểm', 'items' => [['title' => 'Nhanh']]]];
$faq = ['type' => 'faq', 'props' => ['heading' => 'Câu hỏi', 'items' => [['q' => 'Hỏi?', 'a' => 'Đáp.']]]];
$steps = ['type' => 'process', 'props' => ['heading' => 'Các bước', 'steps' => [['title' => 'Một']]]];
$hero = ['type' => 'hero', 'props' => ['heading' => 'Mở đầu']];

it('draws a page that follows the website the same with no frame, an empty one or one it cannot read', function (?array $frame) use ($features): void {
    pageFrameSite($frame, [$features]);
    $html = pageFrameHtml();

    expect($html)->toContain('<footer class="site-footer"')
        ->not->toContain('sf-ptoc')->not->toContain('sf-beside')->not->toContain('sf-page-end')->not->toContain('sf-frame.css');
})->with([[null], [[]], [['head' => 'bay', 'foot' => 7, 'toc' => 'yes', 'side' => ['x']]]]);

it('leaves out the header and the footer of a blank page, never the content', function () use ($features): void {
    pageFrameSite(['head' => 'none', 'foot' => 'none'], [$features], '/rieng', function (): void {
        SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'header', 'value' => ['top_bar' => true]]);
    });
    $html = pageFrameHtml();

    expect($html)->not->toContain('<header')->not->toContain('site-footer')
        ->toContain('id="noi-dung"')->toContain('Ưu điểm')
        ->toContain('<h1 class="page__title">Trang riêng</h1>')
        // nothing to say at the end: no empty band
        ->not->toContain('sf-page-end');
});

it('draws every header and footer the editor offers differently from the website’s own', function () use ($hero, $features): void {
    // a header lies only over a picture that is there
    $site = pageFrameSite(null, [], '/rieng', function (Entry $page) use ($hero, $features): void {
        $hero['props']['image_url'] = StorefrontCards::media('bia', 1600, 900)->id;
        $page->translations()->firstOrFail()->update(['body' => ['blocks' => [$hero, $features]]]);
    });
    $clean = static fn (string $html): string => (string) preg_replace(['~nonce="[^"]*"~', '~name="_token" value="[^"]*"~'], '', $html);
    $own = $clean(pageFrameHtml());
    expect(PageFrame::drawn('head'))->toContain('site')->and(PageFrame::drawn('foot'))->toContain('site');
    foreach (['head', 'foot'] as $part) {
        foreach (PageFrame::drawn($part) as $value) {
            app(Tenancy::class)->enter($site, fn () => SiteRoute::query()->where('path', '/rieng')->firstOrFail()->entry->update(['meta' => ['frame' => [$part => $value]]]));
            expect($clean(pageFrameHtml()) === $own)->toBe($value === 'site', "{$part} {$value}");
        }
    }
});

it('reads no side column for a legal text, which has room for none: what it holds is not said of the page', function () use ($faq, $features): void {
    pageFrameSite(['side' => 'right', 'side_from' => 'shared'], [$features], '/rieng', function (Entry $page) use ($faq): void {
        $page->update(['page_kind' => PageKind::Legal]);
        SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'layout_blocks', 'value' => ['post_aside' => ['vi' => ['blocks' => [$faq]]]]]);
    });

    expect(pageFrameHtml())->not->toContain('Hỏi?')->not->toContain('FAQPage')->not->toContain('sf-beside');
});

it('keeps the links to the terms at the end of a page without a footer', function () use ($features): void {
    pageFrameSite(['foot' => 'none'], [$features], '/rieng', function (): void {
        $terms = pageFrameChild(null, 'dieu-khoan', 'Điều khoản', 0);
        SiteSetting::query()->create(['group_name' => TermsPageLink::SETTING_GROUP, 'key' => TermsPageLink::SETTING_KEY, 'value' => ['ulid' => $terms->ulid]]);
    });
    $html = pageFrameHtml();

    expect($html)->not->toContain('site-footer')
        ->toMatch('~<footer class="sf-page-end">.*href="/dieu-khoan".*</footer>~s')
        ->toContain('resources/css/sf-frame.css');
});

it('keeps the footer of the home page whatever its frame says', function () use ($features): void {
    pageFrameSite(['head' => 'none', 'foot' => 'none'], [$features], '/');

    expect(pageFrameHtml('/'))->toContain('<footer class="site-footer"');
});

it('links to each named section from a bar, past the opening photo', function () use ($hero, $features, $faq, $steps): void {
    $named = $faq;
    $named['props'] += ['nav_label' => 'Hỏi đáp', 'anchor_id' => 'hoi-dap'];
    pageFrameSite(['toc' => true], [$hero, $features, $named, $steps]);
    $html = pageFrameHtml();
    preg_match('~<nav class="sf-ptoc".*?</nav>~s', $html, $bar);
    preg_match_all('~href="#([^"]+)">([^<]+)<~', $bar[0] ?? '', $links);

    expect($links[2])->toBe(['Ưu điểm', 'Hỏi đáp', 'Các bước'])
        ->and($links[1][1])->toBe('hoi-dap')
        ->and($html)->toContain('resources/js/sf-toc.js');
    foreach ($links[1] as $id) {
        expect(substr_count($html, 'id="'.$id.'"'))->toBe(1);
    }
});

it('prints a heading in the bar as it is written, and hides an entry on the screens that do not show its block', function () use ($features, $faq, $steps): void {
    $features['props']['heading'] = 'Ống <50mm';
    $faq['props']['hide_on'] = 'mobile';
    pageFrameSite(['toc' => true], [$features, $faq, $steps]);
    preg_match('~<nav class="sf-ptoc".*?</nav>~s', pageFrameHtml(), $bar);

    expect($bar[0] ?? '')->toContain('>Ống &lt;50mm<')
        ->toMatch('~<li class="sf-s--hide-mobile">\s*<a[^>]*>Câu hỏi<~')
        ->and(substr_count($bar[0] ?? '', '<li class='))->toBe(1);
});

it('has no bar with fewer than three named sections', function () use ($features, $faq, $steps): void {
    $left = $steps;
    $left['props']['nav_hide'] = 'yes';
    pageFrameSite(['toc' => true], [$features, $faq, $left, ['disabled' => true] + $steps]);

    expect(pageFrameHtml())->not->toContain('sf-ptoc')->not->toContain('sf-toc.js')->not->toContain('id="phan-');
});

it('lists the pages of the same group beside the text, the opening photo above both', function () use ($hero, $features): void {
    pageFrameSite(['side' => 'left'], [$hero, $features], '/rieng', function (Entry $page): void {
        $parent = pageFrameChild(null, 'nhom', 'Nhóm', 0);
        $page->update(['parent_id' => $parent->id, 'position' => 2]);
        pageFrameChild($parent, 'mot', 'Trang một', 1);
        pageFrameChild($parent, 'ba', 'Trang ba', 3);
        pageFrameChild($parent, 'nhap', 'Trang nháp', 4, 'draft');
        pageFrameChild(null, 'ngoai', 'Trang ngoài', 5);
    });
    $html = pageFrameHtml();
    preg_match('~<nav class="sf-beside__group".*?</nav>~s', $html, $group);
    preg_match_all('~href="([^"]+)"( aria-current="page")?>([^<]+)<~', $group[0] ?? '', $links);

    expect($links[3])->toBe(['Trang một', 'Trang riêng', 'Trang ba'])
        ->and($links[1])->toBe(['/mot', '/rieng', '/ba'])
        ->and($links[2])->toBe(['', ' aria-current="page"', ''])
        ->and($html)->toContain('class="sf-beside sf-beside--left"')
        ->and(strpos($html, 'Mở đầu'))->toBeLessThan(strpos($html, 'sf-beside sf-beside--left'))
        ->and(strpos($html, 'Ưu điểm'))->toBeGreaterThan(strpos($html, 'sf-beside__main'));
});

it('has no column when the page stands alone', function () use ($features): void {
    pageFrameSite(['side' => 'right'], [$features]);

    expect(pageFrameHtml())->not->toContain('sf-beside');
});

it('shows the website’s own side column beside a page that asks for it', function () use ($features): void {
    pageFrameSite(['side' => 'right', 'side_from' => 'shared'], [$features], '/rieng', function (): void {
        SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'layout_blocks', 'value' => ['post_aside' => ['vi' => ['blocks' => [
            ['type' => 'recent_posts', 'props' => ['heading' => 'Tin mới']],
            ['type' => 'consult', 'props' => ['heading' => 'Cần tư vấn?']],
        ]]]]]);
    });
    $html = pageFrameHtml();

    expect($html)->toMatch('~<aside class="sf-beside__side".*Cần tư vấn\?.*</aside>~s')->not->toContain('Tin mới');
});

it('reads the group of a page in three queries however many pages it has', function (): void {
    $siteId = pageFrameSite(null, []);
    app(Tenancy::class)->enter($siteId, function (): void {
        $parent = pageFrameChild(null, 'nhom', 'Nhóm', 0);
        foreach (range(1, 12) as $n) {
            pageFrameChild($parent, "trang-{$n}", "Trang {$n}", $n);
        }
        $parent = $parent->fresh();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $items = app(PageGroup::class)->of($parent, 'vi');

        expect($items)->toHaveCount(12)->and(count(DB::getQueryLog()))->toBeLessThanOrEqual(4);
        DB::disableQueryLog();
    });
});

it('stores only what differs from the website’s frame', function (): void {
    $blank = PageFrame::preset('blank');

    expect(PageFrame::intoMeta(['facts' => 1, 'frame' => ['toc' => true]], PageFrame::SITE))->toBe(['facts' => 1])
        ->and(PageFrame::intoMeta([], $blank))->toBe(['frame' => ['head' => 'none', 'foot' => 'none']])
        ->and(PageFrame::stored(['side_from' => 'shared'] + PageFrame::SITE))->toBe([])
        ->and(PageFrame::ofMeta(PageFrame::intoMeta([], $blank)))->toBe($blank)
        ->and(PageFrame::preset('nothing'))->toBeNull();
    foreach (array_keys(PageFrame::PRESETS) as $name) {
        expect(PageFrame::presetOf(PageFrame::preset($name)))->toBe($name);
    }
    expect(PageFrame::presetOf(PageFrame::read(['head' => 'none', 'toc' => true])))->toBe(PageFrame::CUSTOM)
        ->and(PageFrame::presetOf(PageFrame::read(['side' => 'right', 'side_from' => 'shared'])))->toBe('side');
});

it('lets a transparent header lie only over a wide opening block', function (): void {
    expect(PageFrame::liesUnder(['type' => 'hero', 'props' => []]))->toBeTrue()
        ->and(PageFrame::liesUnder(['type' => 'hero_slider', 'props' => ['cat_from' => 'none']]))->toBeTrue()
        ->and(PageFrame::liesUnder(['type' => 'hero_slider', 'props' => ['cat_from' => 'cats']]))->toBeFalse()
        ->and(PageFrame::liesUnder(['type' => 'hero_slider', 'props' => ['ads' => [['url' => '/x']]]]))->toBeFalse()
        ->and(PageFrame::liesUnder(['type' => 'features']))->toBeFalse()
        ->and(PageFrame::liesUnder(null))->toBeFalse();
});
