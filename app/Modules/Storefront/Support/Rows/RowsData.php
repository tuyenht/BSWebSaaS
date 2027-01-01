<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support\Rows;

use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaLibraryUrls;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Shared\Contracts\PageLinks;
use App\Modules\Theme\Components\ButtonLink;

/**
 * The things the rows of a header and a footer point at, looked up in one go for both: one query per
 * kind, none for a kind nobody uses, each in the website's own scope. What is deleted, not published
 * or of another website is simply absent, and its item is then left out (RowsView).
 */
final readonly class RowsData
{
    /** The width a picture of a row is asked for (it is at most 64px high), twice that for a dense screen. */
    private const int WIDTH = 320;

    private const array PICTURE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/avif', 'image/gif', 'image/svg+xml'];

    /**
     * @param  array<string, string>  $pages  page ulid → its address in the page's language
     * @param  array<string, string>  $files  media ulid → the file's address
     * @param  array<string, array{src: string, srcset: string|null, width: int|null, height: int|null}>  $pictures  by media ulid, in upper case
     */
    public function __construct(public array $pages = [], public array $files = [], public array $pictures = [], public RowsBlocks $blocks = new RowsBlocks) {}

    public static function load(RowsNeeds $needs, string $locale): self
    {
        return new self(
            $needs->pages === [] ? [] : app(PageLinks::class)->paths($needs->pages, $locale),
            $needs->files === [] ? [] : app(MediaLibraryUrls::class)->fileRefUrls($needs->files, ButtonLink::DOCUMENT_MIMES),
            $needs->pictures === [] ? [] : self::pictures($needs->pictures),
            RowsBlocks::draw($needs->blocks, $needs->forms, $locale),
        );
    }

    /**
     * @param  list<string>  $ulids
     * @return array<string, array{src: string, srcset: string|null, width: int|null, height: int|null}>
     */
    private static function pictures(array $ulids): array
    {
        $urls = app(MediaUrlResolver::class);
        $pictures = [];
        foreach (Media::query()->whereIn('ulid', $ulids)->whereIn('mime', self::PICTURE_MIMES)->get(['ulid', 'storage_key', 'width', 'height']) as $media) {
            $src = $urls->url($media->storage_key, self::WIDTH);
            $dense = $urls->url($media->storage_key, 2 * self::WIDTH);
            $pictures[strtoupper($media->ulid)] = [
                'src' => $src,
                'srcset' => $dense === $src ? null : $dense.' 2x',
                'width' => is_int($media->width) && $media->width > 0 ? $media->width : null,
                'height' => is_int($media->height) && $media->height > 0 ? $media->height : null,
            ];
        }

        return $pictures;
    }
}
