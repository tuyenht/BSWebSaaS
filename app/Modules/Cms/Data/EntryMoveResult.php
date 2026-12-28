<?php

declare(strict_types=1);

namespace App\Modules\Cms\Data;

/**
 * What a move of a post to another content section did (MoveEntryToSection): the section and main
 * category it is filed under now, the status it ended at, how many of its addresses moved (each one
 * with a 301 from the old one; 0 when the address does not depend on the section), and whether it
 * was sent for review because the new section runs an approval workflow.
 */
final readonly class EntryMoveResult
{
    public function __construct(
        public string $section,
        public int $categoryId,
        public string $status,
        public int $routesMoved,
        public bool $submitted,
    ) {}
}
