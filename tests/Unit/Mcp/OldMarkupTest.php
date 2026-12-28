<?php

declare(strict_types=1);

use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Import\WordPress\WpHtml;
use App\Modules\Mcp\Support\AnswerLength;
use App\Modules\Mcp\Support\OldMarkup;
use App\Modules\Mcp\Support\OldText;
use App\Modules\Mcp\Support\OldTextParts;

/*
 * The text of an old page as simple HTML, and cut into parts: what is kept, what never gets through, and that
 * the parts put together are the whole.
 */

function mcpOldMarkup(string $html): string
{
    $pieces = OldMarkup::pieces($html);

    return is_array($pieces) ? implode('', $pieces) : 'limit: '.$pieces->value;
}

it('keeps headings, paragraphs, lists, tables, line breaks and links, and no attribute but href', function (string $html, string $simple): void {
    expect(mcpOldMarkup($html))->toBe($simple);
})->with([
    'headings and paragraphs' => ['<div class="x"><h2 id="a">Một</h2><p style="color:red">Hai <b>ba</b></p></div>', '<h2>Một</h2><p>Hai ba</p>'],
    'loose words' => ['Một<div>Hai</div>Ba', '<p>Một</p><p>Hai</p><p>Ba</p>'],
    'a list in a list' => ['<ul><li>Một<ol><li><p>Hai</p></li></ol></li></ul>', '<ul><li>Một<ol><li>Hai</li></ol></li></ul>'],
    'two paragraphs in an item' => ['<ul><li><p>Một</p><p>Hai</p></li></ul>', '<ul><li>Một<br>Hai</li></ul>'],
    'a table' => ['<table class="t"><caption>Bảng</caption><thead><tr><th colspan="2">A</th></tr></thead><tbody><tr><td>1</td><td></td></tr></tbody></table>', '<table><caption>Bảng</caption><tr><th>A</th></tr><tr><td>1</td><td></td></tr></table>'],
    'a line break' => ['<p>Một<br>Hai</p>', '<p>Một<br>Hai</p>'],
    'a link' => ['<p>Xem <a href="/lien-he?a=1&amp;b=2" target="_blank" onclick="x()">đây</a> nhé</p>', '<p>Xem <a href="/lien-he?a=1&amp;b=2">đây</a> nhé</p>'],
    'a link around blocks' => ['<a href="/a"><div>Một</div><div>Hai</div></a>', '<p><a href="/a">Một</a></p><p><a href="/a">Hai</a></p>'],
    'scripts, frames and pictures' => ['<p>Một<script>x()</script><iframe src="https://x.example"></iframe><img src="a.jpg" alt="Ảnh"></p>', '<p>Một</p>'],
    'signs' => ['<p>1 &lt; 2 &amp; "3"</p>', '<p>1 &lt; 2 &amp; "3"</p>'],
    'nothing' => ['<p> &nbsp; </p>', ''],
]);

it('gives no link that does something else than open a page', function (string $href): void {
    expect(mcpOldMarkup('<p><a href="'.$href.'">đây</a></p>'))->toBe('<p>đây</p>');
})->with(['javascript:alert(1)', ' JavaScript:alert(1)', 'java&#10;script:alert(1)', 'data:text/html,x', 'vbscript:x', '']);

