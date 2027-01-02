<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Search;

use App\Modules\Catalog\Support\ProductIndexLink;
use App\Modules\Cms\Routing\ResolvedCategory;
use App\Modules\Cms\Routing\RouteResolver;
use App\Modules\Storefront\Support\ListPage;

/**
 * The product group a search is kept to (`danh-muc` in the search page's address): a category under the
 * products section whose page a visitor can open in the page's language. Not every group the "Sản phẩm" tab
 * of the phone menu lists: on a page of another language that tab also shows a group that has a page in the
 * website's default language only, and such a group is none here. Named by that page's path in that language
 * as the site's routes store it, without the first slash and without the language prefix (`san-pham/khuon`),
 * never by an id.
 *
 * Anything else is no group, and the search is the whole one: an unknown path, one of another language or
 * website, a category with no page or one the website's plan hides, the products section itself, a post,
 * an array, a text too long to be a path. Nothing is read when nothing was sent.
 */
final readonly class ProductGroup
{
    /** The group's name in the address. */
    public const string PARAMETER = 'danh-muc';

    /** Longest path a route holds, in characters. */
    private const int MAX_LENGTH = 255;

    private function __construct(
        public int $id,
        public string $value,
    ) {}

    /** The name of the group whose page has this path (without the language prefix, as the routes store it). */
    public static function named(string $path): string
    {
        return trim(strtolower($path), '/');   // as the storefront reads a page's own address
    }

    public static function from(mixed $raw, string $locale): ?self
    {
        // letters of any script, digits, marks, dashes and slashes: nothing the database would refuse as text
        if (! is_string($raw) || preg_match('#^[\p{L}\p{M}\p{N}/_.-]{1,'.self::MAX_LENGTH.'}$#Du', $raw) !== 1) {
            return null;
        }
        $value = self::named($raw);
        // asked for at the call: each belongs to the request and its site
        $root = $value === '' ? null : app(ProductIndexLink::class)->catalogRoot();
        if ($root === null) {
            return null;
        }
        $found = app(RouteResolver::class)->resolve($locale, '/'.$value);

        return $found instanceof ResolvedCategory && app(ListPage::class)->isUnder($found->taxonomy, $root)
            ? new self($found->taxonomy->id, $value)
            : null;
    }
}
