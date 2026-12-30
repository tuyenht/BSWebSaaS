<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Shared\Contracts\TextTranslator;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Shared\Support\RichTextSanitizer;
use App\Modules\Theme\Components\BlockLists;
use App\Modules\Theme\Components\ButtonLink;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\ItemFields;
use App\Modules\Theme\Components\SectionText;

/**
 * «Tạo bản từ bản nguồn» (owner, 03/12/2026): a language version of a block-built page, made from the
 * source version's body (`entry_translations.body`, `{"blocks": […]}`).
 *
 * - The layout is copied one to one: the same blocks in the same order, every prop that is not text
 *   kept as it is (looks, limits, pictures, button values, shared blocks, product and category keys).
 * - Which props are text is read from each block's schema (ComponentRegistry::schemaFor): `text`,
 *   `textarea` and `html` leaves, at the top level and inside list items, except a prop with a
 *   `pattern` (a key, an anchor) or one marked `translate => false` (an icon or form key, a slug).
 *   Each non-blank text leaf is a segment addressed `<source block id>.<prop path>` (segments()), so
 *   the text can leave as a list and come back by id (applyTranslations(): an outside AI tool, a
 *   person). The one-shot build() sends every distinct text to the TextTranslator in ONE call and
 *   applies the answers by the same road. What is not translated stays in the source language and
 *   is counted as `left`; a formatted-text answer goes through the editor's sanitizer first.
 * - An article grid saved with only its category's slug gets the category's key, the slug read in the
 *   SOURCE language (GridCategoryKey); a slug that names nothing there is left and reported.
 * - The report names each category the copy shows with its name in the target language, or lists it
 *   in `catMiss` when it has none (its grid draws empty there).
 * - Each target block gets a fresh `id` (BlockIds::fresh, the stored-id format) and `src` = its source block's id; a source block with no id
 *   is given one by its place (`b<n>`), returned with the source so a caller can store both (a later
 *   «đồng bộ bố cục», and segment ids that survive a reorder).
 *
 * At most two queries whatever the number of blocks (the slug read, only with a slug block; the
 * category names, only with a keyed block), plus the translator's one call. Reads run in the current
 * site's tenant context (RLS and the site scope): another site's category is never named. Fill-only:
 * a caller checks refusal() on the target first, the target is never overwritten. Holds no state.
 *
 * @phpstan-type Report array{blocks: int, translated: int, left: int, cats: list<array{0: string, 1: string}>, catMiss: list<string>, refs: int, unresolved: list<string>, unknown: list<string>}
 */
