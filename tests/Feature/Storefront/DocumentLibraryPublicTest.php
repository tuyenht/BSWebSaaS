<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Media\Actions\PresignMediaUpload;
use App\Modules\Media\Actions\ReplaceMedia;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Library\LibraryReader;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use Aws\MockHandler;
use Aws\Result;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\StorefrontCards;

/*
 * The «Thư viện tài liệu» section for a visitor: its lists, the page of one document, and the document's file
 * at the website's own address, given only while the document's page opens. Storage is a stand-in that signs
 * like the real one; no request leaves the machine.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    config(['media.disk' => 'r2', 'filesystems.disks.r2' => [
        'driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'auto', 'bucket' => 'media', 'endpoint' => 'https://store.example.test',
        'use_path_style_endpoint' => true, 'throw' => false, 'report' => false,
    ]]);
    Storage::forgetDisk('r2');
});

/** A website whose library stands at /tai-lieu, with the group «Catalogue» at /catalogue. Returns the site's id. */
function dlpSite(string $host = 'mau.platform.test'): int
{
    $siteId = StorefrontCards::site('Xưởng '.$host, $host);
    app(Tenancy::class)->enter($siteId, function (): void {
        $all = StorefrontCards::category('Thư viện tài liệu', 'tai-lieu');
        ContentSection::query()->create(['key' => DocumentLibrary::KEY, 'label' => 'Thư viện tài liệu', 'entry_type' => 'post', 'taxonomy_id' => $all->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);
        StorefrontCards::category('Catalogue', 'catalogue', $all, position: 1);
    });

    return $siteId;
}

function dlpGroup(string $slug = 'catalogue'): Taxonomy
{
    return Taxonomy::query()->whereHas('translations', fn ($query) => $query->where('slug', $slug))->sole();
}

/** A published document of a group with its one file, inside the website's context. */
function dlpDocument(string $title, string $slug, string $group = 'catalogue', string $mime = 'application/pdf', string $day = '2026-10-01', string $excerpt = ''): Entry
{
    $entry = StorefrontCards::post(dlpGroup($group), $title, $slug, CarbonImmutable::parse($day.' 08:00:00', 'UTC'), excerpt: $excerpt);
    $entry->translations()->update(['content_changed_at' => $day.' 08:00:00+00']);
    dlpAttach($entry, $slug.'.'.Media::MIME_EXT_LABELS[$mime], $mime, $day);

    return $entry;
}

function dlpAttach(Entry $entry, string $name, string $mime = 'application/pdf', string $day = '2026-10-01', int $place = 0): Media
{
    $hash = hash('sha256', Str::random());
    $media = Media::query()->create([
        'site_id' => $entry->site_id, 'ulid' => (string) Str::ulid(), 'collection' => 'library', 'disk' => 'r2', 'hash' => $hash,
        'storage_key' => 's'.$entry->site_id.'/library/tep-'.substr($hash, 0, 12).'.pdf', 'original_filename' => $name, 'mime' => $mime, 'size' => 1258291,
        'width' => str_starts_with($mime, 'image/') ? 1200 : null, 'height' => str_starts_with($mime, 'image/') ? 1600 : null,
    ]);
    $row = Mediable::query()->create(['media_id' => $media->id, 'mediable_type' => 'entry', 'mediable_id' => $entry->id, 'site_id' => $entry->site_id, 'collection' => LegalDocumentFiles::COLLECTION, 'sort_order' => $place]);
    Mediable::query()->whereKey($row->id)->update(['created_at' => $day.' 08:00:00+00']);

    return $media;
}

function dlpFile(Entry $entry): string
{
    return app(LegalDocumentFiles::class)->of([$entry->id])[$entry->id][0]['ulid'];
}

/** The plan gives the section or not, on a server where plans decide what a website shows. */
function dlpPlan(int $siteId, bool $given, string $feature = 'sections.documents'): void
{
    config(['tenancy.writes_by_plan' => true]);
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => $siteId, 'feature_key' => $feature, 'value' => $given ? 'true' : 'false', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'],
        ['value', 'updated_at'],
    );
}

function dlpGet(string $uri, string $host = 'mau.platform.test'): TestResponse
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $route->flushController();
    }
    app(TeamContext::class)->forget();

    return test()->get('http://'.$host.$uri);
}

function dlpGives(TestResponse $response): void
{
    expect($response->assertRedirect()->headers->get('Location'))->toStartWith('https://store.example.test/media/');
}

