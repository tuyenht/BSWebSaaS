<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Carbon\CarbonImmutable;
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
function dlpPlan(int $siteId, bool $given): void
{
    config(['tenancy.writes_by_plan' => true]);
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => $siteId, 'feature_key' => 'sections.documents', 'value' => $given ? 'true' : 'false', 'created_at' => now(), 'updated_at' => now()]],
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
    'its file in the Trash' => [fn (Entry $entry) => Media::query()->where('ulid', dlpFile($entry))->sole()->delete()],
    'the section left by the plan' => [fn (Entry $entry) => dlpPlan($entry->site_id, false)],
    'the section gone' => [fn () => ContentSection::query()->where('key', DocumentLibrary::KEY)->delete()],
    'filed outside both sections' => [fn (Entry $entry) => $entry->assignCategories([StorefrontCards::category('Tin tức', 'tin-tuc')->id])],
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
