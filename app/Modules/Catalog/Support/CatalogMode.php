<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Theming\StorefrontSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Eloquent\Builder;

/**
 * How a site shows its products (site_settings group `catalog`): the one reader the storefront and
 * the admin ask whether prices, stock and the contact button's own words surface.
 *
 * `mode` — `brochure` = show the catalog, hide price & ordering; `commerce` = prices and stock are
 * shown. Reads fail closed to brochure: a missing or malformed setting can only ever HIDE
 * commercial surfaces, never expose them. `display` holds the rest, each read strictly the same way:
 *  - `reference_price` (brochure only): the price is shown, the button stays the contact button;
 *  - `stock_count` (commerce only): the number left instead of a plain "in stock";
 *  - `out_of_stock` (commerce only): `show` keeps such a product listed and marked, `hide` takes it
 *    out of every list (listed() / listedSql()) while its own page still answers;
 *  - `contact_label`: locale → the contact button's words; a language without its own uses the
 *    standard words of that language.
 * A product whose stock is not tracked (null) is never out of stock.
 *
 * The values come with the storefront's one settings read (StorefrontSettings: memoized for the
 * request and per site, dropped when a setting is saved), so asking costs no query of its own on a
 * page. Resolve it per use: an object that outlives the request (a registered block) must not keep it.
 */
final readonly class CatalogMode
{
    public const string BROCHURE = 'brochure';

    public const string COMMERCE = 'commerce';

    /** @var list<string> */
    public const array MODES = [self::BROCHURE, self::COMMERCE];

    public const string GROUP = 'catalog';

    public const string DISPLAY = 'display';

    public const string OUT_SHOW = 'show';

    public const string OUT_HIDE = 'hide';

    /** @var list<string> */
    public const array OUT_OF_STOCK = [self::OUT_SHOW, self::OUT_HIDE];

    /** The longest words the contact button takes: two short lines on a 320px phone. */
    public const int LABEL_MAX = 40;

    /** The one rule of "not out of stock" for a read of `products`: true or false, never null. */
    public const string IN_SIGHT = '(products.stock is null or products.stock > 0)';

    public function __construct(private StorefrontSettings $settings) {}

    /** The current site's mode (site-scoped by BelongsToSite + RLS). */
    public function current(): string
    {
        $mode = Cast::arr($this->settings->get(self::GROUP, 'mode'))['value'] ?? null;

        return in_array($mode, self::MODES, true) ? $mode : self::BROCHURE;
    }

    public function isBrochure(): bool
    {
        return $this->current() === self::BROCHURE;
    }

    /**
     * The saved choices as the settings page edits them, whatever the mode.
     *
     * @return array{reference_price: bool, stock_count: bool, out_of_stock: string, contact_label: array<string, string>}
     */
    public function display(): array
    {
        $stored = Cast::arr($this->settings->get(self::GROUP, self::DISPLAY));
        $labels = [];
        foreach (Cast::arr($stored['contact_label'] ?? null) as $locale => $label) {
            if (is_string($label) && trim($label) !== '') {
                $labels[$locale] = trim($label);
            }
        }

        return [
            'reference_price' => ($stored['reference_price'] ?? null) === true,
            'stock_count' => ($stored['stock_count'] ?? null) === true,
            'out_of_stock' => ($stored['out_of_stock'] ?? null) === self::OUT_HIDE ? self::OUT_HIDE : self::OUT_SHOW,
            'contact_label' => $labels,
        ];
    }

    /** Whether visitors see prices: always when selling, by choice when presenting. */
    public function showsPrice(): bool
    {
        return ! $this->isBrochure() || $this->display()['reference_price'];
    }

    /** Whether products out of stock leave the lists, blocks, search and sitemap. */
    public function hidesOutOfStock(): bool
    {
        return ! $this->isBrochure() && $this->display()['out_of_stock'] === self::OUT_HIDE;
    }

    /** The contact button's own words in $locale; null = the standard words of that language. */
    public function contactLabel(string $locale): ?string
    {
        return $this->display()['contact_label'][$locale] ?? null;
    }

    /** The words the website's product button has in $locale: the site's own, else the standard ones. */
    public function buttonWords(string $locale): string
    {
        return $this->contactLabel($locale) ?? Cast::string(__('storefront.request_quote', [], $locale));
    }

    /**
     * Narrow a read of products to the ones the website lists. Nothing is added unless the site
     * hides what is out of stock.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $products
     * @return TBuilder
     */
    public function listed(Builder $products): Builder
    {
        if ($this->hidesOutOfStock()) {
            $products->whereRaw(self::IN_SIGHT);
        }

        return $products;
    }

    /**
     * The other side of listed(), for a read that shows every product and marks those: `unlisted` is true
     * for one the website leaves out because it is out of stock.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $products
     * @return TBuilder
     */
    public function markUnlisted(Builder $products): Builder
    {
        $products->selectRaw(($this->hidesOutOfStock() ? 'not '.self::IN_SIGHT : 'false').' as unlisted');

        return $products;
    }

    /**
     * The same rule for a hand-written statement that reads products as `p`: an extra condition, or nothing.
     *
     * @return literal-string
     */
    public function listedSql(): string
    {
        return $this->hidesOutOfStock() ? ' and (p.stock is null or p.stock > 0)' : '';
    }

    /**
     * What a visitor sees of a product's price and stock, ready to print; null when nothing is shown.
     * `amount` is the whole đồng behind `price` (null when no price is shown), `was` the price before
     * a running sale, `state` in | out (null when stock is not shown or not tracked). A list gives the moment
     * it was read at ($now), so its cards say what its order went by.
     *
     * @return array{amount: int|null, price: string, was: string, state: 'in'|'out'|null, stock: string}|null
     */
    public function offer(Product $product, ?CarbonImmutable $now = null): ?array
    {
        $amount = null;
        $was = '';
        if ($product->price !== null && $this->showsPrice()) {
            $amount = $product->price;
            $now ??= CarbonImmutable::now();
            if (ProductPrice::saleApplies($product->price, $product->sale_price, $product->sale_starts_at, $product->sale_ends_at, $now)) {
                $amount = (int) $product->sale_price;
                $was = ProductPrice::format($product->price)."\u{00A0}₫";
            }
            app(NextPriceChange::class)->note($product, $now);
        }

        $state = null;
        $stock = '';
        if ($product->stock !== null && ! $this->isBrochure()) {
            $state = $product->stock > 0 ? 'in' : 'out';
            $stock = Cast::string(match (true) {
                $state === 'out' => __('storefront.stock_out'),
                $this->display()['stock_count'] => __('storefront.stock_left', ['n' => ProductPrice::format($product->stock)]),
                default => __('storefront.stock_in'),
            });
        }

        if ($amount === null && $state === null) {
            return null;
        }

        return [
            'amount' => $amount,
            'price' => $amount !== null ? ProductPrice::format($amount)."\u{00A0}₫" : '',
            'was' => $was,
            'state' => $state,
            'stock' => $stock,
        ];
    }
}
