<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Admin\Support\Ai\AiTranslatable;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\BlankEntrySlug;
use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Cms\Support\EntryBlockMediaReconciler;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Support\Cast;

/**
 * One post or page as «Dịch bằng AI» fills its versions (EntryAiTranslation, Ai\AiTranslationRun): the
 * title, the short description, the Google title and description (varchar(255) each) and the body's
 * texts (BlockLayoutTranslation), written back as a version not yet published.
 *
 * @phpstan-import-type Saved from AiTranslatable
 * @phpstan-import-type Written from AiTranslatable
 */
final readonly class EntryAiItem implements AiTranslatable
{
    /** The translatable text fields beside the body, as stored, with the size of each (varchar(255)). */
    private const array FIELDS = ['title' => 255, 'excerpt' => 255, 'seo_title' => 255, 'seo_description' => 255];

    private const array WORDS = [
        'source' => 'entries.ai.err_source',
        'long' => 'entries.ai.err_long',
        'size' => 'entries.ai.err_size',
        'cut' => 'entries.ai.r_cut',
    ];

    public function __construct(
        private Entry $entry,
        private BlockLayoutTranslation $layout,
        private BlankEntrySlug $slugs,
        private EntryBlockMediaReconciler $media,
        private EntryTranslationContext $context,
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

    public function lock(): void
    {
        Entry::query()->whereKey($this->entry->id)->lockForUpdate()->value('id');
    }

    public function write(string $from, string $to, array $saved, array $values, array $byId, int $fieldsDone): array
    {
        $built = $this->layout->applyTranslations($saved['body'], $byId, $from, $to);
        $blocks = $built['body']['blocks'];
        $report = $built['report'];
        $prose = count($blocks) === 1 && ($blocks[0]['type'] ?? null) === EntryProseBody::TYPE;
        if ($prose) {
            // a written body is stored without a source id (TranslatesPageCode does the same)
            unset($blocks[0]['src']);
        }
        $title = Cast::string($values['title'] ?? null);

        $target = EntryTranslation::query()->where('entry_id', $this->entry->id)->where('locale', $to)->first()
            ?? new EntryTranslation(['entry_id' => $this->entry->id, 'locale' => $to, 'status' => 'draft']);
        $target->fill([
            'title' => $title,
            'slug' => trim(Cast::string($target->getAttribute('slug'))) !== '' ? Cast::string($target->getAttribute('slug')) : $this->slugs->make($this->entry, $to, $title),
            'body' => ['blocks' => $blocks],
            'excerpt' => $values['excerpt'] ?? null,
            'seo_title' => $values['seo_title'] ?? null,
            'seo_description' => $values['seo_description'] ?? null,
        ])->save();
        $this->media->reconcile($this->entry);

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
