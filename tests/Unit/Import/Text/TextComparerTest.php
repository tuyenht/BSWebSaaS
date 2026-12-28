<?php

use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Import\Text\TextComparer;
use App\Modules\Import\Text\TextDifference;
use App\Modules\Import\WordPress\WpHtml;

/*
 * What differs between an old text and the one written here: words and blocks, never markup.
 */

/** @return list<array{string, string, string}> */
function textComparerDifferences(string $old, string $new): array
{
    return array_map(
        static fn (TextDifference $d): array => [$d->kind, $d->old, $d->new],
        TextComparer::compare($old, $new)->differences,
    );
}

/** @param list<string> $blocks */
function textComparerParagraphs(array $blocks): string
{
    return implode('', array_map(static fn (string $text): string => '<p>'.$text.'</p>', $blocks));
}

it('takes the same text in other markup for the same', function (string $old, string $new): void {
    $result = TextComparer::compare($old, $new);

    expect($result->same)->toBeTrue()->and($result->differences)->toBe([])
        ->and($result->factsMissing)->toBe([])->and($result->factsAdded)->toBe([]);
})->with([
    'classes, styles and wrappers' => [
        '<div class="a"><section><h2 style="color:red">Giới thiệu</h2><p><span><strong>Máy bơm</strong> nước</span></p></section></div>',
        "<h2>Giới thiệu</h2>\n<p>Máy bơm <em>nước</em></p>",
    ],
    'a letter composed or typed in two parts' => ["<p>Thi\u{1EBF}t bị hi\u{1EC7}u quả</p>", "<p>Thie\u{0302}\u{0301}t bi\u{0323} hie\u{0323}\u{0302}u qua\u{0309}</p>"],
    'every kind of space' => ['<p>Máy&nbsp;bơm   nước&#8239;sạch</p>', "<p>Máy bơm\nnước sạch</p>"],
    'invisible characters' => ["<p>Coagu\u{00AD}lation\u{200B} process\u{FEFF}</p>", '<p>Coagulation process</p>'],
    'quotes, dashes and dots as WordPress draws them' => ['<p>“Chất lượng” – bền… ‘tốt’ «rẻ» 10×20</p>', '<p>"Chất lượng" - bền... \'tốt\' "rẻ" 10x20</p>'],
    'scripts, styles and forms' => ['<style>p{color:red}</style><p>Liên hệ</p><script>alert(1)</script><form><label>Tên</label></form>', '<p>Liên hệ</p>'],
    'a paragraph split in two' => ['<p>Máy bơm nước<br>Máy nén khí</p>', '<p>Máy bơm nước</p><p>Máy nén khí</p>'],
    'a line of phones split in two' => ['<p>0901 234 567<br>0902 345 678</p>', '<p>0901 234 567</p><p>0902 345 678</p>'],
    'blocks of an old kind' => ['<center>Xin chào</center><center>Quý khách</center>', '<p>Xin chào</p><p>Quý khách</p>'],
    'an address and a fold-out' => ['<address>Số 1</address><details><summary>Giờ mở cửa</summary>Cả tuần</details>', '<p>Số 1</p><p>Giờ mở cửa</p><p>Cả tuần</p>'],
    'texts around a form' => ['Liên hệ<form><input></form>ngay', '<p>Liên hệ</p><p>ngay</p>'],
    'marks of direction and of drawing' => ["<p>\u{202A}Máy\u{FE0F} bơm\u{202C} \u{2066}nước\u{2069}</p>", '<p>Máy bơm nước</p>'],
    'Japanese with a space typed between signs' => ['<p>耐熱塗料とは</p>', '<p>耐熱塗料 とは</p>'],
    'nothing at all' => ['', '<p> </p>'],
]);

