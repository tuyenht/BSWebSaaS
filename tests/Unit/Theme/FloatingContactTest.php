<?php

use App\Modules\Admin\Support\Settings\FloatingContactInput;
use App\Modules\Theme\Chrome\ContactIcons;
use App\Modules\Theme\Chrome\FloatingContact;
use App\Modules\Theme\Theming\ReadableColor;

/*
 * The floating-contact setting → what the theme prints. Pure: every value is checked for its
 * channel type and rebuilt into a link, colours are darkened until white marks read on them, and
 * anything unknown falls back to a safe default or is dropped.
 */

it('checks and tidies each value type', function (string $type, string $value, ?string $clean): void {
    expect(FloatingContact::clean($type, $value))->toBe($clean);
})->with([
    ['phone', '0912.345.678', '0912345678'],
    ['phone', '(+84) 912 345 678', '+84912345678'],
    ['phone', '091234567', null],
    ['phone', '+8491234567', null],
    'landline' => ['phone', '024 1234 5678', '02412345678'],
    'landline +84' => ['phone', '+84 24 1234 5678', '+842412345678'],
    'landline too long' => ['phone', '024 1234 56789', null],
    'landline 4-digit area code' => ['phone', '0236 382 1234', '02363821234'],
    'landline +84 (0)' => ['phone', '+84 (0)24 3826 1234', '+842438261234'],
    'landline not starting 02' => ['phone', '0643 826 1234', null],
    'landline 10 digits refused' => ['phone', '024 3826 123', null],
    'mobile 03' => ['phone', '0352 345 678', '0352345678'],
    'mobile 05' => ['phone', '056 234 5678', '0562345678'],
    'mobile 07' => ['phone', '0701 234 567', '0701234567'],
    'mobile 08' => ['phone', '0812.345.678', '0812345678'],
    'mobile +84 (0)' => ['phone', '+84 (0)912 345 678', '+84912345678'],
    'mobile +84' => ['sms', '+84 912 345 678', '+84912345678'],
    'mobile prefix 01 refused' => ['phone', '0112 345 678', null],
    'mobile prefix 04 refused' => ['phone', '0412 345 678', null],
    'mobile with 11 digits refused' => ['phone', '0912 345 6789', null],
    'mobile +84 with the 0 kept' => ['phone', '+84 0912 345 678', '+84912345678'],
    'mobile 0084' => ['phone', '0084 912 345 678', '+84912345678'],
    'mobile with no-break spaces' => ['phone', "0912\u{00A0}345\u{00A0}678", '0912345678'],
    'mobile +84 too short refused' => ['phone', '+84 1234 5678', null],
    'zalo mobile +84 (0)' => ['zalo', '+84 (0)912 345 678', '+84912345678'],
    'zalo mobile with 11 digits refused' => ['zalo', '0912 345 6789', null],
    'whatsapp +84 must be Vietnamese' => ['whatsapp', '+84 1234 5678', null],
    'viber country code 0 refused' => ['viber', '+0123456789', null],
    'whatsapp +84 mobile' => ['whatsapp', '+84 912 345 678', '+84912345678'],
    'whatsapp abroad (0)' => ['whatsapp', '+44 (0)20 7946 0018', '+442079460018'],
    'hotline 1900 + 4' => ['phone', '1900 1234', '19001234'],
    'hotline 1800 + 6' => ['phone', '1800-123-456', '1800123456'],
    'hotline 1900 + 5' => ['phone', '1900 12345', null],
    'hotline other prefix' => ['phone', '1700 1234', null],
    'sms hotline' => ['sms', '1900.1234', '19001234'],
    'call abroad' => ['phone', '+65 9123 4567', '+6591234567'],
    'sms abroad' => ['sms', '+65 9123 4567', '+6591234567'],
    'whatsapp abroad' => ['whatsapp', '+65 9123 4567', '+6591234567'],
    'viber abroad 15 digits' => ['viber', '+123456789012345', '+123456789012345'],
    'viber abroad too short' => ['viber', '+1234567', null],
    'viber abroad too long' => ['viber', '+1234567890123456', null],
    'whatsapp landline' => ['whatsapp', '024 1234 5678', '02412345678'],
    'whatsapp hotline refused' => ['whatsapp', '1900 1234', null],
    'zalo landline refused' => ['zalo', '024 1234 5678', null],
    ['zalo', 'zalo.me/0912345678', '0912345678'],
    ['zalo', 'https://www.zalo.me/0912345678/', '0912345678'],
    ['zalo', 'https://zalo.me.evil.test/0912345678', null],
    ['messenger', 'https://www.facebook.com/trang.mau/', 'trang.mau'],
    ['messenger', 'm.me/trang"mau', null],
    ['email', 'lienhe@mau.test', 'lienhe@mau.test'],
    ['email', 'lienhe@', null],
    ['telegram', 't.me/mau_shop', 'mau_shop'],
    ['telegram', '@1abcde', null],
    ['url', 'https://youtube.com/@mau', 'https://youtube.com/@mau'],
    ['url', '/lien-he', null],
    ['url', 'javascript:alert(1)', null],
    'vbscript' => ['url', 'vbscript:msgbox(1)', null],
    'leading space javascript' => ['custom', '  javascript:alert(1)', null],
    'leading control char javascript' => ['custom', "\x01javascript:alert(1)", null],
    'tab inside javascript' => ['custom', "java\tscript:alert(1)", null],
    'percent-encoded javascript' => ['custom', '%6Aavascript:alert(1)', null],
    'percent-encoded javascript url' => ['url', '%6A%61%76%61script:alert(1)', null],
    'upper-case https kept' => ['url', 'HTTPS://Example.com/x', 'HTTPS://Example.com/x'],
    'upper-case https custom' => ['custom', 'HTTPS://example.com', 'HTTPS://example.com'],
    ['custom', '/lien-he', '/lien-he'],
    ['custom', 'MAILTO:lienhe@mau.test', 'mailto:lienhe@mau.test'],
    ['custom', 'sms:0912 345 678', 'sms:0912345678'],
    ['custom', 'data:text/html,x', null],
    ['nope', '0912345678', null],
]);

