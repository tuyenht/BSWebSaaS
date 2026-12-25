<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Workflow\Models\Workflow;
use App\Modules\Workflow\Models\WorkflowState;
use App\Modules\Workflow\Models\WorkflowTransition;

/**
 * Whether a post may be written in its content section: a section the website's plan does not give
 * (PlanWrites::closedSections()) keeps every post, on the website or not, and takes no new one and no
 * change. Asked by every action that writes a post, under the lock it takes on the post's row.
 *
 * Allowed there, so never asked: the Trash (and back within PlanWrites::UNDO_MINUTES), deleting for good,
 * a draft again, off the website, taking back a schedule, the end time, throwing a pending change away, and
 * moving the post out to another section. A
 * move along an approval workflow is asked for what it does (guardMove()): one off the website or off the
 * schedule, or back to the workflow's starting stage, goes through; any other is refused.
 *
 * What decides: the post's main category, the section that covers it or the nearest category above it
 * (SectionResolver), and that section's key. The key is no one's to change on a website, so neither a new
 * name nor a new address of the section or its categories lets a post out of the rule. A post with no main
 * category, or in a section that is none of PlanWrites::SECTIONS, is not limited.
 *
 * While the plans decide nothing (PlanWrites::enforced()) or the plan gives every section, no question is
 * asked of the database.
 */
