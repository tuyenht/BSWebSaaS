<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\ResolvedCategory;
use App\Modules\Cms\Routing\ResolvedContent;
use App\Modules\Cms\Routing\ResolvedProduct;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Tenancy\Context\ContentSections;

/**
 * Which addresses of the website belong to its «Văn bản» section (its own category, the kinds under it
 * and the posts filed under them), and whether visitors may open them: only while the website's plan
 * includes the section.
 *
 * A website without the section costs one small query per category or post page, asked once per request:
 * the answers are remembered per category, so the binding is scoped (Octane).
 */
final class LegalDocumentPages
{
    /** The section's own category, once read; false when not read yet. */
    private int|false|null $root = false;

    /** @var array<int, bool> category id => filed under the section */
    private array $held = [];

    public function __construct(
        private readonly ContentSections $own,
        private readonly SectionResolver $sections,
        private readonly LegalDocumentSection $section,
    ) {}

    /** Whether the address belongs to the section while the website may not use it: it answers as a missing page. */
    public function hides(ResolvedContent|ResolvedCategory|ResolvedProduct|null $resolved): bool
    {
        if ($resolved instanceof ResolvedCategory) {
            return $this->holds($resolved->taxonomy) && ! $this->section->enabled();
        }
        if (! $resolved instanceof ResolvedContent || $resolved->entry->type !== 'post' || $this->root() === null) {
            return false;
        }

        return $this->holds($resolved->entry->primaryCategory()) && ! $this->section->enabled();
    }

    /** Whether the posts filed under $category are documents of the section. */
    public function holds(?Taxonomy $category): bool
    {
        if ($category === null || $category->vocabulary !== 'post_cat' || $this->root() === null) {
            return false;
        }

        return $this->held[$category->id] ??= ($this->sections->forCategory($category)['key'] ?? null) === LegalDocumentSection::KEY;
    }

    /** The section's own category (the whole list's page), or null when the website has no such section. */
    public function root(): ?int
    {
        if ($this->root === false) {
            $this->root = $this->own->taxonomyIdOf(LegalDocumentSection::KEY);
        }

        return $this->root;
    }

    /**
     * Every category filing posts under the section; none on a website without it.
     *
     * @return list<int>
     */
    public function categories(): array
    {
        return $this->root() === null ? [] : $this->sections->categoriesOf(LegalDocumentSection::KEY);
    }

    /**
     * The categories whose pages and posts answer as missing now: the section's, while it is off.
     *
     * @return list<int>
     */
    public function hiddenCategories(): array
    {
        return $this->root() === null || $this->section->enabled() ? [] : $this->categories();
    }
}
