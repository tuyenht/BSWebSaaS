<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Support\EntryTags;
use App\Modules\Forms\Models\Form;
use App\Modules\Provisioning\Actions\SeedMeasurementSite;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Storefront\Http\Middleware\ServePageFormat;
use App\Modules\Storefront\Markdown\PageDocument;
use App\Modules\Storefront\Markdown\PageFormat;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\StorefrontCards;

/*
 * `?format=markdown` and `?format=llms` read a public page out for AI tools, from the page's own HTML:
 * exactly the pages a visitor can open and a search engine may list, cached and purged like the page,
 * and never a word of a page that is hidden, unfinished or another website's.
 */

const PM_HOST = 'http://mau.platform.test';

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    Cache::flush();
});

/** A website with a post, a product, fourteen news and a page of blocks. Returns the site id. */
function pmSite(string $name = 'Xưởng Mẫu', string $host = 'mau.platform.test', string $mark = ''): int
{
    $siteId = StorefrontCards::site($name, $host);
    app(Tenancy::class)->enter($siteId, function () use ($mark, $name): void {
        $news = StorefrontCards::news();
        foreach (range(1, 14) as $n) {
            StorefrontCards::post($news, "{$mark}Tin số {$n}", "tin-so-{$n}", CarbonImmutable::parse('2026-09-01 08:00', 'UTC')->addDays($n), excerpt: 'Tóm tắt.');
        }
        $catalog = StorefrontCards::category('Sản phẩm', 'san-pham');
        StorefrontCards::catalog($catalog);
        $product = StorefrontCards::product($mark.'Đồ gá kiểm', 'do-ga-kiem', $catalog, StorefrontCards::media('anh-'.md5($name)), null, 'Đồ gá kiểm tra.');
        $product->translations()->update(['description' => '<h2>Thông số</h2><table><thead><tr><th>Hạng mục</th><th>Giá trị</th></tr></thead><tbody><tr><td>Độ chính xác</td><td>0,01 mm</td></tr><tr><td>Mã hàng</td><td>DG-01|A</td></tr></tbody></table>']);
        StorefrontCards::page('/bao-gia', $mark.'Báo giá', [
            ['type' => 'richtext', 'props' => ['heading' => 'Bảng giá', 'paragraphs' => ['Xem [liên hệ](/lien-he) <script>x</script>']]],
            ['type' => 'pricing', 'props' => ['heading' => 'Gói', 'plans' => [
                ['name' => 'Cơ bản', 'price' => 1500000, 'unit' => 'đ/lô', 'features' => "Đo kiểm\nGiao hàng"], ['name' => 'Dự án', 'price' => 4500000, 'unit' => 'đ/lô', 'features' => 'Kỹ sư riêng'],
            ]]],
        ]);
    });

    return $siteId;
}

/** @param array<string, mixed> $value */
function pmSeo(int $siteId, array $value): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'seo', 'key' => 'config'], ['value' => $value]));
    Cache::flush();
    app()->forgetScopedInstances();
}

/** The next request starts as Octane starts one: no scoped instance and no cached controller carried over. */
function pmFresh(): void
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
}

function pmGet(string $path): TestResponse
{
    pmFresh();

    return test()->get(str_starts_with($path, 'http') ? $path : PM_HOST.$path);
}

