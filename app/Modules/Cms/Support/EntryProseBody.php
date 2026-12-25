<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\RichTextSanitizer;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Components\StyleProps;
use App\Modules\Theme\Rendering\RichHtml;

/**
 * The «Soạn thảo» body of the post and page editor (ADR-19, one body / two editors).
 *
 * - A body that is empty or holds ONE formatted-text block (`richtext_html`) is edited as one
 *   rich-text document.
 * - A body made only of text blocks (formatted text and the older plain text, `richtext`: a heading
 *   and paragraphs) that share one look is shown as that one document, the blocks one after the
 *   other: the conversion is one way and happens in memory when the editor opens; the person's save
 *   writes it (the editor keeps a revision of the old body first).
 * - Either may be led by ONE page band (`page_header`, design 07 «Băng tiêu đề trang»): it is kept
 *   apart as it is (`head`), and stored in front of the document.
 * - Any other body is a page layout, edited block by block in «Trình dựng».
 *
 * Pictures: the stored HTML names a library picture by its id (`img[data-media-id]`,
 * RichTextSanitizer::cms); the editor's HTML carries the picture's address instead, built from the
 * content-hash storage key, so no id reaches the browser. forEditor() turns ids into addresses,
 * forStorage() turns addresses of this site's library back into ids and sanitizes the result: the
 * ids it judges are those of the very HTML it returns, which is what is stored. A picture that is
 * not one of this site's library (another site, a pasted link) is counted, never dropped silently.
 * Each direction costs one media query whatever the number of pictures, and of texts when they go
 * together (allForEditor, allForStorage); storing takes a second one only when the texts name pictures
 * both ways, by address and by id. Holds no state.
 *
 * It lives with the content module so that a content action (CreateEntryDraft) stores a written body
 * exactly as the editor does; the admin's own name for it (Admin\Support\EntryProseBody) extends it
 * unchanged, which is why it is not final.
 */
