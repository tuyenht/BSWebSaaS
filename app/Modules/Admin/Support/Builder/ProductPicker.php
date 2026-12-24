<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Admin\Support\Catalog\ProductListQuery;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Theme\Components\SectionProps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The hand-picked products of a product grid (board 27): the names of those chosen and a search by
 * name to add more. Both answer only for a member who may see products on a website that has the
 * catalog, within the product categories they are limited to. Products are named by ulid.
 *
 * Registered scoped (AdminServiceProvider): the names of every grid on the page are read in one query
 * and kept for the request, however many times a form is drawn.
 */
final class ProductPicker
{
    /** Search results listed under the search box. */
    public const int RESULTS = 6;

    /** Characters of a typed search that are read. */
    private const int QUERY_MAX = 100;

    /** @var array<string, array<string, string>> per site and language: chosen ulid => name */
    private array $names = [];

    /** @var array<string, list<array{ulid: string, name: string, meta: string}>> */
    private array $results = [];

    public function __construct(
        private readonly CurrentSite $current,
        private readonly SiteLocale $locales,
        private readonly Entitlement $entitlement,
        private readonly CategoryScopes $scopes,
    ) {}

    /** Whether this block type's prop is a list of hand-picked products. */
    public static function picks(string $type, string $prop): bool
    {
        return $type === 'product_grid' && $prop === 'product_keys';
    }

    /** Whether the member may be shown products here. */
    public function allowed(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && in_array('catalog', $this->entitlement->entitledModuleKeys(), true)
            && $user->can('catalog.view');
    }

    /**
     * The names of the chosen products of every product grid in $blocks that the member may see,
     * by upper-case ulid. A key that is not among them is unknown, removed or outside their reach.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array<string, string>
     */
    public function names(array $blocks, string $locale): array
    {
        $keys = [];
        foreach ($blocks as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'product_grid') {
                foreach (Cast::arr(Cast::arr($block['props'] ?? null)['product_keys'] ?? null) as $key) {
                    if (is_string($key) && preg_match(SectionProps::ULID_PATTERN, $key) === 1) {
                        $keys[strtoupper($key)] = true;
                    }
                }
            }
        }
        if ($keys === [] || ! $this->allowed()) {
            return [];
        }
        ksort($keys);
        $memo = $this->current->id().'|'.$locale.'|'.implode(',', array_keys($keys));
        if (isset($this->names[$memo])) {
            return $this->names[$memo];
        }

        $query = Product::query()->whereIn('products.ulid', array_keys($keys));
        $within = $this->within();
        if ($within !== null) {
            ProductListQuery::whereMainCategoryIn($query, $this->current->id(), $within);
        }

        $names = [];
        foreach ($this->named($query, $locale)->toBase()->get() as $row) {
            $names[strtoupper(Cast::string($row->ulid ?? null))] = $this->nameOf($row);
        }

        return $this->names[$memo] = $names;
    }

    /**
     * Published products whose words start with the typed ones (accents ignored), newest first; with
     * nothing typed, the newest. Those already chosen are left out.
     *
     * @param  list<string>  $chosen
     * @return list<array{ulid: string, name: string, meta: string}>
     */
    public function results(string $search, array $chosen, string $locale): array
    {
        if (! $this->allowed()) {
            return [];
        }
        $search = trim(mb_substr($search, 0, self::QUERY_MAX));
        $memo = $this->current->id().'|'.$locale.'|'.implode(',', $chosen).'|'.$search;
        if (isset($this->results[$memo])) {
            return $this->results[$memo];
        }

        $query = (new ProductListQuery($this->current->id(), 'published', $search, $this->locales->default(), within: $this->within()))
            ->filtered('updated');
        $category = DB::table('product_taxonomies as pt')
            ->join('taxonomy_translations as tt', 'tt.taxonomy_id', '=', 'pt.taxonomy_id')
            ->whereColumn('pt.product_id', 'products.id')
            ->where('pt.site_id', $this->current->id())
            ->where('pt.position', 0)
            ->orderByRaw('tt.locale = ? desc, tt.locale = ? desc', [$locale, $this->locales->default()])
            ->select('tt.name')
            ->limit(1);

        $found = [];
        $rows = $this->named($query, $locale)->selectSub($category, 'category')
            ->whereNotIn('products.ulid', $chosen)
            ->orderByDesc('products.updated_at')->orderByDesc('products.id')
            ->limit(self::RESULTS)
            ->toBase()->get();
        foreach ($rows as $row) {
            $found[] = [
                'ulid' => strtoupper(Cast::string($row->ulid ?? null)),
                'name' => $this->nameOf($row),
                'meta' => Cast::string($row->category ?? null),
            ];
        }

        return $this->results[$memo] = $found;
    }

    /** @return list<int>|null the product categories the member is limited to, null = no limit */
    public function within(): ?array
    {
        $user = Auth::user();

        return $user instanceof User ? $this->scopes->allowedTaxonomyIds($user, CategoryScopes::PRODUCTS) : [];
    }

    /**
     * ulid, and the name in the language being edited and in the website's main language.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    private function named(Builder $query, string $locale): Builder
    {
        $name = static fn (string $in) => DB::table('product_translations as tr')
            ->whereColumn('tr.product_id', 'products.id')
            ->whereColumn('tr.site_id', 'products.site_id')
            ->where('tr.locale', $in)
            ->select('tr.name')
            ->limit(1);

        return $query->select(['products.ulid'])
            ->selectSub($name($locale), 'name_here')
            ->selectSub($name($this->locales->default()), 'name_main');
    }

    private function nameOf(object $row): string
    {
        $row = (array) $row;
        $here = trim(Cast::string($row['name_here'] ?? null));
        $main = trim(Cast::string($row['name_main'] ?? null));

        return $here !== '' ? $here : ($main !== '' ? $main : Cast::string(__('entries.unnamed')));
    }
}
