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
    'square brackets, joined' => ['[thu@mail.example]Phòng kinh doanh', '[[…]]Phòng kinh doanh'],
    'curly brackets' => ['{thu@mail.example}Phòng', '{[…]}Phòng'],
    'a star' => ['0901234567*thu@mail.example*0907654321', '0901234567*[…]*0907654321'],
    'an exclamation mark' => ['Chào!thu@mail.example!Gọi', 'Chào![…]!Gọi'],
    'Thai' => ['ติดต่อthu@mail.exampleหรือโทร0901234567', 'ติดต่อ[…]หรือโทร0901234567'],
    'Lao' => ['ຕິດຕໍ່thu@mail.exampleຫຼືໂທ', 'ຕິດຕໍ່[…]ຫຼືໂທ'],
    'Khmer' => ['ទាក់ទងthu@mail.exampleឬទូរស័ព្ទ', 'ទាក់ទង[…]ឬទូរស័ព្ទ'],
    'Myanmar' => ['ဆက်သွယ်ရန်thu@mail.exampleသို့မဟုတ်', 'ဆက်သွယ်ရန်[…]သို့မဟုတ်'],
    'a full stop, then letters' => ['联系thu@mail.example。ABC公司', '联系[…]。ABC公司'],
    'a raised digit after it' => ['Hỏi thu@mail.example² nhé', 'Hỏi […]² nhé'],
    'percent codes' => ['メールはinfo%40old%2Eexampleまで', 'メールは[…]まで'],
]);

it('knows an address whose host has a full stop of Japanese or Chinese for a dot', function (string $text, string $clean): void {
    foreach ([OldText::lines($text), OldText::clean($text, 500), OldText::cleanCut($text, 500)] as $safe) {
        expect($safe)->toBe($clean);
    }
})->with([
    'a full stop of Japanese' => ['Hỏi thu@mail。example.com nhé', 'Hỏi […] nhé'],
    'that one as the last dot' => ['Hỏi thu@mail。example nhé', 'Hỏi […] nhé'],
    'a half-width one' => ['Hỏi thu@mail｡example nhé', 'Hỏi […] nhé'],
    'in a code' => ['Hỏi thu@mail&#12290;example nhé', 'Hỏi […] nhé'],
    'before a dot at the end of a sentence' => ['Hỏi thu@mail。example. Gọi nhé', 'Hỏi […]. Gọi nhé'],
    'in full-width letters' => ['Hỏi thu@ｍａｉｌ。ｃｏｍ nhé', 'Hỏi […] nhé'],
    'beside a digit' => ['Hỏi thu@mail1。163.com nhé', 'Hỏi […] nhé'],
    'beside a letter with marks' => ['Hỏi thu@hà。example nhé', 'Hỏi […] nhé'],
    'three of them' => ['Hỏi thu@a。mail。co。example nhé', 'Hỏi […] nhé'],
]);

it('knows an address with brackets or stars around its @ or a dot', function (string $text, string $clean): void {
    foreach ([OldText::lines($text), OldText::clean($text, 500), OldText::cleanCut($text, 500)] as $safe) {
        expect($safe)->toBe($clean);
    }
})->with([
    'the @ in square ones' => ['Hỏi info[@]firma.example nhé', 'Hỏi […] nhé'],
    'in curly ones' => ['Hỏi info{@}firma.example nhé', 'Hỏi […] nhé'],
    'in two' => ['Hỏi info[*@*]firma.example nhé', 'Hỏi […] nhé'],
    'in a code' => ['Hỏi info[&#64;]firma.example nhé', 'Hỏi […] nhé'],
    'a dot' => ['Hỏi info@firma[.]example nhé', 'Hỏi […] nhé'],
    'every dot' => ['Hỏi info@mail[.]firma[.]example nhé', 'Hỏi […] nhé'],
    'after a dot only' => ['Hỏi info@firma.[example] nhé', 'Hỏi […]] nhé'],
    'a dot and then a plain one' => ['Hỏi info@mail[.]firma.example nhé', 'Hỏi […] nhé'],
    'the name in curly ones' => ['Hỏi {thu.nguyen}@mail.example nhé', 'Hỏi {[…] nhé'],
    'in square ones' => ['Hỏi [thu.nguyen]@mail.example nhé', 'Hỏi [[…] nhé'],
    'in stars' => ['Hỏi *thu*@mail.example nhé', 'Hỏi *[…] nhé'],
    'in both' => ['Hỏi [*thu*]@mail.example nhé', 'Hỏi [*[…] nhé'],
    'many names' => ['Hỏi {thu,ha,nam}@mail.example nhé', 'Hỏi {thu,ha,[…] nhé'],
]);

