<?php

use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Components\LatestPostsComponent;
use App\Modules\Cms\Enums\LegalDocumentValidity;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Navigation\MenuResolver;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Support\EntryViewCounter;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Shared\Contracts\PageLinks;
use App\Modules\Storefront\Http\Controllers\SearchController;
use App\Modules\Storefront\Search\SearchSuggestions;
use App\Modules\Storefront\Search\SearchText;
use App\Modules\Storefront\Search\SiteSearch;
use App\Modules\Storefront\Support\SitemapRoutes;
use App\Modules\Storefront\Support\SlotContext;
use App\Modules\Storefront\Support\TitleDisambiguator;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\ContentSectionCategory;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\StorefrontCards;

/*
 * The public pages of the «Văn bản» section. The list: published documents only, newest day issued
 * first, twenty a page with "previous" and "next" and no numbers; a plain GET form filters by kind,
 * year, issuer and state and searches the number and the summary; a filtered page is kept out of search
 * engines, with the plain list as its canonical address. The document's page: its facts, its state as of
 * the website's own day, the documents of the same kind. Both answer as missing while the website's plan
 * leaves the section out, and neither shows another website's documents.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00:00', 'Asia/Ho_Chi_Minh'));
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
});

/** Switch the section on (or off) for the website $siteId, as its own value. */
function lpSwitch(int $siteId, bool $on): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => $siteId, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => $on ? 'true' : 'false', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'],
        ['value', 'updated_at'],
    );
}

/**
 * A website with the section on and its two kinds; $fill runs inside it with them.
 *
 * @param  Closure(Taxonomy, Taxonomy, Taxonomy): mixed|null  $fill  given «Quyết định», «Nghị định» and «Văn bản»
 */
function lpSite(?Closure $fill = null, string $host = 'mau.platform.test'): int
{
    $siteId = StorefrontCards::site('Xưởng '.$host, $host);
    lpSwitch($siteId, true);
    app(Tenancy::class)->enter($siteId, function () use ($fill): void {
        $all = StorefrontCards::category('Văn bản', 'van-ban');
        ContentSection::query()->create(['key' => LegalDocumentSection::KEY, 'label' => 'Văn bản', 'entry_type' => 'post', 'taxonomy_id' => $all->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);
        $decision = StorefrontCards::category('Quyết định', 'quyet-dinh', $all, position: 1);
        $decree = StorefrontCards::category('Nghị định', 'nghi-dinh', $all, position: 2);
        if ($fill !== null) {
            $fill($decision, $decree, $all);
        }
    });

    return $siteId;
}

/** A published document of the current website, at /{kind}/{slug}. */
function lpDoc(Taxonomy $kind, string $number, string $title, string $slug, string $issued = '2026-12-12', ?string $effective = null, string $issuer = 'Giám đốc công ty', LegalDocumentValidity $validity = LegalDocumentValidity::InForce): Entry
{
    $entry = StorefrontCards::post($kind, $title, $slug);
    LegalDocumentDetail::query()->create(['entry_id' => $entry->id, 'doc_number' => $number, 'issued_on' => $issued, 'effective_on' => $effective, 'issuer' => $issuer, 'validity' => $validity]);

    return $entry;
}

/**
 * A website whose section covers two categories side by side, «Văn bản» (with its two kinds) and «Biểu mẫu»,
 * with a document in each of three categories. Returns the website and «Biểu mẫu».
 *
 * @return array{0: int, 1: Taxonomy}
 */
function lpSideBySide(): array
{
    $forms = null;
    $siteId = lpSite(function (Taxonomy $decision, Taxonomy $decree) use (&$forms): void {
        $forms = StorefrontCards::category('Biểu mẫu', 'bieu-mau', position: 7);
        ContentSectionCategory::query()->create(['content_section_id' => ContentSection::query()->where('key', LegalDocumentSection::KEY)->value('id'), 'taxonomy_id' => $forms->id]);
        lpDoc($decision, '1/2026/QĐ', 'Nội quy xưởng', 'noi-quy', '2026-03-01');
        lpDoc($decree, '2/2025/NĐ', 'Quản lý xưởng', 'quan-ly', '2025-03-01');
        lpDoc($forms, '3/2024/BM', 'Đơn xin nghỉ', 'don-nghi', '2024-03-01', null, 'Phòng nhân sự');
    });
    assert($forms instanceof Taxonomy);

    return [$siteId, $forms];
}

/** The four documents most tests read: one of each state, two kinds, two issuers, two years. */
function lpFour(): int
{
    return lpSite(function (Taxonomy $decision, Taxonomy $decree): void {
        lpDoc($decision, '15/2026/QĐ-TP', 'Ban hành nội quy an toàn xưởng', 'qd-15', '2026-12-12', '2027-01-01');
        lpDoc($decision, '11/2026/QĐ-TP', 'Quy chế sử dụng máy đo', 'qd-11', '2026-09-02');
        lpDoc($decree, '15/2025/NĐ-CP', 'Quản lý chất lượng công trình', 'nd-15', '2025-05-10', null, 'Chính phủ', LegalDocumentValidity::Partial);
        lpDoc($decree, '46/2025/NĐ-CP', 'Bảo trì công trình', 'nd-46', '2025-03-01', null, 'Chính phủ', LegalDocumentValidity::Expired);
    });
}

function lpGet(string $uri, string $host = 'mau.platform.test'): TestResponse
{
    app()->forgetScopedInstances();
    // a route keeps its controller, and that one the scoped services of the request before; the worker drops both
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $route->flushController();
    }

    return test()->get('http://'.$host.$uri);
}

/**
 * The numbers the list's table prints, in order.
 *
 * @return list<string>
 */
function lpNumbers(string $html): array
{
    preg_match_all('#<td><span class="sf-legal__no[^"]*">([^<]*)</span></td>#', $html, $found);

    return array_map(html_entity_decode(...), $found[1]);
}

/** The address of the page's «previous» (or «next») link, or null. */
function lpLink(string $html, string $rel): ?string
{
    return preg_match('#<a class="sf-legal__page[^"]*" rel="'.$rel.'" href="([^"]+)"#', $html, $found) === 1
        ? str_replace('http://mau.platform.test', '', html_entity_decode($found[1])) : null;
}

/**
 * $count published documents of the current website, number 1 the newest, one day apart every ten: «alpha»
 * is a word of the first 5005 and «beta» of those after the first 5000; the last three are of $rare and
 * the last one has expired. Written by one statement a table.
 */
function lpMany(int $siteId, int $count, Taxonomy $common, Taxonomy $rare): void
{
    $of = "from generate_series(1, {$count}) n join entries e on e.ulid = '01'||lpad(n::text, 24, '0') and e.site_id = {$siteId}";
    foreach ([
        "insert into entries (site_id, ulid, type, status, published_at, meta, created_at, updated_at) select {$siteId}, '01'||lpad(n::text, 24, '0'), 'post', 'published', now() - interval '1 day', '{}', now(), now() from generate_series(1, {$count}) n order by n",
        "insert into entry_translations (site_id, entry_id, locale, title, slug, status, body, created_at, updated_at) select {$siteId}, e.id, 'vi', 'Văn bản số '||n, 'vb-'||n, 'published', '{}', now(), now() {$of}",
        "insert into routes (site_id, entry_id, locale, path, created_at, updated_at) select {$siteId}, e.id, 'vi', 'quyet-dinh/vb-'||n, now(), now() {$of}",
        "insert into entry_taxonomies (site_id, entry_id, taxonomy_id, position) select {$siteId}, e.id, case when n > {$count} - 3 then {$rare->id} else {$common->id} end, 0 {$of}",
        "insert into legal_document_details (site_id, entry_id, doc_number, issued_on, issuer, validity, created_at, updated_at) select {$siteId}, e.id, n||'/QĐ', date '2026-12-01' - n / 10, 'Giám đốc công ty', case when n = {$count} then 'expired' else 'in_force' end, now(), now() {$of}",
        "insert into entry_search_words (site_id, locale, word, entry_id, weight) select {$siteId}, 'vi', w.word, e.id, 1 {$of} cross join lateral (select 'alpha' as word where n <= 5005 union all select 'beta' where n > 5000) w",
    ] as $sql) {
        DB::statement($sql);
    }
}

