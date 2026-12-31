<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use Collator;

/** The pages a website may choose for its privacy or terms link: those SetChosenPage takes. */
final class ChoosablePages
{
    /** The most pages a list offers. */
    public const int LIMIT = 100;

    /**
     * Slugs that look like a legal page's: Vietnamese and English words, Chinese titles as Slugger reads
     * them out, and Japanese ones as people type them (Slugger makes no slug of a title with kanji). Each starts a word («sofa-luxury» is not «fa-lu»),
     * but the long «puraibashi» (privacy) counts wherever it stands.
     */
    private const string LEGAL_SLUGS = '(^|-)(chinh-sach|dieu-khoan|dieu-kien|quy-dinh|quy-che|bao-mat|rieng-tu|phap-ly|privacy|terms|policy|policies|legal|conditions'
        .'|yin-si|tiao-kuan|yong-hu-xie-yi|fa-lu|(go-?)?riyou?-kiyaku|kojin-jo|tokusho)|puraibashi';

    /**
     * At most LIMIT of them, listed by title. Kept first: the chosen ones while they can be chosen, then
     * those whose slug looks like a legal page's (usually among the oldest of a large website), then the
     * newest.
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
            ->orderByDesc(EntryTranslation::query()->selectRaw('count(*)')->whereColumn('entry_id', 'entries.id')
                ->where('locale', $locale)->where('slug', '~', self::LEGAL_SLUGS))
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get(['id', 'ulid']);
        $pages = [];
        foreach ($entries as $entry) {
            $t = $entry->translations->first();
            if ($t !== null) {
                $pages[] = ['ulid' => (string) $entry->ulid, 'label' => $t->title.' · /'.$t->slug];
            }
        }
        $collator = new Collator('vi_VN');
        usort($pages, fn (array $a, array $b): int => (int) $collator->compare($a['label'], $b['label']));

        return $pages;
    }
}
