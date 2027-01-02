<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Media\Support\MediaRefs;
use App\Modules\Shared\Support\RichTextSanitizer;
use App\Modules\Theme\Components\BlockLists;
use App\Modules\Theme\Components\ButtonLink;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Components\SectionProps;
use Closure;

/**
 * Stored blocks and formatted texts as a machine reads them elsewhere: each file of the library they name by its
 * database id is named by its ulid instead. All other references are ulids, keys, slugs or addresses already
 * and stay as they are stored.
 *
 *  - A file is named in every `image` and `video` prop of a block's schema, lists and look props included, and in
 *    `data-media-id` in formatted text. One that names no file of the website: null, or no picture tag. The
 *    description of a product names its pictures by address alone (html()). An older address in such a prop stays
 *    when it is https.
 *  - A block keeps its type, `id`, `src` and `disabled` (HiddenBlocks: content hidden from visitors must not come
 *    back public). One whose type is not registered has no schema to say which values are ids, so its props are left
 *    out and it is marked `unread`.
 *  - A number stays where the schema has one, and as text where it has free text, which visitors read. Elsewhere it
 *    may be the id of a row: null. So is a text that misses the pattern its prop has.
 *  - A value the schema of a registered block does not describe, as older blocks hold them, is kept but for its
 *    numbers and storage keys: one of them may be the id of a row.
 *
 * Holds no state; no query: refs() says what must be looked up, blocks() and html() are given the answer.
 *
 * @phpstan-type Refs array{ids: list<int>, ulids: list<string>, keys: list<string>, menus: list<string>}
 */