/** Asserts that neither reading of $path is given, and that its HTML names none. */
function pmHidden(string $path): void
{
    $join = str_contains($path, '?') ? '&' : '?';
    foreach (['markdown', 'llms'] as $format) {
        $response = pmGet($path.$join.'format='.$format)->assertNotFound();
        expect($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and((string) $response->headers->get('Content-Type'))->not->toContain('markdown');
    }
    expect(pmGet($path)->getContent())->not->toContain('text/markdown')->not->toContain('llms.txt');
}

it('prints the title once, then the description, the source with its change date, and the content', function (): void {
    $html = '<!doctype html><html lang="vi"><head><title>Tên | Web</title><meta name="description" content="- Tóm tắt"><meta property="article:modified_time" content="2026-12-20T08:00:00+07:00">'
        .'<link rel="canonical" href="https://an.test"></head><body><header>Đầu trang</header><main><p>Mở</p><h1>Tên bài</h1><p>Nội dung <a href="/b#x">B</a> <a href="/">về</a> <a href="https://khac.test/">K</a> <a href="/a.jpg">ảnh</a> <a href="/c">C<span class="sr-only">: chi tiết</span></a></p></main><footer>Chân trang</footer></body></html>';
    $page = PageDocument::read($html);

    expect($page?->markdown())->toStartWith("# Tên bài\n\n> \\- Tóm tắt\n\n")->toContain('2026-12-20')->toContain('<https://an.test>')->toEndWith("\n\nMở\n\nNội dung [B](https://an.test/b#x) [về](https://an.test/) [K](https://khac.test/) [ảnh](https://an.test/a.jpg) [C](https://an.test/c)\n")
        ->not->toContain('Đầu trang')->not->toContain('Chân trang')
        ->and(substr_count((string) $page?->markdown(), "\n# "))->toBe(0)
        // reading it twice reads the same page; its own address, another website and a picture are no page to list
        ->and($page?->links())->toEndWith("\n\n- [B](https://an.test/b)\n- [C: chi tiết](https://an.test/c)\n")
        ->and($page?->markdown())->toBe($page?->markdown());
});

it('lists at most two hundred links, each address once', function (): void {
    $links = implode('', array_map(static fn (int $n): string => '<a href="/p'.$n.'">P'.$n.'</a><a href="/p'.$n.'">Lại</a>', range(1, 250)));
    $page = PageDocument::read('<html lang="vi"><head><link rel="canonical" href="https://an.test/x"></head><body><main><h1>T</h1>'.$links.'</main></body></html>');

    expect(substr_count((string) $page?->links(), "\n- ["))->toBe(200)->and($page?->links())->not->toContain('Lại');
});

it('prints the description once when the line under the title repeats it, and keeps the same words in the content', function (string $main, string $body): void {
    $page = PageDocument::read('<html lang="vi"><head><link rel="canonical" href="https://an.test/x"><meta name="description" content="Tóm tắt &amp; giá"></head><body><main>'.$main.'</main></body></html>');
    $text = (string) $page?->markdown();

    expect($text)->toStartWith("# T\n\n> Tóm tắt & giá\n\n")
        ->and(implode("\n\n", array_slice(explode("\n\n", rtrim($text)), 3)))->toBe($body);
})->with([
    'the lead' => ['<header><h1>T</h1><p>Tóm tắt  &amp; giá</p></header><p>Thân</p>', 'Thân'],
    'the lead, then the content repeating it' => ['<header><h1>T</h1><p>Tóm tắt &amp; giá</p></header><div><p>Tóm tắt &amp; giá</p></div>', 'Tóm tắt & giá'],
    'the content alone' => ['<h1>T</h1><div><p>Tóm tắt &amp; giá</p></div>', 'Tóm tắt & giá'],
    'other words' => ['<h1>T</h1><p>Tóm tắt &amp; giá mới</p>', 'Tóm tắt & giá mới'],
]);

it('leaves the side column and the previous and next posts to the list of links', function (): void {
    $page = PageDocument::read('<html lang="vi"><head><link rel="canonical" href="https://an.test/x"></head><body><main><h1>T</h1><p>Thân</p><nav class="post-nav"><a href="/truoc"><span class="post-nav__label">Trước</span><span class="post-nav__title">Tên</span></a><a href="/sau"><div>Sau</div><div>Tên</div></a></nav>'
        .'<aside class="post-aside"><section class="slot-categories"><h2>Chuyên mục</h2><a href="/tin">Tin<br>mới</a></section></aside><section class="post-related"><h2>Liên quan</h2></section></main></body></html>');

    expect($page?->markdown())->toContain('Thân')->toContain('## Liên quan')->not->toContain('Trước')->not->toContain('Chuyên mục')->not->toContain('/tin')
        ->and($page?->links())->toContain('[Trước Tên](https://an.test/truoc)')->toContain('[Sau Tên](https://an.test/sau)')->toContain('[Tin mới](https://an.test/tin)');
});

it('reads a page as deep as is allowed to its last word', function (string $open, string $close, int $times): void {
    $page = PageDocument::read('<html lang="vi"><head><link rel="canonical" href="https://an.test/x"></head><body><main><h1>T</h1>'.str_repeat($open, $times).'đáy <a href="/b">B</a>'.str_repeat($close, $times).'</main></body></html>');

    expect($page?->markdown())->toContain('đáy')->and($page?->links())->toContain('- [B](https://an.test/b)');
})->with([['<div>', '</div>', 255], ['<b>', '</b>', 255], ['<ul><li>', '</li></ul>', 127], ['<blockquote>', '</blockquote>', 255]]);

it('reads a post out: its title once, where it is, and its links absolute', function (): void {
    pmSite();
    $text = pmGet('/tin-tuc/tin-so-3?format=markdown')->assertOk()->getContent();

    expect($text)->toStartWith("# Tin số 3\n\n> Tóm tắt.\n\nNguồn: <".PM_HOST.'/tin-tuc/tin-so-3>')
        // the line under the title is the description, printed above; other posts are only the related ones
        ->toContain("\n## Bài viết liên quan\n")->not->toContain('Chuyên mục')
        ->not->toContain('<div')->not->toContain('](/')
        ->and(substr_count($text, 'Tóm tắt.'))->toBe(1)
        ->and(preg_match_all('/^# /m', $text))->toBe(1)
        ->and(pmGet('/tin-tuc/tin-so-3?format=llms')->assertOk()->getContent())->toContain('Tin số 2]('.PM_HOST.'/tin-tuc/tin-so-2)');
});

it('reads a page of blocks out with its prices, and customer text stays text', function (): void {
    pmSite();
    $text = pmGet('/bao-gia?format=markdown')->assertOk()->getContent();

    expect($text)->toStartWith("# Báo giá\n")->toContain('## Bảng giá')->toContain('### Cơ bản')->toContain('1.500.000')->toContain('4.500.000')->toContain('- Đo kiểm')
        ->toContain('\[liên hệ\](/lien-he) \<script>x\</script>')
        ->and(substr_count($text, '1.500.000'))->toBe(1);
});

it('reads a product out with its specification table', function (): void {
    pmSite();

    expect(pmGet('/do-ga-kiem?format=markdown')->assertOk()->getContent())->toStartWith("# Đồ gá kiểm\n\n> Đồ gá kiểm tra.\n")
        ->toContain("## Thông số\n\n| Hạng mục | Giá trị |\n| --- | --- |\n| Độ chính xác | 0,01 mm |\n| Mã hàng | DG-01\\|A |");
});

it('keeps the list position of the address, whichever of its keys comes first', function (string $query): void {
    pmSite();
    $text = pmGet('/tin-tuc?'.$query)->assertOk()->getContent();

    expect($text)->toContain('Nguồn: <'.PM_HOST.'/tin-tuc?page=2>')->toContain('[Tin số 1]')->not->toContain('[Tin số 14]');
})->with(['page=2&format=markdown', 'format=markdown&page=2']);

it('gives the title, the summary and the links of the page for format=llms', function (): void {
    pmSite();
    $text = pmGet('/tin-tuc?format=llms')->assertOk()->getContent();

    expect($text)->toStartWith("# Tin tức\n\n> ")->toContain("\n## Các trang được nhắc tới\n\n- [")->toContain('- [Tin số 14]('.PM_HOST.'/tin-tuc/tin-so-14)')
        ->and(substr_count($text, '/tin-tuc/tin-so-14)'))->toBe(1);
});

it('answers with its own type, language and links, cached like the page', function (string $format): void {
    $this->freezeTime();
    pmSite();
    $page = (string) pmGet('/tin-tuc/tin-so-3')->headers->get('Cache-Control');
    $response = pmGet('/tin-tuc/tin-so-3?format='.$format)->assertOk();
    pmFresh();
    $head = test()->call('HEAD', PM_HOST.'/tin-tuc/tin-so-3?format='.$format)->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('text/markdown; charset=utf-8')
        ->and($response->headers->get('Content-Language'))->toBe('vi')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Link'))->toBe('<'.PM_HOST.'/tin-tuc/tin-so-3>; rel="canonical", <'.PM_HOST.'/llms.txt>; rel="describedby"')
        ->and($response->headers->has('X-Robots-Tag'))->toBeFalse()
        ->and($response->headers->get('Cache-Control'))->toBe($page)->toContain('public')->toContain('s-maxage=')
        ->and($response->headers->getCookies())->toBe([])
        ->and($head->getContent())->toBe('');
    foreach (['Content-Type', 'Content-Language', 'X-Content-Type-Options', 'Link', 'Cache-Control'] as $name) {
        expect($head->headers->get($name))->toBe($response->headers->get($name));
    }
})->with(['markdown', 'llms']);

it('has its own tag, answers 304 to it, and never to the tag of the HTML page', function (): void {
    pmSite();
    $html = (string) pmGet('/bao-gia')->headers->get('ETag');
    $tag = (string) pmGet('/bao-gia?format=markdown')->headers->get('ETag');

    expect($tag)->not->toBe('')->not->toBe($html);
    test()->get(PM_HOST.'/bao-gia?format=markdown', ['If-None-Match' => $tag])->assertStatus(304);
    test()->get(PM_HOST.'/bao-gia?format=markdown', ['If-None-Match' => $html])->assertOk();
});

it('leaves any other format the HTML page, kept out of the shared cache', function (string $query): void {
    pmSite();
    $response = pmGet('/bao-gia?'.$query)->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('text/html')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->not->toContain('s-maxage');
})->with(['format=abc', 'format=', 'format=Markdown', 'format=markdown%20', 'format=%6Darkdown', 'format[]=markdown', 'format[a]=llms',
    'format=x&format=markdown', 'format=markdown&format=markdown', 'format[]=x&format=markdown', '%20format=x&format=markdown', '%66ormat=markdown', 'format=markdown&', '&&format=llms', 'page=1&page=1&format=markdown']);

it('reads the query string as the server hands it over', function (string $query, ?string $format): void {
    $server = (array) Request::create(PM_HOST.'/bao-gia?'.$query)->server->all();
    parse_str($query, $values);

    expect(PageFormat::of(new Request($values, server: ['QUERY_STRING' => $query] + $server)))->toBe($format)
        // none handed over: no telling how the address is spelled
        ->and(PageFormat::of(new Request($values, server: array_diff_key($server, ['QUERY_STRING' => '']))))->toBeNull();
})->with([
    'first' => ['format=markdown&page=2', 'markdown'], 'last' => ['utm_source=zalo&page=2&format=llms', 'llms'],
    'beside a plus and a coded character' => ['utm_campaign=th%C3%A9p+t%E1%BA%A5m&utm_source=a%26b&format=markdown', 'markdown'],
    'its own value coded' => ['page=2&format=mark%64own', null], 'its own value after a plus' => ['format=+markdown', null], 'an empty pair' => ['format=markdown&&page=2', null],
]);

it('drops the ways to other pages beside the content, and keeps the other blocks there', function (): void {
    $list = fn (string $class, string $name): string => '<section class="'.$class.'"><h2>'.$name.'</h2><ul><li><a href="/'.$class.'">Mục '.$name.'</a></li></ul></section>';
    $page = PageDocument::read('<html lang="vi"><head><link rel="canonical" href="'.PM_HOST.'/x"></head><body><main><h1>Bài</h1><p>Nội dung</p>'.$list('slot-categories', 'Trong bài')
        .'<nav class="post-nav"><a href="/truoc">Bài trước</a></nav><aside class="post-aside"><nav class="post-toc"><p>Mục lục</p></nav><div class="post-aside__blocks">'
        .$list('slot-categories', 'Danh mục').'<h2>Tài liệu</h2><p><a href="https://tep.test/a.pdf">Hồ sơ năng lực</a></p>'.$list('slot-recent', 'Bài mới').'</div></aside></main></body></html>');

    expect($page?->markdown())->toEndWith("\n\nNội dung\n\n## Trong bài\n\n- [Mục Trong bài](".PM_HOST."/slot-categories)\n\n## Tài liệu\n\n[Hồ sơ năng lực](https://tep.test/a.pdf)\n")
        ->and($page?->links())->toContain('/truoc)')->toContain('/slot-recent)');
});

it('keeps a reading of a page with an end time only until then, like the page', function (string $format): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-20 02:00', 'UTC'));
    $siteId = pmSite();
    app(Tenancy::class)->enter($siteId, fn () => Entry::query()->findOrFail(SiteRoute::query()->where('path', '/tin-tuc/tin-so-3')->value('entry_id'))
        ->forceFill(['expires_at' => now()->addSeconds(90)])->save());

    expect(pmGet('/tin-tuc/tin-so-3'.$format)->assertOk()->headers->get('Cache-Control'))->toContain('s-maxage=90')->not->toContain('stale-while-revalidate=60');
})->with(['', '?format=markdown', '?format=llms']);

