<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The language of a public list of products: it holds only the products with a version in the page's
 * language that has a name and an address, so every card has both, and what the list counts and says about
 * "more" is counted over those same products.
 *
 * Two ways to read them, always the same products (as for posts, PostsInLanguage). A list walks the
 * products in its order and stops when it is full; in a language with a handful of versions it would never
 * fill and would look at every product, so those few versions are read first. The choice is a guess about
 * speed alone: asked once per website and language for one request or job, and never for the website's
 * default language, which its products are written in. A SCOPED binding.
 */
final class ProductsInLanguage
{
    /** The most versions read first. */
    private const int MOST = 2000;

    /** Only when the website has more than this many products for each of those versions. */
    private const int TIMES = 4;

    /** @var array<string, bool> "website|language" => whether its versions are few */
    private array $few = [];

    public function __construct(
        private readonly CurrentSite $site,
        private readonly SiteLocale $locales,
    ) {}

    /**
     * Narrows a list's read of products (`products`) to those it can draw in this language.
     *
     * @param  Builder<Product>  $products
     */
    public function only(Builder $products, string $locale): void
    {
        if (! $this->few($locale)) {
            $this->among($products, $locale);

            return;
        }

        $this->firstRead($products, $this->named($locale));
        $products->whereExists($this->address($locale));
    }

    /**
     * Narrows the list of a category's page to the products with words in this language, a name and an address or not:
     * what the category's kept totals count (CategoryPublicCounts), so the two never disagree on an empty list.
     *
     * @param  Builder<Product>  $products
     */
    public function worded(Builder $products, string $locale): void
    {
        $words = ProductTranslation::query()->where('product_translations.locale', $locale);
        if ($this->few($locale)) {
            $this->firstRead($products, $words);

            return;
        }

        $products->whereExists($words->selectRaw('1')->whereColumn('product_translations.product_id', 'products.id')->toBase());
    }

    /**
     * @param  Builder<Product>  $products
     * @param  Builder<ProductTranslation>  $versions
     */
    private function firstRead(Builder $products, Builder $versions): void
    {
        $ids = $versions->select('product_id')->toBase();
        /** @var literal-string $sql fixed text with placeholders: the query builder binds every value */
        $sql = $ids->toSql();
        // an array, not a subquery: read first whatever the planner believes (PostsInLanguage)
        $products->whereRaw("products.id = any (array({$sql}))", $ids->getBindings());
    }

    /**
     * The same rule for a read that names its few products itself.
     *
     * @param  Builder<Product>  $products
     */
    public function among(Builder $products, string $locale): void
    {
        $products->whereExists($this->version($locale))->whereExists($this->address($locale));
    }

    /** The version of the product (`products.id`) in this language that has a name. */
    public function version(string $locale): QueryBuilder
    {
        return $this->named($locale)->selectRaw('1')->whereColumn('product_translations.product_id', 'products.id')->toBase();
    }

    /** The stored address of the product (`products.id`) in this language. */
    public function address(string $locale): QueryBuilder
    {
        return SiteRoute::query()->selectRaw('1')->whereColumn('routes.product_id', 'products.id')->where('routes.locale', $locale)->toBase();
    }

    /** @return Builder<ProductTranslation> */
    private function named(string $locale): Builder
    {
        return ProductTranslation::query()->where('product_translations.locale', $locale)->where('product_translations.name', '<>', '');
    }

    /** Both counts stop at their limit, and the second runs only when the versions are few. */
    private function few(string $locale): bool
    {
        if (! $this->site->hasId() || $locale === $this->locales->default()) {
            return false;
        }
        $key = $this->site->id().'|'.$locale;

        return $this->few[$key] ??= (bool) DB::query()->selectRaw(
            '(select v.n <= ? and (select count(*) from (select 1 from products p where p.site_id = ? and p.deleted_at is null limit ?) c) > v.n * ?'
            .' from (select count(*) as n from (select 1 from product_translations t where t.site_id = ? and t.locale = ? limit ?) c) v) as few',
            [self::MOST, $this->site->id(), self::MOST * self::TIMES + 1, self::TIMES, $this->site->id(), $locale, self::MOST + 1],
        )->value('few');
    }

    /** Says which way the next lists of the request read, whatever the counts would say (tests compare both). */
    public function learn(string $locale, bool $few): void
    {
        $this->few[$this->site->id().'|'.$locale] = $few;
    }
}
