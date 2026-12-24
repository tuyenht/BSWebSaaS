<?php

use App\Modules\Cms\Enums\LegalDocumentValidity;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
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

    return test()->get('http://'.$host.$uri);
}

/**
 * The numbers the list's table prints, in order.
 *
 * @return list<string>
 */
function lpNumbers(string $html): array
{
    preg_match_all('#<td><span class="sf-legal__no">([^<]*)</span></td>#', $html, $found);

    return array_map(html_entity_decode(...), $found[1]);
}

/** The address of the page's «previous» (or «next») link, or null. */
function lpLink(string $html, string $rel): ?string
{
    return preg_match('#<a class="sf-legal__page[^"]*" rel="'.$rel.'" href="([^"]+)"#', $html, $found) === 1
        ? str_replace('http://mau.platform.test', '', html_entity_decode($found[1])) : null;
}

it('lists the documents newest day issued first, with each one\'s facts and state, for visitors and search engines', function (): void {
    lpFour();
    $html = lpGet('/van-ban')->assertOk()->getContent();

    expect(lpNumbers($html))->toBe(['15/2026/QĐ-TP', '11/2026/QĐ-TP', '15/2025/NĐ-CP', '46/2025/NĐ-CP'])
        ->and(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toContain('<h1 class="sf-legal__h1">Văn bản</h1>')
        ->and($html)->toContain('<small class="sf-legal__kind">Quyết định</small><a class="sf-legal__link" href="/quyet-dinh/qd-15">Ban hành nội quy an toàn xưởng</a>')
        ->and($html)->toContain('<time datetime="2026-12-12">12/12/2026</time>')
        ->and($html)->toContain('Ban hành 12/12/2026 · Giám đốc công ty')
        ->and($html)->toContain('sf-legal__state--not_yet">Chưa có hiệu lực<')
        ->and($html)->toContain('sf-legal__state--in_force">Còn hiệu lực<')
        ->and($html)->toContain('sf-legal__state--partial">Hết hiệu lực một phần<')
        ->and($html)->toContain('sf-legal__state--expired">Hết hiệu lực<')
        ->and($html)->toContain('<link rel="canonical" href="http://mau.platform.test/van-ban">')
        ->and($html)->toContain('"BreadcrumbList"')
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

    expect($xml)->toContain('/tin-tuc</loc>');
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
        ->and($html)->toContain('<dt>Ngày ban hành</dt><dd>12/12/2026</dd>')
        ->and($html)->toContain('<dt>Ngày hiệu lực</dt><dd>01/01/2027</dd>')
        ->and($html)->toContain('Văn bản này chưa có tệp đính kèm.')
        ->and($html)->not->toContain('Nội dung ở dưới')
        ->and($html)->toContain('Văn bản cùng loại')
        ->and($html)->toContain('href="/quyet-dinh/qd-11">11/2026/QĐ-TP</a>')
        ->and($html)->not->toContain('NĐ-CP')
        ->and($html)->toContain('"BreadcrumbList"')
        ->and($html)->toContain('<link rel="canonical" href="http://mau.platform.test/quyet-dinh/qd-15">');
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