it('names what changed', function (string $old, string $new, array $differences): void {
    expect(textComparerDifferences($old, $new))->toBe($differences)
        ->and(TextComparer::compare($old, $new)->same)->toBeFalse();
})->with([
    'one digit' => ['<p>Công suất máy là 7,5 kW khi chạy</p>', '<p>Công suất máy là 7,6 kW khi chạy</p>', [['changed', '7,5', '7,6']]],
    'capitals' => ['<p>Công ty Minh Phát</p>', '<p>Công ty minh phát</p>', [['case', 'Minh Phát', 'minh phát']]],
    'a word added' => ['<p>Giao hàng nhanh</p>', '<p>Giao hàng rất nhanh</p>', [['added', '', 'rất']]],
    'a word removed' => ['<p>Giao hàng rất nhanh</p>', '<p>Giao hàng nhanh</p>', [['removed', 'rất', '']]],
    'a block moved' => [
        '<p>Đoạn một</p><p>Đoạn hai</p><p>Đoạn ba</p>',
        '<p>Đoạn hai</p><p>Đoạn ba</p><p>Đoạn một</p>',
        [['moved', 'Đoạn một', 'Đoạn một']],
    ],
    'a heading that is a paragraph now' => ['<h2>Bảng giá</h2><p>Liên hệ</p>', '<p>Bảng giá</p><p>Liên hệ</p>', [['heading', 'Bảng giá', 'Bảng giá']]],
    'a heading joined to its paragraph' => ['<h2>Bảng giá</h2><p>Liên hệ</p>', '<p>Bảng giá Liên hệ</p>', [['heading', 'Bảng giá', '']]],
    'a heading rewritten as a paragraph' => ['<h2>Bảng giá</h2><p>Liên hệ</p>', '<p>Giá cả</p><p>Liên hệ</p>', [['heading', 'Bảng giá', 'Giá cả']]],
    'a heading deleted beside a changed paragraph' => [
        '<h2>Bảng giá</h2><p>Liên hệ ngay</p>',
        '<p>Liên hệ sau</p>',
        [['removed', 'Bảng giá', ''], ['changed', 'ngay', 'sau']],
    ],
    'a paragraph added first' => [
        '<p>Một hai</p><p>Ba bốn</p><p>Năm sáu</p>',
        '<p>Mới tinh</p><p>Một hai</p><p>Ba bảy</p><p>Năm sáu</p>',
        [['added', '', 'Mới tinh'], ['changed', 'bốn', 'bảy']],
    ],
    'a paragraph added between two changed ones' => [
        '<p>Một hai</p><p>Ba bốn</p><p>Năm sáu</p>',
        '<p>Một tám</p><p>Ba bốn</p><p>Mới tinh</p><p>Năm chín</p>',
        [['changed', 'hai', 'tám'], ['added', '', 'Mới tinh'], ['changed', 'sáu', 'chín']],
    ],
    'a block that stands twice, one of them gone' => ['<p>Có</p><p>Bơm</p><p>Có</p>', '<p>Có</p><p>Bơm</p>', [['removed', 'Có', '']]],
    'one Japanese sign' => ['<p>耐熱塗料の原因</p>', '<p>耐火塗料の原因</p>', [['changed', '熱', '火']]],
    'Chinese signs added' => ['<p>涂料的选择</p>', '<p>耐热涂料的选择</p>', [['added', '', '耐热']]],
    'an empty new text' => ['<p>Xin chào</p>', '', [['removed', 'Xin chào', '']]],
    'an empty old text' => ['', '<p>Xin chào</p>', [['added', '', 'Xin chào']]],
]);

it('counts the words of both sides, a Chinese or Japanese sign as one', function (): void {
    $result = TextComparer::compare('<p>Máy bơm nước</p>', '<p>耐熱塗料 ABC</p>');

    expect($result->oldWords)->toBe(3)->and($result->newWords)->toBe(5);
});

it('never fails on bytes that are not UTF-8', function (): void {
    $result = TextComparer::compare("<p>abc \xC3\x28 def</p>", "<p>abc \xFF def</p>");

    expect($result->notRead)->toBeNull()
        ->and($result->oldWords)->toBe(3)
        ->and(array_column($result->differences, 'kind'))->toBe(['changed']);
});

