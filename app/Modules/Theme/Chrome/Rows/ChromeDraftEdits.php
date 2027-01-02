<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

use App\Modules\Shared\Support\Cast;

/**
 * Everything a person does to the rows of a draft, one step at a time. Each step gives back a new draft, or
 * the first thing RowsParser finds wrong with it: a limit, a place an item may not sit in, an item that can be there
 * only once. So a step is refused for exactly what a save would be refused for, and a refused step changes
 * nothing. Words still missing in the default language do not hold a step up (the save says so), unless the
 * item would be lost for it. A cell is named by the id of its row and its number from 0; the phone menu is the row
 * ChromeDraft::DRAWER with one cell. Pure.
 */
final class ChromeDraftEdits
{
    /** What can be chosen of a row; the cells and the id are not among them. */
    private const array ROW_OPTIONS = ['bg', 'h', 'dev', 'sticky', 'over', 'w', 'ts'];

    /** The words of an item and what they open: kept once, whatever number of items show them. */
    private const array SHARED = ['text', 'do', 'ico'];

    /** The items of the right cell of a phone row before the next one goes to the phone menu. */
    private const int PHONE_CELL = 2;

    /**
     * @param  string  $part  anything else is refused
     * @param  array<string, mixed>  $options  ROW_OPTIONS
     * @param  int|null  $at  before this row; null = the last
     * @param  int  $columns  of a footer row
     */
    public static function addRow(ChromeDraft $draft, string $part, array $options = [], ?int $at = null, int $columns = 1): ChromeDraft|RowsProblem
    {
        if ($part !== 'header' && $part !== 'footer') {
            return new RowsProblem(RowsFault::Shape, $part);
        }
        $value = $draft->{$part};
        if (! is_array($value)) {
            return new RowsProblem(RowsFault::Gone, $part);
        }
        $rows = self::rows($value);
        $cells = array_fill(0, $part === 'header' ? RowOptions::HEADER_CELLS : max(1, min($columns, RowOptions::FOOTER_COLUMNS + 1)), []);
        $at = max(0, min($at ?? count($rows), count($rows)));
        array_splice($rows, $at, 0, [[...self::options($options), 'id' => self::freeId($value, 'r'), 'cells' => $cells]]);

        return self::sticking(self::settled($draft, $part, [...$value, 'rows' => $rows]), $part, $at, $options);
    }

    /** @param  string  $part  anything else is refused */
    public static function moveRow(ChromeDraft $draft, string $part, string $row, int $to): ChromeDraft|RowsProblem
    {
        if ($part !== 'header' && $part !== 'footer') {
            return new RowsProblem(RowsFault::Shape, $part);
        }
        [$value, $at] = self::row($draft, $part, $row);
        if ($at === null) {
            return new RowsProblem(RowsFault::Gone, "{$part}.{$row}");
        }
        $rows = self::rows($value);
        $moved = array_splice($rows, $at, 1);
        array_splice($rows, max(0, min($to, count($rows))), 0, $moved);

        return self::settled($draft, $part, [...$value, 'rows' => $rows]);
    }

    /**
     * The row with everything in it; words another item shows too stay with that one.
     *
     * @param  string  $part  anything else is refused
     */
    public static function removeRow(ChromeDraft $draft, string $part, string $row): ChromeDraft|RowsProblem
    {
        if ($part !== 'header' && $part !== 'footer') {
            return new RowsProblem(RowsFault::Shape, $part);
        }
        [$value, $at] = self::row($draft, $part, $row);
        if ($at === null) {
            return new RowsProblem(RowsFault::Gone, "{$part}.{$row}");
        }
        $rows = self::rows($value);
        $value = self::without($value, array_column(array_merge(...self::cells($rows[$at])), 'id'));
        $rows = self::rows($value);
        array_splice($rows, $at, 1);

        return self::settled($draft, $part, [...$value, 'rows' => $rows]);
    }

