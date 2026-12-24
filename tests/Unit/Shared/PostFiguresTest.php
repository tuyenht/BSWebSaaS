<?php

use App\Modules\Shared\Ai\Content\FigureDoubt;
use App\Modules\Shared\Ai\Content\FigureKind;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Content\PostFigures;
use App\Modules\Shared\Ai\Content\PostText;

/*
 * Which figures of a written text the customer's own texts do not hold: what is a figure, what is a mere
 * count, and when two ways of writing are one figure.
 */

/** @return list<string> the exact words found, each with why */
function pfDoubts(string $material, string $text): array
{
    return array_map(static fn (PostFigure $figure): string => $figure->doubt->value.': '.$figure->words, PostFigures::unsupported($material, [$text]));
}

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
    'iso with a year added' => ['ISO 9001', 'Đạt ISO 9001:2015', false],
    'iso cut short' => ['ISO 9001', 'Đạt ISO 900', false],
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
    'a verb is no certificate' => ['Contact us to reach us', 'Tuân thủ REACH', false],
    'shares' => ['Khoảng 2/3 khách hàng', 'hai phần ba khách hàng', true],
    'a half' => ['Giảm 1/2 chi phí', 'Giảm ½ chi phí', true],
    'another share' => ['Khoảng 2/3 khách hàng', 'một phần ba khách hàng', false],
    'a thousand' => ['Hơn 1.000 khách', 'a thousand customers', true],
    'a short address' => ['Nhắn zalo.me/xuong', 'Xem zalo.me', true],
    'hundreds of thousands' => ['3 bước chọn thép', 'Giá 3 trăm nghìn đồng', false],
    'hundreds of millions' => ['3 bước chọn thép', 'Doanh thu 3 trăm triệu đồng', false],
    'tens of millions' => ['Có 5 nhân viên', 'Tiết kiệm 5 chục triệu đồng', false],
    'tens of millions in words' => ['Có 5 nhân viên', 'Tiết kiệm năm chục triệu đồng', false],
    'hundreds in English' => ['Có 3 xe', 'Giao 3 hundred orders', false],
    'a hundred thousands otherwise written' => ['Giá 300.000 đồng', 'Giá 3 trăm nghìn đồng', true],
    'fifty more' => ['Giá 350 nghìn đồng', 'Giá 3 trăm rưỡi nghìn đồng', true],
    'fifty more in words' => ['Giá 250.000 đồng', 'Giá hai trăm rưỡi nghìn đồng', true],
    'a million and a half' => ['Giá 1 triệu đồng', 'Giá 1 triệu rưỡi', false],
    'a million and a half otherwise written' => ['Giá 1.500.000 đồng', 'Giá 1 triệu rưỡi đồng', true],
    'two years and a half' => ['Bảo hành 2 năm', 'Bảo hành 2 năm rưỡi', false],
    'two years and a half in words' => ['Bảo hành 2 năm', 'Bảo hành hai năm rưỡi', false],
    'two years and a half otherwise written' => ['Bảo hành 2,5 năm', 'Bảo hành hai năm rưỡi', true],
    'a price with its rest glued to it' => ['Có 3 bước, 5 thợ', 'Giá 3tr5 một tấm', false],
    'a price with its rest otherwise written' => ['Giá 3.500.000 đồng', 'Giá 3tr5 một tấm', true],
    'a date with a short year by its pieces' => ['3 xe, 5 kho, 24 máy', 'Mở ngày 3-5-24', false],
    'a date with a short year' => ['Khai trương 03/05/2024', 'Mở ngày 3/5/24', true],
    'a date with a short year in words' => ['ngày 3 tháng 5, 24 máy', 'Mở ngày 3 tháng 5 năm 24', false],
    'a date with a short year, the month first' => ['3 xe, 13 kho, 24 máy', 'Open 3/13/24', false],
    'a year of the last century' => ['Mở 3/5/1998', 'Mở 3.5.98', true],
    'Arabic digits' => ['Có 0% lãi', 'Giảm ٣٠%', false],
    'digits of a formula' => ['Có 0% lãi', 'Giảm 𝟑𝟎%', false],
    'digits of a formula, the same' => ['Giảm 30%', 'Giảm 𝟑𝟎%', true],
    'a squared unit' => ['Có 10 năm kinh nghiệm', 'Kho 10㎡', false],
    'a squared unit, the same' => ['Kho 10 m2', 'Kho 10㎡', true],
    'a unit apart from its number' => ['Kho 10 m2', 'Có 10 năm kinh nghiệm', false],
    'the pieces of a price' => ['Giá 1 500 000 đồng', 'Kho 500 tấn', false],
    'the pieces of two numbers' => ['Mã 10 500', 'Kho 500 tấn', true],
    'an address with more behind it' => ['Website cuahang.com.vn', 'Xem tại cuahang.com', false],
    'an address with another before it' => ['Website thep.vn.example.com', 'Xem tại thep.vn', false],
    'an address with an ending of its own' => ['Website cuahang.com', 'Xem tại cuahang.com.ng', false],
    'a mailbox with more behind it' => ['Email info@thep.com.vn', 'Gửi về info@thep.com', false],
    'a mailbox with more before it' => ['Email sales_info@thep.vn', 'Gửi về info@thep.vn', false],
    'the host of a mailbox' => ['Email an@gmail.com', 'Xem tại gmail.com', false],
    'a page on another site' => ['Xem facebook.com/thep.vn', 'Xem thep.vn', false],
    'a longer name behind a hyphen' => ['Xem khac--thep.vn', 'Xem thep.vn', false],
    'an address against its bullet' => ['-thep.vn', 'Xem thep.vn', true],
    'an answer that lengthens a name' => ['Xem thep.vn', 'Xem khac_thep.vn', false],
    'so many certificates' => ['Có 10 chứng nhận', 'Có 10 năm kinh nghiệm', false],
    'an address at the end of a sentence' => ['Xem https://www.vidu.vn/gia.', 'Xem vidu.vn.', true],
    'two and a half million in words' => ['Có 3 bước', 'A profit of two and a half million dollars', false],
    'one and a half million in words' => ['Có 3 bước', 'One and a half million customers trust us', false],
    'one and a half million otherwise written' => ['1.5 million customers', 'One and a half million customers', true],
    'a million and a half' => ['It costs 1.5 million dollars', 'a million and a half dollars', true],
    'half a million' => ['It costs 500,000 dollars', 'half a million dollars', true],
    'two and a half years' => ['2 years of warranty', 'Two and a half years of warranty', false],
    'two and a half years in digits' => ['2 years of warranty', '2 and a half years of warranty', false],
    'two and a half years otherwise written' => ['2.5 years of warranty', '2 and a half years, or two years and a half', true],
    'triệu rưỡi' => ['Có 3 bước', 'Giá chỉ triệu rưỡi', false],
    'trăm rưỡi nghìn' => ['Có 3 bước', 'Giá trăm rưỡi nghìn đồng', false],
    'tỷ rưỡi' => ['Có 3 bước', 'Doanh thu tỷ rưỡi đồng', false],
    'triệu rưỡi otherwise written' => ['Giá 1,5 triệu đồng', 'Chỉ từ triệu rưỡi một tấm', true],
    'triệu rưỡi as the customer wrote it' => ['Giá triệu rưỡi', 'Giá 1.500.000 đồng', true],
    'trăm rưỡi nghìn otherwise written' => ['Giá 150.000 đồng', 'Giá trăm rưỡi nghìn đồng', true],
    'chục rưỡi and nghìn rưỡi' => ['Đội 15 người, vé 1.500 đồng', 'Đội chục rưỡi người, vé nghìn rưỡi đồng', true],
    'a price for one' => ['Giá 2.000.000 đồng', 'Giá hai triệu một bộ', true],
    'a scale on a scale' => ['Đã giao 5 nghìn sản phẩm', 'Vốn đầu tư 5 nghìn tỷ đồng', false],
    'a scale on a scale, tens before' => ['Có 300.000 khách', 'Vốn 3 trăm nghìn tỷ đồng', false],
    'a scale on a scale otherwise written' => ['Vốn 5.000 tỷ đồng', 'Vốn 5 nghìn tỷ đồng', true],
    'a scale on a scale in words' => ['Vốn 5 nghìn tỷ đồng', 'Vốn năm nghìn tỷ đồng', true],
    'a scale on hundreds in words' => ['Vốn 5.200 tỷ đồng', 'Vốn năm nghìn hai trăm tỷ đồng', true],
    'a scale on a scale in English' => ['It is worth $300 billion', 'It is worth 3 hundred thousand million dollars', true],
    'a scale on a scale in English words' => ['It is worth $300 billion', 'It is worth three hundred thousand million dollars', true],
    'a million and a half more in words' => ['Giá 3 triệu', 'Giá ba triệu rưỡi', false],
    'tens of millions in words, the same' => ['Tiết kiệm 50 triệu đồng', 'Tiết kiệm năm chục triệu đồng', true],
    'a dollar is no billion' => ['Price $3', 'Revenue of $3B', false],
    'a dollar is no billion, bn' => ['Price $3', 'Revenue of $3bn', false],
    'metres are no millions' => ['Dài 3 m', 'Revenue of $3M', false],
    'millions with their letter' => ['Revenue of $3 million', 'Revenue of $3M', true],
    'a month with a short year by its pieces' => ['5 thợ, 24 máy', 'Khai trương tháng 5/24', false],
    'a month with a short year, no word before it' => ['5 thợ, 24 máy', 'Khai trương 5/24', false],
    'a quarter with a short year' => ['3 thợ, 24 máy', 'Ra mắt quý 3/24', false],
    'a short year alone' => ['Bảo hành 24 tháng', 'Thành lập năm 24.', false],
    'short years, the same' => ['tháng 5/24, quý 3 năm 24', 'Tháng 5/2024, quý 3/2024, năm 2024', true],
    'a short year for a whole one' => ['Khai trương 05/2024', 'Khai trương tháng 5/24, tức 5/24, năm 24', true],
    'a number each year is no year' => ['Mỗi năm 24 lô', 'Giao 24 lô mỗi năm', true],
    'round the clock' => ['Phục vụ 24/7', 'Phục vụ 24/7', true],
    'half past eight' => ['Mở cửa 8:30', 'Mở cửa từ 8 giờ rưỡi, tám giờ rưỡi, 8h30', true],
    'half past eight as a clock' => ['Mở cửa 8 giờ rưỡi', 'Mở cửa 8:30', true],
    'eight is not half past' => ['Mở cửa 8:00', 'Mở cửa từ 8 giờ rưỡi', false],
    'a second mailbox behind a slash' => ['Email info@thep.vn/sales@thep.vn', 'Gửi về sales@thep.vn', true],
    'an address in Markdown' => ['Web: _thep.vn_', 'Xem thep.vn', true],
    'measure' => ['Bàn 120 x 60 cm', 'Bàn rộng 60 cm, dài 120 cm', true],
    'product code' => ['Inox SUS 304', 'Inox SUS304', true],
    'fullwidth' => ['30%', '３０％', true],
    'accents apart from their letters' => [Normalizer::normalize('Bảo hành 24 tháng', Normalizer::FORM_D), 'Bảo hành 24 tháng', true],
]);

