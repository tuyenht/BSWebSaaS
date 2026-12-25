<?php

declare(strict_types=1);

namespace App\Modules\Import\WordPress;

/**
 * Which items are one text in several languages. A group is everything its members' translation lists
 * name, so a list that leaves one out still pairs it. When the lists contradict each other (two items for
 * one language, or one item in two languages) the whole group is `mismatched` and a person decides.
 * An item without a language is in no group. An id below 1 names no item and is left out.
 */
final readonly class TranslationGroups
{
    /**
     * @param  list<array<string, int>>  $groups  language => item id
     * @param  list<list<int>>  $mismatched  the item ids of each group that contradicts itself
     */
    private function __construct(
        public array $groups,
        public array $mismatched,
    ) {}

    /** @param list<WpItem> $items */
    public static function of(array $items): self
    {
        $parent = [];
        $claims = [];
        $root = static function (int $id) use (&$parent): int {
            $parent[$id] ??= $id;
            while ($parent[$id] !== $id) {
                $parent[$id] = $parent[$parent[$id]];
                $id = $parent[$id];
            }

            return $id;
        };
        foreach ($items as $item) {
            $listed = [];
            foreach ($item->translations as $language => $id) {
                $listed[] = [$language, $id];
            }
            if ($item->language !== null && $item->language !== '') {
                $listed[] = [$item->language, $item->id];
            }
            foreach ($listed as [$language, $id]) {
                if ($id < 1) {
                    continue;
                }
                $claims[] = [$language, $id];
                $from = $root($id);
                $parent[$from] = $root($item->id);
            }
        }

        $languages = [];
        $ids = [];
        foreach ($claims as [$language, $id]) {
            $group = $root($id);
            $languages[$group][$language][$id] = true;
            $ids[$group][$id][$language] = true;
        }

        $groups = [];
        $mismatched = [];
        foreach ($languages as $group => $byLanguage) {
            $contradicts = max(0, ...array_values(array_map(count(...), $byLanguage))) > 1
                || max(0, ...array_values(array_map(count(...), $ids[$group]))) > 1;
            if ($contradicts) {
                $mismatched[] = array_keys($ids[$group]);
            } else {
                $groups[] = array_map(static fn (array $of): int => (int) array_key_first($of), $byLanguage);
            }
        }

        return new self($groups, $mismatched);
    }
}
