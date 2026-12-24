<?php

use App\Modules\Shared\Ai\Content\FigureKind;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Content\PostFigures;

/*
 * Which figures of a written text the customer's own texts do not hold: what is a figure, what is a mere
 * count, and when two ways of writing are one figure.
 */

/** @return list<string> the exact words found, each with its kind */
function pfFound(string $material, string $text): array
{
    return array_map(static fn (PostFigure $figure): string => $figure->kind->value.': '.$figure->words, PostFigures::unsupported($material, [$text]));
}

it('finds a figure the material does not hold, with its exact words', function (string $text, array $found): void {
    expect(pfFound('Xưởng gia công cơ khí ở Bình Dương.', $text))->toBe($found);
})->with([
    'price with dots' => ['Giá chỉ 1.500.000 đồng một bộ.', ['price: 1.500.000 đồng']],
    'price with đ' => ['Từ 99.000đ mỗi chiếc', ['price: 99.000đ']],
    'price with a scale' => ['Chi phí khoảng 1,5 triệu', ['price: 1,5 triệu']],
    'price in tỷ' => ['Doanh thu 20 tỷ đồng', ['price: 20 tỷ đồng']],
    'price range' => ['Giá 200 - 300 nghìn đồng', ['price: 200 - 300 nghìn đồng']],
    'dollar before' => ['It costs $1,200 today', ['price: $1,200']],
    'percentage' => ['Giảm 30% chi phí', ['percentage: 30%']],
    'percentage in words after a number' => ['Giảm 30 phần trăm', ['percentage: 30 phần trăm']],
    'percentage in words' => ['Tiết kiệm ba mươi phần trăm chi phí', ['percentage: ba mươi phần trăm']],
    'one hundred percent' => ['Cam kết trăm phần trăm', ['percentage: trăm phần trăm']],
    'unit' => ['Dày 3 mm, nặng 12kg', ['amount: 3 mm', 'amount: 12kg']],
    'area' => ['Nhà xưởng 5.000 m²', ['amount: 5.000 m²']],
    'area in ascii' => ['Nhà xưởng 5.000m2', ['amount: 5.000m2']],
    'time' => ['Bảo hành 24 tháng, giao trong 48 giờ', ['amount: 24 tháng', 'amount: 48 giờ']],
    'year in words' => ['Hơn hai mươi năm kinh nghiệm', ['amount: hai mươi năm']],
    'five years in words' => ['Bảo hành năm năm', ['amount: năm năm']],
    'times' => ['Bền gấp 3 lần', ['amount: 3 lần']],
    'year' => ['Thành lập năm 1998', ['year: năm 1998']],
    'bare year' => ['Since 1998 we grew', ['year: 1998']],
    'date' => ['Từ ngày 12/05/2024', ['year: 12/05/2024']],
    'month and year' => ['Vào tháng 5 năm 2024', ['year: tháng 5 năm 2024']],
    'phone' => ['Gọi 0912 345 678 ngay', ['phone: 0912 345 678']],
    'phone abroad' => ['Gọi +84 912 345 678 ngay', ['phone: +84 912 345 678']],
    'hotline' => ['Tổng đài 1900 6868', ['phone: 1900 6868']],
    'standard' => ['Theo TCVN 5847:2016', ['standard: TCVN 5847:2016']],
    'iso' => ['Đạt ISO 9001:2015', ['standard: ISO 9001:2015']],
    'jis' => ['Thép JIS G3101', ['standard: JIS G3101']],
    'certificate' => ['Nhà máy có HACCP', ['certificate: HACCP']],
    'claim of a certificate' => ['Sản phẩm đã được chứng nhận an toàn', ['certificate: được chứng nhận']],
    'e-mail' => ['Viết tới lienhe@example.com nhé', ['contact: lienhe@example.com']],
    'website' => ['Xem tại vidu.vn nhé', ['contact: vidu.vn']],
    'product code' => ['Dùng inox SUS304', ['number: SUS304']],
    'a count above twenty' => ['Gồm 25 bước', ['number: 25']],
    'customers' => ['Đã phục vụ 500 khách hàng', ['number: 500']],
    'customers, a small number' => ['Có 12 nhân viên', ['number: 12']],
    'years in English words' => ['Over twenty-five years of work', ['amount: twenty-five years']],
    'half a clock' => ['Mở cửa lúc 8h30', ['amount: 8h30']],
    'fullwidth digits' => ['初年度は３０％安い', ['percentage: ３０％']],
    'japanese price' => ['価格は5万円です', ['price: 5万円']],
    'chinese year' => ['成立于2010年', ['year: 2010年']],
    'a price behind a part' => ['Suất ăn mỗi phần 35k', ['price: 35k']],
    'a price in words behind a part' => ['Mỗi phần 35 nghìn đồng', ['price: 35 nghìn đồng']],
    'a price that opens a line' => ['Mỗi phần 2 triệu', ['price: 2 triệu']],
    'a price behind a lesson' => ['Mỗi bài 50 nghìn đồng', ['price: 50 nghìn đồng']],
    'a reason no text counts to' => ['lý do 90 doanh nghiệp chọn chúng tôi', ['number: 90']],
    'companies behind a way' => ['cách 50 doanh nghiệp đã tiết kiệm', ['number: 50']],
    'companies behind a reason' => ['reason 80 companies chose us', ['number: 80']],
    'a small number that counts something' => ['Đó là lý do 15 doanh nghiệp chọn chúng tôi', ['number: 15']],
    'a price behind a step' => ['Bước 2 triệu đồng', ['price: 2 triệu đồng']],
    'a decimal behind a step' => ['Bước 1,5 mm', ['amount: 1,5 mm']],
    'software is no part' => ['Phục vụ 12 phần mềm', ['number: 12']],
    'a certificate one has' => ['Công ty có chứng nhận quốc tế', ['certificate: có chứng nhận']],
    'a certificate one holds' => ['Chúng tôi sở hữu chứng chỉ an toàn', ['certificate: sở hữu chứng chỉ']],
    'a paper of a certificate' => ['Có giấy chứng nhận hợp quy', ['certificate: Có giấy chứng nhận']],
    'a certificate in English' => ['It holds an international certificate', ['certificate: certificate']],
    'certified in English' => ['Our steel is certified', ['certificate: is certified']],
    'certificates by name' => ['Đạt chuẩn BSCI và FSC, OEKO-TEX, GOTS, SOC 2', ['certificate: BSCI', 'certificate: FSC', 'certificate: OEKO-TEX', 'certificate: GOTS', 'certificate: SOC 2']],
    'a chemical rule' => ['Tuân thủ REACH', ['certificate: REACH']],
    'certified in Japanese and Chinese' => ['認証取得済み。产品已通过认证', ['certificate: 認証', 'certificate: 认证']],
    'day and month' => ['Khai trương ngày 3 tháng 5', ['year: ngày 3 tháng 5']],
    'a month by its number' => ['Giảm giá đến hết tháng 5', ['year: tháng 5']],
    'a quarter' => ['Ra mắt quý 2/2025', ['year: quý 2/2025']],
    'an English date' => ['Open since May 3, 2024', ['year: May 3, 2024']],
    'a share in words' => ['hai phần ba khách hàng quay lại', ['number: hai phần ba']],
    'a share in English words' => ['two thirds of our customers, a quarter of the cost', ['number: two thirds', 'number: a quarter']],
    'a share in one character' => ['Giảm ½ chi phí', ['number: ½']],
    'a share in digits' => ['Chiếm 1/3 thị phần', ['number: 1/3']],
    'a thousand' => ['Join a thousand customers', ['number: a thousand']],
    'a short address' => ['Xem bit.ly nhé', ['contact: bit.ly']],
    'an address of another ending' => ['Xem zalo.me, evil.ru, xưởng.vn', ['contact: zalo.me', 'contact: evil.ru', 'contact: xưởng.vn']],
    'the same figure twice' => ['Giảm 30%, đúng 30%', ['percentage: 30%']],
]);