it('rejects a value longer than the cap', function (): void {
    expect(FloatingContact::clean('custom', 'https://example.com/'.str_repeat('a', FloatingContact::MAX_VALUE)))->toBeNull();
});

it('knows the type of a built-in channel and of the site’s own, nothing else', function (): void {
    expect(FloatingContact::typeOf('whatsapp'))->toBe('whatsapp')
        ->and(FloatingContact::typeOf('tiktok'))->toBe('url')
        ->and(FloatingContact::typeOf('c12'))->toBe('custom')
        ->and(FloatingContact::typeOf('c0'))->toBeNull()
        ->and(FloatingContact::typeOf('skype'))->toBeNull();
});

it('darkens a fill until white marks read on it: 3:1 for a glyph, 4.5:1 for a word', function (): void {
    $out = FloatingContact::for(['enabled' => true, 'channels' => [
        ['key' => 'phone', 'on' => true, 'value' => '0912345678'],
        ['key' => 'zalo', 'on' => true, 'value' => '0912345678'],
        ['key' => 'c1', 'on' => true, 'value' => '/lien-he', 'color' => '#FFFF00', 'icon' => 'ri-chat-3-line'],
    ]], 'vi');

    [$phone, $zalo, $own] = $out['buttons'];
    expect(ReadableColor::ratio($phone['fill'], '#ffffff'))->toBeGreaterThanOrEqual(3.0)
        ->and(ReadableColor::ratio($zalo['fill'], '#ffffff'))->toBeGreaterThanOrEqual(4.5)
        ->and($zalo['text'])->toBe('Zalo')
        ->and(ReadableColor::ratio($own['fill'], '#ffffff'))->toBeGreaterThanOrEqual(3.0)
        ->and($own['icon'])->toBe(ContactIcons::path('ri-chat-3-line'))
        ->and($phone['pulse'])->toBeTrue();
});

it('drops a repeated or unknown channel and caps the list', function (): void {
    $channels = [['key' => 'phone', 'on' => true, 'value' => '0912345678'], ['key' => 'skype', 'on' => true, 'value' => 'x'],
        ['key' => 'phone', 'on' => true, 'value' => '0987654321']];
    for ($n = 1; $n <= 30; $n++) {
        $channels[] = ['key' => 'c'.$n, 'on' => true, 'value' => '/p'.$n];
    }
    $out = FloatingContact::for(['enabled' => true, 'channels' => $channels], 'vi');

    // 20 kept rows: one phone, the unknown and the repeated phone dropped, then c1–c17.
    expect(count($out['buttons']))->toBe(FloatingContact::MAX_CHANNELS - 2)
        ->and(array_column($out['buttons'], 'key'))->not->toContain('skype')
        ->and(array_count_values(array_column($out['buttons'], 'key'))['phone'])->toBe(1)
        ->and($out['buttons'][0]['href'])->toBe('tel:0912345678');
});

it('keeps the first of a repeated channel in the phone bar too', function (): void {
    $out = FloatingContact::for(['enabled' => true, 'theme' => 'horizontal', 'channels' => [
        ['key' => 'zalo', 'on' => true, 'value' => '0912345678'],
        ['key' => 'zalo', 'on' => true, 'value' => '0987654321'],
        ['key' => 'phone', 'on' => true, 'value' => '0912345678'],
    ]], 'vi');

    expect(array_column($out['bar'], 'key'))->toBe(['zalo', 'phone'])
        ->and($out['bar'][0]['href'])->toBe('https://zalo.me/0912345678');
});

it('puts every finished channel in the bar in the admin\'s order, chat channels included, with no cap of five', function (): void {
    $keys = ['phone', 'messenger', 'zalo', 'email', 'sms', 'whatsapp', 'viber', 'telegram'];
    $raw = ['enabled' => true, 'theme' => 'horizontal', 'buy' => ['enabled' => true, 'color' => '#0ab39c'], 'channels' => array_map(
        static fn (string $key): array => ['key' => $key, 'on' => true, 'value' => match ($key) {
            'email' => 'a@mau.test',
            'messenger' => 'trang.mau',
            'telegram' => 'trangmau',
            default => '0912345678',
        }],
        $keys,
    )];

    expect(array_column(FloatingContact::for($raw, 'vi', '/san-pham')['bar'], 'key'))->toBe($keys)
        ->and(array_column(FloatingContact::for($raw, 'vi')['bar'], 'key'))->toBe($keys)
        ->and(FloatingContact::for($raw, 'vi')['phone_bar'])->toBeNull();
});

it('keeps the board phone bar of a round-button site without the chat channels and at three cells', function (): void {
    $raw = ['enabled' => true, 'phone_bar' => ['enabled' => true], 'channels' => array_map(
        static fn (string $key): array => ['key' => $key, 'on' => true, 'value' => $key === 'email' ? 'a@mau.test' : '0912345678'],
        ['messenger', 'email', 'phone', 'zalo', 'sms', 'viber'],
    )];

    expect(array_column(FloatingContact::for($raw, 'vi')['phone_bar']['bar'], 'key'))->toBe(['phone', 'zalo', 'sms']);
});

