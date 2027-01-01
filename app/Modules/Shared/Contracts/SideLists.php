<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/**
 * The lists of links a block may show beside its pictures: the website's product categories, or one of
 * its menus. Read from the website's own data at each draw, so a renamed category or a moved menu row
 * shows at once. Lives in Shared\Contracts so the Theme draws them without depending on the modules that
 * own them (acyclic boundary). `device` says where a link shows: `all`, `desktop` or `phone`. Every answer is the current site's only.
 *
 * @phpstan-type SideLink array{label: string, url: string, blank: bool, device: string}
 * @phpstan-type SideRow array{label: string, url: string, blank: bool, device: string, cover: int|null, children: list<SideLink>}
 */
interface SideLists
{
    /**
     * The first level of product categories, each with the level under it, and the address of the whole
     * product list. Null when the website has no product list or no category in it.
     *
     * @return array{rows: list<SideRow>, all: string|null}|null
     */
    public function productCategories(string $locale): ?array;

    /**
     * The rows of one menu, named by its ulid, each with the level under it. Null when there is no such
     * menu on this website or nothing in it leads anywhere.
     *
     * @return array{rows: list<SideRow>, all: string|null}|null
     */
    public function menu(string $ulid, string $locale): ?array;
}