it('takes no count, step number or name for a figure', function (string $text): void {
    expect(pfFound('Xưởng gia công cơ khí.', $text))->toBe([]);
})->with([
    'steps' => ['Chỉ với 3 bước đơn giản'], 'ways' => ['5 cách chọn thép'], 'mistakes' => ['7 sai lầm thường gặp'],
    'twenty' => ['20 lưu ý khi mua'], 'its own number' => ['Bước 2: đo kích thước'], 'list numbers' => ["1. Đo\n2. Cắt"],
    'numbered headings' => ["Bước 3:\nPhần 2.\nPhần 2: Cắt"], 'a numbered heading in a text' => ['Xem lại phần 2.'], 'a step that opens a line' => ["Đo trước.\nBước 4 đánh bóng"],
    'chinese and japanese steps' => ['第2步 切割、第3章、ステップ2'], 'abbreviations' => ['TP.HCM, v.v., ThS.BS'], 'files' => ['Node.js, ban-ve.pdf, mau.dwg'],
    'reach as a verb' => ['Reach us, or contact us when you may'], 'percent of nothing' => ['từng phần, một phần'], 'words that hold a month' => ['You may march on'],
    'english steps' => ['Follow these 4 simple steps'], 'english step' => ['Step 3 is the cut'], 'japanese' => ['3つのポイント'], 'chinese' => ['5个步骤'],
    'words without a unit' => ['Có ba cách và hai loại thép'], 'one year' => ['Mỗi năm một lần'], 'one in a hundred words' => ['Hàng trăm khách hàng, vài nghìn sản phẩm'],
    'passing of time' => ['Bền với năm tháng'], 'a year after another' => ['Mỗi năm hai loại'], 'names' => ['Khách B2B xem bản vẽ 3D, giảm CO2'],
    'weekday' => ['Mở cửa thứ hai'], 'colleagues' => ['Có năm đồng nghiệp'], 'hyphened steps' => ['A 4-step plan'], 'invest' => ['Đầu tư lâu dài'], 'one day' => ['one day you will'], 'unit names' => ['Tính theo m2 và kg'], 'plain' => ['Thép tốt, bền, dễ gia công.'],
]);

