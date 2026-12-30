<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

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

    /** Whether posts of the section with this key are documents of the library; false or null: no section. */
    public static function is(string|false|null $sectionKey): bool
    {
        return $sectionKey === self::KEY;
    }
}
