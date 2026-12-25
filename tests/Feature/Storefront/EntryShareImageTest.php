<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Support\EntryShareImage;
use App\Modules\Media\Models\Media;
use App\Modules\Tenancy\Actions\ChangeDefaultSiteLocale;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale as SiteLocaleRow;
use App\Modules\Tenancy\Models\SiteProfile;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\StorefrontCards;

/*
 * The share picture an editor picks for a post (entry_translations.og_image_id) is the og:image of that
 * page; the editor sets it on the default language for every language, so another language without its
 * own takes the default language's (its own still wins), else the one another version holds (the language
 * that was the default most recently, then the earliest version). Without one the cover stands in, then the site's
 * brand share image. A picked file in the Trash (or another website's) is ignored. It rides the read of
 * the translations, so the page costs no extra query.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
});

/** @return array{site: int, post: int} a post with a cover and a site brand share image */
function shareSite(bool $withCover = true): array
{
    $siteId = StorefrontCards::site();
    $post = app(Tenancy::class)->enter($siteId, function () use ($withCover): int {
        $brand = StorefrontCards::media('marca-chia-se', 2400, 1260);
        SiteProfile::query()->firstOrFail()->update(['og_image_media_id' => $brand->id]);

        return StorefrontCards::post(StorefrontCards::news(), 'Bài chia sẻ', 'bai-chia-se', null, cover: $withCover ? StorefrontCards::media('anh-bia') : null)->id;
    });

    return ['site' => $siteId, 'post' => $post];
}

function pickShare(int $siteId, int $postId, int $mediaId): void
{
    app(Tenancy::class)->enter($siteId, fn () => DB::table('entry_translations')->where('entry_id', $postId)->update(['og_image_id' => $mediaId]));
}

function shareHead(): string
{
    return (string) test()->get('http://mau.platform.test/tin-tuc/bai-chia-se')->assertOk()->getContent();
}

/** The same pairing the database's same-site key refuses, planted with the key checks switched off (privileged role only). */
function pickShareUnchecked(int $postId, int $mediaId): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($postId, $mediaId): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('entry_translations')->where('entry_id', $postId)->update(['og_image_id' => $mediaId]);
    });
}

it('uses the share image picked for the language as og:image, in the article data and the sitemap', function (): void {
    ['site' => $site, 'post' => $post] = shareSite();
    $picked = app(Tenancy::class)->enter($site, fn (): Media => StorefrontCards::media('anh-chon-rieng', 1600, 900));
    pickShare($site, $post, $picked->id);

    $html = shareHead();
    expect($html)->toMatch('/property="og:image" content="[^"]*anh-chon-rieng[^"]*w=1280/')
        ->and($html)->not->toMatch('/property="og:image" content="[^"]*anh-bia/')
        ->and($html)->toMatch('/"image":[^}]*anh-chon-rieng/');
    expect((string) test()->get('http://mau.platform.test/sitemap.xml')->getContent())->toContain('anh-chon-rieng');
});

it('leaves the sitemap lastmod alone when only the share image changes', function (): void {
    ['site' => $site, 'post' => $post] = shareSite();
    app(Tenancy::class)->enter($site, function () use ($post): void {
        DB::table('entry_translations')->where('entry_id', $post)->update(['content_changed_at' => '2026-01-02 03:04:05+00', 'updated_at' => '2026-01-02 03:04:05+00']);
        DB::table('routes')->where('entry_id', $post)->update(['updated_at' => '2026-01-02 03:04:05+00']);
        DB::table('entries')->where('id', $post)->update(['published_at' => '2026-01-01 00:00:00+00']);
    });
    $lastmod = fn (): CarbonImmutable => CarbonImmutable::parse(preg_match('#/tin-tuc/bai-chia-se</loc><lastmod>([^<]+)</lastmod>#', (string) test()->get('http://mau.platform.test/sitemap.xml')->getContent(), $m) === 1 ? $m[1] : throw new RuntimeException('post missing from the sitemap'));
    expect($lastmod()->toDateString())->toBe('2026-01-02');

    $picked = app(Tenancy::class)->enter($site, fn (): Media => StorefrontCards::media('anh-chon-rieng', 1600, 900));
    app(Tenancy::class)->enter($site, fn () => EntryTranslation::query()->where('entry_id', $post)->firstOrFail()->update(['og_image_id' => $picked->id]));

    expect($lastmod()->toDateString())->toBe('2026-01-02');
});

it('falls back to the cover without a picked share image', function (): void {
    shareSite();

    expect(shareHead())->toMatch('/property="og:image" content="[^"]*anh-bia[^"]*w=1280/');
    expect((string) test()->get('http://mau.platform.test/sitemap.xml')->getContent())->toContain('anh-bia');
});

