<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

/**
 * Finds the page-builder codes an old WordPress page still holds (`[et_pb_section …]`, `[vc_row]`,
 * `[row]`, `[contact-form-7 id="5"]`): text only the old website could turn into a layout, which visitors
 * here would read as it is. A code is a word in square brackets that belongs to a known builder or is one
 * of the usual WordPress and shop codes, or any word that carries a setting (`name="…"`, or nothing but
 * settings without quotes: `[caption width=300]`) or is closed later (`[box]…[/box]`). A plain bracketed
 * text («[1]», «[Hà Nội]», «[ghi chú]», «[Video]») is not one.
 */
final class BuilderShortcodes
{
    /** Divi, WPBakery, Elementor, Flatsome, Avada, Enfold, Beaver Builder, Oxygen, Brizy, Bricks, SiteOrigin. */
    private const string BUILDERS = '/\A(?:et_pb_|et_|vc_|wpb_|elementor|ux_|fusion_|av_|fl_builder|oxy|ct_|brizy|bricks|siteorigin_)/i';

    /**
     * Codes also written with nothing else in the brackets, always in small letters: Flatsome's layout, and
     * those of WordPress, WooCommerce and the usual form and slider plugins. Straight after a letter
     * (`$row[col]` in a code sample) an opening one is text. «[video]», «[audio]» and «[embed]» are left
     * out: alone they are ordinary titles, and as codes they carry a setting or are closed.
     */
    private const string BARE = '/\A(?:row|row_inner|col|col_inner|section|section_inner|tabgroup|text_box'
        .'|gallery|playlist|caption|wp_caption|contact-form(?:-7)?|wpforms|gravityforms?|mc4wp_form|ninja_forms?|formidable|fluentform|forminator_\w+|ninja_tables|tablepress'
        .'|rev_slider\w*|layerslider|smartslider3|metaslider|yith_\w+|dokan-\w+'
        .'|woocommerce_\w+|products|product_page|product_categor(?:y|ies)|product_attribute|(?:recent|featured|sale|best_selling|top_rated|related)_products|add_to_cart|add_to_cart_url|shop_messages)\z/';

    private const string CODE = '~([A-Za-z0-9_]?)\[(/?)([A-Za-z][A-Za-z0-9_-]{1,60})(?=[\s\]/])([^\[\]]*)\]~';

    private const string SETTING = '/[A-Za-z0-9_-]\s*=\s*(?:["\'”″]|&(?:quot|\#0?3[49]|\#822[01]|\#8243|rdquo|ldquo);)/u';

    /** Settings without quotes and nothing else (`id=5 title=abc`), of a word in small letters. */
    private const string UNQUOTED = '~\A(?:\s+[a-z][a-z0-9_-]+=[^\s"\'<>]+)+(?:\s*/)?\s*\z~';

    private const string SMALL = '/\A[a-z][a-z0-9_-]+\z/';

    /** @return list<string> the codes found, each once, as `[name]`, in the order they stand */
    public static function in(string ...$texts): array
    {
        $found = [];
        foreach ($texts as $text) {
            preg_match_all(self::CODE, $text, $codes, PREG_SET_ORDER);
            $opened = [];
            foreach ($codes as [, $before, $closing, $name, $rest]) {
                $known = preg_match(self::BUILDERS, $name) === 1
                    || (preg_match(self::BARE, $name) === 1 && ($before === '' || $closing !== ''));
                $set = $closing === '' && (preg_match(self::SETTING, $rest) === 1
                    || ($before === '' && preg_match(self::SMALL, $name) === 1 && preg_match(self::UNQUOTED, $rest) === 1));
                if ($known || $set || ($closing !== '' && isset($opened[$name]))) {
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
