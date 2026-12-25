<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

/**
 * What TextAnswerReader made of one answer to an edit: each passage asked for is in exactly one of `edits`,
 * `unchanged` and `problems`; or none is, and `misshapen` says why the answer could not be read at all.
 */
final readonly class EditReading
{
    /**
     * @param  array<int, list<EditedPassage>>  $edits  by passage
     * @param  list<int>  $unchanged
     * @param  array<int, string>  $problems  by passage, in English for the repair call; never the text itself
     * @param  int  $words  the words of the texts in `edits`
     * @param  int  $dropped  texts for passages nobody asked for
     */
    public function __construct(
        public array $edits = [],
        public array $unchanged = [],
        public array $problems = [],
        public int $words = 0,
        public int $dropped = 0,
        public ?string $misshapen = null,
    ) {}
}