readonly class EntryProseBody
{
    /** The block the document is stored in. */
    public const string TYPE = 'richtext_html';

    /** The older plain-text block a body may be converted from. */
    public const string PLAIN_TYPE = 'richtext';

    /** The page band a written body may be led by, kept as it is in front of the document. */
    public const string HEAD_TYPE = 'page_header';

    /** The editor's width for a picture (the CDN resizes on demand). */
    private const int EDITOR_WIDTH = 1200;

    /**
     * The longest text forStorage() judges (bytes): what a body may hold, plus a margin for the editor's
     * form (an address is longer than an id). Anything longer is over ValidPageJson::MAX_BYTES as it is.
     */
    public const int MAX_SENT_BYTES = ValidPageJson::MAX_BYTES + 65_536;

    /** The longest text forStorage() judges (characters): the same, for a text of many short tags. */
    private const int MAX_SENT_CHARS = ValidPageJson::MAX_HTML_CHARS + 65_536;

    /** The picture attributes the CMS profile keeps besides the id (RichTextSanitizer::cms). */
    private const array KEPT = ['alt', 'data-size', 'data-align'];

    /** An img tag; a quoted value may hold a `>` (older serializers leave it unescaped). */
    private const string IMG = '~<img\b((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>~i';

    public function __construct(private MediaUrlResolver $urls, private RichTextSanitizer $sanitizer) {}

    /**
     * How the editor shows $blocks (as stored: pictures by id): the document in the editor's form, the
     * look props of its blocks (kept as they are; their panel is the builder's), the page band in front
     * of it (`head`, as stored; null when there is none), and whether the body is not already the one
     * formatted-text block the save writes (`converted`). Null when the body is a layout (text()).
     *
     * @param  list<array{type: string, props: array<string, mixed>}>  $blocks
     * @return array{head: array<string, mixed>|null, html: string, look: array<string, mixed>, converted: bool}|null
     */
    public function read(array $blocks): ?array
    {
        $text = self::text($blocks);
        if ($text === null) {
            return null;
        }
        // every formatted text at once: one lookup of its pictures, whatever the number of blocks
        $text['html'] = $this->forEditor($text['html']);

        return $text;
    }

    /**
     * The same reading of blocks the editor holds (pictures by address already): what a layout that
     * is text only again reads as, with nothing looked up.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return array{head: array<string, mixed>|null, html: string, look: array<string, mixed>, converted: bool}|null
     */
    public static function held(array $blocks): ?array
    {
        return self::text($blocks);
    }

    /**
     * The written-body reading of $blocks, its formatted text as it is: none; or, after at most one page
     * band first, one or more text blocks (formatted or plain) that all share one look, so no
     * background, spacing or anchor is lost when they become one block. A band alone, a second band, a
     * band further down, any other block, text blocks of different looks or a block hidden from visitors
     * (written text has no place to say so, and would show it again): null (a layout).
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return array{head: array<string, mixed>|null, html: string, look: array<string, mixed>, converted: bool}|null
     */
    private static function text(array $blocks): ?array
    {
        if ($blocks === []) {
            return ['head' => null, 'html' => '', 'look' => [], 'converted' => false];
        }
        if (HiddenBlocks::any($blocks)) {
            return null;
        }

        $head = ($blocks[0]['type'] ?? null) === self::HEAD_TYPE ? $blocks[0] : null;
        $rest = $head === null ? $blocks : array_slice($blocks, 1);
        if ($rest === []) {
            return null;
        }

        $look = null;
        $html = '';
        foreach ($rest as $block) {
            $type = $block['type'] ?? null;
            /** @var array<string, mixed> $props */
            $props = is_array($block['props'] ?? null) ? $block['props'] : [];
            if ($type !== self::TYPE && $type !== self::PLAIN_TYPE) {
                return null;
            }
            $own = self::look($props);
            if ($look !== null && $own !== $look) {
                return null;
            }
            $look = $own;
            $html .= $type === self::TYPE ? (is_string($props['html'] ?? null) ? $props['html'] : '') : self::fromPlainText($props);
        }

        return [
            'head' => $head,
            'html' => $html,
            'look' => $look,
            'converted' => count($rest) > 1 || ($rest[0]['type'] ?? null) !== self::TYPE,
        ];
    }

    /**
     * The body to store for the editor's document: no block when it holds nothing to show, else the
     * one formatted-text block with its look props. `foreign` counts pictures that are not this
     * site's library pictures (a body holding any must not be saved).
     *
     * @param  array<string, mixed>  $look
     * @return array{blocks: list<array{type: string, props: array<string, mixed>}>, foreign: int}
     */
    public function write(string $html, array $look): array
    {
        $stored = $this->forStorage($html);
        // A text too long to judge is never a blank one: ValidPageJson refuses it, and nothing is stored.
        if ($stored['foreign'] === 0 && ! self::tooLong($html) && self::isBlank($stored['html'])) {
            return ['blocks' => [], 'foreign' => 0];
        }

        return ['blocks' => [['type' => self::TYPE, 'props' => $look + ['html' => $stored['html']]]], 'foreign' => $stored['foreign']];
    }

    /**
     * Stored HTML → the editor's: each library picture gets its address and loses its id. A picture
     * in the library's Trash still shows (its id is kept on the next save, so restoring it brings it
     * back on the website); one gone from the library for good is left out.
     */
    public function forEditor(string $html): string
    {
        return $this->allForEditor([$html])[0];
    }

    /**
     * forEditor() for several texts at once (a layout's blocks): one lookup of all their pictures.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $htmls
     * @return array<TKey, string>
     */
    public function allForEditor(array $htmls): array
    {
        $ids = array_values(array_unique(array_merge([], ...array_values(array_map(RichHtml::imageIds(...), $htmls)))));
        $keys = [];
        if ($ids !== []) {
            foreach (Media::withTrashed()->whereIn('id', $ids)->get(['id', 'storage_key']) as $media) {
                $keys[(int) $media->id] = $media->storage_key;
            }
        }

        return array_map(fn (string $html): string => $this->addressed($html, $keys), $htmls);
    }

    /**
     * The text with each picture shown at its address, from the library rows read for it.
     *
     * @param  array<int, string>  $keys  id => storage key
     */
    private function addressed(string $html, array $keys): string
    {
        $out = preg_replace_callback(self::IMG, function (array $match) use ($keys): string {
            $attributes = self::attributes($match[1]);
            $id = filter_var($attributes['data-media-id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $key = is_int($id) ? ($keys[$id] ?? null) : null;
            if ($key === null) {
                return '';
            }

            return self::tag('src="'.e($this->editorUrl($key)).'"', $attributes);
        }, $html);

        // A pattern that failed (backtrack limit) shows no picture rather than an id.
        return $out ?? (string) preg_replace('~<img\b[^>]*>~i', '', $html);
    }

    /**
     * The editor's HTML → stored, sanitized: each picture whose address is one of this site's library
     * pictures names it by id (address dropped); a tag already naming a picture by id keeps that id only
     * when it is one of this site's library pictures; any other picture is counted as foreign. The
     * HTML is for storing only when `foreign` is 0. A text too long for any body is returned as sent,
     * unjudged: ValidPageJson, which every road runs on what it stores, refuses it.
     *
     * @return array{html: string, foreign: int}
     */
    public function forStorage(string $html): array
    {
        return $this->allForStorage([$html])[0];
    }

    /**
     * forStorage() for several texts at once (a layout's blocks), each judged on its own: one lookup of
     * the pictures they name by address, one of those they name by id.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $htmls
     * @return array<TKey, array{html: string, foreign: int}>
     */
    public function allForStorage(array $htmls): array
    {
        $judged = array_filter($htmls, static fn (string $html): bool => ! self::tooLong($html));
        $ids = $this->idsByAddress($judged);

        $stored = [];
        $foreign = [];
        $named = [];
        $known = [];
        foreach ($judged as $i => $html) {
            [$byId, $own, $foreign[$i]] = $this->nameById($html, $ids);
            $known += $own;
            $stored[$i] = $this->sanitizer->cms($byId);
            // The body casts sanitize once more: that pass finds these same tags when the HTML has purifier's
            // own shape or comes out of it unchanged; anything else is not what was judged, so it is refused.
            if (! RichHtml::looksSanitized($stored[$i]) && $this->sanitizer->cms($stored[$i]) !== $stored[$i]) {
                $foreign[$i] = max(1, $foreign[$i]);
            }
            $named[$i] = self::idsIn($stored[$i]);
        }
        $known = self::ownPictures($named, $known);

        $out = [];
        foreach ($htmls as $i => $html) {
            $out[$i] = isset($stored[$i], $named[$i], $foreign[$i])
                ? ['html' => $stored[$i], 'foreign' => $foreign[$i] + count(array_filter($named[$i], static fn (?int $id): bool => $id === null || ! isset($known[$id])))]
                : ['html' => $html, 'foreign' => 0];
        }

        return $out;
    }

    /** Whether a text is longer than any body may hold; ValidPageJson refuses it, so it is not read. */
    private static function tooLong(string $html): bool
    {
        return strlen($html) > self::MAX_SENT_BYTES || mb_strlen($html) > self::MAX_SENT_CHARS;
    }

    /**
     * The library pictures of this site these texts name by address: storage key => id, in one lookup.
     *
     * @param  array<array-key, string>  $htmls
     * @return array<array-key, mixed>
     */
    private function idsByAddress(array $htmls): array
    {
        $keys = [];
        foreach ($htmls as $html) {
            preg_match_all(self::IMG, $html, $matches);
            foreach ($matches[1] as $raw) {
                $key = $this->keyOf(self::attributes($raw));
                if ($key !== null) {
                    $keys[$key] = true;
                }
            }
        }

        return $keys === [] ? [] : Media::withTrashed()->whereIn('storage_key', array_keys($keys))->pluck('id', 'storage_key')->all();
    }

    /**
     * Each picture whose address is one of this site's library pictures named by its id, the address
     * deciding over an id sent with it. A tag naming a picture by id alone is left for ownPictures(); any
     * other is taken out and counted. Reads the tags as the browser writes them: it converts, it does
     * not protect (a tag it cannot read is judged, like every other, in the sanitized HTML).
     *
     * @param  array<array-key, mixed>  $ids  storage key => id (idsByAddress)
     * @return array{0: string, 1: array<int, true>, 2: int} the HTML, the ids put in, the pictures taken out
     */
    private function nameById(string $html, array $ids): array
    {
        $known = [];
        $foreign = 0;
        $out = preg_replace_callback(self::IMG, function (array $match) use ($ids, &$known, &$foreign): string {
            $attributes = self::attributes($match[1]);
            $key = $this->keyOf($attributes);
            if ($key === null && self::sentId($attributes) !== null) {
                return $match[0];
            }
            $id = $key !== null ? Cast::int($ids[$key] ?? null) : 0;
            if ($id < 1) {
                $foreign++;

                return '';
            }
            $known[$id] = true;

            return self::tag('data-media-id="'.$id.'"', $attributes);
        }, $html);

        // A pattern that failed (backtrack limit): nothing was converted, so every picture is refused.
        return $out === null ? [$html, [], max(1, (int) preg_match_all(self::IMG, $html))] : [$out, $known, $foreign];
    }

    /**
     * What each picture of $stored (RichTextSanitizer::cms output: every `<` opens a tag, every value is
     * double-quoted and escaped) names: a library id, or null for one that names none. A text that could
     * not be read counts as one such picture.
     *
     * @return list<int|null>
     */
    private static function idsIn(string $stored): array
    {
        if (preg_match_all('~<img\b([^>]*)>~i', $stored, $matches) === false) {
            return [null];
        }

        return array_map(static fn (string $raw): ?int => self::sentId(self::attributes($raw)), $matches[1]);
    }

    /**
     * The ids among $named (idsIn, one list per text) that are pictures of this site's library, Trash
     * included. The browser never gets an id (forEditor), so none is trusted: those not in $known, just
     * read from the library, are looked up — the tenant scope and RLS read only this site's rows, and
     * none without a site.
     *
     * @param  array<array-key, list<int|null>>  $named
     * @param  array<int, true>  $known
     * @return array<int, true>
     */
    private static function ownPictures(array $named, array $known): array
    {
        $unknown = [];
        foreach ($named as $ids) {
            foreach ($ids as $id) {
                if ($id !== null && ! isset($known[$id])) {
                    $unknown[$id] = true;
                }
            }
        }

        return $known + ($unknown === [] ? [] : array_fill_keys(
            array_map(Cast::int(...), Media::withTrashed()->whereIn('id', array_keys($unknown))->pluck('id')->all()),
            true,
        ));
    }

    /**
     * The library id a tag in the stored form names, or null.
     *
     * @param  array<string, string>  $attributes
     */
    private static function sentId(array $attributes): ?int
    {
        $id = filter_var($attributes['data-media-id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($id) ? $id : null;
    }

    /**
     * The address the editor shows a library picture at: the resized one when it can be read back
     * to its storage key (Cloudflare and static drivers), else the file itself.
     */
    public function editorUrl(string $key): string
    {
        $url = $this->urls->url($key, self::EDITOR_WIDTH);

        return $this->urls->keyFromUrl($url) === $key ? $url : $this->urls->fileUrl($key);
    }

    /**
     * Older plain-text block props → formatted text, drawn as the plain-text block drew them: the
     * heading as a level-2 heading, a line break kept as a line break, text between two pairs of
     * asterisks closed in the same line bold, everything else escaped. Empty paragraphs are left out.
     *
     * @param  array<string, mixed>  $props
     */
    public static function fromPlainText(array $props): string
    {
        $html = '';
        $heading = $props['heading'] ?? null;
        if (is_scalar($heading) && trim((string) $heading) !== '') {
            $html .= '<h2>'.e(trim((string) $heading)).'</h2>';
        }

        foreach ((array) ($props['paragraphs'] ?? []) as $paragraph) {
            if (! is_scalar($paragraph) || trim((string) $paragraph) === '') {
                continue;
            }
            $lines = array_map(self::bold(...), preg_split('/\R/u', (string) $paragraph) ?: []);
            $html .= '<p>'.implode('<br>', $lines).'</p>';
        }

        return $html;
    }

    /**
     * The look props of a block (StyleProps), in a fixed order so two blocks compare by value.
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    public static function look(array $props): array
    {
        $look = array_intersect_key($props, array_flip(StyleProps::RESERVED));
        ksort($look);

        return $look;
    }

    /** A short plain-text glimpse of the document (the builder's row for it). */
    public static function preview(string $html, int $limit = 56): string
    {
        $text = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5)));

        return mb_strlen($text) > $limit ? rtrim(mb_substr($text, 0, $limit)).'…' : $text;
    }

    /** Whether the HTML shows nothing: no text, no picture, frame, rule or table. */
    public static function isBlank(string $html): bool
    {
        if (preg_match('~<(?:img|iframe|hr|table)\b~i', $html) === 1) {
            return false;
        }

        return preg_replace('/[\s\x{00A0}\x{200B}]+/u', '', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)) === '';
    }

    /** One line of a plain-text paragraph, as the plain-text block draws it. */
    private static function bold(string $line): string
    {
        $parts = explode('**', $line);
        $closed = count($parts) - (count($parts) % 2 === 0 ? 1 : 0);
        $out = '';
        foreach ($parts as $index => $part) {
            if ($index >= $closed && $index > 0) {
                $out .= '**'.e($part);
            } else {
                $out .= $index % 2 === 1 ? '<strong>'.e($part).'</strong>' : e($part);
            }
        }

        return $out;
    }

    /**
     * The storage key a picture's address names in this site's library form, or null.
     *
     * @param  array<string, string>  $attributes
     */
    private function keyOf(array $attributes): ?string
    {
        $src = html_entity_decode($attributes['src'] ?? '', ENT_QUOTES | ENT_HTML5);

        return $src !== '' ? $this->urls->keyFromUrl($src) : null;
    }

    /**
     * An img tag with $first, then the kept attributes as they were written (HTML-escaped values).
     *
     * @param  array<string, string>  $attributes
     */
    private static function tag(string $first, array $attributes): string
    {
        $tag = '<img '.$first;
        foreach (self::KEPT as $name) {
            if (isset($attributes[$name])) {
                $tag .= ' '.$name.'="'.e(html_entity_decode($attributes[$name], ENT_QUOTES | ENT_HTML5)).'"';
            }
        }

        return $tag.'>';
    }

    /**
     * The double-quoted attributes of a tag (the browser writes every attribute that way).
     *
     * @return array<string, string>
     */
    private static function attributes(string $raw): array
    {
        preg_match_all('~\s([a-zA-Z][a-zA-Z0-9-]*)="([^"]*)"~', ' '.$raw, $pairs, PREG_SET_ORDER);
        $attributes = [];
        foreach ($pairs as [, $name, $value]) {
            $attributes[strtolower($name)] ??= $value;
        }

        return $attributes;
    }
}
