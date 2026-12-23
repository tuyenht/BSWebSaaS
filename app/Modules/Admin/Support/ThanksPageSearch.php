<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Support\SiteSearchWords;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Shared\Support\WordRange;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;

/**
 * The published pages of the current website that match what a member typed in the «Trang cảm ơn» search
 * of the form editor, the most recently changed first: every word typed starts a word of a title in some
 * language (`entry_search_words`, accents and case aside), or an address starts with the text (the slug,
 * in any language). Each test is a range an index serves under RLS, asked per published page of the
 * website, so the posts and the rest of the content are never scanned.
 */
final readonly class ThanksPageSearch
{
    public function __construct(
        private CurrentSite $site,
        private SiteLocale $locales,
    ) {}

    /**
     * At most $limit pages (id, ulid, status) with their titles; null when $query holds nothing to search for.
     *
     * @return Collection<int, Entry>|null
     */
    public function find(SearchQuery $query, int $limit): ?Collection
    {
        if (! $query->searchable()) {
            return null;
        }
        $site = $this->site->id();
        $locales = $this->locales->enabled();
        $address = self::address($query->text);

        return Entry::query()->where('type', 'page')->where('status', 'published')
            ->where(function ($match) use ($query, $site, $locales, $address): void {
                $match->where(function ($title) use ($query, $site, $locales): void {
                    foreach ($query->needles as $needle) {
                        [$range, $values] = WordRange::of('w.word', $needle);
                        $title->whereExists(fn (Builder $words) => $words->selectRaw('1')->from('entry_search_words as w')
                            ->where('w.site_id', $site)
                            ->whereIn('w.locale', $locales)
                            ->whereColumn('w.entry_id', 'entries.id')
                            ->where('w.weight', SiteSearchWords::TITLE)
                            ->whereRaw($range, $values));
                    }
                });
                if ($address !== '') {
                    // the byte-wise operators are leakproof, so the (site_id, locale, slug) index serves them under RLS
                    $upper = WordRange::upperBound($address);
                    $match->orWhereExists(fn (Builder $slugs) => $slugs->selectRaw('1')->from('entry_translations as t')
                        ->where('t.site_id', $site)
                        ->whereIn('t.locale', $locales)
                        ->whereColumn('t.entry_id', 'entries.id')
                        ->whereRaw('t.slug::text ~>=~ ?', [$address])
                        ->whereRaw('t.slug::text ~<~ ?', [$upper]));
                }
            })
            ->with(['translations' => fn ($q) => $q->select(['id', 'entry_id', 'locale', 'title'])])
            ->orderByDesc('updated_at')->orderByDesc('id')->limit($limit)->get(['id', 'ulid', 'status']);
    }

    /** The text as a slug starts: the last part of an address typed, folded, words joined by «-». */
    private static function address(string $text): string
    {
        $parts = explode('/', trim($text, '/ '));

        return trim((string) preg_replace('/[^a-z0-9]+/', '-', VietnameseFold::text((string) end($parts))), '-');
    }
}