it('keeps a reading private when the address carries another key or the visitor a session', function (): void {
    pmSite();
    expect(pmGet('/bao-gia?format=markdown&x=1')->assertOk()->headers->get('Cache-Control'))->toContain('no-store');

    $visitor = test()->withCookie((string) config('session.cookie'), 'visitor')->get(PM_HOST.'/bao-gia?format=markdown')->assertOk();
    expect($visitor->headers->get('Cache-Control'))->toContain('no-store');
});

it('never turns a page that shows what this visitor just did', function (): void {
    pmSite();
    $sent = test()->from(PM_HOST.'/bao-gia')->post(PM_HOST.'/forms/contact', ['name' => 'Nam', 'email' => 'nam@example.test', 'message' => 'Xin chào'])->assertRedirect();
    $cookie = (string) config('session.cookie');
    $visit = function () use ($sent, $cookie): TestResponse {
        pmFresh();

        return test()->withCookie($cookie, (string) $sent->getCookie($cookie)?->getValue())->get(PM_HOST.'/bao-gia?format=markdown');
    };

    $visit()->assertNotFound();
    $visit()->assertOk();   // the message was for one page view
});

it('is purged with the website\'s pages: the purge names the host, which every reading shares', function (): void {
    $siteId = pmSite();
    $edge = edgeCacheRecorder();
    $reading = PM_HOST.'/tin-tuc/tin-so-3?format=markdown';
    expect(pmGet($reading)->assertOk()->headers->get('Cache-Control'))->toContain('s-maxage=')->and($edge->calls)->toBe([]);

    app(Tenancy::class)->enter($siteId, fn () => Entry::query()->findOrFail(SiteRoute::query()->where('path', '/tin-tuc/tin-so-3')->value('entry_id'))
        ->translations()->firstOrFail()->update(['title' => 'Tên mới']));

    expect($edge->calls)->toBe([['hosts', [parse_url($reading, PHP_URL_HOST)]]])
        ->and(pmGet($reading)->assertOk()->getContent())->toStartWith('# Tên mới');
});

