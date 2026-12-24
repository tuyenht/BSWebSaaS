<?php

use App\Modules\Theme\Components\BlockLists;

/*
 * The items of a block are always a list: the keys of every list prop are 0..n-1, at any depth, in the
 * order of the items. Nothing else of a block changes: a map that is no list prop keeps its keys.
 */

// a list of records holding a list of records and a list of plain values, beside props that are no list
$schema = [
    'heading' => ['type' => 'text'],
    'look' => ['type' => 'text'],
    'paragraphs' => ['type' => 'list', 'of' => ['type' => 'textarea']],
    'rows' => ['type' => 'list', 'of' => [
        'title' => ['type' => 'text'],
        'tags' => ['type' => 'list', 'of' => ['type' => 'text']],
        'cells' => ['type' => 'list', 'of' => ['name' => ['type' => 'text']]],
    ]],
];

it('numbers the items of every list 0..n-1 in their order, inner lists too', function () use ($schema): void {
    $props = [
        'heading' => 'Bảng',
        'paragraphs' => ['b' => 'Một', 'a' => 'Hai'],
        'rows' => [
            7 => ['title' => 'Đầu', 'tags' => [3 => 'x', 1 => 'y'], 'cells' => ['k' => ['name' => 'Ô']]],
            2 => ['title' => 'Sau', 'tags' => [], 'cells' => [['name' => 'Ô 2']]],
        ],
    ];

    expect(BlockLists::ordered($props, $schema))->toBeFalse()
        ->and(BlockLists::props($props, $schema))->toBe($fixed = [
            'heading' => 'Bảng',
            'paragraphs' => ['Một', 'Hai'],
            'rows' => [
                ['title' => 'Đầu', 'tags' => ['x', 'y'], 'cells' => [['name' => 'Ô']]],
                ['title' => 'Sau', 'tags' => [], 'cells' => [['name' => 'Ô 2']]],
            ],
        ])
        ->and(BlockLists::ordered($fixed, $schema))->toBeTrue();
});

it('sees an inner list with other keys', function () use ($schema): void {
    expect(BlockLists::ordered(['rows' => [['tags' => [1 => 'x']]]], $schema))->toBeFalse()
        ->and(BlockLists::ordered(['rows' => [['cells' => ['k' => ['name' => 'Ô']]]]], $schema))->toBeFalse()
        ->and(BlockLists::ordered(['paragraphs' => [1 => 'Một']], $schema))->toBeFalse();
});

it('leaves everything that is no list prop as it is', function () use ($schema): void {
    $props = [
        'look' => ['b' => 1, 'a' => 2],          // a map under a prop that is no list
        'extra' => [5 => 'x'],                   // a prop the schema does not name
        'paragraphs' => 'not a list',            // refused by the check of a body, not changed here
        'rows' => ['not a record', ['title' => 'Đầu', 'extra' => ['k' => 'v']]],
    ];

    expect(BlockLists::props($props, $schema))->toBe($props)
        ->and(BlockLists::ordered($props, $schema))->toBeTrue()
        ->and(BlockLists::props([], $schema))->toBe([])
        ->and(BlockLists::props(['rows' => ['a' => 1]], []))->toBe(['rows' => ['a' => 1]]);
});
