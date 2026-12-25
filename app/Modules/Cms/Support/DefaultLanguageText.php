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
 * website from another language takes its default-language text along when that text was never there.
 *
 * A text's address tells: it is written when the text goes on the website and stays when it leaves. One
 * that was on the website and is off it now goes back only by being published itself (TranslationStatus).
 * The entry's publication date tells nothing: a schedule sets it before the entry was ever live, and so
 * does a member by hand.
 */
final readonly class DefaultLanguageText
{
    public function __construct(private SiteLocale $locales) {}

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
            || SiteRoute::query()->where('entry_id', $entry->id)->where('locale', $default)->exists()) {
            return null;
        }

        return $text;
    }
}
