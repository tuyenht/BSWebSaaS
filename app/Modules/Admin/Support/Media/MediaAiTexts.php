<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Media;

use App\Modules\Admin\Support\Ai\AiFormTexts;
use App\Modules\Admin\Support\Ai\SiteTranslationBrief;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;

/**
 * The words of one picture of the media library as its detail drawer holds them (board 12): the
 * description and the title, by language. Nothing is translated while the source language has no
 * description, as the drawer reads a language's state from its description.
 */
final readonly class MediaAiTexts implements AiFormTexts
{
    private const array LIMITS = ['alt' => Media::ALT_MAX_LENGTH, 'title' => Media::TITLE_MAX_LENGTH];

    /**
     * @param  string  $from  the source language
     * @param  array{alt: array<array-key, mixed>, title: array<array-key, mixed>}  $form  the drafts as the browser sent them, by language
     * @param  array{alt: array<string, string>, title: array<string, string>}  $base  the words as stored when the drawer was filled
     */
    public function __construct(
        private string $ulid,
        private string $from,
        private array $form,
        private array $base,
    ) {}

    public function source(): array
    {
        $texts = [];
        foreach (array_keys(self::LIMITS) as $box) {
            $draft = $this->form[$box][$this->from] ?? '';
            $text = is_string($draft) ? PlainText::line($draft) : '';
            if (PlainText::hasVisible($text)) {
                $texts[$box] = $text;
            }
        }

        return isset($texts['alt']) ? $texts : [];
    }

    public function empty(string $to): array
    {
        $media = Media::query()->where('ulid', $this->ulid)->first(['id', 'alt', 'title']);
        $stored = ['alt' => $media->alt ?? [], 'title' => $media->title ?? []];
        $empty = [];
        foreach (array_keys(self::LIMITS) as $box) {
            $draft = $this->form[$box][$to] ?? '';
            if (is_string($draft) && trim($draft) === '' && ! self::filledSince($stored[$box][$to] ?? '', $this->base[$box][$to] ?? '')) {
                $empty[] = $box;
            }
        }

        return $empty;
    }

    /** Whether somebody stored words in a box since the drawer was filled with $base. */
    public static function filledSince(string $stored, string $base): bool
    {
        return $stored !== '' && $stored !== $base;
    }

    public function limit(string $box): int
    {
        return $box === 'alt' ? self::LIMITS['alt'] : self::LIMITS['title'];
    }

    public function keepsLines(string $box): bool
    {
        return false;
    }

    public function partKey(string $to): string
    {
        return 'media:'.$this->ulid.':'.$to;
    }

    public function context(string $from, string $to, array $texts): TranslationContext
    {
        $site = app(SiteTranslationBrief::class)->site($from, $to);
        $title = $this->source()['title'] ?? null;
        // a title that says the same as the description is sent once, as the description
        $at = $title === null || $title === ($this->source()['alt'] ?? null) ? false : array_search($title, $texts, true);

        return new TranslationContext(
            'picture',
            brand: $site['brand'],
            targetBrand: $site['targetBrand'],
            roles: $at === false ? [] : [$at => [TranslationRole::Title]],
            tagline: $site['tagline'],
            about: $site['about'],
        );
    }

    public function lock(): bool
    {
        return Media::query()->where('ulid', $this->ulid)->lockForUpdate()->first(['id']) !== null;
    }

    public function sourceMissing(): string
    {
        return Cast::string(__('media.drw.ai_need_source', ['name' => LangBar::name($this->from)]));
    }

    public function tooLong(string $box): string
    {
        return Cast::string(__($box === 'alt' ? 'media.drw.alt_long' : 'media.drw.title_long', ['max' => $this->limit($box)]));
    }
}
