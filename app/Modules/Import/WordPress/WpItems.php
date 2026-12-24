<?php

declare(strict_types=1);

namespace App\Modules\Import\WordPress;

/** What one question to an old website gave: the items that could be read, and what could not. */
final readonly class WpItems
{
    /**
     * @param  list<WpItem>  $items
     * @param  list<array{id: int|null, field: string}>  $problems  entries left out, and the first field that is not
     *                                                              what WordPress gives («protected»: behind a password)
     * @param  list<int>  $missing  ids asked for that the old website does not show
     * @param  list<int>  $withoutCover  ids of items here that have a cover whose address could not be read
     * @param  int|null  $total  items of this type on the old website, when it says so
     */
    public function __construct(
        public array $items,
        public array $problems = [],
        public array $missing = [],
        public array $withoutCover = [],
        public ?int $total = null,
    ) {}
}