it('lists the documents newest day issued first, with each one\'s facts and state, for visitors and search engines', function (): void {
    lpFour();
    $html = lpGet('/van-ban')->assertOk()->getContent();

    expect(lpNumbers($html))->toBe(['15/2026/QĐ-TP', '11/2026/QĐ-TP', '15/2025/NĐ-CP', '46/2025/NĐ-CP'])
        ->and(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toContain('<h1 class="sf-legal__h1">Văn bản</h1>')
        ->and($html)->toContain('<small class="sf-legal__kind">Quyết định</small><a class="sf-legal__link" href="/quyet-dinh/qd-15">Ban hành nội quy an toàn xưởng</a>')
        ->and($html)->toContain('<time datetime="2026-12-12">12/12/2026</time>')
        ->and($html)->toContain('Ban hành <time datetime="2026-12-12">12/12/2026</time> · Giám đốc công ty')
        ->and($html)->toContain('sf-legal__state--not_yet">Chưa có hiệu lực<')
        ->and($html)->toContain('sf-legal__state--in_force">Còn hiệu lực<')
        ->and($html)->toContain('sf-legal__state--partial">Hết hiệu lực một phần<')
        ->and($html)->toContain('sf-legal__state--expired">Hết hiệu lực<')
        ->and($html)->toContain('<link rel="canonical" href="http://mau.platform.test/van-ban">')
        ->and($html)->toContain('"BreadcrumbList"')
        ->and($html)->toContain('<meta name="sf-view" content="/_view">')
        ->and($html)->not->toContain('noindex')
        ->and(lpLink($html, 'prev'))->toBeNull()
        ->and(lpLink($html, 'next'))->toBeNull();
});

it('lists only its own documents on the page of a kind, with that kind chosen in the form', function (): void {
    lpFour();
    $html = lpGet('/nghi-dinh')->assertOk()->getContent();

    expect(lpNumbers($html))->toBe(['15/2025/NĐ-CP', '46/2025/NĐ-CP'])
        ->and($html)->toContain('action="http://mau.platform.test/van-ban" method="get"')
        ->and($html)->toContain('<option value="nghi-dinh" selected>Nghị định</option>')
        ->and($html)->toContain('<link rel="canonical" href="http://mau.platform.test/nghi-dinh">')
        ->and($html)->not->toContain('noindex');
});

it('narrows the list by kind, year, issuer and state, alone and together, and keeps those pages out of search engines', function (string $query, array $numbers): void {
    lpFour();
    $html = lpGet('/van-ban?'.$query)->assertOk()->getContent();

    expect(lpNumbers($html))->toBe($numbers)
        ->and($html)->toContain('noindex,follow')
        ->and($html)->not->toContain('name="sf-view"')
        ->and($html)->toContain('<link rel="canonical" href="http://mau.platform.test/van-ban">');
})->with([
    'kind' => ['loai=quyet-dinh', ['15/2026/QĐ-TP', '11/2026/QĐ-TP']],
    'year' => ['nam=2025', ['15/2025/NĐ-CP', '46/2025/NĐ-CP']],
    'issuer, case ignored' => ['co_quan=CH%C3%8DNH+ph%E1%BB%A7', ['15/2025/NĐ-CP', '46/2025/NĐ-CP']],
    'in force' => ['hieu_luc=in_force', ['11/2026/QĐ-TP']],
    'not yet in force' => ['hieu_luc=not_yet', ['15/2026/QĐ-TP']],
    'partly in force' => ['hieu_luc=partial', ['15/2025/NĐ-CP']],
    'no longer in force' => ['hieu_luc=expired', ['46/2025/NĐ-CP']],
    'the form with every field' => ['q=15&loai=nghi-dinh&nam=2025&co_quan=Ch%C3%ADnh+ph%E1%BB%A7&hieu_luc=partial', ['15/2025/NĐ-CP']],
    'the form with every field left alone' => ['q=&loai=&nam=&co_quan=&hieu_luc=', ['15/2026/QĐ-TP', '11/2026/QĐ-TP', '15/2025/NĐ-CP', '46/2025/NĐ-CP']],
    'choices no document meets together' => ['loai=quyet-dinh&nam=2025', []],
]);

it('finds a document by its kind and number, by part of its number and by its summary, accents or not', function (string $typed, array $numbers): void {
    lpFour();
    expect(lpNumbers(lpGet('/van-ban?q='.urlencode($typed))->assertOk()->getContent()))->toBe($numbers);
})->with([
    ['Quyết định số 15', ['15/2026/QĐ-TP']],
    ['QĐ 15/2026', ['15/2026/QĐ-TP']],
    ['15/2026', ['15/2026/QĐ-TP']],
    ['nghi dinh', ['15/2025/NĐ-CP', '46/2025/NĐ-CP']],
    ['an toan xuo', ['15/2026/QĐ-TP']],
    ['bảo trì', ['46/2025/NĐ-CP']],
    // one letter after other words is looked for as a word of its own, not as the start of others («bảo», «ban»)
    ['nghị định b', []],
    ['22/2026', []],
]);

it('offers the kinds, the years and the issuers its public documents have', function (): void {
    lpSite(function (Taxonomy $decision, Taxonomy $decree): void {
        lpDoc($decision, '1/2026/QĐ', 'Một', 'mot', '2026-02-01');
        lpDoc($decision, '2/2026/QĐ', 'Hai', 'hai', '2026-01-01');
        lpDoc($decree, '3/2020/NĐ', 'Ba', 'ba', '2020-01-01', null, 'Chính phủ');
        lpDoc($decree, '4/2019/NĐ', 'Bốn', 'bon', '2019-01-01', null, 'Bộ Xây dựng')->update(['status' => 'draft']);
    });
    $html = lpGet('/van-ban')->assertOk()->getContent();
    preg_match_all('#<option value="([^"]+)"#', $html, $found);

    expect(array_map(html_entity_decode(...), $found[1]))
        ->toBe(['quyet-dinh', 'nghi-dinh', '2026', '2020', 'Chính phủ', 'Giám đốc công ty', 'in_force', 'not_yet', 'partial', 'expired']);
});

it('shows a filter value that is none as nothing found, and never prints it', function (string $query): void {
    lpFour();
    $html = lpGet('/van-ban?'.$query)->assertNotFound()->getContent();

    expect(lpNumbers($html))->toBe([])
        ->and($html)->toContain('Không thấy văn bản')
        ->and($html)->toContain('<a class="sf-legal__btn" href="http://mau.platform.test/van-ban">Bỏ mọi lọc</a>')
        ->and($html)->toContain('noindex')
        ->and($html)->not->toContain('zzz');
})->with(['loai=zzz', 'loai[]=zzz', 'nam=zzz', 'nam=20260', 'hieu_luc=zzz', 'co_quan='.str_repeat('zzz', 90), 'sau=zzz', 'sau=01ARZ3NDEKTSV4RRFFQ69G5FAV', 'q=%FFzzz']);

it('prints the words looked for escaped, with a way to clear them, when nothing is found', function (): void {
    lpFour();
    $html = lpGet('/van-ban?q='.urlencode('<b>22/2026</b>'))->assertOk()->getContent();

    expect($html)->toContain('Không thấy văn bản «&lt;b&gt;22/2026&lt;/b&gt;»')
        ->and($html)->toContain('Thử bỏ bớt ký tự, hoặc bỏ lọc năm, cơ quan.')
        ->and($html)->not->toContain('<b>22/2026');
});

it('puts «Lọc» after the four choices and offers to drop the filters only while something narrows the list', function (): void {
    lpFour();
    $plain = lpGet('/van-ban')->assertOk()->getContent();

    expect($plain)->toMatch('#name="hieu_luc".*</select>.*<button type="submit" class="sf-legal__apply">Lọc</button>#s')
        ->and($plain)->not->toContain('Bỏ mọi lọc')
        ->and($plain)->not->toContain('sf-legal__sel sf-legal__sel--on')
        ->and($plain)->not->toContain('type="hidden" name="nam"');

    $filtered = lpGet('/van-ban?loai=quyet-dinh&nam=2026')->assertOk()->getContent();
    // beside the sort line, and in the phone's sheet
    expect($filtered)->toContain('<a class="sf-legal__btn sf-legal__drop" href="http://mau.platform.test/van-ban">Bỏ mọi lọc</a>')
        ->and($filtered)->toContain('<a class="sf-legal__btn sf-legal__reset" href="http://mau.platform.test/van-ban">Bỏ mọi lọc</a>')
        ->and(substr_count($filtered, 'sf-legal__sel sf-legal__sel--on'))->toBe(2);

    expect(lpGet('/van-ban?q=15')->assertOk()->getContent())->toContain('sf-legal__drop');
});

it('opens the whole form as a sheet on a phone, and keeps the chosen filters when only the box outside it is sent', function (): void {
    lpFour();
    $html = lpGet('/van-ban?loai=quyet-dinh&nam=2026')->assertOk()->getContent();

    expect($html)->toContain('<button type="button" class="sf-legal__filter" popovertarget="sf-legal-sheet">Lọc (2)<svg')
        ->and($html)->toContain('<div class="sf-legal__panel" id="sf-legal-sheet" popover role="group" aria-labelledby="sf-legal-sheet-h">')
        ->and($html)->toContain('<b id="sf-legal-sheet-h">Tìm và lọc văn bản</b>')
        ->and($html)->toContain('popovertargetaction="hide" aria-label="Đóng"')
        ->and($html)->toContain('<input type="hidden" name="loai" value="quyet-dinh">')
        ->and($html)->toContain('<input type="hidden" name="nam" value="2026">')
        ->and(lpGet('/van-ban')->assertOk()->getContent())->toContain('popovertarget="sf-legal-sheet">Lọc<svg');

    // the box outside the sheet, on the page of a kind, stays within that kind
    expect(lpGet('/nghi-dinh')->assertOk()->getContent())->toContain('<input type="hidden" name="loai" value="nghi-dinh">');
});

it('counts on «Lọc» only the filters a select shows as chosen', function (string $uri, int $status, string $button): void {
    lpFour();

    expect(lpGet($uri)->assertStatus($status)->getContent())->toContain('popovertarget="sf-legal-sheet">'.$button.'<svg');
})->with([
    'a year of no document' => ['/van-ban?nam=1999', 200, 'Lọc'],
    'a kind that is none' => ['/van-ban?loai=zzz', 404, 'Lọc'],
    'beside one that is' => ['/van-ban?nam=1999&loai=quyet-dinh', 200, 'Lọc (1)'],
    'the kind its own page preselects' => ['/nghi-dinh', 200, 'Lọc'],
]);

it('starts both search boxes with the words of the address and loads the sheet script with the form only', function (): void {
    lpFour();
    lpSite(host: 'trong.platform.test');
    $this->swap(Vite::class, new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null): HtmlString
        {
            return new HtmlString(collect((array) $entrypoints)->map(fn (string $entry): string => '<script type="module" src="/'.$entry.'"></script>')->implode(''));
        }
    });
    $html = lpGet('/van-ban?q=15%2F2026')->assertOk()->getContent();

    expect(substr_count($html, 'name="q" value="15/2026"'))->toBe(2)
        ->and($html)->toContain('resources/js/sf-legal.js')
        ->and(lpGet('/van-ban', 'trong.platform.test')->assertOk()->getContent())->not->toContain('resources/js/sf-legal.js');
});

