<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Ai\AiTextPlacing;
use App\Modules\Admin\Support\Ai\AiTextSource;
use App\Modules\Cms\Support\EntryPassages;
use App\Modules\Shared\Ai\Checks\DraftPassages;
use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostBlockKind;

/*
 * Where the texts of a run go in a form that went on since (AiTextPlacing). The rows of a draft stand for any
 * text: passages with a place and a mark, one paragraph each under the heading «Mục».
 */

/** @param  list<string>  $texts */
function atlText(array $texts): AiTextSource
{
    return AiTextSource::draft([['heading' => 'Mục', 'blocks' => array_map(static fn (string $text): PostBlock => new PostBlock(PostBlockKind::Paragraph, text: $text), $texts)]]);
}

/** @return list<string> */
function atlTexts(AiTextSource $text): array
{
    return array_map(static fn (PostBlock $block): string => $block->text, $text->rows[0]['blocks']);
}

/** A change to paragraph $at (from 0) of $texts: its new text, or with $job «outro» or «sections» one behind it. */
function atlChange(array $texts, int $at, string $now, string $job = 'polish', bool $kept = true): array
{
    $passage = DraftPassages::read(atlText($texts)->rows)[$at + 1];

    return ['job' => $job, 'action' => $job === 'polish' ? 'replace' : 'insert_after', 'place' => $passage->place, 'mark' => $passage->mark, 'text' => $now, 'markup' => false,
        'heading' => false, 'was' => '', 'now' => $now, 'words' => 1, 'to_read' => [], 'lost' => [], 'kept' => $kept];
}

/** @return array{texts: list<string>, put: list<string>, there: list<string>, left: list<array{key: string, why: string}>} */
function atlPut(array $read, array $form, array $changes): array
{
    // a draft is read and changed without the reader of a form
    $reader = (new ReflectionClass(EntryPassages::class))->newInstanceWithoutConstructor();
    ['source' => $source] = $done = AiTextPlacing::of($reader, atlText($read), atlText($form))->put($changes);
    unset($done['source']);

    return ['texts' => atlTexts($source), ...$done];
}

it('puts an ending behind the run\'s own new text, taken before', function (): void {
    $read = ['mở', 'cuối cũ'];
    $changes = [atlChange($read, 1, 'cuối mới'), atlChange($read, 1, 'lời kết', 'outro', kept: false)];
    $form = atlPut($read, $read, $changes);
    expect($form)->toBe(['texts' => ['mở', 'cuối mới'], 'put' => ['0'], 'there' => [], 'left' => []]);
    $changes[1]['kept'] = true;
    $whole = atlPut($read, $form['texts'], $changes);

    expect($whole)->toBe(['texts' => ['mở', 'cuối mới', 'lời kết'], 'put' => ['1'], 'there' => ['0'], 'left' => []])
        ->and(atlPut($read, $whole['texts'], $changes))->toBe(['texts' => $whole['texts'], 'put' => [], 'there' => ['0', '1'], 'left' => []])
        // the person wrote above it since
        ->and(atlPut($read, ['thêm', ...$form['texts']], $changes)['texts'])->toBe(['thêm', 'mở', 'cuối mới', 'lời kết']);
});

it('puts an ending behind the part it put in before it', function (): void {
    $read = ['mở', 'cuối'];
    $changes = [atlChange($read, 1, 'lời kết', 'outro'), atlChange($read, 1, 'phần thêm', 'sections')];

    expect(atlPut($read, ['mở', 'cuối', 'phần thêm'], $changes))->toBe(['texts' => ['mở', 'cuối', 'phần thêm', 'lời kết'], 'put' => ['0'], 'there' => ['1'], 'left' => []]);
});