it('gives no reading of an entry a visitor cannot open', function (Closure $hide): void {
    $siteId = pmSite();
    app(Tenancy::class)->enter($siteId, function () use ($hide): void {
        $id = SiteRoute::query()->where('path', '/tin-tuc/tin-so-3')->value('entry_id');
        $hide(Entry::query()->findOrFail($id));
    });

    pmHidden('/tin-tuc/tin-so-3');
    // no redirect either: it would tell that the entry exists
    pmGet('/tin-tuc/tin-so-3.md')->assertNotFound();
    pmGet('/vi/tin-tuc/tin-so-3.md')->assertNotFound();
    // a list drops it when the page does (the scheduler takes an ended post out within the minute)
    expect(str_contains((string) pmGet('/tin-tuc?format=llms')->getContent(), '/tin-so-3)'))->toBe(str_contains((string) pmGet('/tin-tuc')->getContent(), '/tin-so-3"'));
})->with([
    'a draft' => [fn (Entry $entry) => $entry->forceFill(['status' => 'draft'])->save()],
    'in the trash' => [fn (Entry $entry) => $entry->delete()],
    'scheduled' => [fn (Entry $entry) => $entry->forceFill(['status' => 'scheduled', 'published_at' => now()->addDay()])->save()],
    'past its end' => [fn (Entry $entry) => $entry->forceFill(['expires_at' => now()->subHour()])->save()],
]);

