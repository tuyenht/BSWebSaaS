<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

use RuntimeException;

/** A PostWriter wrote nothing: the reason, and for a refused brief what is wrong with it. Carries no text of the post. */
final class PostWriterException extends RuntimeException
{
    public function __construct(public readonly PostWriterFailure $failure, public readonly ?PostBriefProblem $problem = null)
    {
        parent::__construct('The post writer wrote nothing: '.$failure->value.($problem === null ? '' : ' ('.$problem->field.' '.$problem->fault->value.($problem->row === null ? '' : ', row '.($problem->row + 1)).')'));
    }
}