it('falls back to the site brand image with neither a share image nor a cover', function (): void {
    shareSite(withCover: false);

    expect(shareHead())->toMatch('/property="og:image" content="[^"]*marca-chia-se/');
});

it('ignores a picked share image of another website', function (): void {
    ['site' => $site, 'post' => $post] = shareSite();
    $other = StorefrontCards::site('Xưởng Khác', 'khac.platform.test');
    $foreign = app(Tenancy::class)->enter($other, fn (): Media => StorefrontCards::media('anh-nguoi-khac', 1600, 900));

    // the same-site key (entry_translations_og_image_id_same_site_foreign) refuses the pairing outright
    expect(fn () => pickShare($site, $post, $foreign->id))->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('23503'));

    // with the key checks off the pairing exists: the page and the sitemap must still never draw it (site_id match)
    try {
        pickShareUnchecked($post, $foreign->id);
        expect(DB::connection('pgsql_admin')->table('entry_translations')->where('entry_id', $post)->value('og_image_id'))->toBe($foreign->id);

        expect(shareHead())->not->toContain('anh-nguoi-khac')->toMatch('/property="og:image" content="[^"]*anh-bia/');
        expect((string) test()->get('http://mau.platform.test/sitemap.xml')->getContent())->not->toContain('anh-nguoi-khac')->toContain('anh-bia');
    } finally {
        // the planted pairing breaks the key: leave the shared database valid even when an expectation above fails
        DB::connection('pgsql_admin')->table('entry_translations')->where('entry_id', $post)->update(['og_image_id' => null]);
    }
});

it('matches the share image to the page by website in the lookup itself, not only by the scope and row security around it', function (): void {
    ['site' => $site, 'post' => $post] = shareSite();
    $other = StorefrontCards::site('Xưởng Khác', 'khac.platform.test');
    $foreign = app(Tenancy::class)->enter($other, fn (): Media => StorefrontCards::media('anh-nguoi-khac', 1600, 900));
    $own = app(Tenancy::class)->enter($site, fn (): Media => StorefrontCards::media('anh-cua-minh', 1600, 900));

    // read as the privileged role with every scope off: only the lookup's own site_id match is left to decide
    $read = fn (): ?string => EntryTranslation::on('pgsql_admin')->withoutGlobalScopes()->where('entry_id', $post)
        ->addSelect(['entry_translations.id', EntryShareImage::KEY => EntryShareImage::keySubquery()->withoutGlobalScopes()])
        ->firstOrFail()->getAttribute(EntryShareImage::KEY);

    try {
        pickShareUnchecked($post, $foreign->id);
        expect($read())->toBeNull();
    } finally {
        pickShareUnchecked($post, $own->id);
    }
    expect($read())->toBe($own->storage_key);
});

it('ignores a picked share image that is in the Trash', function (): void {
    ['site' => $site, 'post' => $post] = shareSite();
    $trashed = app(Tenancy::class)->enter($site, function (): Media {
        $media = StorefrontCards::media('anh-da-bo', 1600, 900);
        $media->delete();

        return $media;
    });
    pickShare($site, $post, $trashed->id);

    expect(shareHead())->not->toContain('anh-da-bo')->toMatch('/property="og:image" content="[^"]*anh-bia/');
    expect((string) test()->get('http://mau.platform.test/sitemap.xml')->getContent())->not->toContain('anh-da-bo')->toContain('anh-bia');
});

it('connects to the media host only when the post draws a cover from it', function (): void {
    ['site' => $site, 'post' => $post] = shareSite(withCover: false);
    $picked = app(Tenancy::class)->enter($site, fn (): Media => StorefrontCards::media('anh-chon-rieng', 1600, 900));
    pickShare($site, $post, $picked->id);
    expect(shareHead())->toContain('anh-chon-rieng')->not->toContain('rel="preconnect"');

    app(Tenancy::class)->enter($site, fn () => DB::table('entries')->where('id', $post)->update(['cover_media_id' => StorefrontCards::media('anh-bia')->id]));
    expect(shareHead())->toContain('<link rel="preconnect" href="https://files.test">');
});

it('costs no more queries with a share image picked than without', function (): void {
    ['site' => $site, 'post' => $post] = shareSite();
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    $queries = function () use (&$count): int {
        $count = 0;
        shareHead();

        return $count;
    };
    $queries(); // warm caches
    $without = $queries();
    $picked = app(Tenancy::class)->enter($site, fn (): Media => StorefrontCards::media('anh-chon-rieng', 1600, 900));
    pickShare($site, $post, $picked->id);
    $queries();
    $with = $queries();

    expect($without)->toBe(17)->and($with)->toBe(17);
});