it('gives no reading of a page kept out of search engines', function (): void {
    $siteId = pmSite();
    app(Tenancy::class)->enter($siteId, function (): void {
        $thanks = StorefrontCards::page('/cam-on', 'Cảm ơn', []);
        Form::query()->where('key', 'contact')->update(['settings' => json_encode(['redirect_entry' => $thanks->ulid])]);
        $post = Entry::query()->where('type', 'post')->firstOrFail();
        app(EntryTags::class)->assign($post, 'vi', ['CNC']);
    });
    Cache::flush();

    pmHidden('/cam-on');   // a form's thank-you page
    pmHidden('/the/cnc');  // a tag with one post
    pmHidden('/tim-kiem?q=tin');
    pmHidden('/khong-co');
});

it('gives none while the website is hidden from search engines or closed to AI tools', function (array $seo): void {
    $siteId = pmSite();
    pmSeo($siteId, $seo);

    pmHidden('/');
    pmHidden('/bao-gia');
    pmHidden('/do-ga-kiem');
    pmGet('/llms.txt')->assertNotFound();
    pmGet('/bao-gia.md')->assertNotFound();
})->with([
    'hidden' => [['indexable' => false]], 'closed to AI' => [['indexable' => true, 'ai_bots' => false]],
]);

it('answers each website with its own page only', function (): void {
    pmSite();
    pmSite('Xưởng Khác', 'khac.platform.test', 'Của khác ');

    foreach (['/', '/bao-gia', '/do-ga-kiem', '/tin-tuc/tin-so-3', '/tin-tuc'] as $path) {
        foreach (['markdown', 'llms'] as $format) {
            expect(pmGet($path.'?format='.$format)->assertOk()->getContent())->not->toContain('khac')->not->toContain('Của khác');
            expect(pmGet('http://khac.platform.test'.$path.'?format='.$format)->assertOk()->getContent())->not->toContain('mau.platform.test');
        }
    }
});

