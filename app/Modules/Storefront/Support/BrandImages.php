<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;

/**
 * The addresses of a site's four brand images — logo, logo on a dark background, favicon, share
 * image — from the media ids SiteIdentity returns. One query for the four, through the site's
 * media scope (BelongsToSite, an explicit site_id, RLS underneath), and none at all when no id is
 * set; a picture in the trash or of another site resolves to nothing.
 *
 * The media id is the one source: an address the older general.brand setting may still hold for an
 * image is not read. The logo on a dark background falls back to the normal logo.
 *
 * Widths follow what the older setting stored: the logo and its dark twin are the master file, the
 * favicon 64px, the share image 1280px (snapped to the widths the media host allows).
 */
final readonly class BrandImages
{
    /** Slot → the width its address asks for (null = the master file). */
    public const array WIDTHS = ['logo' => null, 'logo_dark' => null, 'favicon' => 64, 'og_image' => 1280];

    public function __construct(
        private MediaUrlResolver $urls,
        private CurrentSite $current,
    ) {}

    /**
     * @param  array<string, mixed>|null  $identity  SiteIdentity::for()
     * @return array{logo: string|null, logo_dark: string|null, favicon: string|null, og_image: string|null}
     */
    public function for(?array $identity): array
    {
        return $this->resolve($identity)['images'];
    }

    /**
     * @param  array<string, mixed>|null  $identity
     * @return array{images: array{logo: string|null, logo_dark: string|null, favicon: string|null, og_image: string|null}, ogSize: array{0: int, 1: int}|null, logos: array<string, array{src: string, width: int|null, height: int|null}|null>}
     */
    private function resolve(?array $identity): array
    {
        $ids = array_filter(Cast::arr($identity['media_ids'] ?? null), is_int(...));

        $keys = [];
        $rows = $this->rows($ids);
        foreach ($rows as $id => $row) {
            $keys[$id] = $row->storage_key;
        }

        $images = [];
        foreach (self::WIDTHS as $slot => $width) {
            $key = isset($ids[$slot]) ? ($keys[$ids[$slot]] ?? null) : null;
            $images[$slot] = is_string($key) && $key !== '' ? $this->urls->url($key, $width) : null;
        }
        $logos = [];
        foreach (['logo', 'logo_dark'] as $slot) {
            $row = isset($ids[$slot]) ? ($rows[$ids[$slot]] ?? null) : null;
            $logos[$slot] = $row === null || $images[$slot] === null ? null
                : ['src' => $images[$slot], 'width' => is_int($row->width) && $row->width > 0 ? $row->width : null, 'height' => is_int($row->height) && $row->height > 0 ? $row->height : null];
        }
        $images['logo_dark'] ??= $images['logo'];

        // The share image's shown size: the master's size, scaled down to the width the address asks for (never enlarged).
        $ogSize = null;
        $og = isset($ids['og_image']) ? ($rows[$ids['og_image']] ?? null) : null;
        if ($og !== null && is_int($og->width) && $og->width > 0 && is_int($og->height) && $og->height > 0) {
            $shown = min($og->width, self::WIDTHS['og_image']);
            $ogSize = [$shown, max(1, (int) round($og->height * $shown / $og->width))];
        }

        return ['images' => $images, 'ogSize' => $ogSize, 'logos' => $logos];
    }

    /**
     * The site's media rows for the ids, one query (none without an id), keyed by id.
     *
     * @param  array<array-key, mixed>  $ids
     * @return array<int, Media>
     */
    private function rows(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, is_int(...))));
        if ($ids === [] || ! $this->current->hasId()) {
            return [];
        }

        $rows = [];
        foreach (Media::query()->where('site_id', $this->current->id())->whereIn('id', $ids)->get(['id', 'storage_key', 'width', 'height']) as $media) {
            $rows[(int) $media->id] = $media;
        }

        return $rows;
    }

    /**
     * The identity with the four addresses under the keys the theme reads (`logo`, `logo_dark`,
     * `favicon`, `og_image`), the ids taken out; null stays null. `logos` holds the two logos as the site
     * set them, each with its picture's size and null for one it does not have (`logo_dark` alone
     * cannot tell: it falls back to the normal logo).
     *
     * @param  array<string, mixed>|null  $identity
     * @return array<string, mixed>|null
     */
    public function apply(?array $identity): ?array
    {
        if ($identity === null) {
            return null;
        }

        ['images' => $resolved, 'ogSize' => $ogSize, 'logos' => $logos] = $this->resolve($identity);
        $images = array_filter($resolved, fn (?string $url): bool => $url !== null);
        unset($identity['media_ids']);

        return [...$identity, ...$images, 'logos' => $logos, ...($ogSize !== null && isset($images['og_image']) ? ['og_image_width' => $ogSize[0], 'og_image_height' => $ogSize[1]] : [])];
    }
}