it('marks every certificate and standard: invented when the material names it nowhere, else to be checked', function (string $material, string $text, array $found): void {
    expect(pfDoubts($material, $text))->toBe($found);
})->with([
    'named nowhere' => ['Xưởng cơ khí', 'Đạt ISO 9001', ['invented: ISO 9001']],
    'a denial of what is named nowhere' => ['Xưởng cơ khí', 'Xưởng chưa có ISO 9001', ['invented: ISO 9001']],
    'another number' => ['Có ISO 9001', 'Đạt ISO 14001', ['invented: ISO 14001']],
    'a year added' => ['Có ISO 9001', 'Đạt ISO 9001:2015', ['invented: ISO 9001:2015']],
    'its year left out' => ['ISO 9001:2015', 'Đạt ISO 9001', ['to_check: ISO 9001']],
    'a standard with a hyphen' => ['TCVN 5847', 'Theo TCVN-5847', ['to_check: TCVN-5847']],
    'held' => ['Xưởng có ISO 9001', 'Xưởng có ISO 9001', ['to_check: ISO 9001']],
    'in small letters' => ['xưởng có iso 9001', 'Đạt chứng nhận ISO 9001', ['to_check: Đạt chứng nhận', 'to_check: ISO 9001']],
    'against Japanese letters' => ['ISO 9001を取得', 'ISO9001認証を取得', ['to_check: ISO9001', 'to_check: 認証']],
    'in full-width letters' => ['Xưởng cơ khí', 'ＨＡＣＣＰ', ['invented: ＨＡＣＣＰ']],
    'one of two' => ['Chưa có HACCP, đã có ISO 9001', 'Đạt HACCP và FSC', ['to_check: HACCP', 'invented: FSC']],
    'a claim with no name' => ['Xưởng cơ khí', 'Đã được chứng nhận quốc tế', ['invented: được chứng nhận']],
    'a claim beside one' => ['Có giấy chứng nhận hợp quy', 'Sản phẩm được chứng nhận', ['to_check: được chứng nhận']],
    'a claim beside a name' => ['Có HACCP', 'Sản phẩm được chứng nhận', ['to_check: được chứng nhận']],
    'a claim beside a standard' => ['Thép JIS G3101', 'Sản phẩm được chứng nhận', ['to_check: được chứng nhận']],
    'glued to its number' => ['Xưởng có ISO9001:2015', 'Xưởng đạt chứng nhận ISO 9001:2015', ['to_check: đạt chứng nhận', 'to_check: ISO 9001:2015']],
    'another one glued' => ['Đạt IATF16949', 'Đạt chứng nhận IATF 16949', ['to_check: Đạt chứng nhận', 'to_check: IATF 16949']],
    'its family alone' => ['Xưởng có ISO9001', 'Xưởng đạt chuẩn ISO', ['to_check: ISO']],
    'its year behind a hyphen' => ['ISO 9001-2015', 'Đạt ISO 9001:2015', ['to_check: ISO 9001:2015']],
    'two under one name in the answer' => ['ISO 9001 và ISO 14001', 'Đạt ISO 9001/14001', ['to_check: ISO 9001/14001']],
    'two under one name in the material' => ['ISO 9001 và 14001', 'Đạt ISO 9001 và ISO 14001', ['to_check: ISO 9001', 'to_check: ISO 14001']],
    'the second by its number alone' => ['ISO 9001/14001', 'Đạt ISO 9001 và 14001', ['to_check: ISO 9001', 'to_check: 14001']],
    'the number of another family' => ['Có HACCP, 14001 khách', 'Đạt ISO 14001', ['invented: ISO 14001']],
    'dots between the letters' => ['Nông trại GlobalGAP', 'Đạt GlobalG.A.P', ['to_check: GlobalG.A.P']],
    'CO and CQ named nowhere' => ['Công ty XYZ Co., Ltd', 'Có CO, CQ. Đủ CO CQ. Giấy CO và CQ. Có CO-CQ, CQ/CO', ['invented: CO, CQ', 'invented: CO CQ', 'invented: CO và CQ', 'invented: CO-CQ', 'invented: CQ/CO']],
    'CO and CQ side by side' => ['Hàng đầy đủ CO, CQ', 'Hàng có CO/CQ, chứng nhận CO và CQ', ['to_check: CO/CQ', 'to_check: chứng nhận', 'to_check: CO và CQ']],
    'CO and CQ apart' => ['Có CO form E và CQ của nhà máy', 'Hàng có CO/CQ', ['to_check: CO/CQ']],
    'a company and a gas' => ['Xưởng cơ khí', 'Thép XYZ Co., Ltd giảm CO2, áo CO giãn', []],
    'a verb is no certificate' => ['Reach us when you may', 'The product is certified', ['invented: is certified']],
    'a claim denied' => ['Chúng tôi chưa có chứng nhận nào.', 'Xưởng chưa có chứng nhận', ['to_check: có chứng nhận']],
]);

