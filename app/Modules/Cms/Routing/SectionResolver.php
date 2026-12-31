<?php

declare(strict_types=1);

namespace App\Modules\Cms\Routing;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\ContentSections;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Resolves which permalink SECTION a post belongs to — the (key, type) pair PermalinkConfig is
 * keyed on. A post carries no stored section (there is no content_section_id yet); membership is
 * derived from its PRIMARY category (pivot position 0) matched to the section that covers it
 * (content_section_categories: a section may cover several categories side by side, a category
 * belongs to one section at most), going up the category's ancestors (nearest first) so a post
 * filed under a sub-category still resolves to its section. The ancestors come from the stored ltree path when
 * it agrees with parent_id, else from the parent chain; prime() resolves a whole list at once. Returns null when the post has no category or none binds it — the caller
 * then falls back to the flat default.
 *
 * `key` = ContentSection.key (stable, English, locale-invariant — the same identifier pages use);
 * `type` = the section's content type mapped to the permalink vocabulary (page → pages, else posts).
 *
 * Memoized per-site by primary-category id for the request (negative-cached) so bulk RouteSync of a
 * category's entries costs one section lookup, not one per entry. Registered scoped
 * (CmsServiceProvider) so the memo is flushed between Octane operations and never leaks across
 * requests.
 *
 * This is the single seam for section membership: if a stored `content_section_id` FK later lands,
 * only this class changes — PathBuilder and the config stay put.
 */
final class SectionResolver
{
    /** Hard stop for a parent walk over data a loop could have corrupted — far beyond any real tree. */
    private const int WALK_LIMIT = 32;

    /** @var array<string, array{key: string, type: string}|null> memo per "{siteId}:{primaryTaxonomyId}" */
    private array $memo = [];

    /** @var array<string, string> the sections' names, memo per "{siteId}:{language}:{section key}" */
    private array $labels = [];

    public function __construct(
        private readonly CurrentSite $current,
        private readonly ContentSections $sections,
    ) {}

    /**
     * The (key, type) of the section a post belongs to, or null when none can be derived.
     *
     * @return array{key: string, type: string}|null
     */
    public function forEntry(Entry $entry): ?array
    {
        $primary = $entry->primaryCategory();

        if (! $primary instanceof Taxonomy) {
            return null;
        }

        return $this->forCategory($primary);
    }

    /**
     * The (key, type) of the section a primary category files content under — the same
     * derivation as forEntry, exposed for content that has no Entry row yet (an unsaved post
     * whose picked category already decides which section, and so which workflow, it will join).
     *
     * @return array{key: string, type: string}|null
     */
    public function forCategory(Taxonomy $primary): ?array
    {
        $known = $this->trusted($primary);

        if (! $this->current->hasId()) {
            return $this->resolveMany([$primary->id], $known)[$primary->id] ?? null;
        }

        $key = $this->current->id().':'.$primary->id;

        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $this->resolveMany([$primary->id], $known)[$primary->id] ?? null;
        }

