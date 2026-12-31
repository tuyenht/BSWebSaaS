<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Cms\Models\Entry;
use App\Modules\Storefront\Support\PrivacyPolicyLink;

/** The pages a website may choose for its privacy or terms link: those SetChosenPage takes. */
final class ChoosablePages
{
    /**
     * By title, at most 100 (the newest), the chosen ones always among them while they can be chosen.
     *
     * @param  string  $locale  the site's default language
     * @param  list<string>  $chosen
     * @return list<array{ulid: string, label: string}>
     */
    public function all(string $locale, array $chosen): array
    {
        $chosen = array_values(array_filter($chosen, static fn (string $ulid): bool => $ulid !== ''));
        $entries = Entry::query()
            ->where('type', 'page')
            ->where(fn ($query) => PrivacyPolicyLink::showable($query, [$locale]))
            ->with(['translations' => fn ($query) => $query->select(['id', 'entry_id', 'locale', 'title', 'slug'])->where('locale', $locale)])
            ->when($chosen !== [], fn ($query) => $query->orderByRaw('(ulid in ('.implode(', ', array_fill(0, count($chosen), '?')).')) desc', $chosen))
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'ulid']);
        $pages = [];
        foreach ($entries as $entry) {
            $t = $entry->translations->first();
            if ($t !== null) {
                $pages[] = ['ulid' => (string) $entry->ulid, 'label' => $t->title.' · /'.$t->slug];
            }
        }
        usort($pages, fn (array $a, array $b): int => strcmp($a['label'], $b['label']));

        return $pages;
    }
}