it('draws the sheet along the bottom edge with only its body scrolling, and one plain form where no sheet can open', function (): void {
    lpFour();
    $html = lpGet('/van-ban')->assertOk()->getContent();

    expect($html)->toContain('inset:auto 0 0;')
        ->and($html)->toContain('max-height:92vh;max-height:92dvh;')
        ->and($html)->toContain('.sf-legal__body{flex:1 1 auto;')
        ->and($html)->toContain('env(safe-area-inset-bottom,0px)')
        ->and($html)->toMatch('#@supports not selector\(:popover-open\)\{\s*@media \(max-width:1023\.98px\)\{\s*\.sf-legal__find\{display:none\}#')
        ->and($html)->toMatch('#<div class="sf-legal__body">.*name="q".*name="hieu_luc".*</div>\s*<div class="sf-legal__act">#s');
});

it('turns the table into cards where its words have too little room, which large text also causes', function (): void {
    lpFour();
    $html = lpGet('/van-ban')->assertOk()->getContent();

    // measured in rem against the list itself: a media query would not see the size of the text
    expect($html)->toContain('.sf-legal__list{container-type:inline-size}')
        // the cards win only when their rule comes after the one that shows the table
        ->and($html)->toMatch('#\.sf-legal__table\{display:table\}.*@container \(max-width:[\d.]+rem\)\{\s*\.sf-legal__table\{display:none\}\s*\.sf-legal__cards\{display:flex\}#s')
        ->and($html)->toMatch('#<div class="sf-legal__list">\s*<table class="sf-legal__table">.*</table>\s*<ul class="sf-legal__cards">.*</ul>\s*</div>#s');
});

it('says a search text is too short and lists as if nothing was typed', function (): void {
    lpFour();
    $all = lpNumbers(lpGet('/van-ban')->assertOk()->getContent());
    $html = lpGet('/van-ban?q=+1+')->assertOk()->getContent();

    expect(lpNumbers($html))->toBe($all)
        ->and($html)->toContain('role="status">Gõ ít nhất '.SearchText::MIN_LENGTH.' ký tự để tìm.</p>')
        ->and($html)->toContain('aria-describedby="sf-legal-short"')
        ->and($html)->toContain('value="1"')
        ->and($html)->not->toContain('Bỏ mọi lọc')
        ->and($html)->toContain('noindex,follow')
        ->and($html)->toContain('<link rel="canonical" href="http://mau.platform.test/van-ban">');

    // the other filters still narrow the list
    expect(lpNumbers(lpGet('/van-ban?q=b&nam=2025')->assertOk()->getContent()))->toBe(['15/2025/NĐ-CP', '46/2025/NĐ-CP'])
        ->and(lpGet('/van-ban?q=15')->assertOk()->getContent())->not->toContain('ký tự để tìm');
});

it('says nothing was found by the filters alone, with a way to drop them', function (): void {
    lpFour();
    $html = lpGet('/van-ban?loai=quyet-dinh&nam=2025')->assertOk()->getContent();

    expect($html)->toContain('<h2 class="sf-legal__empty-t">Không thấy văn bản</h2>')
        ->and($html)->toContain('Thử bỏ bớt ký tự, hoặc bỏ lọc năm, cơ quan.')
        ->and($html)->toContain('class="sf-legal__nofilter"')
        ->and($html)->toContain('<a class="sf-legal__btn" href="http://mau.platform.test/van-ban">Bỏ mọi lọc</a>');
});

it('says so when the section has no document yet', function (): void {
    lpSite();
    $html = lpGet('/van-ban')->assertOk()->getContent();

    expect($html)->toContain('Chưa có văn bản nào')
        ->and($html)->toContain('Văn bản sẽ hiện ở đây khi được đăng.')
        ->and($html)->not->toContain('<form class="sf-legal__form"');
});

it('walks the pages forward and back by next and previous, each document once, with the filters kept', function (): void {
    lpSite(function (Taxonomy $decision, Taxonomy $decree): void {
        for ($i = 1; $i <= 45; $i++) {
            // five documents a day, so a page ends in the middle of a day
            lpDoc($decision, sprintf('%02d/2026/QĐ', $i), 'Văn bản '.$i, 'vb-'.$i, '2026-10-'.str_pad((string) (1 + intdiv($i, 5)), 2, '0', STR_PAD_LEFT));
        }
        lpDoc($decree, '99/2026/NĐ', 'Nghị định', 'nd-99', '2026-10-03');
    });
    foreach (['/van-ban' => 46, '/van-ban?loai=quyet-dinh' => 45] as $first => $count) {
        $pages = [];
        $address = $first;
        while ($address !== null && count($pages) < 5) {
            $html = lpGet($address)->assertOk()->getContent();
            $pages[$address] = lpNumbers($html);
            $prev = lpLink($html, 'prev');
            expect($prev)->toBe(count($pages) === 1 ? null : array_keys($pages)[count($pages) - 2]);
            if (count($pages) > 1) {
                expect($html)->toContain('noindex,follow')->and($html)->toContain('<link rel="prev" href=');
            }
            $address = lpLink($html, 'next');
        }
        $all = array_merge(...array_values($pages));
        expect(array_map(count(...), array_values($pages)))->toBe([20, 20, $count - 40])
            ->and(count(array_unique($all)))->toBe($count);
    }
});