        return $this->memo[$key];
    }

    /**
     * The passed category as a row to trust without reading it again: stored, with its parent_id
     * and path loaded and unchanged in memory, and a root or a path that agrees with its parent_id.
     * Anything else is read fresh (a path rewritten earlier in this transaction counts).
     *
     * @return array<int, Taxonomy>
     */
    private function trusted(Taxonomy $category): array
    {
        $attributes = $category->getAttributes();
        if (! $category->exists || ! array_key_exists('parent_id', $attributes) || ! array_key_exists('path', $attributes)
            || $category->isDirty(['parent_id', 'path'])) {
            return [];
        }

        return $category->parent_id === null || $this->chainOf($category) !== null ? [$category->id => $category] : [];
    }

    /**
     * The ancestors (nearest first) the stored path gives for a category whose path agrees with its
     * id and parent_id; null when the path is missing or disagrees.
     *
     * @return list<int>|null
     */
    private function chainOf(Taxonomy $row): ?array
    {
        $labels = is_string($row->path) && preg_match('/^\d+(\.\d+)*$/', $row->path) === 1
            ? array_map('intval', explode('.', $row->path)) : [];
        $own = array_pop($labels);
        $parent = $labels === [] ? null : $labels[array_key_last($labels)];
        $parentId = $row->parent_id === null ? null : (int) $row->parent_id;

        return $own === (int) $row->id && $parent === $parentId ? array_reverse($labels) : null;
    }

    /**
     * Every section that files posts on the current site, as (key, type) — for a writer that must
     * know whether any post path depends on categories at all before re-syncing posts.
     *
     * @return list<array{key: string, type: string}>
     */
    public function postSections(): array
    {
        return array_map(static fn (string $key): array => ['key' => $key, 'type' => 'posts'], $this->sections->postSectionKeys());
    }

    /**
     * The categories among $taxonomyIds a section is bound to — the root a section files its posts
     * under, which must not disappear from under it.
     *
     * @param  list<int>  $taxonomyIds
     * @return list<int>
     */
    public function boundAmong(array $taxonomyIds): array
    {
        return $this->sections->boundAmong($taxonomyIds);
    }

    /**
     * The in-memory twin of whereOnSectionStage() for one loaded entry: its section (forEntry()) is S
     * and its workflow_state one of S's stages. Prime a list first (prime()) to answer it per row
     * without a query.
     *
     * @param  array<string, list<string>>  $stages  section key => stage keys
     */
    public function onStage(Entry $entry, array $stages): bool
    {
        $section = $this->forEntry($entry)['key'] ?? null;

        return $section !== null && isset($stages[$section]) && in_array((string) $entry->workflow_state, $stages[$section], true);
    }

    /** The name of the section with $key in the current language (ContentSections::labelOf()), read once per request. */
    public function labelOf(string $key): string
    {
        if (! $this->current->hasId()) {
            return $this->sections->labelOf($key);
        }

        return $this->labels[$this->current->id().':'.app()->getLocale().':'.$key] ??= $this->sections->labelOf($key);
    }

    /**
     * Drop the memo so the next lookup reflects categories moved, or sections changed, earlier in the
     * SAME request — a move changes which section a category's posts resolve to.
     */
    public function flush(): void
    {
        $this->memo = [];
        $this->labels = [];
    }

    /**
     * Resolve the section of every primary category among $entries in a few queries for the whole
     * set (forEntry() then answers from the memo): a list showing posts from thirty sub-categories
     * costs what one costs. A no-op outside a site context (there is no memo to fill).
     *
     * @param  iterable<Entry>  $entries
     */
    public function prime(iterable $entries): void
    {
        if (! $this->current->hasId()) {
            return;
        }

        $site = $this->current->id();
        $todo = [];
        foreach ($entries as $entry) {
            $primary = $entry->primaryCategory();
            if ($primary instanceof Taxonomy && ! array_key_exists($site.':'.$primary->id, $this->memo)) {
                $todo[$primary->id] = $primary->id;
            }
        }

        foreach ($this->resolveMany(array_values($todo)) as $id => $section) {
            $this->memo[$site.':'.$id] = $section;
        }
    }

    /**
     * The other way round: every category whose posts belong to the section with $key, that is the ones
     * it covers and what lies under them, less what a section nested there takes. Read fresh and not from
     * the memo, so a category or a section written earlier in this transaction counts. The covered ones come
     * first, then level by level. Empty when the site
     * has no such section or it covers nothing. One query, however deep the tree and many the categories.
     *
     * @return list<int>
     */
    public function categoriesOf(string $key): array
    {
        return array_keys($this->categoriesIn([$key]));
    }

    /**
     * categoriesOf() for several sections together, in one query: category id => the key of its section, for
     * every category whose posts belong to one of them.
     *
     * The walk goes down parent_id from the covered categories and stops at every category a section covers
     * itself (that one starts its own walk when its section is asked for), so a category is reached from its
     * nearest covered ancestor alone. forCategory() goes up by the stored path and gives the same answer while
     * the paths follow parent_id (TaxonomyPaths); parent_id, read here, is the source. A loop in the data ends:
     * it can only lead back to a covered category, where the walk stops. The website's tree is read once and
     * joined from there: joined to the table itself, each category with a child may cost a read of all the
     * website's categories.
     *
     * @param  non-empty-list<string>  $keys
     * @return array<int, string>
     */
    public function categoriesIn(array $keys): array
    {
        $site = $this->current->id();
        $rows = DB::select(<<<'SQL'
            with recursive tree as materialized (
                select id, parent_id from taxonomies where site_id = ? and parent_id is not null
            ),
            held(id, section, level) as (
                select csc.taxonomy_id, cs.key, 0
                from content_section_categories as csc
                join content_sections as cs on cs.id = csc.content_section_id and cs.site_id = csc.site_id
                where csc.site_id = ? and cs.key::text in (select jsonb_array_elements_text(?::jsonb))
                union all
                select below.id, held.section, held.level + 1
                from held
                join tree as below on below.parent_id = held.id
                where not exists (select 1 from content_section_categories as own where own.site_id = ? and own.taxonomy_id = below.id)
            )
            select id, section from held order by level, id
            SQL, [$site, $site, json_encode($keys, JSON_THROW_ON_ERROR), $site]);

        $found = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $found[Cast::int($row['id'] ?? null)] = Cast::string($row['section'] ?? null);
        }

        return $found;
    }

    /**
     * The key of the section a category files its posts under, as the database has it at this moment: neither the
     * memo nor the stored path is asked. The walk goes up parent_id, and the nearest category a section covers
     * decides, as in forCategory(). One query, which reads the category and those above it, never the whole tree.
     */
    public function storedKeyOf(int $categoryId): ?string
    {
        $site = $this->current->id();
        $row = DB::selectOne(<<<'SQL'
            with recursive up(id, parent_id, level) as (
                select id, parent_id, 0 from taxonomies where site_id = ? and id = ?
                union all
                select above.id, above.parent_id, up.level + 1
                from up
                join taxonomies as above on above.site_id = ? and above.id = up.parent_id
                where up.level < ?
            )
            select cs.key
            from up
            join content_section_categories as csc on csc.site_id = ? and csc.taxonomy_id = up.id
            join content_sections as cs on cs.id = csc.content_section_id and cs.site_id = csc.site_id
            order by up.level
            limit 1
            SQL, [$site, $categoryId, $site, self::WALK_LIMIT, $site]);

        return $row === null ? null : Cast::string(((array) $row)['key'] ?? null);
    }

    /**
     * Whether the request remembers another section for this category than $now, what storedKeyOf() said; then
     * everything remembered is forgotten. False, without a query, when they agree or nothing is remembered.
     */
    public function forgetIfChanged(int $categoryId, ?string $now): bool
    {
        $memo = $this->current->id().':'.$categoryId;
        if (! array_key_exists($memo, $this->memo) || ($this->memo[$memo]['key'] ?? null) === $now) {
            return false;
        }
        $known = $this->memo[$memo]['key'] ?? null;
        $this->flush();
        // a stored path that disagrees with parent_id gives the same other answer every time: that is no change
        $stored = Taxonomy::query()->whereKey($categoryId)->first(['id', 'parent_id', 'path']);

        return ! $stored instanceof Taxonomy || ($this->forCategory($stored)['key'] ?? null) !== $known;
    }

    /**
     * Resolve the section of several categories at once (a few queries for the whole set;
     * forCategory() then answers from the memo). Each must be a stored row with id, parent_id and
     * path loaded. A no-op outside a site context.
     *
     * @param  iterable<Taxonomy>  $categories
     */
    public function primeCategories(iterable $categories): void
    {
        if (! $this->current->hasId()) {
            return;
        }

        $site = $this->current->id();
        $todo = [];
        $known = [];
        foreach ($categories as $category) {
            if (! array_key_exists($site.':'.$category->id, $this->memo)) {
                $todo[$category->id] = $category->id;
                $known += $this->trusted($category);
            }
        }

        foreach ($this->resolveMany(array_values($todo), $known) as $id => $section) {
            $this->memo[$site.':'.$id] = $section;
        }
    }

    /**
     * Narrow a query of entries (`entries`) to those sitting on one of the given stages of their own
     * section — the SQL form of "forEntry()['key'] is S and workflow_state is one of S's stages", so
     * a capped list is capped AFTER the filter. A post's section is the one covering the nearest
     * category on its primary category's ltree path (content_section_categories: one section per
     * category), as resolveMany() reads it. A post whose primary category has no usable path
     * (older rows) is kept, for the caller's own forEntry() check to decide.
     *
     * A post's pending change stands at a stage of its own (entry_drafts.workflow_state): a query of
     * entries nested under one of changes names that column as $stage, and the pair is judged on it.
     *
     * @param  Builder<Entry>  $entries
     * @param  array<string, list<string>>  $stages  section key => stage keys
     * @param  'entries.workflow_state'|'entry_drafts.workflow_state'  $stage  the column holding the stage
     */
    public function whereOnSectionStage(Builder $entries, array $stages, string $stage = 'entries.workflow_state'): void
    {
        // Named into the SQL: only ever one of the two known columns, whatever a caller passes.
        $column = $stage === 'entry_drafts.workflow_state' ? 'entry_drafts.workflow_state' : 'entries.workflow_state';

        $bindings = [];
        foreach ($stages as $section => $keys) {
            foreach ($keys as $key) {
                $bindings[] = (string) $section;
                $bindings[] = $key;
            }
        }
        if ($bindings === []) {
            $entries->whereRaw('false');

            return;
        }

        $site = $this->current->id();
        /** @var literal-string $pairs one "(section, stage)" placeholder pair per binding pair */
        $pairs = implode(', ', array_fill(0, intdiv(count($bindings), 2), '(?, ?)'));
        // A path is usable when it is all ids and ends with the category's parent and the category
        // itself (TaxonomyPaths), exactly as resolveMany() trusts it.
        $usable = "coalesce(ltree2text(cat.path) ~ '^[0-9]+(\\.[0-9]+)*$' and ltree2text(subpath(cat.path, -1)) = cat.id::text"
            .' and case when nlevel(cat.path) = 1 then cat.parent_id is null else ltree2text(subpath(cat.path, -2, 1)) = cat.parent_id::text end, false)';
        $ids = 'string_to_array(ltree2text(cat.path), \'.\')::bigint[]';
        $section = "case when {$usable} then (select cs.key from content_section_categories as csc"
            .' join content_sections as cs on cs.id = csc.content_section_id and cs.site_id = csc.site_id'
            ." where csc.site_id = ? and csc.taxonomy_id = any({$ids})"
            ." order by array_position({$ids}, csc.taxonomy_id) desc limit 1) end";

        $entries->whereExists(fn (QueryBuilder $primary) => $primary->selectRaw('1')
            ->from('entry_taxonomies as et')
            ->join('taxonomies as cat', fn (JoinClause $join) => $join->on('cat.id', '=', 'et.taxonomy_id')->on('cat.site_id', '=', 'et.site_id'))
            ->where('et.site_id', $site)
            ->whereColumn('et.entry_id', 'entries.id')
            ->where('et.position', 0)
            ->whereRaw("(not {$usable} or ({$section}, {$column}) in ({$pairs}))", [$site, ...$bindings]));
    }

    /**
     * The section of each category in $ids, nearest category first: those a section is built on
     * directly, and those built on the ancestors of a row in $known, in one query; for the rest, their
     * ancestors read from the stored ltree path (one query for every category, read fresh so a path
     * rewritten earlier in this transaction counts), then the sections built on those ancestors (one
     * more). A category whose path does not match
     * its parent_id (not written yet, or rewritten after it was read) walks its parent chain,
     * one query per level for all such categories together; a visited-set guards against a loop.
     *
     * @param  list<int>  $ids
     * @param  array<int, Taxonomy>  $known  rows of $ids already loaded and trusted (see trusted()), not read again
     * @return array<int, array{key: string, type: string}|null>
     */
    private function resolveMany(array $ids, array $known = []): array
    {
        if ($ids === []) {
            return [];
        }

        $out = [];
        $asked = array_values(array_unique(array_merge($ids, ...array_values(array_map(fn (Taxonomy $row): array => $this->chainOf($row) ?? [], $known)))));
        $direct = $this->sections->boundToEach($asked);
        $rest = [];
        foreach ($ids as $id) {
            if (isset($direct[$id])) {
                $out[$id] = $this->shape($direct[$id]);
            } else {
                $rest[] = $id;
            }
        }
        if ($rest === []) {
            return $out;
        }

        /** @var array<int, list<int>> $chains category id => its ancestors, nearest first */
        $chains = [];
        $walk = [];
        $missing = array_values(array_diff($rest, array_keys($known)));
        $rows = array_values(array_intersect_key($known, array_flip($rest)));
        if ($missing !== []) {
            array_push($rows, ...Taxonomy::query()->whereKey($missing)->get(['id', 'parent_id', 'path'])->all());
        }
        foreach ($rows as $row) {
            $chain = $this->chainOf($row);
            $parentId = $row->parent_id === null ? null : (int) $row->parent_id;
            if ($chain !== null) {
                $chains[(int) $row->id] = $chain;
            } elseif ($parentId !== null) {
                $walk[(int) $row->id] = $parentId;
            } else {
                $chains[(int) $row->id] = [];
            }
        }
        foreach ($this->walkUp($walk) as $id => $chain) {
            $chains[$id] = $chain;
        }

        $above = array_values(array_diff(array_unique(array_merge([], ...array_values($chains))), $asked));
        $bound = $direct + ($above === [] ? [] : $this->sections->boundToEach($above));
        foreach ($rest as $id) {
            $out[$id] = null;
            foreach ($chains[$id] ?? [] as $ancestor) {
                if (isset($bound[$ancestor])) {
                    $out[$id] = $this->shape($bound[$ancestor]);
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * The parent chains of several categories at once (category id => its first parent), nearest
     * first, reading one level of every chain per query.
     *
     * @param  array<int, int>  $parents
     * @return array<int, list<int>>
     */
    private function walkUp(array $parents): array
    {
        $chains = [];
        $tips = [];
        foreach ($parents as $id => $parent) {
            $chains[$id] = [$parent];
            $tips[$id] = $parent;
        }

        for ($level = 0; $tips !== [] && $level < self::WALK_LIMIT; $level++) {
            $up = Taxonomy::query()->whereKey(array_values(array_unique($tips)))->pluck('parent_id', 'id')->all();
            foreach ($tips as $id => $tip) {
                $next = isset($up[$tip]) ? Cast::int($up[$tip]) : null;
                if ($next === null || in_array($next, $chains[$id], true) || $next === $id) {
                    unset($tips[$id]);

                    continue;
                }
                $chains[$id][] = $next;
                $tips[$id] = $next;
            }
        }

        return $chains;
    }

    /**
     * @param  array{key: string, entry_type: string|null}  $section
     * @return array{key: string, type: string}
     */
    private function shape(array $section): array
    {
        return ['key' => $section['key'], 'type' => $section['entry_type'] === 'page' ? 'pages' : 'posts'];
    }
}
