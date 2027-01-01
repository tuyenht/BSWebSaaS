<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Cms\Support\TemplateSamples;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Theme\Rendering\PageFrame;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * «Mẫu trang dựng sẵn» of «Trình dựng» (board 27): the platform's library of page templates and block
 * presets in database/page-templates, shared by every website (it is not a content pack: no pack.json,
 * never read by PackReader). A template is a list of blocks in the repository's Page-JSON, written in
 * Vietnamese only, with every picture as `{"media": "<slot>"}` (media.json names the file of each slot)
 * and the brand as `:brand`, which becomes the platform's brand (PlatformBrand, white-label)
 * when a template is read. The files never change while the application runs, so they are read once
 * per process and kept (no request state). The search ignores Vietnamese marks and ranks a template by
 * how well its name matches, as the board does. `hot` is the place of an item among the ones most often
 * picked (1 first); `frame` is the «Khung trang» a template brings (PageFrame), a header or a footer the
 * website does not draw yet left out of it, and null when it leaves the page's own.
 *
 * @phpstan-import-type Frame from PageFrame
 */
final class PageTemplateLibrary
{
    public const string BRAND = ':brand';

    /** The language the templates are written in. */
    public const string LOCALE = 'vi';

    /** @var array<string, array<array-key, mixed>> file path → its decoded JSON */
    private static array $files = [];

    private readonly string $dir;

    public function __construct(?string $dir = null)
    {
        $this->dir = $dir ?? base_path('database/page-templates');
    }

    /**
     * Every template as the dialog lists it, in the file's order (its groups in the order they first
     * appear): no blocks.
     *
     * @return list<array{key: string, group: string, label: string, desc: string, icon: string, note: string|null, hot: int|null, frame: Frame|null}>
     */
    public function templates(): array
    {
        return array_map(fn (array $item): array => $this->card($item), $this->items('templates.json'));
    }

    /**
     * One template with its blocks, `:brand` replaced; null for a key that is not one.
     *
     * @return array{key: string, group: string, label: string, desc: string, icon: string, note: string|null, hot: int|null, frame: Frame|null, blocks: list<array{type: string, props: array<string, mixed>}>}|null
     */
    public function template(string $key): ?array
    {
        return $this->find('templates.json', $key);
    }

    /**
     * Every block preset (a group of blocks inserted at once), in the file's order: no blocks.
     *
     * @return list<array{key: string, group: string, label: string, desc: string, icon: string, note: string|null, hot: int|null, frame: Frame|null}>
     */
    public function presets(): array
    {
        return array_map(fn (array $item): array => $this->card($item), $this->items('block-presets.json'));
    }

    /**
     * The block presets that list the website's product categories (a side list of the slider, filter
     * tabs of the products): with no category to list, they are not offered.
     *
     * @return list<string>
     */
    public function presetsReadingCategories(): array
    {
        $keys = [];
        foreach ($this->presets() as $card) {
            foreach ($this->preset($card['key'])['blocks'] ?? [] as $block) {
                $props = $block['props'];
                if (($block['type'] === 'hero_slider' && ($props['cat_from'] ?? null) === 'cats')
                    || ($block['type'] === 'product_grid' && ($props['tabs'] ?? 'off') !== 'off')) {
                    $keys[] = $card['key'];
                    break;
                }
            }
        }

        return $keys;
    }

    /**
     * One block preset with its blocks, `:brand` replaced; null for a key that is not one.
     *
     * @return array{key: string, group: string, label: string, desc: string, icon: string, note: string|null, hot: int|null, frame: Frame|null, blocks: list<array{type: string, props: array<string, mixed>}>}|null
     */
    public function preset(string $key): ?array
    {
        return $this->find('block-presets.json', $key);
    }

    /**
     * The picture of each slot: its file (an absolute path), its alt text in Vietnamese ('' for a
     * decorative one) and its name as a file.
     *
     * @return array<string, array{path: string, name: string, alt: string}>
     */
    public function slots(): array
    {
        $slots = [];
        $list = $this->read('media.json')['slots'] ?? null;
        foreach (is_array($list) ? $list : [] as $slot) {
            if (! is_array($slot) || ! is_string($slot['slot'] ?? null) || ! is_string($slot['file'] ?? null)) {
                continue;
            }
            $alt = is_array($slot['alt'] ?? null) ? Cast::string($slot['alt'][self::LOCALE] ?? '') : '';
            $slots[$slot['slot']] = [
                'path' => $this->dir.'/'.$slot['file'],
                'name' => basename($slot['file']),
                'alt' => ($slot['decorative'] ?? false) === true ? '' : $alt,
            ];
        }

        return $slots;
    }

    /**
     * The templates that match a search, by group: a template matches when every word of the search
     * is in its name, description or group; the best first — the whole search in the name, then every
     * word starting a word of the name, then each word found in the name — and the groups ordered by
     * their best template. An empty search lists every template in the file's order.
     *
     * @return list<array{group: string, keys: list<string>}>
     */
    public function search(string $query): array
    {
        $q = self::fold($query);
        $words = $q === '' ? [] : (preg_split('/\s+/', $q) ?: []);
        $groups = [];
        foreach ($this->templates() as $position => $template) {
            $name = self::fold($template['label']);
            if ($words !== [] && ! self::hasAll(self::fold($template['label'].' '.$template['desc'].' '.$template['group']), $words)) {
                continue;
            }
            $groups[$template['group']][] = ['key' => $template['key'], 'score' => $words === [] ? 0 : self::score($name, $q, $words), 'at' => $position];
        }

        $out = [];
        foreach ($groups as $group => $hits) {
            usort($hits, static fn (array $a, array $b): int => [$b['score'], $a['at']] <=> [$a['score'], $b['at']]);
            $out[] = ['group' => $group, 'best' => $hits[0]['score'], 'at' => $hits[0]['at'], 'keys' => array_column($hits, 'key')];
        }
        usort($out, static fn (array $a, array $b): int => [$b['best'], $a['at']] <=> [$a['best'], $b['at']]);

        return array_map(static fn (array $group): array => ['group' => $group['group'], 'keys' => $group['keys']], $out);
    }

