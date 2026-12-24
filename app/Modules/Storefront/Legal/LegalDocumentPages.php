<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Tenancy\Context\ContentSections;

/**
 * Which categories and posts of the website belong to its «Văn bản» section. A row read for its address
 * (RouteResolver, which finds none while the website's plan leaves the section out) already carries the
 * answer, LegalDocumentSection::STATE, so an ordinary category or post page asks nothing more here.
 *
 * What a page of the section reads is remembered for the request, so the binding is scoped (Octane).
 */
final class LegalDocumentPages
{
    /** The section's own category, once read; false when not read yet. */
    private int|false|null $root = false;

    /** @var list<int>|null */
    private ?array $categories = null;

    public function __construct(
        private readonly ContentSections $own,
        private readonly SectionResolver $sections,
    ) {}

    /** Whether the posts filed under $category are documents of the section. */
    public function holds(Taxonomy $category): bool
    {
        return self::told($category) ?? ($category->vocabulary === 'post_cat' && ($this->sections->forCategory($category)['key'] ?? null) === LegalDocumentSection::KEY);
    }

    /** Whether $entry, whose main category is $category, is a document of the section. */
    public function holdsEntry(Entry $entry, Taxonomy $category): bool
    {
        return self::told($entry) ?? $this->holds($category);
    }

    /**
     * The section's own category, whose page lists all of its documents: the first it covers. Null when
     * the website has no such section, or it covers nothing.
     */
    public function root(): ?int
    {
        if ($this->root === false) {
            // a section may cover categories without naming a first one
            $this->root = $this->own->taxonomyIdOf(LegalDocumentSection::KEY) ?? $this->categories()[0] ?? null;
        }

        return $this->root;
    }

    /**
     * Every category filing posts under the section, the ones it covers first; none on a website without it.
     *
     * @return list<int>
     */
    public function categories(): array
    {
        return $this->categories ??= $this->sections->categoriesOf(LegalDocumentSection::KEY);
    }

    /** What the row's own read says (LegalDocumentSection::STATE), or null when it was read without it. */
    private static function told(Entry|Taxonomy $row): ?bool
    {
        $attributes = $row->getAttributes();

        return array_key_exists(LegalDocumentSection::STATE, $attributes) ? $attributes[LegalDocumentSection::STATE] !== null : null;
    }
}
