<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

/**
 * One item as it is drawn: its words already in the page's language, those of a shared item already
 * brought in. Fields its kind does not have stay at null, '' or []. What it points at (`pick`, `pics`,
 * the page in `do`) may be gone: whoever draws it looks it up and leaves the item out. Not a phone
 * number: when the one picked is gone, the main number of the company information is shown instead.
 */
final readonly class ChromeItem
{
    /**
     * @param  string  $dev  all, desk or phone
     * @param  string|null  $style  one of ItemType::styles()
     * @param  array<string, mixed>|null  $do  a ButtonLink value; tel, zalo or mail without its number or address = the one of the company information
     * @param  string|null  $icon  a glyph of theme::partials.sf-icon
     * @param  string  $pick  what it points at, '' for a kind that points at nothing; for a phone number main, all or the code of one (one that is gone = main)
     * @param  list<string>  $pics  media ulids
     * @param  list<string>  $lines  RowOptions::CONTACT_LINES, in the order they are shown
     * @param  bool  $home  the menu's first item, the home page, is an icon
     * @param  bool  $byCategory  the search box lets a product category be chosen first
     */
    public function __construct(
        public string $id,
        public ItemType $type,
        public string $dev,
        public ?string $style,
        public ?string $size,
        public ?string $text,
        public ?array $do,
        public ?string $icon,
        public string $pick,
        public array $pics,
        public array $lines,
        public bool $home,
        public bool $byCategory,
    ) {}
}
