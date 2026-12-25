<?php

namespace App\Modules\Cms\Components;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Support\DisplayDate;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Cms\Support\GridCategoryKey;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\JobFacts;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Support\PostsInLanguage;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Media\Support\MediaRefs;
use App\Modules\Shared\Contracts\Component;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\SectionProps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A DATA-BOUND grid of published posts in ONE taxonomy (selected by its fixed key, `taxonomy_key`; a
 * block saved before the key existed names it by its localized slug, `taxonomy_slug`), or of posts picked
 * by hand (`source: picked`, `entry_keys`, in that order). A category list can take in the posts of the
 * categories below it (`include_children`), hold only those with a cover (`has_cover`), start from the oldest
 * or go by title (`sort`) and skip its first `offset` posts. No index holds "has a cover": a website above about 50,000 posts
 * of which few have one is the moment to add a partial index for it.
 * Rendered as rich cards (image / title / short outcome / sector). Like LatestPostsComponent
 * it pulls from a different object than the page and is auto-scoped to the current site (RLS);
 * unlike it, it filters by taxonomy and carries a richer card. Reusable — drives the An Vinh
 * projects (du-an) grid, but takes any category.
 *
 * `variant` picks the look: the default list, icon cards (services), project cards or news cards
 * (the same cards as the category list pages). Every card look reads the same query; news cards add
 * the site's time zone for their dates (one settings read).
 */