it('calls a figure invented only when it is certainly not the customer\'s', function (string $material, string $text, array $found): void {
    expect(pfDoubts($material, $text))->toBe($found);
})->with([
    'the number of a product code' => ['Inox SUS304', 'Dùng thép 304', ['to_check: 304']],
    'a price with no currency' => ['Giá 1,5 triệu một bộ', 'Giá 1.500.000 đồng', ['to_check: 1.500.000 đồng']],
    'a count is no price' => ['Có 5 nhà máy', 'Giá 5 đồng', ['invented: 5 đồng']],
    'a count is no weight' => ['Có 1.500 khách', 'Nặng 1.500 kg', ['invented: 1.500 kg']],
    'an address behind another' => ['Web: thep.vn/thepxanh.vn', 'Xem thepxanh.vn', ['to_check: thepxanh.vn']],
    'the host of a mailbox' => ['Email info@thep.vn', 'Xem thep.vn', ['to_check: thep.vn']],
    'the beginning of an address' => ['Xem thep.com.vn', 'Xem thep.com', ['invented: thep.com']],
    'another mailbox' => ['Email an@thep.vn', 'Gửi về info@thep.vn', ['invented: info@thep.vn']],
]);

it('marks a number the caller is not sure of, without a unit only', function (): void {
    $doubts = array_map(static fn (PostFigure $figure): string => $figure->doubt->value.': '.$figure->words, PostFigures::unsupported('Xưởng cơ khí', ['Có 5 nhà máy, bảo hành 5 năm, 6 kho'], ['5']));

    expect($doubts)->toBe(['to_check: 5', 'invented: 5 năm', 'invented: 6']);
});