it('leads to the file of a document of the library through a signed link no cache keeps', function (): void {
    [$ulid, $second] = app(Tenancy::class)->enter(dlpSite(), function (): array {
        $entry = dlpDocument('Catalogue 2027', 'catalogue-2027');

        return [dlpFile($entry), dlpAttach($entry, 'khac.pdf', place: 1)->ulid];
    });

    $answer = dlpGet('/_file/'.$ulid.'/catalogue/catalogue-2027?as=download');
    dlpGives($answer);
    expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->headers->get('X-Robots-Tag'))->toBe('noindex');
    // the page shows one file: another one left on the post is no file of it
    dlpGet('/_file/'.$second.'/catalogue/catalogue-2027?as=download')->assertNotFound();
});

it('opens a PDF of the library in the page\'s frame as what its bytes are, and shows nothing for other bytes', function (): void {
    [$pdf, $other] = app(Tenancy::class)->enter(dlpSite(), fn (): array => [
        dlpFile(dlpDocument('Catalogue 2027', 'catalogue-2027')), dlpFile(dlpDocument('Bảng giá', 'bang-gia')),
    ]);
    config(['filesystems.disks.r2.handler' => new MockHandler([
        new Result(['Body' => Utils::streamFor('%PDF-1.7 catalogue')]), new Result(['Body' => Utils::streamFor('<html><body>none</body></html>')]),
    ])]);
    Storage::forgetDisk('r2');

    $answer = dlpGet('/_file/'.$pdf.'/catalogue/catalogue-2027?as=frame');
    dlpGives($answer);
    parse_str((string) parse_url((string) $answer->headers->get('Location'), PHP_URL_QUERY), $signed);
    expect($signed['response-content-type'])->toBe('application/pdf')->and($signed['response-content-disposition'])->toStartWith('inline;');
    dlpGet('/_file/'.$other.'/catalogue/bang-gia?as=frame')->assertNoContent();
    // a page still open in a language the website no longer shows
    dlpGet('/en/_file/'.$pdf.'/catalogue/catalogue-2027?as=frame')->assertNoContent();
    dlpGet('/en/_file/'.$pdf.'/catalogue/catalogue-2027?as=download')->assertNotFound();
});

it('answers like any address with no page once a document of the library cannot be read', function (Closure $change): void {
    $siteId = dlpSite();
    [$entry, $ulid] = app(Tenancy::class)->enter($siteId, function (): array {
        $entry = dlpDocument('Catalogue 2027', 'catalogue-2027');

        return [$entry, dlpFile($entry)];
    });
    $address = '/_file/'.$ulid.'/catalogue/catalogue-2027?as=download';
    dlpGives(dlpGet($address));

    app(Tenancy::class)->enter($siteId, fn () => $change($entry));
    expect(dlpGet($address)->assertNotFound()->headers->get('Location'))->toBeNull();
})->with([
    'a draft' => [fn (Entry $entry) => $entry->update(['status' => 'draft'])],
    'scheduled' => [fn (Entry $entry) => $entry->update(['status' => 'scheduled', 'published_at' => now()->addDay()])],
    'in the Trash' => [fn (Entry $entry) => $entry->delete()],
    'past its end' => [fn (Entry $entry) => $entry->update(['expires_at' => now()->subMinute()])],
    'not published in the language' => [fn (Entry $entry) => $entry->translations()->update(['status' => 'draft'])],
    'its file in the Trash' => [fn (Entry $entry) => Media::query()->where('ulid', dlpFile($entry))->toBase()->update(['deleted_at' => now()])],
    'the section left by the plan' => [fn (Entry $entry) => dlpPlan($entry->site_id, false)],
    'the section gone' => [fn () => ContentSection::query()->where('key', DocumentLibrary::KEY)->delete()],
    'filed outside both sections' => [fn (Entry $entry) => $entry->assignCategories([StorefrontCards::category('Bài viết khác', 'bai-viet-khac')->id])],
]);

it('keeps the library\'s files to their own website', function (): void {
    $ours = app(Tenancy::class)->enter(dlpSite(), fn (): string => dlpFile(dlpDocument('Catalogue 2027', 'catalogue-2027')));
    $theirs = app(Tenancy::class)->enter(dlpSite('khac.platform.test'), fn (): string => dlpFile(dlpDocument('Bảng giá', 'bang-gia')));

    dlpGives(dlpGet('/_file/'.$theirs.'/catalogue/bang-gia?as=download', 'khac.platform.test'));
    dlpGet('/_file/'.$theirs.'/catalogue/bang-gia?as=download')->assertNotFound();
    dlpGet('/_file/'.$theirs.'/catalogue/catalogue-2027?as=download')->assertNotFound();
    dlpGet('/_file/'.$ours.'/catalogue/bang-gia?as=download', 'khac.platform.test')->assertNotFound();
});

