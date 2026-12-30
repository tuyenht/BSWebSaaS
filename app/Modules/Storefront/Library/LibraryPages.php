<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Library;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\DocumentLibrary;

/**
 * Which categories and posts of the website belong to its «Thư viện tài liệu» section. A row read for its
 * address (RouteResolver, which finds none while the website's plan leaves the section out) already carries
 * the answer, DocumentLibrary::STATE, so an ordinary category or post page asks nothing more here.
 */
final readonly class LibraryPages
{
    public function __construct(private SectionResolver $sections) {}

    /** Whether the posts filed under $category are documents of the library. */
    public function holds(Taxonomy $category): bool
    {
        return self::told($category) ?? ($category->vocabulary === 'post_cat' && DocumentLibrary::is($this->sections->forCategory($category)['key'] ?? null));
    }

    /** Whether $entry is a document of the library: its main category stands in the section. */
    public function holdsEntry(Entry $entry): bool
    {
        return self::told($entry) ?? ($entry->type === 'post' && DocumentLibrary::is($this->sections->forEntry($entry)['key'] ?? null));
    }

    /** What the row's own read says (DocumentLibrary::STATE), or null when it was read without it. */
    private static function told(Entry|Taxonomy $row): ?bool
    {
        $attributes = $row->getAttributes();

        return array_key_exists(DocumentLibrary::STATE, $attributes) ? $attributes[DocumentLibrary::STATE] === true : null;
    }
}