it('shows no draft, scheduled, expired or trashed document, in the list or at its address', function (): void {
    lpSite(function (Taxonomy $decision): void {
        lpDoc($decision, '1/2026/QĐ', 'Đang đăng', 'dang')->update(['expires_at' => now()->addYears(50)]);
        lpDoc($decision, '2/2026/QĐ', 'Bản nháp', 'nhap')->update(['status' => 'draft']);
        lpDoc($decision, '3/2026/QĐ', 'Hẹn giờ', 'hen')->update(['status' => 'scheduled', 'published_at' => now()->addDay()]);
        lpDoc($decision, '4/2026/QĐ', 'Hết hạn đăng', 'het')->update(['expires_at' => '2026-10-05 08:00:00+00']);
        lpDoc($decision, '5/2026/QĐ', 'Đã xóa', 'xoa')->delete();
        lpDoc($decision, '6/2026/QĐ', 'Bản dịch nháp', 'dich')->translations()->update(['status' => 'draft']);
    });

    expect(lpNumbers(lpGet('/van-ban')->assertOk()->getContent()))->toBe(['1/2026/QĐ']);
    lpGet('/quyet-dinh/dang')->assertOk();
    foreach (['nhap', 'hen', 'het', 'xoa', 'dich'] as $slug) {
        lpGet('/quyet-dinh/'.$slug)->assertNotFound();
    }
});

it('looks in every category the section covers, whichever of its pages the filters are asked on', function (): void {
    lpSideBySide();
    $every = ['1/2026/QĐ', '2/2025/NĐ', '3/2024/BM'];

    // the section's own page: all of them, each other category a kind to choose
    $home = lpGet('/van-ban')->assertOk()->getContent();
    expect(lpNumbers($home))->toBe($every)
        ->and($home)->toContain('<option value="bieu-mau">Biểu mẫu</option>')
        ->and(lpNumbers(lpGet('/van-ban?loai=bieu-mau')->assertOk()->getContent()))->toBe(['3/2024/BM'])
        ->and(lpNumbers(lpGet('/van-ban?q=don+nghi')->assertOk()->getContent()))->toBe(['3/2024/BM']);

    // the other category's page: its own, with the form asking the whole section and offering all of its choices
    $forms = lpGet('/bieu-mau')->assertOk()->getContent();
    expect(lpNumbers($forms))->toBe(['3/2024/BM'])
        ->and($forms)->toContain('action="http://mau.platform.test/van-ban" method="get"')
        ->and($forms)->toContain('<option value="bieu-mau" selected>Biểu mẫu</option>')
        ->and($forms)->toContain('<option value="2026">2026</option>')
        ->and($forms)->toContain('<option value="Giám đốc công ty">');
    foreach (['/van-ban', '/bieu-mau', '/quyet-dinh'] as $page) {
        expect(lpNumbers(lpGet($page.'?q=xuong')->assertOk()->getContent()))->toBe(['1/2026/QĐ', '2/2025/NĐ'])
            ->and(lpNumbers(lpGet($page.'?loai=nghi-dinh')->assertOk()->getContent()))->toBe(['2/2025/NĐ'])
            ->and(lpNumbers(lpGet($page.'?q=&loai=')->assertOk()->getContent()))->toBe($every);
    }
});

it('covers the categories of a section that names no first one, and hides them all while it is off', function (): void {
    [$siteId] = lpSideBySide();
    // written past the model: the categories stay covered
    DB::connection('pgsql_admin')->table('content_sections')->where('site_id', $siteId)->where('key', LegalDocumentSection::KEY)->update(['taxonomy_id' => null]);
    expect(lpNumbers(lpGet('/van-ban')->assertOk()->getContent()))->toHaveCount(3);

    lpSwitch($siteId, false);
    foreach (['/van-ban', '/bieu-mau', '/quyet-dinh', '/bieu-mau/don-nghi'] as $path) {
        lpGet($path)->assertNotFound();
    }
});

it('keeps a document in the lists of a language its kind has no name in', function (): void {
    $siteId = lpSite(function (Taxonomy $decision, Taxonomy $decree, Taxonomy $all): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        $all->translations()->create(['locale' => 'en', 'name' => 'Documents', 'slug' => 'documents']);
        app(RouteSync::class)->syncTaxonomy($all, 'en', 'documents');
        lpDoc($decision, '1/2026/QĐ', 'Nội quy xưởng', 'noi-quy')
            ->translations()->create(['locale' => 'en', 'title' => 'Workshop rules', 'slug' => 'workshop-rules', 'status' => 'published']);
    });
    $html = lpGet('/en/documents')->assertOk()->getContent();

    expect(lpNumbers($html))->toBe(['1/2026/QĐ'])
        ->and($html)->toContain('Workshop rules')
        // no choice without a name or a value beside each field's own first one
        ->and(substr_count($html, '<option value=""'))->toBe(4);
});

it('lets the shared cache keep the plain list and its pages, and never an address with a filter', function (): void {
    $siteId = lpFour();
    $real = app(Tenancy::class)->enter($siteId, fn () => LegalDocumentDetail::query()->where('doc_number', '15/2026/QĐ-TP')->firstOrFail()->entry->ulid);

    foreach (['/van-ban', '/nghi-dinh', '/van-ban?sau='.$real] as $path) {
        expect(lpGet($path)->assertOk()->headers->get('Cache-Control'))->toContain('public')->toContain('s-maxage')->not->toContain('no-store', $path);
    }
    foreach (['q=15', 'loai=nghi-dinh', 'nam=2026', 'co_quan=Ch%C3%ADnh+ph%E1%BB%A7', 'hieu_luc=expired', 'nam=2026&sau='.$real] as $query) {
        expect(lpGet('/van-ban?'.$query)->assertOk()->headers->get('Cache-Control'))->toContain('no-store')->not->toContain('public');
    }
});

it('answers a page asked for by a number as missing, before it looks for any document', function (string $query, bool $found): void {
    lpFour();
    app()->forgetScopedInstances();
    DB::enableQueryLog();
    $response = lpGet('/van-ban?'.$query);
    $documents = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'legal_document_details'));
    DB::disableQueryLog();

    $response->assertStatus($found ? 200 : 404);
    expect($documents !== [])->toBe($found);
})->with([
    'a later page' => ['page=7', false],
    'page zero' => ['page=0', false],
    'a page before the first' => ['page=-1', false],
    'a later page of a filter' => ['nam=2026&page=2', false],
    'the first page' => ['page=1', true],
    'not a number' => ['page=abc', true],
    'empty' => ['page=', true],
]);

it('keeps the year, the issuer and the words asked for on a page that goes on after no document', function (): void {
    lpFour();
    foreach (['01ARZ3NDEKTSV4RRFFQ69G5FAV', 'zzz'] as $after) {
        $html = lpGet('/van-ban?q=15&nam=2025&co_quan='.rawurlencode('Chính phủ').'&loai=nghi-dinh&hieu_luc=partial&sau='.$after)->assertNotFound()->getContent();
        foreach (['2025', 'Chính phủ', 'nghi-dinh', 'partial'] as $value) {
            expect($html)->toMatch('#<option value="'.$value.'" selected>#u');
        }
        expect($html)->toContain('value="15"')->toContain('Không thấy văn bản');
    }
});

