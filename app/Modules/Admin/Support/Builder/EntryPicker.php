<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Admin\Support\Entries\EntryListFilter;
use App\Modules\Admin\Support\Entries\EntryListQuery;
use App\Modules\Admin\Support\Search\SearchContext;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SiteSearchWords;
use App\Modules\Shared\Support\WordRange;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\SectionProps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The hand-picked posts of an article grid (board 27): what each chosen one is and a search by title to
 * add more. Which posts a member is told about follows the posts list: every post with `entries.view`;
 * without it only those the editor would open (their own with `entries.edit.own`, any with
 * `entries.edit.any`, within the categories they are limited to). Posts are named by ulid.
 *
 * Registered scoped (AdminServiceProvider): the chosen posts of every grid on the page are read in one
 * query and kept for the request, however many times a form is drawn.
 */
final class EntryPicker
{
    /** Search results listed under the search box. */
    public const int RESULTS = 6;

    /** Most published posts tested one by one when what is typed is too common to start from. */
    public const int WALK = 1500;

    /** @var array<string, array<string, array{name: string|null, gone: bool, off: bool, untranslated: bool}>> per site, language and keys */
    private array $chosen = [];

    /** @var array<string, list<array{ulid: string, name: string, meta: string}>> */
    private array $results = [];

    public function __construct(
        private readonly CurrentSite $current,
        private readonly SiteLocale $locales,
        private readonly CategoryScopes $scopes,
    ) {}

    /** Whether this block type's prop is a list of hand-picked posts. */
    public static function picks(string $type, string $prop): bool
    {
        return $type === 'entry_grid' && $prop === 'entry_keys';
    }

    /**
     * Whether an article grid's setting does nothing under its present source (board 27 leaves it out):
     * the category and what narrows, orders or cuts its posts when they are picked by hand (the list is all of them);
     * the categories below while none is chosen.
     * The saved value stays; a number that cannot be saved is still shown, to be put right.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function idle(string $type, string $prop, array $props): bool
    {
        if ($type !== 'entry_grid') {
            return false;
        }
        if (! EntryGridComponent::picked($props)) {
            return $prop === 'include_children' && in_array($props['taxonomy_key'] ?? null, [null, ''], true) && in_array($props['taxonomy_slug'] ?? null, [null, ''], true);
        }

        return match ($prop) {
            'taxonomy_key', 'tabs', 'include_children', 'has_cover', 'sort' => true,
            'limit' => self::savable($props['limit'] ?? null, ListDisplay::LIMIT_MIN, ListDisplay::LIMIT_MAX),
            'offset' => self::savable($props['offset'] ?? null, 0, SectionProps::LIST_OFFSET_MAX),
            default => false,
        };
    }

    /** Whether a saved whole number (or none) passes the save as it is. */
    public static function savable(mixed $value, int $min, int $max): bool
    {
        if ($value === null || $value === '') {
            return true;
        }

        // whole numbers only, as the save takes them (ValidPageJson)
        return (is_int($value) || (is_string($value) && preg_match('/\A\d{1,15}\z/', $value) === 1))
            && $value >= $min && $value <= $max;
    }

    /** Whether the member may be shown any post here. */
    public function allowed(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && ($user->can('entries.view') || $user->can('entries.edit.any') || $user->can('entries.edit.own'));
    }

    /**
     * What each chosen post of the hand-picked grids in $blocks is to the member, by upper-case ulid: its
     * title when they may see it (else null), and whether the page no longer draws it (deleted, not
     * published, hidden for now, or unknown here), whether that is only for now (`off`: published, but in a
     * part the website's plan or a switch leaves out), or has no published version in $locale
     * (the page in that language leaves it out). One query over all the keys.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array<string, array{name: string|null, gone: bool, off: bool, untranslated: bool}>
     */
    public function chosen(array $blocks, string $locale): array
    {
        $keys = [];
        foreach ($blocks as $block) {
            $props = Cast::arr(is_array($block) ? ($block['props'] ?? null) : null);
            if (is_array($block) && ($block['type'] ?? null) === 'entry_grid' && EntryGridComponent::picked($props)) {
                foreach (Cast::arr($props['entry_keys'] ?? null) as $key) {
                    if (is_string($key) && preg_match(SectionProps::ULID_PATTERN, $key) === 1) {
                        $keys[strtoupper($key)] = true;
                    }
                }
            }
        }
        if ($keys === []) {
            return [];
        }
        ksort($keys);
        $memo = $this->current->id().'|'.$locale.'|'.implode(',', array_keys($keys));
        if (isset($this->chosen[$memo])) {
            return $this->chosen[$memo];
        }

        $allowed = $this->allowed();
        $query = Entry::query()->where('entries.type', 'post')->whereIn('entries.ulid', array_keys($keys));
        $query = $allowed ? $this->named($query, $locale) : $query->select(['entries.ulid']);
        $query->addSelect('entries.status');
        [$open, $openBindings] = app(LegalDocumentSection::class)->openEntry('entries.id');
        [$unhidden, $unhiddenBindings] = app(HiddenSections::class)->postsSql();
        $query->selectRaw($open.' as open', $openBindings)
            ->selectRaw('exists (select 1 from entries e where e.site_id = entries.site_id and e.id = entries.id'.$unhidden.') as unhidden', $unhiddenBindings);
        $query->selectSub(EntryGridComponent::publishedVersion(EntryTranslation::query())
            ->whereColumn('entry_translations.entry_id', 'entries.id')
            ->where('entry_translations.locale', $locale)
            ->selectRaw('1')
            ->limit(1), 'translated');
        if ($allowed) {
            [$mine, $mineBindings] = $this->mineSql();
            $query->selectRaw($mine.' as mine', $mineBindings);
        }

        $chosen = array_fill_keys(array_keys($keys), ['name' => null, 'gone' => true, 'off' => false, 'untranslated' => false]);
        foreach ($query->toBase()->get() as $row) {
            $published = ($row->status ?? null) === 'published';
            $shown = (bool) ($row->open ?? false) && (bool) ($row->unhidden ?? false);
            $chosen[strtoupper(Cast::string($row->ulid ?? null))] = [
                'name' => $allowed && (bool) ($row->mine ?? false) ? $this->nameOf($row) : null,
                'gone' => ! $published || ! $shown,
                'off' => $published && ! $shown,
                'untranslated' => ! (bool) ($row->translated ?? false),
            ];
        }

        return $this->chosen[$memo] = $chosen;
    }