final readonly class EntryGridComponent implements Component
{
    /** Cards display ~480px wide; 640 (the next width on the Worker whitelist) keeps them crisp on retina. */
    private const int CARD_WIDTH = 640;

    /** The widths a card photo offers through srcset. */
    public const array CARD_SRCSET_WIDTHS = [320, 640, 768, 960, 1280];

    /**
     * Server-resolved, like `locale`: the language of `taxonomy_slug` when it is not the page's
     * (a shared block with no body in the page's language, ReusableBlockExpander).
     */
    public const string SLUG_LANGUAGE = 'slug_language';

    /** The most the job count shows exactly; more reads "100+". */
    private const int COUNT_CAP = 100;

    /** How many sub-categories the tab read looks at. */
    private const int TAB_CHILDREN_READ = 12;

    public function __construct(private MediaUrlResolver $media) {}

    public function view(): string
    {
        return 'theme::sections.entry_grid';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function schema(): array
    {
        // `locale` is server-resolved (the page's language), not author-set → not in the schema.
        return [
            'heading' => ['type' => 'text'],
            // The category's posts, or posts picked by hand (by ulid, in the order shown).
            'source' => ['type' => 'enum', 'options' => SectionProps::ENTRY_SOURCES, 'default' => 'category'],
            'entry_keys' => ['type' => 'list', 'of' => ['type' => 'text', 'pattern' => SectionProps::ULID_PATTERN], 'max' => SectionProps::ENTRY_PICK_MAX],
            // The category's ulid (never its id or a slug of one language): a body copied to another
            // language, or a category whose slug changes, keeps the same posts. The builder picks it
            // from a list (CategoryPicker).
            'taxonomy_key' => ['type' => 'text', 'pattern' => SectionProps::ULID_PATTERN],
            // A block saved before the key: its category's slug in the body's language. Kept for old
            // bodies, content packs and seeders; the builder writes the key in its place.
            'taxonomy_slug' => ['type' => 'text', 'translate' => false],
            // A new block starts with the categories below its own; without the key it draws its own posts only
            // (the job look: also those of its first sub-categories).
            'include_children' => ['type' => 'bool', 'default' => true],
            'has_cover' => ['type' => 'bool'],
            'sort' => ['type' => 'enum', 'options' => SectionProps::ENTRY_SORTS, 'default' => 'newest'],
            'limit' => ['type' => 'int', 'default' => 6, 'min' => ListDisplay::LIMIT_MIN, 'max' => ListDisplay::LIMIT_MAX],
            'offset' => ['type' => 'int', 'default' => 0, 'min' => 0, 'max' => SectionProps::LIST_OFFSET_MAX],
            'variant' => ['type' => 'enum', 'options' => SectionProps::ENTRY_GRID_VARIANTS, 'default' => 'list'],
            'tabs' => ['type' => 'enum', 'options' => SectionProps::ENTRY_GRID_TABS, 'default' => 'off'],
            // What a card shows (ListDisplay::cardParts says which look has which part, and what a block
            // without them draws). A new block starts with category and excerpt on; the others are saved only
            // when ticked.
            'show_image' => ['type' => 'bool'],
            'show_category' => ['type' => 'bool', 'default' => true],
            'show_date' => ['type' => 'bool'],
            'show_excerpt' => ['type' => 'bool', 'default' => true],
            'show_more' => ['type' => 'bool'],
            'description' => ['type' => 'textarea'],
            'link_label' => ['type' => 'text'],
            'view_all_label' => ['type' => 'text'],
            'view_all_url' => ['type' => 'url', 'action' => 'view_all_label'],
            'count_label' => ['type' => 'text'],
            'empty_text' => ['type' => 'text'],
        ] + SectionProps::LIST_DISPLAY;
    }

    /**
     * @param  array<string, mixed>  $props  supports: heading, source, entry_keys, taxonomy_key, taxonomy_slug, include_children, has_cover, sort, limit, offset, locale
     * @return array<string, mixed>
     */
    public function data(array $props): array
    {
        // Coerce like LatestPostsComponent: Livewire number inputs hydrate as strings; clamp
        // 1..50 so a careless/forged limit can't issue an unbounded query.
        $rawLimit = $props['limit'] ?? 6;
        $limit = is_numeric($rawLimit) ? min(ListDisplay::LIMIT_MAX, max(ListDisplay::LIMIT_MIN, (int) $rawLimit)) : 6;
        $locale = app(PostsInLanguage::class)->ofPage($props);
        $variant = SectionProps::choice($props, 'variant', SectionProps::ENTRY_GRID_VARIANTS);

        if (self::picked($props)) {
            return $this->pickedData($props, $locale, $variant);
        }
        $offset = SectionProps::listOffset($props);

        $taxonomyTranslation = $this->category($props, $locale);
        if ($taxonomyTranslation === null) {
            return ['props' => $props, 'items' => [], 'variant' => $variant, 'display' => null];
        }

        $taxonomyId = $taxonomyTranslation->taxonomy_id;
        // A category the website's plan hides is drawn as an empty one, without a read of its posts: a list
        // that never fills would walk every one of them.
        $closed = app(HiddenSections::class)->hidesCategory($taxonomyId);

        if ($variant === 'job') {
            return $closed
                ? ['props' => $props, 'items' => [], 'variant' => 'job', 'display' => null, 'jobs' => ['count' => '', 'total' => '0', 'chips' => []]]
                : $this->jobs($taxonomyId, $locale, $limit, $offset, $props);
        }

        // Tabs: one per published sub-category, drawn only on the card looks and only from two up.
        $tabs = ! $closed && self::asksForTabs($props)
            ? $this->tabs($taxonomyId, $locale, $limit, $offset, $props, $variant)
            : null;
        if ($tabs !== null) {
            return ['props' => $props, 'items' => [], 'variant' => $variant, 'display' => null, 'tabs' => $tabs, 'cardParts' => ListDisplay::cardParts('entry_grid', $props)];
        }

        $items = $closed ? new EloquentCollection : $this->ordered($this->branch($taxonomyId, $props), $locale, $props)
            ->with(['translations', 'routes', 'sectors.translations'])
            ->when($offset > 0, static fn (Builder $query) => $query->offset($offset))
            // A block with the display group reads one row more than it shows: that row is how "view
            // all" learns there is more, with no COUNT(*).
            ->limit($limit + (ListDisplay::applies($props) ? 1 : 0))
            ->get();

        return $this->drawn($items, $props, $locale, $variant, $limit);
    }

    /**
     * The block of a hand-picked list: the posts of its keys that visitors may read in this language (with a
     * published version in it), in the list's order. Its
     * length is the count (no "more" behind it). One read by ulid, none for an empty list.
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private function pickedData(array $props, string $locale, string $variant): array
    {
        $keys = self::keys($props['entry_keys'] ?? null);
        $items = new EloquentCollection;
        if ($keys !== []) {
            $order = array_flip($keys);
            $items = $this->readableIn($locale)
                ->whereIn('entries.ulid', $keys)
                ->with($variant === 'job' ? ['translations', 'routes'] : ['translations', 'routes', 'sectors.translations'])
                ->get()
                ->sortBy(static fn (Entry $entry): int => $order[$entry->ulid] ?? PHP_INT_MAX)
                ->values();
        }
        if ($variant === 'job') {
            return $this->jobData($items, $locale, $props, [], (string) $items->count(), []);
        }

        return $this->drawn($items, $props, $locale, $variant, max(1, count($keys)));
    }

    /**
     * The posts read, as the block's look draws them.
     *
     * @param  EloquentCollection<int, Entry>  $items
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private function drawn(EloquentCollection $items, array $props, string $locale, string $variant, int $limit): array
    {
        $kind = ListDisplay::ENTRY_KINDS[$variant] ?? null;
        // The alternating rows are always one column of rows, so only the "view all" part of the group counts.
        $display = match (true) {
            $kind !== null => ListDisplay::plan($kind, $props, $items->count(), $limit),
            $variant === 'zigzag' && ListDisplay::applies($props) => ListDisplay::plan('news', ['layout' => 'grid'] + $props, $items->count(), $limit),
            default => null,
        };
        if ($display !== null) {
            $items = $items->take($display['shown']);
        } elseif ($items->count() > $limit) {
            $items = $items->take($limit);
        }

        if ($variant !== 'list') {
            return ['props' => $props, 'items' => $this->cards($items, $locale, $variant), 'variant' => $variant, 'display' => $display, 'cardParts' => ListDisplay::cardParts('entry_grid', $props)];
        }

        $refs = EntryCover::refs($items);
        $items = $items
            ->map(function (Entry $entry) use ($locale, $refs): array {
                $translation = $entry->translationFor($locale);
                $route = $entry->routes->firstWhere('locale', $locale);
                $sector = $entry->sectors->first();
                $sectorTranslation = $sector !== null ? $sector->translationFor($locale) : null;
                $image = EntryCover::value($entry, $refs);

                return [
                    'title' => $translation instanceof EntryTranslation ? $translation->title : '',
                    'url' => app(PostsInLanguage::class)->url($route?->path, $locale),
                    'image' => $this->resolveImage($image),
                    // A stored key offers smaller widths, so a phone fetches a phone-sized photo.
                    'srcset' => MediaRefs::looksLikeKey($image) ? $this->media->srcset($image, self::CARD_SRCSET_WIDTHS, $refs->byKey($image)?->width) : null,
                    'short_outcome' => $translation instanceof EntryTranslation ? ($translation->excerpt ?? '') : '',
                    // The category's short card label when it has one, else its name.
                    'sector' => $sectorTranslation !== null ? $sectorTranslation->cardLabel() : '',
                ];
            })
            ->all();

        return ['props' => $props, 'items' => $items, 'variant' => $variant, 'display' => null, 'cardParts' => ListDisplay::cardParts('entry_grid', $props)];
    }

    /**
     * The id of the category whose posts the block draws, or null when it draws none: a hand-picked list, no
     * such category in this language, or one the website's plan hides.
     *
     * @param  array<array-key, mixed>  $props
     */
    public function listCategory(array $props, string $locale): ?int
    {
        if (self::picked($props)) {
            return null;
        }
        $category = $this->category($props, $locale);

        return $category === null || app(HiddenSections::class)->hidesCategory($category->taxonomy_id) ? null : $category->taxonomy_id;
    }

    /**
     * How many posts a block's one list draws from this category, $limit at most, for the builder's panel to
     * say what the list is. The ids only, of the same posts as data().
     *
     * @param  array<array-key, mixed>  $props  the block's filters
     */
    public function countIn(int $taxonomyId, string $locale, int $limit, int $offset = 0, array $props = []): int
    {
        return count($this->posts($this->branch($taxonomyId, $props), $locale, $props)->when($offset > 0, static fn (Builder $query) => $query->offset($offset))->limit($limit)->pluck('entries.id')->all());
    }

    /** How many posts a hand-picked block draws: the ids only, of the same posts as data(). */
    public function countPicked(mixed $keys, string $locale): int
    {
        $keys = self::keys($keys);

        return $keys === [] ? 0 : count($this->readableIn($locale)->whereIn('entries.ulid', $keys)->pluck('entries.id')->all());
    }

    /**
     * The valid keys of one saved list, as a hand-picked block reads them.
     *
     * @return list<string>
     */
    public static function pickedKeys(mixed $keys): array
    {
        return self::keys($keys);
    }

    /**
     * Of these picked keys (of any number of lists), the posts visitors may read, each with the languages it
     * has a published version in: a block in one of those languages draws it. One query.
     *
     * @param  list<string>  $keys
     * @return array<string, list<string>>
     */
    public function publishedLanguages(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $versions = self::publishedVersion(EntryTranslation::query())
            ->whereColumn('entry_translations.entry_id', 'entries.id')
            ->selectRaw("string_agg(entry_translations.locale, ',')");

        $languages = [];
        foreach ($this->published()->whereIn('entries.ulid', $keys)->select('entries.ulid')->selectSub($versions, 'languages')->toBase()->get() as $row) {
            $languages[strtoupper(Cast::string($row->ulid ?? null))] = explode(',', Cast::string($row->languages ?? null));
        }

        return $languages;
    }

    /**
     * Narrows language versions to those visitors may read: the one rule of "published in this language".
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $versions
     * @return Builder<TModel>
     */
    public static function publishedVersion(Builder $versions): Builder
    {
        return $versions->where('status', 'published');
    }

    /**
     * The picked keys that name a post of this website, published or not and not in the trash, upper case,
     * in the list's order: what a block copied from elsewhere keeps when it is pasted. One query.
     *
     * @return list<string>
     */
    public static function ownKeys(mixed $keys): array
    {
        $keys = self::keys($keys);
        if ($keys === []) {
            return [];
        }

        return array_values(array_intersect($keys, Cast::strings(Entry::query()->where('type', 'post')->whereIn('ulid', $keys)->pluck('ulid')->all())));
    }

    /**
     * Whether the block draws a hand-picked list.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function picked(array $props): bool
    {
        return SectionProps::choice($props, 'source', SectionProps::ENTRY_SOURCES) === 'picked';
    }

    /**
     * Whether the block takes in posts of the categories below its own. Saved without the choice, only the job
     * look does (its first sub-categories).
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function includesChildren(array $props): bool
    {
        $saved = $props['include_children'] ?? null;

        return is_bool($saved) ? $saved : SectionProps::choice($props, 'variant', SectionProps::ENTRY_GRID_VARIANTS) === 'job';
    }

    /**
     * The order of the block's posts, a walk of an index each: by date, posts without one last, or first from the
     * oldest; by title in the page's language (inLanguage()), in the order of the Vietnamese alphabet.
     *
     * @param  array<array-key, mixed>  $props
     * @return literal-string
     */
    private static function order(array $props): string
    {
        return match (SectionProps::choice($props, 'sort', SectionProps::ENTRY_SORTS)) {
            'oldest' => 'entries.published_at ASC NULLS FIRST, entries.id ASC',
            'title' => 'version.title COLLATE "vi-VN-x-icu" ASC, entries.id ASC',
            default => 'entries.published_at DESC NULLS LAST, entries.id DESC',
        };
    }

    /**
     * Keeps the posts published in this language. An order by title joins the version it reads (`version`, at most
     * one a post), which asks the same thing.
     *
     * @param  Builder<Entry>  $posts
     * @param  array<array-key, mixed>  $props
     */
    private static function inLanguage(Builder $posts, string $locale, array $props): void
    {
        if (SectionProps::choice($props, 'sort', SectionProps::ENTRY_SORTS) !== 'title') {
            app(PostsInLanguage::class)->only($posts, $locale);

            return;
        }
        $versions = self::publishedVersion(EntryTranslation::query())->where('entry_translations.locale', $locale)
            ->select(['entry_translations.entry_id', 'entry_translations.title']);
        $posts->joinSub($versions, 'version', 'version.entry_id', '=', 'entries.id');
    }

    /**
     * The posts of a list in the block's order.
     *
     * @param  int|list<int>  $taxonomyIds
     * @param  array<array-key, mixed>  $props
     * @return Builder<Entry>
     */
    private function ordered(int|array $taxonomyIds, string $locale, array $props): Builder
    {
        return $this->posts($taxonomyIds, $locale, $props)->select('entries.*')->orderByRaw(self::order($props));
    }

    /**
     * Leaves out the posts the block's own filter does not take.
     *
     * @param  Builder<Entry>  $posts
     * @param  array<array-key, mixed>  $props
     */
    private static function narrow(Builder $posts, array $props): void
    {
        if (($props['has_cover'] ?? null) === true) {
            $posts->whereRaw(EntryCover::existsSql('entries'));
        }
    }

    /**
     * The category a list reads, with those below it when the block takes them in: every one, or for a job look
     * saved without the choice its first sub-categories.
     *
     * @param  array<array-key, mixed>  $props
     * @return int|list<int>
     */
    private function branch(int $taxonomyId, array $props): int|array
    {
        $below = $this->taken($taxonomyId, $props);

        return $below === [] ? $taxonomyId : [$taxonomyId, ...array_keys($below)];
    }

    /**
     * The categories below its own that a block takes in, each with the direct sub-category it is under.
     *
     * @param  array<array-key, mixed>  $props
     * @return array<int, int> category id => the direct sub-category's id
     */
    private function taken(int $taxonomyId, array $props): array
    {
        return match (true) {
            ! self::includesChildren($props) => [],
            ($props['include_children'] ?? null) === true => $this->below($taxonomyId),
            default => $this->firstBelow($taxonomyId),
        };
    }

    /**
     * The first TAB_CHILDREN_READ (12) sub-categories in their own order, whether or not they have a name in
     * the page's language: what a job look saved without the choice takes in.
     *
     * @return array<int, int> category id => itself
     */
    private function firstBelow(int $taxonomyId): array
    {
        $ids = array_values(Taxonomy::query()->where('parent_id', $taxonomyId)
            ->tap(static fn (Builder $query) => app(HiddenSections::class)->exceptCategories($query))
            ->whereRaw(...app(LegalDocumentSection::class)->openCategory('taxonomies.id'))
            ->orderBy('position')->orderBy('id')->limit(self::TAB_CHILDREN_READ)->pluck('id')->map(static fn (mixed $id): int => Cast::int($id))->all());

        return array_combine($ids, $ids);
    }

    /**
     * Every category below this one that visitors may see, in their own order, each with the direct sub-category
     * it is under. One read. A category the plan hides takes all of its branch with it.
     *
     * @return array<int, int> category id => the direct sub-category's id
     */
    private function below(int $taxonomyId): array
    {
        $rows = Taxonomy::query()
            // the site is bound, not taken from the row outside: the category's path is read once, not per row
            ->whereRaw('taxonomies.path <@ (select top.path from taxonomies top where top.site_id = ? and top.id = ?)', [app(CurrentSite::class)->id(), $taxonomyId])
            ->whereKeyNot($taxonomyId)
            ->tap(static fn (Builder $query) => app(HiddenSections::class)->exceptCategories($query))
            ->whereRaw(...app(LegalDocumentSection::class)->openCategory('taxonomies.id'))
            ->orderBy('position')->orderBy('id')
            ->toBase()->get(['taxonomies.id', 'taxonomies.parent_id']);

        $parents = [];
        foreach ($rows as $row) {
            $parents[Cast::int($row->id)] = Cast::int($row->parent_id);
        }
        $below = [];
        foreach (array_keys($parents) as $id) {
            $child = $id;
            $steps = count($parents);
            while (isset($parents[$child]) && $parents[$child] !== $taxonomyId && $steps-- > 0) {
                $child = $parents[$child];
            }
            if (($parents[$child] ?? null) === $taxonomyId) {
                $below[$id] = $child;
            }
        }

        return $below;
    }

    /**
     * The valid ulids of a saved list, upper case (as stored), no repeats, at most the pick limit, in order.
     *
     * @return list<string>
     */
    private static function keys(mixed $value): array
    {
        $keys = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (is_string($item) && preg_match(SectionProps::ULID_PATTERN, $item) === 1) {
                $keys[strtoupper($item)] = true;
            }
        }

        return array_slice(array_keys($keys), 0, SectionProps::ENTRY_PICK_MAX);
    }

    /**
     * The published posts of a category, or of any of several, that visitors may read in this language.
     *
     * @param  int|list<int>  $taxonomyIds
     * @param  array<array-key, mixed>  $props  the block's filters
     * @return Builder<Entry>
     */
    private function posts(int|array $taxonomyIds, string $locale, array $props): Builder
    {
        return $this->published()
            ->tap(static fn (Builder $query) => self::narrow($query, $props))
            ->tap(static fn (Builder $query) => self::inLanguage($query, $locale, $props))
            ->whereHas('taxonomies', fn (Builder $query) => $query->whereKey($taxonomyIds));
    }

    /**
     * The published posts that visitors may read and that have a published version in this language, for a
     * read that names its few posts itself (posts() otherwise).
     *
     * @return Builder<Entry>
     */
    private function readableIn(string $locale): Builder
    {
        return $this->published()->whereHas('translations', static fn (Builder $query) => self::publishedVersion($query)->where('locale', $locale));
    }

    /**
     * The published posts that visitors may read.
     *
     * @return Builder<Entry>
     */
    private function published(): Builder
    {
        return Entry::query()
            ->where('entries.type', 'post')
            ->where('entries.status', 'published')
            ->tap(static fn (Builder $query) => app(HiddenSections::class)->exceptPosts($query))
            ->whereRaw(...app(LegalDocumentSection::class)->openEntry('entries.id'));
    }

    /**
     * Whether the page draws the block's tabs: they are asked for on a look that has them, and at least two
     * sub-categories have a post published in this language. At most three small reads, none when no tabs are asked for.
     *
     * @param  array<array-key, mixed>  $props
     */
    public function drawsTabs(array $props, string $locale): bool
    {
        if (! self::asksForTabs($props)) {
            return false;
        }
        $category = $this->listCategory($props, $locale);   // hidden by the plan: drawn empty, without tabs

        return $category !== null && $this->tabsIn($category, $locale, SectionProps::listOffset($props), $props);
    }

    /**
     * Whether enough sub-categories of this category have a post published in this language for tabs.
     *
     * @param  array<array-key, mixed>  $props  the block's filters
     */
    public function tabsIn(int $taxonomyId, string $locale, int $offset = 0, array $props = []): bool
    {
        return $this->tabGroups($taxonomyId, $locale, 1, $offset, $props) !== null;
    }

    /**
     * Whether the block asks for tabs on a look that has them.
     *
     * @param  array<array-key, mixed>  $props
     */
    public static function asksForTabs(array $props): bool
    {
        return ! self::picked($props)
            && SectionProps::choice($props, 'tabs', SectionProps::ENTRY_GRID_TABS) !== 'off'
            && in_array(SectionProps::choice($props, 'variant', SectionProps::ENTRY_GRID_VARIANTS), SectionProps::TAB_VARIANTS, true);
    }

    /**
     * The block's category in this language, or null when it has none here.
     *
     * @param  array<array-key, mixed>  $props
     */
    private function category(array $props, string $locale): ?TaxonomyTranslation
    {
        $slug = is_string($props['taxonomy_slug'] ?? null) ? $props['taxonomy_slug'] : '';
        $key = GridCategoryKey::of($props['taxonomy_key'] ?? null);

        // By key (RLS-scoped, one query): the category's name in this language, so a category with no
        // name here shows an empty grid, as by slug. Another site's key, or an unknown one → empty.
        // Without a valid key, by its localized slug (an old block), read in the language the block's words
        // are in; the category's name in this language is still what is shown. Unknown/empty slug → empty grid.
        // Slugs are stored lower case; read as text the column compares with a leakproof operator,
        // which RLS lets the (site_id, locale, (slug::text)) index serve (a citext `=` it does not).
        // A category of the «Văn bản» section the website's plan leaves out reads as an unknown one.
        $open = app(LegalDocumentSection::class)->openCategory('taxonomy_translations.taxonomy_id');
        // the same read tells how to find the language's posts, once per request
        $language = app(PostsInLanguage::class);
        $asks = $language->unknown($locale);
        $slugIn = is_string($props[self::SLUG_LANGUAGE] ?? null) ? $props[self::SLUG_LANGUAGE] : $locale;
        $named = static fn (Builder $query) => $query->where('locale', $slugIn)->whereRaw('slug::text = ?', [mb_strtolower($slug)]);
        $read = TaxonomyTranslation::query()->select('taxonomy_translations.*')
            ->when($asks, static fn (Builder $query) => $query->selectRaw(...$language->column($locale)));

        $category = match (true) {
            $key !== null => $read
                ->join('taxonomies', 'taxonomies.id', '=', 'taxonomy_translations.taxonomy_id')
                ->where('taxonomies.ulid', $key)
                ->where('taxonomy_translations.locale', $locale)
                ->whereRaw(...$open)
                ->first(),
            $slug !== '' => $read
                ->tap(static fn (Builder $query) => $slugIn === $locale
                    ? $named($query)
                    : $query->where('locale', $locale)->whereIn('taxonomy_id', $named(TaxonomyTranslation::query())->select('taxonomy_id')))
                ->whereRaw(...$open)
                ->first(),
            default => null,
        };
        if ($asks && $category !== null) {
            $language->learn($locale, $category->getAttribute(PostsInLanguage::FEW));
        }

        return $category;
    }

    /**
     * The named sub-categories of a category, in their own order. A row of tabs or filter buttons is a
     * handful of names; the read is bounded even when a category has many children.
     *
     * @return Collection<int, TaxonomyTranslation>
     */
    private function children(int $taxonomyId, string $locale): Collection
    {
        return TaxonomyTranslation::query()
            ->join('taxonomies', 'taxonomies.id', '=', 'taxonomy_translations.taxonomy_id')
            ->where('taxonomies.parent_id', $taxonomyId)
            ->tap(static fn (Builder $query) => app(HiddenSections::class)->exceptCategories($query))
            ->whereRaw(...app(LegalDocumentSection::class)->openCategory('taxonomies.id'))
            ->where('taxonomy_translations.locale', $locale)
            ->orderBy('taxonomies.position')
            ->orderBy('taxonomies.id')
            ->limit(self::TAB_CHILDREN_READ)
            ->get(['taxonomy_translations.taxonomy_id', 'taxonomy_translations.name']);
    }

    /**
     * The job look: the posts of the category and of the sub-categories below it (one level; every level or
     * none when the block says so, a deeper post under its direct sub-category) as
     * cards with their short facts and badge. With `tabs: filter` and at least two sub-categories that
     * hold a shown post, `filter` lists those as buttons (the script hides the cards of the others; without
     * it every card shows). `count` is the whole branch less the posts skipped, never the chosen button: read
     * with a limit of COUNT_CAP + 1 past those skipped, so a long list never costs a full COUNT and prints as
     * "100+".
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private function jobs(int $taxonomyId, string $locale, int $limit, int $offset, array $props): array
    {
        // The branch is read without the language join: a post in this language under a sub-category that has
        // no name in it still counts and shows. Only the chips need a name, so only named ones get a chip.
        $below = $this->taken($taxonomyId, $props);
        $childIds = array_values(array_filter(array_keys($below), static fn (int $id): bool => $below[$id] === $id));
        $names = $childIds === [] ? [] : TaxonomyTranslation::query()->where('locale', $locale)->whereIn('taxonomy_id', $childIds)->pluck('name', 'taxonomy_id')->all();
        $ids = [$taxonomyId, ...array_keys($below)];
        $branch = fn (): Builder => $this->posts($ids, $locale, $props);

        $entries = $this->ordered($ids, $locale, $props)
            ->with(['translations', 'routes', 'taxonomies:id'])
            ->when($offset > 0, static fn (Builder $query) => $query->offset($offset))
            ->limit($limit)
            ->get();

        $childIndex = [];
        foreach ($childIds as $index => $childId) {
            if (isset($names[$childId])) {
                $childIndex[$childId] = $index;
            }
        }
        $groups = [];
        $used = [];
        foreach ($entries as $entry) {
            $mine = $entry->taxonomies->pluck('id')->map(fn (mixed $id): int => $below[Cast::int($id)] ?? 0)->filter(fn (int $id): bool => isset($childIndex[$id]))->sort(fn (int $a, int $b): int => $childIndex[$a] <=> $childIndex[$b])->first();
            if ($mine !== null) {
                $groups[$entry->id] = 'g'.$childIndex[$mine];
                $used[$childIndex[$mine]] = true;
            }
        }

        // the posts skipped are not among those the line counts
        $total = max(0, DB::query()->fromSub($branch()->select('entries.id')->limit(self::COUNT_CAP + 1 + $offset), 'branch')->count() - $offset);
        $shown = $total > self::COUNT_CAP ? self::COUNT_CAP.'+' : (string) $total;

        $chips = [];
        if (SectionProps::choice($props, 'tabs', SectionProps::ENTRY_GRID_TABS) === 'filter' && count($used) >= SectionProps::TABS_MIN) {
            foreach ($childIds as $index => $childId) {
                // a row of buttons is a handful of names; the cards of a later sub-category show under «all»
                if (isset($used[$index]) && count($chips) < self::TAB_CHILDREN_READ) {
                    $chips[] = ['key' => 'g'.$index, 'name' => Cast::string($names[$childId])];
                }
            }
        }

        return $this->jobData($entries, $locale, $props, $groups, $total > 0 ? $shown : '', $chips);
    }

    /**
     * @param  EloquentCollection<int, Entry>  $entries
     * @param  array<string, mixed>  $props
     * @param  array<int, string>  $groups
     * @param  string  $counted  the number the count line says; '' or '0' draws no line
     * @param  list<array{key: string, name: string}>  $chips
     * @return array<string, mixed>
     */
    private function jobData(EloquentCollection $entries, string $locale, array $props, array $groups, string $counted, array $chips): array
    {
        $template = SectionProps::text($props, 'count_label');

        return [
            'props' => $props,
            'items' => $this->cards($entries, $locale, 'job', $groups),
            'variant' => 'job',
            'display' => null,
            'jobs' => [
                'count' => $counted !== '' && $counted !== '0' && $template !== '' ? str_replace('{n}', $counted, $template) : '',
                // "All" labels the cards drawn, so its number is theirs (the count line holds $counted: for a
                // category, the branch less the posts skipped).
                'total' => (string) $entries->count(),
                'chips' => $chips,
            ],
        ];
    }

    /**
     * The tabs of the block: the published sub-categories of the block's category, in their own order,
     * each with its first posts as cards. Three reads for the whole block, never one per tab: the
     * sub-categories (with their names in the page language), the ranked posts of all of them
     * (ROW_NUMBER per sub-category, one row more than shown so a tab learns it has more without a
     * COUNT), and the posts themselves with their eager loads. "Has posts" is read from the ranked
     * rows, not from a category counter (which counts drafts). Only the first TAB_CHILDREN_READ (12)
     * sub-categories, in their own order, are looked at: a sub-category after the 12th never gets a tab,
     * even when the earlier ones have no posts. Null when fewer than two sub-categories
     * have posts: the block is then drawn as a plain list. The `filter` choice draws like `auto` here.
     *
     * @param  array<string, mixed>  $props
     * @return list<array{name: string, items: list<array<string, mixed>>, view_all: bool, display: array<string, mixed>|null}>|null
     */
    private function tabs(int $taxonomyId, string $locale, int $limit, int $offset, array $props, string $variant): ?array
    {
        $groups = $this->tabGroups($taxonomyId, $locale, $limit + 1, $offset, $props);
        if ($groups === null) {
            return null;
        }
        ['named' => $named, 'ranked' => $ranked] = $groups;

        $entries = Entry::query()
            ->whereIn('id', array_values(array_unique(array_merge(...$named->map(fn (TaxonomyTranslation $child): array => $ranked[(int) $child->taxonomy_id])->all()))))
            ->with(['translations', 'routes', 'sectors.translations'])
            ->get()
            ->keyBy('id');

        $kind = ListDisplay::ENTRY_KINDS[$variant];
        $tabs = [];
        foreach ($named as $child) {
            $ids = $ranked[(int) $child->taxonomy_id];
            // Every tab is a grid; the rail of the display group does not reach into a hidden panel.
            $display = ListDisplay::applies($props) ? ListDisplay::plan($kind, ['layout' => 'grid'] + $props, count($ids), $limit) : null;
            $tabs[] = [
                'name' => $child->name,
                'items' => $this->cards(array_filter(array_map(fn (int $id): ?Entry => $entries->get($id), array_slice($ids, 0, $limit))), $locale, $variant),
                'view_all' => $display['view_all'] ?? true,
                'display' => $display,
            ];
        }

        return $tabs;
    }

    /**
     * The sub-categories that get a tab, with the newest $rows post ids of each, or null when fewer than two
     * have posts. A tab holds its own sub-category's posts, whatever lies below it.
     *
     * @param  array<array-key, mixed>  $props  the block's filters
     * @return array{named: Collection<int, TaxonomyTranslation>, ranked: array<int, list<int>>}|null
     */
    private function tabGroups(int $taxonomyId, string $locale, int $rows, int $offset, array $props): ?array
    {
        $children = $this->children($taxonomyId, $locale);
        if ($children->count() < SectionProps::TABS_MIN) {
            return null;
        }

        $ranked = $this->rankedTabPosts(array_values(array_map(fn (mixed $id): int => Cast::int($id), $children->pluck('taxonomy_id')->all())), $locale, $rows, $offset, $props);
        $named = $children->filter(fn (TaxonomyTranslation $child): bool => isset($ranked[(int) $child->taxonomy_id]))->take(SectionProps::TABS_MAX)->values();

        return $named->count() < SectionProps::TABS_MIN ? null : ['named' => $named, 'ranked' => $ranked];
    }

    /**
     * The first posts, in the block's order, of each sub-category published in this language after its first $offset, at most $rows per sub-category: category id →
     * post ids, in that order. One query. A post in two sub-categories is in both lists. The single
     * place that decides which posts a tab may show (a later condition, such as "not expired", is added here).
     *
     * @param  list<int>  $taxonomyIds
     * @param  array<array-key, mixed>  $props  the block's filters and order
     * @return array<int, list<int>>
     */
    private function rankedTabPosts(array $taxonomyIds, string $locale, int $rows, int $offset, array $props): array
    {
        $posts = $this->published()
            ->tap(static fn (Builder $query) => self::narrow($query, $props))
            ->tap(static fn (Builder $query) => self::inLanguage($query, $locale, $props))
            ->join('entry_taxonomies', 'entry_taxonomies.entry_id', '=', 'entries.id')
            ->whereIn('entry_taxonomies.taxonomy_id', $taxonomyIds)
            ->select(['entries.id as entry_id', 'entry_taxonomies.taxonomy_id'])
            ->selectRaw('row_number() over (partition by entry_taxonomies.taxonomy_id order by '.self::order($props).') as tab_rank');

        $ranked = [];
        foreach (DB::query()->fromSub($posts, 'ranked')->where('tab_rank', '<=', $offset + $rows)->when($offset > 0, static fn (QueryBuilder $query) => $query->where('tab_rank', '>', $offset))->orderBy('taxonomy_id')->orderBy('tab_rank')->get(['entry_id', 'taxonomy_id']) as $row) {
            $ranked[Cast::int($row->taxonomy_id)][] = Cast::int($row->entry_id);
        }

        return $ranked;
    }

    /**
     * The card shape the shared card partial reads: title, link, photo (or glyph), excerpt, date and
     * a label. No id ever leaves the server.
     *
     * The job look adds `facts`, `badge` and `group` (which filter button shows the card).
     *
     * @param  iterable<Entry>  $entries
     * @param  array<int, string>  $groups  entry id => filter group (job look only)
     * @return list<array<string, mixed>>
     */
    private function cards(iterable $entries, string $locale, string $variant, array $groups = []): array
    {
        // Resolved per call, not injected: this component lives in a boot-time registry, and the
        // site's clock is request state (scoped).
        $time = $variant === 'news-cards' ? app(SiteTime::class) : null;
        // every card's file with its master width: one read for the block
        $refs = EntryCover::refs($entries);
        $cards = [];
        foreach ($entries as $entry) {
            $translation = $entry->translationFor($locale);
            $route = $entry->routes->firstWhere('locale', $locale);
            $sector = $variant === 'job' ? null : $entry->sectors->first();
            $meta = $entry->meta;
            $image = EntryCover::value($entry, $refs);
            $isKey = MediaRefs::looksLikeKey($image);
            $isGlyph = $image !== '' && ! str_contains($image, '/') && ! str_contains($image, '.') && ! str_contains($image, ':');
            $published = $time !== null ? DisplayDate::shown($meta, $time->forDisplay($entry->published_at), $time->zone()) : null;

            $cards[] = [
                'title' => $translation instanceof EntryTranslation ? $translation->title : '',
                'url' => app(PostsInLanguage::class)->url($route?->path, $locale),
                'image' => $isGlyph ? '' : $this->resolveImage($image),
                'srcset' => $isKey ? $this->media->srcset($image, self::CARD_SRCSET_WIDTHS, $refs->byKey($image)?->width) : null,
                'icon' => $isGlyph ? $image : '',
                'excerpt' => $translation instanceof EntryTranslation ? ($translation->excerpt ?? '') : '',
                'date' => $published?->format('d/m/Y') ?? '',
                'datetime' => $published?->format('Y-m-d') ?? '',
                // The category's short card label when it has one, else its name.
                'label' => $sector?->translationFor($locale)?->cardLabel() ?? '',
            ] + ($variant === 'job' ? JobFacts::read($meta, $locale) + ['group' => $groups[$entry->id] ?? ''] : []);
        }

        return $cards;
    }

    /**
     * A card image is one of three shapes: a content-hash storage KEY (no scheme, has a slash) →
     * derive a width-sized Worker URL via the resolver (single switch point, no domain stored); a
     * glyph key (no slash) → leave it for the blade to render as an inline icon; an absolute URL
     * (has a scheme) → leave it as-is. Forged values degrade safely: a key-shaped string just
     * becomes a same-origin media URL (the Worker 404s a non-existent key — never an open redirect).
     */
    private function resolveImage(string $image): string
    {
        if ($image === '' || str_contains($image, '://') || ! str_contains($image, '/')) {
            return $image;
        }

        return $this->media->url($image, self::CARD_WIDTH);
    }
}