it('lists the numbers, phones, e-mail addresses and codes that were lost or made up', function (): void {
    $result = TextComparer::compare(
        '<p>Giá 1.990.000 ₫, công suất 7,5 kW, đạt ISO 9001:2015. Gọi 0901 234 567 hoặc (028) 3812.3456, thư sales@vidu.vn</p>',
        '<p>Giá 1 990 000đ, công suất 7,5kW, đạt ISO9001:2015. Gọi 0901.234.567 hoặc 028 3812 3456, thư Sales@vidu.vn. Bảo hành 24 tháng, IP65, hotline 1900 1234</p>',
    );

    expect($result->factsMissing)->toBe([])
        ->and($result->factsAdded)->toEqualCanonicalizing(['phone: 19001234', 'code: IP65', 'number: 24tháng']);
});

it('reads an international number as the number dialled here', function (): void {
    $result = TextComparer::compare('<p>Gọi +84 901 234 567 ngày 01.02.2024</p>', '<p>Gọi 0901234567 ngày 01.02.2024</p>');

    expect($result->factsMissing)->toBe([])->and($result->factsAdded)->toBe([]);
});

it('compares links by where they lead, without the old website host', function (): void {
    $old = '<p><a href="https://www.cu.example/lien-he/">Liên hệ</a> <a href="tel:0901234567">gọi</a></p>';

    $moved = TextComparer::compare($old, '<p><a href="/lien-he">Liên hệ</a> <a href="tel:0901234567">gọi</a></p>', ['cu.example']);
    $elsewhere = TextComparer::compare($old, '<p><a href="https://la.example/lien-he">Liên hệ</a> gọi</p>', ['cu.example']);

    expect($moved->same)->toBeTrue()
        ->and($elsewhere->same)->toBeFalse()
        ->and($elsewhere->differences)->toBe([])
        ->and($elsewhere->factsMissing)->toBe(['link: /lien-he', 'phone: 0901234567'])
        ->and($elsewhere->factsAdded)->toBe(['link: la.example/lien-he']);
});

it('says how many pictures were lost', function (): void {
    $result = TextComparer::compare('<p>Ảnh<img src="a.jpg"><img src="b.jpg"></p>', '<p>Ảnh<img data-media-id="1"></p>');

    expect($result->same)->toBeFalse()->and($result->factsMissing)->toBe(['pictures: 1']);
});

it('says how many players were lost', function (string $player): void {
    $result = TextComparer::compare('<p>Bản đồ</p>'.$player, '<p>Bản đồ</p>');

    expect($result->same)->toBeFalse()->and($result->factsMissing)->toBe(['players: 1'])
        ->and(TextComparer::compare($player, $player)->same)->toBeTrue();
})->with([
    '<iframe src="https://ban-do.example/1"></iframe>', '<video src="a.mp4"></video>', '<audio src="a.mp3"></audio>',
    '<object data="a.swf"></object>', '<embed src="a.swf">',
    'one film written for two kinds of browser' => '<object><param name="movie" value="a.swf"><embed src="a.swf"></object>',
    'one film with an older one in it' => '<video><source src="a.mp4"><object data="a.swf"></object></video>',
]);

it('counts players beside each other, and reads the words in one', function (): void {
    $result = TextComparer::compare('<object data="a.swf"><p>Tải phim</p></object><embed src="b.swf"><video></video>', '');

    expect($result->factsMissing)->toBe(['players: 3'])->and(array_column($result->differences, 'old'))->toBe(['Tải phim']);
});

it('shows one edit once in a long text whose paragraphs were split', function (): void {
    $line = static fn (int $i, string $part): string => implode(' ', array_map(static fn (int $k): string => "từ$i$part$k", range(1, 30)));
    $old = implode('', array_map(static fn (int $i): string => '<p>'.$line($i, 'a').'<br>'.$line($i, 'b').'</p>', range(1, 10)));
    $new = implode('', array_map(static fn (int $i): string => '<p>'.$line($i, 'a').'</p><p>'.$line($i, 'b').'</p>', range(1, 10)));

    expect(TextComparer::compare($old, $new)->same)->toBeTrue()
        ->and(textComparerDifferences($old, str_replace('từ5a7 ', 'khác ', $new)))->toBe([['changed', 'từ5a7', 'khác']]);
});

