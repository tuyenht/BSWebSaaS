<?php

declare(strict_types=1);

namespace App\Modules\Import\WordPress;

/**
 * Pages in the order they can be written: a parent before its children, otherwise as given. Pages that are
 * each other's parent are left out and named in `loops`; `outsideParents` are parents not among the pages.
 */
final readonly class PageOrder
{
    /**
     * @param  list<WpItem>  $ordered
     * @param  list<int>  $loops
     * @param  list<int>  $outsideParents
     */
    private function __construct(
        public array $ordered,
        public array $loops,
        public array $outsideParents,
    ) {}

    /** @param list<WpItem> $pages */
    public static function of(array $pages): self
    {
        $byId = [];
        foreach ($pages as $page) {
            $byId[$page->id] ??= $page;
        }

        $done = [];
        $ordered = [];
        $loops = [];
        $outside = [];
        foreach ($byId as $id => $page) {
            // up to the first ancestor already placed, not given, or met before on this way up
            $way = [];
            while ($id !== 0 && isset($byId[$id]) && ! isset($done[$id]) && ! isset($way[$id])) {
                $way[$id] = count($way);
                $id = $byId[$id]->parentId;
            }
            if ($id !== 0 && ! isset($byId[$id])) {
                $outside[$id] = true;
            }
            $loopFrom = $way[$id] ?? count($way);
            foreach (array_reverse(array_keys($way)) as $back => $member) {
                $done[$member] = true;
                if (count($way) - 1 - $back >= $loopFrom) {
                    $loops[] = $member;
                } else {
                    $ordered[] = $byId[$member];
                }
            }
        }
        sort($loops);

        return new self($ordered, $loops, array_keys($outside));
    }
}
