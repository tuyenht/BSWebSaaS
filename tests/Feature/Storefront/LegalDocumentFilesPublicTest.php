<?php

use App\Modules\Cms\Enums\LegalDocumentValidity;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Support\EntryCoverUsage;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Http\Controllers\LegalDocumentFileController;
use App\Modules\Storefront\Legal\LegalDocumentFileKind;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Psr7\Response as StorageResponse;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\StorefrontCards;

/*
 * The files of an official document for a visitor: the page links to the website's own address, and that
 * address answers a signed link only for what the visitor can read at that moment. Storage is a stand-in
 * that signs like the real one and answers the reads each test gives it; no request leaves the machine.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
});

const DFP_STORE = 'https://store.example.test';

/** Points the media disk at the stand-in storage, which answers $answers in turn to reads. */
function dfpStorage(Result|Closure ...$answers): MockHandler
{
    $handler = new MockHandler(array_values($answers));
    config(['media.disk' => 'r2', 'filesystems.disks.r2' => [
        'driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'auto', 'bucket' => 'media', 'endpoint' => DFP_STORE,
        'use_path_style_endpoint' => true, 'throw' => false, 'report' => false, 'handler' => $handler,
    ]]);
    Storage::forgetDisk('r2');

    return $handler;
}

function dfpBytes(string $head): Result
{
    return new Result(['Body' => Utils::streamFor($head)]);
}

/** A read storage never answers: the fault its client gives then carries no answer. */
function dfpSilence(): Closure
{
    return static fn (CommandInterface $command): S3Exception => new S3Exception('no answer', $command, ['connection_error' => true]);
}

/** A read storage answers with the error $status. */
function dfpRefusal(int $status): Closure
{
    return static fn (CommandInterface $command): S3Exception => new S3Exception('refused', $command, ['response' => new StorageResponse($status)]);
}

/** A website with the «Văn bản» section and one published document at /quyet-dinh/{slug}. Returns the document. */
function dfpSite(string $host = 'mau.platform.test', string $slug = 'qd-15', LegalDocumentValidity $validity = LegalDocumentValidity::InForce): Entry
{
    $siteId = StorefrontCards::site('Xưởng '.$host, $host);
    dfpSwitch($siteId, true);

    return app(Tenancy::class)->enter($siteId, function () use ($slug, $validity): Entry {
        $all = StorefrontCards::category('Văn bản', 'van-ban');
        ContentSection::query()->create(['key' => LegalDocumentSection::KEY, 'label' => 'Văn bản', 'entry_type' => 'post', 'taxonomy_id' => $all->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);
        $entry = StorefrontCards::post(StorefrontCards::category('Quyết định', 'quyet-dinh', $all, position: 1), 'Nội quy xưởng', $slug);
        LegalDocumentDetail::query()->create(['entry_id' => $entry->id, 'doc_number' => '15/2026/QĐ', 'issued_on' => '2026-01-02', 'issuer' => 'Giám đốc', 'validity' => $validity]);

        return $entry;
    });
}

function dfpSwitch(int $siteId, bool $on): void
{
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => $siteId, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => $on ? 'true' : 'false', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'],
        ['value', 'updated_at'],
    );
}

/** A library file attached to $entry as its next document file. */
function dfpAttach(Entry $entry, string $name = 'noi-quy.pdf', string $mime = 'application/pdf', int $size = 1258291, ?int $width = null, ?int $height = null): Media
{
    return app(Tenancy::class)->enter($entry->site_id, function () use ($entry, $name, $mime, $size, $width, $height): Media {
        $hash = hash('sha256', Str::random());
        $media = Media::query()->create([
            'site_id' => $entry->site_id, 'ulid' => (string) Str::ulid(), 'collection' => 'library', 'disk' => 'r2', 'hash' => $hash,
            'storage_key' => 's'.$entry->site_id.'/library/tep-'.substr($hash, 0, 12).'.'.(Media::MIME_EXT_LABELS[$mime] ?? 'bin'),
            'original_filename' => $name, 'mime' => $mime, 'size' => $size, 'width' => $width, 'height' => $height,
        ]);
        Mediable::query()->create([
            'media_id' => $media->id, 'mediable_type' => 'entry', 'mediable_id' => $entry->id, 'site_id' => $entry->site_id,
            'collection' => LegalDocumentFiles::COLLECTION,
            'sort_order' => Mediable::query()->where('mediable_id', $entry->id)->where('collection', LegalDocumentFiles::COLLECTION)->count(),
        ]);

        return $media;
    });
}