it('leaves it to a person whether the customer has the certificate the material names', function (string $material, string $text): void {
    $doubts = array_map(static fn (PostFigure $figure): FigureDoubt => $figure->doubt, PostFigures::unsupported($material, [$text]));

    expect($doubts)->not->toBe([])->and(array_unique($doubts, SORT_REGULAR))->toBe([FigureDoubt::ToCheck]);
})->with(function (): array {
    $held = [
        ['Thép không gỉ của xưởng đạt ISO 9001', 'Thép không gỉ đạt ISO 9001'], ['Ống thép không gỉ có chứng nhận CO/CQ', 'Hàng có chứng nhận CO/CQ'],
        ['Sơn không chì đạt chứng nhận REACH', 'Sơn đạt chứng nhận REACH'], ['Không gian xưởng rộng 500 m2 đạt chứng nhận ISO 9001', 'Xưởng đạt chứng nhận ISO 9001'],
        ['Mỗi lô hàng sẽ có chứng nhận CO/CQ đi kèm', 'Mỗi lô có chứng nhận CO/CQ'], ['Sản phẩm không chứa BPA đạt chứng nhận FDA', 'Sản phẩm đạt chứng nhận FDA'],
        ['Không chỉ có chứng nhận hợp quy', 'Có chứng nhận'], ['Trước đây chưa có ISO 9001. Năm nay đã đạt ISO 9001.', 'Đạt ISO 9001'],
    ];
    $not = array_map(static fn (string $material): array => [$material, 'Xưởng đạt ISO 9001'], [
        'Bên em ko có ISO 9001', 'Bên em k có ISO 9001', "We don't have ISO 9001", 'We haven’t got ISO 9001', "We aren't ISO 9001 certified", "Chưa có:\n- HACCP\n- ISO 9001",
        'ISO 9001, HACCP: chưa có', 'ISO 9001 đã hết hiệu lực', 'Bị thu hồi ISO 9001', 'Chúng tôi muốn có ISO 9001', 'Mục tiêu đạt ISO 9001 vào 2027', 'Phấn đấu đạt ISO 9001',
        'Kế hoạch lấy ISO 9001 năm sau', 'Đang làm ISO 9001', 'Đang chuẩn bị hồ sơ ISO 9001', 'ISO 9001 dự kiến năm 2027', 'ISO 9001 sẽ làm năm sau', 'Đừng viết là đạt ISO 9001',
        'Xưởng không có ISO 9001 hay HACCP', 'ISO 9001: chưa có',
    ]);
    $unnamed = array_map(static fn (string $material): array => [$material, 'Xưởng đã được chứng nhận quốc tế'], [
        'Chúng tôi chưa có chứng nhận nào.', 'Đang làm giấy chứng nhận', 'Nhân viên muốn thi chứng chỉ', "We aren't certified", 'We are not certified yet', 'Đang xin chứng nhận HACCP', 'Dự kiến có FSC',
    ]);

    return [...$held, ...$not, ...$unnamed];
});

