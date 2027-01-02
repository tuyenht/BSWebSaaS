<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

/** What a row may hold and how it may look. The first value of a list is the one of a row that names none. */
final class RowOptions
{
    /** The structure's version, stored beside the rows (`rows_version`). */
    public const int VERSION = 1;

    public const int HEADER_ROWS = 4;

    public const int FOOTER_ROWS = 5;

    /** Left, middle, right: the cells of a header row and of the phone row. */
    public const int HEADER_CELLS = 3;

    public const int FOOTER_COLUMNS = 5;

    /** The items of one cell, and of the phone menu. */
    public const int CELL_ITEMS = 6;

    /** The pictures of one strip. */
    public const int PICTURES = 12;

    /** The languages one text may be written in: more than a website can have. */
    public const int LANGUAGES = 30;

    /** `second` is kept as chosen and drawn as `brand` until a website can have a second colour. */
    public const array BACKGROUNDS = ['light', 'soft', 'brand', 'second', 'dark', 'hot'];

    /** The notice's own, standing out first. */
    public const array NOTICE_BACKGROUNDS = ['hot', 'light', 'soft', 'brand', 'second', 'dark'];

    /** The most characters of the notice in one language. */
    public const int NOTICE_TEXT = 300;

    /** The copyright line's own. */
    public const array COPYRIGHT_BACKGROUNDS = ['dark', 'light', 'soft', 'brand', 'second', 'hot'];

    /** Left or centred. */
    public const array COPYRIGHT_ALIGN = ['l', 'c'];

    public const array HEIGHTS = ['m', 's', 'l'];

    public const array SCREENS = ['all', 'desk', 'phone'];

    public const array COLUMNS = ['eq', 'first', 'last'];

    /** The look of the column titles of a footer row. */
    public const array TITLES = ['plain', 'line', 'caps'];

    public const array SIZES = ['m', 's', 'l'];

    /** The lines «Thông tin liên hệ, công ty» may show, in the order they are shown. */
    public const array CONTACT_LINES = ['name', 'no', 'rep', 'lic', 'address', 'phone', 'more', 'email', 'hours'];

    public const array CONTACT_DEFAULT = ['address', 'phone', 'more', 'email'];

    /** Which places a branch list or a map shows; any other value is the key of one branch. */
    public const array BRANCH_PICKS = ['allhq', 'all', 'hq'];

    /** The icons of a button or a link (glyphs of theme::partials.sf-icon). */
    public const array ICONS = ['user', 'search', 'map', 'store', 'calendar-check', 'phone', 'heart', 'download', 'email'];

    /** An id of a row or an item: unique in the header, and in the footer. */
    public const string ID_PATTERN = '/\A[a-z0-9][a-z0-9-]{0,39}\z/';

    /** The code of a phone number or of a group of links. */
    public const string CODE_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/';

    public const string LOCALE_PATTERN = '/\A[a-z]{2,3}(-[A-Za-z0-9]{2,8})?\z/';

    /** The colour a background is drawn in. */
    public static function drawn(string $background): string
    {
        return $background === 'second' ? 'brand' : $background;
    }

    /** Whether any screen shows an item in a row, by the SCREENS each is for: one for phones in a row for computers (or the other way) is on none. */
    public static function meet(string $row, string $item): bool
    {
        return $row === 'all' || $item === 'all' || $row === $item;
    }
}