it('names both readings right after the canonical address, and changes nothing else on the page', function (): void {
    $siteId = pmSite();
    foreach (['/' => PM_HOST.'/?format=markdown', '/bao-gia' => PM_HOST.'/bao-gia?format=markdown', '/tin-tuc?page=2' => PM_HOST.'/tin-tuc?page=2&amp;format=markdown'] as $path => $address) {
        $response = pmGet($path);
        $tags = '    <link rel="alternate" type="text/markdown" title="Markdown" href="'.$address.'">'."\n"
            .'    <link rel="describedby" type="text/plain" title="llms.txt" href="'.PM_HOST.'/llms.txt">'."\n";
        $html = (string) $response->getContent();

        expect(preg_match('#<link rel="canonical" href="[^"]*">\n'.preg_quote($tags, '#').'#', $html))->toBe(1)
            ->and((string) $response->headers->get('Link'))->not->toContain('markdown')->not->toContain('llms');
        pmGet(html_entity_decode($address))->assertOk();

        pmSeo($siteId, ['indexable' => true, 'ai_bots' => false]);
        expect(pmGet($path)->getContent())->toBe(str_replace($tags, '', $html));
        pmSeo($siteId, ['indexable' => true]);
    }
});

it('adds no query: the HTML page and its reading ask the database the same number of questions', function (): void {
    $siteId = pmSite();
    $count = function (string $path): int {
        pmGet($path)->assertOk();
        pmFresh();
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->get(PM_HOST.$path)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $with = $count('/bao-gia');
    $reading = $count('/bao-gia?format=markdown');
    pmSeo($siteId, ['indexable' => true, 'ai_bots' => false]);

    expect($reading)->toBe($with)->and($count('/bao-gia'))->toBe($with);
});

it('reads a page out in its own language, with that language\'s llms.txt', function (): void {
    $siteId = pmSite();
    app(Tenancy::class)->enter($siteId, function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        $entry = StorefrontCards::page('/ve-chung-toi', 'Về chúng tôi', []);
        $entry->translations()->create(['locale' => 'en', 'title' => 'About us', 'slug' => 'about-us', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'en', 'path' => '/about-us', 'entry_id' => $entry->id]);
    });
    Cache::flush();
    $response = pmGet('/en/about-us?format=markdown')->assertOk();

    expect($response->getContent())->toStartWith('# About us')->toContain('Source: <'.PM_HOST.'/en/about-us>')
        ->and($response->headers->get('Content-Language'))->toBe('en')
        ->and($response->headers->get('Link'))->toContain('<'.PM_HOST.'/en/llms.txt>; rel="describedby"')
        ->and(pmGet('/en/about-us')->getContent())->toContain('title="llms.txt" href="'.PM_HOST.'/en/llms.txt"');
    pmGet('/en/about-us.md')->assertStatus(301)->assertRedirect(PM_HOST.'/en/about-us?format=markdown');
    pmGet('/vi/en/about-us.md')->assertStatus(301)->assertRedirect(PM_HOST.'/en/about-us?format=markdown');
});

it('sends the short spellings to the one address', function (string $asked, string $target): void {
    pmSite();
    pmGet($asked)->assertStatus(301)->assertRedirect(PM_HOST.$target);
})->with([
    ['/bao-gia.md', '/bao-gia?format=markdown'], ['/tin-tuc/tin-so-3.md', '/tin-tuc/tin-so-3?format=markdown'], ['/index.md', '/?format=markdown'],
    ['/tin-tuc.md?page=2&x=1', '/tin-tuc?page=2&format=markdown'], ['/vi/bao-gia.md', '/bao-gia?format=markdown'], ['/vi/vi/bao-gia.md', '/bao-gia?format=markdown'],
    ['/bao-gia?format=md', '/bao-gia?format=markdown'], ['/?format=md', '/?format=markdown'], ['/tin-tuc?page=2&format=md', '/tin-tuc?page=2&format=markdown'],
]);

it('never leaves the website through a short spelling', function (string $asked, ?string $target): void {
    pmSite();
    // the address as a client may send it: the test client itself would read `//evil.test` as another host
    $response = (function () use ($asked): TestResponse {
        pmFresh();

        return test()->call('GET', PM_HOST.$asked);
    })();

    if ($target === null) {
        $response->assertNotFound();
        expect($response->headers->get('Location'))->toBeNull();
    } else {
        $response->assertStatus(301);
        expect($response->headers->get('Location'))->toBe(PM_HOST.$target);
    }
})->with([
    ['//evil.test/x.md', null], ['/vi//evil.test/x.md', null], ['/vi//bao-gia.md', '/bao-gia?format=markdown'], ['/%2F%2Fevil.test/x.md', null], ['/%5Cevil.test.md', null], ['/https:/evil.test.md', null],
    ['//evil.test?format=md', '/evil.test?format=markdown'], ['//evil.test/%2e%2e?format=md', '/evil.test/%2e%2e?format=markdown'],
]);

