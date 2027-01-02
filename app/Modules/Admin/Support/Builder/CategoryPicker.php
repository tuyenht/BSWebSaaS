<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Support\GridCategoryKey;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;

/**
 * The category list of a grid block's «Chuyên mục» / «Danh mục» field in «Trình dựng» (board 27): the
 * site's categories of the block's kind (post categories for «Danh sách bài viết», product categories
 * for «Lưới sản phẩm»), by key, named in the language being edited — a category with no name there
 * reads its main-language name and says so (an article grid shows an empty list in that language).
 *
 * One query per kind and language for the request, however many times the form is drawn (the block's
 * row and the builder's panel): registered scoped (AdminServiceProvider), so the memo never outlives
 * the request under Octane. Only categories with a key are offered (cms:fill-ulids fills the rest),
 * and none of the «Văn bản» section while the website's plan leaves it out: the block would show nothing.
 */
final class CategoryPicker
{
    /** The read is bounded: a site with more categories than this shows the first ones in tree order. */
    public const int LIMIT = 300;

    /** The block types that pick a category, with the kind of category each picks. */
    public const array VOCABULARIES = [GridCategoryKey::TYPE => 'post_cat', 'product_grid' => 'product_cat'];

    /** @var array<string, list<array{key: string, label: string, named: bool}>> per site, kind and language */
    private array $memo = [];

    public function __construct(private readonly CurrentSite $current, private readonly SiteLocale $locales) {}

    /** Whether this block type's prop is a category picked from the list (the form draws a list for it). */
    public static function picks(string $type, string $prop): bool
    {
        return $prop === 'taxonomy_key' && isset(self::VOCABULARIES[$type]);
    }

    /** Whether the website has a product category at all: one indexed lookup. */
    public function hasProductCategories(): bool
    {
        return Taxonomy::query()->where('vocabulary', 'product_cat')->exists();
    }

    /**
     * The categories a block of $type may pick, in tree order: key, the name shown, and whether the
     * category has a name in $locale.
     *
     * @return list<array{key: string, label: string, named: bool}>
     */
    public function options(string $type, string $locale): array
    {
        $vocabulary = self::VOCABULARIES[$type] ?? null;
        if ($vocabulary === null) {
            return [];
        }
        $memoKey = ($this->current->hasId() ? $this->current->id() : 0).'|'.$vocabulary.'|'.$locale;

        return $this->memo[$memoKey] ??= $this->read($vocabulary, $locale);
    }

    /**
     * The option a block shows for its key: null when the key names none of the listed categories
     * (another site's, removed, or past the bound).
     *
     * @param  list<array{key: string, label: string, named: bool}>  $options
     * @return array{key: string, label: string, named: bool}|null
     */
    public static function chosen(array $options, mixed $key): ?array
    {
        $key = GridCategoryKey::of($key);
        if ($key === null) {
            return null;
        }
        foreach ($options as $option) {
            if ($option['key'] === $key) {
                return $option;
            }
        }

        return null;
    }

    /** @return list<array{key: string, label: string, named: bool}> */
    private function read(string $vocabulary, string $locale): array
    {
        $main = $this->locales->default();
        $name = static fn (string $in) => TaxonomyTranslation::query()
            ->select('name')
            ->whereColumn('taxonomy_translations.taxonomy_id', 'taxonomies.id')
            ->where('taxonomy_translations.locale', $in)
            ->limit(1);

        $rows = Taxonomy::query()
            ->where('vocabulary', $vocabulary)
            ->whereNotNull('ulid')
            ->whereRaw(...app(LegalDocumentSection::class)->openCategory('taxonomies.id'))
            ->select(['taxonomies.ulid', 'taxonomies.path'])
            ->selectSub($name($locale), 'name_here')
            ->selectSub($name($main), 'name_main')
            ->orderBy('taxonomies.path')
            ->orderBy('taxonomies.position')
            ->orderBy('taxonomies.id')
            ->limit(self::LIMIT)
            ->toBase()
            ->get();

        $options = [];
        foreach ($rows as $row) {
            $key = GridCategoryKey::of($row->ulid ?? null);
            if ($key === null) {
                continue;
            }
            $here = trim(Cast::string($row->name_here ?? null));
            $fallback = trim(Cast::string($row->name_main ?? null));
            $depth = max(0, substr_count(Cast::string($row->path ?? null), '.'));
            $label = $here !== ''
                ? $here
                : ($fallback !== '' ? $fallback : Cast::string(__('entries.unnamed'))).' '.Cast::string(__('entries.cat_pick_no_name', ['lang' => self::languageName($locale)]));
            $options[] = ['key' => $key, 'label' => str_repeat('— ', $depth).$label, 'named' => $here !== ''];
        }

        return $options;
    }

    /**
     * The language's name for the hints (board 27 «catWarn»: «chưa có tên Tiếng Anh»), from the
     * screen's own language list; an unlisted code falls back to the code in capitals.
     */
    public static function languageName(string $locale): string
    {
        $key = 'entries.language_'.$locale;
        $name = __($key);

        return is_string($name) && $name !== $key ? $name : strtoupper($locale);
    }
}