it('says there only of a text that stands where it belongs, never of the same words of another passage', function (): void {
    $read = ['mở', 'hai', 'ba', 'bốn', 'năm', 'sáu', 'bảy'];
    $changes = [atlChange($read, 0, 'hai')];
    $changed = ['put' => [], 'there' => [], 'left' => [['key' => '0', 'why' => 'changed']]];

    // «hai» was in the text before; the first paragraph was written anew by the person
    expect(atlPut($read, ['tôi sửa', 'hai', 'ba', 'bốn', 'năm', 'sáu', 'bảy'], $changes))->toMatchArray($changed)
        ->and(atlPut($read, ['hai', 'hai', 'ba', 'bốn', 'năm', 'sáu', 'bảy'], $changes)['there'])->toBe(['0'])
        // a new text, far from its passage
        ->and(atlPut($read, ['tôi sửa', 'hai', 'ba', 'bốn', 'năm', 'sáu', 'mới'], [atlChange($read, 0, 'mới')]))->toMatchArray($changed)
        ->and(atlPut($read, ['một', 'thêm', 'mới', 'hai', 'ba', 'bốn', 'năm', 'sáu', 'bảy'], [atlChange($read, 0, 'mới')])['there'])->toBe(['0']);
});

it('puts an added text in no second time once a person went on with it, and again when it is gone', function (): void {
    $read = ['mở', 'cuối'];
    $end = "Liên hệ ngay\nGọi chúng tôi hôm nay để được tư vấn";
    $changes = [atlChange($read, 1, $end, 'outro'), atlChange($read, 1, 'Phần thêm về bảo hành máy', 'sections')];
    $left = ['put' => [], 'there' => ['1'], 'left' => [['key' => '0', 'why' => 'changed']]];
    foreach (["Liên hệ ngay\nGọi chúng tôi hôm nay (0900 000 000) để được tư vấn", 'Gọi chúng tôi hôm nay để được tư vấn', "Liên hệ ngay\nLời của riêng tôi", 'Liên hệ ngay với xưởng, trong giờ làm việc và cả cuối tuần', 'gọi hôm nay để tư vấn nhé'] as $own) {
        expect(atlPut($read, $form = ['mở', 'cuối', 'Phần thêm về bảo hành máy', $own], $changes))->toBe(['texts' => $form, ...$left]);
    }

    // split, cut down, or written on at length; by itself in two paragraphs, so the form holds more than the run put in
    [$one, $two, $three] = ['Máy được giao trong ngày tại nội thành', 'Thợ đến tận nơi lắp và chạy thử', 'Bảo hành mười hai tháng cho mọi chi tiết'];
    $changes = [atlChange($read, 1, "{$one}. {$two}. {$three}.", 'outro')];
    foreach ([[$one, $two, $three], [$one.'.'], ["{$one}. {$two}. ".str_replace('mọi', 'từng', $three).'. '.implode(' ', array_map(static fn (int $n): string => "riêng{$n}", range(1, 60)))]] as $own) {
        expect(atlPut($read, $form = ['mở', 'cuối', ...$own], $changes))->toBe(['texts' => $form, 'put' => [], 'there' => [], 'left' => [['key' => '0', 'why' => 'changed']]]);
    }
    $changes = [atlChange($read, 1, "Liên hệ ngay\nGọi chúng tôi hôm nay để được tư vấn", 'outro'), atlChange($read, 1, 'Phần thêm về bảo hành máy', 'sections')];

    // gone, with a text of the person's own in its place, or with another text of the run alone
    expect(atlPut($read, ['mở', 'cuối', 'Phần thêm về bảo hành máy', 'Một câu khác hẳn'], $changes)['put'])->toBe(['0'])
        ->and(atlPut($read, ['mở', 'cuối', 'Phần thêm về bảo hành máy'], $changes)['put'])->toBe(['0']);
});

it('knows an added text a person went on with in a language without spaces', function (string $text, string $own): void {
    $read = ['開始', '終わり'];

    expect(atlPut($read, ['開始', '終わり', $own], [atlChange($read, 1, $text, 'outro')])['left'])->toBe([['key' => '0', 'why' => 'changed']]);
})->with([
    'ja' => ['今日お問い合わせください', '今日ぜひお問い合わせください'],
    'ja, a year first' => ['2025年に保証期間が延びました', '2025年に保証期間がさらに延びました'],
    'zh, Latin letters first' => ['AI帮助您撰写文章', 'AI帮助您快速撰写文章'],
    'th' => ['บริการซ่อมแอร์ถึงบ้าน', 'บริการซ่อมแอร์ด่วนถึงบ้าน'],
]);

