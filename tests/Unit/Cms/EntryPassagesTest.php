<?php

declare(strict_types=1);

use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Cms\Support\EntryPassages;
use App\Modules\Cms\Support\EntryProseBody;
use App\Modules\Cms\Support\GridCategoryKey;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Shared\Ai\Checks\CheckCode;
use App\Modules\Shared\Ai\Checks\CheckInput;
use App\Modules\Shared\Ai\Checks\Passage;
use App\Modules\Shared\Ai\Checks\PassageChange;
use App\Modules\Shared\Ai\Checks\PassageKind;
use App\Modules\Shared\Ai\Checks\PassageRefusal;
use App\Modules\Shared\Ai\Checks\PassageResult;
use App\Modules\Shared\Ai\Checks\TextChecks;
use App\Modules\Shared\Support\RichTextSanitizer;
use App\Modules\Shared\Support\UntranslatedTextTranslator;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\SectionComponent;
use App\Modules\Theme\Providers\ThemeServiceProvider;

/*
 * The passages of a stored text: read in order, changed only while their mark is right, everything else byte
 * for byte as it was. The blocks are the platform's own, with their own schemas.
 */

function entryPassages(): EntryPassages
{
    static $made = null;
    if ($made === null) {
        $registry = new ComponentRegistry;
        foreach ((new ReflectionClassConstant(ThemeServiceProvider::class, 'SECTION_SCHEMAS'))->getValue() as $type => $schema) {
            $registry->register($type, new SectionComponent('x', $schema));
        }
        $sanitizer = new RichTextSanitizer;
        $made = new EntryPassages(
            new EntryProseBody(new MediaUrlResolver, $sanitizer),
            new BlockLayoutTranslation($registry, new GridCategoryKey, new UntranslatedTextTranslator, $sanitizer),
            $registry,
        );
    }

    return $made;
}

function writtenMark(string $html, int $place): string
{
    return entryPassages()->written($html)[$place]->mark;
}

/** @param  list<array<string, mixed>>  $blocks */
function layoutMark(array $blocks, string $place): string
{
    foreach (entryPassages()->layout($blocks) as $passage) {
        if ($passage->place === $place) {
            return $passage->mark;
        }
    }

    return 'none';
}

const ENTRY_BODY = '<h2 style="text-align:center;">Thép &amp; gang</h2>'."\n"
    .'<p>Thép <strong>tốt</strong><br />và <a href="/gia">bảng giá</a>.</p>'
    .'<ul><li>Một<ul><li>Hai</li></ul></li><li>Ba</li></ul>'
    .'<figure><img data-media-id="5" alt="Xưởng" /><figcaption>Chú thích</figcaption></figure>'
    .'<table><tbody><tr><td>A</td><td>B</td></tr></tbody></table>'
    .'<p><img data-media-id="6" /></p>'
    .'<blockquote><p>Trích</p></blockquote>'
    .'<x-new data-a="1 > 0"><p>Lạ</p></x-new><hr />'
    .'<div class="bs-video"><iframe src="https://www.youtube.com/embed/SxwkhMy4Ywo"></iframe></div>'
    .'Chữ <em>rời</em>';

it('reads one passage per top-level element', function (): void {
    $read = array_map(fn (Passage $p): array => [$p->place, $p->kind, $p->level, $p->text, $p->editable, $p->links, $p->pictures], entryPassages()->written(ENTRY_BODY));

    expect($read)->toBe([
        ['0', PassageKind::Heading, 2, 'Thép & gang', true, [], 0],
        ['1', PassageKind::Paragraph, 0, "Thép tốt\nvà bảng giá.", true, ['/gia'], 0],
        ['2', PassageKind::List, 0, "Một\nHai\nBa", true, [], 0],
        ['3', PassageKind::Picture, 0, 'Chú thích', false, [], 1],
        ['4', PassageKind::Table, 0, "A\nB", false, [], 0],
        ['5', PassageKind::Picture, 0, '', false, [], 1],
        ['6', PassageKind::Paragraph, 0, 'Trích', true, [], 0],
        ['7', PassageKind::Other, 0, 'Lạ', false, [], 0],
        ['8', PassageKind::Other, 0, '', false, [], 0],
        ['9', PassageKind::Other, 0, '', false, [], 0],
        ['10', PassageKind::Paragraph, 0, 'Chữ rời', false, [], 0],
    ])->and(entryPassages()->written(ENTRY_BODY)[1]->markup)->toBe('Thép <strong>tốt</strong><br />và <a href="/gia">bảng giá</a>.');
});

