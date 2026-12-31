<?php

declare(strict_types=1);

namespace App\Modules\Cms\Exceptions;

use Illuminate\Database\DeadlockException;

/**
 * The section of a post's main category is no longer the one this request judged the post by: a change of the
 * sections was done while the write waited for it. Nothing is wrong with the post, and the same write judges the
 * new section when it is tried again. So it counts as a lock conflict (ConcurrencyError): a run over many posts
 * hands it on instead of counting a failed post, and a sweep leaves the website for its next run.
 */
final class SectionChangedMeanwhileException extends DeadlockException
{
    public function __construct()
    {
        parent::__construct('The section of the post changed while this write waited: try again.');
    }
}
