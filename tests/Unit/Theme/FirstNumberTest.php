<?php

declare(strict_types=1);

use App\Modules\Theme\Components\ButtonLink;

it('takes the first phone number of what was typed', function (string $typed, string $dialled): void {
    expect(preg_replace('/[^+\d]/', '', ButtonLink::firstNumber($typed)))->toBe($dialled);
})->with([
    'two mobiles, a dash' => ['0915668383 - 0912345678', '0915668383'],
    'two mobiles, no space' => ['0915668383-0912345678', '0915668383'],
    'two mobiles, a slash' => ['0915 66 83 83 / 0912 345 678', '0915668383'],
    'two mobiles and words after a comma' => ['0915668383 - 0912345678, gọi giờ hành chính', '0915668383'],
    'three mobiles' => ['0915668383 hoặc 0912345678, 0987654321', '0915668383'],
    'two mobiles, a capital word' => ['0915668383 HOẶC 0912345678', '0915668383'],
    'a name in brackets' => ['0915668383 (Mr A) - 0912345678', '0915668383'],
    'a name and no divider' => ['0915668383 Mr A 0912345678', '0915668383'],
    'two lines' => ["0915668383\n0912345678", '0915668383'],
    'words before the number' => ['Hotline: 0915.668.383', '0915668383'],
    'a landline and a short second' => ['(028) 3812 3456, 57', '02838123456'],
    'a landline and a short second after a slash' => ['024 3812 3456/57', '02438123456'],
    'a landline and an extension' => ['028 3812 3456 máy lẻ 12', '02838123456'],
    'three service numbers' => ['1900 1234 / 1900 5678 / 1900 9999', '19001234'],
    'a service number and a mobile' => ['1900 1234 - 0915668383 / 0912345678', '19001234'],
    'a service number and its branch' => ['1900 1234, nhánh 2', '19001234'],
    'a long service number' => ['1900-12-34-56', '1900123456'],
    'a service number' => ['18001234', '18001234'],
    'dashes in one number' => ['0915 - 668 - 383', '0915668383'],
    'the country code apart' => ['+84 - 915 668 383', '+84915668383'],
    'the country code by slashes' => ['+84/28/3812/3456', '+842838123456'],
    'the country code by commas' => ['+84,28,3812,3456', '+842838123456'],
    'the country code as 00' => ['0084/915/668/383', '0084915668383'],
    'the country code and a zero' => ['+84 (0)28/3812/3456', '+8402838123456'],
    'two numbers of another country' => ['+65 9123 4567 / +65 9876 5432', '+6591234567'],
    'one number of another country' => ['+1 415 555 2671', '+14155552671'],
    'a service number open day and night' => ['1900 1234 (24/7)', '19001234'],
    'a service number and its hours' => ['1900 1234 08:00-17:00', '19001234'],
    'a service number and hours in brackets' => ['1900 1234 (08h-17h)', '19001234'],
    'a service number and a mobile in pairs' => ['1900 1234 - 09 15 66 83 83', '19001234'],
    'a long service number and a mobile' => ['1900 12 34 56 - 0915668383', '1900123456'],
    'a long service number, dashes apart' => ['1900 - 12 - 34 - 56', '1900123456'],
    'a long service number and its words' => ['1900 55 88 68 hỗ trợ 24/7', '1900558868'],
    'a long service number or a mobile' => ['1900 558 868 hoặc 0915668383', '1900558868'],
    'a long service number and a colon' => ['1900 55 88 68: bấm phím 1', '1900558868'],
    'a local number holding a zero' => ['3812 0456 - 0915 66 83 83', '0915668383'],
    'a label with a digit' => ['Hotline 1: 0915668383 - Hotline 2: 0912345678', '0915668383'],
    'the hours first' => ['24/7: 0915668383', '0915668383'],
    'the country code without a plus' => ['84 915 668 383', '84915668383'],
    'another country, then a mobile' => ['+82 10 1234 5678 - 0915668383', '+821012345678'],
    'another country as 00' => ['0065 9123 4567 / 0915668383', '006591234567'],
    'a local number and a short second' => ['3812 3456 / 57', '38123456'],
    'nothing known' => ['0912 345', '0912345'],
    'no digit' => ['Gọi lễ tân', ''],
    'nothing' => ['', ''],
]);

it('keeps a text it cannot read as it is, however long', function (): void {
    expect(ButtonLink::firstNumber("\xff0915668383"))->toBe("\xff0915668383")
        ->and(ButtonLink::firstNumber($long = str_repeat('-', 100_000).'a'))->toBe($long)
        ->and(ButtonLink::firstNumber($most = str_repeat('-', 399).'a'))->toBe($most);
});
