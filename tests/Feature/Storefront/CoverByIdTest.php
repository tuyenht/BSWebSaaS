<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryTags;
use App\Modules\Media\Models\Media;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\StorefrontCards;

/*
 * A post's cover is the row entries.cover_media_id names. meta.image_url holds only a glyph name or an
 * outside address, and is read only when no row is named. A storage key left there is not read by any
 * page: the news list, the grid blocks (the job tabs too), a tag's list, the search page, the post
 * itself (its cover, og:image and related posts), the sitemap and the search suggestions all draw the
 * post as one with no cover. A cover whose id names no live file of the website (in the Trash, another
 * website's) draws as no cover at all: no picture on the card, the brand share image in the head.
 */

/** Every page that draws a post's cover: cards, grid blocks, a tag's list, the search page, the post, the sitemap, the suggestions. */
const COVER_PATHS = ['/tin-tuc', '/khoi', '/the/cnc', '/tim-kiem?q=bai', '/tin-tuc/bai-2', '/sitemap.xml', '/tim-kiem/goi-y?q=bai'];

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
});

/**
 * A website with $rows news posts on the cards layout, each with its own photo, a post
 * drawing a glyph, a post with an outside picture, and a page of grid blocks over the news.
 *
 * @return array{site: int, posts: list<int>}
 */
function coverSite(int $rows = 4): array
{
    $siteId = StorefrontCards::site();
    $posts = app(Tenancy::class)->enter($siteId, function () use ($rows): array {
        $news = StorefrontCards::news();
        $news->update(['list_template' => 'grid-news']);
        // two sub-categories, so a grid block with tabs draws one tab each
        $groups = [StorefrontCards::category('Tin máy', 'tin-may', $news, routed: false), StorefrontCards::category('Tin xưởng', 'tin-xuong', $news, position: 1, routed: false)];
        $at = CarbonImmutable::parse('2026-10-01 08:00', 'UTC');
        $posts = [];
        foreach (range(1, $rows) as $n) {
            $photo = StorefrontCards::media("anh-bai-{$n}", 900 + $n * 100, 600);
            $post = StorefrontCards::post($news, "Bài {$n}", "bai-{$n}", $at->addHours($n), [], 'Tóm tắt.', cover: $photo);
            $post->assignCategories([$news->id, $groups[($n - 1) % 2]->id]);
            app(EntryTags::class)->assign($post, 'vi', ['CNC']);
            $posts[] = $post->id;
        }
        StorefrontCards::post($news, 'Bài hình vẽ', 'bai-hinh-ve', $at, ['image_url' => 'shield'], 'Tóm tắt.');
        StorefrontCards::post($news, 'Bài ảnh ngoài', 'bai-anh-ngoai', $at->subHour(), ['image_url' => 'https://cdn.example.test/a/ngoai.jpg'], 'Tóm tắt.');
        StorefrontCards::page('/khoi', 'Các khối', [
            ['type' => 'entry_grid', 'props' => ['heading' => 'Mặc định', 'taxonomy_slug' => 'tin-tuc', 'limit' => 12]],
            ['type' => 'entry_grid', 'props' => ['heading' => 'Thẻ tin', 'taxonomy_slug' => 'tin-tuc', 'variant' => 'news-cards', 'limit' => 12]],
            ['type' => 'entry_grid', 'props' => ['heading' => 'Dự án', 'taxonomy_slug' => 'tin-tuc', 'variant' => 'list', 'limit' => 12]],
            ['type' => 'entry_grid', 'props' => ['heading' => 'Việc làm', 'taxonomy_slug' => 'tin-tuc', 'variant' => 'job', 'limit' => 12]],
            ['type' => 'entry_grid', 'props' => ['heading' => 'Theo nhóm', 'taxonomy_slug' => 'tin-tuc', 'variant' => 'news-cards', 'tabs' => 'auto', 'limit' => 12]],
        ]);

        return $posts;
    });

    return ['site' => $siteId, 'posts' => $posts];
}

/**
 * Gives these posts no row and this meta.image_url (null = none), past the model: no content date
 * moves, so only the cover differs. "key" is the storage key of the photo the post had.
 *
 * @param  list<int>  $postIds
 */