it('blanks what the AI wrote out of a text the customer changed', function (string $text, string $written, string $left): void {
    expect(PostFigures::blanked($text, $written))->toBe($left);
})->with([
    'a figure' => ['Tiết kiệm 30% chi phí tại 10 nhà máy', 'Tiết kiệm 30% chi phí', 'Tiết kiệm … chi phí tại 10 nhà máy'],
    'the same otherwise written' => ['Tiết kiệm ba mươi phần trăm', 'Tiết kiệm 30% chi phí', 'Tiết kiệm …'],
    'a count' => ['15 sai lầm hay gặp', '15 sai lầm', '… sai lầm hay gặp'],
    'a number word' => ['Mười nhà máy khắp cả nước', 'Mười nhà máy trên cả nước', '… nhà máy khắp cả nước'],
    'a small number word' => ['Ba chi nhánh lớn nhất', 'Ba chi nhánh lớn', '… chi nhánh lớn nhất'],
    'a certificate' => ['Xưởng đạt ISO 9001 và HACCP', 'Đạt ISO 9001', 'Xưởng đạt … và HACCP'],
    'an address with a new path' => ['Xem vidu.vn/bao-gia', 'Xem vidu.vn', 'Xem vidu.vn/bao-gia'],
    'a character read as two' => ['Kho 10㎡, 30% và 5 xe', 'Giảm 30%', 'Kho 10㎡, … và 5 xe'],
    'nothing of it' => ['Giao trong 48 giờ', 'Tiết kiệm 30%', 'Giao trong 48 giờ'],
]);

