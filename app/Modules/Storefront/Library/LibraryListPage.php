<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Library;

use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Storefront\Legal\LegalDocumentKind;
use App\Modules\Storefront\Legal\LegalDocumentReader;
use App\Modules\Storefront\Search\SearchText;
use App\Modules\Tenancy\Context\ContentSections;

/**
 * The list of the document library: the page of the section's own category (all of its documents) or of a group
 * (its own and those of the groups below it), newest first. The search looks in the page's own documents; the
 * group chips keep the words, so «Tất cả» looks for them in the whole section. On the section's own page it drops
 * them, and it stands there whenever a search found nothing.
 */
final readonly class LibraryListPage
{
    public function __construct(
        private ContentSections $own,
        private SectionResolver $sections,
        private LegalDocumentReader $categories,
        private LibraryReader $reader,
        private PathBuilder $paths,
    ) {}

    /**
     * @param  string|null  $after  the ulid the page goes on after
     * @return array{next: string|null, view: array<string, mixed>}
     */
    public function read(Taxonomy $category, SearchText $search, ?string $after, string $locale, string $path): array
    {
        // the section's own category first, then level by level; the groups in their own order
        $held = $this->sections->categoriesOf(DocumentLibrary::KEY);
        $root = $this->own->taxonomyIdOf(DocumentLibrary::KEY) ?? $held[0] ?? null;
        $groups = $this->categories->kinds($held, $locale);
        $within = $category->id === $root ? array_keys($groups) : self::under($groups, $category->id);
        // a text long enough but without a word is searched for too, and finds nothing
        $text = mb_strlen($search->text) >= SearchText::MIN_LENGTH ? $search->text : '';
        $page = $this->reader->page($locale, $within, $text, $after);
        // a search may look at posts that hold nothing it asks for: that page is empty, not missing
        abort_if($after !== null && $text === '' && $page['rows'] === [], 404);

        $words = $text === '' ? [] : ['q' => $text];
        $at = static fn (string $url, array $query): string => $query === [] ? $url : $url.'?'.http_build_query($query);
        $base = $this->paths->publicUrl($path, $locale);
        $chips = [];
        $filled = $this->reader->filled($locale, array_keys($groups));
        foreach ($groups as $id => $group) {
            $shown = $id === $root || $id === $category->id || array_intersect(self::under($groups, $id), $filled) !== [];
            if ($shown && $group->slug !== '') {
                $chip = ['name' => $id === $root ? __('storefront.library.all') : $group->name, 'on' => $id === $category->id,
                    'url' => $at($id === $category->id ? $base : $this->paths->publicUrl($this->paths->forTaxonomy($group->slug), $locale), $id === $root && $id === $category->id ? [] : $words)];
                $id === $root ? array_unshift($chips, $chip) : $chips[] = $chip;
            }
        }

        return [
            'next' => $page['next'] === null ? null : url($at($base, [...$words, 'sau' => $page['next']])),
            'view' => [
                'rows' => $page['rows'],
                'chips' => count($chips) > 1 || ($text !== '' && $page['rows'] === []) ? $chips : [],
                'action' => $base,
                'typed' => $search->text,
                'text' => $text,
                'short' => $text === '' && $search->text !== '',
                // nothing to look in yet: no search box
                'none' => $page['rows'] === [] && $text === '',
                'first' => $after === null ? null : $at($base, $words),
            ],
        ];
    }

    /**
     * The categories of the section at or below $id.
     *
     * @param  array<int, LegalDocumentKind>  $groups
     * @return list<int>
     */
    private static function under(array $groups, int $id): array
    {
        return array_keys(array_filter($groups, static fn (LegalDocumentKind $group): bool => in_array($id, $group->path, true)));
    }
}