function dfpSiteStatus(int $siteId, string $status): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', $siteId)->update(['status' => $status]);
}

/** A fresh request cycle in the same test (scoped bindings and cached controllers forgotten). */
function dfpFresh(): void
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $route->flushController();
    }
    app(TeamContext::class)->forget();
}

function dfpGet(string $uri, string $host = 'mau.platform.test'): TestResponse
{
    dfpFresh();

    return test()->get('http://'.$host.$uri);
}

function dfpAddress(Media $file, string $slug = 'qd-15', string $query = ''): string
{
    return '/_file/'.$file->ulid.'/quyet-dinh/'.$slug.$query;
}

/** @return array<string, string> the query of the signed link a redirect leads to */
function dfpSigned(TestResponse $response): array
{
    $response->assertRedirect();
    $url = (string) $response->headers->get('Location');
    expect($url)->toStartWith(DFP_STORE.'/media/');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

/**
 * What a visitor is told, without what differs between a file's address and its document's.
 *
 * @return array{status: int, to: string|null, again: string|null, cache: string|null, page: string}
 */
function dfpTold(TestResponse $response, Media $file): array
{
    return [
        'status' => $response->getStatusCode(),
        'to' => $response->headers->get('Location'),
        'again' => $response->headers->get('Retry-After'),
        'cache' => $response->headers->get('Cache-Control'),
        'page' => str_ireplace('/_file/'.$file->ulid, '', (string) $response->getContent()),
    ];
}

function dfpFrameHosts(TestResponse $response): string
{
    preg_match('/frame-src ([^;]*)/', (string) $response->headers->get('Content-Security-Policy'), $match);

    return $match[1] ?? '';
}

it('prints the website\'s own address on the page, never a signed link or a storage key, and lets the edge keep the page', function (): void {
    dfpStorage();
    $entry = dfpSite();
    $main = dfpAttach($entry);
    $annex = dfpAttach($entry, 'Phụ lục 1.pdf', size: 184320);

    $page = dfpGet('/quyet-dinh/qd-15')->assertOk();
    $html = (string) $page->getContent();

    expect($html)->toContain('src="'.dfpAddress($main, query: '?as=frame').'"', 'href="'.dfpAddress($main).'"', 'href="'.dfpAddress($main, query: '?as=download').'"', 'href="'.dfpAddress($annex, query: '?as=download').'"')
        ->toContain('noi-quy.pdf · 1,2 MB', 'Phụ lục 1.pdf', 'PDF · 180 KB')
        ->not->toContain('X-Amz', $main->storage_key, $annex->storage_key, DFP_STORE, __('storefront.legal_documents.banner.no_file', [], 'vi'))
        ->and((string) $page->headers->get('Cache-Control'))->toContain('s-maxage')
        ->and($page->headers->getCookies())->toBe([]);
});

it('opens frames to the website and the storage host only on a page that shows a PDF', function (): void {
    dfpStorage();
    $entry = dfpSite();
    $before = dfpFrameHosts(dfpGet('/quyet-dinh/qd-15')->assertOk());
    dfpAttach($entry);
    $after = dfpFrameHosts(dfpGet('/quyet-dinh/qd-15')->assertOk());

    expect($before)->not->toContain("'self'")->not->toContain(DFP_STORE)
        ->and($after)->toBe($before." 'self' ".DFP_STORE)
        ->and(dfpFrameHosts(dfpGet('/quyet-dinh')->assertOk()))->toBe($before);
});

it('prints no frame when the storage host cannot be named', function (): void {
    dfpStorage();
    config(['filesystems.disks.r2.endpoint' => null]);
    dfpAttach(dfpSite());

    dfpGet('/quyet-dinh/qd-15')->assertOk()->assertDontSee('<iframe', false)->assertSee('noi-quy.pdf');
});

it('answers a freshly signed link that no cache keeps and no search engine lists', function (): void {
    dfpStorage(dfpBytes('%PDF-1.7'));
    $file = dfpAttach(dfpSite(), 'Quyết định "15".pdf');

    $answer = dfpGet(dfpAddress($file));
    $signed = dfpSigned($answer);

    expect($signed['response-content-type'])->toBe('application/pdf')
        ->and($signed['response-content-disposition'])->toStartWith('inline;')->toContain("filename*=utf-8''Quy%E1%BA%BFt%20%C4%91%E1%BB%8Bnh%20-15-.pdf")
        ->and((int) $signed['X-Amz-Expires'])->toBeGreaterThan(LegalDocumentFileController::VIEW_SECONDS - 30)->toBeLessThanOrEqual(LegalDocumentFileController::VIEW_SECONDS)
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($answer->headers->get('X-Robots-Tag'))->toBe('noindex')
        ->and($answer->headers->getCookies())->toBe([]);
});

it('opens in the browser only what the stored bytes are, whatever the row says', function (string $mime, string $head, ?string $shown): void {
    dfpStorage(dfpBytes($head));
    $file = dfpAttach(dfpSite(), 'tep.pdf', $mime);

    $signed = dfpSigned(dfpGet(dfpAddress($file)));

    expect($signed['response-content-type'])->toBe($shown ?? 'application/octet-stream')
        ->and($signed['response-content-disposition'])->toStartWith($shown === null ? 'attachment;' : 'inline;');
})->with([
    'a PDF' => ['application/pdf', '%PDF-1.4 abc', 'application/pdf'],
    'a JPEG' => ['image/jpeg', "\xFF\xD8\xFF\xE0 abc", 'image/jpeg'],
    'a PNG' => ['image/png', "\x89PNG\r\n\x1A\nabc", 'image/png'],
    'a WebP' => ['image/webp', 'RIFF1234WEBPVP8 ', 'image/webp'],
    'a page under a PDF\'s name' => ['application/pdf', '<!doctype html><s', null],
    'a PDF not at its start' => ['application/pdf', '<b>%PDF-1.4', null],
    'nothing' => ['application/pdf', '', null],
]);

it('reads the bytes once per file, and saves the file without asking storage', function (): void {
    $storage = dfpStorage(dfpBytes('%PDF-1.7'));
    $file = dfpAttach(dfpSite());

    expect(dfpSigned(dfpGet(dfpAddress($file, query: '?as=download')))['response-content-disposition'])->toStartWith('attachment;')
        ->and(count($storage))->toBe(1);
    dfpSigned(dfpGet(dfpAddress($file)));
    expect(count($storage))->toBe(0)
        ->and(dfpSigned(dfpGet(dfpAddress($file)))['response-content-type'])->toBe('application/pdf');
});

it('saves the file while storage is silent, shows an empty frame, and asks again soon', function (): void {
    dfpStorage(dfpSilence(), dfpBytes('%PDF-1.7'));
    $file = dfpAttach(dfpSite());

    expect(dfpSigned(dfpGet(dfpAddress($file)))['response-content-disposition'])->toStartWith('attachment;');
    dfpGet(dfpAddress($file, query: '?as=frame'))->assertNoContent();
    $this->travel(LegalDocumentFileKind::SILENT_SECONDS + 1)->seconds();
    expect(dfpSigned(dfpGet(dfpAddress($file, query: '?as=frame')))['response-content-type'])->toBe('application/pdf');
});

it('asks a storage that gave no answer about no file for a while', function (Closure $failure): void {
    $storage = dfpStorage(dfpBytes('%PDF-1.7'), $failure, dfpBytes('%PDF-1.7'), dfpBytes('%PDF-1.7'));
    $entry = dfpSite();
    [$known, $first, $second] = [dfpAttach($entry), dfpAttach($entry, 'phu-luc-1.pdf'), dfpAttach($entry, 'phu-luc-2.pdf')];
    $type = static fn (Media $file): string => dfpSigned(dfpGet(dfpAddress($file)))['response-content-type'];

    expect($type($known))->toBe('application/pdf')
        ->and($type($first))->toBe('application/octet-stream')
        ->and(count($storage))->toBe(2)
        ->and($type($second))->toBe('application/octet-stream');
    dfpGet(dfpAddress($second, query: '?as=frame'))->assertNoContent();
    expect($type($first))->toBe('application/octet-stream')
        ->and($type($known))->toBe('application/pdf')
        ->and(count($storage))->toBe(2);

    $this->travel(LegalDocumentFileKind::SILENT_SECONDS + 1)->seconds();
    expect($type($second))->toBe('application/pdf')
        ->and($type($first))->toBe('application/pdf')
        ->and(count($storage))->toBe(0);
})->with([
    'no answer at all' => [dfpSilence()],
    'a client that fails before it asks' => [fn () => throw new RuntimeException('no client')],
    'a storage that fails' => [dfpRefusal(503)],
    'a storage that asks to wait' => [dfpRefusal(429)],
]);

it('goes on asking about the other files when one is not there, and about that one again soon', function (): void {
    $storage = dfpStorage(dfpRefusal(404), dfpBytes('%PDF-1.7'), dfpBytes('%PDF-1.7'));
    $entry = dfpSite();
    [$gone, $other] = [dfpAttach($entry), dfpAttach($entry, 'phu-luc-1.pdf')];
    $type = static fn (Media $file): string => dfpSigned(dfpGet(dfpAddress($file)))['response-content-type'];

    expect($type($gone))->toBe('application/octet-stream')
        ->and($type($other))->toBe('application/pdf')
        ->and($type($gone))->toBe('application/octet-stream')
        ->and(count($storage))->toBe(1);

    $this->travel(LegalDocumentFileKind::SILENT_SECONDS + 1)->seconds();
    expect($type($gone))->toBe('application/pdf');
});

it('still tells the kind when the cache refuses to keep it, and holds nothing against storage', function (): void {
    $storage = dfpStorage(dfpBytes('%PDF-1.7'), dfpBytes("\xFF\xD8\xFF\xE0"));
    $kinds = new LegalDocumentFileKind(new Repository(new class extends ArrayStore
    {
        public function put($key, $value, $seconds): bool
        {
            throw new RuntimeException('the cache is full');
        }
    }));

    expect($kinds->of('s1/library/a.pdf', 100, 'a'))->toBe('application/pdf')
        ->and($kinds->of('s1/library/b.jpg', 100, 'b'))->toBe('image/jpeg')
        ->and(count($storage))->toBe(0);
});

it('waits for storage one second at most, and reads the first bytes only', function (): void {
    $asked = [];
    dfpStorage(function (CommandInterface $command) use (&$asked): Result {
        $asked = $command->toArray();

        return dfpBytes('%PDF-1.7');
    });
    dfpSigned(dfpGet(dfpAddress(dfpAttach(dfpSite()))));

    expect($asked['@http'])->toMatchArray(['connect_timeout' => 1, 'timeout' => 1])
        ->and($asked['@retries'])->toBe(0)
        ->and($asked['Range'])->toBe('bytes=0-15');
});

it('answers like any address with no page once the document or the file cannot be read', function (Closure $change): void {
    dfpStorage();
    $entry = dfpSite();
    $file = dfpAttach($entry);
    dfpSigned(dfpGet(dfpAddress($file, query: '?as=download')));

    app(Tenancy::class)->enter($entry->site_id, fn () => $change($entry, $file));
    $answer = dfpGet(dfpAddress($file, query: '?as=download'))->assertNotFound();

    expect($answer->headers->get('Location'))->toBeNull()
        ->and(str_replace($file->ulid, '', (string) $answer->getContent()))->toBe(str_replace($file->ulid, '', (string) dfpGet('/khong-co-trang')->getContent()));
})->with([
    'a draft' => [fn (Entry $entry) => $entry->update(['status' => 'draft'])],
    'scheduled' => [fn (Entry $entry) => $entry->update(['status' => 'scheduled', 'published_at' => now()->addDay()])],
    'in the Trash' => [fn (Entry $entry) => $entry->delete()],
    'past its end' => [fn (Entry $entry) => $entry->update(['expires_at' => now()->subMinute()])],
    'not published in the language' => [fn (Entry $entry) => $entry->translations()->update(['status' => 'draft'])],
    'no document any more' => [fn (Entry $entry) => LegalDocumentDetail::query()->whereKey($entry->id)->delete()],
    'the file in the Trash' => [fn (Entry $entry, Media $file) => $file->delete()],
    'the file taken off' => [fn (Entry $entry, Media $file) => Mediable::query()->where('media_id', $file->id)->delete()],
    'the file used elsewhere in the post' => [fn (Entry $entry, Media $file) => Mediable::query()->where('media_id', $file->id)->update(['collection' => EntryCoverUsage::COLLECTION])],
    'the section off' => [fn (Entry $entry) => dfpSwitch($entry->site_id, false)],
]);

it('tells the visitor what the document\'s page tells while nobody may open it', function (Closure $change, int $status): void {
    dfpStorage();
    $entry = dfpSite();
    $file = dfpAttach($entry);
    app(Tenancy::class)->enter($entry->site_id, fn () => $change($entry));

    $page = dfpTold(dfpGet('/quyet-dinh/qd-15'), $file);

    expect($page['status'])->toBe($status)
        ->and(dfpTold(dfpGet(dfpAddress($file, query: '?as=download')), $file))->toBe($page);
})->with([
    'the website being set up' => [fn (Entry $entry) => dfpSiteStatus($entry->site_id, 'provisioning'), 503],
    'the website paused' => [fn (Entry $entry) => dfpSiteStatus($entry->site_id, 'paused'), 503],
    'the website suspended' => [fn (Entry $entry) => dfpSiteStatus($entry->site_id, 'suspended'), 503],
    'the website closed' => [fn (Entry $entry) => dfpSiteStatus($entry->site_id, 'archived'), 410],
    'the website under maintenance' => [fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'maintenance'], ['value' => ['on' => true, 'messages' => [], 'reopens_at' => null]]), 503],
    'the document a draft' => [fn (Entry $entry) => $entry->update(['status' => 'draft']), 404],
    'the document scheduled' => [fn (Entry $entry) => $entry->update(['status' => 'scheduled', 'published_at' => now()->addDay()]), 404],
]);

