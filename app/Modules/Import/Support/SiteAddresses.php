<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Chrome\StorefrontChrome;
use App\Modules\Theme\Theming\StorefrontSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * What stands at the current website's addresses now, asked for a whole list in one read each: the
 * addresses a page answers at, and those a redirect in service starts from. An address is a language and
 * a path as `routes` and `redirects` keep it (RedirectBook::oldPath). Holds no state.
 */
final readonly class SiteAddresses
{
    public function __construct(private SiteLocale $locales, private StorefrontSettings $settings) {}

    /**
     * Where the storefront looks for $path when a visitor opens it: a path of the default language that
     * starts with a language visitors can open («/en/about») is that language's page.
     *
     * @return array{0: string, 1: string} language, path
     */
    public function place(string $locale, string $path): array
    {
        $default = $this->locales->default();
        $parts = explode('/', ltrim($path, '/'), 2);
        if ($locale !== $default || ($parts[0] !== $default && ! $this->locales->isPublic($parts[0]))) {
            return [$locale, $path];
        }

        return [$parts[0], '/'.($parts[1] ?? '')];
    }

    /**
     * Those of $places a page answers at: a published page or post (not past its end time, the Home page
     * aside), a category, a tag a published post carries, a published product not past its end time, each
     * with its text in that language, or the website's search page while search is on. The address of a
     * draft, or of an item taken down or in the Trash, is not one.
     * Whether visitors may open the language yet is not asked.
     *
     * @param  list<array{0: string, 1: string}>  $places  language, path
     * @return array<string, true> by key()
     */
    public function live(array $places): array
    {
        if ($places === []) {
            return [];
        }
        $published = static fn (string $table): callable => static fn (Builder $text) => $text
            ->whereColumn($table.'.locale', 'routes.locale')->where($table.'.status', 'published');
        $found = self::at(SiteRoute::query(), 'path', $places)
            ->where(static fn (Builder $target) => $target
                ->whereHas('entry', static fn (Builder $entry) => $entry
                    ->where('status', 'published')
                    ->where(static fn (Builder $end) => $end->whereNull('expires_at')->orWhere('expires_at', '>', now())->orWhereRaw("routes.path = '/'"))
                    ->whereHas('translations', $published('entry_translations')))
                ->orWhereHas('taxonomy', static fn (Builder $taxonomy) => $taxonomy
                    ->whereHas('translations', static fn (Builder $text) => $text->whereColumn('taxonomy_translations.locale', 'routes.locale'))
                    ->where(static fn (Builder $kind) => $kind
                        ->where('vocabulary', '!=', Taxonomy::TAG)
                        ->orWhereExists(Entry::query()
                            ->join('entry_taxonomies as tagged', static fn (JoinClause $join) => $join
                                ->on('tagged.entry_id', '=', 'entries.id')->on('tagged.site_id', '=', 'entries.site_id'))
                            ->whereColumn('tagged.taxonomy_id', 'taxonomies.id')
                            ->where('tagged.position', '>=', Entry::FACET_POSITION_BASE)
                            ->where('entries.type', 'post')
                            ->where('entries.status', 'published')
                            ->whereHas('translations', $published('entry_translations'))
                            ->toBase())))
                ->orWhereExists(Product::query()->whereColumn('products.id', 'routes.product_id')->where('status', 'published')
                    ->where(static fn (Builder $end) => $end->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                    ->whereHas('translations', static fn (Builder $text) => $text->whereColumn('product_translations.locale', 'routes.locale'))->toBase()))
            ->get(['locale', 'path']);

        $live = [];
        foreach ($found as $route) {
            $live[self::key($route->locale, $route->path)] = true;
        }
        $search = array_filter($places, static fn (array $place): bool => $place[1] === PathBuilder::SEARCH_PATH);
        if ($search !== [] && StorefrontChrome::searchOn($this->settings->get('storefront', 'header'))) {
            foreach ($search as $place) {
                $live[self::key(...$place)] = true;
            }
        }

        return $live;
    }

    /**
     * Those of $places a redirect in service (not in the Trash) starts from.
     *
     * @param  list<array{0: string, 1: string}>  $places  language, path
     * @return array<string, true> by key()
     */
    public function redirected(array $places): array
    {
        if ($places === []) {
            return [];
        }
        $held = [];
        foreach (self::at(Redirect::query(), 'from_path', $places)->get(['locale', 'from_path']) as $redirect) {
            $held[self::key($redirect->locale, $redirect->from_path)] = true;
        }

        return $held;
    }

    public static function key(string $locale, string $path): string
    {
        return $locale.' '.$path;
    }

    /**
     * @template TModel of SiteRoute|Redirect
     *
     * @param  Builder<TModel>  $query
     * @param  non-empty-list<array{0: string, 1: string}>  $places
     * @return Builder<TModel>
     */
    private static function at(Builder $query, string $column, array $places): Builder
    {
        $paths = [];
        foreach ($places as [$locale, $path]) {
            $paths[$locale][$path] = $path;
        }

        return $query->where(static function (Builder $any) use ($column, $paths): void {
            foreach ($paths as $locale => $list) {
                $any->orWhere(static fn (Builder $one) => $one->where('locale', (string) $locale)->whereIn($column, array_values($list)));
            }
        });
    }
}