it('gives a signed-in member the library\'s files a visitor gets, and none of a draft', function (): void {
    $siteId = dlpSite();
    $entry = app(Tenancy::class)->enter($siteId, fn (): Entry => dlpDocument('Catalogue 2027', 'catalogue-2027'));
    $address = '/_file/'.app(Tenancy::class)->enter($siteId, fn (): string => dlpFile($entry)).'/catalogue/catalogue-2027?as=download';
    $this->artisan('rbac:sync')->assertSuccessful();
    $this->actingAs(blockLibraryUser($siteId, 'dlp-editor', ['entries.view', 'entries.edit.any']))->withCookie((string) config('session.cookie'), 'member');

    dlpGives(dlpGet($address));
    app(Tenancy::class)->enter($siteId, fn () => $entry->update(['status' => 'draft']));
    expect((string) dlpGet($address)->headers->get('Location'))->not->toContain('store.example.test');
});

it('lists the documents of the section and of a group, each with its file, and the groups that have one', function (): void {
    [$first] = app(Tenancy::class)->enter(dlpSite(), function (): array {
        StorefrontCards::category('Hồ sơ', 'ho-so', dlpGroup('tai-lieu'), position: 2);
        StorefrontCards::category('Nhóm trống', 'nhom-trong', dlpGroup('tai-lieu'), position: 3);
        $first = dlpDocument('Catalogue 2027', 'catalogue-2027', day: '2026-12-10');
        dlpDocument('Ảnh hồ sơ', 'anh-ho-so', 'ho-so', 'image/jpeg');
        dlpDocument('Bản chưa đăng', 'chua-dang')->update(['status' => 'draft']);

        return [dlpFile($first)];
    });

    $all = dlpGet('/tai-lieu')->assertOk()
        ->assertSee('PDF · 1,2 MB', false)->assertSee('<time datetime="2026-12-10">', false)
        ->assertSee('href="/_file/'.$first.'/catalogue/catalogue-2027?as=download"', false)
        ->assertSeeInOrder(['Tất cả', 'Catalogue', 'Hồ sơ', 'Catalogue 2027', 'Ảnh hồ sơ'])
        ->assertDontSee('Nhóm trống')->assertDontSee('Bản chưa đăng')->assertDontSee('store.example.test/media/', false);
    expect(substr_count((string) $all->getContent(), '<h1'))->toBe(1)
        ->and((string) $all->getContent())->toContain('<link rel="canonical" href="http://mau.platform.test/tai-lieu">')->not->toContain('noindex');

    $group = (string) dlpGet('/ho-so')->assertOk()->assertSee('Ảnh hồ sơ')->assertDontSee('Catalogue 2027')->getContent();
    expect($group)->toContain('<link rel="canonical" href="http://mau.platform.test/ho-so">')->not->toContain('noindex');
    $map = (string) dlpGet('/sitemap.xml')->assertOk()->getContent();
    foreach (['/tai-lieu', '/catalogue', '/ho-so', '/catalogue/catalogue-2027', '/ho-so/anh-ho-so'] as $path) {
        expect($map)->toContain('<loc>http://mau.platform.test'.$path.'</loc>');
    }
    expect($map)->not->toContain('nhom-trong')->not->toContain('chua-dang');
});

it('says that there is no document yet, and keeps the empty list out of search', function (): void {
    dlpSite();

    dlpGet('/tai-lieu')->assertOk()->assertSee('Chưa có tài liệu')->assertSee('Tài liệu sẽ hiện ở đây khi được đăng.')
        ->assertDontSee('name="q"', false)->assertSee('noindex,follow', false);
});

it('finds documents by name without accents, in the group asked or in all, and never indexes the results', function (): void {
    app(Tenancy::class)->enter(dlpSite(), function (): void {
        StorefrontCards::category('Hồ sơ', 'ho-so', dlpGroup('tai-lieu'), position: 2);
        dlpDocument('Bảng dung sai', 'bang-dung-sai');
        dlpDocument('Hồ sơ năng lực', 'ho-so-nang-luc', 'ho-so');
    });

    dlpGet('/tai-lieu?q=dung+sa')->assertOk()->assertSee('Bảng dung sai')->assertDontSee('Hồ sơ năng lực')
        ->assertSee('noindex,follow', false)->assertSee('<link rel="canonical" href="http://mau.platform.test/tai-lieu">', false)
        ->assertSee('href="/ho-so?q=dung+sa"', false);
    dlpGet('/ho-so?q=dung')->assertOk()->assertSee('Không thấy «dung»')->assertSee('Thử từ khác hoặc chọn «Tất cả».')
        ->assertSee('href="/tai-lieu?q=dung"', false);
    dlpGet('/tai-lieu?q='.urlencode('<b>x1</b>'))->assertOk()->assertDontSee('<b>x1</b>', false);
});

