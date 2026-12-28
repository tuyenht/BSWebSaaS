<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Queries\EntryRevisions;
use App\Modules\Tenancy\Context\SiteLocale;

/**
 * The website's address without a language prefix is the default language's, so an entry that goes on the
 * website from another language takes its default-language text along when that text was never there.
 *
 * One that was on the website and is off it now goes back only by being published itself
 * (TranslationStatus). It was there when it has an address and its entry a publication date already past or a
 * version kept at a publication (a cancelled schedule clears the date). Neither tells alone: a page of a content
 * pack has its address while it is a draft, and a schedule or a member dates an entry that was never live.
 */
final readonly class DefaultLanguageText
{
    public function __construct(private SiteLocale $locales, private EntryRevisions $revisions) {}

    /**
     * The default-language text that goes along with a publish, a send or a workflow move of $asked; null when only the
     * asked language moves. Call it under the entry's row lock, before anything is written.
     */
    public function goingWith(Entry $entry, string $asked): ?EntryTranslation
    {
        $default = $this->locales->default();
        if ($asked === $default || $entry->status === EntryStatus::Published->value) {
            return null;
        }
        $text = $entry->translations()->where('locale', $default)->first();
        if (! $text instanceof EntryTranslation || $text->status === EntryStatus::Published->value
            || $this->wasOnWebsite($entry, $default)) {
            return null;
        }

        return $text;
    }

    private function wasOnWebsite(Entry $entry, string $locale): bool
    {
        return SiteRoute::query()->where('entry_id', $entry->id)->where('locale', $locale)->exists()
            && (($entry->published_at !== null && ! $entry->published_at->isFuture()) || $this->revisions->keptAtPublication($entry, $locale));
    }
}
