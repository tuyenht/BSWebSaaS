<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions\Taxonomies;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Cms\Actions\Taxonomies\Concerns\EditsTaxonomyTree;
use App\Modules\Cms\Exceptions\RouteConflictException;
use App\Modules\Cms\Exceptions\TaxonomyChangeRejectedException;
use App\Modules\Cms\Jobs\RecountCategoryPublicCounts;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\CategoryChange;
use App\Modules\Cms\Routing\CategoryRelinker;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\CategoryPublicCounts;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\EntryWorkflowResolver;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentKinds;
use App\Modules\Cms\Support\LegalDocumentPublication;
use App\Modules\Cms\Taxonomy\CategoryLimitGuard;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Cms\Taxonomy\TaxonomyRules;
use App\Modules\Cms\Taxonomy\TaxonomyTree;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Move a category — with everything under it — to a position among a parent's children of the same
 * vocabulary (null parent = top level). Both the old and the new sibling lists are renumbered 0..n.
 *
 * A new parent must be on this site, of the same vocabulary, not the category itself or anything
 * under it, and deep enough room must be left: the parent's level plus the moved branch's height may
 * not exceed TaxonomyRules::MAX_DEPTH. A section carries its posts' permissions and approval workflow,
 * so a move that would take posts out of their section (to another one, or to none) is refused as
 * section_changed unless the caller confirms it ($evenIfSectionChanges — the screen shows what moves
 * where first); a branch without posts, or posts joining a section from none, move freely. Posts whose
 * section runs an active approval workflow never leave it this way, confirmed or not
 * (workflow_governed): the editor refuses the same re-filing post by post, and a category move must
 * not be the way around it. A move that would leave published posts (in the Trash too) as official
 * documents without what one must have is refused as well, confirmed or not (documents_incomplete,
 * LegalDocumentPublication); a post known to have no file before the move waits for anything is told at once. A
 * document type never leaves its section and no other category comes in, with posts or without
 * (section_locked, LegalDocumentKinds).
 *
 * A post being published or re-filed at that moment is in no list the move could read, and it has taken its rules and
 * its address from where the category stands now. So a move of a post category that gives it another section, or after
 * which addresses are written again (what relink() is asked), waits for these posts and keeps the next ones waiting
 * until its transaction ends (LegalDocumentPublication::changeSections). Whether the category has posts is not asked
 * first: one being filed there cannot be seen yet. relink() answers for the whole website, not for the sections this
 * move touches: once the addresses of one section are not the plain ones, every move of a post category to another
 * parent waits, also inside a section whose addresses hold no category. Only where all of them are plain does a new
 * parent in the same section wait for none. Another position under the same parent never waits, nor does a product
 * category, which holds no post.
 *
 * The locks, in order: the tree; the live posts of the branch, then their document files
 * (LegalDocumentFiles::holdPublished): every post where addresses are written again, as its redirect needs the post's
 * row, and those with a document on the way into the document library, so a file on its way to the Trash is waited
 * for; the sections; the category rows. What the wait may have changed is read after it: the posts filed here, the
 * posts that lack something, the live posts to re-address.
 *
 * Reordering under the current parent skips those checks, so a tree that predates the rules can
 * still be sorted. On a new parent the branch's structural paths are
 * rewritten and — where the permalink presets carry the category chain — the posts and products
 * filed under the branch follow, each with a 301 (CategoryRelinker), in the same transaction.
 *
 * A move that takes the branch into or out of a limited member's reach changes that member's
 * limits, so it needs someone who could set them by hand (changes_member_limits,
 * CategoryLimitGuard::reach). Who may manage categories (`taxonomies.manage`) is checked through
 * TaxonomyPolicy for the person signed in; a member limited to some
 * categories stays inside them (CategoryLimitGuard, outside_category_limits). Runs inside the tenant
 * context.
 */