function coverInMeta(int $siteId, array $postIds, ?string $value): void
{
    app(Tenancy::class)->enter($siteId, function () use ($postIds, $value): void {
        foreach ($postIds as $id) {
            $entry = Entry::query()->findOrFail($id);
            $key = Media::query()->whereKey($entry->cover_media_id)->value('storage_key');
            $meta = $entry->meta;
            unset($meta['image_url']);
            if ($value !== null) {
                $meta['image_url'] = $value === 'key' ? $key : $value;
            }
            DB::table('entries')->where('id', $id)->update(['cover_media_id' => null, 'meta' => json_encode($meta)]);
        }
    });
}

/** @return array<string, string> each page of the website as a visitor gets it */
function coverPages(): array
{
    $pages = [];
    foreach (COVER_PATHS as $path) {
        // the suggestions are JSON, whose slashes are escaped
        $pages[$path] = str_replace('\/', '/', (string) test()->get('http://mau.platform.test'.$path)->assertOk()->getContent());
    }

    return $pages;
}

// This file used to prove that an old storage key in meta draws the same page as the row. Readers no
// longer read a key, so it now proves the opposite: a key draws exactly what "no cover" draws.
it('draws no cover for a storage key left in meta: every page is byte for byte that of a post with none', function (): void {
    ['site' => $site, 'posts' => $posts] = coverSite();
    $byRow = coverPages();

    // the photos are really drawn first (a page with no cover anywhere would also compare equal)
    $key = app(Tenancy::class)->enter($site, fn (): string => Media::query()->where('slug', 'anh-bai-2')->value('storage_key'));
    $code = pathinfo($key, PATHINFO_FILENAME);
    foreach ($byRow as $html) {
        expect($html)->toContain($code);
    }
    expect($byRow['/tin-tuc/bai-2'])->toContain('property="og:image"')
        // the job look and the tabs are drawn, not left out for want of posts
        ->and($byRow['/khoi'])->toContain('sf-cards--job')->toContain('Tin máy')->toContain('Tin xưởng');

    coverInMeta($site, [$posts[0], $posts[1]], 'key');
    $byKey = coverPages();
    app(Tenancy::class)->enter($site, fn () => DB::table('entries')->where('id', $posts[0])->update(['meta' => '{}']));
    app(Tenancy::class)->enter($site, fn () => DB::table('entries')->where('id', $posts[1])->update(['meta' => '{}']));
    $none = coverPages();

    foreach ($none as $path => $html) {
        expect($byKey[$path])->toBe($html, "a storage key in meta drew something on {$path}")
            ->and($byKey[$path])->not->toContain($code)
            // the cover named by its row beside it is untouched
            ->and($byKey[$path])->toContain($path === '/tin-tuc/bai-2' ? 'Bài 2' : 'anh-bai-3');
    }
});

it('draws a glyph and an outside picture from meta on every page, beside or without covers named by row', function (): void {
    ['site' => $site, 'posts' => $posts] = coverSite();
    coverInMeta($site, [$posts[1]], 'https://cdn.example.test/a/rieng.jpg');
    $outside = coverPages();

    foreach ($outside as $path => $html) {
        // named as it is, never hung under the media host
        expect(str_contains($html, 'https://cdn.example.test/a/rieng.jpg'))->toBeTrue("the outside picture is missing on {$path}")
            ->and($html)->not->toContain('/https://cdn.example.test');
    }
    expect($outside['/tin-tuc/bai-2'])->toContain('property="og:image" content="https://cdn.example.test/a/rieng.jpg"');

    coverInMeta($site, [$posts[1]], null);
    $none = coverPages();
    coverInMeta($site, [$posts[1]], 'shield');
    $glyph = coverPages();

    // the glyph is drawn where an icon is drawn, and is no picture anywhere: no address, no share image
    expect($glyph['/khoi'])->not->toBe($none['/khoi'])
        ->and($glyph['/sitemap.xml'])->toBe($none['/sitemap.xml']);
    foreach ($glyph as $path => $html) {
        expect(preg_match('~/shield["?]~', $html))->toBe(0, "the glyph became an address on {$path}");
    }
});

