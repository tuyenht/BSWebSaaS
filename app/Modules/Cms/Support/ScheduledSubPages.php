<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Actions\MovePage;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Routing\PathBuilder;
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
 * restored version, a first version made by AI, one more language added to a draft (AddEntryLanguageDraft),
 * a pending change put on the website) and by a move in the page tree (MovePage). A scheduled page in the
 * Trash counts there too: it may come back later.
 *
 * The Trash changes that address too: a page whose parent is in the Trash, or deleted for good, has an
 * address without the parent's link. So a scheduled page comes back from the Trash only together with the
 * pages above it (trashedAbove()), a page comes back only while no scheduled page out of the Trash hangs
 * on it (movedByRestore()), a scheduled page does not follow a page above it into the Trash later, to come
 * back with it at another address (heldOutOfTrash()), and a page is deleted for good only once no scheduled
 * page is left under it (scheduledUnder()), unless the member may publish that scheduled page.
 */
final readonly class ScheduledSubPages
{
    /** What the right to publish and the page's name are read from: never the whole row. */
    public const array COLUMNS = ['id', 'site_id', 'type', 'status', 'parent_id', 'author_id', 'scheduled_by', 'deleted_at'];

    /** The sentence said about scheduled content a member may not write to. */
    private const string LOCKED = 'entries.err_scheduled_later';

    /** The same about content approved for later, which nobody writes to. */
    private const string APPROVED = 'entries.err_approved_later';

    /** Why a page keeps its link and its place while a scheduled page under it is in the Trash. */
    private const string IN_TRASH = 'entries.err_scheduled_sub_in_trash';

    /** Why a page stays in the Trash while a scheduled page out of it would move with it. */
    public const string MOVED_BY_RESTORE = 'entries.err_scheduled_sub_on_restore';

    /** Why a scheduled page is not moved to the Trash while a page above it is there. */
    private const string UNDER_TRASH = 'entries.err_scheduled_under_trash';

    /** Said when the pages below are too many to read, so none is named. */
    private const string TOO_MANY = 'entries.err_too_many_below';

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
     * one in the Trash is asked about where page addresses are nested, and the branch is read again for it only
     * on a website that has such a page. Asked under the page-tree lock.
     *
     * @param  Collection<int, Entry>  $scheduled
     */
    public function heldByMove(Entry $page, Collection $scheduled, User $actor): ?string
    {
        $sub = $this->firstLocked($scheduled, $actor);
        if ($sub === null && $this->permalinks->pagesNested() && Entry::onlyTrashed()->where('type', 'page')->where('status', 'scheduled')->exists()) {
            $sub = array_find($this->scheduledUnder([$page], $actor)[$page->id] ?? [], static fn (Entry $below): bool => $below->trashed());
        }

        return $sub === null ? null : $this->whyHeld($page->id, $sub, $actor);
    }

    /**
     * Why the page $pageId is held by the scheduled page $sub: that page by its name, and the sentence for
     * the state it is in ($waiting for one out of the Trash). One approved for later is locked for everyone, so
     * nobody is sent to someone who may publish. One in the Trash gets $inTrash, and is named only to a member
     * whose Trash lists it. A page not found under $pageId stands for a branch too big to read
     * (scheduledUnder()): no name, TOO_MANY.
     */
    public function whyHeld(int $pageId, Entry $sub, User $actor, string $inTrash = self::IN_TRASH, string $waiting = self::LOCKED): string
    {
        if (! $this->isUnder($sub->id, $pageId)) {
            return self::sentence('', self::TOO_MANY);
        }
        if (! $sub->trashed()) {
            return self::sentence($this->nameOf($sub->id), $sub->approvedForLater() ? self::APPROVED : $waiting);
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
        return $this->underTrash($pages, $actor, inTrash: true);
    }

    /**
     * trashedAbove() for the pages in the Trash, or for those out of it.
     *
     * @param  iterable<Entry>  $pages
     * @return array<int, non-empty-list<int>>
     */
    private function underTrash(iterable $pages, User $actor, bool $inTrash): array
    {
        $parents = [];
        $locked = [];
        foreach ($pages as $page) {
            if ($page->type === 'page' && $page->status === 'scheduled' && $page->parent_id !== null && $page->trashed() === $inTrash
                && $this->permalinks->pagesNested() && $this->isLocked($page, $actor, $locked)) {
                $parents[$page->id] = $page->parent_id;
            }
        }
        $known = $this->pagesAbove($parents);

        $out = [];
        foreach ($parents as $id => $parent) {
            foreach (self::trail($id, $parent, $known) as $above) {
                if ($known[$above]->trashed()) {
                    $out[$id][] = $above;
                }
            }
        }

        return $out;
    }

    /**
     * These pages and every page above them, the Trash included, by id: one query per level for all of them.
     *
     * @param  array<array-key, int>  $ids
     * @return array<int, Entry>
     */
    private function pagesAbove(array $ids): array
    {
        $known = [];
        $next = array_values(array_unique($ids));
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

        return $known;
    }

    /**
     * The ids of the pages above the page $id from its parent up, nearest first.
     *
     * @param  array<int, Entry>  $known  as pagesAbove()
     * @return list<int>
     */
    private static function trail(int $id, ?int $parent, array $known): array
    {
        $trail = [];
        $seen = [$id => true];
        while ($parent !== null && ! isset($seen[$parent]) && isset($known[$parent])) {
            $seen[$parent] = true;
            $trail[] = $parent;
            $parent = $known[$parent]->parent_id;
        }

        return $trail;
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
     * scheduledUnder(), and one per level above the pages found. The answer for a page does not depend on
     * which of the others come back first: one that stands between a page and such a scheduled page is held by
     * it as well. A scheduled page whose address holds no link of the page coming back does not count
     * (sharingLink()), nor does one in the Trash: whoever put it there may publish it, or did so before the
     * page above, and both come back together. Asked under the page-tree lock (PageRules::lock).
     *
     * With $lock the pages found below are locked in id order and judged as they are then, so one scheduled
     * meanwhile counts; $pages are locked by the caller first, a page before those under it, as a delete for
     * good reaches them. Two windows stay, each one transaction wide. The link of a page above $pages is
     * saved under that page's own row lock, not the tree's: a save that judged the scheduled page while
     * $pages were in the Trash may still commit after they are back. And in a branch too big to read no row
     * is locked.
     *
     * @param  iterable<Entry>  $pages  as scheduledUnder(); those not in the Trash are left out
     * @param  bool  $lock  the pages come back now; false only says what a run would do
     * @return array<int, non-empty-array<int, Entry>>
     */
    public function movedByRestore(iterable $pages, User $actor, bool $lock = false): array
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

        return $this->sharingLink($this->lockedUnder($asked, $actor, $locked, $all, withTrashed: false, lock: $lock));
    }

    /**
     * The scheduled pages among these, locked for $actor, that may not go to the Trash: a page above them is
     * there already, so their address starts below it, and coming back together with it they would get
     * another one. By id. A page that takes its sub-pages along passes them too. Reads the pages above only
     * when there is such a page out of the Trash, one query per level for all of them. Asked under the
     * page-tree lock, on the rows as they are locked.
     *
     * @param  iterable<Entry>  $pages
     * @return array<int, Entry>
     */
    public function heldOutOfTrash(iterable $pages, User $actor): array
    {
        $byId = [];
        foreach ($pages as $page) {
            $byId[$page->id] = $page;
        }

        return array_intersect_key($byId, $this->underTrash($byId, $actor, inTrash: false));
    }

    /** Why the scheduled page $page is not moved to the Trash (heldOutOfTrash()): its name and what helps. */
    public function whyOutOfTrash(Entry $page): string
    {
        return self::sentence($this->nameOf($page->id), $page->approvedForLater() ? self::APPROVED : self::UNDER_TRASH);
    }

    /**
     * Of the pages held by the scheduled pages under them, those held only because their branch is too big to
     * read: none of the scheduled pages found really stands under them. One query per level, none when each
     * page is the parent of one of its own.
     *
     * @param  array<int, array<int, Entry>>  $held  as scheduledUnder() gives them
     * @return array<int, true>
     */
    public function heldBySize(array $held): array
    {
        $open = array_filter($held, static fn (array $subs, int $id): bool => array_all($subs, static fn (Entry $sub): bool => $sub->parent_id !== $id), ARRAY_FILTER_USE_BOTH);
        $known = $this->pagesAbove(self::parentsOf($open));

        return array_map(static fn (): true => true, array_filter($open, static fn (array $subs, int $id): bool => array_all($subs,
            static fn (Entry $sub): bool => ! in_array($id, self::trail($sub->id, $sub->parent_id, $known), true)), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Of the scheduled pages found for each page coming back, those whose address would hold its link. As
     * PathBuilder composes it, a page's address in a language starts with its parent's address in that
     * language, and a page with no link there (or the site root's) ends the chain: so the page coming back, and
     * each page between, must have a link in a language of the scheduled page. One found only because the
     * branch is too big to read is left out here: the pages above it are read, and the page coming back is not
     * among them, or one between is in the Trash.
     *
     * @param  array<int, non-empty-array<int, Entry>>  $held
     * @return array<int, non-empty-array<int, Entry>>
     */
    private function sharingLink(array $held): array
    {
        if ($held === []) {
            return [];
        }
        $known = $this->pagesAbove(self::parentsOf($held));
        $ids = array_keys($held + $known);
        foreach ($held as $subs) {
            array_push($ids, ...array_keys($subs));
        }
        $languages = [];
        foreach (EntryTranslation::query()->whereIntegerInRaw('entry_id', array_unique($ids))->get(['id', 'site_id', 'entry_id', 'locale', 'slug']) as $version) {
            if (! self::isRoot((string) $version->slug)) {
                $languages[$version->entry_id][] = $version->locale;
            }
        }

        $out = [];
        foreach ($held as $id => $subs) {
            foreach ($subs as $sub) {
                $trail = self::trail($sub->id, $sub->parent_id, $known);
                $at = array_search($id, $trail, true);
                if ($at === false || array_any(array_slice($trail, 0, $at), static fn (int $between): bool => $known[$between]->trashed())) {
                    continue;
                }
                $shared = array_reduce(array_slice($trail, 0, $at + 1), static fn (array $left, int $above): array => array_intersect($left, $languages[$above] ?? []), $languages[$sub->id] ?? []);
                if ($shared !== []) {
                    $out[$id][$sub->id] = $sub;
                }
            }
        }

        return $out;
    }

    /**
     * The parents of these scheduled pages.
     *
     * @param  array<int, array<int, Entry>>  $held
     * @return list<int>
     */
    private static function parentsOf(array $held): array
    {
        $parents = [];
        foreach ($held as $subs) {
            foreach ($subs as $sub) {
                if ($sub->parent_id !== null) {
                    $parents[$sub->parent_id] = $sub->parent_id;
                }
            }
        }

        return array_values($parents);
    }

    /**
     * scheduledUnder() for these pages of a site that nests page addresses; without the Trash,
     * movedByRestore() for these pages in it, the rows found locked first when $lock.
     *
     * @param  array<int, Entry>  $asked  by id
     * @param  array<array-key, bool>  $locked  as isLocked()
     * @param  list<Entry>|null  $all  every scheduled page of the site, read once, for the first branch too big to read
     * @return array<int, non-empty-array<int, Entry>>
     */
    private function lockedUnder(array $asked, ?User $actor, array &$locked, ?array &$all, bool $withTrashed = true, bool $lock = false): array
    {
        $levels = PageRules::under(array_keys($asked), PageRules::WALK_SIZE, $withTrashed);
        if ($levels === null && count($asked) > 1) {
            $out = [];
            foreach (array_chunk($asked, intdiv(count($asked) + 1, 2), preserve_keys: true) as $half) {
                $out += $this->lockedUnder($half, $actor, $locked, $all, $withTrashed, $lock);
            }

            return $out;
        }
        $branch = $asked;
        $below = $levels === null
            ? $all ??= array_values(($withTrashed ? Entry::withTrashed() : Entry::query())->where('type', 'page')->where('status', 'scheduled')->orderBy('id')->get(self::COLUMNS)->all())
            : array_merge([], ...$levels);
        if ($lock && $levels !== null && $below !== []) {
            // the strength of a move's row lock: a row that only points at one of them is still written meanwhile
            $below = Entry::query()->whereKey(array_map(static fn (Entry $sub): int => $sub->id, $below))->orderBy('id')->lock(MovePage::ROW_LOCK)->get(self::COLUMNS)->all();
        }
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

    /** The page's name as sentence() takes it: in the website's default language, else in one the page has. */
    public function nameOf(int $id): string
    {
        return Cast::string(EntryTranslation::query()->where('entry_id', $id)->where('title', '!=', '')
            ->orderByRaw('locale = ? desc', [$this->locales->default()])->orderBy('id')->value('title'));
    }

    /** Whether a page with this link adds nothing to the addresses below it. */
    private static function isRoot(string $slug): bool
    {
        return in_array(trim($slug, '/'), ['', PathBuilder::HOME_SLUG], true);
    }

    /**
     * The languages whose link these would change, with the link each has now ('' where it has none). None
     * when the site does not nest page addresses. No link and the site root's are one: neither is in the
     * address of a page below (PathBuilder).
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
            if ($slug === null ? trim($now) === '' : $slug !== $now && ! (self::isRoot($slug) && self::isRoot($now))) {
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
