<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

use App\Modules\Shared\Support\Cast;

/**
 * A ready-made header or footer fitted to one website: what the website has nothing for is left out,
 * the nth menu or form becomes its own, and a website without branches shows its contact lines where the
 * branches would be. The result passes RowsCheck as it is. Its items carry `tpl`, the mark of an item
 * nobody has changed yet (a screen takes it off on the first change, so that choosing another
 * template can keep what the website wrote itself). Given the header or footer it takes the place of,
 * it uses none of the ids in there, so an item kept from it stays the only one of its id, and a `ref`
 * never comes to name an item of the new template. Pure: reads nothing by itself.
 *
 * @phpstan-import-type TemplateItem from RowTemplates
 * @phpstan-import-type TemplateRow from RowTemplates
 */
final class TemplateFitter
{
    private int $rows = 0;

    private int $items = 0;

    /** @var array<string, string> the id of the first button with these words: the next one shares them */
    private array $buttons = [];

    /** @param  array<array-key, true>  $taken  the ids that may not be given again */
    private function __construct(private readonly SiteFacts $site, private readonly string $prefix, private readonly bool $addressShown, private readonly array $taken) {}

    /**
     * @param  array<array-key, mixed>  $current  the header as it is now, when items of it may be kept
     * @return array<string, mixed>|null what to store (RowsCheck::header()), null for an unknown template
     */
    public static function header(string $key, SiteFacts $site, array $current = []): ?array
    {
        $template = RowTemplates::headers()[$key] ?? null;
        if ($template === null) {
            return null;
        }
        $fitter = new self($site, 'h', false, self::idsIn($current));

        return RowsCheck::header([
            'rows_version' => RowOptions::VERSION,
            'rows' => $fitter->rows($template['rows']),
            'phone_row' => ['id' => $fitter->phoneRowId(), 'bg' => 'light', 'cells' => array_map($fitter->cell(...), $template['phone'])],
            'drawer' => ['items' => $fitter->cell($template['drawer'])],
        ], $site->default);
    }

    /**
     * @param  array<array-key, mixed>  $current  the footer as it is now, when items of it may be kept
     * @return array<string, mixed>|null what to store (RowsCheck::footer()), null for an unknown template
     */
    public static function footer(string $key, SiteFacts $site, array $current = []): ?array
    {
        $template = RowTemplates::footers()[$key] ?? null;
        if ($template === null) {
            return null;
        }
        $fitter = new self($site, 'f', self::showsAddress($template['rows']), self::idsIn($current));

        return RowsCheck::footer(['rows_version' => RowOptions::VERSION, 'rows' => $fitter->rows($template['rows'])], $site->default);
    }

    /**
     * @param  list<TemplateRow>  $rows
     * @return list<array<string, mixed>>
     */
    private function rows(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $for = ItemType::tryFrom($row['for'] ?? '');
            unset($row['for']);
            if ($for !== null && ! $for->suits($this->site)) {
                continue;
            }
            $cells = array_map($this->cell(...), $row['cells']);
            if (array_filter($cells) !== []) {
                $out[] = [...$row, 'id' => $this->freeId($this->prefix.'r', $this->rows), 'cells' => $cells];
            }
        }

        return $out;
    }

    /**
     * @param  list<TemplateItem>  $cell
     * @return list<array<string, mixed>>
     */
    private function cell(array $cell): array
    {
        $out = [];
        foreach ($cell as $item) {
            $item = $this->item(is_string($item) ? ['t' => $item] : $item);
            if ($item !== null) {
                $id = $this->freeId($this->prefix, $this->items);
                $out[] = [...$item, 'id' => $id, 'tpl' => true];
                if (isset($item['text'], $item['do'])) {
                    $this->buttons[serialize($item['text'])] = $id;
                }
            }
        }

        return $out;
    }

    /** The next id of this start that is free; `$n` is the number last given. */
    private function freeId(string $start, int &$n): string
    {
        do {
            $id = $start.++$n;
        } while (isset($this->taken[$id]));

        return $id;
    }

    private function phoneRowId(): string
    {
        $n = 1;

        return isset($this->taken['h-phone']) ? $this->freeId('h-phone', $n) : 'h-phone';
    }

    /**
     * @param  array<array-key, mixed>  $current
     * @return array<array-key, true> every id in it, and every one an item of it names
     */
    private static function idsIn(array $current): array
    {
        $ids = [];
        array_walk_recursive($current, static function (mixed $value, int|string $field) use (&$ids): void {
            if (($field === 'id' || $field === 'ref') && is_string($value)) {
                $ids[$value] = true;
            }
        });

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function item(array $item): ?array
    {
        $type = ItemType::from(Cast::string($item['t'] ?? null));
        $nth = Cast::int($item['nth'] ?? null);
        unset($item['nth']);

        if ($type === ItemType::Branch) {
            // an address already shown in the footer is not shown again among the branches
            $headquarters = $this->site->headquarters && ! $this->addressShown;

            return $headquarters || $this->site->branches !== []
                ? [...$item, 'pick' => $headquarters ? 'allhq' : 'all']
                : ['t' => ItemType::Contact->value];
        }
        if (! $type->suits($this->site)) {
            return null;
        }
        if ($type === ItemType::Menu || $type === ItemType::Form) {
            $pick = ($type === ItemType::Menu ? $this->site->menus : $this->site->forms)[$nth] ?? null;

            return $pick === null ? null : [...$item, 'pick' => $pick];
        }
        if ($type === ItemType::Map) {
            return [...$item, 'pick' => $this->site->headquarters ? 'allhq' : 'all'];
        }
        if ($type->words() !== null && isset($item['text'])) {
            $item['text'] = $this->words(Cast::arr($item['text']));
        }
        if ($type === ItemType::Button) {
            if ($this->site->contactPage === null) {
                return null;
            }
            $shared = $this->prefix === 'h' ? ($this->buttons[serialize($item['text'] ?? null)] ?? null) : null;
            if ($shared !== null) {
                unset($item['text']);

                return [...$item, 'ref' => $shared];
            }
            $item['do'] = ['k' => 'page', 'page' => $this->site->contactPage];
        }

        return $item;
    }

    /**
     * The template's words in the website's languages. Its default language always gets some: the
     * English ones when the template does not speak it, for the website to replace.
     *
     * @param  array<string, mixed>  $words
     * @return array<string, mixed>
     */
    private function words(array $words): array
    {
        $out = [];
        foreach ([$this->site->default, ...$this->site->languages] as $locale) {
            $own = $words[$locale] ?? $words[explode('-', $locale)[0]] ?? null;
            if ($own !== null || $locale === $this->site->default) {
                $out[$locale] = $own ?? $words['en'] ?? null;
            }
        }

        return $out;
    }

    /** @param  list<TemplateRow>  $rows */
    private static function showsAddress(array $rows): bool
    {
        foreach ($rows as $row) {
            foreach (array_merge(...$row['cells']) as $item) {
                $item = is_string($item) ? ['t' => $item] : $item;
                if ($item['t'] === ItemType::Address->value
                    || ($item['t'] === ItemType::Contact->value && in_array('address', Cast::strings($item['show'] ?? RowOptions::CONTACT_DEFAULT), true))) {
                    return true;
                }
            }
        }

        return false;
    }
}