final readonly class MoveTaxonomy
{
    use EditsTaxonomyTree;

    public function __construct(
        private TaxonomyPaths $paths,
        private CategoryRelinker $relinker,
        private SectionResolver $sections,
        private EntryWorkflowResolver $workflows,
        private CurrentSite $site,
        private CategoryLimitGuard $limits,
        private CategoryPublicCounts $publicCounts,
        private LegalDocumentPublication $documents,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws TaxonomyChangeRejectedException
     */
    public function handle(Taxonomy $taxonomy, ?Taxonomy $parent, int $position, bool $evenIfSectionChanges = false): void
    {
        $this->authorizeManage();
        DB::transaction(function () use ($taxonomy, $parent, $position, $evenIfSectionChanges): void {
            $this->lockTree($this->site->id());
            $taxonomy = $this->reload($taxonomy, 'taxonomy_invalid');
            $parent = $parent === null ? null : $this->reload($parent, 'parent_invalid');
            $this->limits->move($taxonomy, $parent);
            if ($parent?->id !== $taxonomy->parent_id) {
                // Taking the branch into or out of a limited member's reach changes their limits.
                $this->limits->reach(
                    TaxonomyTree::ancestorsOf($taxonomy->id),
                    $parent === null ? [] : [...TaxonomyTree::ancestorsOf($parent->id), $parent->id],
                );
            }

            $branch = TaxonomyTree::branchOf($taxonomy->id);
            $oldParent = $taxonomy->parent_id;
            $newParent = $parent?->id;
            $reparented = $newParent !== $oldParent;

            if ($parent !== null && isset($branch[$parent->id])) {
                throw new TaxonomyChangeRejectedException('parent_invalid');
            }
            if ($reparented && $parent !== null && $parent->vocabulary !== $taxonomy->vocabulary) {
                throw new TaxonomyChangeRejectedException('vocabulary_mismatch');
            }
            $parentLevel = $parent === null ? 0 : TaxonomyTree::levelOf($parent->id);
            if ($reparented && $parentLevel + TaxonomyTree::heightOf($branch) > TaxonomyRules::MAX_DEPTH) {
                throw new TaxonomyChangeRejectedException('depth_exceeded');
            }
            $leaving = $reparented ? $this->leavingSection($taxonomy, $parent, array_keys($branch)) : [];
            $takesPosts = $this->takesPostsAlong($taxonomy, $leaving, $evenIfSectionChanges);

            $follows = $reparented && $this->sections->boundAmong([$taxonomy->id]) === [];   // its section is its parent's
            $from = $follows ? ($this->sections->forCategory($taxonomy)['key'] ?? null) : null;
            $to = $follows && $parent !== null ? ($this->sections->forCategory($parent)['key'] ?? null) : null;
            $locked = $follows && LegalDocumentKinds::crosses($from, $to);
            $ofPosts = $reparented && ! $locked && $taxonomy->vocabulary === CategoryScopes::POSTS;
            $readdressed = $ofPosts && $this->relinker->resyncs('entry_taxonomies', CategoryChange::Moved);
            if ($ofPosts && ($from !== $to || $readdressed)) {
                $entersLibrary = DocumentLibrary::is($to) && ! DocumentLibrary::is($from);
                // Where no address follows a category, nothing but a missing file can refuse the move from here on: told
                // now, before a post is locked. Elsewhere an address already taken is told first, so all posts whose
                // address may change are locked before the lock of the sections, those without a file too.
                $bare = $entersLibrary && ! $readdressed ? $this->documents->withoutFileUnder($this->following($branch)) : 0;
                if ($bare > 0) {
                    throw new TaxonomyChangeRejectedException('documents_no_file', count: $bare);
                }
                if ($entersLibrary || $readdressed) {
                    // posts, then files, before any category row is written; a branch's nested section is held along
                    LegalDocumentFiles::holdPublished(array_keys($branch), everyPost: $readdressed);
                }
                LegalDocumentPublication::changeSections();
                if ($entersLibrary) {
                    LegalDocumentFiles::holdPublishedFiles(array_keys($branch));   // of a post that went live meanwhile
                }
                if (! $takesPosts) {
                    $this->takesPostsAlong($taxonomy, $leaving, $evenIfSectionChanges);   // one may have been filed here meanwhile
                }
            }
            $unfinished = $reparented ? $this->documents->unfinishedOnline() : [];

            $siblings = $this->siblings($taxonomy->vocabulary, $newParent, except: $taxonomy->id);
            array_splice($siblings, max(0, min($position, count($siblings))), 0, [$taxonomy->id]);
            $this->renumber($newParent, $siblings);

            $routesMoved = 0;
            if ($reparented) {
                $this->renumber($oldParent, $this->siblings($taxonomy->vocabulary, $oldParent));
                $this->paths->refreshBranch($taxonomy->id);
                // The branch's items now count toward other categories above it: the public tree
                // totals of the ancestors the old and new chains do not share are counted again, off
                // the request once this commits (a top category's total is its whole branch).
                $oldChain = $oldParent === null ? [] : [...TaxonomyTree::ancestorsOf($oldParent), $oldParent];
                $newChain = $newParent === null ? [] : [...TaxonomyTree::ancestorsOf($newParent), $newParent];
                $changed = array_values(array_unique([...array_diff($oldChain, $newChain), ...array_diff($newChain, $oldChain)]));
                // A branch moved into or out of a catalog root's branch lists another kind of item
                // (products there, posts elsewhere): its own categories are counted again too.
                $roots = $this->publicCounts->catalogRoots();
                if (array_values(array_intersect($roots, [...$oldChain, $taxonomy->id])) !== array_values(array_intersect($roots, [...$newChain, $taxonomy->id]))) {
                    $changed = array_values(array_unique([...$changed, ...array_keys($branch)]));
                }
                if ($changed !== []) {
                    sort($changed);
                    RecountCategoryPublicCounts::dispatch($this->site->id(), $changed);
                }
                // Which section a post belongs to follows its category's ancestors: forget the old answer.
                $this->sections->flush();

                try {
                    $routesMoved = $this->relinker->relink(array_keys($branch), CategoryChange::Moved);
                } catch (RouteConflictException) {
                    $this->sections->flush();   // what it remembers now is the tree that rolls back
                    throw new TaxonomyChangeRejectedException('path_taken');
                }
                $left = $this->documents->newlyUnfinished($unfinished);
                if ($left > 0) {
                    $reason = $this->documents->onlyFilesLack($unfinished) ? 'documents_no_file' : 'documents_incomplete';
                    $this->sections->flush();   // what it remembers now is the tree that rolls back
                    throw new TaxonomyChangeRejectedException($reason, count: $left);
                }
                if ($locked) {
                    $this->sections->flush();   // as above
                    throw new TaxonomyChangeRejectedException('section_locked');
                }
            }

            Audit::record('cms.taxonomy.moved', [
                'auditable_type' => Taxonomy::class,
                'auditable_id' => $taxonomy->id,
                'meta' => [
                    'from_parent' => $oldParent,
                    'parent' => $newParent,
                    'position' => array_search($taxonomy->id, $siblings, true),
                    'categories' => count($branch),
                    'routes_moved' => $routesMoved,
                ],
            ]);
        });
    }

    /**
     * The categories of the branch whose section is the moved category's: all but a section root inside the branch
     * and what lies under it.
     *
     * @param  non-empty-array<int, int>  $branch
     * @return list<int>
     */
    private function following(array $branch): array
    {
        $roots = $this->sections->boundAmong(array_keys($branch));

        return array_keys($roots === [] ? $branch : array_diff_key($branch, TaxonomyTree::branchesOf($roots)));
    }

    /**
     * Whether the move takes posts out of the section they are in: a post is filed primarily under one of $leaving.
     * Refused where that section has an approval workflow, and unless it was confirmed.
     *
     * @param  list<int>  $leaving  what leavingSection() said
     *
     * @throws TaxonomyChangeRejectedException
     */
    private function takesPostsAlong(Taxonomy $taxonomy, array $leaving, bool $confirmed): bool
    {
        if (! $this->relinker->hasPrimaryPosts($leaving)) {
            return false;
        }
        if ($this->workflows->forCategory($taxonomy) !== null) {
            throw new TaxonomyChangeRejectedException('workflow_governed');
        }
        if (! $confirmed) {
            throw new TaxonomyChangeRejectedException('section_changed');
        }

        return true;
    }

    /**
     * The categories the move takes out of the section they are in: the part of the branch that gets
     * its section through the moved category (a section root inside the branch keeps its own). A section
     * root itself never changes section, and posts joining a section from none gain an approval workflow
     * rather than escape one.
     *
     * @param  list<int>  $branch
     * @return list<int>
     */
    private function leavingSection(Taxonomy $taxonomy, ?Taxonomy $parent, array $branch): array
    {
        $before = $this->sections->forCategory($taxonomy);
        if ($before === null || $this->sections->boundAmong([$taxonomy->id]) !== []) {
            return [];
        }
        $after = $parent === null ? null : $this->sections->forCategory($parent);
        if ($after === $before) {
            return [];
        }

        $following = Taxonomy::query()->whereKey($branch)->get()
            ->filter(fn (Taxonomy $category): bool => $this->sections->forCategory($category) === $before)
            ->modelKeys();

        return array_values(array_map(static fn (mixed $id): int => Cast::int($id), $following));
    }
}