    /**
     * Published posts a page may draw with every typed word starting a word of a title (accents and case
     * aside), newest first; with nothing typed, the newest. Those already chosen are left out.
     * `meta`: the main category.
     *
     * @param  list<string>  $chosen
     * @return list<array{ulid: string, name: string, meta: string}>
     */
    public function results(string $search, array $chosen, string $locale): array
    {
        if (! $this->allowed()) {
            return [];
        }
        $typed = SearchQuery::from($search);
        $memo = $this->current->id().'|'.$locale.'|'.implode(',', $chosen).'|'.$typed->text;
        if (isset($this->results[$memo])) {
            return $this->results[$memo];
        }

        $category = DB::table('entry_taxonomies as et')
            ->join('taxonomy_translations as tt', 'tt.taxonomy_id', '=', 'et.taxonomy_id')
            ->whereColumn('et.entry_id', 'entries.id')
            ->where('et.site_id', $this->current->id())
            ->where('et.position', 0)
            ->orderByRaw('tt.locale = ? desc, tt.locale = ? desc', [$locale, $this->locales->default()])
            ->select('tt.name')
            ->limit(1);

        $query = $this->pickable();
        if ($typed->searchable()) {
            $this->whereTitled($query, $typed->needles);
        } elseif (mb_strlen($typed->text) >= SearchQuery::MIN_LENGTH) {
            return $this->results[$memo] = [];   // marks only: no word to search for
        }

        $found = [];
        $rows = $this->named($query, $locale)->selectSub($category, 'category')
            ->whereNotIn('entries.ulid', $chosen)
            // the order the posts list index serves, read backwards
            ->orderByRaw('entries.published_at DESC NULLS LAST, entries.id DESC')
            ->limit(self::RESULTS)
            ->toBase()->get();
        foreach ($rows as $row) {
            $found[] = [
                'ulid' => strtoupper(Cast::string($row->ulid ?? null)),
                'name' => $this->nameOf($row),
                'meta' => Cast::string($row->category ?? null),
            ];
        }

        return $this->results[$memo] = $found;
    }

    /** Whether the member may add this post: one the search could list. */
    public function mayPick(string $key): bool
    {
        return $this->allowed() && $this->pickable()->where('entries.ulid', $key)->exists();
    }

    /**
     * The posts of $keys now in the Trash that the member may see, to be named.
     *
     * @param  list<string>  $keys
     * @return EloquentCollection<int, Entry>
     */
    public function trashed(array $keys): EloquentCollection
    {
        if (! $this->allowed()) {
            return new EloquentCollection;
        }
        [$mine, $mineBindings] = $this->mineSql();

        return Entry::onlyTrashed()->where('entries.type', 'post')->whereIn('entries.ulid', $keys)
            ->whereRaw($mine, $mineBindings)->with('translations')->get();
    }

    /**
     * The published posts visitors may read and this member may see.
     *
     * @return Builder<Entry>
     */
    private function pickable(): Builder
    {
        $default = $this->locales->default();
        $filter = new EntryListFilter('post', 'published', null, '', [], [], [], [], [$default], $default, null, null);
        $query = (new EntryListQuery($filter, $this->current->id(), static fn (Builder $rows) => null))->base();
        app(HiddenSections::class)->exceptPosts($query);
        $query->whereRaw(...app(LegalDocumentSection::class)->openEntry('entries.id'));
        [$mine, $mineBindings] = $this->mineSql();

        return $query->whereRaw($mine, $mineBindings);
    }