it('leads from a search of the whole section that found nothing to all of its documents', function (bool $filled): void {
    app(Tenancy::class)->enter(dlpSite(), fn (): ?Entry => $filled ? dlpDocument('Bảng giá', 'bang-gia') : null);

    dlpGet('/tai-lieu?q=xyz')->assertOk()->assertSee('Không thấy «xyz»')->assertSee('Thử từ khác hoặc chọn «Tất cả».')
        ->assertSee('<a class="sf-lib__chip" href="/tai-lieu" aria-current="page">Tất cả</a>', false);
})->with(['a group with documents' => [true], 'no group with documents' => [false]]);

it('asks for more letters only when the text is too short, and finds nothing for a text without a word', function (): void {
    app(Tenancy::class)->enter(dlpSite(), fn (): Entry => dlpDocument('Bảng giá', 'bang-gia'));

    dlpGet('/tai-lieu?q=a')->assertOk()->assertSee('Gõ ít nhất 2 ký tự để tìm.')->assertSee('Bảng giá');
    dlpGet('/tai-lieu?q=!!')->assertOk()->assertDontSee('Gõ ít nhất')->assertSee('Không thấy «!!»')->assertDontSee('Bảng giá');
});

it('looks for words in a bounded number of the newest posts at a time, and goes on after the last one it looked at', function (): void {
    app()->when(LibraryReader::class)->needs('$examine')->give(2);
    [$second, $fourth] = app(Tenancy::class)->enter(dlpSite(), function (): array {
        dlpDocument('Bản vẽ mới', 'ban-ve-moi', day: '2026-10-09');
        dlpDocument('Bản vẽ chưa đăng', 'chua-dang', day: '2026-10-08')->update(['status' => 'draft']);
        // one past its end time is not looked at, so the address of the next page never names it
        dlpDocument('Bản vẽ hết hạn', 'ban-ve-het-han', day: '2026-10-08')->update(['expires_at' => now()->subDay()]);
        // a post outside the library takes its place among those looked at
        $second = StorefrontCards::post(StorefrontCards::news(), 'Tin mới', 'tin-moi', CarbonImmutable::parse('2026-10-07 08:00:00', 'UTC'));
        dlpDocument('Bảng giá', 'bang-gia', day: '2026-10-06');
        $fourth = dlpDocument('Chứng nhận', 'chung-nhan', day: '2026-10-05');
        dlpDocument('Bản vẽ cũ', 'ban-ve-cu', day: '2026-10-04');
        dlpDocument('Bảng màu', 'bang-mau', day: '2026-10-03');   // the last two fill the bound exactly: no page after them

        return [$second->ulid, $fourth->ulid];
    });
    $next = fn (string $ulid): string => 'rel="next" href="http://mau.platform.test/tai-lieu?q=ban+ve&amp;sau='.$ulid.'"';

    dlpGet('/tai-lieu?q=ban+ve')->assertOk()->assertSee('Bản vẽ mới')->assertDontSee('Bản vẽ cũ')->assertSee($next($second), false);
    dlpGet('/tai-lieu?q=ban+ve&sau='.$second)->assertOk()->assertSee('Chưa thấy «ban ve» ở trang này')->assertSee('Bấm «Trang sau» để tìm tiếp trong các tài liệu cũ hơn.')->assertDontSee('Thử từ khác')->assertSee($next($fourth), false);
    dlpGet('/tai-lieu?q=ban+ve&sau='.$fourth)->assertOk()->assertSee('Bản vẽ cũ')->assertDontSee('Bản vẽ mới')->assertDontSee('rel="next"', false);
    dlpGet('/tai-lieu?q=ban+ve&sau='.strtoupper((string) Str::ulid()))->assertNotFound();
    // the words of the first page's only match, looked for among what is left after the first two
    dlpGet('/tai-lieu?q=moi&sau='.$fourth)->assertOk()->assertSee('Không thấy «moi» ở các tài liệu cũ hơn')->assertSee('Thử từ khác')->assertDontSee('rel="next"', false);
    // the plain list is always whole
    dlpGet('/tai-lieu')->assertOk()->assertSeeInOrder(['Bản vẽ mới', 'Bảng giá', 'Chứng nhận', 'Bản vẽ cũ', 'Bảng màu'])->assertDontSee('rel="next"', false);
});