/** The post in English too (a public language), at /en/tin-tuc/share-post. */
function shareInEnglish(int $siteId, int $postId): void
{
    app(Tenancy::class)->enter($siteId, function () use ($postId): void {
        SiteLocaleRow::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        EntryTranslation::query()->create(['entry_id' => $postId, 'locale' => 'en', 'title' => 'Share post', 'slug' => 'share-post', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'en', 'path' => '/tin-tuc/share-post', 'entry_id' => $postId]);
    });
}

function pickShareIn(int $siteId, int $postId, string $locale, ?int $mediaId): void
{
    app(Tenancy::class)->enter($siteId, fn () => DB::table('entry_translations')->where('entry_id', $postId)->where('locale', $locale)->update(['og_image_id' => $mediaId]));
}

/** The image the sitemap lists for one address, or null. */
function sitemapImageFor(string $loc): ?string
{
    $xml = (string) test()->get('http://mau.platform.test/sitemap.xml')->assertOk()->getContent();

    return preg_match('#<loc>'.preg_quote($loc, '#').'</loc>(?:(?!</url>).)*?<image:loc>([^<]+)</image:loc>#s', $xml, $m) === 1 ? $m[1] : null;
}

it('shows the default language\'s share image in another language without its own, and a language\'s own wins', function (): void {
    ['site' => $site, 'post' => $post] = shareSite();
    shareInEnglish($site, $post);
    [$shared, $own] = app(Tenancy::class)->enter($site, fn (): array => [StorefrontCards::media('anh-dung-chung', 1600, 900), StorefrontCards::media('anh-tieng-anh', 1600, 900)]);
    pickShareIn($site, $post, 'vi', $shared->id);

    $english = fn (): string => (string) test()->get('http://mau.platform.test/en/tin-tuc/share-post')->assertOk()->getContent();
    expect($english())->toMatch('/property="og:image" content="[^"]*anh-dung-chung[^"]*w=1280/')
        ->not->toMatch('/property="og:image" content="[^"]*anh-bia/');
    expect(sitemapImageFor('http://mau.platform.test/en/tin-tuc/share-post'))->toContain('anh-dung-chung');

    pickShareIn($site, $post, 'en', $own->id);
    expect($english())->toMatch('/property="og:image" content="[^"]*anh-tieng-anh[^"]*w=1280/');
    expect(shareHead())->toMatch('/property="og:image" content="[^"]*anh-dung-chung/');
    expect(sitemapImageFor('http://mau.platform.test/en/tin-tuc/share-post'))->toContain('anh-tieng-anh')
        ->and(sitemapImageFor('http://mau.platform.test/tin-tuc/bai-chia-se'))->toContain('anh-dung-chung');
});

it('falls back to the cover in another language when the default language\'s share image is in the Trash', function (): void {
    ['site' => $site, 'post' => $post] = shareSite();
    shareInEnglish($site, $post);
    $trashed = app(Tenancy::class)->enter($site, function (): Media {
        $media = StorefrontCards::media('anh-da-bo', 1600, 900);
        $media->delete();

        return $media;
    });
    pickShareIn($site, $post, 'vi', $trashed->id);

    expect((string) test()->get('http://mau.platform.test/en/tin-tuc/share-post')->assertOk()->getContent())
        ->not->toContain('anh-da-bo')->toMatch('/property="og:image" content="[^"]*anh-bia/');
    expect(sitemapImageFor('http://mau.platform.test/en/tin-tuc/share-post'))->toContain('anh-bia');
});

it('reads the default language\'s share image for a translation read without the subselect, in one query', function (): void {
    ['site' => $site, 'post' => $post] = shareSite();
    shareInEnglish($site, $post);
    $shared = app(Tenancy::class)->enter($site, fn (): Media => StorefrontCards::media('anh-dung-chung', 1600, 900));
    pickShareIn($site, $post, 'vi', $shared->id);

    app(Tenancy::class)->enter($site, function () use ($post, $shared): void {
        $english = EntryTranslation::query()->where('entry_id', $post)->where('locale', 'en')->firstOrFail();
        $vietnamese = EntryTranslation::query()->where('entry_id', $post)->where('locale', 'vi')->firstOrFail();
        app(SiteLocale::class)->default();   // the site's languages are read once per request, before any page
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        expect(EntryShareImage::key($english))->toBe($shared->storage_key)
            ->and(EntryShareImage::key($vietnamese))->toBe($shared->storage_key)
            ->and($count)->toBe(2);
    });
});

