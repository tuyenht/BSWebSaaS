<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Categories;

use App\Modules\Admin\Support\SectionWords;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Actions\Taxonomies\DeleteTaxonomy;
use App\Modules\Cms\Enums\CategoryChildrenOnDelete;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Navigation\MenuLoss;
use App\Modules\Cms\Routing\CategoryRelinker;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EntryWorkflowResolver;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Support\SectionWrites;
use App\Modules\Cms\Taxonomy\TaxonomyTree;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * What the delete (or merge) dialog shows before DeleteTaxonomy runs, so the person decides with
 * the numbers in front of them:
 *  - children: the direct sub-categories (lifted to the parent, or deleted with it);
 *  - categories: how many categories go (1, or the whole branch when the sub-categories go too);
 *  - items: the items whose main category goes (items_count — the kept counter, no live count);
 *  - leavingItems: of those, the ones that end up in another section (or in none) with the chosen
 *    target, which the person confirms (sectionChange, which is also true for posts in the Trash
 *    alone: leavingItems is 0 then);
 *  - menuLinks: the menu links (in the menu trash too) that the delete moves when it has a target;
 *  - menuLost, menuLostBelow: what visitors stop seeing when nothing takes the links: the items
 *    that point at what goes, and the other items under them (MenuLoss). All three whatever
 *    $target is: the browser says the ones that fit the choice on screen;
 *  - limitedMembers: how many members, and open invitations, are limited to a category that goes (never
 *    who: the viewer may have no right to see the members); limitsWiden: whether $target lies
 *    above what goes, so that a limit moved there also covers the rest under it; mayMoveLimits: whether the delete may move
 *    those limits (DeleteTaxonomy refuses it to someone who could not set them by hand);
 *  - locked: a section is built on one of them (never deleted); allowed: TaxonomyPolicy delete;
 *    governed: the section runs an approval workflow, so its posts may not leave it;
 *    kindRequired: documents go, and each must keep a type, so they are moved, never detached;
 *    held: the count is 0 and items are still filed there, which DeleteTaxonomy asks a place for
 *    (has_items): inTrash when some of them are in the Trash, which the count leaves out;
 *  - targets: where the items can go — same vocabulary, outside what goes (for a merge, outside
 *    the whole branch) — each with its refusal reason (section_read_only, workflow_governed,
 *    document_kind_required — for a document type, filed or not, a place that is no document type —
 *    outside_category_limits).
 * A merge is a delete with the items moved and the sub-categories lifted (MergeTaxonomy).
 * A bounded number of queries, whatever the size of the tree.
 */