it('asks again about a storage key used for another content', function (): void {
    dfpStorage(dfpBytes('%PDF-1.7'), dfpBytes("\xFF\xD8\xFF\xE0"));
    $kinds = new LegalDocumentFileKind(new Repository(new ArrayStore));

    expect($kinds->of('s1/library/a.pdf', 100, 'one'))->toBe('application/pdf')
        ->and($kinds->of('s1/library/a.pdf', 100, 'one'))->toBe('application/pdf')
        ->and($kinds->of('s1/library/a.pdf', 100, 'two'))->toBe('image/jpeg');
});

it('takes a first part cut short for no answer, not for another kind, and holds it against that file alone', function (string $part): void {
    $storage = dfpStorage(dfpBytes($part), dfpBytes("\xFF\xD8\xFF\xE0"), dfpBytes('%PDF-1.7'));
    $kinds = new LegalDocumentFileKind(new Repository(new ArrayStore));

    expect($kinds->of('s1/library/a.pdf', 100, 'a'))->toBeNull()
        ->and($kinds->of('s1/library/a.pdf', 100, 'a'))->toBeNull()   // not asked again at once
        ->and($kinds->of('s1/library/b.jpg', 100, 'b'))->toBe('image/jpeg');

    $this->travel(LegalDocumentFileKind::SILENT_SECONDS + 1)->seconds();
    expect($kinds->of('s1/library/a.pdf', 100, 'a'))->toBe('application/pdf')
        ->and(count($storage))->toBe(0);
})->with(['empty' => [''], 'two bytes' => ['%P']]);