    /**
     * @param  string  $part  anything else is refused
     * @param  array<string, mixed>  $options  only what changes, of ROW_OPTIONS; the phone row has a background alone
     */
    public static function rowOptions(ChromeDraft $draft, string $part, string $row, array $options): ChromeDraft|RowsProblem
    {
        if ($part !== 'header' && $part !== 'footer') {
            return new RowsProblem(RowsFault::Shape, $part);
        }
        $unknown = array_diff(array_keys($options), self::ROW_OPTIONS);
        if ($unknown !== []) {
            return new RowsProblem(RowsFault::UnknownField, implode('.', [$part, $row, reset($unknown)]));
        }
        $value = Cast::arr($draft->{$part});
        $phone = Cast::arr($value['phone_row'] ?? null);
        if ($part === 'header' && ($phone['id'] ?? null) === $row) {
            return self::settled($draft, $part, [...$value, 'phone_row' => [...$phone, ...$options]]);
        }
        [$value, $at] = self::row($draft, $part, $row);
        if ($at === null) {
            return new RowsProblem(RowsFault::Gone, "{$part}.{$row}");
        }
        $rows = self::rows($value);
        if (($options['over'] ?? false) === true && $at !== array_key_last($rows)) {
            return new RowsProblem(RowsFault::Misplaced, "rows.{$at}.over");
        }
        // a row at the top stays there unless the change says otherwise
        $keeps = ['sticky' => array_key_exists('sticky', $options) ? $options['sticky'] : ($rows[$at]['sticky'] ?? false)];
        foreach (array_keys($rows) as $i) {
            if (($options['sticky'] ?? false) === true) {
                unset($rows[$i]['sticky']);   // one row stays at the top: the one chosen last
            }
        }
        $rows[$at] = [...$rows[$at], ...$options];

        return self::sticking(self::settled($draft, $part, self::allSeen([...$value, 'rows' => $rows], $part, $row)), $part, $at, $keeps);
    }

    /**
     * Refuses to keep a row at the top that cannot stay there (one for phones alone): the parser leaves the choice
     * out without a word, and the row that had it would have lost it for nothing.
     *
     * @param  array<string, mixed>  $options  those that were asked for
     */
    private static function sticking(ChromeDraft|RowsProblem $done, string $part, int $at, array $options): ChromeDraft|RowsProblem
    {
        $asked = ($options['sticky'] ?? false) === true && $done instanceof ChromeDraft;

        return $asked && (self::rows(Cast::arr($done->{$part}))[$at]['sticky'] ?? false) !== true ? new RowsProblem(RowsFault::Misplaced, "rows.{$at}.sticky") : $done;
    }

    /** The number of columns of a footer row. What stood in the columns taken away goes to the last one left. */
    public static function columns(ChromeDraft $draft, string $row, int $columns): ChromeDraft|RowsProblem
    {
        [$value, $at] = self::row($draft, 'footer', $row);
        if ($at === null) {
            return new RowsProblem(RowsFault::Gone, "footer.{$row}");
        }
        if ($columns < 1 || $columns > RowOptions::FOOTER_COLUMNS) {
            return new RowsProblem(RowsFault::TooMany, "rows.{$at}.cells", RowOptions::FOOTER_COLUMNS);
        }
        $rows = self::rows($value);
        $cells = self::cells($rows[$at]);
        $kept = array_pad(array_slice($cells, 0, $columns), $columns, []);
        $kept[$columns - 1] = array_merge($kept[$columns - 1], ...array_slice($cells, $columns));
        $rows[$at]['cells'] = $kept;

        return self::settled($draft, 'footer', [...$value, 'rows' => $rows]);
    }

