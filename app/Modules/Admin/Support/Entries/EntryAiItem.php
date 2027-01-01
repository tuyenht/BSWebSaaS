<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Admin\Support\Ai\AiTranslatable;
use App\Modules\Admin\Support\Ai\AiTranslationRun;
use App\Modules\Admin\Support\Ai\AiWriteRefused;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Exceptions\EntryDraftRejectedException;
use App\Modules\Cms\Exceptions\PublishBlockedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\BlankEntrySlug;
use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EntryBlockMediaReconciler;
use App\Modules\Cms\Support\ScheduledSubPages;
use App\Modules\Cms\Support\SectionWrites;
use App\Modules\Cms\Support\TranslationStatus;
use App\Modules\Cms\Validation\EntryContentRules;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Components\HiddenBlocks;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

/**
 * One post or page as «Dịch bằng AI» fills its versions (EntryAiTranslation, Ai\AiTranslationRun): the
 * title, the short description, the Google title and description (each kept to what the editor saves,
 * EntryContentRules) and the body's texts (BlockLayoutTranslation), written back as a version not yet
 * published.
 *
 * «Dịch lại bản X» (a version that holds text, the member having confirmed it is replaced) writes as
 * the member's own save from the editor would ($actor): a live post or page whose edits this member
 * makes into its pending change (SaveEntryDraft::holdsBack: an approval workflow, a change already
 * open, or no right to publish) gets the translation in that change, visitors keeping the live
 * version; otherwise the version is written in place, its link kept (its status too, except for a text
 * that was on the website and is now off it: TranslationStatus), and on live content
 * the text it held and the new one are both kept in the history (RecordEntryRevision). Refused while
 * the post is approved for later (nothing is written to it until «Hủy hẹn giờ») or its change was sent
 * for review; a change the member's own save would see refused (its checks, the category limits) is
 * answered with that save's words (Ai\AiWriteRefused). The version's fingerprint (version()) is its
 * stored row and the post's pending change, as read.
 *
 * @phpstan-import-type Saved from AiTranslatable
 * @phpstan-import-type Written from AiTranslatable
 */
