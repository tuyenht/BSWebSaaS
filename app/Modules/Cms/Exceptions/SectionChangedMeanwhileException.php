<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use Illuminate\Database\DeadlockException;

/**
 * Where the post's main category stands is no longer what this request read: a category was moved, or
 * lifted as the one above it was deleted, while the write waited. The post is in another section now, so it was judged by the wrong rules, or ($placeOnly) in the same one
 * under another category, so its address would be the old one. Nothing is wrong with the post, and the same write
 * reads the new place when it is tried again. So it counts as a lock conflict (ConcurrencyError): a run over many
 * posts hands it on instead of counting a failed post, and a sweep leaves the website for its next run.
 */
final class SectionChangedMeanwhileException extends DeadlockException
{
    /** @param  bool  $placeOnly  the section, and with it the approval flow, is the one the request read */
    public function __construct(public readonly bool $placeOnly = false)
    {
        parent::__construct(($placeOnly ? "The place of the post's category" : 'The section of the post').' changed while this write waited: try again.');
    }
}