it('steps over the posts of a section the website may not show, and never names one as the last looked at', function (string $key): void {
    app()->when(LibraryReader::class)->needs('$examine')->give(1);
    $siteId = dlpSite();
    $first = app(Tenancy::class)->enter($siteId, function () use ($key): string {
        $closed = StorefrontCards::category('Mục khác', 'muc-khac');
        ContentSection::query()->create(['key' => $key, 'label' => 'Mục khác', 'entry_type' => 'post', 'taxonomy_id' => $closed->id, 'permission_prefix' => 'entries', 'sort_order' => 3]);
        StorefrontCards::post($closed, 'Bản vẽ kín một', 'kin-mot', CarbonImmutable::parse('2026-10-09 08:00:00', 'UTC'));
        $first = dlpDocument('Bản vẽ mới', 'ban-ve-moi', day: '2026-10-08');
        StorefrontCards::post($closed, 'Bản vẽ kín hai', 'kin-hai', CarbonImmutable::parse('2026-10-07 08:00:00', 'UTC'));
        dlpDocument('Bản vẽ cũ', 'ban-ve-cu', day: '2026-10-06');

        return $first->ulid;
    });
    dlpPlan($siteId, true);
    dlpPlan($siteId, false, 'sections.'.$key);
    config(['tenancy.writes_by_plan' => $key === 'news']);   // the official documents are closed by their own switch, plans aside

    dlpGet('/tai-lieu?q=ban+ve')->assertOk()->assertSee('Bản vẽ mới')->assertDontSee('Bản vẽ cũ')->assertSee('sau='.$first.'"', false);
    dlpGet('/tai-lieu?q=ban+ve&sau='.$first)->assertOk()->assertSee('Bản vẽ cũ')->assertDontSee('rel="next"', false);
})->with(['one the plan leaves out' => ['news'], 'the official documents, switched off' => [LegalDocumentSection::KEY]]);

it('asks about closed official documents inside the walk only where the website has some', function (bool $closed): void {
    app()->when(LibraryReader::class)->needs('$examine')->give(1);
    $siteId = dlpSite();
    app(Tenancy::class)->enter($siteId, function (): void {
        ContentSection::query()->create(['key' => LegalDocumentSection::KEY, 'label' => 'Văn bản', 'entry_type' => 'post', 'taxonomy_id' => StorefrontCards::category('Văn bản', 'van-ban')->id, 'permission_prefix' => 'entries', 'sort_order' => 3]);
        dlpDocument('Bản vẽ', 'ban-ve');
    });
    dlpPlan($siteId, ! $closed, LegalDocumentSection::FEATURE);
    config(['tenancy.writes_by_plan' => false]);

    DB::enableQueryLog();
    dlpGet('/tai-lieu?q=ban+ve')->assertOk()->assertSee('Bản vẽ');
    $walks = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, 'order by entries.published_at DESC NULLS LAST, entries.id DESC limit 1') || str_contains($sql, 'limit 2 offset 0'));
    DB::disableQueryLog();
    expect($walks)->toHaveCount(2);
    foreach ($walks as $sql) {
        expect(str_contains($sql, 'entry_taxonomies filed'))->toBe($closed, $sql);
    }
})->with(['none closed' => [false], 'some closed' => [true]]);

it('goes on among documents without a date, and never after a post taken back to draft', function (): void {
    app()->when(LibraryReader::class)->needs('$examine')->give(1);
    [, $second, $draft] = app(Tenancy::class)->enter(dlpSite(), function (): array {
        $entries = [dlpDocument('Bản vẽ một', 'ban-ve-mot'), dlpDocument('Bản vẽ hai', 'ban-ve-hai'), dlpDocument('Bản vẽ ba', 'ban-ve-ba')];
        Entry::query()->whereKey(array_column($entries, 'id'))->toBase()->update(['published_at' => null]);
        Entry::query()->whereKey($entries[2]->id)->toBase()->update(['status' => 'draft']);

        return array_column($entries, 'ulid');
    });

    dlpGet('/tai-lieu?q=ban+ve')->assertOk()->assertSee('Bản vẽ hai')->assertDontSee('Bản vẽ một')->assertSee('sau='.$second.'"', false);
    dlpGet('/tai-lieu?q=ban+ve&sau='.$second)->assertOk()->assertSee('Bản vẽ một')->assertDontSee('Bản vẽ hai')->assertDontSee('rel="next"', false);
    dlpGet('/tai-lieu?q=ban+ve&sau='.$draft)->assertNotFound();
});