it('keeps the answer about a whole file shorter than the part read', function (): void {
    $storage = dfpStorage(dfpBytes('abc'));
    $kinds = new LegalDocumentFileKind(new Repository(new ArrayStore));

    expect($kinds->of('s1/library/a.pdf', 3, 'a'))->toBeNull();
    $this->travel(LegalDocumentFileKind::SILENT_SECONDS + 1)->seconds();
    expect($kinds->of('s1/library/a.pdf', 3, 'a'))->toBeNull()
        ->and(count($storage))->toBe(0);
});

it('reads no more than the first part of what storage sends', function (): void {
    $body = Utils::streamFor('%PDF-1.7'.str_repeat('x', 4096));
    dfpStorage(new Result(['Body' => $body]));

    expect((new LegalDocumentFileKind(new Repository(new ArrayStore)))->of('s1/library/a.pdf', 4104, 'a'))->toBe('application/pdf')
        ->and($body->tell())->toBe(16);
});

it('leads to the file under the prefix of a second public language', function (): void {
    dfpStorage();
    $entry = dfpSite();
    $file = dfpAttach($entry);
    app(Tenancy::class)->enter($entry->site_id, function () use ($entry): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        $entry->translations()->create(['locale' => 'en', 'title' => 'Workshop rules', 'slug' => 'workshop-rules', 'status' => 'published']);
        SiteRoute::query()->create(['locale' => 'en', 'path' => '/decisions/workshop-rules', 'entry_id' => $entry->id]);
    });
    $address = '/_file/'.$file->ulid.'/decisions/workshop-rules?as=download';

    expect(dfpSigned(dfpGet('/en'.$address))['response-content-type'])->toBe('application/octet-stream');
    dfpGet($address)->assertNotFound();                                             // no page there in the default language
    // the default language has no prefix: its address leads to the one without it, like every page's
    dfpGet('/vi'.dfpAddress($file, query: '?as=download'))->assertStatus(301)->assertRedirect(strtolower(dfpAddress($file)).'?as=download');
});