    /**
     * @param  string  $part  anything else is refused
     * @param  array<array-key, mixed>  $item  as it is stored, without an id
     * @param  int|null  $at  before this item of the cell; null = the last
     */
    public static function add(ChromeDraft $draft, string $part, string $row, int $cell, array $item, ?int $at = null): ChromeDraft|RowsProblem
    {
        if ($part !== 'header' && $part !== 'footer') {
            return new RowsProblem(RowsFault::Shape, $part);
        }
        $value = Cast::arr($draft->{$part});

        return self::put($draft, $part, $value, $row, $cell, [...$item, 'id' => self::freeId($value, 'i')], $at);
    }

    /**
     * An item to another cell, or to another place in its own: `$at` counts the items without it. One kept for
     * screens the row is not on is shown on all of the row's.
     *
     * @param  string  $part  anything else is refused
     */
    public static function move(ChromeDraft $draft, string $part, string $item, string $row, int $cell, ?int $at = null): ChromeDraft|RowsProblem
    {
        if ($part !== 'header' && $part !== 'footer') {
            return new RowsProblem(RowsFault::Shape, $part);
        }
        $value = Cast::arr($draft->{$part});
        $moved = self::items($value)[$item] ?? null;
        if ($moved === null) {
            return new RowsProblem(RowsFault::Gone, "{$part}.{$item}");
        }
        $value = self::eachCell($value, static fn (array $cell): array => array_values(array_filter($cell, static fn (array $one): bool => ($one['id'] ?? null) !== $item)));

        return self::put($draft, $part, $value, $row, $cell, $moved, $at);
    }

    /**
     * Words the item shares stay with the next one that shows them.
     *
     * @param  string  $part  anything else is refused
     */
    public static function remove(ChromeDraft $draft, string $part, string $item): ChromeDraft|RowsProblem
    {
        if ($part !== 'header' && $part !== 'footer') {
            return new RowsProblem(RowsFault::Shape, $part);
        }
        $value = Cast::arr($draft->{$part});

        return isset(self::items($value)[$item])
            ? self::settled($draft, $part, self::without($value, [$item]))
            : new RowsProblem(RowsFault::Gone, "{$part}.{$item}");
    }

    /**
     * Shows an item of the header's rows on phones too: in the phone row while its right cell has room, else in
     * the phone menu. A button, a link or a text shares its words, so changing them once changes both. The product
     * groups have a tab of their own in the phone menu.
     */
    public static function toPhone(ChromeDraft $draft, string $item): ChromeDraft|RowsProblem
    {
        $value = Cast::arr($draft->header);
        $own = self::items($value)[$item] ?? null;
        $type = ItemType::tryFrom(Cast::string($own['t'] ?? null));
        if ($own === null || $type === null) {
            return new RowsProblem(RowsFault::Gone, "header.{$item}");
        }
        if ($type === ItemType::Categories) {
            return ChromeDraft::of([...$draft->toArray(), 'menu' => [...$draft->menu, 'drawer_products' => true]], $draft->default) ?? $draft;
        }
        $copy = array_diff_key($own, ['id' => true, 'dev' => true]);
        if ($type->shares()) {
            $copy = [...array_diff_key($copy, array_flip(self::SHARED)), 'ref' => $own['ref'] ?? $item];
        }
        $phone = Cast::arr($value['phone_row'] ?? null);
        $last = RowOptions::HEADER_CELLS - 1;
        $there = count(self::cells($phone)[$last] ?? []);
        if ($type->sitsIn(RowPlace::PhoneRow) && $there < ($type === ItemType::Button ? 1 : self::PHONE_CELL)) {
            return self::add($draft, 'header', Cast::string($phone['id'] ?? null), $last, $copy);
        }

        return self::add($draft, 'header', ChromeDraft::DRAWER, 0, $copy);
    }

