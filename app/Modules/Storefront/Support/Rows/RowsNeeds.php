<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support\Rows;

use App\Modules\Theme\Chrome\Rows\ChromeItem;
use App\Modules\Theme\Chrome\Rows\ChromeRow;
use App\Modules\Theme\Chrome\Rows\ChromeRows;
use App\Modules\Theme\Chrome\Rows\ItemType;
use App\Modules\Theme\Chrome\Rows\RowOptions;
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
     * @param  array<string, string>  $blocks  item id → the ulid of the shared block it shows
     * @param  array<string, string>  $forms  item id → the ulid of the form it shows
     * @param  bool  $products  the groups of products are listed, or a search box offers them
     */
    private function __construct(public array $menus, public array $pictures, public array $pages, public array $files, public array $blocks, public array $forms, public bool $products) {}

    public static function of(?ChromeRows ...$parts): self
    {
        $menus = $pictures = $pages = $files = $blocks = $forms = [];
        $products = false;
        foreach ($parts as $part) {
            $policies = $part->copyright->links ?? '';
            if ($policies !== '') {
                $menus[] = $policies;
            }
        }
        foreach (self::items(...$parts) as $item) {
            if ($item->type === ItemType::Menu) {
                $menus[] = $item->pick;
            } elseif ($item->type === ItemType::Block) {
                $blocks[$item->id] = $item->pick;
            } elseif ($item->type === ItemType::Form) {
                $forms[$item->id] = $item->pick;
            } elseif ($item->type === ItemType::Categories || ($item->type === ItemType::SearchBox && $item->byCategory)) {
                $products = true;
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

        [$menus, $pictures, $pages, $files] = array_map(static fn (array $list): array => array_values(array_unique($list)), [$menus, $pictures, $pages, $files]);

        return new self($menus, $pictures, $pages, $files, $blocks, $forms, $products);
    }

    /**
     * The same with what a notice opens.
     *
     * @param  array<string, mixed>|null  $do  a ButtonLink value
     */
    public function opening(?array $do): self
    {
        $page = ($do['k'] ?? null) === 'page' && is_string($do['page'] ?? null) ? [$do['page']] : [];
        $file = ($do['k'] ?? null) === 'file' ? ButtonLink::fileRef($do) : null;

        return new self(
            $this->menus, $this->pictures, array_values(array_unique([...$this->pages, ...$page])),
            array_values(array_unique([...$this->files, ...($file === null ? [] : [$file])])), $this->blocks, $this->forms, $this->products,
        );
    }

    /** Whether any screen shows the item: one kept for phones in a row kept for computers (or the other way) is on none. */
    public static function shown(ChromeRow $row, ChromeItem $item): bool
    {
        return RowOptions::meet($row->dev, $item->dev);
    }

    /** @return list<ChromeItem> */
    private static function items(?ChromeRows ...$parts): array
    {
        $items = [];
        foreach ($parts as $part) {
            foreach ([...($part->rows ?? []), ...array_filter([$part?->phoneRow])] as $row) {
                array_push($items, ...array_filter(array_merge(...$row->cells), static fn (ChromeItem $item): bool => self::shown($row, $item)));
            }
            array_push($items, ...($part->drawer ?? []));
        }

        return $items;
    }
}