it('gives the page\'s frame nothing when the file or the document is gone', function (Closure $change): void {
    dfpStorage();
    $entry = dfpSite();
    $file = dfpAttach($entry);
    app(Tenancy::class)->enter($entry->site_id, fn () => $change($entry, $file));

    $answer = dfpGet(dfpAddress($file, query: '?as=frame'))->assertNoContent();
    expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->headers->get('Location'))->toBeNull();
    dfpGet(dfpAddress($file))->assertNotFound();
})->with([
    'the file in the Trash' => [fn (Entry $entry, Media $file) => $file->delete()],
    'the document a draft' => [fn (Entry $entry) => $entry->update(['status' => 'draft'])],
]);

it('answers a HEAD as it answers a GET, with no body', function (): void {
    dfpStorage(dfpBytes('%PDF-1.7'));
    $entry = dfpSite();
    $file = dfpAttach($entry);
    $head = function (string $path): TestResponse {
        dfpFresh();

        return $this->call('HEAD', 'http://mau.platform.test'.$path);
    };
    // when it was signed, and so the signature, may differ by a second
    $link = static fn (TestResponse $response): array => ['file' => parse_url((string) $response->headers->get('Location'), PHP_URL_PATH)]
        + array_diff_key(dfpSigned($response), ['X-Amz-Date' => 1, 'X-Amz-Expires' => 1, 'X-Amz-Signature' => 1]);

    $answer = $head(dfpAddress($file));
    expect($link($answer))->toBe($link(dfpGet(dfpAddress($file))))
        ->and($answer->getContent())->toBe('')
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store');

    app(Tenancy::class)->enter($entry->site_id, fn () => $entry->update(['status' => 'draft']));
    foreach (['/quyet-dinh/qd-15', dfpAddress($file)] as $path) {
        expect($head($path)->assertNotFound()->getContent())->toBe('');
    }
});