it('ends the phone bar with "Mua hàng" only when it is on and the site has a product list', function (): void {
    $raw = ['enabled' => true, 'theme' => 'horizontal', 'buy' => ['enabled' => true, 'color' => '#FFFFFF'], 'channels' => [
        ['key' => 'phone', 'on' => true, 'value' => '0912345678'],
        ['key' => 'zalo', 'on' => true, 'value' => '0912345678'],
        ['key' => 'sms', 'on' => true, 'value' => '0912345678'],
    ]];

    $with = FloatingContact::for($raw, 'vi', '/san-pham');
    expect($with['buy'])->toMatchArray(['href' => '/san-pham', 'ink' => '#ffffff', 'icon' => ContactIcons::path('ri-shopping-bag-fill')])
        ->and(ReadableColor::ratio($with['buy']['fill'], '#ffffff'))->toBeGreaterThanOrEqual(3.0)
        ->and(array_column($with['bar'], 'key'))->toBe(['phone', 'zalo', 'sms']);

    // No product list: the switch is kept but nothing is drawn, and the bar keeps three channels.
    $without = FloatingContact::for($raw, 'vi');
    expect($without['buy'])->toBeNull()
        ->and(array_column($without['bar'], 'key'))->toBe(['phone', 'zalo', 'sms']);

    // The brand colour uses the site's brand fill and its readable ink; off or round buttons: none.
    expect(FloatingContact::for(['buy' => ['enabled' => true, 'color' => 'brand']] + $raw, 'vi', '/san-pham')['buy'])
        ->toMatchArray(['fill' => 'var(--color-primary)', 'ink' => 'var(--color-on-primary)'])
        ->and(FloatingContact::for(['buy' => ['enabled' => false]] + $raw, 'vi', '/san-pham')['buy'])->toBeNull()
        ->and(FloatingContact::for(['theme' => 'vertical'] + $raw, 'vi', '/san-pham')['buy'])->toBeNull()
        ->and(FloatingContact::for(['buy' => ['enabled' => true, 'color' => 'red;x:url(y)']] + $raw, 'vi', '/san-pham')['buy']['fill'])->toStartWith('#');
});

it('picks the hover label of the page’s language, else the name of a channel of the site’s own', function (): void {
    $out = FloatingContact::for(['enabled' => true, 'channels' => [
        ['key' => 'phone', 'on' => true, 'value' => '0912345678', 'tips' => ['vi' => 'Gọi ngay', 'en' => 'Call now']],
        ['key' => 'c1', 'on' => true, 'value' => '/lien-he', 'name' => 'Đặt lịch', 'tips' => ['en' => 'Book']],
    ]], 'vi');

    expect(array_column($out['buttons'], 'label'))->toBe(['Gọi ngay', 'Đặt lịch'])
        ->and(array_column(FloatingContact::for(['enabled' => true, 'channels' => [
            ['key' => 'email', 'on' => true, 'value' => 'a@b.test', 'tips' => ['vi' => 'Gửi thư']],
        ]], 'ja')['buttons'], 'label'))->toBe([null]);
});

it('keeps a light fill the site chose with a dark ink on the phone bar only; round buttons and the bar theme keep the darkened fill with white', function (): void {
    $channels = [
        ['key' => 'phone', 'on' => true, 'value' => '0912345678', 'color' => '#f59e0b'],
        ['key' => 'zalo', 'on' => true, 'value' => '0912345678', 'color' => '#0068ff'],
    ];
    $out = FloatingContact::for(['enabled' => true, 'channels' => $channels, 'phone_bar' => ['enabled' => true]], 'vi');

    [$phone, $zalo] = $out['phone_bar']['bar'];
    expect($phone['fill'])->toBe('#f59e0b')
        ->and($phone['ink'])->toBe(FloatingContact::DARK_INK)
        ->and(ReadableColor::ratio($phone['fill'], $phone['ink']))->toBeGreaterThanOrEqual(3.0)
        ->and($zalo['fill'])->toBe('#0068ff')
        ->and($zalo['ink'])->toBe('#ffffff');

    // Round buttons: the old rule, the colour darkened until white reads on it.
    foreach ([$out['buttons'], FloatingContact::for(['enabled' => true, 'theme' => 'horizontal', 'channels' => $channels], 'vi')['bar']] as $set) {
        expect($set[0]['ink'])->toBe('#ffffff')
            ->and($set[0]['fill'])->not->toBe('#f59e0b')
            ->and(ReadableColor::ratio($set[0]['fill'], '#ffffff'))->toBeGreaterThanOrEqual(3.0);
    }
});

it('builds the board phone bar: the call first, then the other quick channels, then the site\'s own cell, three cells at most', function (): void {
    $raw = ['enabled' => true, 'theme' => 'vertical', 'channels' => [
        ['key' => 'messenger', 'on' => true, 'value' => 'page'],
        ['key' => 'zalo', 'on' => true, 'value' => '0912345678', 'tips' => ['vi' => 'Chat Zalo']],
        ['key' => 'phone', 'on' => true, 'value' => '0912345678'],
        ['key' => 'sms', 'on' => true, 'value' => '0912345678'],
    ], 'phone_bar' => ['enabled' => true, 'cta' => ['label' => ['vi' => 'Yêu cầu báo giá'], 'url' => '/lien-he']]];

    $bar = FloatingContact::for($raw, 'vi')['phone_bar'];
    expect(array_column($bar['bar'], 'key'))->toBe(['phone', 'zalo'])
        ->and($bar['cta'])->toBe(['href' => '/lien-he', 'label' => 'Yêu cầu báo giá']);

    // another language falls back to the label that was given; no cell when the link is unsafe
    expect(FloatingContact::for($raw, 'en')['phone_bar']['cta']['label'])->toBe('Yêu cầu báo giá');
    $raw['phone_bar']['cta']['url'] = 'javascript:alert(1)';
    $noCta = FloatingContact::for($raw, 'vi')['phone_bar'];
    expect($noCta['cta'])->toBeNull()
        ->and(array_column($noCta['bar'], 'key'))->toBe(['phone', 'zalo', 'sms']);
});

it('has no phone bar unless switched on, and never on the bar theme', function (): void {
    $channels = [['key' => 'phone', 'on' => true, 'value' => '0912345678']];

    expect(FloatingContact::for(['enabled' => true, 'channels' => $channels], 'vi')['phone_bar'])->toBeNull()
        ->and(FloatingContact::for(['enabled' => true, 'channels' => $channels, 'phone_bar' => ['enabled' => false]], 'vi')['phone_bar'])->toBeNull()
        ->and(FloatingContact::for(['enabled' => true, 'theme' => 'horizontal', 'channels' => $channels, 'phone_bar' => ['enabled' => true]], 'vi')['phone_bar'])->toBeNull();
});

