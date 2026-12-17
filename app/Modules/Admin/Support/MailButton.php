<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

/**
 * The one look of a mail's main button, shared by the frame (vendor/mail/html/brand-button) and a
 * «Mẫu thư» template's button (Mail\MailTemplateRenderer): white words at 16px bold on a fill they
 * read on at 4.5:1 (MailBrand::buttonFill), 46px tall. Built as a filled table cell with a padded link,
 * plus a VML shape for Outlook on Windows, which ignores a link's padding and rounded corners.
 */
final class MailButton
{
    public const string INK = '#ffffff';

    /** The button's height in px: 22px of line plus 12px above and below (above the 44px touch target). */
    public const int HEIGHT = 46;

    /** The table cell that carries the fill (bgcolor too, for mail programs that drop the style). */
    public static function cellStyle(string $fill): string
    {
        return 'border-radius:4px;background-color:'.$fill.';';
    }

    /** The link itself: the padding makes the whole button the click area. */
    public static function linkStyle(string $fill): string
    {
        return 'display:inline-block;padding:12px 24px;border-radius:4px;background-color:'.$fill.';color:'.self::INK
            .';font-size:16px;font-weight:bold;line-height:22px;text-decoration:none;word-break:normal;';
    }

    /**
     * What Outlook on Windows draws instead (the inside of an `<!--[if mso]>` comment): a rounded VML
     * shape that links as a whole, its width guessed from the words since VML does not size to them.
     */
    public static function vml(string $url, string $label, string $fill): string
    {
        $width = max(120, min(520, (int) ceil(mb_strlen($label) * 9.5) + 48));
        // a "--" inside a comment can end it early in some programs: write the second dash as a character reference
        $safe = static fn (string $value): string => str_replace('--', '-&#45;', e($value));

        return '[if mso]><v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w="urn:schemas-microsoft-com:office:word" href="'.$safe($url).'"'
            .' style="height:'.self::HEIGHT.'px;v-text-anchor:middle;width:'.$width.'px;" arcsize="9%" stroke="f" fillcolor="'.$fill.'">'
            .'<w:anchorlock/><center style="color:'.self::INK.';font-family:Arial,sans-serif;font-size:16px;font-weight:bold;">'.$safe($label).'</center>'
            .'</v:roundrect><![endif]';
    }
}