it('shows documents of one same time once each across a page break', function (string $query): void {
    app(Tenancy::class)->enter(dlpSite(), fn () => array_map(fn (int $i): Entry => dlpDocument('Bản vẽ số '.$i.'.', 'ban-ve-'.$i), range(1, 14)));
    $names = function (string $html): array {
        preg_match_all('~class="sf-lib__name"[^>]*>([^<]+)</a>~', $html, $found);

        return $found[1];
    };

    $first = (string) dlpGet('/tai-lieu'.$query)->assertOk()->getContent();
    expect(preg_match('~rel="next" href="http://mau\.platform\.test([^"]+)"~', $first, $next))->toBe(1);
    $second = (string) dlpGet(html_entity_decode($next[1]))->assertOk()->getContent();
    expect([...$names($first), ...$names($second)])->toBe(array_map(fn (int $i): string => 'Bản vẽ số '.$i.'.', range(14, 1)))
        ->and($names($second))->toHaveCount(2);
})->with(['the plain list' => [''], 'a search' => ['?q=ban']]);

it('pages by cursor, keeps the words, and has no page by number', function (): void {
    app(Tenancy::class)->enter(dlpSite(), function (): void {
        foreach (range(1, 13) as $i) {
            dlpDocument('Bản vẽ số '.$i.'.', 'ban-ve-'.$i, day: sprintf('2026-09-%02d', $i));
        }
    });

    $first = (string) dlpGet('/tai-lieu?q=ban')->assertOk()->assertSee('Bản vẽ số 13.')->assertDontSee('Bản vẽ số 1.')->getContent();
    expect(preg_match('~rel="next" href="http://mau\.platform\.test(/tai-lieu\?q=ban&amp;sau=[0-9A-Z]{26})"~', $first, $next))->toBe(1);
    dlpGet(html_entity_decode($next[1]))->assertOk()->assertSee('Bản vẽ số 1.')->assertDontSee('Bản vẽ số 13.')->assertSee('href="/tai-lieu?q=ban"', false);
    dlpGet('/tai-lieu?page=2')->assertNotFound();
    dlpGet('/tai-lieu?sau='.strtoupper((string) Str::ulid()))->assertNotFound();
});

it('shows one document with its file, a few of its group and what search engines read', function (): void {
    [$ulid, $entry] = app(Tenancy::class)->enter(dlpSite(), function (): array {
        dlpDocument('Catalogue phụ tùng', 'phu-tung');
        $entry = dlpDocument('Catalogue 2027', 'catalogue-2027', day: '2026-12-10', excerpt: 'Toàn bộ dòng sản phẩm năm 2027.');
        // the name the pages print, which a new website does not have yet
        SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => ['name' => 'Xưởng Mẫu']]);

        return [dlpFile($entry), $entry];
    });

    $page = dlpGet('/catalogue/catalogue-2027')->assertOk()
        ->assertSee('<title>Catalogue 2027 | Xưởng Mẫu</title>', false)->assertSee('content="Toàn bộ dòng sản phẩm năm 2027."', false)
        ->assertSee('catalogue-2027.pdf')->assertSee('Xem tệp PDF (1,2 MB)')->assertSee('Toàn màn hình')->assertSee('Tải về')
        ->assertSee('src="/_file/'.$ulid.'/catalogue/catalogue-2027?as=frame"', false)
        ->assertSee('Tài liệu cùng nhóm')->assertSee('Catalogue phụ tùng')->assertSee('"associatedMedia"', false)
        ->assertSee('<aside class="sf-legal__side">', false)->assertSee('<div class="sf-legal__cols">', false)
        ->assertDontSee('Thông tin văn bản')->assertDontSee('NewsArticle', false);
    expect(substr_count((string) $page->getContent(), '<h1'))->toBe(1);
    dlpGet('/catalogue/catalogue-2027?format=markdown')->assertOk()->assertSee('catalogue-2027.pdf');

    app(Tenancy::class)->enter($entry->site_id, fn () => Entry::query()->whereKeyNot($entry->id)->update(['status' => 'draft']));
    dlpGet('/catalogue/catalogue-2027')->assertOk()->assertDontSee('Tài liệu cùng nhóm')
        ->assertDontSee('<aside class="sf-legal__side">', false)->assertSee('<div class="sf-legal__cols sf-lib__one">', false);
});