it('marks a channel switched on but not filled in as an unfinished slot in the admin preview only', function (): void {
    $raw = ['enabled' => true, 'theme' => 'horizontal', 'channels' => [
        ['key' => 'phone', 'on' => true, 'value' => '0912345678'],
        ['key' => 'messenger', 'on' => true, 'value' => ''],
        ['key' => 'zalo', 'on' => true, 'value' => ''],
        ['key' => 'sms', 'on' => true, 'value' => 'not a number'],
        ['key' => 'email', 'on' => false, 'value' => ''],
        ['key' => 'whatsapp', 'on' => true, 'value' => ''],
        ['key' => 'telegram', 'on' => true, 'value' => ''],
        ['key' => 'viber', 'on' => true, 'value' => ''],
    ]];
    $pending = static fn (array $list): array => array_column(array_filter($list, static fn (array $b): bool => $b['pending'] ?? false), 'key');

    // The site: only what passes, never a slot.
    $site = FloatingContact::for($raw, 'vi');
    expect(array_column($site['buttons'], 'key'))->toBe(['phone'])
        ->and($pending($site['buttons']))->toBe([])
        ->and($site['buttons'][0])->not->toHaveKey('pending');

    // The preview: every switched-on channel at its place, the unfinished ones marked; the bar
    // holds all of them.
    $preview = FloatingContact::preview($raw, 'vi');
    expect(array_column($preview['buttons'], 'key'))->toBe(['phone', 'messenger', 'zalo', 'sms', 'whatsapp', 'telegram', 'viber'])
        ->and($pending($preview['buttons']))->toBe(['messenger', 'zalo', 'sms', 'whatsapp', 'telegram', 'viber'])
        ->and(array_column($preview['bar'], 'key'))->toBe(['phone', 'messenger', 'zalo', 'sms', 'whatsapp', 'telegram', 'viber'])
        ->and(collect($preview['bar'])->firstWhere('key', 'zalo')['href'])->toBe('');

    // Nothing filled in yet: the site shows nothing, the preview still shows where the buttons go.
    $empty = ['enabled' => true, 'theme' => 'vertical', 'channels' => [['key' => 'sms', 'on' => true, 'value' => '']]];
    expect(FloatingContact::for($empty, 'vi'))->toBeNull()
        ->and(array_column(FloatingContact::preview($empty, 'vi')['buttons'], 'key'))->toBe(['sms']);
});

it('keeps every slot at its place in the bar preview and the finished cells exactly the site\'s bar', function (array $channels, ?string $shop, array $bar): void {
    $raw = ['enabled' => true, 'theme' => 'horizontal', 'buy' => ['enabled' => true, 'color' => '#0ab39c'], 'channels' => $channels];

    expect(array_column(FloatingContact::preview($raw, 'vi', $shop)['bar'], 'key'))->toBe($bar)
        ->and(array_column(array_values(array_filter(FloatingContact::preview($raw, 'vi', $shop)['bar'], fn (array $b): bool => ! isset($b['pending']))), 'key'))
        ->toBe(array_column(FloatingContact::for($raw, 'vi', $shop)['bar'], 'key'));
})->with([
    'five finished + one slot' => [[
        ['key' => 'phone', 'on' => true, 'value' => '0912345678'],
        ['key' => 'zalo', 'on' => true, 'value' => ''],
        ['key' => 'sms', 'on' => true, 'value' => '0912345678'],
        ['key' => 'whatsapp', 'on' => true, 'value' => '0912345678'],
        ['key' => 'telegram', 'on' => true, 'value' => 'trangmau'],
        ['key' => 'viber', 'on' => true, 'value' => '0912345678'],
    ], null, ['phone', 'zalo', 'sms', 'whatsapp', 'telegram', 'viber']],
    'a slot in the middle keeps the setting order' => [[
        ['key' => 'phone', 'on' => true, 'value' => '0912345678'],
        ['key' => 'messenger', 'on' => true, 'value' => ''],
        ['key' => 'zalo', 'on' => true, 'value' => ''],
        ['key' => 'sms', 'on' => true, 'value' => '0912345678'],
    ], null, ['phone', 'messenger', 'zalo', 'sms']],
]);

it('keeps every number valid before cleaning to the same string, and refuses what was refused', function (string $type, string $value, ?string $clean): void {
    expect(FloatingContact::clean($type, $value))->toBe($clean);
})->with([
    'mobile spaced' => ['phone', '0912 345 678', '0912345678'],
    'mobile +84' => ['phone', '+84 912 345 678', '+84912345678'],
    'hotline 1900' => ['phone', '1900 1234', '19001234'],
    'hotline 1800' => ['phone', '1800 123456', '1800123456'],
    'landline' => ['phone', '024 3123 4567', '02431234567'],
    'sms mobile' => ['sms', '0912 345 678', '0912345678'],
    'zalo stays Vietnamese mobile' => ['zalo', '+81 3-1234-5678', null],
    'javascript' => ['phone', 'javascript:alert(1)', null],
    'letters' => ['phone', 'abc', null],
    'country code 0' => ['phone', '+0 123', null],
    'too short' => ['phone', '12345', null],
    'sms javascript' => ['sms', 'javascript:alert(1)', null],
    'sms country code 0' => ['sms', '+0 123', null],
]);

it('accepts a number of another country for the call and SMS buttons and links it with tel: and sms:', function (string $value, string $clean): void {
    expect(FloatingContact::clean('phone', $value))->toBe($clean)
        ->and(FloatingContact::href('phone', $clean))->toBe('tel:'.$clean)
        ->and(FloatingContact::clean('sms', $value))->toBe($clean)
        ->and(FloatingContact::href('sms', $clean))->toBe('sms:'.$clean);
})->with([
    'Japan' => ['+81 3-1234-5678', '+81312345678'],
    'United Kingdom' => ['+44 20 7946 0958', '+442079460958'],
    'United States' => ['+1 (415) 555-0100', '+14155550100'],
]);

