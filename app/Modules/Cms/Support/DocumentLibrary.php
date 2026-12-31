<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\PlanWrites;

/**
 * The «Thư viện tài liệu» content section (content_sections key `documents`): each of its posts is one
 * file visitors download, with a name and a group (its main category). The one place that says which
 * section that is: a caller asks with the key of the section it already holds, so asking costs no query.
 *
 * An ordinary section otherwise: the plan opens, closes and hides it as it does any other
 * (PlanWrites::SECTIONS). The file is LegalDocumentFiles' (attachOne()); a post without one is never put
 * on the website (LegalDocumentPublication).
 */
final readonly class DocumentLibrary
{
    /** The section's content_sections key. */
    public const string KEY = 'documents';

    /** The plan feature that gives a website the section (OpenDocumentLibrary makes it, once). */
    public const string FEATURE = PlanWrites::SECTIONS[self::KEY];

    /** The column stateOfEntry() and stateOfCategory() are read into: whether the row belongs to the section. */
    public const string STATE = 'in_document_library';

    /** Whether posts of the section with this key are documents of the library; false or null: no section. */
    public static function is(string|false|null $sectionKey): bool
    {
        return $sectionKey === self::KEY;
    }

    /**
     * Whether a post is a document of the library, as one value read with the post's own row (STATE), so a
     * page that is none asks nothing more.
     *
     * @param  literal-string  $entry  the SQL naming the post's id, qualified by its table
     * @return array{0: literal-string, 1: list<int|string>} the select expression, named, and its bindings
     */
    public static function stateOfEntry(string $entry): array
    {
        $site = app(CurrentSite::class);
        if (! $site->hasId()) {
            return ['false as '.self::STATE, []];
        }
        [$held, $bindings] = LegalDocumentSection::held(self::KEY);

        return [
            "exists (select 1 from entry_taxonomies shelf where shelf.site_id = ? and shelf.entry_id = {$entry} and shelf.position = 0 and shelf.taxonomy_id = any ({$held})) as ".self::STATE,
            [$site->id(), ...$bindings],
        ];
    }

    /**
     * stateOfEntry() for a category's own row.
     *
     * @param  literal-string  $category  the SQL naming the category's id, qualified by its table
     * @return array{0: literal-string, 1: list<int|string>} the select expression, named, and its bindings
     */
    public static function stateOfCategory(string $category): array
    {
        if (! app(CurrentSite::class)->hasId()) {
            return ['false as '.self::STATE, []];
        }
        [$held, $bindings] = LegalDocumentSection::held(self::KEY);

        return ["{$category} = any ({$held}) as ".self::STATE, $bindings];
    }
}
