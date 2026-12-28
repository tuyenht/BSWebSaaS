<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Admin\Support\Ai\AiTranslationRun;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\BlankEntrySlug;
use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Cms\Support\EntryBlockMediaReconciler;
use App\Modules\Identity\Models\User;

/**
 * «Dịch sang N ngôn ngữ» / «Dịch bản X» of the content editor (board 07): one EMPTY language version of
 * a post or page made by AI from the SAVED source version (the site's default language), and stored as
 * a version not yet published. The run itself (the plan, the size limits, the pause and busy guards,
 * holding and charging the words, the short fields, the report and the mark) is the one every editor
 * shares (Ai\AiTranslationRun); what a post or page sends and how its version is written is
 * EntryAiItem's:
 *
 *  - What is sent, in ONE call per part: the title, the short description, the Google title and
 *    description, and the body's text (BlockLayoutTranslation::segments: block headings, labels,
 *    paragraphs, formatted text), each distinct text once.
 *  - The body: a block-built page keeps its layout one to one (BlockLayoutTranslation::applyTranslations:
 *    the same blocks, every prop that is not text, fresh ids with `src`, category keys, the categories
 *    named in the target language); a written body is its one formatted-text block, sanitized.
 *  - The version: title, link (BlankEntrySlug, from the translated title), short description, Google
 *    title and description, body; a new version is a draft (status `draft`), an existing empty one
 *    keeps its status. Nothing is published, no revision is recorded (nothing reached visitors), and
 *    block pictures are indexed as for any save (EntryBlockMediaReconciler). «Dịch lại bản X» over a
 *    version that holds text writes as the member's own save would (EntryAiItem::replace).
 *
 * Livewire\Concerns\TranslatesWithAi authorizes (EntryPolicy update) and refuses an editor with unsaved
 * changes first. Every read and write runs in the current site's tenant context. Holds no state.
 *
 * @phpstan-import-type Result from AiTranslationRun
 * @phpstan-import-type Plan from AiTranslationRun
 */
final readonly class EntryAiTranslation
{
    /**
     * A part whose translated texts hold fewer than this share of the words it held counts toward the
     * pause (it is still written and charged only for what came back).
     */
    public const int PARTIAL_MIN_PERCENT = AiTranslationRun::PARTIAL_MIN_PERCENT;

    public function __construct(
        private AiTranslationRun $run,
        private BlockLayoutTranslation $layout,
        private BlankEntrySlug $slugs,
        private EntryBlockMediaReconciler $media,
        private EntryTranslationContext $context,
    ) {}

    /**
     * The whole run before any part is sent (AiTranslationRun::plan). Charges nothing.
     *
     * @param  list<string>  $codes
     * @return Plan
     */
    public function plan(Entry $entry, string $from, array $codes): array
    {
        return $this->run->plan($this->item($entry), $from, $codes);
    }

    /**
     * One part: translate $entry's saved $from version into its empty $to version (AiTranslationRun::run).
     *
     * @return Result
     */
    public function run(Entry $entry, string $from, string $to): array
    {
        return $this->run->run($this->item($entry), $from, $to);
    }

    /**
     * The «AI vừa dịch» marks of one entry's versions, by language: the source language and the report.
     *
     * @param  list<string>  $locales
     * @return array<string, array{from: string, lines: list<string>}>
     */
    public static function marks(string $ulid, array $locales): array
    {
        return AiTranslationRun::marks(static fn (int $siteId, string $locale): string => EntryAiItem::markKeyOf($siteId, $ulid, $locale), $locales);
    }

    /** The version was saved from the editor: it is no longer «AI vừa dịch — chưa kiểm». */
    public static function forget(string $ulid, string $locale): void
    {
        AiTranslationRun::forget(static fn (int $siteId, string $locale): string => EntryAiItem::markKeyOf($siteId, $ulid, $locale), $locale);
    }

    /**
     * $entry as the AI run fills it (Livewire\Concerns\TranslatesWithAi); $actor, the member a version
     * is translated again for («Dịch lại bản X», written as their own save would be).
     */
    public function item(Entry $entry, ?User $actor = null): EntryAiItem
    {
        return new EntryAiItem($entry, $this->layout, $this->slugs, $this->media, $this->context, $actor);
    }
}