it('calls no cell moved in a long table of the same two words', function (): void {
    $table = static fn (string $first, string $last): string => '<table><tr><td>'.$first.'</td>'
        .implode('', array_map(static fn (int $i): string => '<td>'.($i % 2 === 0 ? 'Có' : 'Không').'</td>', range(1, 402))).'<td>'.$last.'</td></tr></table>';

    expect(textComparerDifferences($table('A', 'B'), $table('C', 'D')))->toBe([['changed', 'A', 'C'], ['changed', 'B', 'D']]);
});

it('pairs the cells of a long table by their place', function (): void {
    $cells = array_map(static fn (int $i): string => $i % 2 === 0 ? 'Có' : 'Không', range(0, 404));
    $edited = $cells;
    [$edited[0], $edited[202], $edited[404]] = ['Một', 'Hai', 'Ba'];

    expect(textComparerDifferences(textComparerParagraphs($cells), textComparerParagraphs($edited)))
        ->toBe([['changed', 'Có', 'Một'], ['changed', 'Có', 'Hai'], ['changed', 'Có', 'Ba']]);
});

it('sees a cell added and another removed, though there are as many as before', function (): void {
    $cells = array_map(static fn (int $i): string => $i % 2 === 0 ? 'Có' : 'Không', range(0, 409));
    $shifted = [...array_slice($cells, 1), 'Có Có'];

    expect(textComparerDifferences(textComparerParagraphs($cells), textComparerParagraphs($shifted)))
        ->toBe([['added', '', 'Không'], ['changed', 'Không', 'Có']]);
});

it('lists no more differences than its limit, and says there are more', function (): void {
    $old = array_map(static fn (int $i): string => "giữ$i cũ$i", range(1, 21));
    $new = array_map(static fn (int $i): string => "giữ$i mới$i", range(1, 21));

    $atLimit = TextComparer::compare(textComparerParagraphs(array_slice($old, 0, 20)), textComparerParagraphs(array_slice($new, 0, 20)));
    $over = TextComparer::compare(textComparerParagraphs($old), textComparerParagraphs($new));

    expect($atLimit->differences)->toHaveCount(20)->and($atLimit->more)->toBeFalse()
        ->and($over->differences)->toHaveCount(20)->and($over->more)->toBeTrue();
});

it('cuts each side of a difference at its length limit, and shows that it is cut', function (string $sign): void {
    [$whole] = TextComparer::compare('', '<p>'.str_repeat($sign, 160).'</p>')->differences;
    [$cut] = TextComparer::compare('', '<p>'.str_repeat($sign, 161).'</p>')->differences;

    expect($whole->new)->toBe(str_repeat($sign, 160))->and($cut->new)->toBe(str_repeat($sign, 159).'…');
})->with(['one long word' => 'ă', 'words of one sign' => '字']);

it('lists no more facts than its limit, and says there are more', function (): void {
    $numbers = static fn (int $n): string => '<p>'.implode(' kg, ', range(100, 99 + $n)).' kg</p>';

    $atLimit = TextComparer::compare($numbers(30), '');
    $missing = TextComparer::compare($numbers(31), '');
    $added = TextComparer::compare('', $numbers(31));

    expect($atLimit->factsMissing)->toHaveCount(30)->and($atLimit->moreFacts)->toBeFalse()
        ->and($missing->factsMissing)->toHaveCount(30)->and($missing->moreFacts)->toBeTrue()
        ->and($added->factsAdded)->toHaveCount(30)->and($added->moreFacts)->toBeTrue();
});

it('compares up to its limit of blocks and no more', function (): void {
    $blocks = static fn (int $n): string => textComparerParagraphs(array_map(static fn (int $i): string => "đoạn $i", range(1, $n)));

    $most = TextComparer::compare($blocks(2000), $blocks(2000));
    $over = TextComparer::compare($blocks(2001), $blocks(1));

    expect($most->tooLong)->toBeFalse()->and($most->same)->toBeTrue()
        ->and($over->tooLong)->toBeTrue()->and($over->same)->toBeFalse()->and($over->differences)->toBe([])
        ->and(TextComparer::compare($blocks(1), $blocks(2001))->tooLong)->toBeTrue();
});