it('keeps the claim of a certificate the customer added beside a standard of the AI', function (): void {
    expect(PostFigures::blanked('Theo JIS G3101, được chứng nhận hợp quy', 'Theo JIS G3101'))->toBe('Theo …, được chứng nhận hợp quy');
});

it('gives the numbers with no unit it blanked', function (): void {
    $unsure = ['7'];
    PostFigures::blanked('Mười nhà máy, 5 kho, 30%, 8 kg, từ 3/5/2024', '10 lý do, 30%, 8 kg, 3/5/2024', $unsure);

    expect($unsure)->toBe(['7', '10']);
});

it('says which text holds each figure, and keeps the words as they were written', function (): void {
    $found = PostFigures::unsupported('', ['Không có gì', "Giá\u{00A0}２０\u{00A0}triệu", 'Từ 1998']);

    expect($found)->toEqual([new PostFigure(FigureKind::Price, "２０\u{00A0}triệu", 1), new PostFigure(FigureKind::Year, '1998', 2)]);
});

it('keeps the place of a figure behind a character that is read as two', function (): void {
    expect(pfFound('', 'Kho 10㎡ và 𝟑𝟎% nữa, ℃ 5 kg'))->toBe(['amount: 10㎡', 'percentage: 𝟑𝟎%', 'amount: 5 kg']);
});

it('reads broken and empty text without failing', function (): void {
    expect(PostFigures::unsupported("\xff 5 kg", ["\xff 5 kg", '', "\x01"]))->toBe([])
        // a run of number words as long as a text may be is still read to its end
        ->and(PostFigures::unsupported('', [str_repeat('một ', 4000).'ba mươi phần trăm']))->toHaveCount(1)
        // more than a whole number of the machine holds
        ->and(pfFound('', '3 trăm tỷ tỷ đồng'))->toBe(['price: 3 trăm tỷ tỷ đồng']);
});

it('reads the longest texts in a fraction of a second, whatever they repeat', function (string $unit): void {
    $text = mb_substr(str_repeat($unit, 16_000), 0, 16_000);
    $started = microtime(true);
    PostFigures::unsupported($text, ['Đạt ISO 9001, có chứng nhận, 5 kg']);
    PostFigures::unsupported('5 kg', [mb_substr($text, 0, 4_000)]);

    // measured 0.23 s at most: the bound leaves room for a loaded machine, not for a runaway pattern
    expect(microtime(true) - $started)->toBeLessThan(2.0)->and(preg_last_error())->toBe(PREG_NO_ERROR);
})->with(['chưa có ISO 9001, ', 'chứng nhận ', 'được có ', 'a.b.c.', 'a-b.', '8h ', 'tháng 5 ', '3/5 ', 'hai phần ba ', 'a hundred ', '½ ', 'Bước 2 ', '1.', '1 ', 'a', '7', '-.', 'a-.', 'a--a.', 'a--', '--a', 'a@', 'ISO ', 'ISO-', '㎡ ', '3 trăm rưỡi ']);

it('reads a text of dots and hyphens at once', function (string $unit): void {
    $text = mb_substr(str_repeat($unit, 16_000), 0, 16_000);
    $least = min(array_map(static function () use ($text): float {
        $started = microtime(true);
        PostFigures::unsupported($text, ['5 kg']);
        PostText::flaw($text.' bit.ly/a');

        return microtime(true) - $started;
    }, range(1, 3)));

    expect($least)->toBeLessThan(0.3)->and(PostText::flaw($text.' bit.ly/a'))->toBe('a link');
})->with(['-.', 'a-.', 'a--a.', '--a']);
