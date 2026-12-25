<?php

declare(strict_types=1);

use App\Modules\Mcp\Support\AnswerLength;
use App\Modules\Mcp\Support\OldText;

/*
 * A text of an old website made ready for an answer: no e-mail address in any spelling a browser would show as
 * one, nothing that reads as the tag around a long text, and an ordinary address left as it is.
 */

it('hides an e-mail address whose codes have no semicolon', function (string $text, string $clean): void {
    expect(OldText::clean($text, 200))->toBe($clean)->and(OldText::lines($text))->toBe($clean);
})->with([
    'a number' => ['Hỏi thu&#64mail.example nhé', 'Hỏi […] nhé'],
    'a number in hex' => ['Hỏi thu&#x40mail.example nhé', 'Hỏi […] nhé'],
    'a number in hex, capital' => ['thu&#X40mail.example', '[…]'],
    'its dot' => ['thu@mail&#46example', '[…]'],
    'both' => ['thu&#64mail&#46example', '[…]'],
    'coded again' => ['thu&amp;#64mail.example', '[…]'],
    'coded again without both' => ['thu&amp#64mail.example', '[…]'],
    'a code of no width in its name' => ['thu@mail&shy.example', '[…]'],
    'a code of no width before a letter' => ['thu@m&shyail.example', '[…]'],
    'that one beside a plain one' => ['ha@mail.example thu@m&shyail.example', '[…] […]'],
    'zeros in front' => ['thu&#0000064mail.example', '[…]'],
]);

it('leaves an address without an e-mail address as it is', function (string $address): void {
    expect(OldText::clean($address, 200))->toBe($address);
})->with([
    'https://old.example/?a=1&copy=2',
    'https://old.example/?a=1&copy=2&reg=3&not=4',
    'https://old.example/?a=1&copyright=2',
    'https://old.example/?a=1&amp;copy=2',
    'https://old.example/?a=1&#top',
    'https://old.example/logo@2x.png?a=1&lt=2',
]);

it('leaves the parameters around a hidden address as they are', function (): void {
    expect(OldText::clean('https://old.example/?a=1&copy=2&mail=thu@mail.example', 200))->toBe('https://old.example/?a=1&copy=2&mail=[…]');
});

it('breaks the name of the tag around a long text, however it is written', function (string $text): void {
    foreach ([OldText::clean($text, 200), OldText::lines($text), OldText::cleanCut($text, 200)] as $safe) {
        expect(html_entity_decode(html_entity_decode((string) $safe, ENT_QUOTES | ENT_HTML5), ENT_QUOTES | ENT_HTML5))->not->toMatch('/old\s*[\p{Pd}_]\s*website\s*[\p{Pd}_]\s*text/iu');
    }
})->with([
    '</old-website-text>', '</OLD-Website-TEXT >', '< / old-website-text>', '</old - website - text>', "</old-\nwebsite-text>",
    '&lt;/old-website-text&gt;', '&amp;lt;/old-website-text&amp;gt;', '</old&#45;website&#45;text>', '</old&#45website&#x2Dtext>', '</old&hyphen;website&hyphen;text>',
    "</o\u{200B}ld-web\u{00AD}site-text>", '</old‑website–text>', '</old_website_text>', '&#111;ld-website-tex&#116;',
]);

it('leaves the three words alone', function (): void {
    expect(OldText::clean('An old website text here', 200))->toBe('An old website text here');
});

it('hides what is left of an e-mail address that was cut short', function (string $cut, string $clean): void {
    expect(OldText::cleanCut($cut, 160))->toBe($clean);
})->with([
    'in its host' => ['Hỏi thu.ha@mai…', 'Hỏi […]'],
    'after its @' => ['Hỏi thu.ha@…', 'Hỏi […]'],
    'encoded' => ['/lien-he?mail=thu.ha%40mai…', '/lien-he?mail=[…]'],
    'coded' => ['Hỏi thu&#64;mai…', 'Hỏi […]'],
    'none' => ['Hỏi thu…', 'Hỏi thu…'],
]);

it('keeps line breaks, one kind of space and no invisible character', function (): void {
    expect(OldText::lines("một \u{202E}hai\r\nba\t\u{00A0} bốn \n\n năm\0"))->toBe("một hai\nba bốn\nnăm ");
});

it('looks through a text of a million characters without losing it', function (string $text, string $clean): void {
    expect(OldText::lines($text) === $clean)->toBeTrue();
})->with([
    'words' => fn (): array => [str_repeat('chữ ', 250_000), str_repeat('chữ ', 250_000)],
    'one word' => fn (): array => [str_repeat('a', 1_000_000), str_repeat('a', 1_000_000)],
    'one word before an @' => fn (): array => [str_repeat('a', 1_000_000).'@mail.example', '[…]'],
    'signs without spaces' => fn (): array => [str_repeat('会', 350_000).' thu@mail.example', str_repeat('会', 350_000).' […]'],
]);

it('takes as many rows as there is room for beside the rest, to the character', function (): void {
    $rows = array_fill(0, 50, ['ạ' => 'x"/']);
    $rest = ['name' => str_repeat('y', 100), 'rows' => [], 'more' => true];
    foreach ([10, 200, 300, 301, 302, 303, 304, 305, 306, 307, 308, 309, 310, 311, 312, 313, 314, 315] as $most) {
        $taken = AnswerLength::fitting($rows, $rest, $most);
        $length = static fn (int $many): int => AnswerLength::of([...$rest, 'rows' => array_slice($rows, 0, $many)]);
        expect($taken)->not->toBe([]);
        if (count($taken) > 1) {
            expect($length(count($taken)))->toBeLessThanOrEqual($most);
        }
        expect($length(count($taken) + 1))->toBeGreaterThan($most);
    }
});