it('reads the layout of a stored setting, from its own field or from the theme and phone bar of an older save', function (mixed $raw, string $layout): void {
    expect(FloatingContact::layout($raw))->toBe($layout);
})->with([
    'never saved' => [null, 'vertical'],
    'not an array' => ['x', 'vertical'],
    'own field' => [['layout' => 'horizontal', 'theme' => 'vertical'], 'horizontal'],
    'own field wins over a phone bar' => [['layout' => 'vertical', 'phone_bar' => ['enabled' => true]], 'vertical'],
    'bad own field falls back to the theme' => [['layout' => 'grid', 'theme' => 'horizontal'], 'combo'],
    'older horizontal' => [['theme' => 'horizontal'], 'combo'],
    'older vertical with the phone bar on' => [['theme' => 'vertical', 'phone_bar' => ['enabled' => true]], 'combo'],
    'older vertical with the phone bar off' => [['theme' => 'vertical', 'phone_bar' => ['enabled' => false]], 'vertical'],
    'older vertical alone' => [['theme' => 'vertical'], 'vertical'],
    'theme missing, phone bar on' => [['phone_bar' => ['enabled' => true]], 'combo'],
    'theme invalid, no phone bar' => [['theme' => 'diagonal'], 'vertical'],
    'empty array' => [[], 'vertical'],
]);

it('gives older code the theme word a layout stands for', function (): void {
    expect(FloatingContact::legacyTheme('combo'))->toBe('horizontal')
        ->and(FloatingContact::legacyTheme('vertical'))->toBe('vertical')
        ->and(FloatingContact::legacyTheme('horizontal'))->toBe('horizontal');
});

it('reads the fold, bar tone and click counting with their defaults', function (): void {
    expect(FloatingContact::dial(null))->toBeTrue()
        ->and(FloatingContact::dial([]))->toBeTrue()
        ->and(FloatingContact::dial(['dial' => 0]))->toBeTrue()
        ->and(FloatingContact::dial(['dial' => false]))->toBeFalse()
        ->and(FloatingContact::track(null))->toBeTrue()
        ->and(FloatingContact::track(['track' => 'no']))->toBeTrue()
        ->and(FloatingContact::track(['track' => false]))->toBeFalse()
        ->and(FloatingContact::barTone(null))->toBe('auto')
        ->and(FloatingContact::barTone(['bar_tone' => 'dark']))->toBe('dark')
        ->and(FloatingContact::barTone(['bar_tone' => 'light']))->toBe('light')
        ->and(FloatingContact::barTone(['bar_tone' => 'purple']))->toBe('auto');
});

it('chooses the bottom bar cells, the sheet and the "Thêm" cell', function (array $ready, bool $buy, array $bar, array $sheet, bool $more): void {
    expect(FloatingContact::barSlots($ready, $buy))->toBe(['bar' => $bar, 'sheet' => $sheet, 'more' => $more]);
})->with([
    'nothing ready' => [[], false, [], [], false],
    'three channels, e-mail first, no shop' => [['email', 'zalo', 'phone'], false, ['email', 'zalo', 'phone'], [], false],
    'three channels, e-mail first, with shop' => [['email', 'zalo', 'phone'], true, ['email', 'zalo', 'phone'], [], false],
    'Messenger and e-mail take cells like any channel' => [['phone', 'zalo', 'messenger', 'email'], false, ['phone', 'zalo', 'messenger', 'email'], [], false],
    'five channels like An Vinh, Messenger and e-mail included' => [['zalo', 'sms', 'phone', 'messenger', 'email'], false, ['zalo', 'sms', 'phone', 'messenger', 'email'], [], false],
    'the same five with shop: one place fewer' => [['zalo', 'sms', 'phone', 'messenger', 'email'], true, ['zalo', 'sms', 'phone'], ['messenger', 'email'], true],
    'six channels with shop' => [['phone', 'zalo', 'sms', 'whatsapp', 'viber', 'telegram'], true, ['phone', 'zalo', 'sms'], ['whatsapp', 'viber', 'telegram'], true],
    'six channels, e-mail last: one too many' => [['phone', 'zalo', 'sms', 'whatsapp', 'viber', 'email'], false, ['phone', 'zalo', 'sms', 'whatsapp'], ['viber', 'email'], true],
    'e-mail first of six keeps its saved place' => [['email', 'phone', 'zalo', 'sms', 'whatsapp', 'viber'], false, ['email', 'phone', 'zalo', 'sms'], ['whatsapp', 'viber'], true],
    'four channels with shop' => [['phone', 'zalo', 'sms', 'whatsapp'], true, ['phone', 'zalo', 'sms', 'whatsapp'], [], false],
    'five channels, no shop' => [['phone', 'zalo', 'sms', 'whatsapp', 'viber'], false, ['phone', 'zalo', 'sms', 'whatsapp', 'viber'], [], false],
]);

it('reads "Mua hàng" only where older code showed it: the bar theme stored, a layout with the bar, its switch on', function (array $raw, bool $wants): void {
    expect(FloatingContact::wantsShop($raw + ['enabled' => true, 'buy' => ['enabled' => true]]))->toBe($wants);
})->with([
    'the bar theme' => [['theme' => 'horizontal'], true],
    'the bar theme, combo layout' => [['theme' => 'horizontal', 'layout' => 'combo'], true],
    'round buttons with the phone bar (combo)' => [['theme' => 'vertical', 'phone_bar' => ['enabled' => true]], false],
    'theme missing, phone bar on' => [['phone_bar' => ['enabled' => true]], false],
    'the bar theme, vertical layout' => [['theme' => 'horizontal', 'layout' => 'vertical'], false],
    'plain round buttons' => [['theme' => 'vertical'], false],
]);