    /**
     * A ready-made header or footer in place of the rows. What the website made itself (an item without the
     * template's mark) takes the place of the template's item of its kind, else any cell that may hold it; the items
     * no cell could take are named, so the screen can say what was not kept.
     *
     * @param  string  $part  anything else is refused
     * @return array{draft: ChromeDraft, left: list<array<array-key, mixed>>}|null null = there is no such template
     */
    public static function template(ChromeDraft $draft, string $part, string $key, SiteFacts $site): ?array
    {
        if ($part !== 'header' && $part !== 'footer') {
            return null;
        }
        $current = Cast::arr($draft->{$part});
        $fitted = $part === 'header' ? TemplateFitter::header($key, $site, $current) : TemplateFitter::footer($key, $site, $current);
        if ($fitted === null) {
            return null;
        }
        $next = $draft->with($part, $part === 'footer' ? array_intersect_key($current, ['columns_fallback' => true]) + $fitted : $fitted);
        $left = [];
        // those with words of their own first: one that shares them needs them there
        $mine = array_filter(self::items($current), static fn (array $item): bool => ($item['tpl'] ?? false) !== true);
        uasort($mine, static fn (array $a, array $b): int => isset($a['ref']) <=> isset($b['ref']));
        foreach ($mine as $item) {
            $kept = self::kept($next, $part, $item);
            $next = $kept ?? $next;
            if ($kept === null) {
                $left[] = $item;
            }
        }

        return ['draft' => $next, 'left' => $left];
    }

    /**
     * @param  'header'|'footer'  $part
     * @param  array<array-key, mixed>  $item
     */
    private static function kept(ChromeDraft $draft, string $part, array $item): ?ChromeDraft
    {
        $value = Cast::arr($draft->{$part});
        $alike = array_filter(self::items($value), static fn (array $one): bool => ($one['tpl'] ?? false) === true && $one['t'] === $item['t'] && ! isset($one['ref']));
        $same = array_filter($alike, static fn (array $one): bool => ($one['pick'] ?? null) === ($item['pick'] ?? null));
        $gives = array_key_first($same) ?? array_key_first($alike);
        if ($gives !== null) {
            // whatever shared the words of the template's item now shows those of the website's own
            $done = self::settled($draft, $part, self::eachCell($value, static fn (array $cell, string $row): array => array_map(static fn (array $one): array => match (true) {
                $one['id'] === $gives => self::seen($value, $part, $row, $item),
                ($one['ref'] ?? null) === $gives => [...$one, 'ref' => $item['id']],
                default => $one,
            }, $cell)));
            if ($done instanceof ChromeDraft) {
                return $done;
            }
        }
        foreach (array_reverse(self::rows($value)) as $row) {
            foreach (array_reverse(array_keys(self::cells($row))) as $cell) {
                $done = self::put($draft, $part, $value, Cast::string($row['id'] ?? null), $cell, $item, null);
                if ($done instanceof ChromeDraft) {
                    return $done;
                }
            }
        }

        return null;
    }

    /**
     * @param  'header'|'footer'  $part
     * @param  array<array-key, mixed>  $value
     * @param  array<array-key, mixed>  $item
     */
    private static function put(ChromeDraft $draft, string $part, array $value, string $row, int $cell, array $item, ?int $at): ChromeDraft|RowsProblem
    {
        $place = self::place($value, $part, $row);
        if ($place === null) {
            return new RowsProblem(RowsFault::Gone, "{$part}.{$row}");
        }
        $type = ItemType::tryFrom(Cast::string($item['t'] ?? null));
        if ($type !== null && ! in_array($item['sty'] ?? null, $type->styles($place), true)) {
            unset($item['sty']);   // a look this place does not have
        }
        $item = self::seen($value, $part, $row, $item);
        $found = false;
        $next = self::eachCell($value, static function (array $items, string $in, int $number) use ($row, $cell, $item, $at, &$found): array {
            if ($in === $row && $number === $cell) {
                $found = true;
                array_splice($items, max(0, min($at ?? count($items), count($items))), 0, [$item]);
            }

            return $items;
        });

        return $found ? self::settled($draft, $part, self::allSeen($next, $part, $row)) : new RowsProblem(RowsFault::Gone, "{$part}.{$row}.{$cell}");
    }

