<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Tenancy\Context\ContentSections;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\DB;

/**
 * The document types: the categories of the «Văn bản» section, but for the section's own one, which
 * stands for «no type picked». Two rules hold them together, for the posts of every status and those in
 * the Trash (LegalDocumentPublication asks only about the published ones):
 *
 *  - a type stays in its section and no category of elsewhere comes in (MoveTaxonomy, section_locked):
 *    a document carries a number, a date and an issuer that no other section shows;
 *  - deleting a type leaves no document without one (DeleteTaxonomy, document_kind_required).
 *
 * A website without the section pays for no read of its own here: the section of a category is remembered.
 */
final readonly class LegalDocumentKinds
{
    public function __construct(private SectionResolver $sections, private ContentSections $own, private CurrentSite $site) {}

    /** Whether going from the section with key $from to the one with key $to (null = none) enters or leaves «Văn bản». */
    public static function crosses(?string $from, ?string $to): bool
    {
        return $from !== $to && in_array(LegalDocumentSection::KEY, [$from, $to], true);
    }

    /** Whether $category is a document type. */
    public function isKind(Taxonomy $category): bool
    {
        return ($this->sections->forCategory($category)['key'] ?? null) === LegalDocumentSection::KEY
            && $this->own->taxonomyIdOf(LegalDocumentSection::KEY) !== $category->id;
    }

    /**
     * Whether deleting the categories $deleted, $deletedFrom the one the person picked, would leave a document
     * with no type: its posts go to $targetId, else each to the next category it has. Ask before anything is
     * re-filed; what another person files there after that is holdsLate()'s to find.
     *
     * @param  list<int>  $deleted
     */
    public function deleteLeavesNone(Taxonomy $deletedFrom, array $deleted, ?int $targetId): bool
    {
        if (! $this->isKind($deletedFrom)) {
            return false;
        }
        $kinds = array_values(array_diff(
            $this->sections->categoriesOf(LegalDocumentSection::KEY),
            [$this->own->taxonomyIdOf(LegalDocumentSection::KEY)],
            $deleted,
        ));
        if ($targetId !== null && in_array($targetId, $kinds, true)) {
            return false;
        }

        $site = $this->site->id();
        $next = $targetId === null
            ? '(SELECT n.taxonomy_id FROM entry_taxonomies AS n WHERE n.site_id = et.site_id AND n.entry_id = et.entry_id AND n.position < ? AND n.taxonomy_id <> ALL (CAST(? AS bigint[])) ORDER BY n.position, n.id LIMIT 1)'
            : 'CAST(? AS bigint)';

        return DB::table('entry_taxonomies as et')
            ->where('et.site_id', $site)
            ->whereIntegerInRaw('et.taxonomy_id', $deleted)
            ->where('et.position', 0)
            ->whereRaw("COALESCE({$next}, 0) <> ALL (CAST(? AS bigint[]))", [
                ...($targetId === null ? [Entry::FACET_POSITION_BASE, self::pgArray($deleted)] : [$targetId]),
                self::pgArray($kinds),
            ])
            ->exists();
    }

    /**
     * Whether a document has one of the types $deleted as its main category once their posts were re-filed:
     * filed there by a save that committed meanwhile. Deleting the type would leave it with no main category
     * at all, whatever it ranks next (nothing moves that up any more) and whatever target was picked. Locks
     * the types' rows first, in id order, until the transaction ends, so no later save can add one.
     *
     * @param  list<int>  $deleted
     */
    public function holdsLate(Taxonomy $deletedFrom, array $deleted): bool
    {
        if (! $this->isKind($deletedFrom)) {
            return false;
        }
        Taxonomy::query()->whereKey($deleted)->orderBy('id')->lockForUpdate()->pluck('id');

        return DB::table('entry_taxonomies')
            ->where('site_id', $this->site->id())
            ->whereIntegerInRaw('taxonomy_id', $deleted)
            ->where('position', 0)
            ->exists();
    }

    /**
     * A Postgres array literal of ids: ints only, so nothing needs quoting.
     *
     * @param  list<int>  $ids
     */
    private static function pgArray(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
