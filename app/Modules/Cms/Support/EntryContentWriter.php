<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Exceptions\RouteConflictException;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Validation\EntryContentRules;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaRefs;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Components\BlockLists;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Components\SchemaImages;
use App\Modules\Theme\Rendering\TemplateCatalog;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;

/**
 * Writes one language's content, in the shape RecordEntryRevision::snapshot takes it, onto an entry
 * through the editor's own checks and side effects (design.md §8): the same title/slug/block rules
 * (EntryContentRules), the route moved with a 301 when a live entry's slug changes (RouteSync), and
 * the block image usage index rebuilt (EntryBlockMediaReconciler). Every road that puts stored
 * content back onto an entry — a revision restore today — writes through here, so they cannot drift.
 *
 * Three steps, called in order: read() checks a snapshot can be written today, withoutMissingMedia()
 * drops references to media that has left the library, write() stores it. A snapshot taken earlier
 * (a revision) first passes withoutMissingBlocks(), which drops the places of shared blocks deleted since. The status is never
 * touched and no revision is recorded: which revision kind (and for which languages) is the caller's
 * decision, made from what write() returns. write() runs in the caller's transaction and takes no
 * lock of its own.
 *
 * @phpstan-type EntryContent array{title: string, slug: string, blocks: list<array{type: string, props: array<array-key, mixed>, disabled?: true}>, excerpt: string|null, seo_title: string|null, seo_description: string|null, og_image_id: int|null, author_name?: string|null, cover_alt?: string|null, focus_keyword?: string|null, template_override: string|null, cover_media_id: int|null, meta: array<array-key, mixed>, page_kind?: string|null}
 */