it('adds the older phone bar’s own cell last only while the list has room, never past the most channels a site keeps', function (int $own, bool $cta): void {
    $channels = [];
    for ($i = 1; $i <= $own; $i++) {
        $channels[] = ['key' => 'c'.$i, 'on' => true, 'value' => '/trang-'.$i, 'name' => 'Trang '.$i];
    }
    $raw = ['enabled' => true, 'theme' => 'vertical', 'channels' => $channels,
        'phone_bar' => ['enabled' => true, 'cta' => ['label' => ['vi' => 'Yêu cầu báo giá'], 'url' => '/lien-he']]];

    $keys = array_column(FloatingContact::widget($raw, 'vi')['buttons'], 'key');

    expect(count($keys))->toBeLessThanOrEqual(FloatingContact::MAX_CHANNELS)
        ->and(end($keys) === 'cta')->toBe($cta)
        ->and(count($keys))->toBe(min($own + 1, FloatingContact::MAX_CHANNELS));
})->with([
    'room left' => [FloatingContact::MAX_CHANNELS - 1, true],
    'list full' => [FloatingContact::MAX_CHANNELS, false],
]);

it('folds the round buttons of a phone into one button only on the vertical layout with the switch on and enough channels', function (): void {
    expect(FloatingContact::dials('vertical', true, FloatingContact::DIAL_FROM))->toBeTrue()
        ->and(FloatingContact::dials('vertical', true, FloatingContact::DIAL_FROM - 1))->toBeFalse()
        ->and(FloatingContact::dials('vertical', false, 9))->toBeFalse()
        ->and(FloatingContact::dials('combo', true, 9))->toBeFalse()
        ->and(FloatingContact::dials('horizontal', true, 9))->toBeFalse();
});

it('checks the newer fields of a setting written from outside the form, with a plain message for a wrong one', function (array $value, array $errors): void {
    expect(FloatingContactInput::errors($value + ['channels' => []], ['vi']))->toBe($errors);
})->with([
    'all valid' => [['layout' => 'horizontal', 'dial' => false, 'bar_tone' => 'dark', 'track' => true], []],
    'older theme only' => [['theme' => 'horizontal'], []],
    'layout and theme together' => [['layout' => 'vertical', 'theme' => 'horizontal'], []],
    'unknown layout' => [['layout' => 'grid'], ["'layout' must be one of combo, vertical, horizontal."]],
    'unknown tone' => [['bar_tone' => 'purple'], ["'bar_tone' must be one of auto, light, dark."]],
    'dial not a bool' => [['dial' => 'yes'], ["'dial' must be true or false."]],
    'track not a bool' => [['track' => 1], ["'track' must be true or false."]],
]);

it('stores the newer fields after the existing ones, and writes the older theme word that matches a given layout', function (): void {
    $stored = FloatingContactInput::stored(['enabled' => true, 'theme' => 'vertical', 'layout' => 'horizontal', 'dial' => false, 'bar_tone' => 'light', 'track' => false], ['vi']);

    expect($stored)->toMatchArray(['theme' => 'horizontal', 'layout' => 'horizontal', 'dial' => false, 'bar_tone' => 'light', 'track' => false])
        ->and(array_slice(array_keys($stored), 0, 7))->toBe(['enabled', 'theme', 'position', 'offset_x', 'offset_y', 'layout', 'dial']);

    $older = FloatingContactInput::stored(['enabled' => true, 'theme' => 'horizontal'], ['vi']);
    expect($older)->toMatchArray(['theme' => 'horizontal', 'layout' => 'combo', 'dial' => true, 'bar_tone' => 'auto', 'track' => true])
        ->and(FloatingContactInput::stored([], ['vi'])['theme'])->toBe('vertical');
});

it('keeps the round buttons of a site with the phone bar when its setting is stored again, layout given or not', function (): void {
    $bar = ['enabled' => true, 'cta' => ['label' => ['vi' => 'Yêu cầu báo giá'], 'url' => '/lien-he']];

    $again = FloatingContactInput::stored(['enabled' => true, 'theme' => 'vertical', 'phone_bar' => $bar], ['vi']);
    $withLayout = FloatingContactInput::stored(['enabled' => true, 'theme' => 'vertical', 'layout' => 'combo', 'phone_bar' => $bar], ['vi']);
    $noTheme = FloatingContactInput::stored(['enabled' => true, 'phone_bar' => $bar], ['vi']);

    expect($again)->toMatchArray(['theme' => 'vertical', 'layout' => 'combo'])
        ->and($again['phone_bar']['enabled'])->toBeTrue()
        ->and($withLayout)->toMatchArray(['theme' => 'vertical', 'layout' => 'combo'])
        ->and($noTheme)->toMatchArray(['theme' => 'vertical', 'layout' => 'combo']);
});

it('gives a channel its own picture only when the page resolved the one it names, everywhere it is drawn', function (): void {
    $pic = ['src' => 'https://files.test/s/library/goi-abc.png', 'w' => 64, 'h' => 64];
    $out = FloatingContact::widget(['enabled' => true, 'layout' => 'combo', 'channels' => [
        ['key' => 'phone', 'on' => true, 'value' => '0912345678', 'img' => '01JC00000000000000000000AA'],
        ['key' => 'zalo', 'on' => true, 'value' => '0912345678', 'img' => '01JC00000000000000000000ZZ'],
        ['key' => 'email', 'on' => true, 'value' => 'lienhe@a.test'],
    ]], 'vi', images: ['01JC00000000000000000000AA' => $pic]);

    $byKey = static fn (array $items): array => array_column($items, 'img', 'key');
    // The call's picture is resolved; Zalo names one the page did not find (removed, another site's):
    // its glyph stays. A channel with no picture has none.
    expect($byKey($out['buttons']))->toBe(['phone' => $pic, 'zalo' => null, 'email' => null])
        ->and($byKey($out['bar'])['phone'])->toBe($pic)
        ->and(FloatingContact::widget(['enabled' => true, 'channels' => [
            ['key' => 'phone', 'on' => true, 'value' => '0912345678', 'img' => ['x']],
        ]], 'vi', images: ['x' => $pic])['buttons'][0]['img'])->toBeNull();
});

