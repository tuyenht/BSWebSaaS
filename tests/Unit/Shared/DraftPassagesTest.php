<?php

declare(strict_types=1);

use App\Modules\Shared\Ai\Checks\DraftPassages;
use App\Modules\Shared\Ai\Checks\Passage;
use App\Modules\Shared\Ai\Checks\PassageChange;
use App\Modules\Shared\Ai\Checks\PassageKind;
use App\Modules\Shared\Ai\Checks\PassageRefusal;
use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostBlockKind;
use App\Modules\Shared\Ai\Writing\PostLink;

/* The passages of an AI draft: rows and blocks read in order, changed by place and mark, all plain text. */

/** @return list<array{heading: string, blocks: list<PostBlock>}> */
function draftRows(): array
{
    return [
        ['heading' => 'Thép là gì?', 'blocks' => [
            new PostBlock(PostBlockKind::Paragraph, text: 'Thép là hợp kim.'),
            new PostBlock(PostBlockKind::List, items: ['Bền', 'Rẻ']),
        ]],
        ['heading' => 'Nguồn', 'blocks' => [
            new PostBlock(PostBlockKind::Table, head: ['Loại'], rows: [['SUS304']]),
            new PostBlock(PostBlockKind::Sources, links: [new PostLink('https://a.example/x', 'Bài A')]),
        ]],
    ];
}

function draftMark(string $place): string
{
    return array_values(array_filter(DraftPassages::read(draftRows()), fn (Passage $passage): bool => $passage->place === $place))[0]->mark;
}

it('reads the headings and blocks of a draft in order', function (): void {
    $read = array_map(fn (Passage $p): array => [$p->place, $p->kind, $p->text, $p->editable], DraftPassages::read(draftRows()));

    expect($read)->toBe([
        ['0.h', PassageKind::Heading, 'Thép là gì?', true],
        ['0.0', PassageKind::Paragraph, 'Thép là hợp kim.', true],
        ['0.1', PassageKind::List, "Bền\nRẻ", true],
        ['1.h', PassageKind::Heading, 'Nguồn', true],
        ['1.0', PassageKind::Table, "Loại\nSUS304", false],
        ['1.1', PassageKind::List, 'Bài A', false],
    ])->and(DraftPassages::read([]))->toBe([])
        ->and(DraftPassages::read(draftRows())[5]->links)->toBe(['https://a.example/x']);
});

it('replaces, inserts and appends by place, and says where everything stands now', function (): void {
    $result = DraftPassages::change(draftRows(), [
        PassageChange::replace('0.h', draftMark('0.h'), "Thép\u{200B} là  gì"),
        PassageChange::insertAfter('0.h', draftMark('0.h'), 'Trả lời ngắn.'),
        PassageChange::replace('0.1', draftMark('0.1'), "Bền\n\nNhẹ\n Đẹp "),
        PassageChange::insertAfter('0.1', draftMark('0.1'), "Một.\nHai."),
        PassageChange::append('Kết.'),
    ]);

    expect($result->refused)->toBe([])
        ->and($result->content)->toEqual([
            ['heading' => 'Thép là gì', 'blocks' => [
                new PostBlock(PostBlockKind::Paragraph, text: 'Trả lời ngắn.'),
                new PostBlock(PostBlockKind::Paragraph, text: 'Thép là hợp kim.'),
                new PostBlock(PostBlockKind::List, items: ['Bền', 'Nhẹ', 'Đẹp']),
                new PostBlock(PostBlockKind::Paragraph, text: 'Một.'),
                new PostBlock(PostBlockKind::Paragraph, text: 'Hai.'),
            ]],
            ['heading' => 'Nguồn', 'blocks' => [...draftRows()[1]['blocks'], new PostBlock(PostBlockKind::Paragraph, text: 'Kết.')]],
        ])
        ->and($result->places)->toBe(['0.h' => '0.h', '0.0' => '0.1', '0.1' => '0.2', '1.h' => '1.h', '1.0' => '1.0', '1.1' => '1.1'])
        ->and($result->added)->toBe(['0.0', '0.3', '0.4', '1.2']);
});

it('refuses a change it cannot make and leaves the draft as it is', function (PassageChange $change, PassageRefusal $why): void {
    $result = DraftPassages::change(draftRows(), [$change]);

    expect($result->content)->toEqual(draftRows())->and($result->refused)->toBe([['change' => 0, 'place' => $change->place, 'why' => $why]]);
})->with([
    'no such place' => [fn () => PassageChange::replace('7.0', 'x', 'a'), PassageRefusal::Missing],
    'changed since' => [fn () => PassageChange::replace('0.0', draftMark('0.1'), 'a'), PassageRefusal::Changed],
    'an insertion behind a changed one' => [fn () => PassageChange::insertAfter('0.0', 'x', 'a'), PassageRefusal::Changed],
    'a table' => [fn () => PassageChange::replace('1.0', draftMark('1.0'), 'a'), PassageRefusal::Fixed],
    'sources' => [fn () => PassageChange::replace('1.1', draftMark('1.1'), 'a'), PassageRefusal::Fixed],
    'nothing to see' => [fn () => PassageChange::replace('0.0', draftMark('0.0'), " \n\u{200B}"), PassageRefusal::Blank],
    'markup' => [fn () => PassageChange::replace('0.0', draftMark('0.0'), '<b>a</b>', true), PassageRefusal::NotText],
    'lines that are too long together' => [fn () => PassageChange::replace('0.0', draftMark('0.0'), str_repeat('a', 1500)."\n".str_repeat('b', 1500)), PassageRefusal::TooLarge],
    'too many entries' => [fn () => PassageChange::replace('0.1', draftMark('0.1'), implode("\n", range(1, 31))), PassageRefusal::TooLarge],
    'too many blocks' => [fn () => PassageChange::append(implode("\n", range(1, 39))), PassageRefusal::TooLarge],
]);

it('replaces a passage once', function (): void {
    $change = PassageChange::replace('0.0', draftMark('0.0'), 'A');
    $result = DraftPassages::change(draftRows(), [$change, PassageChange::replace('0.0', draftMark('0.0'), 'B')]);

    expect($result->content[0]['blocks'][0]->text)->toBe('A')
        ->and($result->refused)->toBe([['change' => 1, 'place' => '0.0', 'why' => PassageRefusal::Twice]])
        ->and(DraftPassages::change([], [PassageChange::append('A')])->refused[0]['why'])->toBe(PassageRefusal::Missing);
});

it('holds a new heading to the length of a heading', function (string $place): void {
    $rows = [['heading' => 'A', 'blocks' => [new PostBlock(PostBlockKind::Heading, text: 'B')]]];
    $mark = array_values(array_filter(DraftPassages::read($rows), fn (Passage $passage): bool => $passage->place === $place))[0]->mark;
    $try = fn (int $letters): array => array_column(DraftPassages::change($rows, [PassageChange::replace($place, $mark, str_repeat('a', $letters))])->refused, 'why');

    expect($try(200))->toBe([])->and($try(201))->toBe([PassageRefusal::TooLarge]);
})->with(['0.h', '0.0']);
