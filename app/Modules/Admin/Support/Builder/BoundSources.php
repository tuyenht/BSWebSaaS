<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Admin\Support\Categories\CategorySections;
use App\Modules\Admin\Support\Entries\PostCategoryChoices;
use App\Modules\Catalog\Components\ProductGridComponent;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Support\GridCategoryKey;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Components\SectionProps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Where the cards of the blocks the website fills by itself come from, for «Nội dung lấy tự động» in
 * «Trình dựng» (board 27:614): the words that say it, the list to edit those posts or products in —
 * only for a member who may see that list — and the block's own field that sets the source (none when the
 * kind has none: the newest posts). It reads a block's settings as the block's component does; one that
 * shows no card (no category, one that is gone) has no words. Reads nothing for a page without such a
 * block; the categories' sections are read only when a block picks a category.
 */
final class BoundSources
{
    /** The block types of a page filled from the website's posts or products. */
    private const array TYPES = [GridCategoryKey::TYPE => 'post', 'latest_posts' => 'post', 'product_grid' => 'product'];

    public function __construct(
        private readonly CategoryPicker $picker,
        private readonly CategorySections $sections,
        private readonly CurrentSite $site,
        private readonly SiteLocale $locales,
    ) {}

    /**
     * @param  array<array-key, mixed>  $blocks  the page's blocks, in order
     * @return array<int, array{src: string, edit: string, note: string, url: string|null, field: string|null}> by the block's place
     */
    public function of(array $blocks, string $locale): array
    {
        $out = [];
        $choices = null;
        $blocks = array_values($blocks);
        $unlisted = null;
        foreach ($blocks as $i => $block) {
            $type = is_array($block) ? Cast::string($block['type'] ?? '') : '';
            $kind = self::TYPES[$type] ?? null;
            if ($kind === null) {
                continue;
            }
            $props = is_array($block) && is_array($block['props'] ?? null) ? $block['props'] : [];
            $source = match ($type) {
                GridCategoryKey::TYPE => SectionProps::choice($props, 'source', SectionProps::ENTRY_SOURCES),
                'product_grid' => SectionProps::choice($props, 'source', SectionProps::PRODUCT_SOURCES),
                default => 'latest',
            };
            $key = null;
            $name = null;
            if ($source === 'category') {
                ['key' => $key, 'slug' => $slug] = self::category($type, $props);
                if ($key !== null) {
                    $option = CategoryPicker::chosen($this->picker->options($type, $locale), $key);
                    // a post list shows nothing in a language its category has no name in
                    $name = $option !== null && ($kind === 'product' || $option['named'])
                        ? (string) preg_replace('/^(— )+/u', '', $option['label'])
                        : null;
                }
                // an older block names its category by slug; a very large website lists only its first categories
                if ($name === null && ($key !== null || $slug !== null)) {
                    $unlisted ??= $this->unlisted($blocks, $locale);
                    $name = $unlisted[$key ?? 'slug:'.$slug] ?? null;
                }
                if ($name === null) {
                    continue;
                }
            }
            if ($kind === 'product') {
                $url = $this->productsUrl($key);
            } else {
                if ($key !== null) {
                    $choices ??= PostCategoryChoices::read($this->site->id(), $locale, $this->locales->default(), $this->sections);
                }
                $url = $source === 'category' && $key === null ? null : $this->postsUrl($key, $choices);
            }
            $out[$i] = [
                'src' => Cast::string(__('entries.pb.bd_text', ['src' => match (true) {
                    $name !== null => __($kind === 'product' ? 'entries.pb.bd_src_pcat' : 'entries.pb.bd_src_cat', ['name' => $name]),
                    $kind === 'post' && $source === 'picked' => __('entries.pb.bd_src_picked_posts'),
                    $kind === 'post' => __('entries.pb.bd_src_posts'),
                    $source === 'picked' => __('entries.pb.bd_src_picked'),
                    SectionProps::choice($props, 'sort', SectionProps::PRODUCT_SORTS) === 'newest'
                        && ($props['featured_only'] ?? null) !== true && ($props['on_sale_only'] ?? null) !== true
                        && ProductGridComponent::soldOut($props) === 'show' => __('entries.pb.bd_src_newest'),
                    default => __('entries.pb.bd_src_products'),
                }])),
                'edit' => Cast::string(__('entries.pb.bd_edit', ['name' => $kind === 'product'
                    ? __('entries.pb.bd_products')
                    : ($name !== null ? __('entries.pb.bd_cat', ['name' => $name]) : __('entries.pb.bd_posts'))])),
                'note' => Cast::string(__('entries.pb.bd_note', ['name' => $kind === 'product' ? __('entries.pb.bd_note_products') : __('entries.pb.bd_note_posts')])),
                'url' => $url,
                'field' => match ($type) {
                    GridCategoryKey::TYPE => $source === 'picked' ? 'source' : 'taxonomy_key',
                    'product_grid' => 'source',
                    default => null,
                },
            ];
        }

        return $out;
    }

