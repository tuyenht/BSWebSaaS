<?php

declare(strict_types=1);

namespace App\Modules\Import\Data;

use App\Modules\Import\Enums\ImportOutcome;

/**
 * What one import call did, item by item in the caller's order. A trial says so (`trial`, `notice`), has
 * no run (`runUlid` null) and tells what an import would do now. Names rows by their ulid only.
 * `withoutAlt` counts the pictures of the call that have no description on the old website. `goesOn`, for
 * pictures: whether the same call sent again gets further. A caller sends it again only while it is true, and
 * so comes to an end. Null for pages, posts and redirects, which do not say it.
 */
final readonly class ImportReport
{
    /** The sentence a trial opens with; null for a real import. */
    public ?string $notice;

    /** @param  list<ImportItemResult>  $items */
    public function __construct(
        public bool $trial,
        public ?string $runUlid,
        public array $items,
        public int $withoutAlt = 0,
        public ?bool $goesOn = null,
    ) {
        $this->notice = $trial ? (string) __('import.trial_notice') : null;
    }

    public function count(ImportOutcome $outcome): int
    {
        return count(array_filter($this->items, static fn (ImportItemResult $item): bool => $item->outcome === $outcome));
    }
}
