<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

/**
 * Finds the page-builder codes an old WordPress page still holds (`[et_pb_section …]`, `[vc_row]`,
 * `[row]`, `[contact-form-7 id="5"]`): text only the old website could turn into a layout, which visitors
 * here would read as it is. A code is a word in square brackets that belongs to a known builder, or any
 * word that carries a setting (`name="…"`) or is closed later (`[box]…[/box]`). A plain bracketed text
 * («[1]», «[Hà Nội]», «[ghi chú]») is not one.
 */
final class BuilderShortcodes
{
    /** Divi, WPBakery, Elementor, Flatsome, Avada, Enfold, Beaver Builder, Oxygen, Brizy, Bricks, SiteOrigin. */
    private const string BUILDERS = '/\A(?:et_pb_|et_|vc_|wpb_|elementor|ux_|fusion_|av_|fl_builder|oxy|ct_|brizy|bricks|siteorigin_)/i';

    /**
     * Flatsome's layout codes, which it also writes with nothing else in the brackets. Straight after a
     * letter (`$row[col]` in a code sample) an opening one is text.
     */
    private const array LAYOUT = ['row', 'row_inner', 'col', 'col_inner', 'section', 'section_inner', 'tabgroup', 'text_box'];

    private const string CODE = '~([A-Za-z0-9_]?)\[(/?)([A-Za-z][A-Za-z0-9_-]{1,60})(?=[\s\]/])([^\[\]]*)\]~';

    private const string SETTING = '/[A-Za-z0-9_-]\s*=\s*(?:["\'”″]|&(?:quot|\#0?3[49]|\#822[01]|\#8243|rdquo|ldquo);)/u';

    /** @return list<string> the codes found, each once, as `[name]`, in the order they stand */
    public static function in(string ...$texts): array
    {
        $found = [];
        foreach ($texts as $text) {
            preg_match_all(self::CODE, $text, $codes, PREG_SET_ORDER);
            $opened = [];
            foreach ($codes as [, $before, $closing, $name, $rest]) {
                $known = preg_match(self::BUILDERS, $name) === 1
                    || (in_array($name, self::LAYOUT, true) && ($before === '' || $closing !== ''));
                if ($known || ($closing === '' && preg_match(self::SETTING, $rest) === 1) || ($closing !== '' && isset($opened[$name]))) {
                    $found['['.$name.']'] = true;
                }
                if ($closing === '') {
                    $opened[$name] = true;
                }
            }
        }

        return array_keys($found);
    }
}
