<?php

declare(strict_types=1);

namespace App\Modules\Cms\Navigation;

use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\MenuItemTranslation;

/**
 * Which top-level row of a menu written anew is the same group of links as one it had before, told by what
 * the row is (where it leads, its name, the rows under it) and never by its place. A group that cannot be
 * told from another one has no match: a footer that finds no group is better than one that shows another.
 * Pure: no query.
 *
 * @phpstan-type Group array{link: string, leads: bool, names: list<string>, under: string}
 */
final class MenuGroupMatch
{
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

        $beforeSigns = array_map(self::signs(...), $before);
        $nowSigns = array_map(self::signs(...), $now);
        foreach (['name and link', 'link', 'name', 'under'] as $kind) {
            $was = self::alone($beforeSigns, $kind);
            foreach (self::alone($nowSigns, $kind) as $key => $id) {
                if (isset($was[$key]) && ! isset($pairs[$id]) && ! in_array($was[$key], $pairs, true)) {
                    $pairs[$id] = $was[$key];
                }
            }
        }

        return $pairs;
    }

    /**
     * What a group can be told by, the surest first.
     *
     * @param  Group  $group
     * @return array{'name and link': list<string>, link: list<string>, name: list<string>, under: list<string>}
     */
    private static function signs(array $group): array
    {
        return [
            'name and link' => array_map(static fn (string $name): string => $group['link'].$name, $group['names']),
            'link' => $group['leads'] ? [$group['link']] : [],
            'name' => $group['names'],
            'under' => $group['under'] === '' ? [] : [$group['under']],
        ];
    }

    /**
     * The groups by a sign of this kind that only they have.
     *
     * @param  array<int, array{'name and link': list<string>, link: list<string>, name: list<string>, under: list<string>}>  $signs  by group
     * @param  'name and link'|'link'|'name'|'under'  $kind
     * @return array<string, int>
     */
    private static function alone(array $signs, string $kind): array
    {
        $ids = [];
        foreach ($signs as $id => $of) {
            foreach ($of[$kind] as $sign) {
                $ids[$sign][] = $id;
            }
        }

        return array_map(static fn (array $found): int => $found[0], array_filter($ids, static fn (array $found): bool => count($found) === 1));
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
