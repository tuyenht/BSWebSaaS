<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions\Taxonomies;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Cms\Actions\Taxonomies\Concerns\EditsTaxonomyTree;
use App\Modules\Cms\Enums\CategoryChildrenOnDelete;
use App\Modules\Cms\Enums\CategoryItemsOnDelete;
use App\Modules\Cms\Exceptions\RouteConflictException;
use App\Modules\Cms\Exceptions\TaxonomyChangeRejectedException;
use App\Modules\Cms\Models\InvitationCategoryScope;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Routing\CategoryChange;
use App\Modules\Cms\Routing\CategoryRelinker;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\BlockMediaUsage;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\EntryWorkflowResolver;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentKinds;
use App\Modules\Cms\Support\LegalDocumentPublication;
use App\Modules\Cms\Taxonomy\CategoryLimitGuard;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Cms\Taxonomy\TaxonomyTree;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Delete a category. Nothing filed under it or below it is lost by accident — the caller decides:
 *  - its entries and products ($items) move onto a target category of the same vocabulary, taking
 *    the deleted one's rank (so a primary category stays primary), or simply lose it; facet terms
 *    are never touched. Without a decision, a category with items is kept (has_items);
 *  - its sub-categories ($children) move up to its parent, taking its place among the siblings, or
 *    are deleted with it (their items handled the same way). Without a decision, a category with
 *    sub-categories is kept (has_children).
 * A category a content section is built on is never deleted (section_bound): the section's posts
 * would lose their home. Posts filed primarily under a deleted category that belongs to a section
 * must not leave it as a side effect — moved onto a category of another section (or of none), or
 * detached — unless the caller confirms it ($evenIfSectionChanges): a section carries their
 * permissions and approval workflow (section_changed). Posts whose section runs an active approval
 * workflow never leave it this way, confirmed or not (workflow_governed): the editor refuses the same
 * re-filing post by post, and a category change must not be the way around it.
 * Published posts (in the Trash too) that the delete would leave as official documents without what one
 * must have stop it, confirmed or not (documents_incomplete, LegalDocumentPublication); a file of theirs on
 * its way to the Trash is waited for when they may come into the document library. So does any
 * document, a draft or one in the Trash too, that would be left without a type (document_kind_required,
 * LegalDocumentKinds).
 *
 * Lifted sub-categories take their posts along, and a post being published or re-filed there at that moment is in no list
 * this could read: its address may hold the category that goes. So where a post category's sub-categories are lifted and
 * addresses are written again (what relink() is asked), the delete waits for these posts and keeps the next ones waiting
 * until its transaction ends, as a move does (LegalDocumentPublication::changeSections, MoveTaxonomy). What the wait may
 * have changed is asked again after it: the posts filed under the category that goes. A delete that lifts nothing, or
 * where the addresses are plain, and one of a product category never wait there: the posts under a category that goes
 * are locked one by one (CategoryRelinker::refile()).
 *
 * Members limited to a deleted category (member_category_scopes) never end up limited to nothing —
 * which reads as "every category": with a target their limit moves onto it, without one (items
 * detached, or a whole branch deleted with nothing to move onto) the delete is refused
 * (has_scoped_members) until someone changes those members' limits. Moving a limit can widen it,
 * so it is also refused unless the signed-in person could set those limits themselves (see
 * mayMoveLimits); limitedMembers() names the members concerned for the dialog. Open invitations
 * limited to a deleted category (invitation_category_scopes) count like members — their limit becomes
 * the member's on accept — and limitedInvitations() names them; a closed invitation's limit moves
 * onto the target, or goes without one.
 *
 * Every address that stops existing answers with a 301: each deleted category page (per language)
 * points to the target's page, else the nearest remaining category above, else the home page; posts
 * and products whose address carried a deleted or lifted category move with RouteSync's 301s
 * (CategoryRelinker). All in one transaction. Menu links to a deleted category follow its items onto
 * the target category when there is one; with no target they stay, and the website stops showing
 * a link whose target is gone.
 *
 * Who may manage categories (`taxonomies.manage`) is checked through TaxonomyPolicy for the person
 * signed in; a member limited to some
 * categories stays inside them (CategoryLimitGuard, outside_category_limits). Runs inside the tenant
 * context. Returns the counts the screen reports.
 */