final readonly class EntryAiItem implements AiTranslatable
{
    /** The translatable text fields beside the body, as stored, each with the most the editor saves (EntryContentRules::rules). */
    private const array FIELDS = ['title' => EntryContentRules::TITLE_MAX, 'excerpt' => 255, 'seo_title' => 255, 'seo_description' => 255];

    private const array WORDS = [
        'source' => 'entries.ai.err_source',
        'long' => 'entries.ai.err_long',
        'size' => 'entries.ai.err_size',
        'cut' => 'entries.ai.r_cut',
        'short' => '',
    ];

    public function __construct(
        private Entry $entry,
        private BlockLayoutTranslation $layout,
        private BlankEntrySlug $slugs,
        private EntryBlockMediaReconciler $media,
        private EntryTranslationContext $context,
        private ?User $actor = null,
    ) {}

    public function fields(): array
    {
        return self::FIELDS;
    }

    public function lines(): array
    {
        return [];
    }

    public function saved(string $from): ?array
    {
        $source = EntryTranslation::query()->where('entry_id', $this->entry->id)->where('locale', $from)
            ->first(['id', 'title', 'excerpt', 'seo_title', 'seo_description', 'body']);
        if ($source === null || trim($source->title) === '') {
            return null;
        }
        $body = Cast::arr($source->getAttribute('body'));
        $fields = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $value = Cast::string($source->getAttribute($field));
            if (trim($value) !== '') {
                $fields[$field] = $value;
            }
        }

        return ['fields' => $fields, 'body' => $body, 'segments' => $this->layout->segments($body)];
    }

    public function filled(): array
    {
        return array_map(static fn (array $state): int => $state['done'], EntryLangStates::read($this->entry->id));
    }

    public function partKey(string $to): string
    {
        return $this->entry->id.':'.$to;
    }

    public function context(string $from, string $to, array $fields, array $texts): TranslationContext
    {
        return $this->context->for($this->entry, $from, $to, $fields, $texts);
    }

    public function writable(array $segment, string $answer): bool
    {
        return $this->layout->written($segment['type'], $answer) !== null;
    }

    /**
     * The section and the member's limits were read before the AI was asked, and the post's category may have moved
     * while it worked: the refusals and the write after this read them anew.
     */
    public function lock(): void
    {
        Entry::query()->whereKey($this->entry->id)->lockForUpdate()->value('id');
        app(SectionResolver::class)->flush();
        app(CategoryScopes::class)->forgetReach();
    }

    public function writeRefusal(array $codes): ?string
    {
        $entry = Entry::withTrashed()->find($this->entry->id);
        if ($this->actor === null || ! $entry instanceof Entry) {
            return null;
        }
        // a scheduled post goes live in every language it holds: a new one is a write to it like any other
        $lock = app(SaveEntryDraft::class)->scheduleLock($entry, $this->actor);
        if ($lock !== null) {
            return Cast::string(__('entries.err_'.$lock));
        }
        // a first version makes the page's link in that language, part of the address of the pages under it: it is
        // always written in place (write()), on live content too, never into the pending change
        foreach ($codes as $code) {
            $below = app(ScheduledSubPages::class)->heldBy($entry, $this->actor, [$code => null]);
            if ($below !== null) {
                // of several languages asked for at once, the one that is held is named: the others can be made alone
                return (count($codes) > 1 ? LangBar::name($code).': ' : '').$below;
            }
        }

        return null;
    }

    public function replaceRefusal(string $to): ?string
    {
        $entry = Entry::withTrashed()->find($this->entry->id);
        if ($this->actor === null || ! $entry instanceof Entry || $entry->trashed()) {
            return 'entries.ai.err_language';
        }
        $lock = app(SaveEntryDraft::class)->scheduleLock($entry, $this->actor);
        if ($lock !== null) {
            return 'entries.err_'.$lock;
        }
        $closed = app(SectionWrites::class)->refusal($entry);
        if ($closed !== null) {
            return $closed;   // the sentence itself: it names the section, and __() leaves words that are no key as they are
        }

        return app(SaveEntryDraft::class)->changeLocked($entry, $this->actor) ? 'entries.change_err_change_locked' : null;
    }

    public function version(string $to): string
    {
        $row = EntryTranslation::query()->where('entry_id', $this->entry->id)->where('locale', $to)
            ->first(['title', 'slug', 'excerpt', 'seo_title', 'seo_description', 'body', 'status', 'updated_at']);
        $change = EntryDraft::query()->where('entry_id', $this->entry->id)->first(['content', 'workflow_state', 'updated_at']);

        return AiTranslationRun::fingerprint([$row?->getAttributes(), $change?->getAttributes()]);
    }

    public function write(string $from, string $to, array $saved, array $values, array $byId, int $fieldsDone, bool $replace = false): array
    {
        // the plan may have changed since the run was asked for: the charge goes back with the part's savepoint
        $closed = app(SectionWrites::class)->refusal($this->entry);
        if ($closed !== null) {
            throw new AiWriteRefused($closed);
        }
        // and the post may have left the categories this member is limited to while the AI worked (lock())
        $scopes = app(CategoryScopes::class);
        if ($this->actor !== null && $scopes->isLimited($this->actor)
            && ! $scopes->coversEntry($this->actor, $now = Entry::withTrashed()->findOrFail($this->entry->id))) {
            throw new AiWriteRefused(EntryRefusal::scopeWhy($now->type, $scopes->refusal($this->actor)));
        }
        $built = $this->layout->applyTranslations($saved['body'], $byId, $from, $to);
        $blocks = $built['body']['blocks'];
        $report = $built['report'];
        $prose = count($blocks) === 1 && ($blocks[0]['type'] ?? null) === EntryProseBody::TYPE && ! HiddenBlocks::is($blocks[0]);
        if ($prose) {
            // a written body is stored without a source id (TranslatesPageCode does the same)
            unset($blocks[0]['src']);
        }
        $title = Cast::string($values['title'] ?? null);
        $text = [
            'title' => $title,
            'body' => ['blocks' => $blocks],
            'excerpt' => $values['excerpt'] ?? null,
            'seo_title' => $values['seo_title'] ?? null,
            'seo_description' => $values['seo_description'] ?? null,
        ];

        if ($replace) {
            $this->replace($to, $text);
        } else {
            $target = EntryTranslation::query()->where('entry_id', $this->entry->id)->where('locale', $to)->first()
                ?? new EntryTranslation(['entry_id' => $this->entry->id, 'locale' => $to, 'status' => 'draft']);
            $target->fill([
                'slug' => trim(Cast::string($target->getAttribute('slug'))) !== '' ? Cast::string($target->getAttribute('slug')) : $this->slugs->make($this->entry, $to, $title),
            ] + $text);
            if ($target->exists) {
                // a new one starts as a draft; the entry as it stands under the row lock, not as the job began
                TranslationStatus::beforeSave(Entry::withTrashed()->findOrFail($this->entry->id), $target);
            }
            $target->save();
            $this->media->reconcile($this->entry);
        }

        $toName = LangBar::name($to);
        $tail = [];
        if ($report['catMiss'] !== []) {
            $tail[] = Cast::string(__('entries.code.r_cat_miss', ['lang' => $toName, 'list' => implode(', ', $report['catMiss'])]));
        }

        return [
            'head' => self::reportLine($toName, $prose, $report['blocks'], $report['translated'] + $fieldsDone, $report['cats']),
            'left' => $report['left'],
            'tail' => $tail,
        ];
    }

    /**
     * «Dịch lại bản X», under the entry's row lock (lock()), its refusals read again just before
     * (replaceRefusal): into the pending change when this member's save would go there, else onto the
     * version, its link kept, with the text it held and the new one in the history of live
     * content.
     *
     * @param  array{title: string, body: array{blocks: list<array<string, mixed>>}, excerpt: string|null, seo_title: string|null, seo_description: string|null}  $text
     */
    private function replace(string $to, array $text): void
    {
        $actor = $this->actor ?? throw new LogicException('A version is replaced for a member only.');
        $entry = Entry::withTrashed()->findOrFail($this->entry->id);
        $drafts = app(SaveEntryDraft::class);
        if ($drafts->holdsBack($entry, $actor)) {
            // the link is the change's, else the live one: left out, it is kept
            try {
                $change = $drafts->handle($entry, $actor, $to, $text);
            } catch (EntryDraftRejectedException $e) {
                throw new AiWriteRefused($e->userMessage(), previous: $e);
            } catch (AuthorizationException $e) {
                throw new AiWriteRefused($e->getMessage() !== '' ? $e->getMessage() : Cast::string(__('entries.err_update_forbidden')), previous: $e);
            }
            // the change is saved again, even with the same text: its fingerprint moves on
            AiTranslationRun::movedOn($change);

            return;
        }

        // gone since the fingerprint was read (it is read under the same row lock, so not expected):
        // refused in plain words, the charge going back with the part's savepoint
        $target = EntryTranslation::query()->where('entry_id', $entry->id)->where('locale', $to)->first()
            ?? throw new AiWriteRefused(Cast::string(__('entries.ai.err_changed')));
        $live = $entry->status === 'published';
        $revisions = app(RecordEntryRevision::class);
        if ($live && $target->status === EntryStatus::Published->value) {
            // written straight onto the website: refused as «Cập nhật» is, the charge going back
            try {
                PublishBlockedException::guardLive($entry, $to, $text['body']['blocks']);
            } catch (PublishBlockedException $blocked) {
                throw new AiWriteRefused($blocked->getMessage(), previous: $blocked);
            }
        }
        if ($live) {
            // the text it held stays in the history (written only when it is not the newest one there already)
            $revisions->forLocale($entry, $target, RevisionKind::Baseline, $actor);
        }
        $target->fill($text);
        TranslationStatus::beforeSave($entry, $target);
        $target->save();
        // saved again, even with the same text: its fingerprint moves on
        AiTranslationRun::movedOn($target);
        $this->media->reconcile($entry);
        if ($live) {
            $revisions->forLocale($entry, $target, RevisionKind::Edit, $actor);
        }
    }

    public function words(string $what): string
    {
        return self::WORDS[$what] ?? 'entries.ai.err_failed';
    }

    public function markKey(int $siteId, string $locale): string
    {
        return self::markKeyOf($siteId, $this->entry->ulid, $locale);
    }

    public static function markKeyOf(int $siteId, string $ulid, string $locale): string
    {
        return "entry-ai-translated:v1:{$siteId}:{$ulid}:{$locale}";
    }

    /**
     * «Bản X: giữ N khối đúng bố cục bản nguồn · dịch M đoạn chữ · chuyên mục tự khớp: …» (board 07).
     *
     * @param  list<array{0: string, 1: string}>  $cats
     */
    private static function reportLine(string $lang, bool $prose, int $blocks, int $texted, array $cats): string
    {
        $line = $prose || $blocks === 0
            ? Cast::string(__('entries.ai.r_prose', ['lang' => $lang, 'texts' => $texted]))
            : Cast::string(__('entries.ai.r_blocks', ['lang' => $lang, 'blocks' => $blocks, 'texts' => $texted]));
        if ($cats !== []) {
            $line .= Cast::string(__('entries.code.r_cats', ['list' => implode(', ', array_map(static fn (array $c): string => $c[0].' → '.$c[1], $cats))]));
        }

        return $line;
    }
}