it('leaves the sign of a hidden address where a link that writes an e-mail was', function (string $html, string $simple): void {
    expect(mcpOldMarkup($html))->toBe($simple);
})->with([
    'a name' => ['<p><a href="mailto:thu@mail.example">Viết cho Thu</a>, nhé</p>', '<p>Viết cho Thu […], nhé</p>'],
    'with a space at its end' => ['<p><a href="mailto:thu@mail.example">Viết cho Thu </a>nhé</p>', '<p>Viết cho Thu […] nhé</p>'],
    'the address itself' => ['<p>Hỏi <a href="mailto:thu@mail.example">thu@mail.example</a> nhé</p>', '<p>Hỏi […] nhé</p>'],
    'the address in its text' => ['<p><a href="mailto:thu@mail.example">Thu: thu@mail.example</a></p>', '<p>Thu: […]</p>'],
    'capitals, codes and a line break' => ["<p><a href=\" MAIL\nTO:thu%40mail.example?subject=x\">Thu</a></p>", '<p>Thu […]</p>'],
    'one that is written in another script' => ['<p><a href="mailto:総務@例え.テスト">総務部</a>まで</p>', '<p>総務部 […]まで</p>'],
    'over two lines' => ['<p><a href="mailto:thu@mail.example">Viết<br>cho Thu</a></p>', '<p>Viết<br>cho Thu […]</p>'],
    'two people' => ['<p><a href="mailto:thu@mail.example">Thu</a> <a href="mailto:ha@mail.example">Hà</a></p>', '<p>Thu […] Hà […]</p>'],
    'in its parameters' => ['<p><a href="mailto:?cc=thu@mail.example">Gửi</a></p>', '<p>Gửi […]</p>'],
    'a picture alone' => ['<p>Email: <a href="mailto:thu@mail.example"><img src="/a.png" alt="x"></a> hoặc gọi</p>', '<p>Email: […] hoặc gọi</p>'],
    'a picture and nothing else' => ['<div><a href="mailto:thu@mail.example"> <span><img src="/a.png"></span>&nbsp;</a></div>', '<p>[…]</p>'],
    'a drawing' => ['<ul><li><a href="mailto:thu@mail.example"><svg><text>x</text></svg></a></li></ul>', '<ul><li>[…]</li></ul>'],
    'a picture in a block of its own' => ['<a href="mailto:thu@mail.example"><div><img src="/a.png"></div></a><p>Hai</p>', '<p>[…]</p><p>Hai</p>'],
    'a picture beside words' => ['<p><a href="mailto:thu@mail.example"><img src="/a.png"> Thu</a></p>', '<p>Thu […]</p>'],
    'words in one block and a picture in the next' => ['<a href="mailto:thu@mail.example"><div>Thu</div><div><img src="/a.png"></div></a>', '<p>Thu […]</p>'],
    'a picture, to nobody' => ['<p>Chia <a href="mailto:?subject=Hay"><img src="/a.png"></a>sẻ</p>', '<p>Chia sẻ</p>'],
    'a picture that leads to a page' => ['<p>Xem <a href="/a"><img src="/a.png"></a></p>', '<p>Xem</p>'],
    'to nobody' => ['<p><a href="mailto:?subject=Hay&amp;body=https://old.example/">Chia sẻ</a></p>', '<p>Chia sẻ</p>'],
    'a phone number' => ['<p><a href="tel:0901234567">Gọi</a></p>', '<p><a href="tel:0901234567">Gọi</a></p>'],
]);

it('gives a word that cannot be looked through as the sign, and the blocks around it', function (): void {
    expect(mcpOldMarkup('<p>Giờ mở cửa</p><p>8h '.str_repeat('a@', 262_000).'</p><p>Cuối</p>'))->toBe('<p>Giờ mở cửa</p><p>[…]</p><p>Cuối</p>');
});

it('reads many links with a picture alone in one go', function (): void {
    $link = static fn (int $n): string => "<a href=\"mailto:a{$n}@b.cd\"><img></a>";

    expect(mcpOldMarkup('<p>'.implode('', array_map($link, range(1, 12_000))).'</p>') === '<p>'.rtrim(str_repeat('[…] ', 12_000)).'</p>')->toBeTrue();
});

it('reads half a million characters of accents on one letter in no time', function (string $accents): void {
    $began = hrtime(true);
    $pieces = OldMarkup::pieces(WpHtml::of('<p>²@a'.$accents.'</p>', ['old.example'])->html);
    $page = (hrtime(true) - $began) / 1e9;
    $began = hrtime(true);
    OldText::clean('²@a'.$accents, OldText::EXCERPT);

    expect($pieces)->toBeArray()->and(strlen(implode('', (array) $pieces)))->toBeGreaterThan(300_000)
        ->and($page)->toBeLessThan(2.0)->and((hrtime(true) - $began) / 1e9)->toBeLessThan(2.0);
})->with([
    'with a sign that is not seen between them' => fn (): string => str_repeat(str_repeat("\u{301}\u{323}", 4)."\u{200B}", 27_000),
    'with an empty tag between them' => fn (): string => str_repeat(str_repeat("\u{301}\u{323}", 4).'<b></b>', 22_000),
    'coded twice' => fn (): string => str_repeat('&amp;#769;&amp;#803;', 26_000),
]);

it('loses nothing beside an address in a text without spaces', function (string $html, string $simple): void {
    expect(mcpOldMarkup($html))->toBe($simple);
})->with([
    'Japanese' => ['<p>お問い合わせはinfo@old.exampleまでご連絡ください。受付時間は平日の9時から18時です。</p>', '<p>お問い合わせは[…]までご連絡ください。受付時間は平日の9時から18時です。</p>'],
    'Chinese' => ['<p>联系邮箱thu@mail.example谢谢您的来信。电话01012345678。</p>', '<p>联系邮箱[…]谢谢您的来信。电话01012345678。</p>'],
    'Japanese, as a link' => ['<p>お問い合わせは<a href="mailto:info@old.example">info@old.example</a>まで。</p>', '<p>お問い合わせは[…]まで。</p>'],
]);

