<?php

declare(strict_types=1);

use App\Modules\Theme\Chrome\Rows\RowSources;

/** A ulid that ends in $n. */
function sourceUlid(int $n): string
{
    return '01HZZZZZZZZZZZZZZZZZZZZZ'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
}

it('names the shared blocks, forms, pictures and files of a footer, each once and in capitals', function (): void {
    $sources = RowSources::of('footer', ['rows_version' => 1, 'rows' => [
        ['id' => 'r1', 'cells' => [
            [
                ['id' => 'a', 't' => 'block', 'pick' => sourceUlid(1)],
                ['id' => 'b', 't' => 'block', 'pick' => strtolower(sourceUlid(1))],
                ['id' => 'c', 't' => 'block'],
                ['id' => 'd', 't' => 'form', 'pick' => sourceUlid(2)],
            ],
            [
                ['id' => 'e', 't' => 'img', 'pics' => [sourceUlid(3), sourceUlid(4)]],
                ['id' => 'f', 't' => 'btn', 'text' => ['en' => 'Brochure'], 'do' => ['k' => 'file', 'media' => sourceUlid(5)]],
                ['id' => 'g', 't' => 'link', 'text' => ['vi' => 'Trang'], 'do' => ['k' => 'page', 'page' => sourceUlid(6)]],
            ],
        ]],
    ]]);

    expect($sources->blocks)->toBe([sourceUlid(1)])
        ->and($sources->forms)->toBe([sourceUlid(2)])
        ->and($sources->files)->toBe([sourceUlid(3), sourceUlid(4), sourceUlid(5)]);
});

it('reads every part of a header, and leaves out what may not sit there', function (): void {
    $file = fn (string $id, int $n): array => ['id' => $id, 't' => 'btn', 'text' => ['vi' => 'Tải'], 'do' => ['k' => 'file', 'media' => sourceUlid($n)]];
    $sources = RowSources::of('header', [
        'rows_version' => 1,
        'rows' => [['id' => 'r1', 'cells' => [
            [['id' => 'a', 't' => 'img', 'pics' => [sourceUlid(1)]]],
            [['id' => 'b', 't' => 'block', 'pick' => sourceUlid(2)], ['id' => 'c', 't' => 'form', 'pick' => sourceUlid(3)]],
            [$file('d', 4)],
        ]]],
        'phone_row' => ['id' => 'p', 'cells' => [[['id' => 'e', 't' => 'burger']], [$file('f', 5)], [['id' => 'g', 't' => 'btn', 'ref' => 'd']]]],
        'drawer' => ['items' => [$file('h', 6)]],
    ]);

    expect($sources->blocks)->toBe([])
        ->and($sources->forms)->toBe([])
        ->and($sources->files)->toEqualCanonicalizing([sourceUlid(1), sourceUlid(4), sourceUlid(5), sourceUlid(6)]);
});

it('names nothing of a value that holds no rows', function (mixed $raw): void {
    expect(RowSources::of('footer', $raw))->toEqual(RowSources::of('footer', null))
        ->and(RowSources::of('header', $raw)->files)->toBe([]);
})->with([
    'nothing' => [null],
    'the footer of before' => [['about' => 'x', 'factories' => []]],
    'rows of a version not known here' => [['rows_version' => 99, 'rows' => []]],
    'no list' => [['rows_version' => 1, 'rows' => 'x']],
]);