final readonly class BlockLayoutTranslation
{
    /** The schema leaf types that hold words a visitor reads. */
    public const array TEXT_TYPES = ['text', 'textarea', 'html'];

    /** refusal(): the target already holds blocks. */
    public const string REFUSE_BLOCKS = 'blocks';

    /** refusal(): the target already holds formatted text. */
    public const string REFUSE_PROSE = 'prose';

    /** The block a formatted-text body is stored in (the «Soạn thảo» document). */
    private const string PROSE_TYPE = 'richtext_html';

    /** A block id kept from the source as it is. */
    private const string ID_PATTERN = '/\A[A-Za-z0-9_-]{1,64}\z/';

    public function __construct(
        private ComponentRegistry $registry,
        private GridCategoryKey $categoryKeys,
        private TextTranslator $translator,
        private RichTextSanitizer $sanitizer,
    ) {}

    /**
     * Why a target body may not be filled, or null when it may: `blocks` when it holds any block other
     * than formatted text, `prose` when its formatted text shows something (text or a picture). A
     * missing body, an empty list or a blank document may be filled.
     */
    public static function refusal(mixed $target): ?string
    {
        $blocks = is_array($target) && is_array($target['blocks'] ?? null) ? $target['blocks'] : [];
        $prose = false;
        foreach ($blocks as $block) {
            if (! is_array($block) || ($block['type'] ?? null) !== self::PROSE_TYPE) {
                return self::REFUSE_BLOCKS;
            }
            $html = Cast::arr($block['props'] ?? null)['html'] ?? null;
            if (is_string($html) && ! self::blankHtml($html)) {
                $prose = true;
            }
        }

        return $prose ? self::REFUSE_PROSE : null;
    }

    /**
     * The source's text as an ordered list of segments: block by block, prop by prop in schema order,
     * each non-blank text leaf addressed `<block id>.<prop path>` (e.g. `b7.heading`, `b9.items.2.q`;
     * list positions count from 0). A block with no id is addressed by its place (`b<n>`, 1-based),
     * the ids applyTranslations() gives the source too, so a pasted list lands on the same props.
     * `type` is the schema leaf type (text, textarea or html). No query.
     *
     * @param  array<array-key, mixed>  $sourceBody
     * @return list<array{id: string, type: string, text: string}>
     */
    public function segments(array $sourceBody): array
    {
        $segments = [];
        foreach ($this->withIds($sourceBody) as $block) {
            $this->mapBlockText($block, function (string $text, string $id, string $type) use (&$segments): string {
                $segments[] = ['id' => $id, 'type' => $type, 'text' => $text];

                return $text;
            });
        }

        return $segments;
    }

    /**
     * The one-shot version: every segment's text, each distinct text once, through the TextTranslator
     * in one call, then applyTranslations() — the same road as a pasted translation.
     *
     * @param  array<array-key, mixed>  $sourceBody
     * @return array{body: array{blocks: list<array<string, mixed>>}, source: array{blocks: list<array<string, mixed>>}, report: Report}
     */
    public function build(array $sourceBody, string $from, string $to): array
    {
        $segments = $this->segments($sourceBody);
        $texts = array_values(array_unique(array_column($segments, 'text')));
        $answers = $texts === [] ? [] : $this->translator->translate($texts, $from, $to);
        $byText = [];
        foreach ($texts as $i => $text) {
            $answer = $answers[$i] ?? null;
            if (is_string($answer)) {
                $byText[$text] = $answer;
            }
        }
        $byId = [];
        foreach ($segments as $segment) {
            if (isset($byText[$segment['text']])) {
                $byId[$segment['id']] = $byText[$segment['text']];
            }
        }

        return $this->applyTranslations($sourceBody, $byId, $from, $to);
    }

    /**
     * The target body and the report, from the source body and the translations by segment id.
     *
     * - A segment with a non-blank translation takes it (a formatted-text one through the editor's
     *   sanitizer, RichTextSanitizer::cms; one that sanitizes to nothing counts as no translation).
     * - A segment with none keeps its source text and is counted in `left`.
     * - An id that names no segment is listed in `unknown` and ignored.
     *
     * @param  array<array-key, mixed>  $sourceBody
     * @param  array<array-key, mixed>  $byId  segment id => translated text
     * @return array{body: array{blocks: list<array<string, mixed>>}, source: array{blocks: list<array<string, mixed>>}, report: Report}
     */
    public function applyTranslations(array $sourceBody, array $byId, string $sourceLocale, string $targetLocale): array
    {
        $source = $this->withIds($sourceBody);

        // legacy slug grids get their category's key, read in the source language (one query, none without one)
        $upgraded = $this->categoryKeys->upgrade($source, $sourceLocale);
        $unresolved = array_values(array_unique([...$upgraded['missing'], ...$upgraded['unkeyed']]));
        /** @var list<array<string, mixed>> $blocks */
        $blocks = array_values($upgraded['blocks']);

        $translated = 0;
        $left = 0;
        $refs = 0;
        $known = [];
        $target = [];
        foreach ($blocks as $block) {
            $block = $this->mapBlockText($block, $this->taker($byId, $known, $translated, $left));
            $refs += $this->links($block);
            $sourceId = $block['id'];
            unset($block['id'], $block['src']);
            $target[] = ['id' => self::freshId(), 'src' => $sourceId] + $block;
        }

        $unknown = [];
        foreach (array_keys($byId) as $id) {
            if (! isset($known[(string) $id])) {
                $unknown[] = (string) $id;
            }
        }

        return [
            'body' => ['blocks' => $target],
            'source' => ['blocks' => $source],
            'report' => [
                'blocks' => count($target),
                'translated' => $translated,
                'left' => $left,
                ...$this->categories($blocks, $sourceLocale, $targetLocale),
                'refs' => $refs,
                'unresolved' => $unresolved,
                'unknown' => $unknown,
            ],
        ];
    }

    /**
     * Pasted translations put straight into blocks that already exist («Mã trang», the update and
     * same-version modes): only text leaves change, the layout, the ids and every other prop stay.
     *
     * - $bySource false: each block's segments are addressed by its own id (the version the text was
     *   copied from); true: by its `src` (a language version made from the source), and a block with
     *   no well-formed src takes nothing.
     * - A translation is taken as applyTranslations() takes one (formatted text through the sanitizer).
     * - `matched`: the blocks that took part (their address is one of the source's block ids,
     *   $sourceIds); `translated` / `left`: their text leaves with / without a translation. No query.
     *
     * @param  array<array-key, mixed>  $blocks
     * @param  array<array-key, mixed>  $byId  segment id => translated text
     * @param  list<string>  $sourceIds
     * @return array{blocks: array<array-key, mixed>, matched: int, translated: int, left: int}
     */
    public function replaceText(array $blocks, array $byId, bool $bySource, array $sourceIds): array
    {
        $ids = array_fill_keys($sourceIds, true);
        $matched = 0;
        $translated = 0;
        $left = 0;
        $known = [];
        foreach ($blocks as $key => $block) {
            if (! is_array($block)) {
                continue;
            }
            /** @var array<string, mixed> $block */
            $address = BlockIds::valid($block[$bySource ? 'src' : 'id'] ?? null);
            if ($address === null || ! isset($ids[$address])) {
                continue;
            }
            $matched++;
            $own = $block['id'] ?? null;
            $block['id'] = $address;
            $block = $this->mapBlockText($block, $this->taker($byId, $known, $translated, $left));
            $block['id'] = $own;
            if ($own === null) {
                unset($block['id']);
            }
            $blocks[$key] = $block;
        }

        return ['blocks' => $blocks, 'matched' => $matched, 'translated' => $translated, 'left' => $left];
    }

    /**
     * A segment's translation as it is written: formatted text through the editor's sanitizer; null
     * when nothing is left of it (blank, or tags alone once sanitized), so the text stays as it is.
     */
    public function written(string $type, string $translation): ?string
    {
        if ($type === 'html') {
            $translation = $this->sanitizer->cms($translation);
            if (self::blankHtml($translation)) {
                return null;
            }
        }

        return PlainText::hasVisible($translation) ? $translation : null;
    }

    /**
     * The text leaf callback both roads share: the translation of the leaf's segment when there is a
     * usable one (counted in $translated), else the text as it is (counted in $left).
     *
     * @param  array<array-key, mixed>  $byId
     * @param  array<string, true>  $known
     * @return callable(string, string, string): string
     */
    private function taker(array $byId, array &$known, int &$translated, int &$left): callable
    {
        return function (string $text, string $id, string $type) use ($byId, &$known, &$translated, &$left): string {
            $known[$id] = true;
            $done = $byId[$id] ?? null;
            $done = is_string($done) ? $this->written($type, $done) : null;
            if ($done === null) {
                $left++;

                return $text;
            }
            $translated++;

            return $done;
        };
    }

    /**
     * The source's blocks, each with an id: its own when it is a well-formed one not taken by an
     * earlier block, else `b<place>` (1-based; `-2`, `-3`… added when that is taken). The same body
     * always gives the same ids.
     *
     * @param  array<array-key, mixed>  $sourceBody
     * @return list<array<string, mixed>>
     */
    private function withIds(array $sourceBody): array
    {
        $blocks = [];
        foreach (BlockLists::blocks(Cast::arr($sourceBody['blocks'] ?? null)) as $block) {
            if (is_array($block)) {
                /** @var array<string, mixed> $block */
                $blocks[] = $block;
            }
        }

        $taken = [];
        $own = [];
        foreach ($blocks as $i => $block) {
            $id = $block['id'] ?? null;
            if (is_string($id) && preg_match(self::ID_PATTERN, $id) === 1 && ! isset($taken[$id])) {
                $taken[$id] = true;
                $own[$i] = $id;
            }
        }
        foreach ($blocks as $i => $block) {
            $id = $own[$i] ?? null;
            if ($id === null) {
                $id = 'b'.($i + 1);
                for ($n = 2; isset($taken[$id]); $n++) {
                    $id = 'b'.($i + 1).'-'.$n;
                }
                $taken[$id] = true;
            }
            $block['id'] = $id;
            if (is_array($block['props'] ?? null)) {
                $block['props'] = SectionText::dropReplaced($block['type'] ?? null, $block['props']);
            }
            $blocks[$i] = $block;
        }

        return $blocks;
    }

    /**
     * The block with each non-blank text leaf replaced by $fn(text, segment id, leaf type). A type that
     * is not registered has no known text: it is kept as it is.
     *
     * @param  array<string, mixed>  $block  with its id
     * @param  callable(string, string, string): string  $fn
     * @return array<string, mixed>
     */
    private function mapBlockText(array $block, callable $fn): array
    {
        $type = $block['type'] ?? null;
        $props = $block['props'] ?? null;
        if (! is_string($type) || ! $this->registry->has($type) || ! is_array($props)) {
            return $block;
        }
        $block['props'] = self::mapText($props, $this->registry->schemaFor($type), $fn, Cast::string($block['id'] ?? null).'.');

        return $block;
    }

    /**
     * @param  array<array-key, mixed>  $props
     * @param  array<array-key, mixed>  $schema
     * @param  callable(string, string, string): string  $fn
     * @return array<array-key, mixed>
     */
    private static function mapText(array $props, array $schema, callable $fn, string $prefix): array
    {
        foreach ($schema as $prop => $spec) {
            if (! is_array($spec)) {
                continue;
            }
            $value = $props[$prop] ?? null;
            $path = $prefix.$prop;
            if (self::translatable($spec)) {
                if (is_string($value) && trim($value) !== '') {
                    $props[$prop] = $fn($value, $path, Cast::string($spec['type'] ?? null));
                }

                continue;
            }

            $of = $spec['of'] ?? null;
            if (($spec['type'] ?? null) !== 'list' || ! is_array($of) || ! is_array($value)) {
                continue;
            }
            // a scalar list has `of => ['type' => '<string>']`; an object list, a map of fields
            $scalarOf = isset($of['type']) && is_string($of['type']);
            foreach ($value as $i => $item) {
                if ($scalarOf) {
                    if (self::translatable($of) && is_string($item) && trim($item) !== '') {
                        $value[$i] = $fn($item, $path.'.'.$i, Cast::string($of['type']));
                    }
                } elseif (is_array($item)) {
                    $value[$i] = self::mapText($item, ItemFields::of($spec, $item), $fn, $path.'.'.$i.'.');
                }
            }
            $props[$prop] = $value;
        }

        return $props;
    }

    /** @param  array<array-key, mixed>  $spec */
    private static function translatable(array $spec): bool
    {
        return in_array($spec['type'] ?? null, self::TEXT_TYPES, true)
            && ! isset($spec['pattern'])
            && ($spec['translate'] ?? true) !== false;
    }

    /**
     * How many buttons and links the block keeps: a button with a value (ButtonLink), any other
     * address prop that is filled, at the top level and inside list items.
     *
     * @param  array<string, mixed>  $block
     */
    private function links(array $block): int
    {
        $type = $block['type'] ?? null;
        $props = $block['props'] ?? null;
        if (! is_string($type) || ! $this->registry->has($type) || ! is_array($props)) {
            return 0;
        }

        return self::countLinks($props, $this->registry->schemaFor($type));
    }

    /**
     * @param  array<array-key, mixed>  $props
     * @param  array<array-key, mixed>  $schema
     */
    private static function countLinks(array $props, array $schema): int
    {
        $count = 0;
        foreach ($schema as $prop => $spec) {
            if (! is_array($spec)) {
                continue;
            }
            $value = $props[$prop] ?? null;
            if (($spec['type'] ?? null) === 'url') {
                $do = ButtonLink::labelProp($spec) !== null ? ($props[$prop.ButtonLink::SUFFIX] ?? null) : null;
                if ((is_array($do) && $do !== []) || (is_string($value) && trim($value) !== '')) {
                    $count++;
                }

                continue;
            }
            $of = $spec['of'] ?? null;
            if (($spec['type'] ?? null) !== 'list' || ! is_array($of) || isset($of['type']) || ! is_array($value)) {
                continue;
            }
            foreach ($value as $item) {
                if (is_array($item)) {
                    $count += self::countLinks($item, ItemFields::of($spec, $item));
                }
            }
        }

        return $count;
    }

    /**
     * The categories the blocks name by key, each once: [source name, target name] for one that has a
     * name in the target language, else its source name (or its key, when this site has no such
     * category) in `catMiss`. One query, none without a keyed block.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return array{cats: list<array{0: string, 1: string}>, catMiss: list<string>}
     */
    private function categories(array $blocks, string $from, string $to): array
    {
        $keys = [];
        foreach ($blocks as $block) {
            $props = Cast::arr($block['props'] ?? null);
            // a hand-picked list keeps its category key unused
            $key = ($block['type'] ?? null) === GridCategoryKey::TYPE && EntryGridComponent::picked($props) ? null : GridCategoryKey::of($props['taxonomy_key'] ?? null);
            if ($key !== null) {
                $keys[$key] = true;
            }
        }
        if ($keys === []) {
            return ['cats' => [], 'catMiss' => []];
        }

        $names = [];
        $rows = TaxonomyTranslation::query()
            ->join('taxonomies', 'taxonomies.id', '=', 'taxonomy_translations.taxonomy_id')
            ->whereIn('taxonomies.ulid', array_keys($keys))
            ->whereIn('taxonomy_translations.locale', [$from, $to])
            ->get(['taxonomies.ulid', 'taxonomy_translations.locale', 'taxonomy_translations.name']);
        foreach ($rows as $row) {
            $key = GridCategoryKey::of($row->getAttribute('ulid'));
            if ($key !== null) {
                $names[$key][Cast::string($row->getAttribute('locale'))] = Cast::string($row->getAttribute('name'));
            }
        }

        $cats = [];
        $missing = [];
        foreach (array_keys($keys) as $key) {
            $key = (string) $key;
            $sourceName = $names[$key][$from] ?? null;
            $targetName = $names[$key][$to] ?? null;
            if ($targetName !== null) {
                $cats[] = [$sourceName ?? $targetName, $targetName];
            } else {
                $missing[] = $sourceName ?? $key;
            }
        }

        return ['cats' => $cats, 'catMiss' => $missing];
    }

    /** Whether formatted text shows nothing: no text, no picture, frame, rule or table. */
    private static function blankHtml(string $html): bool
    {
        if (preg_match('~<(?:img|iframe|hr|table)\b~i', $html) === 1) {
            return false;
        }

        return ! PlainText::htmlHasVisible($html);
    }

    private static function freshId(): string
    {
        return BlockIds::fresh();
    }
}
