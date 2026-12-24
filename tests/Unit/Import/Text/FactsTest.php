<?php

use App\Modules\Import\Text\TextComparer;

/*
 * The facts read in a text: what is one, what kind it is, and which spellings are the same one.
 */

/** @return list<string> */
function factsIn(string $text): array
{
    return TextComparer::compare('<p>'.$text.'</p>', '')->factsMissing;
}

it('reads each thing as what it is', function (string $text, array $facts): void {
    expect(factsIn($text))->toBe($facts);
})->with([
    'a price of eight digits' => ['Giá 18.000.000 đ', ['number: 18000000₫']],
    'a price in another currency' => ['Giá 19.000.000 USD', ['number: 19000000USD']],
    'a price of ten digits' => ['Vốn 1.900.000.000 đồng', ['number: 1900000000₫']],
    'a price by the month' => ['18.000.000đ/tháng', ['number: 18000000₫/tháng']],
    'a currency before the amount' => ['từ $100 đến €200', ['number: 100USD', 'number: 200EUR']],
    'millions' => ['5 Triệu đồng, 5 triệu', ['number: 5triệu']],
    'two years' => ['Giai đoạn 1900-2000', ['number: 1900', 'number: 2000']],
    'a range of speeds' => ['Từ 1800-1900 vòng', ['number: 1800', 'number: 1900']],
    'a date and a time' => ['Khai mạc 01.02.2024 08:00', ['date: 1/2/2024', 'time: 8:00']],
    'a date and an hour' => ['Ngày 01-02-2024 10 giờ', ['date: 1/2/2024', 'number: 10giờ']],
    'two dates with a dash' => ['01.02.2024-05.02.2024', ['date: 1/2/2024', 'date: 5/2/2024']],
    'a day that is not one' => ['45/13/2024', ['number: 45/13/2024']],
    'tolerances' => ['Dung sai 0.0250-0.0500 mm', ['number: 0.0250', 'number: 0.0500mm']],
    'a phone and opening hours' => ['0901234567 24/7', ['phone: 0901234567', 'number: 24/7']],
    'a phone and a year' => ['0901 234 567 2024', ['phone: 0901234567', 'number: 2024']],
    'two phones on two lines' => ['0901 234 567<br>0902 345 678', ['phone: 0901234567', 'phone: 0902345678']],
    'two phones side by side' => ['0901 234 567 0902 345 678', ['phone: 0901234567', 'phone: 0902345678']],
    'two phones with a dash' => ['0901234567-0902345678', ['phone: 0901234567', 'phone: 0902345678']],
    'two phones with a slash' => ['0901234567/0902345678', ['phone: 0901234567', 'phone: 0902345678']],
    'a phone after a short word' => ['ĐT.0901 234 567', ['phone: 0901234567']],
    'a landline and its area in brackets' => ['+84 (28) 3812 3456', ['phone: 02838123456']],
    'the country in brackets' => ['(+84 28) 3812 3456, (+84) 901 234 567', ['phone: 02838123456', 'phone: 0901234567']],
    'a service number' => ['Tổng đài 1900 1234, 1800-6789 và 1900 63 64 65', ['phone: 19001234', 'phone: 18006789', 'phone: 1900636465']],
    'a minus' => ['Bảo quản -20°C', ['number: -20°C']],
    'a range is no minus' => ['10-20 kg', ['number: 10', 'number: 20kg']],
    'units in capitals' => ['7.5 KW 3 pha', ['number: 7.5kW', 'number: 3']],
    'a unit by the hour' => ['50 m³/h', ['number: 50m3/h']],
    'a code' => ['QCVN 09-MT:2015, IP65', ['code: QCVN09-MT:2015', 'code: IP65']],
    'a list of numbers' => ['<ul><li>100</li><li>200</li></ul>', ['number: 100', 'number: 200']],

    'Japanese: a phone after a word' => ['電話0901234567まで', ['phone: 0901234567']],
    'Japanese: a landline' => ['電話03-1234-5678', ['phone: 0312345678']],
    'Japanese: a mobile phone' => ['携帯090-1234-5678まで', ['phone: 09012345678']],
    'Japanese: a phone with its country' => ['+81 (3) 1234 5678、+81-3-1234-5678', ['phone: +81312345678']],
    'Japanese: a unit before a word' => ['7.5kWのモーター、厚さ100mm以上', ['number: 7.5kW', 'number: 100mm']],
    'Japanese: tens of thousands' => ['10万円と10億円', ['number: 10万円', 'number: 10億円']],
    'Japanese: hours and months' => ['3時間、3か月', ['number: 3時間', 'number: 3か月']],
    'Japanese: a date and a time' => ['2024年5月12日 8時30', ['date: 12/5/2024', 'time: 8:30']],
    'Japanese: full-width digits' => ['価格１０００円、電話０３－１２３４－５６７８', ['phone: 0312345678', 'number: 1000円']],

    'Chinese: a landline' => ['电话010-12345678或0755-12345678', ['phone: 01012345678', 'phone: 075512345678']],
    'Chinese: a mobile phone with its country' => ['电话+86 138 1234 5678', ['phone: +8613812345678']],
    'Chinese: units' => ['保温10公斤，价格3千元，5千克', ['number: 10公斤', 'number: 3千元', 'number: 5千克']],
    'Chinese: a date' => ['2024年12月5号', ['date: 5/12/2024']],
]);

