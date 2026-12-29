<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Theme\Components\SectionText;
use RuntimeException;

/**
 * The sample content of the page template pack (`database/page-templates/`): what a template or a block
 * preset puts on a page for the member to replace (README «Luật chặn khi đăng»). Read here, in Cms, so the
 * publishing actions can refuse a page that still holds it; the builder's template dialog counts with it too.
 *
 *   - `err`: a whole text a template invents (a name, a review, a date) — still word for word, it is not
 *     the member's own. `:brand` stands for the platform's brand name the templates write.
 *   - `warn`: a whole text that may well be true of the member's business («giữ nếu đúng»).
 *   - `sig`: a figure or a price still at the template's value: `stat|<label>|<value>` (a stats item),
 *     `price|<plan>|<price>` (a pricing plan).
 *   - `placeholders`: a `[…]` slot to fill in («[Mã số doanh nghiệp]»).
 *   - the templates' own texts of 8 characters or more (the pack is written in Vietnamese): one of them in
 *     another language's version is text nobody translated. A setting's value («floating», a place's name)
 *     is never one: it is the same in every language.
 *
 * The files are read once per worker and platform name, and only the latest name's copy is kept; nothing here
 * depends on the site (the brand is the platform's), so it is safe under Octane. A text that names the brand
 * counts as a sample under the platform's present name only.
 */
final class TemplateSamples
{
    public const string BRAND = ':brand';

    /** @var array<string, array{err: array<string, true>, warn: array<string, true>, sig: array<string, true>, placeholders: array<string, true>, texts: array<string, true>}> */
    private static array $read = [];

    private readonly string $dir;

    public function __construct(?string $dir = null)
    {
        $this->dir = $dir ?? base_path('database/page-templates');
    }

    /** The brand a template names in place of `:brand`: the platform's own (white-label). */
    public static function brand(): string
    {
        return app(PlatformBrand::class)->name();
    }

    /**
     * The texts $value says, as a template writes them: a formatted text is read paragraph by paragraph
     * without its marks, so sample paragraphs stay known once they are stored as one formatted text.
     *
     * @return list<string>
     */
    public function lines(string $value): array
    {
        if (! str_starts_with($value, '<') || isset($this->data()['texts'][$value])) {
            return [$value];
        }
        $lines = array_map(
            static fn (array $part): string => trim(html_entity_decode(strip_tags(str_replace(['<br />', '<br>'], "\n", $part['html'])), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            SectionText::parts($value),
        );

        return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    /** A whole text a template invents, still word for word. */
    public function isErr(string $text): bool
    {
        return isset($this->data()['err'][$text]);
    }

    /** A whole text of a template that may be true of the member's business. */
    public function isWarn(string $text): bool
    {
        return isset($this->data()['warn'][$text]);
    }

    /** A stats item (`stat`) or a pricing plan (`price`) still at the template's label and value. */
    public function isSig(string $kind, string $label, int $value): bool
    {
        return isset($this->data()['sig'][$kind.'|'.$label.'|'.$value]);
    }

    /**
     * The pack's placeholders found in $text, each once, in the order met.
     *
     * @return list<string>
     */
    public function placeholdersIn(string $text): array
    {
        if (! str_contains($text, '[') || preg_match_all('/\[[^\[\]\n]{2,60}\]/u', $text, $found) === false) {
            return [];
        }
        $known = $this->data()['placeholders'];

        return array_values(array_unique(array_filter($found[0], static fn (string $slot): bool => isset($known[$slot]))));
    }

    /** One of the templates' own Vietnamese texts (8 characters or more), word for word. */
    public function isTemplateText(string $text): bool
    {
        return isset($this->data()['texts'][$text]);
    }

    /**
     * How many texts in $blocks are still the template's sample content: a whole text that is one of the
     * registry's strings to replace (`err`), or a text holding one of its placeholders.
     *
     * @param  array<array-key, mixed>  $blocks
     */
    public function count(array $blocks): int
    {
        $count = 0;
        array_walk_recursive($blocks, function (mixed $value) use (&$count): void {
            foreach (is_string($value) && $value !== '' ? $this->lines($value) : [] as $line) {
                $count += $this->isErr($line) || $this->placeholdersIn($line) !== [] ? 1 : 0;
            }
        });

        return $count;
    }

    /** @return array{err: array<string, true>, warn: array<string, true>, sig: array<string, true>, placeholders: array<string, true>, texts: array<string, true>} */
    private function data(): array
    {
        $brand = self::brand();
        $key = $this->dir."\0".$brand;
        if (! isset(self::$read[$key])) {
            $registry = $this->file('sample-registry.json');
            $set = static fn (string $list, bool $branded = false): array => array_fill_keys(array_map(
                static fn (string $text): string => $branded ? str_replace(self::BRAND, $brand, $text) : $text,
                Cast::strings(is_array($registry[$list] ?? null) ? $registry[$list] : []),
            ), true);
            $texts = [];
            foreach (['templates.json', 'block-presets.json'] as $file) {
                $items = $this->file($file)['items'] ?? null;
                foreach (is_array($items) ? $items : [] as $item) {
                    if (is_array($item)) {
                        self::texts([$item['body'] ?? null, $item['blocks'] ?? null], '', $brand, $texts);
                    }
                }
            }
            self::$read = [$key => [
                'err' => $set('err', true),
                'warn' => $set('warn', true),
                'sig' => $set('sig', true),
                'placeholders' => array_diff_key($set('placeholders'), ['' => true]),
                'texts' => $texts,
            ]];
        }

        return self::$read[$key];
    }

    /**
     * Every text a template writes, as the builder's check reads them (board 27 `tplViCount`): 8 characters
     * or more, with a letter, not a link, an image or an icon. No Vietnamese word is that long, so a value
     * with no space is no sentence (a block's variant, a place's name, a picture's key, an email).
     *
     * @param  array<string, true>  $into
     */
    private static function texts(mixed $value, string $key, string $brand, array &$into): void
    {
        if (is_string($value)) {
            if (mb_strlen($value) >= 8 && str_contains($value, ' ') && preg_match('/\p{L}/u', $value) === 1 && preg_match('/(url|image|icon|href)$/i', $key) !== 1
                && preg_match('#^[/\#]|^https?:#', $value) !== 1) {
                $text = str_replace(self::BRAND, $brand, $value);
                $into[$text] = true;
                // a formatted text has the bold itself in place of its asterisks
                $into[str_replace('**', '', $text)] = true;
            }

            return;
        }
        if (is_array($value)) {
            foreach ($value as $k => $child) {
                self::texts($child, is_string($k) ? $k : $key, $brand, $into);
            }
        }
    }

    /** @return array<array-key, mixed> */
    private function file(string $name): array
    {
        $path = $this->dir.'/'.$name;
        $json = is_file($path) ? file_get_contents($path) : false;
        $data = $json === false ? null : json_decode($json, true);
        if (! is_array($data)) {
            throw new RuntimeException("The page template library file {$name} is missing or not JSON.");
        }

        return $data;
    }
}
