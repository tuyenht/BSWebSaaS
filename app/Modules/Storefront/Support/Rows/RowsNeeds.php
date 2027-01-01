<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support\Rows;

use App\Modules\Theme\Chrome\Rows\ChromeItem;
use App\Modules\Theme\Chrome\Rows\ChromeRows;
use App\Modules\Theme\Chrome\Rows\ItemType;
use App\Modules\Theme\Components\ButtonLink;

/**
 * What the rows of a header and a footer point at, so RowsData looks up each kind once for both of
 * them, and nothing of a kind no item uses. Pure: no query.
 */
final readonly class RowsNeeds
{
    /**
     * @param  list<string>  $menus  the codes of the groups of links
     * @param  list<string>  $pictures  media ulids, in upper case
     * @param  list<string>  $pages  the ulids of the pages opened by a button, a link or a picture
     * @param  list<string>  $files  the media ulids of the files they open, in upper case
     */
    private function __construct(public array $menus, public array $pictures, public array $pages, public array $files) {}

    public static function of(?ChromeRows ...$parts): self
    {
        $menus = $pictures = $pages = $files = [];
        foreach (self::items(...$parts) as $item) {
            if ($item->type === ItemType::Menu) {
                $menus[] = $item->pick;
            }
            foreach ($item->pics as $picture) {
                $pictures[] = strtoupper($picture);
            }
            $page = $item->do['page'] ?? null;
            if (($item->do['k'] ?? null) === 'page' && is_string($page)) {
                $pages[] = $page;
            }
            $file = ($item->do['k'] ?? null) === 'file' ? ButtonLink::fileRef($item->do ?? []) : null;
            if ($file !== null) {
                $files[] = $file;
            }
        }

        return new self(...array_map(static fn (array $list): array => array_values(array_unique($list)), [$menus, $pictures, $pages, $files]));
    }

    /** @return list<ChromeItem> */
    private static function items(?ChromeRows ...$parts): array
    {
        $items = [];
        foreach ($parts as $part) {
            foreach ([...($part->rows ?? []), ...array_filter([$part?->phoneRow])] as $row) {
                array_push($items, ...array_merge(...$row->cells));
            }
            array_push($items, ...($part->drawer ?? []));
        }

        return $items;
    }
}
