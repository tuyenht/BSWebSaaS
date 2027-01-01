<?php

use App\Modules\Theme\Chrome\Printing\Arrangement;

/*
 * The header and footer rows lay themselves out by how much of a thing the site has: nothing to set
 * when a branch, a language or a phone number is added or taken away.
 */

it('lays places out by how many there are', function (int $count, array $tablet, array $desktop, int $phone): void {
    $grid = Arrangement::places($count);

    expect([$grid['tablet']['row'], $grid['tablet']['shown']])->toBe($tablet)
        ->and([$grid['desktop']['row'], $grid['desktop']['shown']])->toBe($desktop)
        ->and($grid['phone'])->toBe(['row' => 1, 'shown' => $phone]);
})->with([
    // places, [in a tablet row, shown there], [in a desktop row, shown there], shown on a phone
    'one' => [1, [1, 1], [1, 1], 1],
    'two' => [2, [2, 2], [2, 2], 2],
    'three' => [3, [3, 3], [3, 3], 3],
    'four' => [4, [2, 4], [4, 4], 4],
    'five' => [5, [3, 5], [3, 5], 3],
    'six' => [6, [3, 6], [3, 6], 3],
    'seven' => [7, [2, 7], [4, 7], 3],
    'eight' => [8, [2, 8], [4, 8], 3],
    'nine' => [9, [3, 6], [4, 8], 3],
    'forty' => [40, [3, 6], [4, 8], 3],
]);

it('gives an empty list of places a grid with nothing in it', function (): void {
    expect(Arrangement::places(0)['desktop'])->toBe(['row' => 1, 'shown' => 0]);
});

it('stands the places one under another beside other cells, on every screen', function (): void {
    expect(Arrangement::places(9, narrow: true))->toBe(array_fill_keys(['phone', 'tablet', 'desktop'], ['row' => 1, 'shown' => 3]));
});

it('picks the look of the language choice from the spot and the number of languages', function (int $count, string $spot, string $look, bool $flags, string $expected): void {
    expect(Arrangement::languages($count, $spot, $look, $flags))->toBe($expected);
})->with([
    'a header with three' => [3, 'header', 'auto', true, 'code'],
    'a header with four' => [4, 'header', 'auto', true, 'list'],
    'a footer with nine' => [9, 'wide', 'auto', false, 'full'],
    'the phone row, whatever was chosen' => [2, 'phone', 'flag', true, 'list'],
    'flags that exist' => [5, 'header', 'flag', true, 'flag'],
    'a flag is missing' => [3, 'header', 'flag', false, 'code'],
    'flags for six' => [6, 'header', 'flag', true, 'list'],
    'codes for six in the footer' => [6, 'wide', 'code', true, 'list'],
    'a list by choice' => [2, 'header', 'list', true, 'list'],
    'a word it does not know' => [2, 'header', 'round', true, 'code'],
]);

it('picks the look of the phone numbers and keeps a long list short in a header', function (int $count, bool $header, bool $named, string $look, array $expected): void {
    expect(Arrangement::phones($count, $header, $named, $look))->toBe($expected);
})->with([
    'one number' => [1, true, true, 'auto', ['look' => 'plain', 'shown' => 1]],
    'two with names' => [2, true, true, 'auto', ['look' => 'two', 'shown' => 2]],
    'two without' => [2, true, false, 'auto', ['look' => 'plain', 'shown' => 2]],
    'three in a header' => [3, true, true, 'auto', ['look' => 'two', 'shown' => 3]],
    'four in a header' => [4, true, true, 'auto', ['look' => 'two', 'shown' => 2]],
    'four in the footer' => [4, false, true, 'auto', ['look' => 'plain', 'shown' => 4]],
    'buttons by choice' => [5, true, true, 'btn', ['look' => 'btn', 'shown' => 2]],
]);

it('splits a long link group into two columns', function (int $count, bool $header, string $look, string $expected): void {
    expect(Arrangement::links($count, $header, $look))->toBe($expected);
})->with([
    [6, false, 'auto', 'plain'],
    [7, false, 'auto', 'two'],
    [7, false, 'arrow', 'arrow'],
    [7, true, 'two', 'row'],
]);
