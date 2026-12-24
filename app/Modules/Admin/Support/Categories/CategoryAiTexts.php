<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Categories;

use App\Modules\Admin\Support\Ai\AiFormTexts;
use App\Modules\Admin\Support\Ai\SiteTranslationBrief;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Admin\Support\SectionWords;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Taxonomy\TaxonomyRules;
use App\Modules\Cms\Taxonomy\TaxonomyTree;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Tenancy\Context\CurrentSite;

/**
 * The names of one category as the category panel holds them (board 10), by language: the only text
 * «Dịch» fills there. The address of a language is never the AI's: the panel makes it from the name,
 * as for a typed one. A category being added has nothing stored yet ($category null).
 */
final readonly class CategoryAiTexts implements AiFormTexts
{
    /** The one box of a language. */
    public const string NAME = 'name';

    /**
     * @param  string  $section  the section the category is in, for its own words («Loại văn bản»)
     * @param  Taxonomy|null  $category  read in the current site, or null for one not stored yet
     * @param  int  $userId  the person adding it: a new category has no key of its own to lock a part by
     * @param  string  $from  the source language
     * @param  array<string, string>  $names  the names in the panel, by language
     * @param  array<string, string>  $read  the names stored when the panel was opened, by language
     */
    public function __construct(
        private string $section,
        private ?Taxonomy $category,
        private int $userId,
        private string $from,
        private array $names,
        private array $read,
    ) {}

    public function source(): array
    {
        $name = PlainText::line($this->names[$this->from] ?? '');

        return PlainText::hasVisible($name) ? [self::NAME => $name] : [];
    }

    public function empty(string $to): array
    {
        if (trim($this->names[$to] ?? '') !== '') {
            return [];
        }
        $stored = $this->category === null ? null : TaxonomyTranslation::query()->where('taxonomy_id', $this->category->id)->where('locale', $to)->value('name');

        return self::filledSince(Cast::string($stored), $this->read[$to] ?? '') ? [] : [self::NAME];
    }

    /** Whether somebody stored a name since the panel read $read. */
    public static function filledSince(string $stored, string $read): bool
    {
        return $stored !== '' && $stored !== $read;
    }

    public function limit(string $box): int
    {
        return TaxonomyRules::NAME_MAX;
    }

    public function keepsLines(string $box): bool
    {
        return false;
    }

    public function partKey(string $to): string
    {
        return 'category:'.($this->category === null ? 'new-'.$this->userId : $this->category->ulid).':'.$to;
    }

    public function context(string $from, string $to, array $texts): TranslationContext
    {
        $site = app(SiteTranslationBrief::class)->site($from, $to);

        return new TranslationContext(
            'category',
            brand: $site['brand'],
            targetBrand: $site['targetBrand'],
            roles: [0 => [TranslationRole::Title]],
            tagline: $site['tagline'],
            about: $site['about'],
        );
    }

    /** The lock every change of the website's categories takes, not a row's own. */
    public function lock(): bool
    {
        if ($this->category === null) {
            return true;
        }
        TaxonomyTree::lock(app(CurrentSite::class)->id());

        return Taxonomy::query()->whereKey($this->category->id)->exists();
    }

    public function sourceMissing(): string
    {
        return Cast::string(__('categories.ui_ai_need', ['name' => LangBar::name($this->from)]));
    }

    public function tooLong(string $box): string
    {
        return SectionWords::text($this->section, 'categories.reason_name_invalid');
    }
}
