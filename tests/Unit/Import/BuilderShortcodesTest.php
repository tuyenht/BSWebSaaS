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
    'only the closing half is left' => ['Chào[/et_pb_text]', ['[et_pb_text]']],
]);

it('takes a plain text in brackets as text', function (string $text): void {
    expect(BuilderShortcodes::in($text))->toBe([]);
})->with([
    'a footnote' => ['Theo tài liệu [1], [2a]'], 'a place' => ['Kho [Hà Nội]'], 'a note' => ['[ghi chú] giao sau 3 ngày'],
    'a word' => ['Bấm [OK] rồi [Enter]'], 'a sum' => ['[a = b + 1]'], 'empty' => ['[] [ ]'], 'a code sample' => ['<code>$row[col]</code> x[0]'],
]);

it('looks through every text given and names each code once', function (): void {
    expect(BuilderShortcodes::in('[row]', '<p>[row][vc_column]</p>'))->toBe(['[row]', '[vc_column]']);
});
