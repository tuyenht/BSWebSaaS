<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Tenancy\Context\SiteLocale;

/**
 * The website's address without a language prefix is the default language's, so an entry that goes on the
 * website for the first time from another language takes its default-language text along.
 *
 * Only a text that has never been on the website goes along: the entry is not live, has no publication
 * date and the default language has no address. One that was on the website and is off it now goes back
 * only by being published itself (TranslationStatus). A draft given a publication date by hand is not
 * carried: the list says the default language is not published, and «Xem» does not link to its address.
 */
final readonly class DefaultLanguageText
{
    public function __construct(private SiteLocale $locales) {}

    /**
     * The default-language text that goes along with a publish or a send of $asked; null when only the
     * asked language moves. Call it under the entry's row lock, before anything is written.
     */
    public function goingWith(Entry $entry, string $asked): ?EntryTranslation
    {
        $default = $this->locales->default();
        if ($asked === $default || $entry->status === EntryStatus::Published->value || $entry->published_at !== null) {
            return null;
        }
        $text = $entry->translations()->where('locale', $default)->first();
        if (! $text instanceof EntryTranslation || $text->status === EntryStatus::Published->value
            || SiteRoute::query()->where('entry_id', $entry->id)->where('locale', $default)->exists()) {
            return null;
        }

        return $text;
    }
}