it('answers a `.md` address of no page of the website with the plain 404, and one look for that page', function (): void {
    pmSite();
    $queries = function (string $path): array {
        pmGet($path)->assertNotFound();
        pmFresh();
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(test()->get(PM_HOST.$path)->assertNotFound()->getContent())->toContain('class="error-page"')->not->toContain('sf-404');
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };
    $scanner = $queries('/wp-login.php');

    // the default language's code in front of such an address changes nothing and costs nothing
    foreach (['/readme.md', '/changelog.md', '/docs/readme.md', '/vi/readme.md'] as $path) {
        $asked = $queries($path);
        $more = array_values(array_filter($asked, static fn (string $query): bool => str_contains($query, 'from "routes"')));

        expect($more)->toHaveCount(1)
            ->and(count(array_filter($asked, static fn (string $query): bool => ! str_contains($query, 'current_setting'))))
            ->toBe(count(array_filter($scanner, static fn (string $query): bool => ! str_contains($query, 'current_setting'))) + 1);
    }
});

it('gives way to a redirect the website stored for that very address', function (): void {
    $siteId = pmSite();
    app(Tenancy::class)->enter($siteId, fn () => Redirect::query()->create(['locale' => 'vi', 'from_path' => '/bao-gia.md', 'to_path' => '/tin-tuc', 'status_code' => 301, 'source' => Redirect::SOURCE_MANUAL]));
    Cache::flush();

    pmGet('/bao-gia.md')->assertRedirect(PM_HOST.'/tin-tuc');
    // the same behind the default language's code, which changes nothing in front of an address
    pmGet('/vi/bao-gia.md')->assertRedirect(PM_HOST.'/tin-tuc');
});

it('never turns a preview, whatever its address asks', function (): void {
    $siteId = pmSite();
    $answer = fn (Request $request): int => app(Tenancy::class)->enter($siteId, function () use ($request): int {
        app()->instance('request', $request);
        $page = '<html lang="vi"><head><link rel="canonical" href="'.PM_HOST.'/x"></head><body><main><h1>Nháp</h1></main></body></html>';

        return (new ServePageFormat)->handle($request, fn (): Response => response($page))->getStatusCode();
    });
    $visitor = Request::create(PM_HOST.'/x?format=markdown');
    $preview = Request::create(PM_HOST.'/x?format=markdown');
    PreviewMode::enable($preview);

    expect($answer($visitor))->toBe(200)->and($answer($preview))->toBe(404);
});

it('keeps its own Link header when the text of the page shows a head', function (): void {
    $siteId = pmSite();
    app(Tenancy::class)->enter($siteId, fn () => StorefrontCards::page('/ma-mau', 'Mã mẫu', [
        ['type' => 'richtext', 'props' => ['paragraphs' => ['<link rel="stylesheet" href="/x.css"></head>']]],
    ]));

    expect(pmGet('/ma-mau?format=markdown')->assertOk()->assertSee('</head>', false)->headers->get('Link'))
        ->toBe('<'.PM_HOST.'/ma-mau>; rel="canonical", <'.PM_HOST.'/llms.txt>; rel="describedby"');
});

