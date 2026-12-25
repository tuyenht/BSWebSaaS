<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which versions of a live entry visitors can open: an entry reads `published` as soon as one language
 * is, so a screen that says «Đã đăng» or links to the website asks here. Reads the translations the
 * entry already carries (locale and status), never one query per row; a list that offers only what
 * visitors can open narrows its own query (open()).
 */
final readonly class PublicVersions
{
    public function __construct(private SiteLocale $locales) {}

    /**
     * Null when the entry is not live, or its default-language version is published (all as usual).
     * Otherwise the other published languages visitors can open, in the website's order; none: visitors
     * can open no version. The default language is always public (site_locales' own constraint).
     *
     * @return list<string>|null
     */
    public function insteadOfDefault(Entry $entry): ?array
    {
        return $this->instead($entry->status, array_values($entry->translations
            ->filter(static fn (EntryTranslation $text): bool => $text->status === EntryStatus::Published->value)
            ->map(static fn (EntryTranslation $text): string => $text->locale)->all()));
    }

    /**
     * The same for an entry read as plain data: its status and the languages whose own version is published.
     *
     * @param  list<string>  $published
     * @return list<string>|null
     */
    public function instead(string $status, array $published): ?array
    {
        if ($status !== EntryStatus::Published->value) {
            return null;
        }
        if (in_array($this->locales->default(), $published, true)) {
            return null;
        }

        return array_values(array_intersect($this->locales->public(), $published));
    }

    /**
     * Only the entries visitors can open in some language: live, with a published version in a public one.
     *
     * @param  Builder<Entry>  $entries
     * @return Builder<Entry>
     */
    public function open(Builder $entries): Builder
    {
        return $entries->where('status', EntryStatus::Published->value)->whereHas('translations', $this->version(...));
    }

    /**
     * A version visitors can open once its entry is live: published, in a public language.
     *
     * @param  Builder<EntryTranslation>  $texts
     */
    public function version(Builder $texts): void
    {
        $texts->where('entry_translations.status', EntryStatus::Published->value)->whereIn('entry_translations.locale', $this->locales->public());
    }
}