    /**
     * Every item of a changed row as seen() has it: what the row now shows on fewer screens may hide another one.
     *
     * @param  'header'|'footer'  $part
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function allSeen(array $value, string $part, string $row): array
    {
        return self::eachCell($value, static fn (array $items, string $in): array => $in === $row
            ? array_map(static fn (array $item): array => self::seen($value, $part, $row, $item), $items)
            : $items);
    }

    /**
     * The item as it goes into this row: without its choice of screens when no screen would show it there.
     *
     * @param  'header'|'footer'  $part
     * @param  array<array-key, mixed>  $value
     * @param  array<array-key, mixed>  $item
     * @return array<array-key, mixed>
     */
    private static function seen(array $value, string $part, string $row, array $item): array
    {
        // the phone menu shows whatever is in it
        $screens = self::place($value, $part, $row) === RowPlace::PhoneRow ? 'phone' : RowOptions::SCREENS[0];
        foreach (self::rows($value) as $one) {
            if (($one['id'] ?? null) === $row) {
                // the phone row stands in for a header row with the logo or the menu, the one brought in now too
                $main = $part === 'header' && array_intersect([ItemType::Logo->value, ItemType::Nav->value], Cast::strings(array_column([...array_merge(...self::cells($one)), $item], 't'))) !== [];
                $screens = $main ? 'desk' : Cast::string($one['dev'] ?? null, RowOptions::SCREENS[0]);
            }
        }

        return RowOptions::meet($screens, Cast::string($item['dev'] ?? null, RowOptions::SCREENS[0])) ? $item : array_diff_key($item, ['dev' => true]);
    }

