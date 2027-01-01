<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

/**
 * One row as it is drawn. A header row and the phone row have three cells (left, middle, right), a
 * footer row one to five; a cell may be empty.
 */
final readonly class ChromeRow
{
    /**
     * @param  string  $bg  light, soft, brand, dark or hot (`second` is already `brand` here)
     * @param  string  $dev  all, desk or phone; desk for a header row with the logo or the menu, which the phone row replaces
     * @param  bool  $sticky  stays while the page scrolls: one header row at most, and the phone row with it
     * @param  bool  $over  lies over the page's first picture: the last header row only, and the phone row with it
     * @param  list<list<ChromeItem>>  $cells
     */
    public function __construct(
        public string $id,
        public string $bg,
        public string $height,
        public string $dev,
        public bool $sticky,
        public bool $over,
        public string $columns,
        public string $titles,
        public array $cells,
    ) {}

    public function isEmpty(): bool
    {
        return array_filter($this->cells) === [];
    }
}
