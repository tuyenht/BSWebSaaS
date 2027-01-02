<?php

declare(strict_types=1);

namespace App\Modules\Cms\Navigation;

use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\MenuItemTranslation;

/**
 * Which top-level row of a menu written anew is the same group of links as one it had before, told by what
 * the row is (where it leads, its name, the rows under it) and never by its place. A group that cannot be
 * told from another one, or that one sign takes for one group and one for another, has no match: a footer that
 * finds no group is better than one that shows another. Pure: no query.
 *
 * @phpstan-type Group array{link: string, leads: bool, names: list<string>, under: string}
 */
final class MenuGroupMatch
{
    /** What two groups can have alike; a set of them is their sum. */
    private const int LINK = 1;

    private const int NAME = 2;

    private const int UNDER = 4;

    /**
     * @param  array<int, MenuItem>  $rows  every row of the menu by its id, in the menu's order, with its labels
     * @param  list<int>  $ids  the rows to tell
     * @return array<int, Group> the same ids
     */
    public static function describe(array $rows, array $ids): array
    {
        $children = [];
        foreach ($rows as $row) {
            if ($row->parent_id !== null && ($row->deleted_at === null || ($rows[$row->parent_id] ?? null)?->deleted_at !== null)) {
                $children[$row->parent_id][] = $row;
            }
        }
        $groups = [];
        foreach ($ids as $id) {
            $row = $rows[$id];
            $groups[$id] = [
                'link' => self::link($row),
                // a label that goes nowhere is told by its name and what is under it
                'leads' => $row->dynamic_key !== 'group' && ! str_starts_with($row->url ?? '', '#'),
                'names' => self::names($row),
                'under' => self::under($children, $id, 1),
            ];
        }

        return $groups;
    }

    /**
     * Groups alike in everything are the same. Then a group is the one it has the most alike with, when no sign
     * says it is another one: its link, its name (in any language) and the rows under it must all agree or be
     * held by no other. Name and rows together stand against a link that was given to another group. A link
     * alone is enough only when nothing is under either group.
     *
     * @param  array<int, Group>  $before
     * @param  array<int, Group>  $now
     * @return array<int, int> the id of a row now → the id it had before; a row that is new has none
     */
    public static function pairs(array $before, array $now): array
    {
        $pairs = [];
        $same = [];
        foreach ($before as $id => $group) {
            $same[serialize($group)][] = $id;
        }
        foreach ($now as $id => $group) {
            $key = serialize($group);
            if (($same[$key] ?? []) !== []) {
                $pairs[$id] = array_shift($same[$key]);   // rows alike in everything: either one is the same group
            }
        }

        $holders = [];
        foreach ($before as $id => $group) {
            foreach (self::signs($group) as [$kind, $sign]) {
                $holders[$kind][$sign][] = $id;
            }
        }
        $settled = array_flip($pairs);
        $ofNow = [];      // how many groups of before have this set of signs alike with the row, [open, settled]
        $ofBefore = [];   // the same the other way round
        $found = [];      // the last open group of before with this set
        foreach ($now as $id => $group) {
            $alike = [];
            foreach (self::signs($group) as [$kind, $sign]) {
                foreach ($holders[$kind][$sign] ?? [] as $was) {
                    $alike[$was] = ($alike[$was] ?? 0) | $kind;
                }
            }
            foreach ($alike as $was => $set) {
                $side = isset($settled[$was]) ? 1 : 0;
                $ofNow[$id][$side][$set] = ($ofNow[$id][$side][$set] ?? 0) + 1;
                $side = isset($pairs[$id]) ? 1 : 0;
                $ofBefore[$was][$side][$set] = ($ofBefore[$was][$side][$set] ?? 0) + 1;
                if (! isset($settled[$was])) {
                    $found[$id][$set] = $was;
                }
            }
        }

        foreach (array_diff_key($now, $pairs) as $id => $group) {
            $set = self::telling($ofNow[$id][0] ?? [], $ofNow[$id][1] ?? []);
            $was = $set === null ? null : $found[$id][$set] ?? null;
            if ($was === null || self::telling($ofBefore[$was][0] ?? [], $ofBefore[$was][1] ?? []) !== $set) {
                continue;
            }
            if ($set !== self::LINK || ($group['under'] === '' && $before[$was]['under'] === '')) {
                $pairs[$id] = $was;
            }
        }

        return $pairs;
    }

    /**
     * The set of signs by which a group is one other group and no second one, if there is one.
     *
     * @param  array<int, int>  $open  set of signs → how many groups without a match have it alike with this one
     * @param  array<int, int>  $settled  the same for the groups that have their match: they cannot be this one, but what they hold too tells nothing
     */
    private static function telling(array $open, array $settled): ?int
    {
        $sure = self::NAME | self::UNDER;
        foreach ($open as $set => $count) {
            $tells = $count === 1;
            foreach (array_keys($open) as $other) {
                $tells = $tells && ($other === $set || ($other & $set) === $other || (($set & $sure) === $sure && ($other & $sure) !== $sure));
            }
            foreach (array_keys($settled) as $other) {
                $tells = $tells && ($other & $set) !== $set;
            }
            if ($tells) {
                return $set;
            }
        }

        return null;
    }

    /**
     * What a group can be told by.
     *
     * @param  Group  $group
     * @return list<array{int, string}> the kind of sign and the sign
     */
    private static function signs(array $group): array
    {
        $signs = array_map(static fn (string $name): array => [self::NAME, $name], $group['names']);
        if ($group['leads']) {
            $signs[] = [self::LINK, $group['link']];
        }
        if ($group['under'] !== '') {
            $signs[] = [self::UNDER, $group['under']];
        }

        return $signs;
    }

    private static function link(MenuItem $row): string
    {
        return serialize([$row->link_type, $row->routable_type, (string) $row->routable_id, $row->url, $row->dynamic_key]);
    }

    /** @return list<string> the name in each language it has one */
    private static function names(MenuItem $row): array
    {
        $names = $row->translations
            ->filter(static fn (MenuItemTranslation $label): bool => trim((string) $label->label) !== '')
            ->map(static fn (MenuItemTranslation $label): string => $label->locale.':'.mb_strtolower(trim((string) $label->label)))->all();
        sort($names);

        return $names;
    }

    /**
     * @param  array<int, list<MenuItem>>  $children
     * @return string '' when nothing is under it
     */
    private static function under(array $children, int $id, int $depth): string
    {
        if ($depth > MenuRules::MAX_DEPTH || ! isset($children[$id])) {
            return '';
        }

        return serialize(array_map(static fn (MenuItem $row): array => [self::link($row), self::names($row), self::under($children, $row->id, $depth + 1)], $children[$id]));
    }
}
