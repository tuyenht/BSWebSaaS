<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Theme\Chrome\StorefrontChrome;
use App\Modules\Theme\Components\ButtonLink;

/**
 * Reads the rows of a stored or submitted header or footer once, for both uses: `value` is what can be
 * used of them, without what equals its default, and `problems` everything that had to be left out or
 * mended. Saving refuses any problem (RowsCheck); printing ignores them (ChromeRows). Never throws,
 * whatever it is given. A ulid comes back in upper case, as everything that looks it up has it. Keeps nothing
 * between two calls: each one works on its own instance.
 */
final class RowsParser
{
    /** @var list<RowsProblem> */
    private array $problems = [];

    /** @var array<string, true> */
    private array $ids = [];

    /** @var array<string, int> */
    private array $counts = [];

    private bool $sticky = false;

    private function __construct(private readonly string $default) {}

    /**
     * @param  array<array-key, mixed>  $raw  rows_version, rows and, for the header, phone_row and drawer
     * @return array{value: array<string, mixed>, problems: list<RowsProblem>}
     */
    public static function header(array $raw, string $default): array
    {
        $parser = new self($default);
        $parser->top($raw, ['rows_version', 'rows', 'phone_row', 'drawer']);

        $rows = $parser->rows($raw, RowPlace::Header, RowOptions::HEADER_ROWS);
        $last = array_key_last($rows);
        foreach (array_keys($rows) as $i) {
            // the row above another cannot lie over the picture: the mark is left from before a row was added below it
            if ($i !== $last) {
                unset($rows[$i]['over']);
            }
        }

        $value = [
            'rows_version' => RowOptions::VERSION,
            'rows' => $rows,
            'phone_row' => $parser->phoneRow($raw['phone_row'] ?? null),
            'drawer' => ['items' => $parser->drawer($raw['drawer'] ?? null)],
        ];
        $value = $parser->dropLostShares($value);

        return ['value' => $value, 'problems' => $parser->problems];
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array{value: array<string, mixed>, problems: list<RowsProblem>}
     */
    public static function footer(array $raw, string $default): array
    {
        $parser = new self($default);
        $parser->top($raw, ['rows_version', 'rows']);
        $value = ['rows_version' => RowOptions::VERSION, 'rows' => $parser->rows($raw, RowPlace::Footer, RowOptions::FOOTER_ROWS)];

        return ['value' => $value, 'problems' => $parser->problems];
    }

    /**
     * The notice above the header (`storefront.notice`).
     *
     * @param  array<array-key, mixed>  $raw  on, texts, until, do and bg
     * @return array{value: array<string, mixed>, problems: list<RowsProblem>}
     */
    public static function notice(array $raw, string $default): array
    {
        $parser = new self($default);
        $parser->onlyFields($raw, ['on', 'texts', 'until', 'do', 'bg'], '');
        $on = $parser->flag($raw, 'on', '');
        $texts = $parser->words($raw['texts'] ?? null, RowOptions::NOTICE_TEXT, 'texts');
        if ($on) {
            $parser->needDefault($texts, 'texts');
        }

        return ['value' => ['on' => $on, 'texts' => $texts ?? [], ...self::filled([
            'until' => $parser->day($raw['until'] ?? null, 'until'),
            'do' => $parser->target($raw['do'] ?? null, false, ''),
            'bg' => $parser->option($raw, 'bg', RowOptions::NOTICE_BACKGROUNDS, ''),
        ])], 'problems' => $parser->problems];
    }

    /**
     * The last line of the footer, which is always there: `copyright` and `credit` of `storefront.footer`,
     * the keys a footer without rows has too.
     *
     * @param  array<array-key, mixed>  $raw  copyright and credit
     * @return array{value: array<string, mixed>, problems: list<RowsProblem>}
     */
    public static function copyright(array $raw, string $default, int $thisYear): array
    {
        $parser = new self($default);
        $parser->onlyFields($raw, ['copyright', 'credit'], '');
        $line = $parser->part($raw, 'copyright', ['holder', 'start_year', 'align', 'bg', 'links']);
        $credit = $parser->part($raw, 'credit', ['label', 'url']);

        $year = $line['start_year'] ?? null;
        if ($year !== null && (! is_int($year) || $year < 1900 || $year > $thisYear)) {
            $parser->problem(RowsFault::Year, 'copyright.start_year', $thisYear);
            $year = null;
        }
        $label = $parser->footerText($credit['label'] ?? null, 'credit.label');
        $url = $credit['url'] ?? null;
        $address = is_string($url) ? ButtonLink::external($url) : null;
        // an address nobody sees, with no name to carry it, holds nothing up
        if ($address === null && $url !== null && $url !== '' && $label !== null) {
            $parser->problem(RowsFault::Target, 'credit.url');
        }

        return ['value' => [
            'copyright' => self::filled([
                'holder' => $parser->footerText($line['holder'] ?? null, 'copyright.holder'),
                'start_year' => $year,
                'align' => $parser->option($line, 'align', RowOptions::COPYRIGHT_ALIGN, 'copyright'),
                'bg' => $parser->option($line, 'bg', RowOptions::COPYRIGHT_BACKGROUNDS, 'copyright'),
                'links' => $parser->pick($line['links'] ?? null, ItemType::Menu, 'copyright', 'links'),
            ]),
            'credit' => self::filled(['label' => $label, 'url' => $address]),
        ], 'problems' => $parser->problems];
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @param  list<string>  $fields
     * @return array<array-key, mixed>
     */
    private function part(array $raw, string $name, array $fields): array
    {
        $part = $raw[$name] ?? [];
        if (! is_array($part)) {
            $this->problem(RowsFault::Shape, $name);

            return [];
        }
        $this->onlyFields($part, $fields, $name);

        return $part;
    }

    /** A day of the calendar, 2027-02-20. */
    private function day(mixed $raw, string $path): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (! is_string($raw) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $raw, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $this->problem(RowsFault::Day, $path);

            return null;
        }

        return $raw;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @param  list<string>  $fields
     */
    private function top(array $raw, array $fields): void
    {
        $this->onlyFields($raw, $fields, '');
        if (($raw['rows_version'] ?? null) !== RowOptions::VERSION) {
            $this->problem(RowsFault::Version, 'rows_version');
        }
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return list<array<string, mixed>>
     */
    private function rows(array $raw, RowPlace $place, int $max): array
    {
        $rows = [];
        foreach ($this->list($raw['rows'] ?? null, 'rows', $max) as $i => $row) {
            if (! is_array($row)) {
                $this->problem(RowsFault::Shape, "rows.{$i}");

                continue;
            }
            $rows[] = $this->row($row, $place, "rows.{$i}");
        }

        return $rows;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, mixed>
     */
    private function row(array $raw, RowPlace $place, string $path): array
    {
        $header = $place === RowPlace::Header;
        $this->onlyFields($raw, $header
            ? ['id', 'bg', 'h', 'dev', 'sticky', 'over', 'cells']
            : ['id', 'bg', 'h', 'dev', 'w', 'ts', 'cells'], $path);

        $row = [
            'id' => $this->id($raw, $path),
            'bg' => $this->option($raw, 'bg', RowOptions::BACKGROUNDS, $path) ?? RowOptions::BACKGROUNDS[0],
            'h' => $this->option($raw, 'h', RowOptions::HEIGHTS, $path),
            'dev' => $this->option($raw, 'dev', RowOptions::SCREENS, $path),
        ];
        if ($header) {
            $cells = $this->cells($raw['cells'] ?? null, $place, $path, RowOptions::HEADER_CELLS, RowOptions::HEADER_CELLS);
            if (self::isMain($cells)) {
                $row['dev'] = null; // the phone row stands in for it, whatever was chosen before the logo or the menu came in
            }
            $sticky = $this->flag($raw, 'sticky', $path) && $row['dev'] !== 'phone';
            if ($sticky && $this->sticky) {
                $this->problem(RowsFault::TooMany, "{$path}.sticky", 1);
                $sticky = false;
            }
            $this->sticky = $this->sticky || $sticky;
            $row['sticky'] = $sticky ?: null;
            $row['over'] = $this->flag($raw, 'over', $path) ?: null;
        } else {
            $row['w'] = $this->option($raw, 'w', RowOptions::COLUMNS, $path);
            $row['ts'] = $this->option($raw, 'ts', RowOptions::TITLES, $path);
            $cells = $this->cells($raw['cells'] ?? null, $place, $path, 1, RowOptions::FOOTER_COLUMNS);
        }

        return [...self::filled($row), 'cells' => $cells];
    }

    /** @return array<string, mixed> */
    private function phoneRow(mixed $raw): array
    {
        $cells = is_array($raw) ? ($raw['cells'] ?? null) : null;
        if (! is_array($raw) || ! is_array($cells) || $cells === [] || ! array_is_list($cells) || array_filter($cells, is_array(...)) !== $cells) {
            $this->problem(RowsFault::Shape, 'phone_row');
            // a phone whose row cannot be read would lose its menu: the plainest one stands in
            $raw = ['cells' => [[['id' => 'phone-burger', 't' => 'burger']], [['id' => 'phone-logo', 't' => 'logo']], []], 'id' => 'phone-row'];
        }
        $this->onlyFields($raw, ['id', 'bg', 'cells'], 'phone_row');

        return [
            'id' => $this->id($raw, 'phone_row'),
            'bg' => $this->option($raw, 'bg', RowOptions::BACKGROUNDS, 'phone_row') ?? RowOptions::BACKGROUNDS[0],
            'cells' => $this->cells($raw['cells'] ?? null, RowPlace::PhoneRow, 'phone_row', RowOptions::HEADER_CELLS, RowOptions::HEADER_CELLS),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function drawer(mixed $raw): array
    {
        if (! is_array($raw)) {
            $this->problem(RowsFault::Shape, 'drawer');

            return [];
        }
        $this->onlyFields($raw, ['items'], 'drawer');

        return $this->items($raw['items'] ?? null, RowPlace::Drawer, 'drawer.items');
    }

    /** @return list<list<array<string, mixed>>> */
    private function cells(mixed $raw, RowPlace $place, string $path, int $min, int $max): array
    {
        $cells = [];
        foreach ($this->list($raw, "{$path}.cells", $max) as $c => $cell) {
            $cells[] = $this->items($cell, $place, "{$path}.cells.{$c}");
        }
        if (count($cells) < $min) {
            $this->problem(RowsFault::Shape, "{$path}.cells", $min);
            $cells = array_pad($cells, $min, []);
        }

        return $cells;
    }

    /** @return list<array<string, mixed>> */
    private function items(mixed $raw, RowPlace $place, string $path): array
    {
        $items = [];
        foreach ($this->list($raw, $path) as $i => $item) {
            if (count($items) >= RowOptions::CELL_ITEMS) {
                $this->problem(RowsFault::TooMany, $path, RowOptions::CELL_ITEMS);
                break;
            }
            $kept = $this->item($item, $place, "{$path}.{$i}");
            if ($kept !== null) {
                $items[] = $kept;
            }
        }

        return $items;
    }

    /** @return array<string, mixed>|null */
    private function item(mixed $raw, RowPlace $place, string $path): ?array
    {
        if (! is_array($raw)) {
            return $this->refuse(RowsFault::Shape, $path);
        }
        $type = is_string($raw['t'] ?? null) ? ItemType::tryFrom($raw['t']) : null;
        if ($type === null) {
            return $this->refuse(RowsFault::UnknownItem, "{$path}.t");
        }
        if (! $type->sitsIn($place)) {
            return $this->refuse(RowsFault::Misplaced, $path);
        }

        $shared = $place !== RowPlace::Footer && $type->shares() && array_key_exists('ref', $raw);
        $styles = $type->styles($place);
        $own = ! $shared;
        $this->onlyFields($raw, array_keys(array_filter([
            'id' => true, 't' => true, 'dev' => true, 'tpl' => true,
            'ref' => $shared,
            'sty' => $styles !== [],
            'sz' => $type->sized(),
            'text' => $own && $type->words() !== null,
            'do' => $own && $type->opens(),
            'ico' => $own && $type->needsTarget(),
            'pick' => $type->picks(),
            'pics' => $type === ItemType::Image,
            'show' => $type === ItemType::Contact,
            'home' => $type === ItemType::Nav,
            'cat' => $type === ItemType::SearchBox,
        ])), $path);

        $item = [
            'dev' => $this->option($raw, 'dev', RowOptions::SCREENS, $path),
            'sty' => $styles === [] ? null : $this->option($raw, 'sty', $styles, $path),
            'sz' => $type->sized() ? $this->option($raw, 'sz', RowOptions::SIZES, $path) : null,
        ];

        if ($shared) {
            $ref = $raw['ref'];
            if (! is_string($ref) || preg_match(RowOptions::ID_PATTERN, $ref) !== 1) {
                return $this->refuse(RowsFault::Shared, "{$path}.ref");
            }
            $item['ref'] = $ref;
        } else {
            if ($type->words() !== null) {
                $item['text'] = $this->words($raw['text'] ?? null, $type->words(), "{$path}.text");
                if ($type->needsWords() || $item['text'] !== null) {
                    $this->needDefault($item['text'], "{$path}.text");
                }
                if ($item['text'] === null && $type->needsWords()) {
                    return null;
                }
            }
            if ($type->opens()) {
                $item['do'] = $this->target($raw['do'] ?? null, $type->needsTarget(), $path);
                if ($item['do'] === null && $type->needsTarget()) {
                    return null;
                }
            }
            if ($type->needsTarget()) {
                $item['ico'] = $this->option($raw, 'ico', ['', ...RowOptions::ICONS], $path);
            }
        }
        if ($type->picks()) {
            $item['pick'] = $this->pick($raw['pick'] ?? null, $type, $path);
        }
        if ($type === ItemType::Image) {
            $pics = $this->pictures($raw['pics'] ?? null, $path);
            $item['pics'] = $pics === [] ? null : $pics;
            if (count($pics) === 1 && ($item['text'] ?? null) === null) {
                $this->problem(RowsFault::NoWords, "{$path}.text.{$this->default}");
            }
        }
        if ($type === ItemType::Contact) {
            $item['show'] = $this->lines($raw['show'] ?? null, $path);
        }
        $item['home'] = $type === ItemType::Nav && $this->flag($raw, 'home', $path) ?: null;
        $item['cat'] = $type === ItemType::SearchBox && $this->flag($raw, 'cat', $path) ?: null;
        $item['tpl'] = $this->flag($raw, 'tpl', $path) ?: null;

        // counted last: one that is left out for another reason takes nobody's place
        if (! $this->takePlace($type, $place, $path)) {
            return null;
        }

        return ['id' => $this->id($raw, $path), 't' => $type->value, ...self::filled($item)];
    }

    private function takePlace(ItemType $type, RowPlace $place, string $path): bool
    {
        $max = $type->once() ? 1 : ($place === RowPlace::Footer ? $type->footerMax() : null);
        $key = "{$place->value}.{$type->value}";
        if ($max !== null && ($this->counts[$key] ?? 0) >= $max) {
            $type->once() ? $this->problem(RowsFault::Repeated, $path) : $this->problem(RowsFault::TooMany, $path, $max);

            return false;
        }
        $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;

        return true;
    }

    /** @return array<string, string>|null the words per language, null when there are none at all */
    private function words(mixed $raw, int $max, string $path): ?array
    {
        if ($raw !== null && ! is_array($raw)) {
            $this->problem(RowsFault::Shape, $path);
        }
        $raw = is_array($raw) ? $raw : [];
        if (count($raw) > RowOptions::LANGUAGES) {
            $this->problem(RowsFault::TooMany, $path, RowOptions::LANGUAGES);
            // the default language is never among those left out
            $raw = array_slice(array_intersect_key($raw, [$this->default => true]) + $raw, 0, RowOptions::LANGUAGES, true);
        }
        $words = [];
        foreach ($raw as $locale => $text) {
            if (! is_string($locale) || preg_match(RowOptions::LOCALE_PATTERN, $locale) !== 1 || ($text !== null && ! is_string($text))) {
                $this->problem(RowsFault::Shape, "{$path}.{$locale}");

                continue;
            }
            $text = $this->line($text ?? '', $max, "{$path}.{$locale}");
            if ($text !== null) {
                $words[$locale] = $text;
            }
        }

        return $words === [] ? null : $words;
    }

    private function line(string $text, int $max, string $path): ?string
    {
        $text = PlainText::singleLine($text);
        if (mb_strlen($text) > $max) {
            $this->problem(RowsFault::LongWords, $path, $max);
            $text = trim(mb_substr($text, 0, $max));
        }

        return PlainText::hasVisible($text) ? $text : null;
    }

    /** @param  array<string, string>|null  $words */
    private function needDefault(?array $words, string $path): void
    {
        if (! isset($words[$this->default])) {
            $this->problem(RowsFault::NoWords, "{$path}.{$this->default}");
        }
    }

    /** @return string|array<string, string>|null a text of the footer, which may be one for every language */
    private function footerText(mixed $raw, string $path): string|array|null
    {
        return is_string($raw)
            ? $this->line($raw, StorefrontChrome::MAX_FOOTER_TEXT, $path)
            : $this->words($raw, StorefrontChrome::MAX_FOOTER_TEXT, $path);
    }

    /** @return array<string, mixed>|null */
    private function target(mixed $raw, bool $needed, string $path): ?array
    {
        if ($raw === null && ! $needed) {
            return null;
        }
        if (! is_array($raw) || ButtonLink::problem($raw) !== null) {
            $this->problem(RowsFault::Target, ltrim("{$path}.do", '.'));

            return null;
        }
        $do = [];
        foreach ($raw as $field => $value) {
            $value = is_string($value) ? trim($value) : $value;
            if ($value !== null && $value !== '') {
                $do[(string) $field] = $value;
            }
        }
        // a number or an address left blank is the company's own; a page, a place or a file has to be chosen
        $named = match ($do['k'] ?? null) {
            'page' => 'page',
            'url' => 'url',
            'anchor' => 'anchor',
            'file' => 'media',
            default => 'k',
        };
        if (! is_string($do[$named] ?? null)) {
            $this->problem(RowsFault::Target, ltrim("{$path}.do.{$named}", '.'));

            return null;
        }
        if ($named === 'page' || $named === 'media') {
            $do[$named] = strtoupper($do[$named]);
        }

        return $do;
    }

    /** The code the item points at, null for its default. Whether the thing exists is not asked here. */
    private function pick(mixed $raw, ItemType $type, string $path, string $field = 'pick'): ?string
    {
        if ($raw === null || $raw === '' || $raw === $type->pickDefault()) {
            return null;
        }
        $pattern = match ($type) {
            ItemType::Block, ItemType::Form => ButtonLink::ULID_PATTERN,
            ItemType::Branch, ItemType::Map => StorefrontChrome::BRANCH_KEY_PATTERN, // takes BRANCH_PICKS too
            default => RowOptions::CODE_PATTERN,
        };
        if (! is_string($raw) || preg_match($pattern, $raw) !== 1) {
            $this->problem(RowsFault::Pick, "{$path}.{$field}");

            return null;
        }

        return $pattern === ButtonLink::ULID_PATTERN ? strtoupper($raw) : $raw;
    }

    /** @return list<string> */
    private function pictures(mixed $raw, string $path): array
    {
        $pics = [];
        foreach ($raw === null ? [] : $this->list($raw, "{$path}.pics", RowOptions::PICTURES) as $i => $pic) {
            if (! is_string($pic) || preg_match(ButtonLink::ULID_PATTERN, $pic) !== 1) {
                $this->problem(RowsFault::Pick, "{$path}.pics.{$i}");
            } elseif (! in_array($ulid = strtoupper($pic), $pics, true)) {
                $pics[] = $ulid;
            }
        }

        return $pics;
    }

    /** @return list<string>|null the lines in the order they are shown, null for the usual ones */
    private function lines(mixed $raw, string $path): ?array
    {
        if ($raw === null) {
            return null;
        }
        $chosen = $this->list($raw, "{$path}.show");
        foreach ($chosen as $i => $line) {
            if (! in_array($line, RowOptions::CONTACT_LINES, true)) {
                $this->problem(RowsFault::Option, "{$path}.show.{$i}");
            }
        }
        $lines = array_values(array_filter(RowOptions::CONTACT_LINES, static fn (string $line): bool => in_array($line, $chosen, true)));

        return $lines === RowOptions::CONTACT_DEFAULT ? null : $lines;
    }

    /**
     * An item that shares the words of another is left out when that one is not in the header, is of
     * another kind, or shares them itself.
     *
     * @param  array{rows_version: int, rows: list<array<string, mixed>>, phone_row: array<string, mixed>, drawer: array{items: list<array<string, mixed>>}}  $value
     * @return array<string, mixed>
     */
    private function dropLostShares(array $value): array
    {
        $owners = self::owners($value);
        foreach ($value['rows'] as $r => $row) {
            $value['rows'][$r]['cells'] = $this->sharedCells($row, $owners, "rows.{$r}");
        }
        $value['phone_row']['cells'] = $this->sharedCells($value['phone_row'], $owners, 'phone_row');
        $value['drawer']['items'] = $this->sharedItems($value['drawer']['items'], $owners, 'drawer.items');

        return $value;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<array-key, array<string, mixed>>  $owners
     * @return list<list<array<string, mixed>>>
     */
    private function sharedCells(array $row, array $owners, string $path): array
    {
        $cells = [];
        foreach (self::cellsOf($row) as $c => $cell) {
            $cells[] = $this->sharedItems($cell, $owners, "{$path}.cells.{$c}");
        }

        return $cells;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<array-key, array<string, mixed>>  $owners
     * @return list<array<string, mixed>>
     */
    private function sharedItems(array $items, array $owners, string $path): array
    {
        $kept = [];
        foreach ($items as $i => $item) {
            $ref = $item['ref'] ?? null;
            if (is_string($ref) && ($owners[$ref]['t'] ?? null) !== $item['t']) {
                $this->problem(RowsFault::Shared, "{$path}.{$i}.ref");

                continue;
            }
            $kept[] = $item;
        }

        return $kept;
    }

    /**
     * The items of a parsed header that hold their own words, by id.
     *
     * @param  array<string, mixed>  $value  what header() gave
     * @return array<array-key, array<string, mixed>>
     */
    public static function owners(array $value): array
    {
        $drawer = Cast::arr($value['drawer'] ?? null);
        $cells = self::cellsOf(['cells' => [$drawer['items'] ?? null]]);
        foreach ([...Cast::arr($value['rows'] ?? null), $value['phone_row'] ?? null] as $row) {
            array_push($cells, ...self::cellsOf(Cast::arr($row)));
        }
        $owners = [];
        foreach (array_merge(...$cells) as $item) {
            if (! isset($item['ref'])) {
                $owners[Cast::string($item['id'] ?? null)] = $item;
            }
        }

        return $owners;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<list<array<string, mixed>>>
     */
    private static function cellsOf(array $row): array
    {
        return array_map(
            static fn (mixed $cell): array => array_map(Cast::arr(...), array_values(Cast::arr($cell))),
            array_values(Cast::arr($row['cells'] ?? null)),
        );
    }

    /** @param  array<array-key, mixed>  $raw */
    private function id(array $raw, string $path): string
    {
        $id = $raw['id'] ?? null;
        if (! is_string($id) || preg_match(RowOptions::ID_PATTERN, $id) !== 1 || isset($this->ids[$id])) {
            $this->problem(RowsFault::Id, "{$path}.id");
            for ($n = count($this->ids) + 1, $id = "x{$n}"; isset($this->ids[$id]); $id = "x{$n}") {
                $n++;
            }
        }
        $this->ids[$id] = true;

        return $id;
    }

    /**
     * The value chosen, null when it is the default (the first of the list), absent or unknown.
     *
     * @param  array<array-key, mixed>  $raw
     * @param  non-empty-list<string>  $allowed
     */
    private function option(array $raw, string $field, array $allowed, string $path): ?string
    {
        $value = $raw[$field] ?? null;
        if ($value === null || $value === $allowed[0]) {
            return null;
        }
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            $this->problem(RowsFault::Option, ltrim("{$path}.{$field}", '.'));

            return null;
        }

        return $value;
    }

    /** @param  array<array-key, mixed>  $raw */
    private function flag(array $raw, string $field, string $path): bool
    {
        $value = $raw[$field] ?? false;
        if (! is_bool($value)) {
            $this->problem(RowsFault::Option, ltrim("{$path}.{$field}", '.'));
        }

        return $value === true;
    }

    /** @return list<mixed> */
    private function list(mixed $raw, string $path, ?int $max = null): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            $this->problem(RowsFault::Shape, $path);

            return [];
        }
        if ($max !== null && count($raw) > $max) {
            $this->problem(RowsFault::TooMany, $path, $max);

            return array_slice($raw, 0, $max);
        }

        return $raw;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @param  list<string>  $fields
     */
    private function onlyFields(array $raw, array $fields, string $path): void
    {
        foreach (array_keys($raw) as $field) {
            if (! in_array($field, $fields, true)) {
                $this->problem(RowsFault::UnknownField, ltrim("{$path}.{$field}", '.'));
            }
        }
    }

    private function problem(RowsFault $fault, string $path, ?int $limit = null): void
    {
        $this->problems[] = new RowsProblem($fault, $path, $limit);
    }

    private function refuse(RowsFault $fault, string $path): null
    {
        $this->problem($fault, $path);

        return null;
    }

    /** @param  list<list<array<string, mixed>>>  $cells */
    private static function isMain(array $cells): bool
    {
        foreach (array_merge(...$cells) as $item) {
            if ($item['t'] === ItemType::Logo->value || $item['t'] === ItemType::Nav->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function filled(array $fields): array
    {
        return array_filter($fields, static fn (mixed $value): bool => $value !== null);
    }
}
