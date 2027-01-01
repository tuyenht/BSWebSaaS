<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Printing;

/**
 * How many of a thing the site has decides how the header and footer rows lay it out: the languages,
 * the phone numbers, the places and the links of a group. A new place or language re-arranges itself
 * with no setting to touch; a look the site picked by hand is kept while the data fits it. Pure
 * arithmetic on counts, worked out on the server, so the page needs no script for it.
 */
final class Arrangement
{
    /** Languages up to this many stand side by side in a header row; more go into an opening list. */
    public const int LANGUAGES_IN_ROW = 3;

    /** A row asked for flags or codes still opens a list past this many languages. */
    public const int LANGUAGES_BY_CHOICE = 5;

    /** Phone numbers a header row shows as they are; with more, the first HEADER_PHONES_KEPT stay and the rest open. */
    public const int HEADER_PHONES = 3;

    public const int HEADER_PHONES_KEPT = 2;

    /** Links of a group in one column; a longer group takes two. */
    public const int LINKS_IN_COLUMN = 6;

    /**
     * The places grid for each screen: how many stand in a row, and how many are shown before
     * «Xem cả N nơi». $narrow = a column beside other columns, where places stand one under another.
     *
     * @return array{phone: array{row: int, shown: int}, tablet: array{row: int, shown: int}, desktop: array{row: int, shown: int}}
     */
    public static function places(int $count, bool $narrow = false): array
    {
        $count = max(0, $count);
        $phone = ['row' => 1, 'shown' => $count > 4 ? 3 : $count];
        if ($narrow) {
            return ['phone' => $phone, 'tablet' => $phone, 'desktop' => $phone];
        }

        return [
            'phone' => $phone,
            'tablet' => $count > 8 ? ['row' => 3, 'shown' => 6] : ['row' => match (true) {
                $count < 3 => max(1, $count),
                in_array($count, [3, 5, 6], true) => 3,
                default => 2,
            }, 'shown' => $count],
            'desktop' => $count > 8 ? ['row' => 4, 'shown' => 8] : ['row' => match (true) {
                $count < 5 => max(1, $count),
                $count < 7 => 3,
                default => 4,
            }, 'shown' => $count],
        ];
    }

    /**
     * The look of the language choice: `full` (each language's own name), `code` (VI · EN), `flag`, or
     * `list` (one button that opens the names). Left to itself a header row shows the codes of a few
     * languages and a list for more, and the footer and the ☰ menu show the names. The phone row is
     * always the list behind an icon; flags only while every language has one.
     *
     * @param  string  $spot  `header`, `phone` (the phone row) or `wide` (the footer and the ☰ menu)
     * @param  string  $look  the site's choice: auto, code, flag or list
     */
    public static function languages(int $count, string $spot, string $look = 'auto', bool $everyFlag = false): string
    {
        if ($spot === 'phone') {
            return 'list';
        }
        if (! in_array($look, ['code', 'flag', 'list'], true)) {
            return match (true) {
                $spot !== 'header' => 'full',
                $count <= self::LANGUAGES_IN_ROW => 'code',
                default => 'list',
            };
        }
        if ($look !== 'list' && $count > self::LANGUAGES_BY_CHOICE) {
            return 'list';
        }

        return $look === 'flag' && ! $everyFlag ? 'code' : $look;
    }

    /**
     * The look of the phone numbers (`plain`: one line each; `two`: the name above its number; `btn`:
     * each on a button) and how many stand in the row before the rest open from «+N số».
     *
     * @param  bool  $named  at least one of the numbers has a name of its own
     * @return array{look: string, shown: int}
     */
    public static function phones(int $count, bool $header, bool $named, string $look = 'auto'): array
    {
        return [
            'look' => in_array($look, ['plain', 'two', 'btn'], true) ? $look : ($header && $count > 1 && $named ? 'two' : 'plain'),
            'shown' => $header && $count > self::HEADER_PHONES ? self::HEADER_PHONES_KEPT : $count,
        ];
    }

    /**
     * The look of a link group: `row` (side by side, always so in a header row), `plain` (one column),
     * `two` (two columns) or `arrow` (one column, an arrow before each link).
     */
    public static function links(int $count, bool $header, string $look = 'auto'): string
    {
        return match (true) {
            $header => 'row',
            in_array($look, ['row', 'plain', 'two', 'arrow'], true) => $look,
            default => $count > self::LINKS_IN_COLUMN ? 'two' : 'plain',
        };
    }
}
