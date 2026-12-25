<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use DomainException;

/**
 * The facts or the files of an official document refused for a BUSINESS reason the caller explains in plain words.
 * The message IS the reason key, one of: off (the website's plan does not include the «Văn bản» section:
 * `sections.legal_documents` is off; what is stored stays) · not_in_section (the post is not filed
 * under the «Văn bản» section, or is not a post) · issued_in_future (the day issued is after today in the
 * website's time zone) · and, for its files (LegalDocumentFiles): too_many_files · file_twice (one file
 * named two times) · file_missing (no file of the website, or one in the Trash) · file_type (not PDF,
 * JPEG, PNG or WebP) · file_size (over 10 MB). A screen says a file reason with the text
 * `legal_documents.<reason>`.
 */
final class LegalDocumentRejectedException extends DomainException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
