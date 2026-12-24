<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Admin\Support\Categories\CategorySections;
use App\Modules\Admin\Support\Entries\PostCategoryChoices;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\GridCategoryKey;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Support\Facades\Gate;

/**
 * Where the cards of the blocks the website fills by itself come from, for «Nội dung lấy tự động» in
 * «Trình dựng» (board 27:614): the words that say it, and the list to edit those posts or products in —
 * only for a member who may see that list. Reads nothing for a page without such a block; the
 * categories' sections are read only when a block picks a category.
 */
final class BoundSources
{
    /** The block types filled from the website's posts or products. */
    private const array TYPES = [GridCategoryKey::TYPE => 'post', 'latest_posts' => 'post', 'recent_posts' => 'post', 'product_grid' => 'product'];

    public function __construct(
        private readonly CategoryPicker $picker,
        private readonly CategorySections $sections,
        private readonly CurrentSite $site,
        private readonly SiteLocale $locales,
    ) {}

    /**
     * @param  array<array-key, mixed>  $blocks  the page's blocks, in order
     * @return array<int, array{src: string, edit: string, note: string, url: string|null}> by the block's place
     */
    public function of(array $blocks, string $locale): array
    {
        $out = [];
        $choices = null;
        foreach (array_values($blocks) as $i => $block) {
            $type = is_array($block) ? Cast::string($block['type'] ?? '') : '';
            $kind = self::TYPES[$type] ?? null;
            if ($kind === null) {
                continue;
            }
            $props = is_array($block) && is_array($block['props'] ?? null) ? $block['props'] : [];
            $picked = CategoryPicker::picks($type, 'taxonomy_key') && GridCategoryKey::of($props['taxonomy_key'] ?? null) !== null
                ? CategoryPicker::chosen($this->picker->options($type, $locale), $props['taxonomy_key'])
                : null;
            $name = $picked !== null ? (string) preg_replace('/^(— )+/u', '', $picked['label']) : null;
            if ($kind === 'product') {
                $url = $this->productsUrl($picked['key'] ?? null);
            } else {
                if ($picked !== null) {
                    $choices ??= PostCategoryChoices::read($this->site->id(), $locale, $this->locales->default(), $this->sections);
                }
                $url = $this->postsUrl($picked['key'] ?? null, $choices);
            }
            $out[$i] = [
                'src' => Cast::string(__('entries.pb.bd_text', ['src' => $kind === 'product'
                    ? __('entries.pb.bd_src_products')
                    : ($name !== null ? __('entries.pb.bd_src_cat', ['name' => $name]) : __('entries.pb.bd_src_posts'))])),
                'edit' => Cast::string(__('entries.pb.bd_edit', ['name' => $kind === 'product'
                    ? __('entries.pb.bd_products')
                    : ($name !== null ? __('entries.pb.bd_cat', ['name' => $name]) : __('entries.pb.bd_posts'))])),
                'note' => Cast::string(__('entries.pb.bd_note', ['name' => $kind === 'product' ? __('entries.pb.bd_note_products') : __('entries.pb.bd_note_posts')])),
                'url' => $url,
            ];
        }

        return $out;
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
