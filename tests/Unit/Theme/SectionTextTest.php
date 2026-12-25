<?php

declare(strict_types=1);

use App\Modules\Cms\Casts\SanitizedPageBody;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Shared\Support\RichTextSanitizer;
use App\Modules\Theme\Components\SectionText;
use App\Modules\Theme\Rendering\RichHtml;

/*
 * The text of «Giới thiệu» and «Văn bản»: one formatted text of the simple kind. A block saved with plain
 * paragraphs reads as the same text formatted; nothing it holds becomes markup.
 */

it('reads plain paragraphs as the same text formatted, escaped, line breaks kept', function (): void {
    $props = ['heading' => 'H', 'paragraphs' => ["Dòng một\nDòng **hai**", '  ', '<img src=x onerror=1> & "q"']];

    expect(SectionText::settle('richtext', $props))->toBe([
        'heading' => 'H',
        'html' => '<p>Dòng một<br />Dòng <strong>hai</strong></p><p>&lt;img src=x onerror=1&gt; &amp; "q"</p>',
    ])->and(SectionText::settle('about', $props)['html'])
        ->toBe('<p>Dòng một<br />Dòng **hai**</p><p>&lt;img src=x onerror=1&gt; &amp; "q"</p>');
});

it('takes the formatted text when both are there, and leaves other blocks and textless ones alone', function (): void {
    expect(SectionText::settle('about', ['html' => '<p>A</p>', 'paragraphs' => ['B']]))->toBe(['html' => '<p>A</p>'])
        ->and(SectionText::settle('about', ['heading' => 'H']))->toBe(['heading' => 'H'])
        ->and(SectionText::settle('features', ['paragraphs' => ['B']]))->toBe(['paragraphs' => ['B']])
        ->and(SectionText::dropReplaced('about', ['paragraphs' => ['B']]))->toBe(['paragraphs' => ['B']])
        ->and(SectionText::dropReplaced('about', ['html' => '', 'paragraphs' => ['B']]))->toBe(['html' => '']);
});

it('keeps the simple marks and reduces everything else to its words', function (string $sent, string $stored): void {
    $sanitizer = new RichTextSanitizer;
    $clean = $sanitizer->simple($sent);

    expect($clean)->toBe($stored)
        ->and($sanitizer->simple($clean))->toBe($clean)
        ->and(RichHtml::looksSanitized($clean))->toBeTrue()
        ->and(RichTextSanitizer::looksSimple($clean))->toBeTrue();
})->with([
    'the simple marks' => [
        '<h3>T</h3><p><strong>a</strong> <em>b</em> <u>c</u> <a href="https://x.vn/">d</a><br>e</p><ul><li>1</li></ul><ol><li>2</li></ol><blockquote><p>q</p></blockquote><h4>S</h4>',
        '<h3>T</h3><p><strong>a</strong> <em>b</em> <u>c</u> <a href="https://x.vn/">d</a><br />e</p><ul><li>1</li></ul><ol><li>2</li></ol><blockquote><p>q</p></blockquote><h4>S</h4>',
    ],
    'b and i' => ['<p><b>a</b><i>b</i></p>', '<p><strong>a</strong><em>b</em></p>'],
    'large headings' => ['<h1>A</h1><h2 style="color:red">B</h2><p>c</p>', '<p>A</p><p>B</p><p>c</p>'],
    'style and class' => ['<p style="color:red" class="x">a <span style="color:red">b</span></p>', '<p>a b</p>'],
    'script' => ['<p>a<script>alert(1)</script></p><p onclick="x()">b <a href="javascript:x()">c</a></p>', '<p>a</p><p>b <a>c</a></p>'],
    'picture and video' => ['<p>a</p><figure><img data-media-id="5"></figure><iframe src="https://www.youtube.com/embed/x"></iframe>', '<p>a</p>'],
    'bare words' => ['a <strong>b</strong>', '<p>a <strong>b</strong></p>'],
    'nothing' => ['', ''],
]);

it('gives each row of a table a paragraph of its own', function (): void {
    $clean = (new RichTextSanitizer)->simple('<table><tbody><tr><td>A</td><td><p>B</p></td></tr><tr><td>C</td></tr></tbody></table>');

    expect(preg_replace('/\s+/', ' ', strip_tags(str_replace('</p>', '|', $clean))))->toMatch('/A ?\|? ?B.*\|.*C/')
        ->and($clean)->not->toContain('<t')
        ->and(RichTextSanitizer::looksSimple($clean))->toBeTrue();
});

it('sees what the simple kind does not hold', function (string $html): void {
    expect(RichTextSanitizer::looksSimple($html))->toBeFalse();
})->with(['<h2>a</h2>', '<p style="color:red;">a</p>', '<img data-media-id="1" />', '<div class="rte-embed"></div>', '<hr />', '<span>a</span>', '<pre>a</pre>']);

it('splits a text into the elements at its top', function (): void {
    expect(SectionText::parts('<p>a<br />b</p> <ul><li><p>c</p></li></ul>'."\n".'<h3>d</h3>e'))->toBe([
        ['tag' => 'p', 'html' => '<p>a<br />b</p>'],
        ['tag' => 'ul', 'html' => '<ul><li><p>c</p></li></ul>'],
        ['tag' => 'h3', 'html' => '<h3>d</h3>'],
        ['tag' => '', 'html' => 'e'],
    ]);
});

it('reads a letter: the greeting first, the last two paragraphs its signature', function (): void {
    expect(SectionText::about('<p>Kính gửi</p><ul><li>x</li></ul><p>Tên</p><p>Chức vụ</p><p><br /></p>', true))->toBe([
        'body' => '<p class="about__paragraph about__paragraph--greeting">Kính gửi</p><ul><li>x</li></ul>',
        'signature' => '<p class="about__signer">Tên</p><p class="about__signer-role">Chức vụ</p>',
    ])->and(SectionText::about('<p>a</p><p>b</p>', true)['signature'])->toBe('')
        ->and(SectionText::about('<p>a</p><p>b</p><ul><li>c</li></ul>', true)['signature'])->toBe('')
        ->and(SectionText::about('<p>a</p><p>b</p><p>c</p>', false))->toBe([
            'body' => '<p class="about__paragraph">a</p><p class="about__paragraph">b</p><p class="about__paragraph">c</p>',
            'signature' => '',
        ]);
});

it('counts a text kept as plain paragraphs and the same text formatted as one body', function (): void {
    $cast = new SanitizedPageBody;
    $body = static fn (array $props): array => ['blocks' => [['type' => 'about', 'props' => ['heading' => 'H'] + $props]]];
    $old = $body(['paragraphs' => ["a & b\nc", 'd']]);

    expect($cast->compare(new EntryTranslation, 'body', $old, $body(['html' => '<p>a &amp; b<br />c</p><p>d</p>'])))->toBeTrue()
        ->and($cast->compare(new EntryTranslation, 'body', $old, $body(['html' => '<p>a &amp; b</p><p>d</p>'])))->toBeFalse();
});
