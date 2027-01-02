<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

use App\Modules\Shared\Support\Cast;

/**
 * The rows of a header or footer as they are drawn in one language, from the stored
 * `storefront.header` or `storefront.footer` value; the notice above a header is ChromeNotice. Null = this
 * website has saved no rows, and its header or footer is drawn as before. Never throws: what is unknown, misplaced, over a limit, without
 * words or not chosen yet is left out. Pure: no query, no request state.
 */
final readonly class ChromeRows
{
    /**
     * @param  list<ChromeRow>  $rows
     * @param  ChromeRow|null  $phoneRow  stands in for the rows with the logo or the menu on a phone, and stays or lies over the picture as they do; null for a footer
     * @param  ChromeCopyright|null  $copyright  the footer's last line, always drawn; null for a header
     * @param  list<ChromeItem>  $drawer  what the phone menu shows besides the menu itself
     */
    private function __construct(public array $rows, public ?ChromeRow $phoneRow, public array $drawer, public ?ChromeCopyright $copyright) {}

    /**
     * Rows made here, not read from what a website saved (FrameRows).
     *
     * @param  list<ChromeRow>  $rows
     * @param  list<ChromeItem>  $drawer
     */
    public static function of(array $rows, ?ChromeRow $phoneRow, ?ChromeCopyright $copyright = null, array $drawer = []): self
    {
        return new self($rows, $phoneRow, $drawer, $copyright);
    }

    public static function header(mixed $raw, string $locale, string $default): ?self
    {
        if (! self::saved($raw)) {
            return null;
        }
        $value = RowsParser::header($raw, $default)['value'];
        $owners = RowsParser::owners($value);
        $read = static fn (mixed $items, RowPlace $place): array => self::items($items, $place, $owners, $locale, $default);

        $rows = self::rows($value['rows'] ?? null, RowPlace::Header, $read);
        $last = array_key_last($rows);
        // the phone row has neither mark of its own: it stays when a row above it stays, and lies over the picture when the last one does
        $phone = [
            ...Cast::arr($value['phone_row'] ?? null),
            'sticky' => in_array(true, array_column($rows, 'sticky'), true),
            'over' => $last !== null && $rows[$last]->over,
        ];

        return new self(
            $rows,
            self::rows([$phone], RowPlace::PhoneRow, $read)[0],
            $read(Cast::arr($value['drawer'] ?? null)['items'] ?? null, RowPlace::Drawer),
            null,
        );
    }

    public static function footer(mixed $raw, string $locale, string $default): ?self
    {
        if (! self::saved($raw)) {
            return null;
        }
        $value = RowsParser::footer($raw, $default)['value'];

        return new self(self::rows(
            $value['rows'] ?? null,
            RowPlace::Footer,
            static fn (mixed $items, RowPlace $place): array => self::items($items, $place, [], $locale, $default),
        ), null, [], ChromeCopyright::of($raw, $locale, $default));
    }

    /**
     * Whether the value holds rows of a version this code reads; an empty list is a saved one.
     *
     * @phpstan-assert-if-true array<array-key, mixed> $raw
     */
    public static function saved(mixed $raw): bool
    {
        return is_array($raw)
            && ($raw['rows_version'] ?? null) === RowOptions::VERSION
            && is_array($raw['rows'] ?? null) && array_is_list($raw['rows']);
    }

    /**
     * @param  callable(mixed, RowPlace): list<ChromeItem>  $read
     * @return list<ChromeRow>
     */
    private static function rows(mixed $rows, RowPlace $place, callable $read): array
    {
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $stored) {
            $row = Cast::arr($stored);
            $main = false;
            $cells = [];
            foreach (Cast::arr($row['cells'] ?? null) as $cell) {
                $items = $read($cell, $place);
                foreach ($items as $item) {
                    $main = $main || $item->type === ItemType::Logo || $item->type === ItemType::Nav;
                }
                $cells[] = $items;
            }
            $bg = Cast::string($row['bg'] ?? null, RowOptions::BACKGROUNDS[0]);
            $out[] = new ChromeRow(
                id: Cast::string($row['id'] ?? null),
                bg: RowOptions::drawn($bg),
                height: Cast::string($row['h'] ?? null, RowOptions::HEIGHTS[0]),
                dev: match (true) {
                    $place === RowPlace::PhoneRow => 'phone',
                    $place === RowPlace::Header && $main => 'desk',
                    default => Cast::string($row['dev'] ?? null, RowOptions::SCREENS[0]),
                },
                sticky: Cast::bool($row['sticky'] ?? null),
                over: Cast::bool($row['over'] ?? null),
                columns: Cast::string($row['w'] ?? null, RowOptions::COLUMNS[0]),
                titles: Cast::string($row['ts'] ?? null, RowOptions::TITLES[0]),
                cells: $cells,
            );
        }

        return $out;
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $owners
     * @return list<ChromeItem>
     */
    private static function items(mixed $items, RowPlace $place, array $owners, string $locale, string $default): array
    {
        $out = [];
        foreach (is_array($items) ? $items : [] as $stored) {
            $item = Cast::arr($stored);
            $type = ItemType::tryFrom(Cast::string($item['t'] ?? null));
            if ($type === null) {
                continue;
            }
            $ref = Cast::string($item['ref'] ?? null);
            $own = $ref === '' ? $item : ($owners[$ref] ?? []);
            $words = Cast::arr($own['text'] ?? null);
            $text = Cast::stringOrNull($words[$locale] ?? $words[$default] ?? null);
            $pick = $type->picks() ? Cast::string($item['pick'] ?? null, $type->pickDefault()) : '';
            $pics = Cast::strings($item['pics'] ?? null);
            $lines = $type === ItemType::Contact ? (isset($item['show']) ? Cast::strings($item['show']) : RowOptions::CONTACT_DEFAULT) : [];
            if (($type->needsWords() && $text === null)
                || ($type->picks() && $pick === '')
                || ($type === ItemType::Image && $pics === [])
                || ($type === ItemType::Contact && $lines === [])) {
                continue;
            }
            $out[] = new ChromeItem(
                id: Cast::string($item['id'] ?? null),
                type: $type,
                dev: Cast::string($item['dev'] ?? null, RowOptions::SCREENS[0]),
                style: Cast::stringOrNull($item['sty'] ?? $type->styles($place)[0] ?? null),
                size: $type->sized() ? Cast::string($item['sz'] ?? null, RowOptions::SIZES[0]) : null,
                text: $text,
                // a strip of several pictures opens nothing: each would need its own
                do: isset($own['do']) && ($type !== ItemType::Image || count($pics) === 1) ? Cast::arr($own['do']) : null,
                icon: Cast::stringOrNull($own['ico'] ?? null),
                pick: $pick,
                pics: $pics,
                lines: $lines,
                home: Cast::bool($item['home'] ?? null),
                byCategory: Cast::bool($item['cat'] ?? null),
            );
        }

        return $out;
    }
}