    /**
     * The draft with this part, when nothing in it is worse than before and no item or row was lost.
     *
     * @param  'header'|'footer'  $part
     * @param  array<array-key, mixed>  $next
     */
    private static function settled(ChromeDraft $draft, string $part, array $next): ChromeDraft|RowsProblem
    {
        $read = static fn (array $value): array => $part === 'header'
            ? RowsParser::header(array_diff_key($value, ['columns_fallback' => true]), $draft->default)
            : RowsParser::footer(array_diff_key($value, ['columns_fallback' => true]), $draft->default);
        $had = array_count_values(array_map(static fn (RowsProblem $problem): string => $problem->fault->value, $read(Cast::arr($draft->{$part}))['problems']));
        ['value' => $value, 'problems' => $problems] = $read($next);
        $words = null;
        foreach ($problems as $problem) {
            if (($had[$problem->fault->value] ?? 0) > 0) {
                $had[$problem->fault->value]--;
            } elseif ($problem->fault !== RowsFault::NoWords) {
                return $problem;
            } else {
                $words ??= $problem;
            }
        }
        if (array_diff_key(self::items($next), self::items($value)) !== []) {
            return $words ?? new RowsProblem(RowsFault::Shape, $part);
        }

        return $draft->with($part, $value + array_intersect_key(Cast::arr($draft->{$part}), ['columns_fallback' => true]));
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  array<array-key, mixed>  $ids
     * @return array<array-key, mixed>
     */
    private static function without(array $value, array $ids): array
    {
        $items = self::items($value);
        $heirs = [];
        foreach ($items as $id => $item) {
            $owner = Cast::string($item['ref'] ?? null);
            if ($owner !== '' && in_array($owner, $ids, true) && ! in_array((string) $id, $ids, true)) {
                $heirs[$owner] ??= (string) $id;
            }
        }

        return self::eachCell($value, static function (array $cell) use ($ids, $heirs, $items): array {
            $kept = [];
            foreach ($cell as $item) {
                if (in_array($item['id'] ?? null, $ids, true)) {
                    continue;
                }
                $heir = $heirs[Cast::string($item['ref'] ?? null)] ?? null;
                if ($heir !== null && $heir === ($item['id'] ?? null)) {
                    $item = [...array_diff_key($item, ['ref' => true]), ...array_intersect_key($items[Cast::string($item['ref'])], array_flip(self::SHARED))];
                } elseif ($heir !== null) {
                    $item['ref'] = $heir;
                }
                $kept[] = $item;
            }

            return $kept;
        });
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  callable(list<array<array-key, mixed>>, string, int): list<array<array-key, mixed>>  $do  given the items, the row's id and the cell's number
     * @return array<array-key, mixed>
     */
    private static function eachCell(array $value, callable $do): array
    {
        $row = static function (array $row) use ($do): array {
            $cells = self::cells($row);

            return [...$row, 'cells' => array_map(static fn (array $cell, int $i): array => $do($cell, Cast::string($row['id'] ?? null), $i), $cells, array_keys($cells))];
        };
        $value['rows'] = array_map($row, self::rows($value));
        if (isset($value['phone_row'])) {
            $value['phone_row'] = $row(Cast::arr($value['phone_row']));
        }
        if (isset($value['drawer'])) {
            $value['drawer'] = ['items' => $do(self::drawer($value), ChromeDraft::DRAWER, 0)];
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, array<array-key, mixed>> every item, by id
     */
    private static function items(array $value): array
    {
        $items = [];
        self::eachCell($value, static function (array $cell) use (&$items): array {
            foreach ($cell as $item) {
                $items[Cast::string($item['id'] ?? null)] = $item;
            }

            return $cell;
        });

        return $items;
    }

    /** @param  array<array-key, mixed>  $value */
    private static function place(array $value, string $part, string $row): ?RowPlace
    {
        return match (true) {
            in_array($row, array_column(self::rows($value), 'id'), true) => $part === 'header' ? RowPlace::Header : RowPlace::Footer,
            $part === 'header' && $row === ChromeDraft::DRAWER => RowPlace::Drawer,
            $part === 'header' && $row !== '' && $row === (Cast::arr($value['phone_row'] ?? null)['id'] ?? null) => RowPlace::PhoneRow,
            default => null,
        };
    }

    /** @return array{0: array<array-key, mixed>, 1: int|null} the part, and where the row stands in it */
    private static function row(ChromeDraft $draft, string $part, string $row): array
    {
        $value = Cast::arr($draft->{$part});
        $at = array_search($row, array_map(static fn (array $one): mixed => $one['id'] ?? null, self::rows($value)), true);

        return [$value, is_int($at) ? $at : null];
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return list<array<array-key, mixed>>
     */
    private static function rows(array $value): array
    {
        return array_map(Cast::arr(...), array_values(Cast::arr($value['rows'] ?? null)));
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return list<list<array<array-key, mixed>>>
     */
    private static function cells(array $row): array
    {
        return array_map(static fn (mixed $cell): array => array_map(Cast::arr(...), array_values(Cast::arr($cell))), array_values(Cast::arr($row['cells'] ?? null)));
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return list<array<array-key, mixed>>
     */
    private static function drawer(array $value): array
    {
        return array_map(Cast::arr(...), array_values(Cast::arr(Cast::arr($value['drawer'] ?? null)['items'] ?? null)));
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private static function options(array $options): array
    {
        return array_intersect_key($options, array_flip(self::ROW_OPTIONS));
    }

    /**
     * An id nothing in the part has or names.
     *
     * @param  array<array-key, mixed>  $value
     */
    private static function freeId(array $value, string $start): string
    {
        $taken = [];
        array_walk_recursive($value, static function (mixed $one, int|string $field) use (&$taken): void {
            if (($field === 'id' || $field === 'ref') && is_string($one)) {
                $taken[$one] = true;
            }
        });
        for ($n = count($taken) + 1; isset($taken[$start.$n]); $n++);

        return $start.$n;
    }
}