it('reads the raised call as on unless the setting says false', function (): void {
    expect(FloatingContact::raiseCall(null))->toBeTrue()
        ->and(FloatingContact::raiseCall([]))->toBeTrue()
        ->and(FloatingContact::raiseCall(['bar_raise_call' => 0]))->toBeTrue()
        ->and(FloatingContact::raiseCall(['bar_raise_call' => true]))->toBeTrue()
        ->and(FloatingContact::raiseCall(['bar_raise_call' => false]))->toBeFalse();
});

it('gives the raised call a place before the other quick channels, keeping the saved order on the bar', function (): void {
    // Without it the fourth quick channel is the one that waits in the sheet; with it the call is picked first.
    $ready = ['zalo', 'sms', 'whatsapp', 'telegram', 'phone', 'viber'];

    expect(FloatingContact::barSlots($ready, false)['bar'])->toBe(['zalo', 'sms', 'whatsapp', 'telegram'])
        ->and(FloatingContact::barSlots($ready, false, true))->toBe(['bar' => ['zalo', 'sms', 'whatsapp', 'phone'], 'sheet' => ['telegram', 'viber'], 'more' => true])
        ->and(FloatingContact::barSlots($ready, true, true))->toBe(['bar' => ['zalo', 'sms', 'phone'], 'sheet' => ['whatsapp', 'telegram', 'viber'], 'more' => true]);
});

/**
 * A bar's cells left to right at one width (5 = from 22.5rem, 4 = from 18rem, 3 = below), among the cells
 * shown there, as the class sheet orders them; the raised call is written in capitals.
 *
 * @param  list<string>  $keys
 * @return list<string>
 */
function barAt(array $keys, bool $more, bool $buy, int $band, bool $raise = true): array
{
    $cells = FloatingContact::barCells($keys, $more, $buy, $raise);
    $lift = in_array($band, FloatingContact::barLift($keys, $more, $buy, $raise), true);
    $count = count($keys) + ($more ? 1 : 0) + ($buy ? 1 : 0);
    $shown = [];
    foreach ($cells as $i => $c) {
        // The theme's place classes: r4/r5 go below 18rem/22.5rem, the spare "Thêm" (m4/m5) shows only there.
        $rank = $c['kind'] === 'channel' ? min($c['place'] + 2 + ($buy ? 1 : 0), $count) : 0;
        $on = match (true) {
            $c['kind'] === 'spare' => $band < $count,
            $c['kind'] === 'channel' => $rank <= $band,
            default => true,
        };
        if ($on) {
            $name = $c['kind'] === 'channel' ? $keys[$c['at']] : $c['kind'];
            $shown[] = [$band === 5 ? 0 : $c['o'.$band], $c['up'] && $lift ? strtoupper($name) : $name, $i];
        }
    }
    usort($shown, static fn (array $a, array $b): int => [$a[0], $a[2]] <=> [$b[0], $b[2]]);

    return array_column($shown, 1);
}

it('raises the call in the middle of an odd number of cells, the others in saved order around it', function (array $keys, bool $more, bool $buy, array $wide): void {
    expect(barAt($keys, $more, $buy, 5))->toBe($wide);
})->with([
    'one cell' => [['phone'], false, false, ['PHONE']],
    'three cells: 2·1·3' => [['phone', 'zalo', 'sms'], false, false, ['zalo', 'PHONE', 'sms']],
    'five cells: 2·3·1·4·5' => [['phone', 'zalo', 'sms', 'whatsapp', 'telegram'], false, false, ['zalo', 'sms', 'PHONE', 'whatsapp', 'telegram']],
    'five like An Vinh, the call saved third' => [['zalo', 'sms', 'phone', 'messenger', 'email'], false, false, ['zalo', 'sms', 'PHONE', 'messenger', 'email']],
    'five, the call saved last' => [['zalo', 'sms', 'whatsapp', 'telegram', 'phone'], false, false, ['zalo', 'sms', 'PHONE', 'whatsapp', 'telegram']],
    '“Thêm” and “Mua hàng” count as cells' => [['phone', 'zalo', 'sms'], true, true, ['zalo', 'sms', 'PHONE', 'more', 'buy']],
    'three channels and “Thêm”, “Thêm” last' => [['zalo', 'phone', 'sms', 'whatsapp'], true, false, ['zalo', 'sms', 'PHONE', 'whatsapp', 'more']],
]);

it('keeps the saved order and a plain call for an even number of cells, the switch on or not', function (array $keys, bool $more, bool $buy, array $wide): void {
    expect(barAt($keys, $more, $buy, 5))->toBe($wide)
        ->and(barAt($keys, $more, $buy, 5, false))->toBe($wide)
        ->and(FloatingContact::barLift($keys, $more, $buy, true))->not->toContain(5);
})->with([
    'two cells, the call first' => [['phone', 'zalo'], false, false, ['phone', 'zalo']],
    'four cells, the call first' => [['phone', 'zalo', 'sms', 'whatsapp'], false, false, ['phone', 'zalo', 'sms', 'whatsapp']],
    'four cells, the call saved last' => [['zalo', 'sms', 'whatsapp', 'phone'], false, false, ['zalo', 'sms', 'whatsapp', 'phone']],
    'three channels and “Mua hàng”' => [['zalo', 'phone', 'sms'], false, true, ['zalo', 'phone', 'sms', 'buy']],
]);

