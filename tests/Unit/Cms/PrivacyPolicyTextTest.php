<?php

/*
 * The privacy page a new website starts from: what it says about cookies has to stay true on a website
 * that measures its visits or shows ads (admin screen «Tích hợp & Theo dõi»), and on one that does not.
 */

it('promises no website without tracking tools, and names the place to choose cookies as the page does', function (string $file): void {
    $root = dirname(__DIR__, 3);
    $text = (string) file_get_contents($root.'/database/'.$file);
    $words = json_decode((string) file_get_contents($root.'/lang/vi.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($text)->not->toMatch('/không (dùng|sử dụng) (cookie quảng cáo|công cụ (theo dõi|đo lường|phân tích))/iu')
        ->toContain('Website có thể dùng công cụ đếm lượt xem và công cụ quảng cáo của bên khác')
        ->toContain('mục «'.$words['storefront.cookie.settings'].'»');
})->with([
    'the page templates' => 'page-templates/templates.json',
    'the An Vinh pack' => 'content-packs/an-vinh/pages.json',
]);
