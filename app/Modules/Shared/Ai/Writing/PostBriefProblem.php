<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/**
 * The first thing wrong with a brief: the field, why, and for a text, list or number outside its limits the
 * limit it broke (the least when less was given, else the most) and what was given; for an outline, the row
 * ($row, from 0). So the screen can say it in the reader's language. Holds none of the customer's words.
 */
final readonly class PostBriefProblem
{
    public function __construct(
        public string $field,
        public PostBriefFault $fault,
        public ?int $limit = null,
        public ?int $given = null,
        public ?int $row = null,
    ) {}
}