it('applies the rule to the cells each width shows: five, four and three cells', function (array $keys, bool $more, bool $buy, array $five, array $four, array $three, array $lift): void {
    expect(barAt($keys, $more, $buy, 5))->toBe($five)
        ->and(barAt($keys, $more, $buy, 4))->toBe($four)
        ->and(barAt($keys, $more, $buy, 3))->toBe($three)
        ->and(FloatingContact::barLift($keys, $more, $buy, true))->toBe($lift);
})->with([
    // An Vinh: five channels; four cells hold the call and two more with the spare "Thêm", three cells one.
    'five channels like An Vinh' => [['zalo', 'sms', 'phone', 'messenger', 'email'], false, false,
        ['zalo', 'sms', 'PHONE', 'messenger', 'email'], ['zalo', 'sms', 'phone', 'spare'], ['zalo', 'PHONE', 'spare'], [5, 3]],
    'five channels, the call first' => [['phone', 'zalo', 'sms', 'whatsapp', 'telegram'], false, false,
        ['zalo', 'sms', 'PHONE', 'whatsapp', 'telegram'], ['phone', 'zalo', 'sms', 'spare'], ['zalo', 'PHONE', 'spare'], [5, 3]],
    'four channels' => [['zalo', 'sms', 'phone', 'whatsapp'], false, false,
        ['zalo', 'sms', 'phone', 'whatsapp'], ['zalo', 'sms', 'phone', 'whatsapp'], ['zalo', 'PHONE', 'spare'], [3]],
    'three channels, “Thêm” and “Mua hàng”' => [['zalo', 'phone', 'sms'], true, true,
        ['zalo', 'sms', 'PHONE', 'more', 'buy'], ['zalo', 'phone', 'more', 'buy'], ['more', 'PHONE', 'buy'], [5, 3]],
    'three channels' => [['phone', 'zalo', 'sms'], false, false,
        ['zalo', 'PHONE', 'sms'], ['zalo', 'PHONE', 'sms'], ['zalo', 'PHONE', 'sms'], [5, 4, 3]],
    'two channels' => [['phone', 'zalo'], false, false, ['phone', 'zalo'], ['phone', 'zalo'], ['phone', 'zalo'], []],
]);

it('raises nothing and keeps the saved order at every width with the switch off', function (): void {
    $keys = ['zalo', 'sms', 'phone', 'messenger', 'email'];

    expect(FloatingContact::barLift($keys, false, false, false))->toBe([])
        ->and(array_column(FloatingContact::barCells($keys, false, false, false), 'up'))->not->toContain(true)
        ->and(barAt($keys, false, false, 5, false))->toBe($keys)
        ->and(barAt($keys, false, false, 4, false))->toBe(['zalo', 'sms', 'phone', 'spare'])
        ->and(barAt($keys, false, false, 3, false))->toBe(['zalo', 'sms', 'spare']);
});

it('gives a bar without the raised call no narrow orders', function (): void {
    $cells = FloatingContact::barCells(['zalo', 'phone', 'sms'], true, true, false);

    expect(array_unique(array_merge(array_column($cells, 'o4'), array_column($cells, 'o3'))))->toBe([0]);
});

it('ranks the channels for a narrow phone with the call first and never lets it go', function (): void {
    $cells = FloatingContact::barCells(['zalo', 'sms', 'phone', 'whatsapp'], false, false, true);
    $places = [];
    foreach ($cells as $c) {
        if ($c['at'] !== null) {
            $places[$c['at']] = $c['place'];
        }
    }
    // Saved order zalo, sms, phone, whatsapp → call 0, then zalo 1, sms 2, whatsapp 3.
    expect($places)->toBe([0 => 1, 1 => 2, 2 => 0, 3 => 3])
        ->and(array_column(FloatingContact::barCells(['zalo', 'sms', 'phone', 'whatsapp'], false, false, false), 'place'))->toBe([0, 1, 2, 3, -1]);
});

it('adds the built-in channels a list lacks only while the list has room', function (): void {
    $custom = static fn (int $n): array => array_map(static fn (int $i): string => 'c'.$i, range(1, $n));

    expect(FloatingContact::coreToAdd([]))->toBe(FloatingContact::CORE)
        ->and(FloatingContact::coreToAdd(['phone', 'zalo', 'messenger', 'email', 'sms']))->toBe(['maps'])
        ->and(FloatingContact::coreToAdd(['maps', 'phone', 'zalo', 'messenger', 'email', 'sms']))->toBe([])
        ->and(FloatingContact::coreToAdd([...FloatingContact::CORE, ...$custom(2)]))->toBe([])
        ->and(FloatingContact::coreToAdd([...array_slice(FloatingContact::CORE, 0, 5), ...$custom(FloatingContact::MAX_CHANNELS - 5)]))->toBe([])
        ->and(FloatingContact::coreToAdd([...array_slice(FloatingContact::CORE, 0, 5), ...$custom(FloatingContact::MAX_CHANNELS - 6)]))->toBe(['maps']);
});

it('lists directions as a built-in channel that is not a preset, as a map pin, with http links only', function (): void {
    expect(FloatingContact::CORE)->toContain('maps')
        ->and(FloatingContact::PRESETS)->not->toContain('maps')
        ->and(FloatingContact::CHANNELS['maps']['icon'])->toBe('ri-map-pin-fill')
        ->and(strtolower(FloatingContact::CHANNELS['maps']['color']))->toBe('#ea4335')
        ->and(FloatingContact::clean('url', 'https://maps.app.goo.gl/abc'))->toBe('https://maps.app.goo.gl/abc')
        ->and(FloatingContact::clean('url', 'javascript:alert(1)'))->toBeNull()
        ->and(FloatingContact::clean('url', 'geo:21.0,105.8'))->toBeNull();
});

it('gives the call number for a place outside the group, also while the group is switched off', function (mixed $raw, ?array $expected): void {
    expect(FloatingContact::callNumber($raw))->toBe($expected);
})->with([
    'the group is off' => [['enabled' => false, 'channels' => [['key' => 'zalo', 'on' => true, 'value' => '0911'], ['key' => 'phone', 'on' => true, 'value' => '0912 345 678']]], ['href' => 'tel:0912345678', 'text' => '0912 345 678']],
    'the call channel is off' => [['channels' => [['key' => 'phone', 'on' => false, 'value' => '0912345678']]], null],
    'not a number' => [['channels' => [['key' => 'phone', 'on' => true, 'value' => 'javascript:alert(1)']]], null],
    'no channels' => [['enabled' => true], null],
    'never saved' => [null, null],
    'broken channels' => [['channels' => ['phone', ['key' => 'phone', 'on' => true, 'value' => ['0912345678']]]], null],
]);