it('takes two spellings of one thing as the same fact', function (string $a, string $b): void {
    expect(factsIn($a))->toHaveCount(1)->and(factsIn($b))->toBe(factsIn($a));
})->with([
    'a price with and without its dots' => ['1.990.000 đ', '1990000 VNĐ'],
    'a price with spaces' => ['18 000 000 đồng', '18.000.000đ'],
    'a date' => ['12/05/2024', '12.5.2024'],
    'a date in words' => ['12 tháng 5 năm 2024', '2024-05-12'],
    'a month' => ['tháng 5 năm 2024', '05/2024'],
    'a time' => ['08:30', '8h30'],
    'a phone' => ['+84 (0) 901 234 567', '0901.234.567'],
    'an amount and its currency' => ['$100', '100 USD'],
    'the host of a link in capitals' => ['<a href="HTTPS://WWW.Khac.example/A">x</a>', '<a href="https://khac.example/A">x</a>'],
    'a slash before the query of a link' => ['<a href="/lien-he/?a=1">x</a>', '<a href="/lien-he?a=1">x</a>'],
    'a link typed and encoded' => ['<a href="/gi%E1%BB%9Bi">x</a>', '<a href="/giới">x</a>'],
]);

it('keeps two things apart', function (string $a, string $b): void {
    expect(factsIn($a))->not->toBe([])->and(array_diff(factsIn($a), factsIn($b)))->not->toBe([]);
})->with([
    'day and month' => ['12/05/2024', '05/12/2024'],
    'hours and minutes' => ['8:17 đến 17:30', '8:30 đến 17:17'],
    'a currency' => ['18.000.000 đ', '18.000.000 USD'],
    'above and below zero' => ['-20°C', '20°C'],
    'ten thousand and a hundred million' => ['10万円', '10億円'],
    'thickness' => ['厚さ100mm以上', '厚さ100cm以上'],
    'weight in Chinese' => ['10公斤', '10吨'],
    'a slash and an encoded slash in a link' => ['<a href="/a%2Fb">x</a>', '<a href="/a/b">x</a>'],
]);

it('says a price or a date that a rewritten text changed', function (): void {
    $result = TextComparer::compare('<p>Khai trương 12/05/2024, bảo quản -20°C</p>', '<p>Mở cửa 05/12/2024, giữ ở 20°C</p>');

    expect($result->factsMissing)->toBe(['date: 12/5/2024', 'number: -20°C'])
        ->and($result->factsAdded)->toBe(['date: 5/12/2024', 'number: 20°C']);
});

it('reads a long run that ends badly without stalling', function (string $run, string $tail): void {
    $html = '<p>'.str_repeat($run, intdiv(300_000, strlen($run))).$tail.'</p>';
    $from = hrtime(true);
    TextComparer::compare($html, '');

    expect((hrtime(true) - $from) / 1e9)->toBeLessThan(5.0);
})->with([
    'parts of a code' => ['A1-', 'AAAAAAAAAA'],
    'codes with a year' => ['AB-CD 1:', 'AAAAAAAAAA'],
    'a name before no address' => ['a', '@'],
    'parts of a host' => ['a@b.', '-'],
    'names without a host' => ['a@', '@'],
    'digits' => ['1', 'a'],
    'digits apart' => ['0 ', 'a'],
    'thousands' => ['111.', '1111'],
    'thousands with commas' => ['111,', '1111'],
    'dates' => ['1/1/', '20245'],
    'dates with dashes' => ['1/1/2024-', '1'],
    'times' => ['1:11:', '1'],
    'countries' => ['+1(', '1'],
    'service numbers' => ['1900-', '20000'],
    'units' => ['1 KW/', 'aaaaaaaaaaaa'],
    'Chinese scales' => ['1万千', '1'],
    'Japanese dates' => ['2024年1月', '1日1'],
]);
