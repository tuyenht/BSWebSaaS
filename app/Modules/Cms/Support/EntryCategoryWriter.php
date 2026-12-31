<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Exceptions\SectionChangedMeanwhileException;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The one road by which a person's action files an entry under categories (the provisioning
 * seeders, which act for nobody, and products are the only other callers of assignCategories —
 * an arch test keeps that list). It applies the member's category limits (CategoryScopes):
 *
 *  - the primary category (index 0) must lie inside them (EntryPolicy::fileUnder), else the whole
 *    write is refused with the sentence that names the member's categories;
 *  - another category may be added or removed only inside them;
 *  - a category outside them that the post already carries stays, after the requested ones — the
 *    member can neither see it go nor take it off.
 *
 * For a member who is not limited — or when no person acts (a pending change folded in by the
 * system) — the requested list is written exactly as given. A live post whose main category becomes one
 * of the «Văn bản» section needs a document's facts there (LegalDocumentPublication): without them the
 * write is refused, and so is a post filed into a section the website's plan does not give (SectionWrites),
 * whoever acts. Runs inside the caller's transaction and tenant context.
 *
 * A post that gets another main category takes the lock that rule is asked under
 * (LegalDocumentPublication::holdSections()) before it changes the categories' totals: a change of the sections
 * holds that lock while it waits for the categories. For a live post the rule itself takes it, before the totals
 * are written; for any other it is taken here, as the same transaction may go on to publish the post. A save that
 * leaves the main category as it is writes no total and takes no lock.
 */
final class EntryCategoryWriter
{
    /**
     * File $entry under $categoryIds (index 0 = primary) on behalf of $actor (null: no person acts).
     * Returns the categories written, in order (those outside the actor's limits it kept included).
     *
     * @param  list<int>  $categoryIds
     * @return list<int>
     *
     * @throws AuthorizationException the primary category, or an added or removed one, lies outside the actor's limits
     * @throws SectionReadOnlyException the post would go into a section the plan does not give
     * @throws IncompleteLegalDocumentException a live post moved into the «Văn bản» section without a document's facts
     * @throws SectionChangedMeanwhileException a live post, its new category came into another section meanwhile: try again
     */
    public function assign(Entry $entry, array $categoryIds, ?User $actor): array
    {
        $written = $this->resolve($entry, $categoryIds, $actor);
        app(SectionWrites::class)->guardFiling($entry, $written);
        if ($entry->status !== 'published') {
            if ($entry->type === 'post' && $this->mainCategory($entry) !== ($written[0] ?? null)) {
                LegalDocumentPublication::holdSections();
            }
            $entry->assignCategories($written);
            $entry->unsetRelation('taxonomies');

            return $written;
        }

        // The refusal takes the new filing and its counts back itself: an admin screen shows it as a form
        // error, and that request's transaction is still committed.
        try {
            DB::transaction(fn () => app(CategoryItemCounts::class)->batch(function () use ($entry, $written): void {
                if ($entry->assignCategories($written)) {
                    $entry->unsetRelation('taxonomies');
                    app(LegalDocumentPublication::class)->guardLive($entry, refiled: true);
                }
            }));
        } finally {
            $entry->unsetRelation('taxonomies');
        }

        return $written;
    }

    /**
     * The categories to write: the request, checked against the actor's limits, plus those outside
     * the limits the entry keeps.
     *
     * @param  list<int>  $categoryIds
     * @return list<int>
     *
     * @throws AuthorizationException
     */
    public function resolve(Entry $entry, array $categoryIds, ?User $actor): array
    {
        $categoryIds = array_values(array_unique($categoryIds));
        if ($actor === null) {
            return $categoryIds;
        }
        $response = Gate::forUser($actor)->inspect('fileUnder', [Entry::class, $entry->type, $categoryIds[0] ?? null]);
        if ($response->denied()) {
            throw new AuthorizationException($response->message());
        }

        $scopes = app(CategoryScopes::class);
        if (! $scopes->isLimited($actor)) {
            return $categoryIds;
        }

        $current = $entry->exists ? $this->currentCategories($entry) : [];
        foreach ($categoryIds as $id) {
            if (! $scopes->coversId($actor, $id) && ! in_array($id, $current, true)) {
                throw new AuthorizationException($scopes->refusal($actor));   // adding one outside
            }
        }

        $kept = [];
        foreach ($current as $id) {
            if (! in_array($id, $categoryIds, true) && ! $scopes->coversId($actor, $id)) {
                $kept[] = $id;   // removing one outside is not theirs to do: it stays
            }
        }

        return [...$categoryIds, ...$kept];
    }

    /** The entry's main category: of the categories in hand when they are loaded, else as stored. */
    private function mainCategory(Entry $entry): ?int
    {
        if ($entry->relationLoaded('taxonomies')) {
            return $entry->primaryCategory()?->id;
        }
        $id = DB::table('entry_taxonomies')->where('site_id', app(CurrentSite::class)->id())
            ->where('entry_id', $entry->id)->where('position', 0)->value('taxonomy_id');

        return $id === null ? null : Cast::int($id);
    }

    /**
     * The entry's categories now, in order — facet terms excluded.
     *
     * @return list<int>
     */
    private function currentCategories(Entry $entry): array
    {
        $ids = [];
        foreach ($entry->taxonomies()->wherePivot('position', '<', Entry::FACET_POSITION_BASE)->get(['taxonomies.id']) as $taxonomy) {
            $ids[] = Cast::int($taxonomy->getKey());
        }

        return $ids;
    }
}
