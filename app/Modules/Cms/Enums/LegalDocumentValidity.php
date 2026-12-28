<?php

declare(strict_types=1);

namespace App\Modules\Cms\Enums;

/**
 * Whether an official document is still in force («Tình trạng»): the legal_document_details_validity_check
 * set. Chosen by hand, never worked out from a date: a repealed document has no end date set in advance.
 * A document no longer in force is still listed, marked as such. «Not yet in force» is not one of these:
 * it is read from the day the document takes effect (LegalDocumentDetail::notYetInForce()).
 */
enum LegalDocumentValidity: string
{
    case InForce = 'in_force';
    /** Some of its articles are no longer in force; the rest is. */
    case Partial = 'partial';
    case Expired = 'expired';
}