final readonly class CategoryDeletePreview
{
    public function __construct(
        private CategoryScreen $screen,
        private DeleteTaxonomy $delete,
        private SectionResolver $sections,
        private EntryWorkflowResolver $workflows,
        private CategoryScopes $scopes,
        private SiteLocale $locales,
        private SectionWrites $writes,
        private CategoryRelinker $relinker,
        private MenuLoss $menuLoss,
    ) {}

    /**
     * @param  array{key: string, label: string, vocabulary: string, root: int|null, prefix: string}  $section
     * @return array<string, mixed>
     */
    public function for(array $section, Taxonomy $taxonomy, User $viewer, CategoryChildrenOnDelete $children, bool $merge = false, ?Taxonomy $target = null): array
    {
        $forest = $this->screen->forest($section);
        $branch = $forest->branch($taxonomy->id);
        $cascade = ! $merge && $children === CategoryChildrenOnDelete::Delete;
        $gone = $cascade ? $branch : [$taxonomy->id];
        $items = $forest->items($gone);
        $from = $forest->sectionOf($taxonomy->id);
        $isKind = $from === LegalDocumentSection::KEY;
        $held = $items === 0 && $this->relinker->hasItems($gone);
        $inTrash = $held && $this->hasTrashed($taxonomy->vocabulary === CategorySections::PRODUCT_VOCABULARY ? Product::class : Entry::class, $gone);
        // posts whose main category goes, the ones in the Trash too: what DeleteTaxonomy judges a section by
        $decides = $items > 0 || ($held && $this->relinker->hasPrimaryPosts($gone));
        $governed = $from !== null && $decides && $this->workflows->forCategory($taxonomy) !== null;
        $kindRequired = $isKind && ($items > 0 || $held);

        $to = $target === null ? null : $forest->sectionOf($target->id);
        // nothing picked yet, and staying without a category is not offered: nothing leaves
        $leaves = $from !== null && $decides && ($target === null ? ! $governed && ! $kindRequired : $to !== $from);
        // judged on the axis of the category's own vocabulary (posts, products); other vocabularies are never limited
        $limited = CategoryScopes::isAxis($taxonomy->vocabulary) && $this->scopes->isLimited($viewer, $taxonomy->vocabulary);

        $excluded = array_flip($merge || $cascade ? $branch : [$taxonomy->id]);
        $candidates = $this->screen->candidates($section, $forest, $excluded, $viewer, outerLevel: false);
        $names = $this->screen->translations(array_values(array_filter(array_merge(...array_column($candidates, 'ids')), static fn (?int $id): bool => $id !== null)));
        $main = $this->locales->default();

        $groups = [];
        foreach ($candidates as $group) {
            $options = [];
            foreach ($group['ids'] as $id) {
                if ($id === null) {
                    continue; // the outer level: a merge or a move of items needs a category
                }
                $row = $forest->get($id);
                if ($row?->ulid === null) {
                    continue;
                }
                $reason = null;
                $at = $forest->sectionOf($id);
                if ($at !== $from && ! $isKind && $this->writes->closed($at)) {
                    // a section the plan does not give takes nothing in; what is in it already may go to another category of it
                    // (a document type leaves «Văn bản» for no section, whatever the plan: said below)
                    $reason = 'section_read_only';
                } elseif ($governed && $at !== $from) {
                    $reason = 'workflow_governed';
                } elseif ($isKind && ($at !== $from || $forest->isSectionRoot($id))) {
                    $reason = 'document_kind_required';
                } elseif ($limited && ! $this->scopes->coversId($viewer, $id, $taxonomy->vocabulary)) {
                    $reason = 'outside_category_limits';
                }
                $options[] = [
                    'key' => $row->ulid,
                    'name' => $this->screen->nameOf($names[$id] ?? [], $main),
                    'level' => $forest->level($id),
                    'root' => $forest->isSectionRoot($id),
                    'ok' => $reason === null,
                    'reason' => $reason,
                    'message' => $reason === null ? null : SectionWords::text($section['key'], 'categories.reason_'.$reason),
                ];
            }
            if ($options !== []) {
                $groups[] = ['section' => $group['section'], 'label' => $group['label'], 'options' => $options];
            }
        }

        $which = $cascade ? CategoryChildrenOnDelete::Delete : CategoryChildrenOnDelete::Lift;
        // open invitations limited to what goes count like members: their limit is the member's on accept
        $members = [...$this->delete->limitedMembers($taxonomy, $which), ...$this->delete->limitedInvitations($taxonomy, $which)];

        $lost = $this->menuLoss->of($gone);

        return [
            'children' => count($forest->children($taxonomy->id)),
            'categories' => count($gone),
            'items' => $items,
            'leavingItems' => $leaves ? $items : 0,
            'sectionChange' => $leaves,
            // exactly what the delete moves onto a target, the links in the menu trash too
            'menuLinks' => MenuItem::withTrashed()->where('routable_type', 'taxonomy')->whereIn('routable_id', $gone)->count(),
            'menuLost' => $lost['items'],
            'menuLostBelow' => $lost['below'],
            'limitedMembers' => count($members),
            'limitsWiden' => $members !== [] && $target !== null && in_array($target->id, TaxonomyTree::ancestorsOf($taxonomy->id), true),
            'mayMoveLimits' => $members === [] || $this->delete->mayMoveLimitsOf($taxonomy, $which),
            'locked' => $this->sections->boundAmong($gone) !== [],
            'allowed' => Gate::forUser($viewer)->allows('delete', $taxonomy),
            'governed' => $governed,
            'kindRequired' => $kindRequired,
            'held' => $held,
            'inTrash' => $inTrash,
            'targets' => $groups,
        ];
    }

    /**
     * Whether something in the Trash is filed under these categories.
     *
     * @param  class-string<Entry|Product>  $model
     * @param  list<int>  $gone
     */
    private function hasTrashed(string $model, array $gone): bool
    {
        return $model::onlyTrashed()->whereHas('taxonomies', fn (Builder $filed) => $filed->whereKey($gone))->exists();
    }
}