it('takes no sign without width as the end of an address', function (): void {
    $missed = [];
    foreach ([[0xAD, 0xAD], [0x34F, 0x34F], [0x61C, 0x61C], [0x115F, 0x1160], [0x17B4, 0x17B5], [0x180B, 0x180F], [0x200B, 0x200F], [0x202A, 0x202E],
        [0x2060, 0x206F], [0x3164, 0x3164], [0xFE00, 0xFE0F], [0xFEFF, 0xFEFF], [0xFFA0, 0xFFA0], [0xFFF0, 0xFFF8], [0xE0000, 0xE0FFF]] as [$from, $to]) {
        foreach (range($from, $to) as $code) {
            $sign = mb_chr($code);
            foreach (["Hỏi thu{$sign}@ma{$sign}il{$sign}.example nhé", "Hỏi thu.hà{$sign}@ｍ{$sign}à{$sign}il。{$sign}example nhé", "Hỏi thu{$sign}&{$sign}#{$sign}64;mail{$sign}[{$sign}.{$sign}]example nhé"] as $text) {
                if (OldText::lines($text) !== 'Hỏi […] nhé' || OldText::clean($text, 200) !== 'Hỏi […] nhé') {
                    $missed[] = dechex($code).' '.$text;
                }
            }
        }
    }

    expect($missed)->toBe([])->and(OldText::lines('&#xFE0F;thu&#x3164;@mail.example'))->toBe('[…]');
});

it('gives a text with such signs back as it was when no address is in it', function (string $text): void {
    expect(OldText::lines($text))->toBe($text)->and(OldText::clean($text, 500))->toBe($text)->and(OldText::cleanCut($text, 500))->toBe($text);
})->with([
    'Phòng 25m² @ tầng ③, 5m²/người。Ⓜ Ga số Ⅱ', 'logo²@2x.png', '5HP²@380.50V', '第①回。ＡＢＣ：㎏、½…', 'Giá 25m²@Q.Bình Thạnh', '②@shop.vn',
    '5*3=15! @ 7h30', 'a*b@', '1kg@25.000đ', '10m²*2@5.000đ', '📷@bep.nha', 'Giảm 50%! … * [xem thêm] {A}', '5HP@380V。50V', '5HP@380V。3台',
    "Tim \u{2764}\u{FE0F} \u{260E}\u{FE0F}0901234567", "Nhà \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}", "\u{645}\u{6CC}\u{200C}\u{631}\u{648}\u{645}", "\u{915}\u{94D}\u{200D}\u{937}",
]);

it('leaves nothing of a text in which nothing is seen', function (): void {
    expect(OldText::clean("\u{200D}", 9))->toBe('')->and(OldText::lines("a \u{200C}\n\u{FE0F}b"))->toBe("a\nb");
});

it('gives the sign in place of a text that cannot be looked through', function (): void {
    $text = 'Giờ mở cửa '.str_repeat('a@', 262_000);

    expect(OldText::lines($text))->toBe('[…]')->and(OldText::clean($text, 60))->toBe('[…]')->and(OldText::cleanCut($text, 60))->toBe('[…]');
});

