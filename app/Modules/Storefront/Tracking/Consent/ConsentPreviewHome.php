<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Tenancy\Context\SiteLocale;

/**
 * The page «Xem trước trên website» of the cookie notice opens: the website's Home page in one
 * language. The preview and the button that opens it ask this one lookup, so a button is never offered
 * for an address that answers 404. Who may preview that page is the caller's question
 * (EntryPolicy::preview).
 */
final readonly class ConsentPreviewHome
{
    public function __construct(private SiteLocale $locales) {}

    /** The page whose link in $locale is the root; null when the website has none, or has $locale off. */
    public function find(string $locale): ?Entry
    {
        if (! $this->locales->isEnabled($locale)) {
            return null;
        }

        return Entry::query()
            ->where('type', 'page')
            ->whereIn('id', EntryTranslation::query()->select('entry_id')->where('locale', $locale)->whereIn('slug', [PathBuilder::HOME_SLUG, '']))
            ->addSelect([EntryCover::KEY => EntryCover::keySubquery()])
            ->orderBy('id')
            ->first();
    }
}
