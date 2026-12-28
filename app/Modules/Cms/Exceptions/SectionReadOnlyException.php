<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;

/**
 * A post write refused because the website's plan does not give the content section the post is in, or
 * would go into (SectionWrites): what is there is kept, read, taken offline and deleted, nothing is added
 * or changed. A refusal of the request like any other (403 when nothing catches it), carrying the sentence
 * a member reads, which names the section.
 */
final class SectionReadOnlyException extends AuthorizationException
{
    /** The sentence when $refused is this refusal; null for any other, which the screen words itself. */
    public static function said(AuthorizationException $refused): ?string
    {
        return $refused instanceof self ? $refused->getMessage() : null;
    }
}