it('finds the rare documents of a website with thousands, wherever they are, and pages on past those it looked at', function (): void {
    $siteId = lpSite();
    app(Tenancy::class)->enter($siteId, function () use ($siteId): void {
        $kind = fn (string $slug): Taxonomy => Taxonomy::query()->whereHas('translations', fn ($t) => $t->where('slug', $slug))->firstOrFail();
        lpMany($siteId, 10_020, $kind('quyet-dinh'), $kind('nghi-dinh'));
    });
    $numbers = fn (int ...$n): array => array_map(fn (int $i): string => $i.'/QĐ', $n);

    $first = lpGet('/van-ban')->assertOk()->getContent();
    expect(lpNumbers($first))->toBe($numbers(...range(1, 20)))
        ->and(lpNumbers(lpGet(lpLink($first, 'next'))->getContent()))->toBe($numbers(...range(21, 40)))
        // a kind, a state and a year that only the oldest have
        ->and(lpNumbers(lpGet('/nghi-dinh')->getContent()))->toBe($numbers(10_018, 10_019, 10_020))
        ->and(lpNumbers(lpGet('/van-ban?hieu_luc=expired')->getContent()))->toBe($numbers(10_020))
        ->and(lpNumbers(lpGet('/van-ban?loai=nghi-dinh&q=beta')->getContent()))->toBe($numbers(10_018, 10_019, 10_020))
        ->and(lpNumbers(lpGet('/van-ban?q=khongco')->getContent()))->toBe([]);

    // two common words that only five documents share, all of them past the newest 5000: an empty page that goes on
    $none = lpGet('/van-ban?q=alpha+beta')->assertOk()->getContent();
    $next = lpLink($none, 'next');
    expect(lpNumbers($none))->toBe([])
        ->and($next)->not->toBeNull();
    $rare = lpGet((string) $next)->assertOk()->getContent();
    expect(lpNumbers($rare))->toBe($numbers(...range(5001, 5005)))
        // back leads to an earlier page, never to this one again
        ->and($back = lpLink($rare, 'prev'))->not->toBeNull()->not->toBe($next);
    lpGet((string) $back)->assertOk();

    // none of the newest 5000 is public: they are passed over, not taken for the end
    DB::connection('pgsql_admin')->update("update entry_translations set status = 'draft' where site_id = ? and entry_id in
        (select entry_id from legal_document_details where site_id = ? order by issued_on desc, entry_id limit 5000)", [$siteId, $siteId]);
    expect(lpNumbers(lpGet('/van-ban?q=beta+alpha')->assertOk()->getContent()))->toBe($numbers(...range(5001, 5005)));
});

it('counts every address with a filter, not only a search, against the limit of a visitor', function (): void {
    lpFour();
    for ($i = 0; $i < SearchController::MAX_PER_MINUTE; $i++) {
        lpGet('/van-ban?nam=2026')->assertOk();
    }
    lpGet('/van-ban?hieu_luc=partial')->assertTooManyRequests();
    lpGet('/van-ban')->assertOk();
});

it('counts an address that goes on after no document against the same limit, and one that does not at all', function (): void {
    $siteId = lpFour();
    $real = app(Tenancy::class)->enter($siteId, fn () => LegalDocumentDetail::query()->where('doc_number', '15/2026/QĐ-TP')->firstOrFail()->entry->ulid);
    for ($i = 0; $i < SearchController::MAX_PER_MINUTE; $i++) {
        lpGet('/van-ban?sau='.($i % 2 === 0 ? '01ARZ3NDEKTSV4RRFFQ69G5FAV' : 'zzz'))->assertNotFound();
    }
    lpGet('/van-ban?sau=01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertTooManyRequests();
    lpGet('/van-ban?sau=zzz')->assertTooManyRequests();
    lpGet('/van-ban?nam=2026')->assertTooManyRequests();
    lpGet('/van-ban?sau='.$real)->assertOk();
});

it('reads no choices of the filters for a page that goes on after no document', function (string $after, int $reads): void {
    lpFour();
    app()->forgetScopedInstances();
    DB::enableQueryLog();
    lpGet('/van-ban?sau='.$after)->assertNotFound();
    $documents = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'legal_document_details'));
    DB::disableQueryLog();

    // looking for the document itself, and nothing else
    expect($documents)->toHaveCount($reads);
})->with(['no document' => ['01ARZ3NDEKTSV4RRFFQ69G5FAV', 1], 'no such thing' => ['zzz', 0]]);

it('leads nowhere in the section while it is off: menu, search, suggestions, blocks, lists and tags', function (bool $on): void {
    $siteId = lpSite();
    app(Tenancy::class)->enter($siteId, function (): void {
        $all = Taxonomy::query()->whereHas('translations', fn ($t) => $t->where('slug', 'van-ban'))->firstOrFail();
        $above = StorefrontCards::category('Tài liệu', 'tai-lieu', listTemplate: 'grid-news');
        // the section's own category under an ordinary one that lists what is below it
        $all->update(['parent_id' => $above->id]);
        app(TaxonomyPaths::class)->refreshBranch($all->id);
        $decision = Taxonomy::query()->whereHas('translations', fn ($t) => $t->where('slug', 'quyet-dinh'))->firstOrFail();
        $tag = StorefrontCards::category('An toàn', 'an-toan', vocabulary: Taxonomy::TAG);
        $document = lpDoc($decision, '1/2026/QĐ', 'Nội quy nhà xưởng', 'noi-quy');
        $post = StorefrontCards::post($above, 'Tham quan nhà xưởng', 'tham-quan');
        foreach ([$document, $post] as $entry) {
            $entry->taxonomies()->attach($tag->id, ['position' => Entry::FACET_POSITION_BASE, 'site_id' => $entry->site_id]);
        }
        $menu = Menu::query()->create(['name' => 'Chính', 'handle' => 'chinh']);
        foreach ([['taxonomy', $all->id], ['entry', $document->id], ['taxonomy', $above->id], ['entry', $post->id]] as $at => [$type, $id]) {
            MenuItem::query()->create(['menu_id' => $menu->id, 'link_type' => $type, 'routable_type' => $type, 'routable_id' => $id, 'position' => $at]);
        }
        MenuAssignment::query()->updateOrCreate(['region_key' => 'primary', 'locale' => 'vi'], ['menu_id' => $menu->id]);
    });
    lpSwitch($siteId, $on);
    app()->forgetScopedInstances();

    [$menu, $latest, $grid] = app(Tenancy::class)->enter($siteId, fn (): array => [
        array_column(app(MenuResolver::class)->resolve('primary', 'vi', 'vi', '/'), 'url'),
        json_encode(app(LatestPostsComponent::class)->data(['locale' => 'vi', 'limit' => 10]), JSON_UNESCAPED_UNICODE),
        json_encode(app(EntryGridComponent::class)->data(['locale' => 'vi', 'taxonomy_slug' => 'quyet-dinh']), JSON_UNESCAPED_UNICODE),
    ]);
    expect($menu)->toHaveCount($on ? 4 : 2)
        ->and(in_array('/van-ban', $menu, true))->toBe($on)
        ->and($menu)->toContain('/tai-lieu')
        ->and(str_contains($latest, 'Nội quy nhà xưởng'))->toBe($on)
        ->and($latest)->toContain('Tham quan nhà xưởng')
        ->and(str_contains($grid, 'Nội quy nhà xưởng'))->toBe($on);

    foreach (['/tim-kiem?q=nha+xuong', '/tai-lieu', '/the/an-toan'] as $path) {
        $html = lpGet($path)->assertOk()->getContent();
        expect(str_contains($html, 'Nội quy nhà xưởng'))->toBe($on, $path)
            // the menu, and on the list above it the link to the category itself
            ->and(str_contains($html, 'href="/van-ban"'))->toBe($on, $path)
            ->and($html)->toContain('Tham quan nhà xưởng');
    }
    expect(str_contains(lpGet('/tim-kiem/goi-y?q=nha+xuong')->assertOk()->getContent(), 'noi-quy'))->toBe($on)
        ->and(str_contains(lpGet('/tim-kiem/goi-y?q=quyet+dinh')->assertOk()->getContent(), 'quyet-dinh'))->toBe($on);
})->with(['on' => [true], 'off' => [false]]);

