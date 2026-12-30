<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Library;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SiteSearchWords;
use App\Modules\Shared\Support\WordRange;
use App\Modules\Storefront\Http\Controllers\LegalDocumentFileController as Address;
use App\Modules\Storefront\Search\SearchText;
use App\Modules\Storefront\Support\ListPage;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * The documents of the library a visitor of the current website may see: posts whose main category is one
 * asked for, published in the page's language and not past their end time, newest first in the order and with
 * the cursor of every list (ListPage). A page of them reads the posts, their words, their addresses and their
 * files in one query each, however many the rows.
 *
 * A search looks at a bounded number of the website's newest published posts, so words that many posts hold, or
 * that no document holds together, never read all of a large website. A page it leaves short then names the last
 * post it looked at, and the next page goes on after that one.
 */
final readonly class LibraryReader
{
    /** Most words of a search that are looked for, as in the site search. */
    private const int MAX_WORDS = 8;

    /** Most published posts one page of a search looks at. */
    private const int EXAMINE = 5000;

    public function __construct(
        private CurrentSite $site,
        private ListPage $lists,
        private LegalDocumentFiles $files,
        private PathBuilder $paths,
        private SiteTime $time,
        private int $examine = self::EXAMINE,
    ) {}

    /**
     * One page of the documents filed under $within, those that hold every word of $text when there is one. A page
     * of a search may hold fewer than a full one, or none, and still have a next one.
     *
     * @param  list<int>  $within  category ids
     * @param  string|null  $after  the ulid the page goes on after; one that names no post is a missing page
     * @return array{rows: list<array<string, mixed>>, next: string|null} `next`: the ulid the next page goes on after
     */
    public function page(string $locale, array $within, string $text, ?string $after): array
    {
        $anchor = null;
        if ($text !== '' && $after !== null) {
            $anchor = Entry::query()->where('ulid', $after)->first(['id', 'status', 'published_at']);
            // a post taken back to draft has lost its date, and with it its place in the list
            abort_if($anchor === null || ($anchor->published_at === null && $anchor->status !== 'published'), 404);
        }
        $words = SiteSearchWords::sequence($text);
        if ($within === [] || ($text !== '' && $words === [])) {
            return ['rows' => [], 'next' => null];
        }
        $query = $this->documents($locale, $within);
        $closed = $text !== '' && $this->hasClosedSection();
        if ($text !== '') {
            $query->whereIn('entries.id', $this->examined($anchor, $closed)->select('entries.id')->limit($this->examine)->toBase());
        }
        foreach (array_slice($words, 0, self::MAX_WORDS) as $i => $word) {
            // the last word, from two letters on, may be the start of one
            $start = $i === count($words) - 1 && mb_strlen($word) >= SearchText::MIN_LENGTH;
            [$sql, $bindings] = $start ? WordRange::of('w.word', $word) : ['w.word = ?', [$word]];
            $query->whereRaw("entries.id in (select w.entry_id from entry_search_words w where w.site_id = ? and w.locale = ? and {$sql})", [$this->site->id(), $locale, ...$bindings]);
        }
        ['rows' => $rows, 'more' => $more] = $this->lists->window($query, Entry::class, ['page' => 1, 'after' => $text === '' ? $after : null]);
        $next = match (true) {
            $more => ListPage::ulidOf($rows->last()),
            $text !== '' => $this->lastExamined($anchor, $closed),
            default => null,
        };

        return ['rows' => $this->rows($rows->all(), $locale), 'next' => $next];
    }

    /**
     * The newest documents of the group $category itself, without $except.
     *
     * @return list<array<string, mixed>>
     */
    public function sameGroup(string $locale, int $category, int $except, int $limit): array
    {
        return $this->rows($this->documents($locale, [$category])->where('entries.id', '<>', $except)
            ->orderByRaw('entries.published_at DESC NULLS LAST, entries.id DESC')->limit($limit)->get()->all(), $locale);
    }

    /**
     * The categories among $within with a published document of their own in $locale (the counts kept with the
     * categories' words, no count made here).
     *
     * @param  list<int>  $within
     * @return list<int>
     */
    public function filled(string $locale, array $within): array
    {
        return array_map(Cast::int(...), array_values(TaxonomyTranslation::query()->where('locale', $locale)
            ->whereIntegerInRaw('taxonomy_id', $within)->where('public_own_count', '>', 0)->pluck('taxonomy_id')->all()));
    }

    /**
     * The day a document last changed: its words, or its file (put on it, or replaced).
     *
     * @return array{updated: string, updatedAt: string}
     */
    public function updated(Entry $entry, EntryTranslation $words, int $file, string $locale): array
    {
        $changed = $words->contentDate($entry->published_at)?->getTimestamp() ?? 0;
        $last = max($changed, $file);
        $day = $last > 0 ? $this->time->forDisplay(CarbonImmutable::createFromTimestampUTC($last)) : null;

        return ['updated' => $day === null ? '' : SiteTime::formatDay($day, $this->time->dateFormat(), $locale), 'updatedAt' => $day?->format('Y-m-d') ?? ''];
    }

    /**
     * The published posts of the website a search looks at, of any section a visitor may read and not past their end
     * time, in the order of the list: those after $anchor (undated ones last). The caller says how many.
     *
     * The condition on official documents stands here only while the website has some to leave out ($closed): on a
     * large website it alone lifts the statement's estimated cost so far that the planner picks a plan of many
     * seconds.
     *
     * @return Builder<Entry>
     */
    private function examined(?Entry $anchor, bool $closed): Builder
    {
        $posts = Entry::query()->where('entries.type', 'post')->where('entries.status', 'published')
            ->where(static fn (Builder $open) => $open->whereNull('entries.expires_at')->orWhere('entries.expires_at', '>', now()))
            ->tap(static fn (Builder $shown) => app(HiddenSections::class)->exceptPosts($shown))
            ->when($closed, static fn (Builder $shown) => $shown->whereRaw(...app(LegalDocumentSection::class)->openEntry('entries.id')))
            ->orderByRaw('entries.published_at DESC NULLS LAST, entries.id DESC');
        if ($anchor === null) {
            return $posts;
        }
        $publishedAt = $anchor->getRawOriginal('published_at');

        return $publishedAt === null
            ? $posts->whereNull('entries.published_at')->where('entries.id', '<', $anchor->id)
            : $posts->where(static fn (Builder $older) => $older
                ->whereRaw('(entries.published_at, entries.id) < (?::timestamptz, ?)', [$publishedAt, $anchor->id])->orWhereNull('entries.published_at'));
    }

    /** Whether the website has official documents it may not show now. */
    private function hasClosedSection(): bool
    {
        [$hidden, $bindings] = app(LegalDocumentSection::class)->hiddenNow();

        return (bool) DB::scalar("select {$hidden}", $bindings);
    }

    /** The public id of the last post a search after $anchor looked at, or null when none is left after it. */
    private function lastExamined(?Entry $anchor, bool $closed): ?string
    {
        $edge = $this->examined($anchor, $closed)->offset($this->examine - 1)->limit(2)->get(['entries.id', 'entries.ulid']);

        return $edge->count() > 1 ? ListPage::ulidOf($edge->first()) : null;
    }

    /**
     * @param  list<int>  $within
     * @return Builder<Entry>
     */
    private function documents(string $locale, array $within): Builder
    {
        return Entry::query()
            ->select(['entries.id', 'entries.site_id', 'entries.ulid', 'entries.type', 'entries.status', 'entries.published_at'])
            ->join('entry_taxonomies as shelf', static fn (JoinClause $join) => $join->on('shelf.entry_id', '=', 'entries.id')->on('shelf.site_id', '=', 'entries.site_id')->where('shelf.position', 0))
            ->whereIntegerInRaw('shelf.taxonomy_id', $within)
            ->where('entries.type', 'post')
            ->where('entries.status', 'published')
            ->where(static fn (Builder $open) => $open->whereNull('entries.expires_at')->orWhere('entries.expires_at', '>', now()))
            ->whereHas('translations', static fn (Builder $words) => $words->where('locale', $locale)->where('status', 'published'))
            ->with(['translations' => static fn ($translations) => $translations
                ->select(['id', 'entry_id', 'site_id', 'locale', 'title', 'content_changed_at', 'updated_at'])->where('locale', $locale)->where('status', 'published'), 'routes' => static fn ($routes) => $routes->where('locale', $locale)]);
    }

    /**
     * @param  array<int, Entry>  $entries  read by documents()
     * @return list<array{title: string, url: string|null, pdf: bool, about: string, updated: string, updatedAt: string, download: string|null}>
     */
    private function rows(array $entries, string $locale): array
    {
        $files = $this->files->of(array_values(array_map(static fn (Entry $entry): int => $entry->id, $entries)));
        $rows = [];
        foreach ($entries as $entry) {
            $words = $entry->translations->first();
            if ($words === null) {
                continue;
            }
            $path = $entry->routes->first()?->path;
            $file = $files[$entry->id][0] ?? null;
            $rows[] = [
                'title' => $words->title,
                'url' => $path === null ? null : $this->paths->publicUrl($path, $locale),
                'pdf' => $file === null || $file['mime'] === 'application/pdf',
                'about' => $file === null ? '' : Media::typeAndSize($file['mime'], $file['size']),
                ...$this->updated($entry, $words, $file['changed'] ?? 0, $locale),
                'download' => $file === null || $path === null ? null : $this->paths->documentFileUrl($file['ulid'], $path, $locale).'?'.Address::MODE.'='.Address::DOWNLOAD,
            ];
        }

        return $rows;
    }
}
