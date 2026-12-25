<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Ai\AiTextJob;
use App\Modules\Admin\Support\Ai\AiTextPlan;
use App\Modules\Admin\Support\Ai\AiTextSource;
use App\Modules\Shared\Ai\Checks\Passage;
use App\Modules\Shared\Ai\Checks\PassageKind;
use App\Modules\Shared\Ai\Editing\EditInstruction;
use App\Modules\Shared\Ai\Editing\EditLimits;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

/*
 * The parts of the jobs of a run (AiTextPlan): which passages a call reads and may change, and the most it costs.
 */

beforeEach(function (): void {
    Container::setInstance($app = new Container);
    $app->instance('config', new Repository(['bs-ai' => ['rewrite' => ['words_per_word' => 6]]]));
});

afterEach(fn () => Container::setInstance(null));

/** @param  list<string>  $texts  «# » a heading, «! » a text that cannot be replaced, else a paragraph */
function atpPassages(array $texts, string $block = ''): array
{
    return array_map(static fn (string $text, int $i): Passage => new Passage(
        $block === '' ? (string) $i : $block.'.'.$i, 'm'.$i,
        match ($text[0]) {
            '#' => PassageKind::Heading, '!' => PassageKind::Table, default => PassageKind::Paragraph
        },
        ltrim($text, '#! '), editable: $text[0] !== '!',
    ), $texts, array_keys($texts));
}

/**
 * @param  list<AiTextJob>  $jobs
 * @return list<list<array<string, mixed>>>
 */
function atpPlan(array $jobs, array $passages, string $shape = AiTextSource::WRITTEN, ?EditLimits $limits = null): array
{
    return AiTextPlan::of($jobs, $passages, $shape, 'vi', $limits ?? new EditLimits);
}

/** @return list<list<int>> */
function atpChange(array $parts): array
{
    return array_column($parts, 'change');
}

it('writes no passage anew in two jobs: the named ones first, then the opening, then the whole text', function (): void {
    $text = atpPassages(['mở một', 'mở hai', '# Mục', 'thân ba', '! bảng', 'thân bốn']);
    $plan = atpPlan([new AiTextJob(EditInstruction::Polish), new AiTextJob(EditInstruction::Intro), new AiTextJob(EditInstruction::Rhythm, places: ['3', '4'])], $text);

    expect(array_map(atpChange(...), $plan))->toBe([[[3, 6]], [[1, 2]], [[4]]]);
});

it('reads the neighbours of a passage it changes, and holds six words for each of its own', function (): void {
    $plan = atpPlan([new AiTextJob(EditInstruction::ShortSentences, places: ['2'])], atpPassages(['một', 'hai', 'ba bốn năm', 'sáu', 'bảy']));

    expect($plan[0])->toBe([['read' => [2, 3, 4], 'change' => [3], 'held' => 18, 'words' => 0]]);
});

it('cuts a long job where a call is full, and leaves out a passage no call can take', function (): void {
    $text = atpPassages([trim(str_repeat('từ ', 6)), trim(str_repeat('từ ', 5)), trim(str_repeat('từ ', 11)), 'từ']);

    expect(atpChange(atpPlan([new AiTextJob(EditInstruction::Rewrite)], $text, limits: new EditLimits(words: 10))[0]))->toBe([[1], [2], [4]]);
});

it('adds a text only where it can stand', function (EditInstruction $what, string $shape, array $change): void {
    $text = $shape === AiTextSource::LAYOUT
        ? [...atpPassages(['# Đầu', 'chữ'], 'a'), ...atpPassages(['# Hai', 'chữ hai'], 'b')]
        : atpPassages(['mở bài', '# Đầu', 'chữ', '# Hai', 'chữ hai', 'chữ ba']);

    expect(atpChange(atpPlan([new AiTextJob($what, words: 40)], $text, $shape)[0]))->toBe($change);
})->with([
    // never before the first passage, nothing stands above it, nor right under another heading
    [EditInstruction::Headings, AiTextSource::WRITTEN, [[6]]],
    [EditInstruction::Sections, AiTextSource::WRITTEN, [[1, 3, 6]]],
    [EditInstruction::Outro, AiTextSource::WRITTEN, [[6]]],
    [EditInstruction::ShortAnswer, AiTextSource::WRITTEN, [[2, 4]]],
    // in a layout only behind a whole block
    [EditInstruction::Sections, AiTextSource::LAYOUT, [[2, 4]]],
    [EditInstruction::ShortAnswer, AiTextSource::LAYOUT, []],
    // a draft's headings are its rows
    [EditInstruction::Outro, AiTextSource::DRAFT, []],
]);

it('has nothing to do for a job about named passages when none is named, or a whole text too long to read', function (): void {
    expect(atpPlan([new AiTextJob(EditInstruction::Rhythm)], atpPassages(['một', 'hai']))[0])->toBe([])
        ->and(atpPlan([new AiTextJob(EditInstruction::Sections, words: 5)], atpPassages(['một hai', 'ba']), limits: new EditLimits(characters: 5))[0])->toBe([]);
});