it('leaves files as they are, and what is asked goes along with a redirect', function (): void {
    pmSite();

    expect(pmGet('/robots.txt?format=markdown')->assertOk()->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and(pmGet('/sitemap.xml')->assertOk()->getContent())->toStartWith('<?xml');
    pmGet('/sitemap.xml?format=markdown')->assertStatus(301)->assertRedirect(PM_HOST.'/sitemap.xml');
    pmGet('/vi/bao-gia?format=markdown')->assertStatus(301)->assertRedirect(PM_HOST.'/bao-gia?format=markdown');
});

/** The parts of `<main>` a visitor can read, by rules of this test's own. */
function pmVisible(string $html): Element
{
    $main = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8')->querySelector('main');
    assert($main !== null);
    $gone = 'script,style,template,noscript,svg,form,button,dialog,iframe,[hidden]:not(.sf-slide__media),.sr-only,.sf-crumbs,.post-share,.post-toc,.sf-doc__toc,'
        // ways to other pages beside the content: only ?format=llms lists them
        .'.post-nav,.post-aside .slot-categories,.post-aside .slot-recent';
    foreach (iterator_to_array($main->querySelectorAll($gone)) as $part) {
        if ($part->parentNode !== null) {
            $part->parentNode->removeChild($part);
        }
    }

    return $main;
}

/** Text as one run of words, without the marks and spaces that differ between the two forms. */
function pmWords(string $text): string
{
    return trim((string) preg_replace('/[\s\x{A0}\\\\*|]+/u', ' ', $text));
}

it('says everything the page shows, as often as the page shows it', function (string $path): void {
    StorefrontCards::pinMediaConfig('static');
    StorefrontCards::site('Đo tốc độ', 'cwv.platform.test');
    $this->artisan('site:seed-measurement', ['--host' => 'cwv.platform.test'])->assertSuccessful();
    config(['media.cloudflare.base' => 'http://cwv.platform.test/cwv-media']);

    $html = (string) pmGet('http://cwv.platform.test'.$path)->assertOk()->getContent();
    $text = (string) pmGet('http://cwv.platform.test'.$path.'?format=markdown')->assertOk()->getContent();
    // pictures out, links down to their words, the opening lines (title, description, source) set apart
    $plain = (string) preg_replace(['/!\[(?:\\\\.|[^\]\\\\])*\]\([^)\s]*\)/u', '/\[((?:\\\\.|[^\]\\\\])*)\]\([^)\s]*\)/u'], ['', '$1'], $text);
    preg_match('/\A# (.+)\n\n(?:> .+\n\n)?.*<http[^>]+>.*\n/u', $plain, $opening);
    $body = pmWords(substr($plain, strlen($opening[0] ?? '')));
    $lines = array_map(pmWords(...), explode("\n", $plain));

    $main = pmVisible($html);
    $title = pmWords((string) $main->querySelector('h1')?->textContent);
    expect(pmWords($opening[1] ?? ''))->toBe($title);

    // the line under the title stands once, as the description above the content
    $description = pmWords((string) HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8')->querySelector('meta[name="description"]')?->getAttribute('content'));
    $lead = array_find(iterator_to_array($main->querySelector('h1')?->parentElement->children ?? []), static fn (Element $part): bool => $part->localName === 'p' && $description !== '' && pmWords((string) $part->textContent) === $description);
    if ($lead !== null) {
        expect($lines)->toContain('> '.$description);
        $lead->remove();
    }

    $missing = [];
    $headings = [];
    foreach ($main->querySelectorAll('h2,h3,h4,h5,h6') as $heading) {
        $words = pmWords((string) $heading->textContent);
        $headings[$words] = ($headings[$words] ?? 0) + 1;
    }
    unset($headings['']);
    foreach ($headings as $words => $times) {
        $found = count(array_filter($lines, static fn (string $line): bool => preg_match('/^(?:- )?#{2,6} (.*)$/u', $line, $match) === 1 && $match[1] === (string) $words));
        if ($found !== $times) {
            $missing[] = "heading «{$words}»: {$found} of {$times}";
        }
    }
    foreach ($main->querySelectorAll('td, th, p, li, dt, dd, blockquote, summary, [class*="price"]') as $part) {
        if ($part->querySelector('p, li, td, h2, h3, h4, div, ul, a, span') !== null || $part->closest('[aria-hidden="true"]') !== null) {
            continue;
        }
        $words = pmWords((string) $part->textContent);
        if ($words !== '' && $words !== $title && ! str_contains($body, $words)) {
            $missing[] = "words «{$words}»";
        }
    }
    foreach ($main->querySelectorAll('td, th, [class*="price"]') as $part) {
        $words = pmWords((string) $part->textContent);
        if (mb_strlen($words) <= 3) {
            continue;
        }
        [$printed, $shown] = [substr_count($body, $words), substr_count(pmWords((string) $main->textContent), $words)];
        if ($printed !== $shown) {
            $missing[] = "figure «{$words}»: {$printed} of {$shown}";
        }
    }

    expect($missing)->toBe([])
        ->and($text)->not->toMatch('/<(?:div|span|p|img|script|svg)\b/')
        ->and($text)->not->toContain('javascript:');
})->with([
    '/', '/lien-he', '/do-kiem', SeedMeasurementSite::NEWS_PATH, SeedMeasurementSite::POST_PATH, SeedMeasurementSite::CHILD_POST_PATH, SeedMeasurementSite::PRODUCT_PATH,
    SeedMeasurementSite::ABOUT_PATH, SeedMeasurementSite::CONTENT_PATH, SeedMeasurementSite::COMMERCE_PATH, '/tin-cong-ty',
]);
