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
    'the same figure twice' => ['Giảm 30%, đúng 30%', ['percentage: 30%']],
]);

it('takes no count, step number or name for a figure', function (string $text): void {
    expect(pfFound('Xưởng gia công cơ khí.', $text))->toBe([]);
})->with([
    'steps' => ['Chỉ với 3 bước đơn giản'], 'ways' => ['5 cách chọn thép'], 'mistakes' => ['7 sai lầm thường gặp'],
    'twenty' => ['20 lưu ý khi mua'], 'its own number' => ['Bước 2: đo kích thước'], 'list numbers' => ["1. Đo\n2. Cắt"],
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
