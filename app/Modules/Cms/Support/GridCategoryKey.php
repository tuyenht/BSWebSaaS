<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Components\SectionProps;
use Illuminate\Support\Facades\DB;

/**
 * How «Danh sách bài viết» (entry_grid) names its category: by the category's fixed key
 * (`taxonomy_key`, its ulid), which stays right when the body is copied to another language or the
 * category's slug changes. A block saved before the key existed names it by its slug in the body's own
 * language (`taxonomy_slug`); upgrade() gives such a block its key. One place for the editor (a block
 * opened in «Trình dựng») and for cms:block-category-keys (every stored body), so both read a slug the
 * same way. Reads run in the current site's tenant context (RLS and the site scope). Holds no state.
 */
final readonly class GridCategoryKey
{
    public const string TYPE = 'entry_grid';

    /** The block's category key upper case, or null when the value is not a ulid. */
    public static function of(mixed $value): ?string
    {
        return is_string($value) && strlen($value) === 26 && preg_match(SectionProps::ULID_PATTERN, $value) === 1 ? strtoupper($value) : null;
    }

    /**
     * The slug of an article grid that names its category by slug only (no key), lower case (slugs are
     * stored lower case); null for any other block.
     */
    public static function legacySlug(mixed $block): ?string
    {
        if (! is_array($block) || ($block['type'] ?? null) !== self::TYPE || ! is_array($block['props'] ?? null)) {
            return null;
        }
        $props = $block['props'];
        if (self::of($props['taxonomy_key'] ?? null) !== null) {
            return null;
        }
        $slug = is_string($props['taxonomy_slug'] ?? null) ? mb_strtolower(trim($props['taxonomy_slug'])) : '';

        return $slug !== '' ? $slug : null;
    }

    /**
     * The categories these slugs name in $locale: slug => the category's key, or null for a category
     * that has no key yet (cms:fill-ulids). A slug that names no category is absent. One query.
     *
     * @param  list<string>  $slugs  lower case
     * @return array<string, string|null>
     */
    public function resolve(array $slugs, string $locale): array
    {
        $slugs = array_values(array_unique($slugs));
        if ($slugs === []) {
            return [];
        }

        $found = [];
        // Read as text: a leakproof `=` that RLS lets the (site_id, locale, (slug::text)) index serve.
        $rows = TaxonomyTranslation::query()
            ->join('taxonomies', 'taxonomies.id', '=', 'taxonomy_translations.taxonomy_id')
            ->where('taxonomy_translations.locale', $locale)
            ->whereIn(DB::raw('taxonomy_translations.slug::text'), $slugs)
            ->get(['taxonomy_translations.slug', 'taxonomies.ulid']);
        foreach ($rows as $row) {
            $found[mb_strtolower(Cast::string($row->getAttribute('slug')))] = self::of($row->getAttribute('ulid'));
        }

        return $found;
    }

    /**
     * Give every article grid of a block list that names its category by slug only the category's key,
     * the slug read in $locale; the slug prop is then dropped. A slug that names no category, or one
     * whose category has no key yet, is left as it is and listed. One query, none without such a block.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array{blocks: array<array-key, mixed>, converted: int, missing: list<string>, unkeyed: list<string>}
     */
    public function upgrade(array $blocks, string $locale): array
    {
        $slugs = [];
        foreach ($blocks as $block) {
            $slug = self::legacySlug($block);
            if ($slug !== null) {
                $slugs[] = $slug;
            }
        }
        if ($slugs === []) {
            return ['blocks' => $blocks, 'converted' => 0, 'missing' => [], 'unkeyed' => []];
        }

        $keys = $this->resolve($slugs, $locale);
        $converted = 0;
        $missing = [];
        $unkeyed = [];
        foreach ($blocks as $index => $block) {
            $slug = self::legacySlug($block);
            if ($slug === null || ! is_array($block)) {
                continue;
            }
            if (! array_key_exists($slug, $keys)) {
                $missing[] = $slug;

                continue;
            }
            $key = $keys[$slug];
            if ($key === null) {
                $unkeyed[] = $slug;

                continue;
            }
            $props = Cast::arr($block['props'] ?? null);
            $props['taxonomy_key'] = $key;
            unset($props['taxonomy_slug']);
            $block['props'] = $props;
            $blocks[$index] = $block;
            $converted++;
        }

        return ['blocks' => $blocks, 'converted' => $converted, 'missing' => $missing, 'unkeyed' => $unkeyed];
    }
}
