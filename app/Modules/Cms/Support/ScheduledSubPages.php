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
 * page tree (MovePage). A scheduled page in the Trash counts there too: it may come back later.
 *
 * The Trash changes that address too: a page whose parent is in the Trash, or deleted for good, has an
 * address without the parent's link. So a scheduled page comes back from the Trash only together with the
 * pages above it (trashedAbove()), a page comes back only while no scheduled page out of the Trash hangs
 * on it (movedByRestore()), and a page is deleted for good only once no scheduled page is left under it
 * (scheduledUnder()), unless the member may publish that scheduled page.
 */
final readonly class ScheduledSubPages
{
    /** What the right to publish and the page's name are read from: never the whole row. */
    private const array COLUMNS = ['id', 'site_id', 'type', 'status', 'parent_id', 'author_id', 'scheduled_by', 'deleted_at'];

    /** The sentence said about scheduled content a member may not write to. */
    private const string LOCKED = 'entries.err_scheduled_later';

    /** The same about content approved for later, which nobody writes to. */
    private const string APPROVED = 'entries.err_approved_later';

    /** Why a page keeps its link and its place while a scheduled page under it is in the Trash. */
    private const string IN_TRASH = 'entries.err_scheduled_sub_in_trash';

    /** Said when the pages below are too many to read, so none is named. */
    private const string TOO_MANY = 'entries.err_too_many_below';

    /** The same for a page coming back from the Trash, where only the pages out of it are read. */
    public const string TOO_MANY_TO_RESTORE = 'entries.err_too_many_below_restore';

    public function __construct(
        private SaveEntryDraft $changes,
        private PermalinkConfig $permalinks,
        private SiteLocale $locales,
    ) {}

    /**
     * Why these links are not written: the sentence about a scheduled page under $page, locked for $actor,
     * whose address they would change (whyHeld()); null when there is none. Nothing to hold when the site does
     * not nest page addresses, or when each link is the one stored already. Asked under $page's row lock, which every writer of its link takes.
     *
     * @param  array<string, string|null>  $slugs  the link to write by language; null: one is made where the language has none
     */
    public function heldBy(Entry $page, User $actor, array $slugs): ?string
    {
        $scheduled = $this->scheduledIn($page, array_keys($this->changedLinks($page, $slugs)));
        $sub = $scheduled === null ? null : $this->firstLocked($scheduled->orderBy('id')->get(self::COLUMNS), $actor);

        return $sub === null ? null : $this->whyHeld($page->id, $sub, $actor);
    }

    /**
     * Why $page keeps its parent: the sentence about a scheduled page under it that is locked for $actor,
     * or null. $scheduled are those out of the Trash, held on every website (the trail above them changes);
     * one in the Trash is asked about where page addresses are nested. Asked under the page-tree lock.
     *
     * @param  Collection<int, Entry>  $scheduled
     */
    public function heldByMove(Entry $page, Collection $scheduled, User $actor): ?string
    {
        $sub = $this->firstLocked($scheduled, $actor)
            ?? array_find($this->scheduledUnder([$page], $actor)[$page->id] ?? [], static fn (Entry $below): bool => $below->trashed());

        return $sub === null ? null : $this->whyHeld($page->id, $sub, $actor);
    }

    /**
     * Why the page $pageId is held by the scheduled page $sub: that page by its name, and the sentence for
     * the state it is in. One approved for later is locked for everyone, so nobody is sent to someone who may
     * publish. One in the Trash gets $inTrash, and is named only to a member whose Trash lists it. A page not
     * found under $pageId stands for a branch too big to read (scheduledUnder()): no name, $tooMany.
     */
    public function whyHeld(int $pageId, Entry $sub, User $actor, string $inTrash = self::IN_TRASH, string $tooMany = self::TOO_MANY): string
    {
        if (! $this->isUnder($sub->id, $pageId)) {
            return self::sentence('', $tooMany);
        }
        if (! $sub->trashed()) {
            return self::sentence($this->nameOf($sub->id), $sub->approvedForLater() ? self::APPROVED : self::LOCKED);
        }
        $listed = $sub->author_id === $actor->id || $actor->can('entries.delete.any');

        return self::sentence($listed ? $this->nameOf($sub->id) : '', $inTrash);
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
     * The scheduled pages out of the Trash, locked for $actor, whose address changes when each of these pages
     * comes back from it: page id => those pages by id. They are reached through pages out of the Trash only: a
     * page in the Trash between them keeps the ones below it at their address. As many queries as
     * scheduledUnder(), a branch too big to read counted the same way. The answer for a page does not depend
     * on which of the others come back first: one that stands between a page and such a scheduled page is held
     * by it as well. Asked under the page-tree lock (PageRules::lock).
     *
     * @param  iterable<Entry>  $pages  as scheduledUnder(); those not in the Trash are left out
     * @return array<int, non-empty-array<int, Entry>>
     */
    public function movedByRestore(iterable $pages, User $actor): array
    {
        $asked = [];
        foreach ($pages as $page) {
            if ($page->type === 'page' && $page->trashed()) {
                $asked[$page->id] = $page;
            }
        }
        if ($asked === [] || ! $this->permalinks->pagesNested()) {
            return [];
        }
        $locked = [];
        $all = null;

        return $this->lockedUnder($asked, $actor, $locked, $all, withTrashed: false);
    }

    /**
     * scheduledUnder() for these pages of a site that nests page addresses; without the Trash,
     * movedByRestore() for these pages in it.
     *
     * @param  array<int, Entry>  $asked  by id
     * @param  array<array-key, bool>  $locked  as isLocked()
     * @param  list<Entry>|null  $all  every scheduled page of the site, read once, for the first branch too big to read
     * @return array<int, non-empty-array<int, Entry>>
     */
    private function lockedUnder(array $asked, ?User $actor, array &$locked, ?array &$all, bool $withTrashed = true): array
    {
        $levels = PageRules::under(array_keys($asked), PageRules::WALK_SIZE, $withTrashed);
        if ($levels === null && count($asked) > 1) {
            $out = [];
            foreach (array_chunk($asked, intdiv(count($asked) + 1, 2), preserve_keys: true) as $half) {
                $out += $this->lockedUnder($half, $actor, $locked, $all, $withTrashed);
            }

            return $out;
        }
        $branch = $asked;
        $below = $levels === null
            ? $all ??= array_values(($withTrashed ? Entry::withTrashed() : Entry::query())->where('type', 'page')->where('status', 'scheduled')->orderBy('id')->get(self::COLUMNS)->all())
            : array_merge([], ...$levels);
        foreach ($below as $sub) {
            $branch[$sub->id] = $sub;
        }

        $out = [];
        foreach ($branch as $sub) {
            if ($sub->status !== 'scheduled' || (! $withTrashed && $sub->trashed()) || ($actor !== null && ! $this->isLocked($sub, $actor, $locked))) {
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
                if (! $withTrashed && $branch[$parent]->trashed()) {
                    break; // the address of $sub starts below this page
                }
                $parent = $branch[$parent]->parent_id;
            }
        }

        return $out;
    }

    /** Whether the page $id stands under the page $above, at any level, the Trash included: one query per level. */
    private function isUnder(int $id, int $above): bool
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
     * The scheduled pages under $page that hold one of these languages; null when there is nothing under it to
     * ask about. Those in the Trash count, as they may come back under the changed link; one out of the Trash
     * counts when no page between is in it, for else its address does not hang on $page (and that page comes
     * back only past movedByRestore()).
     *
     * @param  list<string>  $locales
     * @return Builder<Entry>|null
     */
    private function scheduledIn(Entry $page, array $locales): ?Builder
    {
        if ($locales === []) {
            return null;
        }
        $levels = PageRules::subPages($page, PageRules::WALK_SIZE, withTrashed: true);
        $ids = [];
        $reached = [$page->id => true];
        foreach (array_merge([], ...($levels ?? [])) as $sub) { // level by level: a page comes after its parent
            if (! $sub->trashed() && $sub->parent_id !== null && isset($reached[$sub->parent_id])) {
                $reached[$sub->id] = true;
            }
            if ($sub->status === 'scheduled' && ($sub->trashed() || isset($reached[$sub->id]))) {
                $ids[] = $sub->id;
            }
        }
        if ($levels !== null && $ids === []) {
            return null;
        }
        $scheduled = Entry::withTrashed()->where('type', 'page')->where('status', 'scheduled')->whereKeyNot($page->id)
            ->whereHas('translations', static fn (Builder $version) => $version->whereIn('locale', $locales)); // it has an address in no other language
        if ($levels !== null) {
            $scheduled->whereKey($ids);
        } // a branch too big to read: any scheduled page of the site may be under it

        return $scheduled;
    }

    /**
     * The first of these scheduled pages that is locked for $actor, or null. The right to publish is asked
     * once per author, the only thing about a page it turns on (`entries.edit.own`), apart for those approved
     * for later, which nobody writes to.
     *
     * @param  Collection<int, Entry>  $scheduled
     */
    private function firstLocked(Collection $scheduled, User $actor): ?Entry
    {
        $locked = [];
        foreach ($scheduled as $sub) {
            if ($this->isLocked($sub, $actor, $locked)) {
                return $sub;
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

    /** Why the write is refused, in the current locale: the page that is locked, by its name ('': none is said), and its sentence. */
    public static function sentence(string $title, string $why = self::LOCKED): string
    {
        return ($title !== '' ? '«'.$title.'»: ' : '').Cast::string(__($why));
    }
}