/** A further public language of the post, at /{locale}/tin-tuc/share-{locale} while it is not the default. */
function shareInLanguage(int $siteId, int $postId, string $locale): void
{
    app(Tenancy::class)->enter($siteId, function () use ($postId, $locale): void {
        SiteLocaleRow::query()->create(['locale' => $locale, 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        EntryTranslation::query()->create(['entry_id' => $postId, 'locale' => $locale, 'title' => 'Share '.$locale, 'slug' => 'share-'.$locale, 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => $locale, 'path' => '/tin-tuc/share-'.$locale, 'entry_id' => $postId]);
    });
}

function shareDefaultTo(int $siteId, string $locale): void
{
    app(Tenancy::class)->enter($siteId, fn () => app(ChangeDefaultSiteLocale::class)->handle($locale));
}

function shareOgOf(string $url): string
{
    $html = (string) test()->get($url)->assertOk()->getContent();

    return preg_match('/property="og:image" content="([^"]*)"/', $html, $m) === 1 ? $m[1] : '';
}

it('keeps the share image in every language after the default language changes, on the page and in the sitemap', function (): void {
    ['site' => $site, 'post' => $post] = shareSite();
    shareInEnglish($site, $post);
    $shared = app(Tenancy::class)->enter($site, fn (): Media => StorefrontCards::media('anh-dung-chung', 1600, 900));
    pickShareIn($site, $post, 'vi', $shared->id);
    shareDefaultTo($site, 'en');

    foreach (['http://mau.platform.test/tin-tuc/share-post', 'http://mau.platform.test/vi/tin-tuc/bai-chia-se'] as $url) {
        expect(shareOgOf($url))->toContain('anh-dung-chung')
            ->and(sitemapImageFor($url))->toContain('anh-dung-chung');
    }
});

it('takes the picture of the language that was the default most recently, else of the earliest version', function (): void {
    ['site' => $site, 'post' => $post] = shareSite();
    shareInLanguage($site, $post, 'en');
    shareInLanguage($site, $post, 'fr');
    [$first, $later] = app(Tenancy::class)->enter($site, fn (): array => [StorefrontCards::media('anh-ban-dau', 1600, 900), StorefrontCards::media('anh-ban-sau', 1600, 900)]);
    pickShareIn($site, $post, 'vi', $first->id);
    pickShareIn($site, $post, 'fr', $later->id);

    // English holds none and is not the default; the default (vi) holds one
    expect(shareOgOf('http://mau.platform.test/en/tin-tuc/share-en'))->toContain('anh-ban-dau');

    // vi → fr → en: French stepped down last
    shareDefaultTo($site, 'fr');
    shareDefaultTo($site, 'en');
    expect(shareOgOf('http://mau.platform.test/tin-tuc/share-en'))->toContain('anh-ban-sau')
        ->and(sitemapImageFor('http://mau.platform.test/tin-tuc/share-en'))->toContain('anh-ban-sau');
    app(Tenancy::class)->enter($site, function () use ($post, $later): void {
        $english = Entry::query()->findOrFail($post);
        expect(EntryShareImage::inheritedId($english, 'en'))->toBe($later->id);
    });

    // with no record of former defaults: the earliest version that holds one
    app(Tenancy::class)->enter($site, fn () => DB::table('site_settings')->where('group_name', 'locales')->where('key', 'former_defaults')->delete());
    expect(shareOgOf('http://mau.platform.test/tin-tuc/share-en'))->toContain('anh-ban-dau')
        ->and(sitemapImageFor('http://mau.platform.test/tin-tuc/share-en'))->toContain('anh-ban-dau');
});

it('costs no more queries when the picture comes from a former default language', function (): void {
    ['site' => $site, 'post' => $post] = shareSite();
    shareInEnglish($site, $post);
    shareDefaultTo($site, 'en');
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    $queries = function () use (&$count): int {
        $count = 0;
        test()->get('http://mau.platform.test/tin-tuc/share-post')->assertOk();

        return $count;
    };
    $queries();
    $without = $queries();
    $picked = app(Tenancy::class)->enter($site, fn (): Media => StorefrontCards::media('anh-chon-rieng', 1600, 900));
    pickShareIn($site, $post, 'vi', $picked->id);
    $queries();

    expect($queries())->toBe($without);
});

it('takes the earliest version\'s picture when the record of former defaults holds no list', function (): void {
    ['site' => $site, 'post' => $post] = shareSite();
    shareInEnglish($site, $post);
    $shared = app(Tenancy::class)->enter($site, fn (): Media => StorefrontCards::media('anh-dung-chung', 1600, 900));
    pickShareIn($site, $post, 'vi', $shared->id);
    shareDefaultTo($site, 'en');
    app(Tenancy::class)->enter($site, fn () => DB::table('site_settings')->where('group_name', 'locales')->where('key', 'former_defaults')->update(['value' => json_encode(['codes' => 'vi'])]));

    expect(shareOgOf('http://mau.platform.test/tin-tuc/share-post'))->toContain('anh-dung-chung')
        ->and(sitemapImageFor('http://mau.platform.test/tin-tuc/share-post'))->toContain('anh-dung-chung');
});