it('keeps apart what the plan does not give and the documents of a section that is off, wherever posts are listed', function (bool $documents, bool $news): void {
    config(['tenancy.writes_by_plan' => true]);
    $ulids = [];
    $siteId = lpSite(function (Taxonomy $decision, Taxonomy $decree, Taxonomy $all) use (&$ulids): void {
        $above = StorefrontCards::category('Tài liệu nhà xưởng', 'tai-lieu', listTemplate: 'grid-news');
        $all->update(['parent_id' => $above->id]);
        app(TaxonomyPaths::class)->refreshBranch($all->id);
        $posts = StorefrontCards::category('Tin nhà xưởng', 'tin-nha-xuong', position: 8);
        ContentSection::query()->updateOrCreate(['key' => 'posts'], ['label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $posts->id]);   // a new website has it already
        $ulids = [
            'noi-quy' => lpDoc($decision, '1/2026/QĐ', 'Nội quy nhà xưởng', 'noi-quy')->ulid,
            'khai-truong' => StorefrontCards::post($posts, 'Khai trương nhà xưởng', 'khai-truong')->ulid,
            'tham-quan' => StorefrontCards::post($above, 'Tham quan nhà xưởng', 'tham-quan')->ulid,
        ];
    });
    lpSwitch($siteId, $documents);
    DB::connection('pgsql_admin')->table('site_features')->insert(['site_id' => $siteId, 'feature_key' => 'sections.news', 'value' => $news ? 'true' : 'false', 'created_at' => now(), 'updated_at' => now()]);
    app()->forgetScopedInstances();

    $shown = ['noi-quy' => $documents, 'khai-truong' => $news, 'tham-quan' => true];
    $links = app(Tenancy::class)->enter($siteId, fn (): array => app(PageLinks::class)->paths(array_values($ulids), 'vi'));
    foreach ($shown as $slug => $open) {
        expect(isset($links[$ulids[$slug]]))->toBe($open, 'a button to '.$slug);
    }
    foreach (['/tim-kiem?q=nha+xuong', '/tim-kiem/goi-y?q=nha+xuong', '/llms.txt', '/sitemap.xml'] as $path) {
        $body = str_replace('\\/', '/', (string) lpGet($path)->assertOk()->getContent());
        foreach ($shown as $slug => $open) {
            expect(str_contains($body, '/'.$slug))->toBe($open, $path.' '.$slug);
        }
    }
    $text = (string) lpGet('/llms.txt')->getContent();
    expect(str_contains($text, '/van-ban)'))->toBe($documents)->and(str_contains($text, '/tin-nha-xuong)'))->toBe($news);

    // the category above the documents counts its whole branch, so it says no number while it holds any it does not list
    $counts = app(Tenancy::class)->enter($siteId, function (): array {
        StorefrontCards::category('Dự án nhà xưởng', 'du-an-xuong', listTemplate: 'grid-news', position: 9);   // beside them, it holds none
        TaxonomyTranslation::query()->whereIn('slug', ['tai-lieu', 'du-an-xuong'])->update(['public_tree_count' => 2]);
        $read = new ReflectionMethod(SearchSuggestions::class, 'categories');
        $of = fn (string $slug): array => array_column($read->invoke(app(SearchSuggestions::class), TaxonomyTranslation::query()->where('slug', $slug)->pluck('taxonomy_id')->all(), 'vi'), 'count');

        return [$of('tai-lieu'), $of('du-an-xuong')];
    });
    expect($counts)->toBe([[$documents ? 2 : 0], [2]]);
})->with([
    'both shown' => [true, true], 'documents off' => [false, true],
    'news not in the plan' => [true, false], 'neither' => [false, false],
]);

it('leaves what another section takes below it open while the section is off', function (): void {
    $siteId = lpSite(function (Taxonomy $decision, Taxonomy $decree): void {
        ContentSection::query()->create(['key' => 'handbook', 'label' => 'Sổ tay', 'entry_type' => 'post', 'taxonomy_id' => $decree->id, 'permission_prefix' => 'entries', 'sort_order' => 3]);
        StorefrontCards::post($decree, 'Nhà máy mới', 'nha-may-moi');
    });
    lpSwitch($siteId, false);

    lpGet('/quyet-dinh')->assertNotFound();
    lpGet('/nghi-dinh')->assertOk();
    lpGet('/nghi-dinh/nha-may-moi')->assertOk();
});

it('names no search group, page title or left address after a section that is off', function (bool $on): void {
    $siteId = lpSite(function (Taxonomy $decision, Taxonomy $decree): void {
        ContentSection::query()->create(['key' => 'handbook', 'label' => 'Sổ tay', 'entry_type' => 'post', 'taxonomy_id' => $decree->id, 'permission_prefix' => 'entries', 'sort_order' => 3]);
        StorefrontCards::post($decree, 'Nhà máy mới', 'nha-may-moi');
        $decree->update(['list_template' => 'grid-news']);
        lpDoc($decision, '1/2026/QĐ', 'Nội quy xưởng', 'noi-quy')->delete();
    });
    lpSwitch($siteId, $on);

    // the post another section takes is found either way; its group has the closed section's name only while that is on
    $found = (string) lpGet('/tim-kiem?q=nha+may')->assertOk()->getContent();
    $offered = str_replace('\\/', '/', (string) lpGet('/tim-kiem/goi-y?q=nha+may')->assertOk()->getContent());
    expect($found)->toContain('/nha-may-moi')->and($offered)->toContain('/nha-may-moi')
        ->and(str_contains($found, 'nhom-van-ban'))->toBe($on)
        ->and(str_contains($offered, 'c:van-ban'))->toBe($on)
        // the group's own page holds it only while the group has that name
        ->and(str_contains((string) lpGet('/tim-kiem?q=nha+may&nhom=van-ban')->assertOk()->getContent(), '/nha-may-moi'))->toBe($on)
        // the list's own search box still finds it
        ->and((string) lpGet('/nghi-dinh?q=nha+may')->assertOk()->getContent())->toContain('/nha-may-moi');

    [$title, $gone] = app(Tenancy::class)->enter($siteId, fn (): array => [
        app(TitleDisambiguator::class)->title('Văn bản', 'Công ty', 'vi', null, null),
        array_column(app(SitemapRoutes::class)->gone(now()->subMinutes(10)->getTimestamp(), 50), 'path'),
    ]);
    expect($title)->toBe($on ? 'Văn bản · Công ty' : 'Văn bản')
        ->and(in_array('/quyet-dinh/noi-quy', $gone, true))->toBe($on);
})->with(['on' => [true], 'off' => [false]]);

it('leaves the section\'s own category out of the breadcrumb of what another section takes below it, while it is off', function (bool $on): void {
    $siteId = lpSite(function (Taxonomy $decision, Taxonomy $decree): void {
        ContentSection::query()->create(['key' => 'handbook', 'label' => 'Sổ tay', 'entry_type' => 'post', 'taxonomy_id' => $decree->id, 'permission_prefix' => 'entries', 'sort_order' => 3]);
        StorefrontCards::post($decree, 'Nhà máy mới', 'nha-may-moi');
    });
    lpSwitch($siteId, $on);

    foreach (['/nghi-dinh', '/nghi-dinh/nha-may-moi'] as $path) {
        $html = lpGet($path)->assertOk()->getContent();
        preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $data);
        $trail = str_replace('\\/', '/', implode('', $data[1]));
        expect(str_contains($html, 'href="/van-ban"'))->toBe($on, $path)
            ->and(str_contains($trail, 'http://mau.platform.test/van-ban"'))->toBe($on, $path)
            ->and($trail)->toContain('"BreadcrumbList"')->toContain('http://mau.platform.test/nghi-dinh"');
    }
})->with(['on' => [true], 'off' => [false]]);

it('finds the other posts past any number of newer documents while the section is off: search, suggestions, newest posts', function (): void {
    $kind = null;
    $siteId = lpSite(function (Taxonomy $decision) use (&$kind): void {
        $kind = $decision->id;
        StorefrontCards::post(StorefrontCards::news(), 'Quy trình đo', 'quy-trinh-do');
    });
    // more documents with the words than the search ranks, or walks, all newer than the one other post
    app(Tenancy::class)->enter($siteId, function () use ($siteId, &$kind): void {
        $own = ['site_id' => $siteId];
        $stamps = ['created_at' => now(), 'updated_at' => now()];
        $rows = [];
        foreach (range(1, SiteSearch::EXAMINE + 5) as $n) {
            $rows[] = $own + ['ulid' => (string) Str::ulid(), 'type' => 'post', 'status' => 'published', 'published_at' => CarbonImmutable::parse('2026-12-01 08:00', 'UTC')->subMinutes($n), 'meta' => '{}'] + $stamps;
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('entries')->insert($chunk);
        }
        foreach (DB::table('entries')->whereIn('ulid', array_column($rows, 'ulid'))->pluck('id')->chunk(500) as $ids) {
            DB::table('entry_translations')->insert($ids->map(fn (int $id): array => $own + ['entry_id' => $id, 'locale' => 'vi', 'title' => 'Quy trình chung', 'slug' => 'chung-'.$id, 'status' => 'published', 'body' => '{}'] + $stamps)->all());
            DB::table('entry_taxonomies')->insert($ids->map(fn (int $id): array => $own + ['entry_id' => $id, 'taxonomy_id' => $kind, 'position' => 0])->all());
            foreach (['quy', 'trinh'] as $word) {
                DB::table('entry_search_words')->insert($ids->map(fn (int $id): array => $own + ['locale' => 'vi', 'word' => $word, 'entry_id' => $id, 'weight' => 1])->all());
            }
        }
    });
    lpSwitch($siteId, false);
    app()->forgetScopedInstances();

    [$count, $latest] = app(Tenancy::class)->enter($siteId, fn (): array => [
        app(SiteSearch::class)->countUpTo(SearchText::from('quy trinh'), 'vi', 5)['count'],
        array_column(app(LatestPostsComponent::class)->data(['locale' => 'vi', 'limit' => 1])['posts'], 'title'),
    ]);
    expect($count)->toBe(1)
        ->and($latest)->toBe(['Quy trình đo'])
        ->and(lpGet('/tim-kiem?q=quy+trinh')->assertOk()->getContent())->toContain('href="/tin-tuc/quy-trinh-do"')->not->toContain('Quy trình chung')
        ->and(lpGet('/tim-kiem/goi-y?q=quy+trinh')->assertOk()->getContent())->toContain('quy-trinh-do')->not->toContain('Quy trình chung');
});

it('finds a news post by the name of a kind it is also filed under only while the section is on', function (bool $on): void {
    $siteId = lpSite(function (Taxonomy $decision): void {
        $post = StorefrontCards::post(StorefrontCards::news(), 'Tham quan nhà xưởng', 'tham-quan');
        DB::table('entry_taxonomies')->insert(['site_id' => $post->site_id, 'entry_id' => $post->id, 'taxonomy_id' => $decision->id, 'position' => 1]);
    });
    lpSwitch($siteId, $on);

    expect(str_contains(lpGet('/tim-kiem?q=quyet+dinh')->assertOk()->getContent(), 'href="/tin-tuc/tham-quan"'))->toBe($on)
        ->and(lpGet('/tin-tuc/tham-quan')->assertOk()->getContent())->toContain('Tham quan nhà xưởng');
})->with(['on' => [true], 'off' => [false]]);

it('names no kind of the section in a grid\'s tabs or on its job cards while it is off, even for a post also filed under it', function (bool $on): void {
    $siteId = lpSite(function (Taxonomy $decision, Taxonomy $decree, Taxonomy $all): void {
        $above = StorefrontCards::category('Tài liệu', 'tai-lieu');
        $drawings = StorefrontCards::category('Bản vẽ', 'ban-ve', $above, position: 1);
        $all->update(['parent_id' => $above->id]);
        app(TaxonomyPaths::class)->refreshBranch($all->id);
        $post = StorefrontCards::post($drawings, 'Bản vẽ khuôn', 'ban-ve-khuon');
        DB::table('entry_taxonomies')->insert(['site_id' => $post->site_id, 'entry_id' => $post->id, 'taxonomy_id' => $all->id, 'position' => 1]);
        StorefrontCards::post(StorefrontCards::category('Hướng dẫn', 'huong-dan', $above, position: 2), 'Cách đo', 'cach-do');
    });
    lpSwitch($siteId, $on);
    app()->forgetScopedInstances();

    [$tabs, $jobs] = app(Tenancy::class)->enter($siteId, fn (): array => [
        app(EntryGridComponent::class)->data(['locale' => 'vi', 'taxonomy_slug' => 'tai-lieu', 'variant' => 'news-cards', 'tabs' => 'auto'])['tabs'] ?? [],
        app(EntryGridComponent::class)->data(['locale' => 'vi', 'taxonomy_slug' => 'tai-lieu', 'variant' => 'job', 'tabs' => 'filter', 'count_label' => '{n} tin']),
    ]);

    $names = $on ? ['Văn bản', 'Bản vẽ', 'Hướng dẫn'] : ['Bản vẽ', 'Hướng dẫn'];
    expect(array_column($tabs, 'name'))->toBe($names)
        ->and(array_column($jobs['items'], 'title'))->toEqualCanonicalizing(['Bản vẽ khuôn', 'Cách đo'])
        ->and(str_contains((string) json_encode($jobs, JSON_UNESCAPED_UNICODE), 'Văn bản'))->toBe($on)
        // a card is under the first of its categories: the drawing under the section while that shows
        ->and(array_column($jobs['jobs']['chips'], 'name'))->toBe([$names[0], 'Hướng dẫn']);
})->with(['on' => [true], 'off' => [false]]);

it('keeps the section out of a side column\'s categories and of a grid\'s tabs and job cards while it is off', function (bool $on): void {
    $siteId = lpSite();
    $above = app(Tenancy::class)->enter($siteId, function (): Taxonomy {
        $all = Taxonomy::query()->whereHas('translations', fn ($t) => $t->where('slug', 'van-ban'))->firstOrFail();
        $above = StorefrontCards::category('Tài liệu', 'tai-lieu');
        $all->update(['parent_id' => $above->id]);
        app(TaxonomyPaths::class)->refreshBranch($all->id);
        lpDoc($all, '1/2026/QĐ', 'Nội quy nhà xưởng', 'noi-quy');
        StorefrontCards::post(StorefrontCards::category('Bản vẽ', 'ban-ve', $above, position: 1), 'Bản vẽ khuôn', 'ban-ve-khuon');
        StorefrontCards::post(StorefrontCards::category('Hướng dẫn', 'huong-dan', $above, position: 2), 'Cách đo', 'cach-do');

        return $above;
    });
    lpSwitch($siteId, $on);
    app()->forgetScopedInstances();

    [$side, $tabs, $jobs] = app(Tenancy::class)->enter($siteId, fn (): array => [
        app(SlotContext::class)->context(['post_aside' => [['type' => 'category_list', 'props' => []]]], $above, 'vi', null)['categories'],
        app(EntryGridComponent::class)->data(['locale' => 'vi', 'taxonomy_slug' => 'tai-lieu', 'variant' => 'news-cards', 'tabs' => 'auto'])['tabs'] ?? [],
        app(EntryGridComponent::class)->data(['locale' => 'vi', 'taxonomy_slug' => 'tai-lieu', 'variant' => 'job', 'count_label' => '{n} tin']),
    ]);

    $names = array_column($side, 'name');
    sort($names);
    expect($names)->toBe($on ? ['Bản vẽ', 'Hướng dẫn', 'Nghị định', 'Quyết định', 'Văn bản'] : ['Bản vẽ', 'Hướng dẫn'])
        ->and(array_column($tabs, 'name'))->toBe($on ? ['Văn bản', 'Bản vẽ', 'Hướng dẫn'] : ['Bản vẽ', 'Hướng dẫn'])
        ->and(in_array('Nội quy nhà xưởng', array_column($jobs['items'], 'title'), true))->toBe($on)
        ->and($jobs['items'])->toHaveCount($on ? 3 : 2)
        ->and($jobs['jobs']['count'])->toBe($on ? '3 tin' : '2 tin');
})->with(['on' => [true], 'off' => [false]]);

it('answers as a missing page while the section is off: the list, a kind and a document', function (): void {
    $siteId = lpFour();
    lpSwitch($siteId, false);

    $missing = lpGet('/khong-co')->assertNotFound()->getContent();
    foreach (['/van-ban', '/nghi-dinh', '/quyet-dinh/qd-15', '/van-ban?loai=quyet-dinh'] as $path) {
        $html = lpGet($path)->assertNotFound()->getContent();
        expect($html)->not->toContain('sf-legal')
            ->and(preg_match('#<h1[^>]*>.*?</h1>#s', $html, $own))->toBe(1)
            ->and($missing)->toContain($own[0]);
    }
    lpGet('/tin-tuc')->assertOk();
});

it('lists the section\'s pages in the sitemap only while the section is on', function (bool $on): void {
    lpSwitch(lpFour(), $on);
    $xml = lpGet('/sitemap.xml')->assertOk()->getContent();

    expect($xml)->toContain('/lien-he</loc>');
    foreach (['/van-ban</loc>', '/nghi-dinh</loc>', '/quyet-dinh/qd-15</loc>'] as $address) {
        expect(str_contains($xml, $address))->toBe($on);
    }
})->with(['on' => [true], 'off' => [false]]);

it('keeps each website to its own documents, and refuses a page that goes on after another website\'s', function (): void {
    lpFour();
    $ulid = null;
    lpSite(function (Taxonomy $decision) use (&$ulid): void {
        $ulid = lpDoc($decision, '77/2026/QĐ', 'Của website khác', 'khac')->fresh()?->ulid;
    }, 'kia.platform.test');

    expect(lpNumbers(lpGet('/van-ban')->getContent()))->not->toContain('77/2026/QĐ')
        ->and(lpNumbers(lpGet('/van-ban', 'kia.platform.test')->getContent()))->toBe(['77/2026/QĐ'])
        ->and(lpNumbers(lpGet('/van-ban?q=77')->getContent()))->toBe([]);
    lpGet('/quyet-dinh/khac')->assertNotFound();
    expect(lpGet('/van-ban?sau='.$ulid)->assertNotFound()->getContent())->toContain('Không thấy văn bản');
});

it('shows a document\'s heading, facts, state and the others of its kind', function (): void {
    lpFour();
    $html = lpGet('/quyet-dinh/qd-15')->assertOk()->getContent();

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toContain('<h1 class="sf-legal__h1">Quyết định số 15/2026/QĐ-TP — Ban hành nội quy an toàn xưởng</h1>')
        ->and($html)->toMatch('#<title>Quyết định 15/2026/QĐ-TP — Ban hành nội quy an toàn xưởng#')
        ->and($html)->toContain('Văn bản chưa có hiệu lực. Hiệu lực từ ngày 01/01/2027.')
        ->and($html)->toContain('<dt>Cơ quan ban hành</dt><dd>Giám đốc công ty</dd>')
        ->and($html)->toContain('<dt>Ngày ban hành</dt><dd><time datetime="2026-12-12">12/12/2026</time></dd>')
        ->and($html)->toContain('<dt>Ngày hiệu lực</dt><dd><time datetime="2027-01-01">01/01/2027</time></dd>')
        ->and($html)->toContain('Văn bản này chưa có tệp đính kèm.')
        ->and($html)->not->toContain('Nội dung ở dưới')
        ->and($html)->toContain('Văn bản cùng loại')
        ->and($html)->toContain('href="/quyet-dinh/qd-11">11/2026/QĐ-TP</a>')
        ->and($html)->not->toContain('NĐ-CP')
        ->and($html)->toContain('"BreadcrumbList"')
        ->and($html)->toContain('<link rel="canonical" href="http://mau.platform.test/quyet-dinh/qd-15">');
});

it('describes a document to search engines as a page, not as a news article with an author and the day it was posted', function (): void {
    $siteId = lpFour();
    app(Tenancy::class)->enter($siteId, fn () => StorefrontCards::post(StorefrontCards::news(), 'Tham quan', 'tham-quan'));

    expect(lpGet('/quyet-dinh/qd-15')->assertOk()->getContent())
        ->toContain('"WebPage"')->toContain('"BreadcrumbList"')
        ->not->toContain('"Article"')->not->toContain('"NewsArticle"')->not->toContain('"author"')
        ->not->toContain('article:published_time')->not->toContain('datePublished')
        ->and(lpGet('/tin-tuc/tham-quan')->assertOk()->getContent())->toContain('"Article"')->toContain('datePublished');
});

it('prints the band after a post inside the page\'s main landmark, on a document as on any post', function (): void {
    $siteId = lpFour();
    app(Tenancy::class)->enter($siteId, function (): void {
        StorefrontCards::post(StorefrontCards::news(), 'Tham quan', 'tham-quan');
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'layout_blocks'], ['value' => ['after_post' => ['vi' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'Báo giá sau bài']]]]]]]);
    });

    foreach (['/quyet-dinh/qd-15', '/tin-tuc/tham-quan'] as $path) {
        $html = lpGet($path)->assertOk()->getContent();
        expect(preg_match_all('#<main\b[^>]*\bid="noi-dung"[^>]*>(.*?)</main>#s', $html, $main))->toBe(1, $path)
            ->and($main[1][0])->toMatch('#<div class="slot-band">.*Báo giá sau bài#s')
            ->and(substr_count($html, 'Báo giá sau bài'))->toBe(1, $path);
    }
});