    /**
     * Narrows to the posts whose titles, in any language, hold a word starting with each needle. The word
     * index is never read whole, as in the other title searches (SearchContext): each needle is counted up
     * to GATHER; with the rarest under it only the posts that word names are tested, else the newest WALK
     * of the posts $query already allows (its member, plan and document conditions), found among the
     * newest SCAN published ones (of the member's own, when they see only those).
     *
     * @param  Builder<Entry>  $query
     * @param  list<string>  $needles
     */
    private function whereTitled(Builder $query, array $needles): void
    {
        $site = $this->current->id();
        $locales = $this->locales->enabled();
        $select = [];
        $bindings = [];
        foreach ($needles as $i => $needle) {
            [$count, $values] = SearchContext::entryWordCount($needle, $site, $locales);
            $select[] = "{$count} as w{$i}";
            $bindings = [...$bindings, ...$values];
        }
        $row = (array) DB::selectOne('select '.implode(', ', $select), $bindings);
        $counts = array_map(static fn (int $i): int => Cast::int($row["w{$i}"] ?? 0), array_keys($needles));
        if ($counts === [] || min($counts) === 0) {
            $query->whereRaw('false');

            return;
        }

        $list = '{'.implode(',', $locales).'}';
        if (SearchContext::walks($counts)) {
            // the author condition goes inside, before the limit: a member's older posts are not pushed out by
            // everyone else's newer ones, and the index finds them. The other conditions have no index of their
            // own to stop on, so they are tested over a fixed number of posts, never the whole website.
            $author = $this->onlyAuthor();
            $own = $author === null ? '' : ' and entries.author_id = ?';
            $newest = (clone $query)
                ->whereRaw("entries.id = any (array(select entries.id from entries where entries.site_id = ? and entries.type = 'post' and entries.status = 'published' and entries.deleted_at is null{$own} order by entries.published_at desc nulls last, entries.id desc limit ?))", [$site, ...($author === null ? [] : [$author]), SearchContext::SCAN])
                ->orderByRaw('entries.published_at DESC NULLS LAST, entries.id DESC')
                ->limit(self::WALK)->select('entries.id')->toBase();
            $query->whereIn('entries.id', $newest);
        } else {
            [$range, $values] = WordRange::of('w.word', $needles[SearchContext::rarest($counts)]);
            $query->whereRaw("entries.id = any (array(select w.entry_id from entry_search_words w where w.site_id = ? and w.locale = any (?::text[]) and {$range} and w.weight = ?))", [$site, $list, ...$values, SiteSearchWords::TITLE]);
        }
        // the post's own words are read once, by its id, whatever the number of needles
        $all = [];
        $bindings = [];
        foreach ($needles as $needle) {
            [$range, $values] = WordRange::of('w.word', $needle);
            $all[] = "bool_or({$range})";
            $bindings = [...$bindings, ...$values];
        }
        $query->whereRaw('(select '.implode(' and ', $all).' from entry_search_words w where w.site_id = ? and w.entry_id = entries.id and w.locale = any (?::text[]) and w.weight = ?)', [...$bindings, $site, $list, SiteSearchWords::TITLE]);
    }

    /** The member's id when they see only the posts they wrote. */
    private function onlyAuthor(): ?int
    {
        $user = Auth::user();

        return $user instanceof User && ! $user->can('entries.view') && ! $user->can('entries.edit.any') ? (int) $user->id : null;
    }

    /**
     * The condition on `entries` for the posts this member may see.
     *
     * @return array{0: literal-string, 1: list<int|string>}
     */
    private function mineSql(): array
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return ['false', []];
        }
        if ($user->can('entries.view')) {
            return ['true', []];
        }
        $author = $this->onlyAuthor();
        $sql = $author === null ? 'true' : 'entries.author_id = ?';
        $bindings = $author === null ? [] : [$author];
        $within = $this->scopes->allowedTaxonomyIds($user);
        if ($within !== null) {
            $sql .= ' and exists (select 1 from entry_taxonomies main where main.site_id = ? and main.entry_id = entries.id and main.position = 0 and main.taxonomy_id = any(?::bigint[]))';
            array_push($bindings, $this->current->id(), '{'.implode(',', $within).'}');
        }

        return ['('.$sql.')', $bindings];
    }

    /**
     * ulid, and the title in the language being edited and in the website's main language.
     *
     * @param  Builder<Entry>  $query
     * @return Builder<Entry>
     */
    private function named(Builder $query, string $locale): Builder
    {
        $title = fn (string $in): QueryBuilder => DB::table('entry_translations as tr')
            ->whereColumn('tr.entry_id', 'entries.id')
            ->where('tr.site_id', $this->current->id())
            ->where('tr.locale', $in)
            ->select('tr.title')
            ->limit(1);

        return $query->select(['entries.ulid'])
            ->selectSub($title($locale), 'name_here')
            ->selectSub($title($this->locales->default()), 'name_main');
    }

    private function nameOf(object $row): string
    {
        $row = (array) $row;
        $here = trim(Cast::string($row['name_here'] ?? null));
        $main = trim(Cast::string($row['name_main'] ?? null));

        return $here !== '' ? $here : ($main !== '' ? $main : Cast::string(__('entries.unnamed')));
    }
}