it('draws a draft of the library for its staff as a document, its file named without an address', function (Closure $open): void {
    $siteId = dlpSite();
    $entry = app(Tenancy::class)->enter($siteId, function (): Entry {
        dlpDocument('Catalogue phụ tùng', 'phu-tung');
        $entry = dlpDocument('Catalogue 2027', 'catalogue-2027');
        $entry->update(['status' => 'draft']);

        return $entry;
    });
    $this->artisan('rbac:sync')->assertSuccessful();
    $member = blockLibraryUser($siteId, 'dlp-editor', ['entries.view', 'entries.edit.any']);
    app()->forgetScopedInstances();

    $page = $open($this->actingAs($member), 'http://mau.platform.test/admin/content/'.$entry->ulid)->assertOk()
        ->assertSee('<div class="sf-legal sf-lib">', false)->assertSee('catalogue-2027.pdf')->assertSee('Tài liệu cùng nhóm')->assertSee('Catalogue phụ tùng')
        ->assertDontSee('/_file/', false)->assertDontSee('store.example.test', false)->assertDontSee('<iframe', false);
    expect((string) $page->headers->get('X-Robots-Tag'))->toContain('noindex')->and((string) $page->headers->get('Cache-Control'))->toContain('no-store');
})->with([
    'the preview' => [fn ($as, string $address): TestResponse => $as->get($address.'/preview')],
    'the builder\'s frame' => [fn ($as, string $address): TestResponse => $as->post($address.'/builder-preview', ['locale' => 'vi', 'title' => 'Catalogue 2027', 'blocks' => '[]', 'nonce' => str_repeat('0123456789abcdef', 2)])],
]);

it('shows a picture itself in the frame\'s place', function (): void {
    app(Tenancy::class)->enter(dlpSite(), fn (): Entry => dlpDocument('Chứng nhận', 'chung-nhan', mime: 'image/jpeg'));

    dlpGet('/catalogue/chung-nhan')->assertOk()->assertSee('class="sf-legal__scan"', false)->assertDontSee('<iframe', false);
});

it('says the day the file was put on when that is later than the words', function (): void {
    app(Tenancy::class)->enter(dlpSite(), function (): void {
        $entry = dlpDocument('Bảng giá', 'bang-gia');
        Mediable::query()->where('mediable_id', $entry->id)->delete();
        dlpAttach($entry, 'bang-gia-moi.pdf', day: '2026-11-20');
    });

    dlpGet('/tai-lieu')->assertSee('<time datetime="2026-11-20">', false);
    dlpGet('/catalogue/bang-gia')->assertSee('<time datetime="2026-11-20">', false);
});

it('says the day the file was replaced in the media library, and not that of another change of its row', function (): void {
    app(Tenancy::class)->enter(dlpSite(), function (): void {
        $file = Media::query()->where('ulid', dlpFile(dlpDocument('Bảng giá', 'bang-gia')))->sole();
        $file->update(['alt' => ['vi' => 'Bìa bảng giá']]);
        $renamed = Media::query()->where('ulid', dlpFile(dlpDocument('Bảng màu', 'bang-mau', day: '2026-10-02')))->sole();
        $renamed->update(['original_filename' => 'mau-moi.pdf']);
        $at = static fn (string $day): int => (int) CarbonImmutable::parse($day.' 08:00:00', 'UTC')->getTimestamp();
        $file->update(['meta' => [MediaKey::PREVIOUS_KEYS => [['key' => 'cu-1', 'at' => $at('2026-11-02')], ['key' => 'cu-2', 'at' => $at('2026-11-24')]]]]);
    });

    dlpGet('/tai-lieu')->assertSee('<time datetime="2026-11-24">', false)->assertSee('<time datetime="2026-10-02">', false);
    dlpGet('/catalogue/bang-gia')->assertSee('<time datetime="2026-11-24">', false);
});

it('says the later day for a file replaced first and put on a document afterwards', function (): void {
    app(Tenancy::class)->enter(dlpSite(), function (): void {
        $entry = dlpDocument('Bảng giá', 'bang-gia');
        Media::query()->where('ulid', dlpFile($entry))->sole()
            ->update(['meta' => [MediaKey::PREVIOUS_KEYS => [['key' => 'cu-1', 'at' => (int) CarbonImmutable::parse('2026-11-02 08:00:00', 'UTC')->getTimestamp()]]]]);
        Mediable::query()->where('mediable_id', $entry->id)->toBase()->update(['created_at' => '2026-11-20 08:00:00+00']);
    });

    dlpGet('/catalogue/bang-gia')->assertSee('<time datetime="2026-11-20">', false)->assertDontSee('2026-11-02', false);
});