it('gives nothing back changed when nothing is asked', function (string $html): void {
    $result = entryPassages()->changeWritten($html, []);

    expect($result->content)->toBe($html)->and($result->refused)->toBe([]);
})->with([ENTRY_BODY, '', " \n", 'a < b', '<p>a', '<p>a</p></p>', "<p>\xff</p>"]);

it('replaces a passage and keeps every other byte', function (): void {
    $result = entryPassages()->changeWritten(ENTRY_BODY, [
        PassageChange::replace('0', writtenMark(ENTRY_BODY, 0), "Gang <5mm\n& thép"),
        PassageChange::replace('1', writtenMark(ENTRY_BODY, 1), 'Xem <a href="/gia" onclick="x()">giá thép</a> <em>ngay</em>.', true),
        PassageChange::replace('2', writtenMark(ENTRY_BODY, 2), '<li>Bốn</li><li>Năm</li>', true),
        PassageChange::replace('6', writtenMark(ENTRY_BODY, 6), "Một\nHai"),
    ]);

    expect($result->refused)->toBe([])->and($result->content)->toBe(str_replace(
        ['Thép &amp; gang', 'Thép <strong>tốt</strong><br />và <a href="/gia">bảng giá</a>.', '<li>Một<ul><li>Hai</li></ul></li><li>Ba</li>', '<p>Trích</p>'],
        ['Gang &lt;5mm &amp; thép', 'Xem <a href="/gia">giá thép</a> <em>ngay</em>.', '<li>Bốn</li><li>Năm</li>', '<p>Một</p><p>Hai</p>'],
        ENTRY_BODY,
    ))->and($result->places)->toHaveCount(11)->and($result->places[10])->toBe('10');
});

it('inserts and appends, and says where every passage stands now', function (): void {
    $html = '<h2>A</h2> <p>B</p><table><tbody><tr><td>C</td></tr></tbody></table>'."\n";
    $result = entryPassages()->changeWritten($html, [
        PassageChange::insertAfter('0', writtenMark($html, 0), "Một & hai.\nBa."),
        PassageChange::append('<h2 onclick="x">Kết</h2><ul><li>D</li></ul>', true),
        PassageChange::insertAfter('2', writtenMark($html, 2), 'Sau bảng.'),
    ]);

    expect($result->content)->toBe('<h2>A</h2><p>Một &amp; hai.</p><p>Ba.</p> <p>B</p><table><tbody><tr><td>C</td></tr></tbody></table><h2>Kết</h2><ul><li>D</li></ul><p>Sau bảng.</p>'."\n")
        ->and($result->refused)->toBe([])
        ->and($result->places)->toBe(['0', '3', '4'])
        ->and($result->added)->toBe(['1', '2', '5', '6', '7']);
});

it('appends to an empty body', function (string $empty): void {
    $result = entryPassages()->changeWritten($empty, [PassageChange::append('Mở đầu.'), PassageChange::replace('0', 'x', 'a')]);

    expect($result->content)->toBe('<p>Mở đầu.</p>'.$empty)->and($result->added)->toBe(['0'])
        ->and($result->refused)->toBe([['change' => 1, 'place' => '0', 'why' => PassageRefusal::Missing]])
        ->and(entryPassages()->written($empty))->toBe([]);
})->with(['', " \n"]);

