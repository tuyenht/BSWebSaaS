<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Storefront\Tracking\Consent\ConsentNotices;

/**
 * The words of the cookie notice block («Thông báo cookie») of one language, by part (FIELDS), and the
 * one rule that stands a member's typed words on newer published ones (rebase()). Per part there are
 * two things: the words typed, and their base, the published words they stand on. A part is changed
 * exactly when the member's own words of it (own()) differ from its base.
 */
final class ConsentNoticeWords
{
    /** The parts the block edits, with the most characters each may hold (the bar's layout). */
    public const array FIELDS = ['title' => 60, 'body' => 280, 'options' => 20, 'reject' => 20, 'accept' => 20];

    /** $value without the spaces around it, of any script or keyboard (no-break, ideographic… too). */
    public static function trim(string $value): string
    {
        return mb_trim($value);
    }

    /**
     * Exactly the edited parts of $text, as strings ('' for a part not there).
     *
     * @param  array<mixed>  $text
     * @return array<string, string>
     */
    public static function fields(array $text): array
    {
        $out = [];
        foreach (array_keys(self::FIELDS) as $part) {
            $value = $text[$part] ?? '';
            $out[$part] = is_string($value) ? $value : '';
        }

        return $out;
    }

    /**
     * The member's own words of $locale in $text: exactly the edited parts without the spaces around
     * them, '' for a part that is blank or holds the platform's own words for it, today's or earlier ones
     * (ConsentNotices::defaultsEver(): a published snapshot holds the defaults of its day for a part left
     * blank). A website that typed exactly an earlier default is read as blank too.
     *
     * @param  array<mixed>  $text
     * @return array<string, string>
     */
    public static function own(string $locale, array $text): array
    {
        $defaults = ConsentNotices::defaultsEver($locale);
        $own = self::fields($text);
        foreach ($own as $part => $value) {
            $value = self::trim($value);
            $own[$part] = in_array($value, $defaults[$part] ?? [], true) ? '' : $value;
        }

        return $own;
    }

    /**
     * The words the website still shows for parts it left blank that are no longer the platform's
     * default: what the newest published $text of $locale holds where that is an earlier default.
     *
     * @param  array<mixed>  $text
     * @return array<string, string> by part
     */
    public static function outdated(string $locale, array $text): array
    {
        $today = ConsentNotices::defaultText($locale);
        $ever = ConsentNotices::defaultsEver($locale);
        $old = [];
        foreach (self::fields($text) as $part => $value) {
            if ($value !== ($today[$part] ?? '') && in_array($value, $ever[$part] ?? [], true)) {
                $old[$part] = $value;
            }
        }

        return $old;
    }

    /**
     * Stands the words $typed over $base on $newest, the newest published words. Part by part:
     *  - not changed by the member: the newest words, typed and base;
     *  - changed, nothing published since: kept as they are;
     *  - changed, and the newest words are the same: no longer changed, the newest words;
     *  - changed, and published differently since: a clash. The typed words and their old base stay, so
     *    the part still counts as changed over words that are gone; the caller tells the member.
     *
     * @param  array<mixed>  $typed  the words in the form
     * @param  array<string, string>  $base  in own()'s shape
     * @param  array<string, string>  $newest  in own()'s shape
     * @return array{text: array<string, string>, base: array<string, string>, clash: list<string>}
     */
    public static function rebase(string $locale, array $typed, array $base, array $newest): array
    {
        $text = self::fields($typed);
        $own = self::own($locale, $text);
        $base = self::fields($base);
        $newest = self::fields($newest);
        $clash = [];
        foreach (array_keys(self::FIELDS) as $part) {
            if ($own[$part] === $base[$part] || $own[$part] === $newest[$part]) {
                $text[$part] = $newest[$part];
                $base[$part] = $newest[$part];
            } elseif ($newest[$part] !== $base[$part]) {
                $clash[] = $part;
            }
        }

        return ['text' => $text, 'base' => $base, 'clash' => $clash];
    }
}
