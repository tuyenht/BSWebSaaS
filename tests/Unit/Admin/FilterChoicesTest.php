<?php

use App\Modules\Admin\Support\FilterChoices;

/**
 * @param  list<array{0: string, 1: int|string|null, 2?: int}>  $rows
 * @param  list<string|null>  $keep
 * @return list<string>
 */
function choicesLeft(array $rows, array $keep = []): array
{
    return array_column(FilterChoices::withResults(array_map(fn (array $r): array => ['value' => $r[0], 'count' => $r[1], 'depth' => $r[2] ?? 0], $rows), $keep), 'value');
}

it('leaves out choices with no results and keeps the order of the rest', function (): void {
    expect(choicesLeft([['a', 3], ['b', 0], ['c', 1]]))->toBe(['a', 'c']);
});

it('keeps a choice without a number, and one whose number is a text', function (): void {
    expect(choicesLeft([['a', null], ['b', '1.000+'], ['c', 0]]))->toBe(['a', 'b']);
});

it('keeps an empty choice that is chosen now', function (): void {
    expect(choicesLeft([['a', 0], ['b', 0]], ['b', null]))->toBe(['b']);
});

it('keeps an empty parent only while something below it has results', function (): void {
    expect(choicesLeft([['p', 0], ['p1', 0, 1], ['p2', 0, 1], ['p21', 4, 2], ['q', 0], ['q1', 0, 1], ['r', 2]]))->toBe(['p', 'p2', 'p21', 'r']);
});