/** The heading $text put in before the paragraph «cuối», in a form that holds the person's $own heading or text there. */
function atlHeading(string $text, PostBlockKind $kind, string $own): array
{
    $read = ['mở', 'cuối'];
    $change = ['heading' => true] + atlChange($read, 0, $text, 'headings');
    $form = AiTextSource::draft([['heading' => 'Mục', 'blocks' => [new PostBlock(PostBlockKind::Paragraph, text: 'mở'), new PostBlock($kind, text: $own), new PostBlock(PostBlockKind::Paragraph, text: 'cuối')]]]);
    $reader = (new ReflectionClass(EntryPassages::class))->newInstanceWithoutConstructor();
    $done = AiTextPlacing::of($reader, atlText($read), $form)->put([$change]);

    return [$done['put'], array_column($done['left'], 'why')];
}

it('looks for an added heading in headings alone, and knows it reworded', function (string $text, PostBlockKind $kind, string $own, array $wanted): void {
    expect(atlHeading($text, $kind, $own))->toBe($wanted);
})->with([
    'reworded' => ['Vì sao nên chọn thép hộp', PostBlockKind::Heading, 'Lý do chọn thép hộp', [[], ['changed']]],
    'of two words' => ['Kết luận', PostBlockKind::Heading, 'Lời kết', [[], ['changed']]],
    'of one word, written on' => ['Conclusion', PostBlockKind::Heading, 'Conclusion and next steps', [[], ['changed']]],
    'said at more length' => ['Bảo hành sáu tháng', PostBlockKind::Heading, 'Chính sách bảo hành 6 tháng', [[], ['changed']]],
    "the person's own" => ['Kết luận', PostBlockKind::Heading, 'Kết quả thử máy', [['0'], []]],
    'its words in a paragraph' => ['Bảo hành sáu tháng', PostBlockKind::Paragraph, 'Với bảo hành sáu tháng cho mọi máy', [['0'], []]],
]);

it('knows a short added text a person reworded', function (string $text, string $own): void {
    expect(atlPut($read = ['mở', 'cuối'], [...$read, $own], [atlChange($read, 1, $text, 'outro')])['left'])->toBe([['key' => '0', 'why' => 'changed']]);
})->with([['Gọi ngay', 'Hãy gọi ngay'], ['Gọi ngay hôm nay', 'Hãy gọi chúng tôi hôm nay']]);

it('names a text given back after it was taken, and not one that never went in', function (): void {
    $read = ['mở', 'cuối'];
    $changes = [atlChange($read, 0, 'mở mới', kept: false), atlChange($read, 1, 'cuối mới', kept: false)];

    expect(atlPut($read, ['mở mới', 'cuối'], $changes))->toBe(['texts' => ['mở mới', 'cuối'], 'put' => [], 'there' => ['0'], 'left' => []]);
});

it('does not guess between passages that are alike', function (): void {
    $read = ['như nhau', 'như nhau', 'cuối'];
    $changes = [atlChange($read, 0, 'mới')];

    expect(atlPut($read, $read, $changes)['texts'])->toBe(['mới', 'như nhau', 'cuối'])
        ->and(atlPut($read, ['tôi sửa', 'như nhau', 'cuối'], $changes))->toBe(['texts' => ['tôi sửa', 'như nhau', 'cuối'], 'put' => [], 'there' => [], 'left' => [['key' => '0', 'why' => 'changed']]]);
});

it('reads the lines of a text as a reader sees them', function (): void {
    expect(AiTextPlacing::linesOf("Giá\u{00A0} tốt \n\n cho bạn"))->toBe(['Giá tốt', 'cho bạn']);
});

/** @return array{texts: list<string>, back: list<string>, left: list<string>} */
function atlBack(array $read, array $form, array $changes, string $job): array
{
    $reader = (new ReflectionClass(EntryPassages::class))->newInstanceWithoutConstructor();
    ['source' => $source] = $done = AiTextPlacing::of($reader, atlText($read), atlText($form))->giveBack(atlText($read), $changes, $job);
    unset($done['source']);

    return ['texts' => atlTexts($source), ...$done];
}