    /**
     * The category a block names: by its key, else — an older article grid — by its slug.
     *
     * @param  array<array-key, mixed>  $props
     * @return array{key: string|null, slug: string|null}
     */
    private static function category(string $type, array $props): array
    {
        $key = GridCategoryKey::of($props['taxonomy_key'] ?? null);

        return ['key' => $key, 'slug' => $key === null ? GridCategoryKey::legacySlug(['type' => $type, 'props' => $props]) : null];
    }

    /**
     * The names in $locale of the categories the picker's list did not name, by key (`slug:…` for one named
     * by its slug): the same rows the blocks' own components find. One query, whatever the number of blocks.
     *
     * @param  list<mixed>  $blocks
     * @return array<string, string>
     */
    private function unlisted(array $blocks, string $locale): array
    {
        $keys = [];
        $slugs = [];
        foreach ($blocks as $block) {
            $type = is_array($block) ? Cast::string($block['type'] ?? '') : '';
            if (! isset(CategoryPicker::VOCABULARIES[$type])) {
                continue;
            }
            $props = is_array($block['props'] ?? null) ? $block['props'] : [];
            ['key' => $key, 'slug' => $slug] = self::category($type, $props);
            $keys[] = $key;
            $slugs[] = $slug;
        }
        $keys = array_values(array_unique(array_filter($keys)));
        $slugs = array_values(array_unique(array_filter($slugs, fn (?string $slug): bool => $slug !== null)));
        $rows = TaxonomyTranslation::query()
            ->join('taxonomies', 'taxonomies.id', '=', 'taxonomy_translations.taxonomy_id')
            ->where('taxonomy_translations.locale', $locale)
            ->where(fn (Builder $query) => $query->whereIn('taxonomies.ulid', $keys)->orWhereIn(DB::raw('taxonomy_translations.slug::text'), $slugs))
            ->whereRaw(...app(LegalDocumentSection::class)->openCategory('taxonomies.id'))
            ->get(['taxonomy_translations.name', 'taxonomy_translations.slug', 'taxonomies.ulid']);
        $names = [];
        foreach ($rows as $row) {
            $name = trim(Cast::string($row->getAttribute('name')));
            if ($name === '') {
                continue;
            }
            $names['slug:'.mb_strtolower(Cast::string($row->getAttribute('slug')))] = $name;
            $key = GridCategoryKey::of($row->getAttribute('ulid'));
            if ($key !== null) {
                $names[$key] = $name;
            }
        }

        return $names;
    }

    private function productsUrl(?string $category): ?string
    {
        if (! Gate::allows('viewAny', Product::class) || $this->sections->find(CategorySections::CATALOG) === null) {
            return null;
        }

        return route('admin.catalog.index', $category !== null ? ['cat' => [$category]] : []);
    }

    /** The posts list of the category's section (its first category is the section itself), else of the first section. */
    private function postsUrl(?string $category, ?PostCategoryChoices $choices): ?string
    {
        if (! Gate::allows('viewAny', Entry::class)) {
            return null;
        }
        if ($category === null) {
            $first = $this->sections->postSections()[0]['key'] ?? null;

            return $first !== null ? route('admin.entries.index', ['section' => $first]) : null;
        }
        $id = $choices?->idOf($category);
        $section = $id !== null ? $choices->sectionOf($id) : null;
        if ($id === null || $section === null) {
            return null;
        }

        return route('admin.entries.index', ['section' => $section] + ($choices->isSectionRoot($id) ? [] : ['cat' => [$category]]));
    }
}