it('refuses a change of a written body and leaves it as it is', function (PassageChange $change, PassageRefusal $why): void {
    $result = entryPassages()->changeWritten(ENTRY_BODY, [$change]);

    expect($result->content)->toBe(ENTRY_BODY)->and($result->refused)->toBe([['change' => 0, 'place' => $change->place, 'why' => $why]]);
})->with([
    'no such place' => [fn () => PassageChange::replace('99', 'x', 'a'), PassageRefusal::Missing],
    'a place that is no number' => [fn () => PassageChange::replace('hero-one.heading', 'x', 'a'), PassageRefusal::Missing],
    'changed since' => [fn () => PassageChange::replace('0', writtenMark(ENTRY_BODY, 1), 'a'), PassageRefusal::Changed],
    'an insertion behind a changed one' => [fn () => PassageChange::insertAfter('0', 'x', 'a'), PassageRefusal::Changed],
    'a picture' => [fn () => PassageChange::replace('3', writtenMark(ENTRY_BODY, 3), 'a'), PassageRefusal::Fixed],
    'a table' => [fn () => PassageChange::replace('4', writtenMark(ENTRY_BODY, 4), 'a'), PassageRefusal::Fixed],
    'a paragraph with a picture' => [fn () => PassageChange::replace('5', writtenMark(ENTRY_BODY, 5), 'a'), PassageRefusal::Fixed],
    'an unknown element' => [fn () => PassageChange::replace('7', writtenMark(ENTRY_BODY, 7), 'a'), PassageRefusal::Fixed],
    'loose words' => [fn () => PassageChange::replace('10', writtenMark(ENTRY_BODY, 10), 'a'), PassageRefusal::Fixed],
    'nothing to see' => [fn () => PassageChange::replace('0', writtenMark(ENTRY_BODY, 0), '<strong>&nbsp;</strong><br>', true), PassageRefusal::Blank],
    'an insertion of nothing' => [fn () => PassageChange::append(" \n\u{200B}"), PassageRefusal::Blank],
    'a link lost' => [fn () => PassageChange::replace('1', writtenMark(ENTRY_BODY, 1), 'Thép tốt.'), PassageRefusal::Links],
    'a link changed' => [fn () => PassageChange::replace('1', writtenMark(ENTRY_BODY, 1), '<a href="/khac">giá</a>', true), PassageRefusal::Links],
    'a link emptied' => [fn () => PassageChange::replace('1', writtenMark(ENTRY_BODY, 1), 'Giá <a href="/gia"> </a>', true), PassageRefusal::Links],
    'a link more' => [fn () => PassageChange::replace('0', writtenMark(ENTRY_BODY, 0), 'A <a href="https://evil.example">b</a>', true), PassageRefusal::Links],
    'an empty link more' => [fn () => PassageChange::append('<p>A<a href="https://evil.example"></a></p>', true), PassageRefusal::Links],
    'an inserted link' => [fn () => PassageChange::append('<p><a href="/a">b</a></p>', true), PassageRefusal::Links],
    'a picture put in' => [fn () => PassageChange::replace('0', writtenMark(ENTRY_BODY, 0), 'A<img data-media-id="9">', true), PassageRefusal::NotText],
    'a script' => [fn () => PassageChange::append('<p>a</p><script>alert(1)</script>', true), PassageRefusal::NotText],
    'a frame' => [fn () => PassageChange::append('<iframe src="https://www.youtube.com/embed/SxwkhMy4Ywo">a</iframe>', true), PassageRefusal::NotText],
    'a table put in' => [fn () => PassageChange::append('<table><tbody><tr><td>a</td></tr></tbody></table>', true), PassageRefusal::NotText],
    'loose words put in' => [fn () => PassageChange::append('a <b>b</b>', true), PassageRefusal::NotText],
    'broken markup' => [fn () => PassageChange::replace('0', writtenMark(ENTRY_BODY, 0), 'a <b>b', true), PassageRefusal::NotText],
    'a way out of the element' => [fn () => PassageChange::replace('0', writtenMark(ENTRY_BODY, 0), 'a</h2><h2>b', true), PassageRefusal::NotText],
    'two lists for one' => [fn () => PassageChange::replace('2', writtenMark(ENTRY_BODY, 2), '<ul><li>y</li></ul><ul><li>z</li></ul>', true), PassageRefusal::NotText],
    'a list as plain lines, when it nests' => [fn () => PassageChange::replace('2', writtenMark(ENTRY_BODY, 2), "a\nb"), PassageRefusal::NotText],
    'a paragraph in a heading' => [fn () => PassageChange::replace('0', writtenMark(ENTRY_BODY, 0), '<ul><li>b</li></ul>', true), PassageRefusal::NotText],
    'too long' => [fn () => PassageChange::append(str_repeat('a', ValidPageJson::MAX_HTML_CHARS)), PassageRefusal::TooLarge],
]);

it('cleans what goes in', function (string $markup, string $stored): void {
    $result = entryPassages()->changeWritten('<p>a</p>', [PassageChange::replace('0', writtenMark('<p>a</p>', 0), $markup, true)]);

    expect($result->content)->toBe('<p>'.$stored.'</p>');
})->with([
    'handlers and classes' => ['<strong onclick="x()" class="sf-hero">b</strong>', '<strong>b</strong>'],
    'styles' => ['<span style="color:#ff0000;position:fixed">b</span>', '<span style="color:#ff0000;">b</span>'],
    'control characters' => ["b\x07c", 'bc'],
]);

