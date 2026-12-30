<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use DomainException;
use Throwable;

/**
 * A change to a site's categories refused for a BUSINESS reason the caller should explain in plain
 * words. Its own type so no broad `catch (RuntimeException)` swallows it. The message IS the reason
 * key, one of: taxonomy_invalid · vocabulary_invalid · name_invalid · slug_invalid · slug_taken ·
 * locale_invalid · template_invalid · parent_invalid · depth_exceeded · vocabulary_mismatch ·
 * target_invalid · has_children · has_items · section_bound · section_changed · workflow_governed ·
 * path_taken · has_scoped_members · limits_changed (more members are limited to what goes than the
 * person was told) · outside_category_limits (a member limited to some categories
 * reached outside them) · changes_member_limits (a move would change another member's limits) ·
 * section_read_only (the website's plan does not give the section: SectionWrites) ·
 * products_read_only (the plan takes no products, so their categories stay as they are) ·
 * description_invalid · seo_invalid · card_label_invalid · cover_invalid (not a picture of this site's library) ·
 * move_stale (an undo of a move after the tree changed since) · version_stale (a category's band
 * changed elsewhere since the screen read it) · documents_incomplete (published posts, in the Trash
 * too, would be in the «Văn bản» section without a document's facts, or documents without a type;
 * $count says how many) · documents_no_file (they would be in the document library without a file,
 * $count of them) · section_locked (a document type leaving «Văn bản», or another category
 * entering it) · document_kind_required (a delete would leave a document, a draft too, without a type).
 * A category's block slots add
 * slot_invalid · blocks_invalid · blocks_too_many (and locale_invalid), with the plain-language text
 * and the slot in the previous exception (LayoutBlocksRejectedException).
 */
final class TaxonomyChangeRejectedException extends DomainException
{
    /** @param  int  $count  how many posts the reason is about, for a text that says it; 0 when it is not told */
    public function __construct(public readonly string $reason, ?Throwable $previous = null, public readonly int $count = 0)
    {
        parent::__construct($reason, 0, $previous);
    }
}