it('says what a document no longer, or only partly, in force still tells, by whether the page has a text', function (): void {
    $siteId = lpFour();
    expect(lpGet('/nghi-dinh/nd-46')->assertOk()->getContent())->toContain('Văn bản này đã hết hiệu lực. Giữ lại để tra cứu.')
        ->and(lpGet('/nghi-dinh/nd-15')->assertOk()->getContent())->toContain('Xem phần ghi chú trong tệp văn bản để biết điều khoản nào còn áp dụng.');

    app(Tenancy::class)->enter($siteId, fn () => LegalDocumentDetail::query()->where('doc_number', '15/2025/NĐ-CP')->firstOrFail()->entry->translations()->first()
        ->update(['body' => ['blocks' => [['type' => 'richtext', 'props' => ['paragraphs' => ['Điều 1 còn áp dụng.']]]]]]));
    expect(lpGet('/nghi-dinh/nd-15')->assertOk()->getContent())->toContain('Xem phần nội dung để biết điều khoản nào còn áp dụng.')
        ->toContain('Điều 1 còn áp dụng.')->toContain('Nội dung ở dưới.');
});

it('puts a document in force at midnight on the website\'s clock, and lets no cache keep the page past it', function (): void {
    lpSite(function (Taxonomy $decision): void {
        lpDoc($decision, '15/2026/QĐ', 'Nội quy', 'noi-quy', '2026-12-12', '2026-12-25');
    });
    $this->travelTo(CarbonImmutable::parse('2026-12-24 23:58:00', 'Asia/Ho_Chi_Minh'));
    foreach (['/van-ban', '/quyet-dinh/noi-quy'] as $path) {
        $page = lpGet($path)->assertOk();
        expect($page->getContent())->toContain('sf-legal__state--not_yet">')
            // every page's own cut at midnight already gives the two minutes; only this page forbids serving it stale
            ->and($page->headers->get('Cache-Control'))->toContain('s-maxage=120')->toContain('stale-while-revalidate=0');
    }

    // still the 24th in UTC
    $this->travelTo(CarbonImmutable::parse('2026-12-25 00:00:00', 'Asia/Ho_Chi_Minh'));
    foreach (['/van-ban', '/quyet-dinh/noi-quy'] as $path) {
        expect(lpGet($path)->assertOk()->getContent())->toContain('sf-legal__state--in_force">')->not->toContain('sf-legal__state--not_yet">');
    }
    expect(lpNumbers(lpGet('/van-ban?hieu_luc=in_force')->getContent()))->toBe(['15/2026/QĐ'])
        ->and(lpNumbers(lpGet('/van-ban?hieu_luc=not_yet')->getContent()))->toBe([]);
});

