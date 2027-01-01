<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Cms\Navigation\MenuResolver;
use App\Modules\Shared\Contracts\SideLists;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;

/**
 * The list beside the home slider: the product categories the phone menu's «Sản phẩm» tab shows
 * (DrawerProducts, read once for both), or a menu in the page's language (MenuResolver).
 */
final readonly class SliderSideLists implements SideLists
{
    public function __construct(
        private DrawerProducts $products,
        private MenuResolver $menus,
        private SiteLocale $locales,
    ) {}

    public function productCategories(string $locale): ?array
    {
        $branch = $this->products->branch($locale, $this->locales->default());

        return $branch === null ? null : ['rows' => self::rows($branch['items']), 'all' => $branch['url']];
    }

    public function menu(string $ulid, string $locale): ?array
    {
        // The website's details the page's header has read already (PageChrome), for a row that calls or writes.
        $contact = Cast::arr(request()->attributes->get('sf_brand'));
        $rows = self::rows($this->menus->one($ulid, $locale, $this->locales->default(), $contact));

        return $rows === [] ? null : ['rows' => $rows, 'all' => null];
    }

    /**
     * @param  array<mixed>  $nodes
     * @return list<array{label: string, url: string, blank: bool, device: string, cover: int|null, children: list<array{label: string, url: string, blank: bool, device: string}>}>
     */
    private static function rows(array $nodes): array
    {
        $rows = [];
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            $children = [];
            foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
                // a heading that leads nowhere has no place in a list of links
                if (is_array($child) && self::leads($child)) {
                    $children[] = self::link($child);
                }
            }
            if (self::leads($node) || $children !== []) {
                $row = self::link($node);
                $kinds = array_values(array_unique(array_column($children, 'device')));
                // a heading over nothing is no row: it shows where its links do, and nowhere when they never meet
                if (! self::leads($node) && count($kinds) === 1 && $kinds[0] !== 'all') {
                    if (! in_array($row['device'], ['all', $kinds[0]], true)) {
                        continue;
                    }
                    $row['device'] = $kinds[0];
                }
                $rows[] = $row + ['cover' => is_int($node['cover'] ?? null) ? $node['cover'] : null, 'children' => $children];
            }
        }

        return $rows;
    }

    /** @param  array<mixed>  $node */
    private static function leads(array $node): bool
    {
        return ! in_array($node['url'] ?? '#', ['#', ''], true);
    }

    /**
     * @param  array<mixed>  $node
     * @return array{label: string, url: string, blank: bool, device: string}
     */
    private static function link(array $node): array
    {
        return [
            'label' => Cast::string($node['label'] ?? ''),
            'url' => Cast::string($node['url'] ?? '#'),
            'blank' => data_get($node, 'attrs.target') === '_blank',
            'device' => Cast::string($node['device'] ?? 'all'),
        ];
    }
}