final readonly class SectionWrites
{
    public function __construct(private PlanWrites $plan, private SectionResolver $resolver) {}

    /** Whether any section is closed: false costs nothing while the plans decide nothing. */
    public function limits(): bool
    {
        return $this->plan->closedSections() !== [];
    }

    /** Why $entry may not be changed, published or restored where it is filed, or null. Its main category is read now, not from the model. */
    public function refusal(Entry $entry): ?string
    {
        return $this->say($this->sectionOf($entry));
    }

    /** @throws SectionReadOnlyException */
    public function guard(Entry $entry): void
    {
        self::refuse($this->refusal($entry));
    }

    /**
     * guard() for a move of $entry along its workflow, or of its pending change ($ofChange): refused in a
     * closed section unless allowsMove() lets it through.
     *
     * @throws SectionReadOnlyException
     */
    public function guardMove(Entry $entry, Workflow $workflow, string $transitionKey, bool $ofChange = false): void
    {
        $why = $this->refusal($entry);
        if ($why !== null && ! $this->allowsMove($entry, $workflow, $transitionKey, $ofChange)) {
            self::refuse($why);
        }
    }

    /**
     * Whether a closed section still takes this move of $entry (as its status stands), or of its pending
     * change: it adds nothing there. True for a move back to the workflow's starting stage (its writer's
     * draft), and for one that takes the post off the website or off its schedule; a change moving on leaves
     * its post where it is, so only the first is true of it. Never true of a move to a stage that publishes.
     * A move the workflow does not have is left to the engine, which says so.
     */
    public function allowsMove(Entry $entry, Workflow $workflow, string $transitionKey, bool $ofChange = false): bool
    {
        return $this->allowsMoveTo($entry, $workflow->states()
            ->whereIn('key', $workflow->transitions()->where('key', $transitionKey)->pluck('to_state')->all())
            ->first(), $ofChange);
    }

    /** allowsMove() for a screen that has the workflow's stages already: $to is the stage the move leads to. */
    public function allowsMoveTo(Entry $entry, ?WorkflowState $to, bool $ofChange = false): bool
    {
        return $to === null
            || (! $to->is_published && ($to->is_initial || (! $ofChange && in_array($entry->status, ['published', 'scheduled'], true))));
    }

    /**
     * Of the moves of $entry's pending change, those its section still takes: every one, unless the plan does not
     * give the section.
     *
     * @param  list<WorkflowTransition>  $moves
     * @return list<WorkflowTransition>
     */
    public function changeMovesTaken(Entry $entry, Workflow $workflow, array $moves): array
    {
        return $moves === [] || $this->closedNameOf($entry) === null ? $moves
            : array_values(array_filter($moves, fn (WorkflowTransition $move): bool => $this->allowsMoveTo($entry, $workflow->states->firstWhere('key', $move->to_state), ofChange: true)));
    }

    /**
     * Why $entry may not be saved with these categories (the main one first), or null: refusal(), then
     * filingRefusal(), its main category read once for both.
     *
     * @param  list<int>  $categoryIds
     */
    public function savingRefusal(Entry $entry, array $categoryIds): ?string
    {
        if (! $this->limits()) {
            return null;
        }
        $here = $this->sectionOf($entry);

        return $this->say($here) ?? $this->filingFrom($here, $entry, $categoryIds);
    }

    /**
     * Why $entry (null: one not written yet) may not be filed under $categoryIds (the main one first), or null:
     * its new main category, or any it does not have yet, lies in a closed section the post is not in already.
     *
     * @param  list<int>  $categoryIds
     */
    public function filingRefusal(?Entry $entry, array $categoryIds): ?string
    {
        if ($categoryIds === [] || ! $this->limits()) {
            return null;
        }

        return $this->filingFrom($entry !== null ? $this->sectionOf($entry) : null, $entry, $categoryIds);
    }

    /**
     * filingRefusal() for a post whose section now is $here (null: none, or one no question is asked of).
     *
     * @param  list<int>  $categoryIds
     */
    private function filingFrom(?string $here, ?Entry $entry, array $categoryIds): ?string
    {
        if ($categoryIds === []) {
            return null;
        }
        $has = $entry === null ? [] : $entry->taxonomies()->pluck('taxonomies.id')->map(Cast::int(...))->all();
        $asked = array_values(array_unique([$categoryIds[0], ...array_diff($categoryIds, $has)]));
        $categories = Taxonomy::query()->whereKey($asked)->orderBy('id')->get();
        $this->resolver->primeCategories($categories);
        foreach ($categories as $category) {
            $section = $this->resolver->forCategory($category)['key'] ?? null;
            $why = $section !== $here ? $this->say($section) : null;
            if ($why !== null) {
                return $why;
            }
        }

        return null;
    }

    /**
     * @param  list<int>  $categoryIds
     *
     * @throws SectionReadOnlyException
     */
    public function guardFiling(Entry $entry, array $categoryIds): void
    {
        self::refuse($this->filingRefusal($entry, $categoryIds));
    }

    /** Whether the posts and categories of the section with this key may only be read. */
    public function closed(?string $sectionKey): bool
    {
        return $sectionKey !== null && in_array($sectionKey, $this->plan->closedSections(), true);
    }

    /** Whether the categories of products may only be read: the plan takes no products, and their categories go with them. */
    public function productCategoriesClosed(): bool
    {
        return ! $this->plan->productsWritable();
    }

    /** Whether $category lies in such a section, or is a product category while the plan takes no products. */
    public function closedAt(Taxonomy $category): bool
    {
        if ($category->vocabulary === CategoryScopes::PRODUCTS && $this->productCategoriesClosed()) {
            return true;
        }

        return $this->limits() && $this->closed($this->resolver->forCategory($category)['key'] ?? null);
    }

    /** @throws SectionReadOnlyException $category lies in a closed section, or is of products the plan does not take */
    public function guardCategory(Taxonomy $category): void
    {
        if ($category->vocabulary === CategoryScopes::PRODUCTS && $this->productCategoriesClosed()) {
            self::refuse(Cast::string(__('catalog.err_plan_read_only')));
        }
        if ($this->limits()) {
            self::refuse($this->say($this->resolver->forCategory($category)['key'] ?? null));
        }
    }

    /** Whether what is filed under category $from would come into a closed section by going to category $to. */
    public function leadsInto(int $from, int $to): bool
    {
        if (! $this->limits()) {
            return false;
        }
        $rows = Taxonomy::query()->whereKey([$from, $to])->get()->keyBy('id');
        $section = fn (int $id): ?string => ($row = $rows->get($id)) instanceof Taxonomy ? ($this->resolver->forCategory($row)['key'] ?? null) : null;

        return $this->closed($section($to)) && $section($from) !== $section($to);
    }

    /** The name of the section with this key when it is closed, or null: what a screen says it is about. */
    public function closedName(?string $sectionKey): ?string
    {
        return $sectionKey !== null && $this->closed($sectionKey) ? $this->resolver->labelOf($sectionKey) : null;
    }

    /** closedName() of the section $entry is filed in. */
    public function closedNameOf(Entry $entry): ?string
    {
        return $this->closedName($this->sectionOf($entry));
    }

    /** The section's key when any section is closed; null otherwise, without a query. */
    private function sectionOf(Entry $entry): ?string
    {
        if ($entry->type !== 'post' || ! $this->limits()) {
            return null;
        }
        $main = $entry->taxonomies()->wherePivot('position', 0)->first();

        return $main instanceof Taxonomy ? ($this->resolver->forCategory($main)['key'] ?? null) : null;
    }

    /** The sentence a member reads about a closed section; null for any other. */
    public function say(?string $sectionKey): ?string
    {
        return $sectionKey !== null && $this->closed($sectionKey)
            ? Cast::string(__('entries.err_plan_section_read_only', ['section' => $this->resolver->labelOf($sectionKey)]))
            : null;
    }

    /** @throws SectionReadOnlyException */
    private static function refuse(?string $why): void
    {
        if ($why !== null) {
            throw new SectionReadOnlyException($why);
        }
    }
}