it('knows an address with any letter in its name, its host and its last part', function (): void {
    $missed = [];
    foreach ([[0x21, 0x24F], [0x300, 0x52F], [0x1E00, 0x1FFF], [0xFF10, 0xFF5A]] as [$from, $to]) {
        foreach (range($from, $to) as $code) {
            $letter = mb_chr($code);
            // one that is drawn as nothing (U+034F) is no letter: it is taken out
            if (preg_match('/[\p{L}\p{M}\p{Nd}]/u', $letter) !== 1 || preg_match('/\p{DI}/u', $letter) === 1) {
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

it('names the scripts beside an address by their own characters, which no newer Unicode widens', function (): void {
    // \p{Katakana} and \p{Thai} also hold what the scripts share with others: in newer versions the marks of ạ and ã
    $ends = new ReflectionClass(OldText::class)->getConstant('ENDS');

    expect($ends)->toBeString()->toContain('\p{sc:Katakana}')->not->toMatch('/p\{(?!sc:|So|No|Nl)/')
        ->and(OldText::lines('会議゛thu@mail.example、・〆thu@mail.exampleー゙'))->toBe('会議゛[…]、・〆[…]ー゙')
        // a host whose own letters look like a coded dot
        ->and(OldText::lines('thu@shop252e[.]vn, thu@shop.2e[.]vn'))->toBe('[…], […]')
        ->and(OldText::lines('thu@mail。vn%2525252E。ha@mail.example'))->toBe('[…]。[…]')
        ->and(OldText::lines("x\u{A92E}thu@mail.example\u{A92E}y"))->toBe("x\u{A92E}[…]\u{A92E}y");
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
        $read = html_entity_decode(html_entity_decode((string) $safe, ENT_QUOTES | ENT_HTML5), ENT_QUOTES | ENT_HTML5);
        expect(preg_replace('/[\p{Cf}\p{DI}]/u', '', $read))->not->toMatch('/old\s*[\p{Pd}_]+\s*website\s*[\p{Pd}_]+\s*text/iu');
    }
})->with([
    '</old-website-text>', '</OLD-Website-TEXT >', '< / old-website-text>', '</old - website - text>', "</old-\nwebsite-text>",
    '&lt;/old-website-text&gt;', '&amp;lt;/old-website-text&amp;gt;', '</old&#45;website&#45;text>', '</old&#45website&#x2Dtext>', '</old&hyphen;website&hyphen;text>',
    "</o\u{200B}ld-web\u{00AD}site-text>", '</old‑website–text>', '</old_website_text>', '&#111;ld-website-tex&#116;',
    "</old\u{2011}\u{200D}website\u{2013}\u{FE0F}text>", '</old—website—text⑴a²@b.c&shyd>', "</old\u{2011}\u{200D}\u{2011}website--text>", '</old'.str_repeat("\u{200D}", 9).'-website-text>',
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
    'whose name is in quotation marks' => ['Hỏi "thu"@mai…', 'Hỏi "thu"[…]'],
    'after a sign that is no part of it' => ['Hỏi thu²@mai…', 'Hỏi thu²[…]'],
    'in brackets' => ['Hỏi info[@…', 'Hỏi […]'],
    'after a dot in brackets' => ['Hỏi info@firma[.]e…', 'Hỏi […]'],
    'after a full stop of Japanese' => ['Hỏi info@mail。e…', 'Hỏi […]'],
    'with a space in code after it' => ['Hỏi thu@mai…&nbsp;', 'Hỏi […]'],
]);

it('keeps line breaks, one kind of space and no invisible character', function (): void {
    expect(OldText::lines("một \u{202E}hai\r\nba\t\u{00A0} bốn \n\n năm\0"))->toBe("một hai\nba bốn\nnăm ");
});

it('looks through a text of a million characters without losing it', function (string $text, string $clean): void {
    $began = hrtime(true);

    expect(OldText::lines($text) === $clean)->toBeTrue()->and((hrtime(true) - $began) / 1e9)->toBeLessThan(2.0);
})->with([
    'words' => fn (): array => [str_repeat('chữ ', 250_000), str_repeat('chữ ', 250_000)],
    'one word' => fn (): array => [str_repeat('a', 1_000_000), str_repeat('a', 1_000_000)],
    'one word before an @' => fn (): array => [str_repeat('a', 1_000_000).'@mail.example', '[…]'],
    'signs without spaces' => fn (): array => [str_repeat('会', 350_000).' thu@mail.example', str_repeat('会', 350_000).' […]'],
    'signs right beside an address' => fn (): array => [str_repeat('会', 350_000).'thu@mail.example'.str_repeat('ー', 50_000), str_repeat('会', 350_000).'[…]'.str_repeat('ー', 50_000)],
    'addresses between signs' => fn (): array => [str_repeat('会a@b.cd', 90_000), str_repeat('会[…]', 90_000)],
    'one word, past the steps a pattern may take back' => fn (): array => [str_repeat('a', 1_040_000), str_repeat('a', 1_040_000)],
    'addresses with brackets' => fn (): array => [str_repeat('a[@]b[.]cd ', 90_000), str_repeat('[…] ', 90_000)],
    'dots and brackets in turn' => fn (): array => [str_repeat('x@'.str_repeat('.[', 12), 40_000), str_repeat('x@'.str_repeat('.[', 12), 40_000)],
    'one host of full stops' => fn (): array => ['x@'.str_repeat('a。', 260_000), 'x@'.str_repeat('a。', 260_000)],
    'full stops between letters' => fn (): array => [str_repeat('a。', 260_000), str_repeat('a。', 260_000)],
    'full-width @ alone' => fn (): array => [str_repeat('＠', 340_000), str_repeat('＠', 340_000)],
    'letters and @ in turn' => fn (): array => [str_repeat('会a@', 200_000), str_repeat('会a@', 200_000)],
    'one long host' => fn (): array => ['x@'.str_repeat('a', 300_000), 'x@'.str_repeat('a', 300_000)],
    'a coded @ and one long row of letters' => fn (): array => [$row = str_repeat('x%40'.str_repeat('a', 5_000).'%', 60), $row],
    'coded @ with dots and brackets' => fn (): array => [$row = str_repeat('1a'.str_repeat('%40', 26).'1.[.', 11_000), $row],
    'coded @ with dots in code and brackets' => fn (): array => [str_repeat('1a'.str_repeat('%2540', 26).'1%25252E[%25252E', 6_000), '[…]'.str_repeat('[[…]', 2_999).'[%25252E'],
    'brackets and dots after a coded @' => fn (): array => [$row = str_repeat('a%40.[.1', 125_000), $row],
]);

it('looks through a title of coded @, dots and brackets at once', function (): void {
    $title = str_repeat('1a'.str_repeat('%40', 26).'1.[.', 47);
    $began = hrtime(true);

    expect(OldText::clean($title, 200))->toBe(mb_substr($title, 0, 200))
        ->and(OldText::cleanCut($title.'…', 200))->toBe(mb_substr($title, 0, 200))
        ->and((hrtime(true) - $began) / 1e9)->toBeLessThan(0.1);
});

it('looks through a long text that was cut short in one go', function (string $host, int $times, string $start): void {
    $text = str_repeat('a@'.str_repeat($host, 5).str_repeat('1', 200), $times);
    $began = hrtime(true);

    expect(OldText::cleanCut($text.'…', 100))->toStartWith($start)
        ->and((hrtime(true) - $began) / 1e9)->toBeLessThan(2.0);
})->with([
    'dots and brackets' => ['1.[.', 4_700, 'a@1.[.1'],
    'dots in code and brackets' => ['1%2525252E[%2525252E', 3_400, '[…]@1%'],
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