it('draws a cover whose id names a trashed file or another website’s as no cover at all', function (string $case): void {
    ['site' => $site, 'posts' => $posts] = coverSite(3);
    $other = $case === 'another website’s file' ? StorefrontCards::site('Xưởng Khác', 'khac.platform.test') : $site;
    $file = app(Tenancy::class)->enter($other, function () use ($case): Media {
        $media = StorefrontCards::media('anh-ngoai-cuoc', 1600, 900);
        if ($case === 'a file in the Trash') {
            $media->delete();
        }

        return $media;
    });
    // the reference: the post has no cover in any shape
    coverInMeta($site, [$posts[1]], null);
    $none = coverPages();

    $write = fn () => DB::table('entries')->where('id', $posts[1])->update(['cover_media_id' => $file->id]);
    if ($case === 'another website’s file') {
        // the same-site key refuses the id outright, so nothing can draw it
        app(Tenancy::class)->enter($site, fn () => expect(fn () => DB::transaction($write))
            ->toThrow(QueryException::class, 'entries_cover_media_id_same_site_foreign'));
    } else {
        app(Tenancy::class)->enter($site, $write);
    }
    $pages = coverPages();

    foreach ($none as $path => $html) {
        expect($pages[$path])->toBe($html, "{$case} drew a picture on {$path}")
            ->and($pages[$path])->not->toContain('anh-ngoai-cuoc');
    }
})->with(['a file in the Trash', 'another website’s file']);

it('draws no cover when the id names a trashed file, even with the old key of a live photo still in meta', function (): void {
    ['site' => $site, 'posts' => $posts] = coverSite(3);
    $trashed = app(Tenancy::class)->enter($site, function (): Media {
        $media = StorefrontCards::media('anh-da-xoa', 1600, 900);
        $media->delete();

        return $media;
    });
    $key = app(Tenancy::class)->enter($site, fn (): string => Media::query()->where('slug', 'anh-bai-2')->value('storage_key'));
    $photo = pathinfo($key, PATHINFO_FILENAME);
    $withPhoto = coverPages();
    // the reference: the post has no cover in any shape
    coverInMeta($site, [$posts[1]], null);
    $none = coverPages();

    // the trashed id beside the old key of the live photo
    app(Tenancy::class)->enter($site, fn () => DB::table('entries')->where('id', $posts[1])->update(['cover_media_id' => $trashed->id, 'meta' => json_encode(['image_url' => $key])]));
    $pages = coverPages();

    foreach (['/tin-tuc', '/tin-tuc/bai-2', '/sitemap.xml', '/tim-kiem/goi-y?q=bai'] as $path) {
        expect(str_contains($withPhoto[$path], $photo))->toBeTrue("the photo was not drawn on {$path} to begin with");
    }
    expect($withPhoto['/tin-tuc/bai-2'])->toMatch('/property="og:image" content="[^"]*'.preg_quote($photo, '/').'/');
    foreach ($none as $path => $html) {
        expect($pages[$path])->toBe($html, "the old key drew a picture on {$path}")
            ->and($pages[$path])->not->toContain($photo);
    }
});

it('names a share image only when the cover is a picture', function (): void {
    ['site' => $site] = coverSite(1);
    app(Tenancy::class)->enter($site, fn () => StorefrontCards::post(StorefrontCards::news(), 'Bài địa chỉ lạ', 'bai-dia-chi-la', CarbonImmutable::parse('2026-10-01 06:00', 'UTC'), ['image_url' => 'javascript://la/a.jpg'], 'Tóm tắt.'));
    $head = fn (string $path): string => (string) test()->get('http://mau.platform.test'.$path)->assertOk()->getContent();

    // a glyph name is no picture: no address is built from it, in the head or in the article data
    $glyph = $head('/tin-tuc/bai-hinh-ve');
    expect($glyph)->not->toContain('/shield?')->not->toContain('/shield"');

    // an outside picture is named as it is, not hung under the media host
    $outside = $head('/tin-tuc/bai-anh-ngoai');
    expect($outside)->toContain('property="og:image" content="https://cdn.example.test/a/ngoai.jpg"')
        ->not->toContain('/https://cdn.example.test');

    // an address that is not a web address names no share image at all
    expect($head('/tin-tuc/bai-dia-chi-la'))->not->toContain('javascript://la/a.jpg"')->not->toContain('/javascript:');

    // a stored file still goes through the media host at the share width
    expect($head('/tin-tuc/bai-1'))->toMatch('/property="og:image" content="[^"]*anh-bai-1[^"]*w=1280/');
});