it('compares word by word up to its limit of words, and shows a longer stretch whole', function (int $words, int $differences): void {
    // two words over and over: nothing stands once, so the stretch cannot be cut
    $old = array_map(static fn (int $i): string => $i % 2 === 0 ? 'một' : 'hai', range(1, $words));
    $new = $old;
    $new[0] = 'đầu';
    $new[$words - 1] = 'cuối';

    expect(TextComparer::compare('<p>'.implode(' ', $old).'</p>', '<p>'.implode(' ', $new).'</p>')->differences)->toHaveCount($differences);
})->with([
    'at the limit' => [400, 2],
    'over it' => [401, 1],
]);

it('shows a long text edited in every paragraph edit by edit', function (): void {
    $line = static fn (string $end): array => array_fill(0, 60, "máy bơm nước công nghiệp loại lớn giá $end");

    $result = TextComparer::compare(textComparerParagraphs($line('tốt')), textComparerParagraphs($line('rẻ')));

    expect($result->differences)->toHaveCount(20)->and($result->more)->toBeTrue()
        ->and([$result->differences[19]->kind, $result->differences[19]->old, $result->differences[19]->new])->toBe(['changed', 'tốt', 'rẻ']);
});

it('keeps in step past a paragraph removed from a long text', function (): void {
    $old = array_map(static fn (int $i): string => "mục$i máy bơm nước công nghiệp loại lớn giá tốt", range(1, 60));
    $new = str_replace('tốt', 'rẻ', $old);
    array_splice($new, 2, 1);

    $differences = textComparerDifferences(textComparerParagraphs($old), textComparerParagraphs($new));

    expect(array_slice($differences, 0, 4))->toBe([
        ['changed', 'tốt', 'rẻ'],
        ['changed', 'tốt', 'rẻ'],
        ['removed', 'mục3 máy bơm nước công nghiệp loại lớn giá tốt', ''],
        ['changed', 'tốt', 'rẻ'],
    ]);
});

it('takes the block that is closest, when blocks alike follow and none stands once', function (): void {
    $old = array_map(static fn (int $i): string => 'mục'.($i % 30).' máy bơm nước công nghiệp loại lớn giá tốt', range(0, 99));
    $new = str_replace('tốt', 'rẻ', $old);
    array_splice($new, 2, 1);

    expect(array_slice(textComparerDifferences(textComparerParagraphs($old), textComparerParagraphs($new)), 0, 4))->toBe([
        ['changed', 'tốt', 'rẻ'],
        ['changed', 'tốt', 'rẻ'],
        ['removed', 'mục2 máy bơm nước công nghiệp loại lớn giá tốt', ''],
        ['changed', 'tốt', 'rẻ'],
    ]);
});

it('stops looking for blocks alike once its work is spent, and shows the rest whole', function (): void {
    // the long stretches after the twenty paragraphs are compared first, and leave too little for them
    $text = static fn (string $word, string $stretch): string => textComparerParagraphs(array_fill(0, 20, str_repeat('máy bơm nước lớn ', 212).$word.str_repeat(' máy bơm nước lớn', 212)))
        .'<p>'.implode(' ', array_map(static fn (int $i): string => "mốc$i ".str_repeat($stretch, 133), range(1, 30))).'</p>';

    $differences = textComparerDifferences($text('tốt', 'a b c '), $text('rẻ', 'b c a '));

    expect($differences[0])->toBe(['changed', 'tốt', 'rẻ'])
        ->and(array_filter(array_slice($differences, 0, 20), static fn (array $difference): bool => $difference !== ['changed', 'tốt', 'rẻ']))->not->toBe([]);
});