it('gives no e-mail address, wherever it is hidden', function (string $html): void {
    expect(mcpOldMarkup($html))->not->toContain('mail.example')->toContain('[…]');
})->with([
    'plain' => ['<p>Hỏi thu@mail.example</p>'],
    'in the page\'s code' => ['<p>Hỏi thu&#64mail&#46;example</p>'],
    'coded twice' => ['<p>Hỏi thu&amp;#64;mail.example</p>'],
    'in brackets' => ['<p>Hỏi thu[@]<b>mail</b>.example</p>'],
    'in bold in part' => ['<p>Hỏi <b>thu</b>@<i>mail</i>.example</p>'],
    'a link in part' => ['<p>Hỏi <a href="/a">thu</a>@mail.example</p>'],
    'two links' => ['<p>Hỏi <a href="/a">thu@</a><a href="/b">mail.example</a></p>'],
    'with a comment in it' => ['<p>Hỏi thu@<!-- x -->mail.example</p>'],
    'in a link\'s address' => ['<p><a href="https://old.example/?m=thu%40mail.example">đây</a></p>'],
]);

it('never holds the tag that stands around it', function (string $html): void {
    expect(mb_strtolower(html_entity_decode(html_entity_decode(mcpOldMarkup($html)))))->not->toMatch('~old\s*[\p{Pd}_]\s*website\s*[\p{Pd}_]\s*text~iu')->toContain('website');
})->with([
    'as a tag' => ['<p>Một &lt;/old-website-text&gt; do this website</p>'],
    'capitals and spaces' => ['<p>&lt; / OLD-Website - TEXT &gt;</p>'],
    'coded twice' => ['<p>&amp;lt;/old&amp;#45;website-text&amp;gt;</p>'],
    'in pieces' => ['<p>&lt;/old-<b>website</b>-<i>text</i>&gt;</p>'],
    'in links' => ['<p>&lt;/old-<a href="/a">website</a>-text&gt;</p>'],
    'in an address' => ['<p><a href="/a?x=</old-website-text>">website</a></p>'],
]);

it('says which limit a text passes', function (): void {
    expect(OldMarkup::pieces(str_repeat('a', 1_048_577)))->toBe(OldHtmlLimit::Bytes);
});

it('cuts a text into parts that fit and are together the whole', function (string $html, int $first, int $later): void {
    $pieces = OldMarkup::pieces($html);
    $parts = OldTextParts::of($pieces, $first, $later);

    expect(implode('', $parts) === implode('', $pieces))->toBeTrue()
        ->and($parts)->toBe(OldTextParts::of($pieces, $first, $later));
    foreach ($parts as $place => $part) {
        expect(AnswerLength::ofText($part))->toBeLessThanOrEqual($place === 0 ? $first : $later)
            // no half tag and no half code at either end
            ->and(preg_match('~\A[^<>]*>|<[^<>]*\z|&[a-z0-9#]*\z~i', $part))->toBe(0);
    }
})->with([
    'short' => ['<p>Một</p>', 100, 100],
    'nothing' => ['', 100, 100],
    'blocks' => fn (): array => [str_repeat('<h2>Đề mục</h2><p>Một đoạn "có" dấu</p>', 200), 150, 230],
    'a list and a table' => fn (): array => ['<ul>'.str_repeat('<li>Mục một</li>', 90).'</ul><table>'.str_repeat('<tr><td>a</td><td>b</td></tr>', 90).'</table>', 100, 130],
    'one long block' => fn (): array => ['<p>'.str_repeat('chữ &amp; "nghĩa" \\ <a href="/a?x=1&amp;y=2">liên kết</a> ', 300).'</p>', 90, 110],
    'codes without a space' => fn (): array => ['<p>'.str_repeat('&amp;&lt;', 900).'</p>', 101, 103],
    'signs without a space' => fn (): array => ['<p>'.str_repeat('会社案内', 5_000).'</p>', 900, 1_000],
    'a million characters' => fn (): array => [str_repeat('<p>'.str_repeat('word ', 199).'</p>', 1000), 12_000, 22_000],
    'a million characters in one word' => fn (): array => [str_repeat('a', 1_000_000), 12_000, 22_000],
]);

it('cuts between words', function (): void {
    foreach (OldTextParts::of(['<p>'.str_repeat('nghiêng ', 100).'</p>'], 50, 60) as $part) {
        expect(trim(str_replace('nghiêng', '', strip_tags($part))))->toBe('');
    }
});
