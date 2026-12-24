<?php

use App\Modules\Import\Support\BuilderShortcodes;

/*
 * Page-builder codes left in an old page's text, which visitors would read as they are, told apart from
 * ordinary text in square brackets.
 */

it('finds the codes of a page builder', function (string $text, array $codes): void {
    expect(BuilderShortcodes::in($text))->toBe($codes);
})->with([
    'Divi' => ['<p>[et_pb_section fb_built="1"][et_pb_row]Chào[/et_pb_row][/et_pb_section]</p>', ['[et_pb_section]', '[et_pb_row]']],
    'WPBakery' => ['[vc_row full_width=&#8221;stretch&#8221;]Chào[/vc_row]', ['[vc_row]']],
    'Elementor' => ['[elementor-template id="12"]', ['[elementor-template]']],
    'Flatsome' => ['[ux_banner height="500px"]', ['[ux_banner]']],
    'Flatsome rows with nothing else in the brackets' => ['[row][col]Chào[/col][/row]', ['[row]', '[col]']],
    'another plugin, by its setting' => ['[contact-form-7 id="5" title="Liên hệ"]', ['[contact-form-7]']],
    'a setting in curly quotes' => ['[gallery ids=”1,2”]', ['[gallery]']],
    'a word closed later' => ['[box]Chào[/box]', ['[box]']],
    'a setting without quotes' => ['[contact-form-7 id=5] [caption width=300 align=alignnone]Ảnh [table id=2 /]', ['[contact-form-7]', '[caption]', '[table]']],
    'a gallery with nothing else in the brackets' => ['<p>[gallery]</p>', ['[gallery]']],
    'shop codes' => ['[products] [woocommerce_cart] [featured_products]', ['[products]', '[woocommerce_cart]', '[featured_products]']],
    'a slider by its name' => ['[rev_slider trang-chu]', ['[rev_slider]']],
    'only the closing half is left' => ['Chào[/et_pb_text]', ['[et_pb_text]']],
]);

it('takes a plain text in brackets as text', function (string $text): void {
    expect(BuilderShortcodes::in($text))->toBe([]);
})->with([
    'a footnote' => ['Theo tài liệu [1], [2a]'], 'a place' => ['Kho [Hà Nội]'], 'a note' => ['[ghi chú] giao sau 3 ngày'],
    'a word' => ['Bấm [OK] rồi [Enter]'], 'a sum' => ['[a = b + 1], [size m = 40], [Cỡ m=40]'], 'a title' => ['[Video] Khai trương, [video] Xưởng mới, [Gallery]'],
    'words after a setting' => ['[xem trang=2 của tài liệu]'], 'empty' => ['[] [ ]'], 'a code sample' => ['<code>$row[col] $list[products] a[href]</code> x[0]'],
]);

it('looks through every text given and names each code once', function (): void {
    expect(BuilderShortcodes::in('[row]', '<p>[row][vc_column]</p>'))->toBe(['[row]', '[vc_column]']);
});