it('answers at the document\'s address of today only: a redirect of the page leads to no file', function (): void {
    dfpStorage();
    $entry = dfpSite();
    $file = dfpAttach($entry);
    $enter = fn (Closure $do): mixed => app(Tenancy::class)->enter($entry->site_id, $do);
    $gone = function (string $path) use ($file): void {
        expect(dfpGet('/_file/'.$file->ulid.$path.'?as=download')->assertNotFound()->headers->get('Location'))->toBeNull();
    };

    // the document moved: its page sends the visitor on, its file is at the new address
    $now = $enter(fn (): string => app(RouteSync::class)->sync($entry->fresh(), 'vi', 'qd-15-moi'));
    dfpGet('/quyet-dinh/qd-15')->assertStatus(301)->assertRedirect($now);
    $gone('/quyet-dinh/qd-15');
    dfpSigned(dfpGet('/_file/'.$file->ulid.$now.'?as=download'));

    // a rule on the address in use waits until the document is withdrawn, for the page and the file alike
    $enter(fn () => Redirect::query()->create(['locale' => 'vi', 'from_path' => $now, 'to_path' => '/tin-tuc', 'status_code' => 302, 'source' => Redirect::SOURCE_MANUAL]));
    dfpGet($now)->assertOk();
    dfpSigned(dfpGet('/_file/'.$file->ulid.$now.'?as=download'));
    $enter(fn () => $entry->fresh()?->update(['status' => 'draft']));
    dfpGet($now)->assertStatus(302)->assertRedirect('/tin-tuc');
    $gone($now);
});

