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
