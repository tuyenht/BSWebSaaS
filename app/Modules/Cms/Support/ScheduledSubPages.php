<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\PermalinkConfig;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The scheduled pages under a page. Where the site nests page addresses, a page under it goes live at an
 * address that starts with this page's own link, so the link of a page above scheduled content is part of
 * what was scheduled: it is changed only by a member the scheduled page is not locked for
 * (SaveEntryDraft::scheduleLock). Asked by every direct write of a page's link (the editor, the list, a
 * restored version, a first version made by AI, a pending change put on the website) and by a move in the
 * page tree (MovePage).
 *
 * The Trash changes that address too: a page whose parent is in the Trash, or deleted for good, has an
 * address without the parent's link. So a scheduled page comes back from the Trash only together with the
 * pages above it (trashedAbove()), and a page is deleted for good only once no scheduled page is left
 * under it (scheduledUnder()), unless the member may publish that scheduled page.
 */
final readonly class ScheduledSubPages
{
    /** What the right to publish and the page's name are read from: never the whole row. */
    private const array COLUMNS = ['id', 'site_id', 'type', 'status', 'parent_id', 'author_id', 'scheduled_by', 'deleted_at'];

    /** The sentence said about scheduled content a member may not write to. */
    public const string LOCKED = 'entries.err_scheduled_later';

    public function __construct(
        private SaveEntryDraft $changes,
        private PermalinkConfig $permalinks,
        private SiteLocale $locales,
    ) {}

    /**
     * The name of a scheduled page under $page, locked for $actor, whose address these links would change;
     * null when there is none. Nothing to hold when the site does not nest page addresses, or when each
     * link is the one stored already. Asked under $page's row lock, which every writer of its link takes.
     *
     * @param  array<string, string|null>  $slugs  the link to write by language; null: one is made where the language has none
     */
    public function heldBy(Entry $page, User $actor, array $slugs): ?string
    {
        $scheduled = $this->scheduledIn($page, array_keys($this->changedLinks($page, $slugs)));

        return $scheduled === null ? null : $this->firstLocked($scheduled->orderBy('id')->get(self::COLUMNS), $actor);
    }

    /**
     * The languages in which these links would change the address of a scheduled page under $page, with the
     * link $page has now ('' where it has none yet): whoever may publish that page never approved the new
     * address. For a write with no one to ask (EntryDraftFolder).
     *
     * @param  array<string, string|null>  $slugs  as heldBy()
     * @return array<string, string>
     */
    public function linksHeld(Entry $page, array $slugs): array
    {
        $links = $this->changedLinks($page, $slugs);
        $scheduled = $this->scheduledIn($page, array_keys($links));
        if ($scheduled === null) {
            return [];
        }
        $held = EntryTranslation::query()->whereIn('locale', array_keys($links))->whereIn('entry_id', $scheduled->select('id'))
            ->distinct()->pluck('locale')->all();

        return array_intersect_key($links, array_flip(Cast::strings($held)));
    }

    /**
     * Which of these scheduled pages in the Trash, locked for $actor, would come back under a page that is
     * itself in the Trash: page id => those pages above it. Reads the pages above only when there is such
     * a page, one query per level for all of them. Asked under the page-tree lock (PageRules::lock).
     *
     * @param  iterable<Entry>  $pages
     * @return array<int, list<int>>
     */
    public function trashedAbove(iterable $pages, User $actor): array
    {
        $parents = [];
        $locked = [];
        foreach ($pages as $page) {
            if ($page->type === 'page' && $page->status === 'scheduled' && $page->parent_id !== null && $page->trashed()
                && $this->permalinks->pagesNested() && $this->isLocked($page, $actor, $locked)) {
                $parents[$page->id] = $page->parent_id;
            }
        }

        /** @var array<int, Entry> $known */
        $known = [];
        $next = array_values(array_unique($parents));
        while ($next !== []) {
            $rows = Entry::withTrashed()->whereKey($next)->get(['id', 'site_id', 'parent_id', 'deleted_at']);
            foreach ($rows as $row) {
                $known[$row->id] = $row;
            }
            $next = [];
            foreach ($rows as $row) {
                if ($row->parent_id !== null && ! isset($known[$row->parent_id])) {
                    $next[$row->parent_id] = $row->parent_id;
                }
            }
            $next = array_values($next);
        }

        $out = [];
        foreach ($parents as $id => $parent) {
            $seen = [$id => true];
            while ($parent !== null && ! isset($seen[$parent]) && isset($known[$parent])) {
                $seen[$parent] = true;
                if ($known[$parent]->trashed()) {
                    $out[$id][] = $parent;
                }
                $parent = $known[$parent]->parent_id;
            }
        }

        return $out;
    }

    /**
     * The scheduled pages under each of these pages, in the Trash or not, that are locked for $actor (null:
     * no one acts, so every one): page id => those pages by id. A page with none is left out. One query for
     * pages without sub-pages, one more per level below them, whatever their number; branches too big to
     * read together are asked for in halves. A page whose own branch is too big to read counts every
     * scheduled page of the site as under it.
     *
     * @param  iterable<Entry>  $pages  with the columns PageRules::under() reads
     * @return array<int, array<int, Entry>>
     */
    public function scheduledUnder(iterable $pages, ?User $actor): array
    {
        $asked = [];
        foreach ($pages as $page) {
            if ($page->type === 'page') {
                $asked[$page->id] = $page;
            }
        }
        if ($asked === [] || ! $this->permalinks->pagesNested()) {
            return [];
        }
        $locked = [];
        $all = null;

        return $this->lockedUnder($asked, $actor, $locked, $all);
    }

    /**
     * scheduledUnder() for these pages of a site that nests page addresses.
     *
     * @param  array<int, Entry>  $asked  by id
     * @param  array<array-key, bool>  $locked  as isLocked()
     * @param  list<Entry>|null  $all  every scheduled page of the site, read once, for the first branch too big to read
     * @return array<int, array<int, Entry>>
     */
    private function lockedUnder(array $asked, ?User $actor, array &$locked, ?array &$all): array
    {
        $levels = PageRules::under(array_keys($asked), PageRules::WALK_SIZE, withTrashed: true);
        if ($levels === null && count($asked) > 1) {
            $out = [];
            foreach (array_chunk($asked, intdiv(count($asked) + 1, 2), preserve_keys: true) as $half) {
                $out += $this->lockedUnder($half, $actor, $locked, $all);
            }

            return $out;
        }
        $branch = $asked;
        $below = $levels === null
            ? $all ??= array_values(Entry::withTrashed()->where('type', 'page')->where('status', 'scheduled')->orderBy('id')->get(self::COLUMNS)->all())
            : array_merge([], ...$levels);
        foreach ($below as $sub) {
            $branch[$sub->id] = $sub;
        }

        $out = [];
        foreach ($branch as $sub) {
            if ($sub->status !== 'scheduled' || ($actor !== null && ! $this->isLocked($sub, $actor, $locked))) {
                continue;
            }
            if ($levels === null) {
                foreach (array_keys($asked) as $id) {
                    if ($id !== $sub->id) {
                        $out[$id][$sub->id] = $sub;
                    }
                }

                continue;
            }
            $seen = [$sub->id => true];
            $parent = $sub->parent_id;
            while ($parent !== null && ! isset($seen[$parent]) && isset($branch[$parent])) {
                $seen[$parent] = true;
                if (isset($asked[$parent])) {
                    $out[$parent][$sub->id] = $sub;
                }
                $parent = $branch[$parent]->parent_id;
            }
        }

        return $out;
    }

    /** Whether the page $id stands under the page $above, at any level, the Trash included: one query per level. */
    public function isUnder(int $id, int $above): bool
    {
        $seen = [];
        $parent = $id;
        while (! isset($seen[$parent])) {
            $seen[$parent] = true;
            $parent = Entry::withTrashed()->whereKey($parent)->first(['id', 'site_id', 'parent_id'])?->parent_id;
            if ($parent === null || $parent === $above) {
                return $parent === $above;
            }
        }

        return false;
    }

    /** The page's name in the website's default language, as sentence() takes it. */
    public function nameOf(int $id): string
    {
        return Cast::string(EntryTranslation::query()->where('entry_id', $id)->where('locale', $this->locales->default())->value('title'));
    }

    /**
     * The languages whose link these would change, with the link each has now ('' where it has none). None
     * when the site does not nest page addresses.
     *
     * @param  array<string, string|null>  $slugs  as heldBy()
     * @return array<string, string>
     */
    private function changedLinks(Entry $page, array $slugs): array
    {
        if ($page->type !== 'page' || ! $page->exists || $slugs === [] || ! $this->permalinks->pagesNested()) {
            return [];
        }
        $stored = EntryTranslation::query()->where('entry_id', $page->id)->whereIn('locale', array_keys($slugs))->pluck('slug', 'locale');
        $changed = [];
        foreach ($slugs as $locale => $slug) {
            $now = Cast::string($stored->get($locale));
            if ($slug === null ? trim($now) === '' : $slug !== $now) {
                $changed[$locale] = $now;
            }
        }

        return $changed;
    }

    /**
     * The scheduled pages under $page, not those in the Trash, that hold one of these languages; null when
     * there is nothing under it to ask about.
     *
     * @param  list<string>  $locales
     * @return Builder<Entry>|null
     */
    private function scheduledIn(Entry $page, array $locales): ?Builder
    {
        if ($locales === []) {
            return null;
        }
        $levels = PageRules::subPages($page, PageRules::WALK_SIZE);
        if ($levels === []) {
            return null;
        }
        $scheduled = Entry::query()->where('type', 'page')->where('status', 'scheduled')->whereKeyNot($page->id)
            ->whereHas('translations', static fn (Builder $version) => $version->whereIn('locale', $locales)); // it has an address in no other language
        if ($levels !== null) {
            $scheduled->whereKey(array_map(static fn (Entry $sub): int => $sub->id, array_merge(...$levels)));
        } // a branch too big to read: any scheduled page of the site may be under it

        return $scheduled;
    }

    /**
     * The name of the first of these scheduled pages that is locked for $actor, or null. The right to
     * publish is asked once per author, the only thing about a page it turns on (`entries.edit.own`), apart
     * for those approved for later, which nobody writes to; the name is read for the one found only.
     *
     * @param  Collection<int, Entry>  $scheduled
     */
    public function firstLocked(Collection $scheduled, User $actor): ?string
    {
        $locked = [];
        foreach ($scheduled as $sub) {
            if ($this->isLocked($sub, $actor, $locked)) {
                return $this->nameOf($sub->id);
            }
        }

        return null;
    }

    /** @param  array<array-key, bool>  $locked  the answers so far, by what they turn on (firstLocked()) */
    private function isLocked(Entry $sub, User $actor, array &$locked): bool
    {
        $key = ($sub->author_id ?? 0).($sub->approvedForLater() ? ':approved' : '');

        return $locked[$key] ??= $this->changes->scheduleLock($sub, $actor) !== null;
    }

    /** Why the write is refused, in the current locale: the page that is locked, by its name, and its sentence. */
    public static function sentence(string $title, string $why = self::LOCKED): string
    {
        return ($title !== '' ? '«'.$title.'»: ' : '').Cast::string(__($why));
    }
}