    /** A group's name as the dialogs' chips and headings say it: «Ngành · Giáo dục» → «Giáo dục». */
    public static function shortGroup(string $group): string
    {
        return explode(' · ', preg_replace('/^Ngành · /u', '', $group) ?? $group)[0];
    }

    /** Lower case without Vietnamese marks: «Nhà hàng» and «nha hang» read the same. */
    public static function fold(string $text): string
    {
        return trim(Str::lower(Str::ascii($text)));
    }

    /**
     * How many texts in $blocks are still the template's sample content (TemplateSamples::count: the
     * rules the publishing actions refuse a page by).
     *
     * @param  array<array-key, mixed>  $blocks
     */
    public function sampleCount(array $blocks): int
    {
        return new TemplateSamples($this->dir)->count($blocks);
    }

    /** The brand a template names in place of `:brand`: the platform's own (white-label). */
    public static function brand(): string
    {
        return TemplateSamples::brand();
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{key: string, group: string, label: string, desc: string, icon: string, note: string|null, hot: int|null, frame: Frame|null}
     */
    private function card(array $item): array
    {
        $note = $item['note'] ?? null;
        $frame = is_array($item['frame'] ?? null) ? PageFrame::asDrawn(PageFrame::read($item['frame'])) : PageFrame::SITE;

        return [
            'key' => Cast::string($item['key'] ?? ''),
            'group' => Cast::string($item['group'] ?? ''),
            'label' => Cast::string($item['label'] ?? ''),
            'desc' => Cast::string($item['desc'] ?? $item['hint'] ?? ''),
            'icon' => Cast::string($item['icon'] ?? ''),
            'note' => is_string($note) && $note !== '' ? $note : null,
            'hot' => is_int($item['hot'] ?? null) ? $item['hot'] : null,
            'frame' => $frame === PageFrame::SITE ? null : $frame,
        ];
    }

    /**
     * @return array{key: string, group: string, label: string, desc: string, icon: string, note: string|null, hot: int|null, frame: Frame|null, blocks: list<array{type: string, props: array<string, mixed>}>}|null
     */
    private function find(string $file, string $key): ?array
    {
        foreach ($this->items($file) as $item) {
            if (($item['key'] ?? null) !== $key) {
                continue;
            }
            $bodies = $item['body'] ?? null;
            $body = is_array($bodies) ? ($bodies[self::LOCALE] ?? null) : null;
            $brand = self::brand();
            $blocks = [];
            foreach (is_array($body) ? $body : [] as $block) {
                if (is_array($block) && is_string($block['type'] ?? null) && is_array($block['props'] ?? null)) {
                    /** @var array<string, mixed> $props */
                    $props = self::rebrand($block['props'], $brand);
                    $blocks[] = ['type' => $block['type'], 'props' => $props];
                }
            }

            return $this->card($item) + ['blocks' => $blocks];
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function rebrand(array $value, string $brand): array
    {
        foreach ($value as $key => $child) {
            if (is_string($child)) {
                $value[$key] = str_replace(self::BRAND, $brand, $child);
            } elseif (is_array($child)) {
                $value[$key] = self::rebrand($child, $brand);
            }
        }

        return $value;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(string $file): array
    {
        $items = [];
        $list = $this->read($file)['items'] ?? null;
        foreach (is_array($list) ? $list : [] as $item) {
            if (is_array($item) && is_string($item['key'] ?? null)) {
                /** @var array<string, mixed> $item */
                $items[] = $item;
            }
        }

        return $items;
    }

    /** @return array<array-key, mixed> */
    private function read(string $file): array
    {
        $path = $this->dir.'/'.$file;
        if (! isset(self::$files[$path])) {
            $json = is_file($path) ? file_get_contents($path) : false;
            $data = $json === false ? null : json_decode($json, true);
            if (! is_array($data)) {
                throw new RuntimeException("The page template library file {$file} is missing or not JSON.");
            }
            self::$files[$path] = $data;
        }

        return self::$files[$path];
    }

    /** @param list<string> $words */
    private static function hasAll(string $text, array $words): bool
    {
        return array_all($words, static fn (string $word): bool => str_contains($text, $word));
    }

    /** @param list<string> $words */
    private static function score(string $name, string $query, array $words): int
    {
        $tokens = preg_split('/[^a-z0-9]+/', $name) ?: [];
        $score = str_contains($name, $query) ? 100 : 0;
        if (array_all($words, static fn (string $word): bool => array_any($tokens, static fn (string $token): bool => str_starts_with($token, $word)))) {
            $score += 50;
        }

        return $score + 10 * count(array_filter($words, static fn (string $word): bool => str_contains($name, $word)));
    }
}
