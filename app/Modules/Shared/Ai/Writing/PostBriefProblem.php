<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/**
 * The first thing wrong with a brief: the field, why, and for a text or list over its limit the limit and
 * what was given, so the screen can say it in the reader's language. Holds none of the customer's words.
 */
final readonly class PostBriefProblem
{
    public function __construct(
        public string $field,
        public PostBriefFault $fault,
        public ?int $limit = null,
        public ?int $given = null,
    ) {}
}