it('knows one figure however it is written, and a different one for what it is', function (string $material, string $text, bool $known): void {
    expect(pfFound($material, $text) === [])->toBe($known);
})->with([
    'dots and commas' => ['Giá 1.500.000 đồng', 'Giá 1,500,000 VND', true],
    'scale' => ['Giá 1.500.000 đồng', 'Giá 1,5 triệu đồng', true],
    'spaces' => ['Giá 1500000đ', 'Giá 1 500 000 đ', true],
    'price list without a unit' => ['Giá: 500.000', 'Giá 500.000 đồng', true],
    'k' => ['Giá 99k', 'Giá 99.000 đồng', true],
    'another price' => ['Giá 1.500.000 đồng', 'Giá 1.600.000 đồng', false],
    'a decimal is no thousand' => ['Dày 1,5 mm', 'Dày 15 mm', false],
    'decimal marks' => ['Dày 1,5 mm', 'Dày 1.5mm', true],
    'idle zeros' => ['Dày 1,50 mm', 'Dày 1,5 mm', true],
    'percentage needs a percentage' => ['Có 30 người', 'Giảm 30%', false],
    'percentage in words' => ['Giảm 30%', 'Giảm ba mươi phần trăm', true],
    'people are no years' => ['Đội 4 người', 'Hơn 4 năm', false],
    'another unit' => ['Dày 5 mm', 'Dày 5 cm', false],
    'hours' => ['Giao trong 24h', 'Giao trong 24 giờ', true],
    'range from its ends' => ['Từ 20 đến 30 ngày', '20-30 ngày', true],
    'unit in words' => ['Bảo hành 2 năm', 'Bảo hành hai năm', true],
    'digits for words' => ['Bảo hành hai năm', 'Bảo hành 2 năm', true],
    'months are no years' => ['Bảo hành 24 tháng', 'Bảo hành 2 năm', false],
    'phone in both forms' => ['0912.345.678', 'Gọi +84 912 345 678', true],
    'phone with one digit off' => ['0912.345.678', 'Gọi 0912 345 679', false],
    'iso without its year' => ['ISO 9001:2015', 'Đạt ISO 9001', true],
    'iso with a year added' => ['ISO 9001', 'Đạt ISO 9001:2015', false],
    'iso cut short' => ['ISO 9001', 'Đạt ISO 900', false],
    'standard with a hyphen' => ['TCVN 5847', 'Theo TCVN-5847', true],
    'certified' => ['Có giấy chứng nhận hợp quy', 'Sản phẩm được chứng nhận', true],
    'website with www' => ['www.vidu.vn', 'Xem vidu.vn', true],
    'year in a date' => ['Ngày 12/05/2024', 'Trong năm 2024', true],
    'the date of a known year' => ['Trong năm 2024', 'Ngày 12/05/2024', false],
    'a date by its pieces' => ['Đội 3 kỹ sư, giảm 5%, mở năm 2024.', 'Khai trương ngày 3 tháng 5 năm 2024', false],
    'a date written otherwise' => ['Khai trương 03/05/2024', 'Khai trương ngày 3 tháng 5 năm 2024', true],
    'a date in English' => ['Khai trương 03/05/2024', 'Open since 3 May 2024', true],
    'day and month of a date' => ['Khai trương 03/05/2024', 'Khai trương ngày 3/5', true],
    'another day' => ['Khai trương 03/05/2024', 'Khai trương ngày 4/5/2024', false],
    'month before day' => ['Open 05/13/2026', 'Mở ngày 13/5/2026', true],
    'month of a date' => ['Khai trương 03/05/2024', 'Vào tháng 5 năm 2024', true],
    'a month is no length of time' => ['Bảo hành 5 tháng', 'Vào tháng 5', false],
    'opening hours as h' => ['Mở cửa 8:00 - 17:00', 'Mở cửa từ 8h đến 17h', true],
    'opening hours as a clock' => ['Mở cửa 8h - 17h', 'Từ 8:00 đến 17:00', true],
    'opening hours in giờ' => ['Mở cửa 8:00', 'Mở cửa từ 8 giờ', true],
    'a clock is no length of time' => ['Mở cửa 8:00', 'It takes 8 hours', false],
    'another hour' => ['Mở cửa 8:00', 'Mở cửa từ 9h', false],
    'a denied certificate' => ['Chúng tôi chưa có chứng nhận nào.', 'Sản phẩm đã được chứng nhận', false],
    'a denied certificate by name' => ['Xưởng không có ISO 9001 hay HACCP', 'Đạt ISO 9001', false],
    'a certificate asked for' => ['Đang xin chứng nhận HACCP', 'Đạt HACCP', false],
    'a certificate to come' => ['Dự kiến có FSC', 'Đạt FSC', false],
    'denied behind the name' => ['ISO 9001: chưa có', 'Đạt ISO 9001', false],
    'denied in English' => ['We are not certified yet', 'We are certified', false],
    'a denial written again' => ['Chúng tôi chưa có chứng nhận nào.', 'Xưởng chưa có chứng nhận', true],
    'a denial of what is claimed nowhere' => ['Xưởng cơ khí', 'Xưởng chưa có ISO 9001', false],
    'one denied, one held' => ['Chưa có HACCP, đã có ISO 9001', 'Đạt ISO 9001', true],
    'the denied one of two' => ['Chưa có HACCP, đã có ISO 9001', 'Đạt HACCP', false],
    'denied once, held elsewhere' => ['Trước đây chưa có ISO 9001. Năm nay đã đạt ISO 9001.', 'Đạt ISO 9001', true],
    'not only' => ['Không chỉ có chứng nhận hợp quy', 'Có chứng nhận', true],
    'a verb is no certificate' => ['Contact us to reach us', 'Tuân thủ REACH', false],
    'shares' => ['Khoảng 2/3 khách hàng', 'hai phần ba khách hàng', true],
    'a half' => ['Giảm 1/2 chi phí', 'Giảm ½ chi phí', true],
    'another share' => ['Khoảng 2/3 khách hàng', 'một phần ba khách hàng', false],
    'a thousand' => ['Hơn 1.000 khách', 'a thousand customers', true],
    'a short address' => ['Nhắn zalo.me/xuong', 'Xem zalo.me', true],
    'measure' => ['Bàn 120 x 60 cm', 'Bàn rộng 60 cm, dài 120 cm', true],
    'product code' => ['Inox SUS 304', 'Inox SUS304', true],
    'fullwidth' => ['30%', '３０％', true],
    'accents apart from their letters' => [Normalizer::normalize('Bảo hành 24 tháng', Normalizer::FORM_D), 'Bảo hành 24 tháng', true],
]);