it('stays quick on the longest texts it takes', function (Closure $old, Closure $new): void {
    $from = hrtime(true);
    $result = TextComparer::compare($old(), $new());

    expect($result->tooLong)->toBeFalse()->and((hrtime(true) - $from) / 1e9)->toBeLessThan(8.0);
})->with(function (): array {
    $text = static fn (Closure $line): Closure => static fn (): string => textComparerParagraphs(array_map($line, range(1, 2000)));
    $same = static fn (int $i): string => "Đoạn số $i nói về máy bơm nước công nghiệp và máy nén khí dùng trong nhà xưởng của khách hàng";

    return [
        'one word changed in every paragraph' => [$text($same), $text(static fn (int $i): string => str_replace('công nghiệp', 'dân dụng', $same($i)))],
        'all rewritten' => [$text($same), $text(static fn (int $i): string => "Nội dung viết lại hoàn toàn khác hẳn lần thứ $i cho trang mới")],
        'the same paragraph over and over' => [$text(static fn (): string => 'Liên hệ'), $text(static fn (int $i): string => $i % 3 === 0 ? 'Gọi ngay' : 'Liên hệ')],
        'the same few words in long blocks' => [$text(static fn (int $i): string => str_repeat('máy bơm ', 60)."số$i"), $text(static fn (int $i): string => str_repeat('bơm máy ', 60)."mã$i")],
        'reversed' => [$text($same), $text(static fn (int $i): string => $same(2001 - $i))],
    ];
});

it('spends no more than a set amount of work on one huge block', function (Closure $old, Closure $new): void {
    $from = hrtime(true);
    $result = TextComparer::compare('<p>'.$old().'</p>', '<p>'.$new().'</p>');

    expect($result->same)->toBeFalse()->and($result->differences)->not->toBe([])
        ->and((hrtime(true) - $from) / 1e9)->toBeLessThan(6.0);
})->with([
    'many long stretches between words that stand once' => [
        static fn (): string => implode(' ', array_map(static fn (int $i): string => "mục$i ".str_repeat('a b ', 199), range(1, 1100))),
        static fn (): string => implode(' ', array_map(static fn (int $i): string => "mục$i ".str_repeat('b c a ', 133), range(1, 1100))),
    ],
    'words that stand once only after the cut before' => [
        static fn (): string => implode(' ', array_map(static fn (int $i): string => "y x$i n x".($i + 1), range(30000, 1))),
        static fn (): string => implode(' ', array_map(static fn (int $i): string => "z x$i m x".($i + 1), range(30000, 1))),
    ],
]);

it('reads words, links and files chosen to share one place in an array without stalling', function (Closure $text): void {
    // PHP gives «Ez» and «FY» the same sum, and so every text made of them
    $words = array_map(static fn (int $i): string => strtr(sprintf('%015b', $i), ['0' => 'Ez', '1' => 'FY']), range(0, 32_000));
    [$old, $new] = [$text($words), $text(array_reverse($words))];
    $from = hrtime(true);
    $result = TextComparer::compare($old, $new);
    WpHtml::of($old, []);

    expect($result->notRead)->toBeNull()->and((hrtime(true) - $from) / 1e9)->toBeLessThan(3.0);
})->with([
    'words' => [static fn (array $words): string => '<p>'.implode(' ', $words).'</p>'],
    'links to files' => [static fn (array $words): string => implode('', array_map(static fn (string $word): string => "<a href=/$word.pdf>x</a>", array_slice($words, 0, 18_000)))],
]);

it('reads a text nested deeply', function (): void {
    $deep = str_repeat('<div>', 490).'đáy'.str_repeat('</div>', 490);

    expect(TextComparer::compare($deep, '<p>đáy</p>')->same)->toBeTrue();
});

it('calls two texts it could not read neither the same nor different', function (): void {
    $deep = str_repeat('<div>', 5000).'đáy'.str_repeat('</div>', 5000);
    $result = TextComparer::compare($deep, $deep);

    expect($result->notRead)->toBe(OldHtmlLimit::Open)
        ->and($result->same)->toBeFalse()
        ->and($result->tooLong)->toBeFalse()
        ->and($result->differences)->toBe([])
        ->and([...$result->factsMissing, ...$result->factsAdded])->toBe([])
        ->and(TextComparer::compare('', '')->notRead)->toBeNull();
});

it('reads long runs of digits, letters and signs without stalling', function (string $run): void {
    $from = hrtime(true);
    TextComparer::compare('<p>'.str_repeat($run, 20000).'</p>', '');

    expect((hrtime(true) - $from) / 1e9)->toBeLessThan(5.0);
})->with(['1', '1 ', '1.', '(1', 'a', 'A', 'A-', 'a@', 'a.', '+', 'AB 1 ']);