it('reads a list and a document in a fixed number of queries, however many documents there are', function (): void {
    $siteId = lpFour();
    $count = function (string $path): int {
        lpGet($path)->assertOk();
        app()->forgetScopedInstances();

        return countQueries(fn () => test()->get('http://mau.platform.test'.$path)->assertOk());
    };
    $paths = ['/van-ban', '/van-ban?q=15&nam=2026', '/quyet-dinh/qd-15'];
    $few = array_map($count, $paths);
    app(Tenancy::class)->enter($siteId, function (): void {
        $kind = Taxonomy::query()->whereHas('translations', fn ($t) => $t->where('slug', 'quyet-dinh'))->firstOrFail();
        for ($i = 20; $i < 40; $i++) {
            lpDoc($kind, $i.'/2026/QĐ', 'Văn bản 15 số '.$i, 'them-'.$i, '2026-11-'.($i - 10), null, 'Cơ quan '.$i);
        }
    });

    expect(array_map($count, $paths))->toBe($few)
        ->and($few[0])->toBeLessThanOrEqual(40)
        ->and($few[1])->toBeLessThanOrEqual(40)
        ->and($few[2])->toBeLessThanOrEqual(45);
});

it('finds the posts of an open category behind more categories of the closed section than one search takes', function (): void {
    $siteId = lpSite(function (Taxonomy $decision, Taxonomy $decree, Taxonomy $all): void {
        foreach (range(1, 6 * SiteSearch::CATEGORY_MAX) as $i) {
            StorefrontCards::category("Cẩm nang {$i}", "cam-nang-{$i}", $all, position: 10 + $i);
        }
        StorefrontCards::post(StorefrontCards::category('Cẩm nang xưởng', 'cam-nang-xuong', position: 9), 'Chọn dao phay', 'chon-dao-phay');
    });
    lpSwitch($siteId, false);

    expect(lpGet('/tim-kiem?q=cam+nang')->assertOk()->getContent())->toContain('/chon-dao-phay');
});

it('counts no view of a document while the plan leaves the section out', function (): void {
    $ulid = '';
    $siteId = lpSite(function (Taxonomy $decision) use (&$ulid): void {
        $ulid = lpDoc($decision, '15/2026/QĐ-TP', 'Nội quy an toàn', 'noi-quy')->ulid;
    });
    $views = app(EntryViewCounter::class);
    $views->drain($siteId);
    $view = static function () use ($siteId, $ulid, $views): int {
        test()->post('http://mau.platform.test/_view/'.$ulid)->assertNoContent();

        return array_sum($views->drain($siteId));
    };

    expect($view())->toBe(1);
    lpSwitch($siteId, false);
    app()->forgetScopedInstances();
    expect($view())->toBe(0);
});
