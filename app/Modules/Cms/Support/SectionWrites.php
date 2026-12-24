<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\ContentSections;
use App\Modules\Tenancy\Entitlement\PlanWrites;

/**
 * Whether a post may be written in its content section: a section the website's plan does not give
 * (PlanWrites::closedSections()) keeps every post, on the website or not, and takes no new one and no
 * change. Asked by every action that writes a post, under the lock it takes on the post's row.
 *
 * Allowed there, so never asked: the Trash, deleting for good, a draft again, off the website, taking back
 * a schedule, the end time, throwing a pending change away, and moving the post out to another section.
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
    public function __construct(private PlanWrites $plan, private SectionResolver $resolver, private ContentSections $sections) {}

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
        $here = $entry !== null ? $this->sectionOf($entry) : null;
        $has = $entry === null ? [] : $entry->taxonomies()->pluck('taxonomies.id')->map(Cast::int(...))->all();
        $asked = array_values(array_unique([$categoryIds[0], ...array_diff($categoryIds, $has)]));
        $categories = Taxonomy::query()->whereKey($asked)->orderBy('id')->get();
        $this->resolver->primeCategories($categories);
        foreach ($categories as $category) {
            $section = $this->resolver->forCategory($category)['key'] ?? null;
            if ($section !== $here && $this->say($section) !== null) {
                return $this->say($section);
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

    /** Whether $category lies in such a section. */
    public function closedAt(Taxonomy $category): bool
    {
        return $this->limits() && $this->closed($this->resolver->forCategory($category)['key'] ?? null);
    }

    /** @throws SectionReadOnlyException $category lies in a closed section */
    public function guardCategory(Taxonomy $category): void
    {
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
            ? Cast::string(__('entries.err_plan_section_read_only', ['section' => $this->sections->labelOf($sectionKey)]))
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
