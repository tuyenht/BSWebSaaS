<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Admin\Support\Catalog\ProductListQuery;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Catalog\Support\ProductsInLanguage;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\SectionProps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The hand-picked products of a product grid (board 27): what each chosen one is and a search by
 * name to add more. Names and results are given only to a member who may see products on a website
 * that has the catalog, within the product categories they are limited to. Products are named by ulid. On a
 * website whose plan shows no products none is offered, and the form says so on every chosen one.
 *
 * Registered scoped (AdminServiceProvider): the chosen products of every grid on the page are read in one
 * query and kept for the request, however many times a form is drawn.
 */
final class ProductPicker
{
    /** Search results listed under the search box. */
    public const int RESULTS = 6;

    /** Characters of a typed search that are read. */
    private const int QUERY_MAX = 100;

    /** @var array<string, array<string, array{name: string|null, gone: bool, out: bool, untranslated: bool}>> per site, language and keys */
    private array $chosen = [];

    /** @var array<string, list<array{ulid: string, name: string, meta: string}>> */
    private array $results = [];

    public function __construct(
        private readonly CurrentSite $current,
        private readonly SiteLocale $locales,
        private readonly Entitlement $entitlement,
        private readonly CategoryScopes $scopes,
        private readonly CatalogMode $mode,
        private readonly ProductsInLanguage $language,
    ) {}

    /** Whether this block type's prop is a list of hand-picked products. */
    public static function picks(string $type, string $prop): bool
    {
        return $type === 'product_grid' && $prop === 'product_keys';
    }

    /**
     * Whether a product grid's setting does nothing under its present source (board 27 leaves it out): the
     * category unless the products come from one; what narrows, orders or cuts the list when they are picked by hand (the
     * list is all of them); «on sale» on a website that shows no price, unless it is on (to be turned off);
     * what becomes of a product out of stock on a website that shows no stock. The saved value stays; a count that cannot be saved is still shown, to be put right.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function idle(string $type, string $prop, array $props): bool
    {
        if ($type !== 'product_grid') {
            return false;
        }
        $source = SectionProps::choice($props, 'source', SectionProps::PRODUCT_SOURCES);

        return match ($prop) {
            'taxonomy_key' => $source !== 'category',
            'sort', 'featured_only' => $source === 'picked',
            'on_sale_only' => $source === 'picked' || (($props['on_sale_only'] ?? null) !== true && ! app(CatalogMode::class)->showsPrice()),
            'out_of_stock' => $source === 'picked' || app(CatalogMode::class)->isBrochure(),
            'limit' => $source === 'picked' && EntryPicker::savable($props['limit'] ?? null, ListDisplay::LIMIT_MIN, ListDisplay::LIMIT_MAX),
            'offset' => $source === 'picked' && EntryPicker::savable($props['offset'] ?? null, 0, SectionProps::LIST_OFFSET_MAX),
            default => false,
        };
    }

    /** Whether the member may be shown products here. */
    public function allowed(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && in_array('catalog', $this->entitlement->entitledModuleKeys(), true)
            && $user->can('catalog.view');
    }

    /** Whether the website's plan shows its products to visitors. */
    public function shown(): bool
    {
        return app(PlanWrites::class)->productsShown();
    }

    /**
     * What each chosen product of the hand-picked grids in $blocks is to the member, by upper-case ulid:
     * its name when they may see it (else null), and whether it is gone from the website (deleted, not
     * published, or unknown here), or `out`: published, but out of stock on a website that hides those (said
     * only of a product the member may see), or has no version in $locale with a name and an address (the page
     * in that language leaves it out). One query over all the keys, without a cut.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array<string, array{name: string|null, gone: bool, out: bool, untranslated: bool}>
     */
    public function chosen(array $blocks, string $locale): array
    {
        $keys = [];
        foreach ($blocks as $block) {
            $props = Cast::arr(is_array($block) ? ($block['props'] ?? null) : null);
            if (is_array($block) && ($block['type'] ?? null) === 'product_grid' && ($props['source'] ?? null) === 'picked') {
                foreach (Cast::arr($props['product_keys'] ?? null) as $key) {
                    if (is_string($key) && preg_match(SectionProps::ULID_PATTERN, $key) === 1) {
                        $keys[strtoupper($key)] = true;
                    }
                }
            }
        }
        if ($keys === []) {
            return [];
        }
        ksort($keys);
        $memo = $this->current->id().'|'.$locale.'|'.implode(',', array_keys($keys));
        if (isset($this->chosen[$memo])) {
            return $this->chosen[$memo];
        }

        $allowed = $this->allowed();
        $within = $allowed ? $this->within() : null;
        $query = Product::query()->whereIn('products.ulid', array_keys($keys));
        $query = $allowed ? $this->named($query, $locale) : $query->select(['products.ulid']);
        $query = $this->mode->markUnlisted($query->addSelect('products.status'));
        $version = $this->language->version($locale);
        $address = $this->language->address($locale);
        /** @var literal-string $named fixed text with placeholders: the query builder binds every value */
        $named = $version->toSql();
        /** @var literal-string $addressed the same */
        $addressed = $address->toSql();
        $query->selectRaw('exists ('.$named.') and exists ('.$addressed.') as translated', [...$version->getBindings(), ...$address->getBindings()]);
        if ($within !== null) {
            $query->selectRaw(
                'exists (select 1 from product_taxonomies main where main.site_id = ? and main.product_id = products.id and main.position = 0 and main.taxonomy_id = any(?::bigint[])) as mine',
                [$this->current->id(), '{'.implode(',', $within).'}'],
            );
        }

        $chosen = array_fill_keys(array_keys($keys), ['name' => null, 'gone' => true, 'out' => false, 'untranslated' => false]);
        foreach ($query->toBase()->get() as $row) {
            $mine = $allowed && ($within === null || (bool) ($row->mine ?? false));
            $gone = ($row->status ?? null) !== 'published';
            $chosen[strtoupper(Cast::string($row->ulid ?? null))] = [
                'name' => $mine ? $this->nameOf($row) : null,
                'gone' => $gone,
                // nothing is said about stock where the plan shows no product at all
                'out' => $mine && ! $gone && (bool) ($row->unlisted ?? false) && $this->shown(),
                'untranslated' => ! (bool) ($row->translated ?? false),
            ];
        }

        return $this->chosen[$memo] = $chosen;
    }

    /**
     * Published products whose words start with the typed ones (accents ignored), newest first; with
     * nothing typed, the newest. Those already chosen are left out. `meta`: the main category, and for a
     * product the website hides while it is out of stock, that visitors do not see it.
     *
     * @param  list<string>  $chosen
     * @return list<array{ulid: string, name: string, meta: string}>
     */
    public function results(string $search, array $chosen, string $locale): array
    {
        if (! $this->allowed() || ! $this->shown()) {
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
        $rows = $this->mode->markUnlisted($this->named($query, $locale))->selectSub($category, 'category')
            ->whereNotIn('products.ulid', $chosen)
            // the order products_live_status_idx serves, read backwards
            ->orderByRaw('products.updated_at desc nulls last, products.id desc')
            ->limit(self::RESULTS)
            ->toBase()->get();
        foreach ($rows as $row) {
            $found[] = [
                'ulid' => strtoupper(Cast::string($row->ulid ?? null)),
                'name' => $this->nameOf($row),
                'meta' => implode(' · ', array_filter([
                    Cast::string($row->category ?? null),
                    (bool) ($row->unlisted ?? false) ? Cast::string(__('entries.pick_products_out')) : '',
                ], static fn (string $part): bool => $part !== '')),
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