final readonly class EntryContentWriter
{
    /** Length of the varchar columns a snapshot's optional strings are written into. */
    private const int COLUMN_LIMIT = 255;

    /** entry_translations_status_check. */
    private const array TRANSLATION_STATES = ['draft', 'pending', 'published', 'archived'];

    public function __construct(
        private EntryContentRules $rules,
        private ComponentRegistry $registry,
        private RouteSync $routes,
        private EntryBlockMediaReconciler $media,
        private SiteLocale $locales,
    ) {}

    /**
     * The snapshot as content that may be written today, or null when it cannot be. Its format
     * version must be one this code reads, every field must have its type and fit its column, a
     * template must name a layout the theme has, and the title, slug and blocks must pass the rules
     * an editor save passes (title/slug ≤ 200). A layout the entry already stores is accepted as it is
     * ($keptTemplate): the editor offers only the post variants, so refusing an older stored layout
     * would block every save.
     * A page's kind (page_kind) is read when the snapshot has the key: one of the kinds or null, a plain
     * page as null; the page's template_override then follows it (PageKind::templateOf). A kind on a post
     * is refused, or with $dropMisfit read as none.
     * With $dropMisfit a layout that does not fit is read as null (a restore of an old snapshot). A
     * shared block the entry stores now ($keptRefs, EntryContentRules::storedRefs) is accepted once it
     * is gone, as the editor accepts it.
     *
     * @param  array<array-key, mixed>  $snapshot
     * @param  list<string>|Closure(): list<string>  $keptRefs
     * @return EntryContent|null
     */
    public function read(array $snapshot, string $entryType, ?string $keptTemplate = null, bool $dropMisfit = false, array|Closure $keptRefs = []): ?array
    {
        $body = $snapshot['body'] ?? null;
        $blocks = is_array($body) ? ($body['blocks'] ?? []) : null;
        // an older version may keep other keys: checked and written as the editor reads it
        $blocks = is_array($blocks) ? BlockLists::blocks($blocks) : null;
        $meta = $snapshot['meta'] ?? [];
        $title = $snapshot['title'] ?? null;
        $slug = $snapshot['slug'] ?? null;
        $strings = [];
        $ids = [];

        foreach (['excerpt', 'seo_title', 'seo_description', 'template_override'] as $key) {
            $value = $snapshot[$key] ?? null;
            // varchar(255) columns: a longer value would fail the write with a database error.
            if ($value !== null && (! is_string($value) || mb_strlen($value) > self::COLUMN_LIMIT)) {
                return null;
            }
            $strings[$key] = $value;
        }

        // A template names a layout the theme lists for this kind of page: one that does not exist
        // would break the live page, and one of another role (a list layout on a post) renders wrongly.
        $template = $strings['template_override'];
        if ($template !== null && $template !== $keptTemplate && ! $this->templateFits($template, $entryType)) {
            if (! $dropMisfit) {
                return null;
            }
            $strings['template_override'] = null;
        }

        foreach (['og_image_id', 'cover_media_id'] as $key) {
            $value = $snapshot[$key] ?? null;
            if ($value !== null && ! (is_int($value) && $value > 0)) {
                return null;
            }
            $ids[$key] = $value;
        }

        // A page's kind, the same way as the words above: a snapshot written before pages had a kind
        // leaves the page's kind as it is. A page's own layout follows its kind.
        $kind = [];
        if (array_key_exists('page_kind', $snapshot)) {
            $value = $snapshot['page_kind'];
            $picked = is_string($value) ? PageKind::tryFrom($value) : null;
            if ($value !== null && $picked === null) {
                return null;
            }
            if ($picked !== null && $entryType !== 'page') {
                if (! $dropMisfit) {
                    return null;
                }
                $picked = null;
            }
            if ($entryType === 'page') {
                $picked = PageKind::stored($picked);
                $kind['page_kind'] = $picked?->value;
                $strings['template_override'] = PageKind::templateOf($picked);
            }
        }

        // The byline is carried only when the snapshot has the key: one written before it existed
        // leaves the post's author as it is rather than clearing it. Stored as one line of plain
        // text, empty as null (EntryContentRules::authorName).
        $author = [];
        if (array_key_exists('author_name', $snapshot)) {
            $value = $snapshot['author_name'];
            $value = is_string($value) ? EntryContentRules::authorName($value) : ($value === null ? null : false);
            if ($value === false) {
                return null;
            }
            $author['author_name'] = $value;
        }

        // The featured image's words, the same way: a snapshot written before they existed leaves
        // this language's words as they are (EntryContentRules::coverAlt).
        $alt = [];
        if (array_key_exists('cover_alt', $snapshot)) {
            $value = $snapshot['cover_alt'];
            $value = is_string($value) ? EntryContentRules::coverAlt($value) : ($value === null ? null : false);
            if ($value === false) {
                return null;
            }
            $alt['cover_alt'] = $value;
        }

        // The focus keyword, the same way: a snapshot written before it existed leaves this
        // language's keyword as it is (EntryContentRules::focusKeyword).
        $keyword = [];
        if (array_key_exists('focus_keyword', $snapshot)) {
            $value = $snapshot['focus_keyword'];
            $value = is_string($value) ? EntryContentRules::focusKeyword($value) : ($value === null ? null : false);
            if ($value === false) {
                return null;
            }
            $keyword['focus_keyword'] = $value;
        }

        if (($snapshot['v'] ?? null) !== RecordEntryRevision::FORMAT
            || ! is_string($title) || ! is_string($slug) || ! is_array($blocks) || ! is_array($meta)
            || $this->rules->metaErrors($meta) !== []
            || Validator::make([
                'title' => $title, 'slug' => $slug, 'blocks' => $blocks,
                'excerpt' => $strings['excerpt'], 'seo_title' => $strings['seo_title'], 'seo_description' => $strings['seo_description'],
            ], $this->rules->rules($keptRefs))->fails()) {
            return null;
        }

        // Stored exactly as the editor stores a block: its type, its props and whether it is hidden from
        // visitors, nothing else.
        $normalized = [];
        foreach ($blocks as $block) {
            if (is_array($block) && is_string($block['type'] ?? null)) {
                $normalized[] = ['type' => $block['type'], 'props' => is_array($block['props'] ?? null) ? $block['props'] : []] + HiddenBlocks::keyOf($block);
            }
        }

        return [
            'title' => $title,
            'slug' => $slug,
            'blocks' => $normalized,
            'excerpt' => $strings['excerpt'],
            'seo_title' => $strings['seo_title'],
            'seo_description' => $strings['seo_description'],
            'og_image_id' => $ids['og_image_id'],
            'template_override' => $strings['template_override'],
            'cover_media_id' => $ids['cover_media_id'],
            'meta' => $meta,
        ] + $author + $alt + $keyword + $kind;
    }

    /**
     * Whether an entry's own layout is acceptable: in the theme's template list and of the entry type's
     * role (a post takes post layouts and the post variants, a page takes page layouts).
     */
    private function templateFits(string $template, string $entryType): bool
    {
        return TemplateCatalog::fitsEntry($template, $entryType);
    }

    /**
     * Drop every place in a snapshot's body that shows a shared block this site no longer has (deleted
     * since the snapshot was taken), as withoutMissingMedia drops a missing picture: the storefront
     * would draw nothing there, and refusing it would make the version impossible to restore. Called
     * before read(). Returns the snapshot and how many places were dropped. One site-scoped query
     * (BelongsToSite + RLS), only when the body places any; a draft block counts as present.
     *
     * @param  array<array-key, mixed>  $snapshot
     * @return array{0: array<array-key, mixed>, 1: int}
     */
    public function withoutMissingBlocks(array $snapshot): array
    {
        $body = $snapshot['body'] ?? null;
        $blocks = is_array($body) ? ($body['blocks'] ?? null) : null;
        if (! is_array($blocks)) {
            return [$snapshot, 0];
        }
        $ulids = BlockReference::ulids($blocks);
        if ($ulids === []) {
            return [$snapshot, 0];
        }
        $found = array_map(static fn (mixed $ulid): string => strtoupper(Cast::string($ulid)), ContentBlock::query()->whereIn('ulid', $ulids)->pluck('ulid')->all());
        $missing = array_diff($ulids, $found);
        if ($missing === []) {
            return [$snapshot, 0];
        }

        $kept = array_values(array_filter($blocks, static fn (mixed $block): bool => ! in_array(BlockReference::ulid($block), $missing, true)));
        $body['blocks'] = $kept;
        $snapshot['body'] = $body;

        return [$snapshot, count($blocks) - count($kept)];
    }

    /**
     * Drop every reference to media no longer in this site's library (RLS-scoped, Trash excluded —
     * the same test the editor's pickers apply): the OG image and the cover id become null, an old
     * cover key in meta becomes its file's id (or goes when no file has it), block image props are
     * cleared (the block and its text stay).
     * Returns the content and how many references were dropped. Two queries at most.
     *
     * The files kept are read FOR KEY SHARE (with $lock, every writer: call it inside the transaction
     * that writes the content), so a purge of one of them waits for that write to commit and then finds
     * the entry through its usage row; it never leaves an id naming a file that is gone. A preview of
     * what a restore would do writes nothing and passes false.
     *
     * @param  EntryContent  $content
     * @return array{0: EntryContent, 1: int}
     */
    public function withoutMissingMedia(array $content, bool $lock = true): array
    {
        $blockIds = [];
        foreach ($content['blocks'] as $i => $block) {
            $blockIds[$i] = SchemaImages::ids($block['props'], $this->registry->schemaFor($block['type']));
        }

        $referenced = array_merge([], ...array_values($blockIds));
        foreach ([$content['og_image_id'], $content['cover_media_id']] as $id) {
            if ($id !== null) {
                $referenced[] = $id;
            }
        }
        $referenced = array_values(array_unique($referenced));

        $existing = [];
        if ($referenced !== []) {
            foreach (Media::query()->whereIn('id', $referenced)->when($lock, fn (Builder $query) => $query->lock('for key share'))->pluck('id') as $id) {
                if (is_numeric($id)) {
                    $existing[] = (int) $id;
                }
            }
        }

        $dropped = 0;
        $named = $content['cover_media_id'] !== null;

        foreach ($content['blocks'] as $i => $block) {
            $missing = array_diff($blockIds[$i], $existing);
            if ($missing !== []) {
                $dropped += count($missing);
                $content['blocks'][$i]['props'] = SchemaImages::retain($block['props'], $this->registry->schemaFor($block['type']), $existing);
            }
        }

        foreach (['og_image_id', 'cover_media_id'] as $key) {
            if ($content[$key] !== null && ! in_array($content[$key], $existing, true)) {
                $content[$key] = null;
                $dropped++;
            }
        }

        // The cover is written as EntryCover::stored writes it: a version that named it by id drops what
        // meta.image_url holds beside it (the id decided alone, also when it names no file any more); a
        // glyph or an outside address is the cover of the version and stays; a storage key names nothing.
        if ($named) {
            unset($content['meta']['image_url']);
        } else {
            $meta = EntryCover::glyphOrAddressOnly($content['meta']);
            $dropped += count($content['meta']) - count($meta);
            $content['meta'] = $meta;
        }

        return [$content, $dropped];
    }

    /**
     * Whether writing this content would change the shared fields (template, cover, meta, a page's kind), which
     * belong to every language's page — the same test write() makes, on a copy of the entry, so a
     * question asked before a restore says what the restore will do.
     *
     * @param  EntryContent  $content
     */
    public function changesShared(Entry $entry, array $content): bool
    {
        $probe = clone $entry;
        $probe->fill(self::sharedOf($entry, $content));

        return $probe->isDirty(['template_override', 'cover_media_id', 'meta', 'page_kind']);
    }

    /**
     * Whether writing this content as $locale would change the share picture every language shows: only the
     * default language sets it.
     *
     * @param  EntryContent  $content
     */
    public function changesShare(Entry $entry, string $locale, array $content): bool
    {
        return $locale === $this->locales->default()
            && MediaRefs::id($entry->translationFor($locale)?->og_image_id) !== $content['og_image_id'];
    }

    /**
     * The entry's fields the content writes. A page's layout always follows the kind it ends up with
     * (the content's, else the one it has): a version saved before pages had a kind cannot put back a
     * layout its kind does not give.
     *
     * @param  EntryContent  $content
     * @return array<string, mixed>
     */
    private static function sharedOf(Entry $entry, array $content): array
    {
        $fields = [
            'template_override' => $content['template_override'],
            'cover_media_id' => $content['cover_media_id'],
            'meta' => $content['meta'],
        ];
        if ($entry->type === 'page') {
            $kind = array_key_exists('page_kind', $content)
                ? (is_string($content['page_kind']) ? PageKind::tryFrom($content['page_kind']) : null)
                : $entry->page_kind;
            if (array_key_exists('page_kind', $content)) {
                $fields['page_kind'] = $kind;
            }
            $fields['template_override'] = PageKind::templateOf(PageKind::stored($kind));
        }

        return $fields;
    }

    /**
     * Store the content: the shared fields (template, cover, meta, a page's kind) on the entry, the rest on the
     * locale's translation — created when the entry has lost that language since. Other languages'
     * text is never touched, except their words for the picture, emptied when the picture changes.
     * The share picture is every language's: it is written only for the language that sets it ($setsShare,
     * the website's default unless the caller says), and a change of it drops the other versions' own.
     * Returns the saved translation and whether the shared fields changed (they belong to every
     * language's page, so the caller then records every language).
     * With $shareGone the content's picture is none only because its file left the library: that is not a
     * removal, and the other versions keep their own.
     *
     * @param  EntryContent  $content
     * @return array{translation: EntryTranslation, shared_changed: bool}
     *
     * @throws RouteConflictException the new address of live content belongs to other content
     */
    public function write(Entry $entry, string $locale, array $content, ?bool $setsShare = null, bool $shareGone = false): array
    {
        $setsShare ??= $locale === $this->locales->default();
        $coverBefore = [$entry->getAttribute('cover_media_id'), $entry->getAttribute('meta')];
        $entry->fill(self::sharedOf($entry, $content));
        $sharedChanged = $entry->isDirty();
        // the same picture keeps its words
        $coverChanged = ! EntryCover::same($coverBefore[0], $coverBefore[1], $entry->getAttribute('cover_media_id'), $entry->getAttribute('meta'));
        $entry->save();

        $translation = $entry->translations()->firstOrNew(['locale' => $locale]);
        $previousSlug = $translation->exists ? $translation->slug : null;

        $translation->fill([
            'title' => $content['title'],
            'slug' => $content['slug'],
            'body' => ['blocks' => $content['blocks']],
            'excerpt' => $content['excerpt'],
            'seo_title' => $content['seo_title'],
            'seo_description' => $content['seo_description'],
        ] + ($setsShare ? ['og_image_id' => $content['og_image_id']] : []) + (array_key_exists('author_name', $content) ? ['author_name' => $content['author_name']] : [])
            // words for the picture: the content's own; a version saved before they existed keeps this
            // language's while the picture stays, and drops them with a picture it changes
            + (array_key_exists('cover_alt', $content) ? ['cover_alt' => $content['cover_alt']] : ($coverChanged ? ['cover_alt' => null] : []))
            // the focus keyword: the content's own; a version saved before it existed keeps this language's
            + (array_key_exists('focus_keyword', $content) ? ['focus_keyword' => $content['focus_keyword']] : []));
        if (! $translation->exists) {
            // A language the entry lost since: it comes back in the entry's status, as an editor save
            // creates it — within the states a translation can hold (no scheduled/private there).
            $translation->status = in_array($entry->status, self::TRANSLATION_STATES, true) ? $entry->status : 'draft';
        }
        $shareChanged = $setsShare && ($translation->exists ? $translation->isDirty('og_image_id') : $content['og_image_id'] !== null);
        $translation->save();
        if ($shareChanged && ! $shareGone && EntryShareImage::clearOthers($entry, $locale)) {
            $sharedChanged = true;
        }
        if ($coverChanged) {
            // the picture is every language's: the other languages' words described the one it replaced
            EntryCoverWords::clearOthers($entry, $locale);
        }

        // Live content at a new address: move the route and leave a 301, children included. Not
        // live = no route to move; the next publish checks the path.
        if ($entry->status === 'published' && $translation->status === 'published' && $previousSlug !== $translation->slug) {
            $this->routes->sync($entry, $locale, $translation->slug);
            $this->routes->syncDescendants($entry, $locale);
        }

        $this->media->reconcile($entry);

        return ['translation' => $translation, 'shared_changed' => $sharedChanged];
    }
}
