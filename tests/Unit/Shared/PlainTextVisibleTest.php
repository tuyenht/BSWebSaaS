<?php

declare(strict_types=1);

use App\Modules\Shared\Support\PlainText;

it('counts only text a person can see', function (string $value, bool $visible): void {
    expect(PlainText::hasVisible($value))->toBe($visible);
})->with([
    'empty' => ['', false],
    'ascii spaces and breaks' => [" \t\r\n ", false],
    'no-break space' => ["\u{00A0}", false],
    'zero-width space' => ["\u{200B}", false],
    'ideographic space and a direction mark' => ["\u{3000}\u{200E}", false],
    'a word' => ['Khoan', true],
    'a digit between no-break spaces' => ["\u{00A0}5\u{00A0}", true],
    'an emoji' => ['👍', true],
    'punctuation' => ['—', true],
    'invalid UTF-8' => ["\xC3\x28", false],
]);

it('counts only text a person can see in formatted text', function (string $html, bool $visible): void {
    expect(PlainText::htmlHasVisible($html))->toBe($visible);
})->with([
    'an empty paragraph' => ['<p></p>', false],
    'a no-break space entity' => ['<p>&nbsp;</p>', false],
    'a zero-width space entity' => ['<p>&#8203;</p>', false],
    'a byte-order mark' => ["<p>\u{FEFF}</p>", false],
    'a word in bold' => ['<p><strong>Khoan</strong></p>', true],
    'an escaped sign' => ['<p>&lt;50mm</p>', true],
]);

it('takes out tags and comments, and keeps a sign that opens none', function (string $text, string $words): void {
    expect((string) preg_replace('/\s+/', ' ', PlainText::withoutTags($text)))->toBe($words);
})->with([
    'tags' => ['<p>Một <strong>hai</strong></p>', 'Một hai'],
    'a sign before a number' => ['Sai số <5 mm', 'Sai số <5 mm'],
    'the same before a real tag' => ['Sai số <5 mm, <b>đạt</b>', 'Sai số <5 mm, đạt'],
    'smaller or equal' => ['dày <=10 mm', 'dày <=10 mm'],
    'a letter after the sign, nothing closes it' => ['a <b thì đổi chỗ', 'a < b thì đổi chỗ'],
    'a greater sign in an attribute' => ['<a title="a > b">xem</a> tiếp', 'xem tiếp'],
    'a sign in an attribute' => ['<a title="<5 mm">xem</a>', 'xem'],
    'a comment that holds a sign and a tag' => ['Một <!-- <5 <b>x</b> --> hai', 'Một hai'],
    'a closing tag and an upper-case one' => ['<P>Một</P>', 'Một'],
    'broken UTF-8 stays' => ["\xC3 <5 mm <b>x</b>", "\xC3 <5 mm x"],
    'a sign before a tag never makes a tag of what follows' => ['<<b>script>x<</b>/p', '< script>x< /p'],
    'the mark it works with is not taken for a sign' => ["\x01b>x", 'b>x'],
    'a sign after the last tag' => ['<b>Lưu ý:</b> dung sai <5 mm', 'Lưu ý: dung sai <5 mm'],
    'a sign before a letter after the last tag' => ['<b>a</b> c <d e', 'a c < d e'],
    'nothing' => ['', ''],
]);