it('says the day the media library itself replaced the file', function (): void {
    $siteId = dlpSite();
    Storage::fake('r2');
    config(['media.storage_enforce' => false]);
    $this->travelTo(CarbonImmutable::parse('2027-03-05 08:00:00', 'UTC'));
    app(Tenancy::class)->enter($siteId, function () use ($siteId): void {
        $file = dlpFile(dlpDocument('Bảng giá', 'bang-gia'));
        // a file put on long before: only the replacement is of that day
        Mediable::query()->toBase()->update(['created_at' => '2026-10-01 08:00:00+00']);
        $key = "_incoming/s{$siteId}/01new.pdf";
        Storage::disk('r2')->put($key, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n%mới");
        Cache::put(PresignMediaUpload::ownershipKey($key), $siteId, now()->addMinutes(5));
        app(ReplaceMedia::class)->handle(Media::query()->where('ulid', $file), $key);
    });

    dlpGet('/catalogue/bang-gia')->assertSee('<time datetime="2027-03-05">', false);
});

it('gives the sitemap the day a document\'s file was put on or replaced, and no other post one', function (): void {
    app(Tenancy::class)->enter(dlpSite(), function (): void {
        $at = static fn (string $day): array => ['meta' => [MediaKey::PREVIOUS_KEYS => [['key' => 'cu', 'at' => (int) CarbonImmutable::parse($day.' 08:00:00', 'UTC')->getTimestamp()]]]];
        Media::query()->where('ulid', dlpFile(dlpDocument('Bảng giá', 'bang-gia')))->sole()->update($at('2026-11-24'));
        $left = dlpDocument('Bảng màu', 'bang-mau');
        Media::query()->where('ulid', dlpFile($left))->sole()->update($at('2026-11-28'));
        $left->assignCategories([StorefrontCards::category('Bài viết khác', 'bai-viet-khac')->id]);
        Mediable::query()->toBase()->update(['created_at' => '2026-10-01 08:00:00+00']);
        DB::table('entry_translations')->update(['content_changed_at' => '2026-10-01 08:00:00+00', 'updated_at' => '2026-10-01 08:00:00+00']);
        DB::table('routes')->update(['updated_at' => '2026-10-01 08:00:00+00']);
    });

    expect((string) dlpGet('/sitemap.xml')->assertOk()->getContent())
        ->toMatch('#/catalogue/bang-gia</loc>\s*<lastmod>2026-11-24#')
        ->toContain('bang-mau')->not->toContain('2026-11-28');
});

it('reads a list of twelve documents with the queries of a list of two', function (): void {
    $siteId = dlpSite();
    $count = function (): int {
        dlpGet('/tai-lieu')->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        dlpGet('/tai-lieu')->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };
    $add = fn (int $from, int $to) => app(Tenancy::class)->enter($siteId, fn () => array_map(fn (int $i): Entry => dlpDocument('Tài liệu '.$i, 'tai-lieu-'.$i), range($from, $to)));

    $add(1, 2);
    $two = $count();
    $add(3, 12);
    expect($count())->toBe($two);
});

it('lists in each language its own documents, at that language\'s addresses', function (): void {
    app(Tenancy::class)->enter(dlpSite(), function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        $all = dlpGroup('tai-lieu');
        $all->translations()->create(['locale' => 'en', 'name' => 'Document library', 'slug' => 'document-library']);
        SiteRoute::query()->firstOrCreate(['locale' => 'en', 'path' => '/document-library'], ['taxonomy_id' => $all->id]);
        dlpDocument('Chỉ tiếng Việt', 'chi-tieng-viet');
        $entry = dlpDocument('Bảng giá', 'bang-gia');
        $entry->translations()->create(['locale' => 'en', 'title' => 'Price list', 'slug' => 'price-list', 'status' => 'published']);
        SiteRoute::query()->where('entry_id', $entry->id)->where('locale', 'en')->delete();
        SiteRoute::query()->create(['locale' => 'en', 'path' => '/library/price-list', 'entry_id' => $entry->id]);
    });

    dlpGet('/en/document-library')->assertOk()->assertSee('Price list')->assertSee('href="/en/library/price-list"', false)
        ->assertSee('/library/price-list?as=download"', false)->assertSee('Search documents')->assertDontSee('Chỉ tiếng Việt');
});

it('keeps the library\'s pages to its own website, and closes them with the plan', function (): void {
    $siteId = dlpSite();
    app(Tenancy::class)->enter($siteId, fn (): Entry => dlpDocument('Catalogue 2027', 'catalogue-2027'));
    app(Tenancy::class)->enter(dlpSite('khac.platform.test'), fn (): Entry => dlpDocument('Bảng giá', 'bang-gia'));

    dlpGet('/tai-lieu')->assertSee('Catalogue 2027')->assertDontSee('Bảng giá');
    dlpPlan($siteId, false);
    dlpGet('/tai-lieu')->assertNotFound();
    dlpGet('/catalogue/catalogue-2027')->assertNotFound();
});