it('gives a signed-in member the files a visitor gets, and none of a draft', function (): void {
    dfpStorage();
    $entry = dfpSite();
    $file = dfpAttach($entry);
    $this->artisan('rbac:sync')->assertSuccessful();
    $member = blockLibraryUser($entry->site_id, 'dfp-editor', ['entries.view', 'entries.edit.any']);
    $as = function (string $path) use ($member): TestResponse {
        dfpFresh();

        return $this->actingAs($member)->withCookie((string) config('session.cookie'), 'member')->get('http://mau.platform.test'.$path);
    };

    $answer = $as(dfpAddress($file, query: '?as=download'));
    expect(dfpSigned($answer)['response-content-disposition'])->toStartWith('attachment;')
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store');

    app(Tenancy::class)->enter($entry->site_id, fn () => $entry->update(['status' => 'draft']));

    // the page takes a member to the admin's preview, which names the files without an address
    expect((string) $as('/quyet-dinh/qd-15')->assertStatus(302)->headers->get('Location'))->toContain('/'.$entry->ulid.'/preview');
    expect($as(dfpAddress($file, query: '?as=download'))->assertNotFound()->headers->get('Location'))->toBeNull();
});

it('keeps each website to its own files', function (): void {
    dfpStorage();
    $ours = dfpAttach(dfpSite());
    $theirs = dfpAttach(dfpSite('khac.platform.test', 'qd-99'));

    dfpSigned(dfpGet(dfpAddress($theirs, 'qd-99', '?as=download'), 'khac.platform.test'));
    dfpGet(dfpAddress($theirs, 'qd-99', '?as=download'))->assertNotFound();
    dfpGet(dfpAddress($theirs, 'qd-15', '?as=download'))->assertNotFound();
    dfpGet(dfpAddress($ours, 'qd-99', '?as=download'), 'khac.platform.test')->assertNotFound();
});

it('answers no file of another document, and no language the website does not show', function (): void {
    dfpStorage();
    $entry = dfpSite();
    $file = dfpAttach($entry);
    app(Tenancy::class)->enter($entry->site_id, function () use ($entry): void {
        $other = StorefrontCards::post($entry->primaryCategory(), 'Văn bản khác', 'qd-16');
        LegalDocumentDetail::query()->create(['entry_id' => $other->id, 'doc_number' => '16', 'issued_on' => '2026-01-02', 'issuer' => 'Giám đốc', 'validity' => LegalDocumentValidity::InForce]);
    });

    dfpGet(dfpAddress($file, 'qd-16', '?as=download'))->assertNotFound();
    dfpGet('/fr'.dfpAddress($file, query: '?as=download'))->assertNotFound();
});

