<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

/**
 * The rows a page with a header or footer of its own is drawn with (Theme\Rendering\PageFrame), made from the
 * website's: the small header (the logo and the number to call), the small footer (one line), and the header
 * that lies over the page's first picture. Nothing of it is stored. Pure: no query.
 */
final class FrameRows
{
    /** The height of the small header's row (sf-rows.css). */
    private const string MINI = 'mini';

    /**
     * The logo at the start and a button that calls at the end, in one row for every screen: the phone row, which
     * stands at every width when no row above it has the logo. Its colours are those of the website's own row with the logo.
     *
     * @param  ChromeRows|null  $own  the website's header; null = it is not made of rows
     * @param  bool  $sticky  the website's header stays at the top, for one that is not made of rows
     * @param  string|null  $number  the company's main number; null = the logo alone
     */
    public static function header(?ChromeRows $own, bool $sticky, ?string $number): ChromeRows
    {
        $rows = $own === null ? [] : [...$own->rows, ...array_filter([$own->phoneRow])];
        $call = $number === null ? [] : [self::item(ItemType::Button, style: 'solid', text: $number, do: ['k' => 'tel', 'phone' => $number], icon: 'phone')];

        return ChromeRows::of([], new ChromeRow(
            '', self::ground($rows), self::MINI, 'all',
            $own === null ? $sticky : in_array(true, array_column($rows, 'sticky'), true),
            false, '', '', [[self::item(ItemType::Logo)], [], $call],
        ));
    }

    /** No row at all, and the last line in the colours and with the name of the website's own; dark for a footer not made of rows. */
    public static function footer(?ChromeRows $own, string $locale, string $default): ChromeRows
    {
        return ChromeRows::of([], null, $own->copyright ?? ChromeCopyright::of([], $locale, $default));
    }

    /**
     * The website's header as it is when its last row is set to lie over the first picture. Every row has the mark:
     * the last one saved may print nothing (the languages of a website with one), and only the last one printed lies there.
     */
    public static function over(ChromeRows $own): ChromeRows
    {
        if ($own->rows === []) {
            return $own;
        }

        return ChromeRows::of(array_map(self::lying(...), $own->rows), $own->phoneRow === null ? null : self::lying($own->phoneRow), $own->copyright, $own->drawer);
    }

    /** Whether the website's header offers the text size somewhere, so a small header still opens in the chosen one. */
    public static function sizes(ChromeRows $own): bool
    {
        $items = [$own->drawer, ...array_merge(...array_map(static fn (ChromeRow $row): array => $row->cells, [...$own->rows, ...array_filter([$own->phoneRow])]))];

        return in_array(ItemType::TextSize, array_column(array_merge(...$items), 'type'), true);
    }

    private static function lying(ChromeRow $row): ChromeRow
    {
        return new ChromeRow($row->id, $row->bg, $row->height, $row->dev, $row->sticky, true, $row->columns, $row->titles, $row->cells);
    }

    /**
     * The background of the first row with the logo.
     *
     * @param  list<ChromeRow>  $rows
     */
    private static function ground(array $rows): string
    {
        foreach ($rows as $row) {
            if (in_array(ItemType::Logo, array_column(array_merge(...$row->cells), 'type'), true)) {
                return $row->bg;
            }
        }

        return 'dark';
    }

    /** @param  array<string, mixed>|null  $do */
    private static function item(ItemType $type, ?string $style = null, ?string $text = null, ?array $do = null, ?string $icon = null): ChromeItem
    {
        return new ChromeItem('', $type, 'all', $style, null, $text, $do, $icon, '', [], [], false, false);
    }
}