it('takes the texts of one job back, only where they still stand', function (): void {
    $read = ['mở', 'hai', 'ba'];
    $changes = [atlChange($read, 0, 'mở mới'), atlChange($read, 1, 'hai mới'), atlChange($read, 0, "lời đáp\nvà thêm", 'sections')];
    $in = atlPut($read, $read, $changes)['texts'];
    expect($in)->toBe(['mở mới', 'lời đáp', 'và thêm', 'hai mới', 'ba'])
        ->and(atlBack($read, $in, $changes, 'polish'))->toBe(['texts' => ['mở', 'lời đáp', 'và thêm', 'hai', 'ba'], 'back' => ['0', '1'], 'left' => []])
        ->and(atlBack($read, $in, $changes, 'sections'))->toBe(['texts' => ['mở mới', 'hai mới', 'ba'], 'back' => ['2'], 'left' => []])
        // the person wrote over one of them
        ->and(atlBack($read, ['mở mới', 'lời đáp', 'và thêm', 'chữ của tôi', 'ba'], $changes, 'polish'))->toBe(['texts' => ['mở', 'lời đáp', 'và thêm', 'chữ của tôi', 'ba'], 'back' => ['0'], 'left' => ['1']])
        // nothing went in, so nothing is there to go
        ->and(atlBack($read, $read, $changes, 'polish'))->toBe(['texts' => $read, 'back' => [], 'left' => []]);
});

it('puts in unasked only what never went in, and with a job named that job alone', function (): void {
    $read = ['mở', 'hai'];
    $changes = [[...atlChange($read, 0, 'mở mới'), 'applied' => true], atlChange($read, 1, 'lời kết', 'outro')];

    expect(atlPut($read, $read, AiTextPlacing::asked($changes)))->toBe(['texts' => ['mở', 'hai', 'lời kết'], 'put' => ['1'], 'there' => [], 'left' => []])
        ->and(atlPut($read, $read, AiTextPlacing::asked($changes, 'polish')))->toBe(['texts' => ['mở mới', 'hai'], 'put' => ['0'], 'there' => [], 'left' => []])
        // one that stands is told whether it is asked for or not, and one written over is no text left out
        ->and(atlPut($read, ['mở mới', 'hai'], AiTextPlacing::asked($changes))['there'])->toBe(['0'])
        ->and(atlPut($read, ['chữ khác', 'hai'], AiTextPlacing::asked($changes))['left'])->toBe([]);
});

it('puts a new heading and a new list in and gives the old ones back', function (): void {
    $form = AiTextSource::draft([['heading' => 'Mục cũ', 'blocks' => [new PostBlock(PostBlockKind::Paragraph, text: 'mở'), new PostBlock(PostBlockKind::Checklist, items: ['một', 'hai'])]]]);
    $passages = DraftPassages::read($form->rows);
    $of = static fn (int $at, string $now): array => ['job' => 'keyword', 'action' => 'replace', 'place' => $passages[$at]->place, 'mark' => $passages[$at]->mark, 'text' => $now, 'markup' => false,
        'heading' => $at === 0, 'was' => $passages[$at]->text, 'now' => $now, 'words' => 1, 'to_read' => [], 'lost' => [], 'kept' => true];
    $changes = [$of(0, 'Mục mới'), $of(2, "một mới\nhai mới")];
    $reader = (new ReflectionClass(EntryPassages::class))->newInstanceWithoutConstructor();
    $in = AiTextPlacing::of($reader, $form, $form)->put($changes);
    $out = AiTextPlacing::of($reader, $form, $in['source'])->giveBack($form, $changes, 'keyword');

    expect($in['put'])->toBe(['0', '1'])->and($in['source']->rows[0]['heading'])->toBe('Mục mới')->and($in['source']->rows[0]['blocks'][1]->items)->toBe(['một mới', 'hai mới'])
        ->and($out['back'])->toBe(['0', '1'])->and($out['source']->toStorage())->toBe($form->toStorage());
});