it('limits the files one visitor opens in a minute', function (): void {
    dfpStorage();
    $file = dfpAttach(dfpSite());
    for ($i = 0; $i < LegalDocumentFileController::MAX_PER_MINUTE; $i++) {
        dfpGet(dfpAddress($file, query: '?as=download'))->assertRedirect();
    }

    $answer = dfpGet(dfpAddress($file, query: '?as=download'))->assertStatus(429);
    expect((int) $answer->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store');
    dfpGet(dfpAddress($file))->assertStatus(429);

    // the page's own frame stays blank instead of showing that sentence
    $frame = dfpGet(dfpAddress($file, query: '?as=frame'))->assertNoContent();
    expect((string) $frame->headers->get('Cache-Control'))->toContain('no-store')
        ->and($frame->headers->get('X-Robots-Tag'))->toBe('noindex')
        ->and($frame->headers->get('Retry-After'))->toBeNull();
});

it('draws a scanned document as a picture of known size, with no frame', function (): void {
    dfpStorage();
    dfpAttach(dfpSite(), 'ban-quet.png', 'image/png', width: 1240, height: 1754);

    $page = dfpGet('/quyet-dinh/qd-15')->assertOk();

    expect((string) $page->getContent())->toMatch('/<img class="sf-legal__scan"[^>]*width="1240" height="1754" alt="[^"]+/')->not->toContain('<iframe')
        ->and(dfpFrameHosts($page))->not->toContain("'self'");
});

it('tells once what the link to the file opens: to a screen reader that it is a new tab, in Markdown one name', function (): void {
    dfpStorage();
    $file = dfpAttach(dfpSite());
    $words = '<span class="sr-only"> '.__('storefront.new_tab', [], 'vi').'</span></a>';

    expect((string) dfpGet('/quyet-dinh/qd-15')->assertOk()->getContent())
        ->toMatch('~<a [^>]*href="'.preg_quote(dfpAddress($file), '~').'" target="_blank"(?:(?!</a>).)*'.preg_quote($words, '~').'~s')
        ->and((string) dfpGet('/quyet-dinh/qd-15?format=markdown')->assertOk()->getContent())
        ->toContain('[Xem tệp PDF (1,2 MB)](http://mau.platform.test'.dfpAddress($file).')')->not->toContain('Toàn màn hình')->not->toContain(__('storefront.new_tab', [], 'vi'));
});

it('names the files in the page\'s structured data by the website\'s own address, and lists them nowhere else', function (): void {
    dfpStorage();
    $file = dfpAttach(dfpSite());

    preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', (string) dfpGet('/quyet-dinh/qd-15')->getContent(), $match);
    $page = collect(json_decode($match[1], true)['@graph'])->firstWhere('@type', 'WebPage');

    expect($page['associatedMedia'])->toBe([['@type' => 'MediaObject', 'name' => 'noi-quy.pdf', 'contentUrl' => 'http://mau.platform.test'.dfpAddress($file), 'encodingFormat' => 'application/pdf', 'contentSize' => '1,2 MB']])
        ->and((string) dfpGet('/sitemap.xml')->assertOk()->getContent())->not->toContain('/_file/');
});

it('reads the files of a document in one query, and none for the list', function (): void {
    dfpStorage();
    $entry = dfpSite();
    foreach (range(1, 5) as $n) {
        dfpAttach($entry, 'tep-'.$n.'.pdf');
    }
    $reads = function (string $path): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        dfpGet($path)->assertOk();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return count(array_filter($log, static fn (array $query): bool => in_array(LegalDocumentFiles::COLLECTION, $query['bindings'], true)));
    };

    expect($reads('/quyet-dinh/qd-15'))->toBe(1)->and($reads('/quyet-dinh'))->toBe(0)->and($reads('/van-ban'))->toBe(0);
});
