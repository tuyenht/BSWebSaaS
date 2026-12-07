<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteIdentity;

/**
 * What the AI is told about the texts of one post or page it translates (EntryAiTranslation), so a
 * page title is translated as a website label and a Google title as a Google title, not as a
 * paragraph: what each field is by its place in the list sent (the fields come first, each distinct
 * text once, so a text two fields share carries both roles), the entry's kind, whether the page is a
 * navigation page, and the website's brand name in both languages.
 *
 *  - A navigation page: a page some menu item links to, or a page at the top level (no parent page)
 *    whose source title has at most four words, so a page with no menu entry yet is one too when it
 *    sits at the top and is named like a label.
 *  - The brand: the name the website shows in the source language and, when the target language has
 *    its own name (SiteIdentity falls back to the source's), that one.
 *
 * Reads in the current site's tenant context (BelongsToSite + RLS). Holds no state.
 */
final readonly class EntryTranslationContext
{
    /** The most words a top-level page's title may have to be taken as a website label. */
    private const int LABEL_WORDS = 4;

    public function __construct(private SiteIdentity $identity) {}

    /**
     * @param  array<string, string>  $fields  the fields sent, by name (EntryAiTranslation::FIELDS)
     * @param  list<string>  $texts  the list sent, in order
     */
    public function for(Entry $entry, string $from, string $to, array $fields, array $texts): TranslationContext
    {
        $roles = [];
        foreach ($fields as $field => $value) {
            $role = TranslationRole::tryFrom($field);
            $position = array_search($value, $texts, true);
            if ($role !== null && is_int($position)) {
                $roles[$position][] = $role;
            }
        }
        $brand = $this->brand($from);
        $own = $this->brand($to);

        return new TranslationContext(
            kind: $entry->type === 'post' ? 'post' : 'page',
            navigation: $entry->type === 'page' && $this->navigation($entry, $from),
            brand: $brand,
            targetBrand: $own !== $brand ? $own : null,
            roles: $roles,
        );
    }

    /** Whether a menu links to the page, or it is at the top level with a short title (a label, not a sentence). */
    private function navigation(Entry $entry, string $from): bool
    {
        if (MenuItem::query()->where('routable_type', $entry->getMorphClass())->where('routable_id', $entry->id)->exists()) {
            return true;
        }
        $parent = array_key_exists('parent_id', $entry->getAttributes())
            ? $entry->getAttribute('parent_id')
            : Entry::query()->whereKey($entry->id)->value('parent_id');
        if ($parent !== null) {
            return false;
        }
        $title = trim(Cast::string($entry->translations()->where('locale', $from)->value('title')));

        return $title !== '' && count(preg_split('/\s+/u', $title) ?: []) <= self::LABEL_WORDS;
    }

    private function brand(string $locale): ?string
    {
        $name = trim(Cast::string($this->identity->for($locale)['name'] ?? null));

        return $name !== '' ? $name : null;
    }
}