it('takes one element for one: a second list or quote beside it is refused, one inside an entry is kept', function (string $html, string $sent, ?string $stored): void {
    $result = entryPassages()->changeWritten($html, [PassageChange::replace('0', writtenMark($html, 0), $sent, true)]);

    expect($result->content)->toBe($stored ?? $html)
        ->and(array_column($result->refused, 'why'))->toBe($stored === null ? [PassageRefusal::NotText] : []);
})->with([
    'two quotes' => ['<blockquote><p>a</p></blockquote>', '<blockquote><p>y</p></blockquote><blockquote><p>z</p></blockquote>', null],
    'one quote' => ['<blockquote><p>a</p></blockquote>', '<blockquote><p>y</p></blockquote>', '<blockquote><p>y</p></blockquote>'],
    'a list and one of the other kind' => ['<ol><li>a</li></ol>', '<ol><li>y</li></ol><ul><li>z</li></ul>', null],
    'words before a list' => ['<ul><li>a</li></ul>', 'Danh sách:<ul><li>y</li></ul>', null],
    'a list in a code fence' => ['<ul><li>a</li></ul>', "```html\n<ul><li>y</li></ul>\n```", null],
    'a list that holds only a list' => ['<ul><li>a</li></ul>', '<ul><ul><li>y</li></ul></ul>', null],
    'two lists with much space around' => ['<ul><li>a</li></ul>', '<ul><li>y</li></ul><ul><li>z</li></ul>'.str_repeat(' ', ValidPageJson::MAX_BYTES), null],
    'a quote that opens with a quote' => ['<blockquote><p>a</p></blockquote>', '<blockquote><p>y</p></blockquote><p>z</p>', '<blockquote><blockquote><p>y</p></blockquote><p>z</p></blockquote>'],
    'a list behind an entry' => ['<ul><li>a</li></ul>', '<li>y</li><ul><li>z</li></ul>', '<ul><li>y<ul><li>z</li></ul></li></ul>'],
    'a list inside an entry' => ['<ul><li>a</li></ul>', '<li>y<ul><li>z</li></ul></li>', '<ul><li>y<ul><li>z</li></ul></li></ul>'],
]);

it('names every refused change and makes the others', function (): void {
    $html = '<p>a</p><p>b</p><p>c</p>';
    $result = entryPassages()->changeWritten($html, [
        PassageChange::replace('0', writtenMark($html, 0), 'A'),
        PassageChange::replace('1', 'old', 'B'),
        PassageChange::replace('0', writtenMark($html, 0), 'AA'),
        PassageChange::replace('2', writtenMark($html, 2), 'C'),
    ]);

    expect($result->content)->toBe('<p>A</p><p>b</p><p>C</p>')->and($result->refused)->toBe([
        ['change' => 1, 'place' => '1', 'why' => PassageRefusal::Changed],
        ['change' => 2, 'place' => '0', 'why' => PassageRefusal::Twice],
    ]);
});

it('marks a passage by what it says and how, not by how it is written down', function (): void {
    $mark = fn (string $html): string => writtenMark($html, 0);
    $one = $mark('<p style="text-align: center">Thép&nbsp;&amp; <a href="/a" title="b">gang</a><br />tốt</p>');

    expect($mark('<P style="text-align:center;">Thép'."\u{00A0}".'&#38;  <a title=\'b\' href="/a">gang</a><br>tốt</P>'))->toBe($one);
    foreach ([
        '<p style="text-align: center">Thép&nbsp;&amp; <a href="/x" title="b">gang</a><br />tốt</p>',
        '<p style="text-align: center">Thép&nbsp;&amp; <a href="/a" title="b"><b>gang</b></a><br />tốt</p>',
        '<p>Thép&nbsp;&amp; <a href="/a" title="b">gang</a><br />tốt</p>',
        '<p style="text-align: center">thép&nbsp;&amp; <a href="/a" title="b">gang</a><br />tốt</p>',
    ] as $other) {
        expect($mark($other))->not->toBe($one);
    }
    expect($mark('<p>&lt;b&gt;a&lt;/b&gt;</p>'))->not->toBe($mark('<p><b>a</b></p>'));
});

it('keeps broken markup from its first fault to the end as one passage', function (string $broken, int $sound): void {
    $html = '<p>a</p>'.$broken;
    $read = entryPassages()->written($html);
    $last = $read[$sound];
    $result = entryPassages()->changeWritten($html, [
        PassageChange::replace('0', $read[0]->mark, 'A'),
        PassageChange::replace((string) $sound, $last->mark, 'b'),
        PassageChange::insertAfter((string) $sound, $last->mark, 'b'),
        PassageChange::append('b'),
    ]);

    expect($read)->toHaveCount($sound + 1)->and($last->kind)->toBe(PassageKind::Other)->and($last->editable)->toBeFalse()
        ->and($result->content)->toBe('<p>A</p>'.$broken)
        ->and(array_column($result->refused, 'why'))->toBe([PassageRefusal::Fixed, PassageRefusal::Malformed, PassageRefusal::Malformed]);
})->with([
    'never closed' => ['<p>b <b>c</p><p>d</p>', 1],
    'closed twice' => ['<p>b</p></p><p>c</p>', 2],
    'a list in a paragraph' => ['<p>b<ul><li>c</li></ul></p>', 1],
    'entries not closed' => ['<ul><li>b<li>c</ul>', 1],
    'a comment' => ['<!-- <p>b --><p>c</p>', 1],
    'a script' => ['<script>"</p><p>"</script><p>c</p>', 1],
    'an open quote' => ['<p title="b>c</p>', 1],
    'markup in a frame' => ['<iframe><p>b</p></iframe>', 1],
    'the end inside a tag' => ['<p>b</p><p', 2],
    'loose words never closed' => ['b <b>c', 1],
]);

