<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Tenancy\Context\SiteLocale;

/**
 * Which versions of a live entry visitors can open: an entry reads `published` as soon as one language
 * is, so a screen that says «Đã đăng» or links to the website asks here. Reads the translations the
 * entry already carries (locale and status), never one query per row.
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
        if ($entry->status !== EntryStatus::Published->value) {
            return null;
        }
        $published = $entry->translations
            ->filter(static fn (EntryTranslation $text): bool => $text->status === EntryStatus::Published->value)
            ->map(static fn (EntryTranslation $text): string => $text->locale)->values()->all();
        if (in_array($this->locales->default(), $published, true)) {
            return null;
        }

        return array_values(array_intersect($this->locales->public(), $published));
    }
}
