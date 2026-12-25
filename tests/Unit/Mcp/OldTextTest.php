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

it('leaves what stands before and after an address as it was written', function (string $text, string $clean): void {
    expect(OldText::lines($text))->toBe($clean)->and(OldText::clean($text, 500))->toBe($clean)->and(OldText::cleanCut($text, 500))->toBe($clean);
})->with([
    'Japanese' => ['お問い合わせはinfo@old.exampleまでご連絡ください。受付時間は平日の9時から18時です。', 'お問い合わせは[…]までご連絡ください。受付時間は平日の9時から18時です。'],
    'Chinese' => ['联系邮箱thu@mail.example谢谢您的来信。营业时间为9点。电话01012345678。', '联系邮箱[…]谢谢您的来信。营业时间为9点。电话01012345678。'],
    'Korean' => ['문의는info@old.example로 주세요. 전화 02-123-4567', '문의는[…]로 주세요. 전화 02-123-4567'],
    'Vietnamese' => ['Phòng kinh doanh: thu.hà@mail.example, gọi 0901234567 nhé', 'Phòng kinh doanh: […], gọi 0901234567 nhé'],
    'letters with marks' => ["bưu.điện@bưu-điện.example thu\u{0309}y@mail.example là", '[…] […] là'],
    'two in one paragraph' => ['営業はa@old.example、採用はb@old.example・総務部まで。', '営業は[…]、採用は[…]・総務部まで。'],
    'in Japanese quotation marks' => ['宛先「info@old.example」（平日のみ）', '宛先「[…]」（平日のみ）'],
    'in curly ones' => ['写信“info@old.example”谢谢', '写信“[…]”谢谢'],
    'the long mark on both sides' => ['サーバーinfo@old.exampleーです', 'サーバー[…]ーです'],
    'a wave dash' => ['9時から〜info@old.example〜まで', '9時から〜[…]〜まで'],
    'full-width signs' => ['メール：info@old.example；電話：03-1234-5678！', 'メール：[…]；電話：03-1234-5678！'],
    'symbols' => ['☎03-1234-5678●info@old.example●📞0901234567📧thu@mail.example', '☎03-1234-5678●[…]●📞0901234567📧[…]'],
    'numbers in circles, a price' => ['①info@old.example②thu@mail.example Ⅱha@mail.example 500.000₫an@mail.example', '①[…]②[…] Ⅱ[…] 500.000₫[…]'],
    'upright lines' => ['thu@mail.example|0901234567|Hà-Nội', '[…]|0901234567|Hà-Nội'],
    'an en dash' => ['0901234567–thu@mail.example–phòng kinh doanh', '0901234567–[…]–phòng kinh doanh'],
    'an em dash' => ['0901234567—thu@mail.example—phòng kinh doanh', '0901234567—[…]—phòng kinh doanh'],
    'a full-width @' => ['メールはsales＠old.exampleまで', 'メールは[…]まで'],
    'a full-width dot' => ['メールはsales@old．exampleまで', 'メールは[…]まで'],
    'full-width letters' => ['メールはｓａｌｅｓ＠ｏｌｄ．ｅｘａｍｐｌｅまで', 'メールは[…]まで'],
    'a code' => ['メールはinfo&#64;old.exampleまで', 'メールは[…]まで'],
    'a code without its semicolon' => ['メールはinfo&#64old&#46;exampleまで', 'メールは[…]まで'],
    'a full-width @ as a code' => ['メールはinfo&#xFF20;old.exampleまで', 'メールは[…]まで'],
    'percent codes' => ['メールはinfo%40old%2Eexampleまで', 'メールは[…]まで'],
]);

it('knows an address with any letter in its name, its host and its last part', function (): void {
    $missed = [];
    foreach ([[0x21, 0x24F], [0x300, 0x52F], [0x1E00, 0x1FFF], [0xFF10, 0xFF5A]] as [$from, $to]) {
        foreach (range($from, $to) as $code) {
            $letter = mb_chr($code);
            if (preg_match('/[\p{L}\p{M}\p{Nd}]/u', $letter) !== 1) {
                continue;
            }
            foreach (["{$letter}a@mail.example", "a{$letter}@mail.example", "a@{$letter}l.example", "a@m{$letter}.example", "a@mail.e{$letter}"] as $address) {
                if (OldText::lines($address) !== '[…]') {
                    $missed[] = $address;
                }
            }
        }
    }

    expect($missed)->toBe([])
        ->and(OldText::lines('thu@outlook.com, KIM@KINHDOANH.VN, khanh@mail.co.uk'))->toBe('[…], […], […]');
});

it('knows an address by its last part, and a number with a unit as none', function (string $text, string $clean): void {
    expect(OldText::lines($text))->toBe($clean);
})->with([
    'a unit' => ['Máy bơm 5HP@380.50V, 3 pha', 'Máy bơm 5HP@380.50V, 3 pha'],
    'a unit in codes' => ['Máy bơm 5HP&#64;380.50V', 'Máy bơm 5HP&#64;380.50V'],
    'a host that is a number' => ['Hỏi thu@163.com nhé', 'Hỏi […] nhé'],
    'a part that begins with a digit' => ['Hỏi thu@mail.4you.vn nhé', 'Hỏi […] nhé'],
    'a last part in code' => ['Hỏi thu@old.xn--p1ai nhé', 'Hỏi […] nhé'],
    'a long last part' => ['Hỏi thu@old.museum nhé', 'Hỏi […] nhé'],
    'a picture for sharp screens' => ['画像logo@2x.pngです、logo@2x-300x200.jpg.webp|', '画像logo@2x.pngです、logo@2x-300x200.jpg.webp|'],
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
    'after Japanese' => ['お問い合わせはinfo@ol…', 'お問い合わせは[…]'],
    'with a full-width @' => ['お問い合わせはinfo＠ol…', 'お問い合わせは[…]'],
    'after an upright line' => ['0901234567|thu@mai…', '0901234567|[…]'],
    'at a host that is a number' => ['Hỏi thu@163…', 'Hỏi […]'],
    'a number with a unit' => ['Máy bơm 5HP@380.50V…', 'Máy bơm 5HP@380.50V…'],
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
    'signs right beside an address' => fn (): array => [str_repeat('会', 350_000).'thu@mail.example'.str_repeat('ー', 50_000), str_repeat('会', 350_000).'[…]'.str_repeat('ー', 50_000)],
    'addresses between signs' => fn (): array => [str_repeat('会a@b.cd', 90_000), str_repeat('会[…]', 90_000)],
    'one word, past the steps a pattern may take back' => fn (): array => [str_repeat('a', 1_040_000), str_repeat('a', 1_040_000)],
    'full-width @ alone' => fn (): array => [str_repeat('＠', 340_000), str_repeat('＠', 340_000)],
    'letters and @ in turn' => fn (): array => [str_repeat('会a@', 200_000), str_repeat('会a@', 200_000)],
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