const ENTRY_LAYOUT = [
    ['id' => 'hero-one', 'type' => 'hero', 'props' => ['heading' => 'Xưởng An Vinh', 'cta_label' => 'Gọi', 'cta_url' => '/lien-he', 'mark' => 7]],
    ['type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => 'Giá?', 'a' => 'Tuỳ bản vẽ.'], ['q' => 'Ở đâu?', 'a' => '']]]],
    ['id' => 'hidden-one', 'disabled' => true, 'type' => 'hero', 'props' => ['heading' => 'Ẩn']],
    ['id' => 'hero-one', 'type' => 'richtext_html', 'props' => ['html' => '<p>Một <a href="/a">b</a></p><p>Hai</p>']],
    ['id' => 'picture-one', 'type' => 'richtext_html', 'props' => ['html' => '<p>Ảnh</p><img data-media-id="5" />']],
    ['id' => 'unknown-one', 'type' => 'unknown_block', 'props' => ['heading' => 'Lạ']],
];

it('reads one passage per text of a layout a visitor sees', function (): void {
    $read = array_map(fn (Passage $p): array => [$p->place, $p->kind, $p->level, $p->text, $p->editable, $p->pictures], entryPassages()->layout(ENTRY_LAYOUT));

    expect($read)->toContain(
        ['hero-one.heading', PassageKind::Heading, 2, 'Xưởng An Vinh', true, 0],
        ['hero-one.cta_label', PassageKind::Label, 0, 'Gọi', true, 0],
        ['block-2.heading', PassageKind::Heading, 2, 'Hỏi đáp', true, 0],
        ['block-2.items.0.q', PassageKind::Heading, 3, 'Giá?', true, 0],
        ['block-2.items.0.a', PassageKind::Paragraph, 0, 'Tuỳ bản vẽ.', true, 0],
        ['block-4.html', PassageKind::Paragraph, 0, "Một b\nHai", true, 0],
        ['picture-one.html', PassageKind::Paragraph, 0, 'Ảnh', false, 1],
    )->and(array_filter(array_column($read, 0), fn (string $place): bool => str_starts_with($place, 'hidden-one.') || str_starts_with($place, 'unknown-one.')))->toBe([])
        ->and(entryPassages()->layout([]))->toBe([]);
});

it('changes texts of a layout and keeps every other prop, block and id', function (): void {
    $change = fn (string $place, string $text, bool $markup = false): PassageChange => PassageChange::replace($place, layoutMark(ENTRY_LAYOUT, $place), $text, $markup);
    $result = entryPassages()->changeLayout(ENTRY_LAYOUT, [
        $change('hero-one.heading', "Xưởng\nBảo <Sơn>"),
        $change('block-2.items.0.a', "Tuỳ.\nHỏi ngay."),
        $change('block-4.html', '<h2>Mới</h2><p onclick="x"><a href="/a">c</a></p>', true),
    ]);
    $expected = ENTRY_LAYOUT;
    $expected[0]['props']['heading'] = 'Xưởng Bảo <Sơn>';
    $expected[1]['props']['items'][0]['a'] = "Tuỳ.\nHỏi ngay.";
    $expected[3]['props']['html'] = '<h2>Mới</h2><p><a href="/a">c</a></p>';

    expect($result->content)->toBe($expected)->and($result->refused)->toBe([]);
});

it('inserts a block of formatted text behind the block of its place and at the end', function (): void {
    $result = entryPassages()->changeLayout(ENTRY_LAYOUT, [
        PassageChange::insertAfter('hero-one.cta_label', layoutMark(ENTRY_LAYOUT, 'hero-one.cta_label'), 'Trả lời & hơn'),
        PassageChange::append('<h2>Kết</h2>', true),
    ]);
    $blocks = $result->content;

    expect($blocks)->toHaveCount(8)->and($blocks[0])->toBe(ENTRY_LAYOUT[0])->and($blocks[2])->toBe(ENTRY_LAYOUT[1])
        ->and($blocks[1]['type'])->toBe('richtext_html')->and($blocks[1]['props'])->toBe(['html' => '<p>Trả lời &amp; hơn</p>'])
        ->and($blocks[7]['props'])->toBe(['html' => '<h2>Kết</h2>'])
        ->and($result->added)->toBe([$blocks[1]['id'].'.html', $blocks[7]['id'].'.html'])
        // a block with no id of its own is named by its place, which moved
        ->and($result->places['block-2.items.0.q'])->toBe('block-3.items.0.q')->and($result->places['hero-one.heading'])->toBe('hero-one.heading')
        ->and(layoutMark($blocks, 'block-3.items.0.q'))->toBe(layoutMark(ENTRY_LAYOUT, 'block-2.items.0.q'))
        ->and(entryPassages()->changeLayout([], [PassageChange::append('A')])->content[0]['props'])->toBe(['html' => '<p>A</p>']);
});

it('refuses a change of a layout and leaves it as it is', function (PassageChange $change, PassageRefusal $why): void {
    $result = entryPassages()->changeLayout(ENTRY_LAYOUT, [$change]);

    expect($result->content)->toBe(ENTRY_LAYOUT)->and($result->refused)->toBe([['change' => 0, 'place' => $change->place, 'why' => $why]]);
})->with([
    'a prop that is no text' => [fn () => PassageChange::replace('hero-one.cta_url', 'x', 'a'), PassageRefusal::Missing],
    'a hidden block' => [fn () => PassageChange::replace('hidden-one.heading', 'x', 'a'), PassageRefusal::Missing],
    'changed since' => [fn () => PassageChange::replace('hero-one.heading', 'x', 'a'), PassageRefusal::Changed],
    'a text with a picture' => [fn () => PassageChange::replace('picture-one.html', layoutMark(ENTRY_LAYOUT, 'picture-one.html'), 'a'), PassageRefusal::Fixed],
    'markup in a plain text' => [fn () => PassageChange::replace('hero-one.heading', layoutMark(ENTRY_LAYOUT, 'hero-one.heading'), '<b>a</b>', true), PassageRefusal::NotText],
    'nothing to see' => [fn () => PassageChange::replace('hero-one.heading', layoutMark(ENTRY_LAYOUT, 'hero-one.heading'), " \u{00A0}"), PassageRefusal::Blank],
    'a link lost' => [fn () => PassageChange::replace('block-4.html', layoutMark(ENTRY_LAYOUT, 'block-4.html'), 'a'), PassageRefusal::Links],
    'a script' => [fn () => PassageChange::append('<script>a</script>', true), PassageRefusal::NotText],
]);

it('holds the limits of a page body', function (): void {
    $full = array_fill(0, ValidPageJson::MAX_BLOCKS, ['type' => 'hero', 'props' => ['heading' => 'A']]);
    $heavy = [['id' => 'heavy-a', 'type' => 'hero', 'props' => ['heading' => str_repeat('ệ', 87_000)]], ['id' => 'heavy-b', 'type' => 'hero', 'props' => ['heading' => 'B']]];
    $refusedFor = fn (array $blocks, PassageChange $change): array => [entryPassages()->changeLayout($blocks, [$change])->content === $blocks, entryPassages()->changeLayout($blocks, [$change])->refused[0]['why'] ?? null];

    expect($refusedFor($full, PassageChange::append('B')))->toBe([true, PassageRefusal::TooLarge])
        ->and($refusedFor(array_slice($full, 1), PassageChange::append('B')))->toBe([false, null])
        ->and($refusedFor($heavy, PassageChange::replace('heavy-b.heading', layoutMark($heavy, 'heavy-b.heading'), str_repeat('b', 2_000))))->toBe([true, PassageRefusal::TooLarge])
        ->and($refusedFor($heavy, PassageChange::replace('heavy-b.heading', layoutMark($heavy, 'heavy-b.heading'), 'b')))->toBe([false, null]);
});

it('holds a text of lines to the most its block shows', function (): void {
    $type = null;
    foreach ((new ReflectionClassConstant(ThemeServiceProvider::class, 'SECTION_SCHEMAS'))->getValue() as $name => $schema) {
        foreach ($schema as $list => $spec) {
            foreach (is_array($spec['of'] ?? null) ? $spec['of'] : [] as $prop => $field) {
                if (is_array($field) && isset($field['max_lines'])) {
                    $type = [$name, $list, $prop, $field['max_lines']];
                }
            }
        }
    }
    [$name, $list, $prop, $most] = $type;
    $blocks = [['id' => 'heavy-a', 'type' => $name, 'props' => [$list => [[$prop => 'Một']]]]];
    $place = "heavy-a.{$list}.0.{$prop}";
    $try = fn (int $lines): array => entryPassages()->changeLayout($blocks, [PassageChange::replace($place, layoutMark($blocks, $place), implode("\n\n", array_fill(0, $lines, 'x')))])->refused;

    expect($try($most))->toBe([])->and($try($most + 1)[0]['why'])->toBe(PassageRefusal::TooLarge);
});

it('reads and changes a text at the limit in one pass', function (string $unit): void {
    // 262,144 bytes and at most 100,000 characters: what a body may hold
    $html = str_repeat($unit, intdiv(262_144, strlen($unit)));
    $start = hrtime(true);
    $read = entryPassages()->written($html);
    $seconds = (hrtime(true) - $start) / 1e9;

    expect($seconds)->toBeLessThan(2.0);
})->with([
    'prose' => ['<p>Xưởng cơ khí <strong>của chúng tôi</strong> nhận <a href="/a">tiện</a> &amp; phay.</p>'],
    'short tags' => ['<p>a</p>'], 'loose words' => ['<b>a</b>'], 'never closed' => ['<b>'], 'open tags' => ['<a '], 'open quotes' => ['<a "'],
    'less than' => ['< '], 'spaces' => ['<p a      '], 'comments' => ['<!--'], 'attributes' => ["<p a='"], 'closing alone' => ['</p>'],
]);

it('changes many passages of a long text quickly', function (): void {
    $unit = '<p>Xưởng cơ khí <strong>của chúng tôi</strong> nhận <a href="/a">tiện</a> &amp; phay.</p>';
    $html = str_repeat($unit, 950);
    $read = entryPassages()->written($html);
    $start = hrtime(true);
    $result = entryPassages()->changeWritten($html, array_map(fn (Passage $p): PassageChange => PassageChange::replace($p->place, $p->mark, 'Mới <a href="/a">tiện</a>.', true), $read));
    $seconds = (hrtime(true) - $start) / 1e9;

    expect($result->refused)->toBe([])->and($result->content)->toBe(str_repeat('<p>Mới <a href="/a">tiện</a>.</p>', 950))->and($seconds)->toBeLessThan(10.0);
});

it('returns a written body as it came when a change would make it longer than may be stored', function (string $letter, int $letters): void {
    $html = '<p>a</p><p>'.str_repeat($letter, $letters).'</p>';
    $try = fn (int $more): PassageResult => entryPassages()->changeWritten($html, [PassageChange::replace('0', writtenMark($html, 0), 'b'), PassageChange::append(str_repeat('c', $more))]);

    expect($try(10)->refused)->toBe([])
        ->and($try(2_000)->content)->toBe($html)
        ->and(array_column($try(2_000)->refused, 'why'))->toBe([PassageRefusal::TooLarge, PassageRefusal::TooLarge]);
})->with(['characters' => ['a', 99_900], 'bytes' => ['ệ', 86_900]]);

it('does not read a text longer than any body', function (): void {
    $html = '<p>'.str_repeat('a', 340_000).'</p>';

    expect(entryPassages()->written($html))->toBe([])
        ->and(entryPassages()->changeWritten($html, [PassageChange::append('b')])->content)->toBe($html)
        ->and(entryPassages()->changeWritten($html, [PassageChange::append('b')])->refused[0]['why'])->toBe(PassageRefusal::TooLarge);
});

it('keeps the opening tag of a paragraph the editor wrote, and knows its link again', function (): void {
    $html = '<p style="text-align: right"><a target="_blank" rel="noopener" href="https://a.example/?b=1&amp;c=2">Xem</a></p>';
    $result = entryPassages()->changeWritten($html, [PassageChange::replace('0', writtenMark($html, 0), '<a href="https://a.example/?b=1&amp;c=2">Đọc</a>', true)]);

    expect($result->content)->toBe('<p style="text-align: right"><a href="https://a.example/?b=1&amp;c=2">Đọc</a></p>');
});

it('reads the headings inside a formatted text of a layout, which stays one passage to change', function (): void {
    $blocks = [['id' => 'text-one', 'type' => 'richtext_html', 'props' => ['html' => '<p>Đoạn một.</p>']]];
    $codes = fn (array $blocks): array => array_column(TextChecks::findings(new CheckInput('vi', entryPassages()->layout($blocks), 'gia công cơ khí')), 'code');
    $added = entryPassages()->changeLayout($blocks, [PassageChange::append('<h2>Gia công cơ khí</h2>', true)])->content;
    $titled = [['id' => 'text-one', 'type' => 'richtext_html', 'props' => ['html' => '<h2>Gia công cơ khí</h2><p>Đoạn một.</p>']]];

    expect($codes($blocks))->toContain(CheckCode::KeywordNotInHeading)
        ->and($codes($added))->not->toContain(CheckCode::KeywordNotInHeading)
        ->and($codes($titled))->not->toContain(CheckCode::KeywordNotInHeading)
        // the answer behind it is asked about, and the opening is the paragraph, not the whole text
        ->toContain(CheckCode::SectionWithoutAnswer, CheckCode::KeywordNotInOpening)
        ->and(entryPassages()->layout($titled))->toHaveCount(1);
});

it('asks no answer of a block heading that no prose of its own follows', function (array $block): void {
    $found = TextChecks::findings(new CheckInput('vi', entryPassages()->layout([$block])));

    expect(array_column($found, 'code'))->not->toContain(CheckCode::SectionWithoutAnswer);
})->with([
    'a button' => [['id' => 'hero-one', 'type' => 'hero', 'props' => ['heading' => 'Xưởng An Vinh', 'cta_label' => 'Gọi']]],
    'questions' => [['id' => 'faq-one', 'type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'items' => [['q' => 'Giá?', 'a' => 'x']]]]],
    'an address' => [['id' => 'contact-one', 'type' => 'contact', 'props' => ['heading' => 'Liên hệ', 'address' => 'Số 1 đường Mẫu, Hà Nội']]],
    'what a customer said' => [['id' => 'said-one', 'type' => 'testimonial', 'props' => ['heading' => 'Khách nói', 'items' => [['quote' => 'Làm rất đúng hẹn.', 'name' => 'Lan']]]]],
    'a note' => [['id' => 'partners-one', 'type' => 'partners', 'props' => ['heading' => 'Đối tác', 'note' => 'Và nhiều đơn vị khác.']]],
]);

it('reads an address, a quote and a note as short texts', function (): void {
    $passages = entryPassages()->layout([
        ['id' => 'contact-one', 'type' => 'contact', 'props' => ['heading' => 'Liên hệ', 'address' => 'Số 1 đường Mẫu, Hà Nội']],
        ['id' => 'said-one', 'type' => 'testimonial', 'props' => ['heading' => 'Khách nói', 'items' => [['quote' => 'Làm rất đúng hẹn.', 'name' => 'Lan']]]],
        ['id' => 'partners-one', 'type' => 'partners', 'props' => ['heading' => 'Đối tác', 'note' => 'Và nhiều đơn vị khác.']],
        ['id' => 'text-one', 'type' => 'richtext', 'props' => ['heading' => 'Xưởng', 'paragraphs' => ['Một.', 'Hai.']]],
    ]);

    expect(array_column($passages, 'kind', 'place'))->toMatchArray([
        'contact-one.address' => PassageKind::Label, 'said-one.items.0.quote' => PassageKind::Label, 'partners-one.note' => PassageKind::Label,
        'text-one.paragraphs.0' => PassageKind::Paragraph, 'text-one.paragraphs.1' => PassageKind::Paragraph,
    ]);
});

it('asks an answer of a block heading that its own paragraph follows', function (): void {
    $blocks = [['id' => 'text-one', 'type' => 'richtext', 'props' => ['heading' => 'Xưởng', 'paragraphs' => ['Ngắn.']]]];
    $found = TextChecks::findings(new CheckInput('vi', entryPassages()->layout($blocks)));

    expect(array_column($found, 'code'))->toContain(CheckCode::SectionWithoutAnswer);
});

it('replaces a formatted text of a layout with plain words only where it holds paragraphs alone', function (string $html, bool $taken): void {
    $blocks = [['id' => 'text-one', 'type' => 'richtext_html', 'props' => ['html' => $html]]];
    $result = entryPassages()->changeLayout($blocks, [PassageChange::replace('text-one.html', layoutMark($blocks, 'text-one.html'), "Một.\nHai.")]);

    expect($result->content[0]['props']['html'])->toBe($taken ? '<p>Một.</p><p>Hai.</p>' : $html)
        ->and(array_column($result->refused, 'why'))->toBe($taken ? [] : [PassageRefusal::NotText]);
})->with([
    'paragraphs' => ['<p>a</p><p>b</p>', true],
    'a heading' => ['<h2>a</h2><p>b</p>', false],
    'a list' => ['<p>a</p><ul><li>b</li></ul>', false],
    'a quote' => ['<blockquote><p>a</p></blockquote>', false],
]);

it('takes the whole element sent back as its inside', function (string $html, string $sent, string $stored): void {
    $result = entryPassages()->changeWritten($html, [PassageChange::replace('0', writtenMark($html, 0), $sent, true)]);

    expect($result->content)->toBe($stored)->and($result->refused)->toBe([]);
})->with([
    'a list' => ['<ul><li>x</li></ul>', "<ul><li>y</li></ul>\n", '<ul><li>y</li></ul>'],
    'a paragraph' => ['<p>x</p>', '<p>y</p>', '<p>y</p>'],
]);