it('says which text holds each figure, and keeps the words as they were written', function (): void {
    $found = PostFigures::unsupported('', ['Không có gì', "Giá\u{00A0}２０\u{00A0}triệu", 'Từ 1998']);

    expect($found)->toEqual([new PostFigure(FigureKind::Price, "２０\u{00A0}triệu", 1), new PostFigure(FigureKind::Year, '1998', 2)]);
});

it('reads broken and empty text without failing', function (): void {
    expect(PostFigures::unsupported("\xff 5 kg", ["\xff 5 kg", '', "\x01"]))->toBe([])
        // a run of number words as long as a text may be is still read to its end
        ->and(PostFigures::unsupported('', [str_repeat('một ', 4000).'ba mươi phần trăm']))->toHaveCount(1);
});

it('reads the longest texts in a fraction of a second, whatever they repeat', function (string $unit): void {
    $text = mb_substr(str_repeat($unit, 16_000), 0, 16_000);
    $started = microtime(true);
    PostFigures::unsupported($text, ['Đạt ISO 9001, có chứng nhận, 5 kg']);
    PostFigures::unsupported('5 kg', [mb_substr($text, 0, 4_000)]);

    // measured 0.23 s at most: the bound leaves room for a loaded machine, not for a runaway pattern
    expect(microtime(true) - $started)->toBeLessThan(2.0)->and(preg_last_error())->toBe(PREG_NO_ERROR);
})->with(['chưa có ISO 9001, ', 'chứng nhận ', 'được có ', 'a.b.c.', 'a-b.', '8h ', 'tháng 5 ', '3/5 ', 'hai phần ba ', 'a hundred ', '½ ', 'Bước 2 ', '1.', 'a', '7']);