final readonly class SiteExportLabels
{
    private const string NAMED = 'data-media-id';

    /**
     * One tag as RichTextSanitizer prints it (RichHtml::looksSanitized). Where every `<` of a text opens one of these,
     * a browser sees no other tags: `srcdoc`, which it never prints, would hold a page of its own.
     */
    private const string TAG = '~<(/?[a-z][a-z0-9]*+)((?: (?!srcdoc=)[a-z][a-z-]*+="[^"<>]*+")*+)( /)?+>~';

    /** `{website}/{collection}/{name}.{extension}`: the place of a file in the store. */
    private const string KEY = '~\A[^\s/:]+(?:/[^\s/:]+)+\.[a-z0-9]{2,5}\z~i';

    public function __construct(private ComponentRegistry $registry, private MediaUrlResolver $urls) {}

    /**
     * What these blocks and formatted texts name: files by id, by ulid and by the key in their address, and menus.
     *
     * @param  iterable<array<array-key, mixed>>  $lists  block lists
     * @param  iterable<string>  $htmls  descriptions of products
     * @return Refs
     */
    public function refs(iterable $lists, iterable $htmls = []): array
    {
        $ids = [];
        $name = static function (int $id) use (&$ids): null {
            $ids[$id] = $id;

            return null;
        };
        $refs = ['ulids' => [], 'keys' => [], 'menus' => []];
        foreach ($lists as $blocks) {
            $this->named($this->blocks($blocks, $name)['blocks'], $refs);
        }
        foreach ($htmls as $html) {
            $this->named([$html], $refs);
        }

        return ['ids' => array_values($ids), ...array_map(static fn (array $found): array => array_map(strval(...), array_keys($found)), $refs)];
    }

    /**
     * The blocks with $name's ulid for each file they name by id; `unread`: whether one is of a type nobody knows.
     *
     * @param  array<array-key, mixed>  $blocks  as stored
     * @param  Closure(int): (string|null)  $name
     * @return array{blocks: list<array<string, mixed>>, unread: bool}
     */
    public function blocks(array $blocks, Closure $name): array
    {
        $kept = [];
        $unread = false;
        foreach ($blocks as $block) {
            if (! is_array($block)) {
                continue;
            }
            $type = is_string($block['type'] ?? null) ? $block['type'] : '';
            $one = ['type' => $type, ...array_filter(['id' => $block['id'] ?? null, 'src' => $block['src'] ?? null], is_string(...)), ...HiddenBlocks::keyOf($block)];
            if ($this->registry->has($type)) {
                $schema = $this->registry->schemaFor($type);
                $props = is_array($block['props'] ?? null) ? $block['props'] : [];
                $one['props'] = (object) self::props(BlockLists::props($props, $schema), $schema, $name);
            } else {
                $one['unread'] = $unread = true;
            }
            $kept[] = $one;
        }

        return ['blocks' => $kept, 'unread' => $unread];
    }

    /**
     * Formatted text with each picture tag naming its file by ulid. A text that mentions the attribute and has not
     * the shape the sanitizer prints is from before it, and is cleaned first.
     *
     * @param  (Closure(int): (string|null))|null  $name  null for the description of a product, which keeps its pictures by address: a number beside one goes
     */
    public static function html(string $html, ?Closure $name): string
    {
        if (stripos($html, self::NAMED) === false) {
            return $html;
        }
        $clean = static fn (): string => $name === null ? app(RichTextSanitizer::class)->full($html) : app(RichTextSanitizer::class)->cms($html);

        // words alone when even that cannot be read: no id may leave
        return self::tags($html, $name) ?? self::tags($clean(), $name) ?? strip_tags($html);
    }

    /**
     * @param  (Closure(int): (string|null))|null  $name
     * @return string|null null when $html has a `<` that opens no TAG
     */
    private static function tags(string $html, ?Closure $name): ?string
    {
        $out = preg_replace_callback(self::TAG, static function (array $tag) use ($name): string {
            $named = null;
            // attribute by attribute: a value may hold the words of another one
            $rest = (string) preg_replace_callback('~ ([a-z][a-z-]*+)="([^"]*+)"~', static function (array $attribute) use (&$named): string {
                if ($attribute[1] !== self::NAMED) {
                    return $attribute[0];
                }
                $named ??= $attribute[2];   // the first one counts, as in a browser

                return '';
            }, $tag[2]);
            if ($named === null) {
                return $tag[0];
            }
            $id = MediaRefs::id(trim($named));
            $ulid = $tag[1] !== 'img' || $id === null || $name === null ? null : $name($id);
            if ($tag[1] === 'img' && $ulid === null && $name !== null) {
                return '';
            }

            return '<'.$tag[1].($ulid === null ? '' : ' '.self::NAMED.'="'.$ulid.'"').$rest.($tag[3] ?? '').'>';
        }, $html, -1, $tags);

        return $tags === substr_count($html, '<') ? $out : null;
    }

    /**
     * @param  array<array-key, mixed>  $props
     * @param  array<array-key, mixed>  $schema
     * @param  Closure(int): (string|null)  $name
     * @return array<array-key, mixed>
     */
    private static function props(array $props, array $schema, Closure $name): array
    {
        $kept = [];
        foreach ($props as $prop => $value) {
            $spec = $schema[$prop] ?? null;
            if (is_array($spec) && is_string($spec['type'] ?? null)) {
                $kept[$prop] = self::value($value, $spec, $name);
            } elseif (is_string($prop) && str_ends_with($prop, ButtonLink::SUFFIX) && is_array($value)) {
                $kept[$prop] = self::button($value);
            } elseif (($other = self::undescribed($value, $name)) !== null) {
                $kept[$prop] = $other;
            }
        }

        return $kept;
    }

    /**
     * @param  array<array-key, mixed>  $spec
     * @param  Closure(int): (string|null)  $name
     */
    private static function value(mixed $value, array $spec, Closure $name): mixed
    {
        $type = $spec['type'];
        if ($type === 'image' || $type === 'video') {
            return match (true) {
                is_int($value) && $value > 0 => $name($value),
                is_string($value) && preg_match('~\Ahttps://\S+\z~i', $value) === 1 => $value,
                default => null,
            };
        }
        if ($type === 'html') {
            return is_string($value) ? self::html($value, $name) : null;
        }
        $pattern = $spec['pattern'] ?? null;
        if (is_int($value) || is_float($value)) {
            return match (true) {
                $type === 'int' => $value,
                $pattern === null && in_array($type, ['text', 'textarea', 'phone'], true) => (string) $value,
                default => null,
            };
        }
        if (is_string($pattern) && is_string($value) && $value !== '' && preg_match($pattern, $value) !== 1) {
            return null;
        }
        if (! is_array($value)) {
            return $value;
        }
        $of = $spec['of'] ?? null;
        if ($type !== 'list' || ! is_array($of)) {
            return self::undescribed($value, $name);
        }

        // plain values: `of => ['type' => '<string>']`; items with fields otherwise, as SchemaImages tells them apart
        return array_values(is_string($of['type'] ?? null)
            ? array_map(static fn (mixed $item): mixed => self::value($item, $of, $name), $value)
            : array_map(static fn (mixed $item): mixed => is_array($item) ? (object) self::props($item, $of, $name) : null, $value));
    }

    /**
     * What a button does, as stored: words and yes or no. A file named by its place in the store names
     * nothing any more, so that place is left out.
     *
     * @param  array<array-key, mixed>  $do
     */
    private static function button(array $do): object
    {
        unset($do['file'], $do[ButtonLink::RESOLVED]);

        return (object) array_filter($do, static fn (mixed $value): bool => is_string($value) || is_bool($value));
    }

    /**
     * A value no schema describes without what may be an id or a place in the store; null when nothing is left.
     *
     * @param  Closure(int): (string|null)  $name
     */
    private static function undescribed(mixed $value, Closure $name): mixed
    {
        if (is_string($value)) {
            return MediaRefs::id($value) !== null || preg_match(self::KEY, $value) === 1 ? null : self::html($value, $name);
        }
        if (! is_array($value)) {
            return is_bool($value) ? $value : null;
        }
        $kept = array_filter(array_map(static fn (mixed $one): mixed => self::undescribed($one, $name), $value), static fn (mixed $one): bool => $one !== null);

        return array_is_list($value) ? array_values($kept) : $kept;
    }

    /**
     * Add what the strings of $value name beside ids: the file of a button, the menu beside a slider, and every
     * address of a file of the library, wherever it stands.
     *
     * @param  array<array-key, mixed>  $value
     * @param  array{ulids: array<string, true>, keys: array<string, true>, menus: array<string, true>}  $refs
     */
    private function named(array $value, array &$refs): void
    {
        $ulid = static fn (mixed $one): ?string => is_string($one) && preg_match(SectionProps::ULID_PATTERN, trim($one)) === 1 ? strtoupper(trim($one)) : null;
        $file = ($value['k'] ?? null) === 'file' ? $ulid($value['media'] ?? null) : null;
        $menu = $ulid($value['cat_menu'] ?? null);
        if ($file !== null) {
            $refs['ulids'][$file] = true;
        }
        if ($menu !== null) {
            $refs['menus'][$menu] = true;
        }
        foreach ($value as $one) {
            if (is_array($one) || is_object($one)) {
                $this->named((array) $one, $refs);
            } elseif (is_string($one) && str_contains($one, '://')) {
                preg_match_all('~https?://[^\s"\'<>]+~i', $one, $addresses);
                foreach ($addresses[0] as $address) {
                    $key = $this->urls->keyFromUrl($address);
                    if ($key !== null) {
                        $refs['keys'][$key] = true;
                    }
                }
            }
        }
    }
}
