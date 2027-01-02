<?php

use App\Modules\Cms\Navigation\MenuGroupMatch;

/**
 * Rows by id, each [link, names, what is under it].
 *
 * @param  array<int, array{0: string, 1: string, 2?: string}>  $rows
 * @return array<int, array{link: string, leads: bool, names: list<string>, under: string}>
 */
function menuGroups(array $rows): array
{
    return array_map(fn (array $row): array => ['link' => $row[0], 'leads' => $row[0] !== '#', 'names' => array_map(fn (string $name): string => 'vi:'.$name, array_filter(explode('|', $row[1]))), 'under' => $row[2] ?? ''], $rows);
}

it('tells the same group by what it is, never by its place', function (array $before, array $now, array $pairs): void {
    expect(MenuGroupMatch::pairs(menuGroups($before), menuGroups($now)))->toEqualCanonicalizing($pairs)->toEqual($pairs);
})->with([
    'moved, with a new one between' => [[1 => ['/a', 'A'], 2 => ['/b', 'B']], [7 => ['/b', 'B'], 8 => ['/c', 'C'], 9 => ['/a', 'A']], [7 => 2, 9 => 1]],
    'another one in its place' => [[1 => ['/a', 'A']], [7 => ['/b', 'B']], []],
    'renamed' => [[1 => ['/a', 'A']], [7 => ['/a', 'A mới']], [7 => 1]],
    'leading elsewhere' => [[1 => ['/a', 'A']], [7 => ['/a-moi', 'A']], [7 => 1]],
    'two names changed places, nothing under them' => [[1 => ['/a', 'A'], 2 => ['/b', 'B']], [7 => ['/a', 'B'], 8 => ['/b', 'A']], []],
    'two links changed places' => [[1 => ['/a', 'A', 'x'], 2 => ['/b', 'B', 'y']], [7 => ['/b', 'A', 'x'], 8 => ['/a', 'B', 'y']], [7 => 1, 8 => 2]],
    'what is under two groups changed places' => [[1 => ['#', 'A', 'x'], 2 => ['#', 'B', 'y']], [7 => ['#', 'A', 'y'], 8 => ['#', 'B', 'x']], []],
    'what is under two groups that lead somewhere changed places' => [[1 => ['/a', 'A', 'x'], 2 => ['/b', 'B', 'y']], [7 => ['/a', 'A', 'y'], 8 => ['/b', 'B', 'x']], []],
    'its link given to another group' => [[1 => ['/a', 'A', 'x']], [7 => ['/a', 'B', 'y'], 8 => ['/b', 'A', 'x']], [8 => 1]],
    'its link given to another group, its name to a third' => [[1 => ['/a', 'A']], [7 => ['/a', 'B'], 8 => ['/b', 'A']], []],
    'one link, another name and other links under it' => [[1 => ['/a', 'A', 'x']], [7 => ['/a', 'B', 'y']], []],
    'one link, another name, links under only one of them' => [[1 => ['/a', 'A']], [7 => ['/a', 'B', 'y']], []],
    'renamed, with the same links under it' => [[1 => ['/a', 'A', 'x']], [7 => ['/a', 'B', 'x']], [7 => 1]],
    'the same name and link, other links under it' => [[1 => ['/a', 'A', 'x']], [7 => ['/a', 'A', 'y']], [7 => 1]],
    'the same name alone' => [[1 => ['/a', 'A', 'x']], [7 => ['/b', 'A', 'y']], [7 => 1]],
    'a link shared with a group that stays' => [[1 => ['/a', 'A', 'x'], 2 => ['/a', 'B', 'y']], [7 => ['/a', 'A', 'x'], 8 => ['/b', 'B', 'z']], [7 => 1, 8 => 2]],
    'labels that go nowhere, by their name' => [[1 => ['#', 'A', 'x'], 2 => ['#', 'B', 'y']], [7 => ['#', 'B', 'y2'], 8 => ['#', 'A', 'x2']], [7 => 2, 8 => 1]],
    'a label that goes nowhere, renamed, by what is under it' => [[1 => ['#', 'A', 'x'], 2 => ['#', 'B', 'y']], [7 => ['#', 'C', 'y']], [7 => 2]],
    'another label that goes nowhere' => [[1 => ['#', 'A', 'x']], [7 => ['#', 'B', 'y']], []],
    'one link held by two groups' => [[1 => ['/a', 'A'], 2 => ['/a', 'B']], [7 => ['/a', 'B'], 8 => ['/a', 'C']], [7 => 2]],
    'two alike in name and link, by what is under them' => [[1 => ['#', 'A', 'x'], 2 => ['#', 'A', 'y']], [7 => ['#', 'A', 'y'], 8 => ['#', 'A', 'z']], [7 => 2]],
    'two alike in everything' => [[1 => ['#', 'A'], 2 => ['#', 'A']], [7 => ['#', 'A'], 8 => ['#', 'A'], 9 => ['#', 'A']], [7 => 1, 8 => 2]],
    'a name added in another language' => [[1 => ['#', 'A']], [7 => ['#', 'A|A-en']], [7 => 1]],
    'names in two languages of two groups, by what is under it' => [[1 => ['#', 'A|S-en', 'x'], 2 => ['#', 'B|P-en', 'y']], [7 => ['#', 'P-en|A', 'x']], [7 => 1]],
    'names in two languages of two groups' => [[1 => ['#', 'A|S-en', 'x'], 2 => ['#', 'B|P-en', 'y']], [7 => ['#', 'P-en|A', 'z']], []],
    'no name and nowhere to go' => [[1 => ['#', '']], [7 => ['#', 'A']], []],
]);