final readonly class DeleteTaxonomy
{
    use EditsTaxonomyTree;

    public function __construct(
        private CategoryRelinker $relinker,
        private RouteSync $routes,
        private TaxonomyPaths $paths,
        private SectionResolver $sections,
        private EntryWorkflowResolver $workflows,
        private CurrentSite $site,
        private CategoryScopes $scopes,
        private CategoryLimitGuard $limits,
        private BlockMediaUsage $usage,
        private LegalDocumentPublication $documents,
        private LegalDocumentKinds $kinds,
    ) {}

    /**
     * @param  int|null  $limitsShown  how many members and open invitations the person was told are limited
     *                                 to what goes; with more than that now the delete is refused
     *                                 (limits_changed), as it would move a limit nobody saw. Null: not told.
     * @return array{categories: int, items: int, routes_moved: int, redirects: int, menu_links: int}
     *
     * @throws AuthorizationException
     * @throws TaxonomyChangeRejectedException
     */
    public function handle(
        Taxonomy $taxonomy,
        ?CategoryItemsOnDelete $items = null,
        ?Taxonomy $target = null,
        ?CategoryChildrenOnDelete $children = null,
        bool $evenIfSectionChanges = false,
        ?int $limitsShown = null,
    ): array {
        $this->authorizeManage();

        return DB::transaction(function () use ($taxonomy, $items, $target, $children, $evenIfSectionChanges, $limitsShown): array {
            $this->lockTree($this->site->id());
            $taxonomy = $this->reload($taxonomy, 'taxonomy_invalid');
            $this->limits->delete($taxonomy, $items === CategoryItemsOnDelete::Reassign ? $target?->id : null, $children === CategoryChildrenOnDelete::Delete);

            $branch = TaxonomyTree::branchOf($taxonomy->id);
            $childIds = array_keys(array_filter($branch, static fn (int $depth): bool => $depth === 1));
            if ($childIds !== [] && $children === null) {
                throw new TaxonomyChangeRejectedException('has_children');
            }
            $deleted = $children === CategoryChildrenOnDelete::Delete ? array_keys($branch) : [$taxonomy->id];

            if ($this->sections->boundAmong($deleted) !== []) {
                throw new TaxonomyChangeRejectedException('section_bound');
            }
            $targetId = $this->targetId($deleted, $items, $target);
            // Invitations first: an accept committing between the two counts is seen by one of them
            // (still open here, or a limited member below), never by neither.
            $invited = $this->scopedInvitations($deleted);
            $scoped = $this->scopedMembers($deleted);
            if (($scoped > 0 || $invited > 0) && ($targetId === null || ! $this->mayMoveLimits($deleted))) {
                throw new TaxonomyChangeRejectedException('has_scoped_members');
            }
            if ($limitsShown !== null && ($scoped > 0 || $invited > 0)
                && count($this->scopes->openInvitationsLimitedTo($deleted)) + count($this->scopes->membersLimitedTo($deleted)) > $limitsShown) {
                throw new TaxonomyChangeRejectedException('limits_changed');
            }
            $leaving = $this->leavingSection($deleted, $targetId);
            // Every deleted category shares one section (a nested section root is refused above as
            // section_bound), so the first one answers for all: one workflow lookup, not one per row.
            $governed = $leaving !== [] && $this->workflows->forCategory($leaving[0]) !== null;
            $this->assertMayLeave($leaving, $governed, $evenIfSectionChanges);

            $lifted = $children === CategoryChildrenOnDelete::Lift ? $childIds : [];
            $liftedBranches = $lifted === [] ? [] : array_values(array_diff(array_keys($branch), $deleted));
            $readdressed = $lifted !== [] && $taxonomy->vocabulary === CategoryScopes::POSTS
                && $this->relinker->resyncs('entry_taxonomies', CategoryChange::Moved);
            $entersLibrary = $this->mayEnterLibrary($deleted, $targetId);
            if ($readdressed || $entersLibrary) {
                // the posts refile() locks, in its order, together with the live ones that are lifted, then their files:
                // before lift() writes a category row
                LegalDocumentFiles::holdFiled($deleted, $readdressed ? $liftedBranches : []);
            }
            if ($readdressed) {
                LegalDocumentPublication::changeSections();
                if ($entersLibrary) {
                    LegalDocumentFiles::holdPublishedFiles($deleted);   // of a live post filed here meanwhile
                }
                // one may have been filed here meanwhile
                if ($items === null && $this->relinker->hasItems($deleted)) {
                    throw new TaxonomyChangeRejectedException('has_items');
                }
                $this->assertMayLeave($leaving, $governed, $evenIfSectionChanges);
            }
            $unfinished = $this->documents->unfinishedOnline();
            // asked once, while the section of a category is still remembered: lifting forgets it
            $isKind = $this->kinds->isKind($taxonomy);
            $untyped = $isKind && $this->kinds->deleteLeavesNone($deleted, $targetId);

            $slugs = TaxonomyTranslation::query()->whereIn('taxonomy_id', $deleted)->orderBy('taxonomy_id')->pluck('slug')->all();
            $retired = SiteRoute::query()->whereIn('taxonomy_id', $deleted)->get(['locale', 'path']);
            // Where visitors of a deleted category page land: the target, else the nearest remaining category above.
            $landings = [...($targetId === null ? [] : [$targetId]), ...array_reverse(TaxonomyTree::ancestorsOf($taxonomy->id))];

            if ($lifted !== []) {
                $this->lift($taxonomy, $lifted);
                // Which section a post belongs to follows its category's ancestors: forget the old answer.
                $this->sections->flush();
            }

            try {
                $refiled = $this->relinker->refile($deleted, $targetId);
                $routesMoved = $refiled['routes'] + $this->relinker->relink($liftedBranches, CategoryChange::Moved);
            } catch (RouteConflictException) {
                $this->sections->flush();   // what it remembers now is the tree that rolls back
                throw new TaxonomyChangeRejectedException('path_taken');
            }
            $landingPaths = [];
            foreach ($retired as $route) {
                $landingPaths[$route->locale] ??= $this->landingPath($landings, $route->locale);
                $this->routes->retire($route->locale, $route->path, $landingPaths[$route->locale]);
            }

            // Menu links follow the items: the person deleting chose where the category's content lives now.
            // Links in the menu trash too, so a restored link never points at the deleted category.
            $menuLinks = $targetId === null ? 0 : MenuItem::withTrashed()
                ->where('routable_type', 'taxonomy')
                ->whereIn('routable_id', $deleted)
                ->update(['routable_id' => $targetId]);

            // Invitations limited to a deleted category keep their limit on the target too — before the
            // members': a join copying an invitation's limits right now either waits for this move or
            // has copied them, and its member rows are moved below. Without a target only closed
            // invitations' rows are left (open ones were refused above): they limit nobody, and go.
            // Locks in the order an accept takes them (its invitation FOR UPDATE, then the member, then
            // the invitation's rows): first the invitations whose rows move, in id order, FOR KEY SHARE
            // (the lock the moved rows' foreign key takes anyway), then the limited members (with
            // members limited there is a target: refused above otherwise). An accept never waits on
            // this delete while this delete waits on it.
            if ($targetId !== null) {
                $this->lockInvitationsLimitedTo($deleted);
            }
            if ($scoped > 0 || $invited > 0) {
                $this->scopes->lockMembers(array_column($this->scopes->membersLimitedTo($deleted), 'id'));
                // Asked again now that they are held: a member may have been given a higher role since.
                if (! $this->mayMoveLimits($deleted)) {
                    $this->sections->flush();   // what it remembers now is the tree that rolls back
                    throw new TaxonomyChangeRejectedException('has_scoped_members');
                }
            }
            $invitationScopesMoved = $this->moveInvitationScopes($deleted, $targetId);
            // Members limited to a deleted category keep their limit on the target (never "every
            // category" by accident): the rows must be gone before the RESTRICT foreign key is checked.
            $scopesMoved = ($scoped === 0 && $invited === 0) || $targetId === null ? 0 : $this->moveScopes($deleted, $targetId);

            // A draft filed under a document type since its posts were re-filed would lose its type to the
            // cascade, unseen: hold the rows the delete takes, and ask what is filed there now. Locks, in
            // order: the tree (lockTree), the posts refile() moves, by id (the live ones that are lifted among them),
            // their files when they may come into the document library or a lift writes addresses again, the sections
            // for such a lift, then the files again when its posts come into the library, the invitations and members above, and the category rows last, by id: the lock the
            // DELETE below takes anyway, so it adds no wait of its own. Two writes of a post can still meet a lift that
            // holds the sections: one of a post filed here after the posts were locked, which refile() locks then, and
            // one that files a live post here, which holds this category's row. Both wait for the sections meanwhile.
            // The post's write gives up after its few seconds, or Postgres ends one of the two before that as a
            // deadlock, this delete or the post's write: that one is taken back whole and told to try again.
            // A save goes the same way: its post's row, then its category's FOR KEY
            // SHARE (the pivot row's foreign key), so it commits first and is seen here, or waits and finds
            // the category gone. (Its totals, should refile() have written the same category's, are the
            // meeting CategoryRelinker::refile() describes: one side is rolled back.) Taken before
            // refile(), this would hold a category while waiting for the post of a save that wants it.
            $untyped = $untyped || ($isKind && $this->kinds->holdsLate($deleted));

            // The category rows go last; their translations, routes and (now empty) pivot rows cascade.
            $count = Cast::int(Taxonomy::query()->whereKey($deleted)->delete());
            // Asked of the result, once the rows are gone: the delete waited for a save that was filing a post there
            // (its pivot row holds the category), and no later one can. What was published since this began counts too.
            $left = $this->documents->newlyUnfinished($unfinished);
            if ($left > 0) {
                $reason = $this->documents->onlyFilesLack($unfinished) ? 'documents_no_file' : 'documents_incomplete';
                $this->sections->flush();   // what it remembers now is the tree that rolls back
                throw new TaxonomyChangeRejectedException($reason, count: $left);
            }
            if ($untyped) {
                $this->sections->flush();   // as above
                throw new TaxonomyChangeRejectedException('document_kind_required');
            }
            // Their block slots' "in use" rows in the library are polymorphic (no foreign key): dropped
            // here, after the rows, so a slot save that held a category row has committed and is seen.
            $this->usage->forget('taxonomy', $deleted);

            Audit::record('cms.taxonomy.deleted', [
                'auditable_type' => Taxonomy::class,
                'auditable_id' => $taxonomy->id,
                'meta' => [
                    'ids' => $deleted,
                    'slugs' => $slugs,
                    'items' => $items?->value,
                    'target' => $targetId,
                    'children' => $children?->value,
                    'items_refiled' => $refiled['items'],
                    'routes_moved' => $routesMoved,
                    'redirects' => $retired->count(),
                    'menu_links' => $menuLinks,
                    'scopes_moved' => $scopesMoved,
                    'invitation_scopes_moved' => $invitationScopesMoved,
                ],
            ]);

            return ['categories' => $count, 'items' => $refiled['items'], 'routes_moved' => $routesMoved, 'redirects' => $retired->count(), 'menu_links' => $menuLinks];
        });
    }

    /**
     * The category the items move onto, null when they are detached — refusing a missing decision
     * while items exist, or a target that is not a remaining category of the same vocabulary.
     *
     * @param  list<int>  $deleted
     *
     * @throws TaxonomyChangeRejectedException
     */
    private function targetId(array $deleted, ?CategoryItemsOnDelete $items, ?Taxonomy $target): ?int
    {
        if ($items === null) {
            if ($this->relinker->hasItems($deleted)) {
                throw new TaxonomyChangeRejectedException('has_items');
            }

            return null;
        }
        if ($items === CategoryItemsOnDelete::Detach) {
            return null;
        }

        $target = $target === null ? null : Taxonomy::query()->whereKey($target->id)->first();
        if ($target === null || in_array($target->id, $deleted, true)) {
            throw new TaxonomyChangeRejectedException('target_invalid');
        }
        $vocabularies = Taxonomy::query()->whereKey($deleted)->distinct()->pluck('vocabulary')->all();
        if (array_diff(Cast::strings($vocabularies), [$target->vocabulary]) !== []) {
            throw new TaxonomyChangeRejectedException('vocabulary_mismatch');
        }

        return $target->id;
    }

    /**
     * The members limited to $taxonomy — or, with its sub-categories deleted too, to anything in its
     * branch — whose limits a delete would have to move: for the dialog to name before deleting.
     *
     * @return list<array{id: int, name: string}>
     *
     * @throws AuthorizationException
     */
    public function limitedMembers(Taxonomy $taxonomy, ?CategoryChildrenOnDelete $children = null): array
    {
        $this->authorizeManage();
        $deleted = $children === CategoryChildrenOnDelete::Delete ? array_keys(TaxonomyTree::branchOf($taxonomy->id)) : [$taxonomy->id];

        return array_map(
            static fn (array $member): array => ['id' => $member['id'], 'name' => $member['name']],
            $this->scopes->membersLimitedTo($deleted),
        );
    }

    /**
     * Whether the signed-in person may have the limits limitedMembers() and limitedInvitations() name
     * moved by a delete: for the dialog to say before a target is picked. handle() asks again.
     *
     * @throws AuthorizationException
     */
    public function mayMoveLimitsOf(Taxonomy $taxonomy, ?CategoryChildrenOnDelete $children = null): bool
    {
        $this->authorizeManage();

        return $this->mayMoveLimits($children === CategoryChildrenOnDelete::Delete ? array_keys(TaxonomyTree::branchOf($taxonomy->id)) : [$taxonomy->id]);
    }

    /**
     * Moving a limit onto the target can widen it (a sub-category merged into its parent hands the
     * member the parent's whole branch), so only someone who could set those limits by hand may
     * cause it — the same rule as a move (CategoryLimitGuard::mayChangeLimitsOf).
     *
     * @param  list<int>  $deleted
     */
    private function mayMoveLimits(array $deleted): bool
    {
        // Invitations first, as in handle(): one accepted between the two reads is judged here or as a member.
        return $this->limits->mayChangeLimitsOf([...$this->scopes->openInvitationsLimitedTo($deleted), ...$this->scopes->membersLimitedTo($deleted)]);
    }

    /**
     * The open invitations limited to $taxonomy (or, with its sub-categories deleted too, to anything
     * in its branch), by address: their limits move with a delete like a member's.
     *
     * @return list<array{id: int, name: string}>
     *
     * @throws AuthorizationException
     */
    public function limitedInvitations(Taxonomy $taxonomy, ?CategoryChildrenOnDelete $children = null): array
    {
        $this->authorizeManage();
        $deleted = $children === CategoryChildrenOnDelete::Delete ? array_keys(TaxonomyTree::branchOf($taxonomy->id)) : [$taxonomy->id];

        return array_map(
            static fn (array $invitation): array => ['id' => $invitation['id'], 'name' => $invitation['name']],
            $this->scopes->openInvitationsLimitedTo($deleted),
        );
    }

    /**
     * How many limits of open invitations (neither accepted nor withdrawn) name one of the
     * categories being deleted.
     *
     * @param  list<int>  $deleted
     */
    private function scopedInvitations(array $deleted): int
    {
        return InvitationCategoryScope::query()
            ->where('invitation_category_scopes.site_id', $this->site->id())
            ->whereIn('invitation_category_scopes.taxonomy_id', $deleted)
            ->join('invitations', fn (JoinClause $join) => $join->on('invitations.id', '=', 'invitation_category_scopes.invitation_id')
                ->on('invitations.site_id', '=', 'invitation_category_scopes.site_id'))
            ->whereNull('invitations.accepted_at')
            ->whereNull('invitations.revoked_at')
            ->count();
    }

    /**
     * Lock the invitations that have a limit on a deleted category, in id order, FOR KEY SHARE.
     *
     * @param  list<int>  $deleted
     */
    private function lockInvitationsLimitedTo(array $deleted): void
    {
        $site = $this->site->id();
        $placeholders = implode(', ', array_fill(0, count($deleted), '?'));
        DB::select(<<<SQL
            SELECT id FROM invitations
            WHERE site_id = ? AND id IN (
                SELECT invitation_id FROM invitation_category_scopes WHERE site_id = ? AND taxonomy_id IN ({$placeholders})
            )
            ORDER BY id
            FOR KEY SHARE
            SQL, [$site, $site, ...$deleted]);
    }

    /**
     * Point every invitation limit on a deleted category at the target instead (an invitation that
     * already has the target keeps that one row), or — without a target — drop them: only closed
     * invitations' are left by then. Returns the rows that moved or went.
     *
     * @param  list<int>  $deleted
     */
    private function moveInvitationScopes(array $deleted, ?int $targetId): int
    {
        $site = $this->site->id();
        if ($targetId !== null) {
            $placeholders = implode(', ', array_fill(0, count($deleted), '?'));
            DB::insert(<<<SQL
                INSERT INTO invitation_category_scopes (site_id, invitation_id, taxonomy_id, created_at)
                SELECT DISTINCT site_id, invitation_id, CAST(? AS bigint), now()
                FROM invitation_category_scopes
                WHERE site_id = ? AND taxonomy_id IN ({$placeholders})
                ON CONFLICT (site_id, invitation_id, taxonomy_id) DO NOTHING
                SQL, [$targetId, $site, ...$deleted]);
        }

        return Cast::int(InvitationCategoryScope::query()->where('site_id', $site)->whereIn('taxonomy_id', $deleted)->delete());
    }

    /**
     * How many member limits name one of the categories being deleted.
     *
     * @param  list<int>  $deleted
     */
    private function scopedMembers(array $deleted): int
    {
        return MemberCategoryScope::query()->where('site_id', $this->site->id())->whereIn('taxonomy_id', $deleted)->count();
    }

    /**
     * Point every member limit on a deleted category at the target instead; a member who already
     * has the target keeps that one row. Returns the members' limits that moved.
     *
     * @param  list<int>  $deleted
     */
    private function moveScopes(array $deleted, int $targetId): int
    {
        // The members' own limits lock, after the tree lock as everywhere else: a member leaving
        // the site or promoted right now is either seen gone here, or clears the moved row after.
        $this->scopes->lockMembers(array_column($this->scopes->membersLimitedTo($deleted), 'id'));

        $site = $this->site->id();
        $placeholders = implode(', ', array_fill(0, count($deleted), '?'));

        DB::insert(<<<SQL
            INSERT INTO member_category_scopes (site_id, user_id, taxonomy_id, created_at)
            SELECT DISTINCT site_id, user_id, CAST(? AS bigint), now()
            FROM member_category_scopes
            WHERE site_id = ? AND taxonomy_id IN ({$placeholders})
            ON CONFLICT (site_id, user_id, taxonomy_id) DO NOTHING
            SQL, [$targetId, $site, ...$deleted]);

        return Cast::int(MemberCategoryScope::query()->where('site_id', $site)->whereIn('taxonomy_id', $deleted)->delete());
    }

    /**
     * The deleted categories whose posts would end up outside the section they are in now: moved
     * onto a category of another section (or of none), or detached — since whatever category ranks
     * next may sit anywhere.
     *
     * @param  list<int>  $deleted
     * @return list<Taxonomy>
     */
    private function leavingSection(array $deleted, ?int $targetId): array
    {
        $target = $targetId === null ? null : Taxonomy::query()->whereKey($targetId)->first();
        $after = $target === null ? null : $this->sections->forCategory($target);

        return array_values(Taxonomy::query()->whereKey($deleted)->get()
            ->filter(function (Taxonomy $category) use ($target, $after): bool {
                $before = $this->sections->forCategory($category);

                return $before !== null && ($target === null || $before !== $after);
            })
            ->all());
    }

    /**
     * Whether posts of these categories, outside the document library, can be in it once they are gone: with the
     * target, or, without one, by a group of the library that moves up to be their main category.
     *
     * @param  list<int>  $deleted  all of one section, as handle() says
     */
    private function mayEnterLibrary(array $deleted, ?int $targetId): bool
    {
        $library = $this->sections->categoriesOf(DocumentLibrary::KEY);

        return $library !== [] && ! in_array($deleted[0], $library, true) && ($targetId === null || in_array($targetId, $library, true));
    }

    /**
     * Refuse to take posts out of their section: always where it has an approval workflow, else unless it was confirmed.
     *
     * @param  list<Taxonomy>  $leaving  what leavingSection() said
     *
     * @throws TaxonomyChangeRejectedException
     */
    private function assertMayLeave(array $leaving, bool $governed, bool $confirmed): void
    {
        if (($governed || ! $confirmed) && $this->relinker->hasPrimaryPosts($this->ids($leaving))) {
            throw new TaxonomyChangeRejectedException($governed ? 'workflow_governed' : 'section_changed');
        }
    }

    /**
     * @param  list<Taxonomy>  $categories
     * @return list<int>
     */
    private function ids(array $categories): array
    {
        return array_map(static fn (Taxonomy $category): int => $category->id, $categories);
    }

    /**
     * Move the children up to the deleted category's parent: those of its vocabulary take its place
     * among its siblings (in their own order), any of another vocabulary join the end of theirs.
     *
     * @param  list<int>  $childIds
     */
    private function lift(Taxonomy $taxonomy, array $childIds): void
    {
        $children = Taxonomy::query()->whereKey($childIds)->orderBy('position')->orderBy('id')->get(['id', 'vocabulary']);

        foreach ($children->groupBy('vocabulary') as $vocabulary => $group) {
            $siblings = $this->siblings(Cast::string($vocabulary), $taxonomy->parent_id);
            $at = array_search($taxonomy->id, $siblings, true);
            $moving = array_values(array_map(static fn (mixed $id): int => Cast::int($id), $group->modelKeys()));

            if ($at === false) {
                array_push($siblings, ...$moving);
            } else {
                array_splice($siblings, $at, 1, $moving);
            }
            $this->renumber($taxonomy->parent_id, $siblings);
        }

        foreach ($childIds as $child) {
            $this->paths->refreshBranch($child);
        }
    }

    /**
     * The first of the candidate categories with a page in this language, else the home page.
     *
     * @param  list<int>  $candidates
     */
    private function landingPath(array $candidates, string $locale): string
    {
        if ($candidates === []) {
            return '/';
        }

        $paths = SiteRoute::query()->whereIn('taxonomy_id', $candidates)->where('locale', $locale)->pluck('path', 'taxonomy_id');
        foreach ($candidates as $id) {
            if (isset($paths[$id])) {
                return Cast::string($paths[$id], '/');
            }
        }

        return '/';
    }
}
