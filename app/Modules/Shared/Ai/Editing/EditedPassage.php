<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

use App\Modules\Shared\Ai\Content\PostFigure;

/** One text an edit gives back: for which passage, whether it stands instead of it or beside it, and what to read again. */
final readonly class EditedPassage
{
    /**
     * @param  string  $text  with the inline tags of the passage it stands for; without any when it is added
     * @param  list<PostFigure>  $toRead  the figures the request's texts do not hold
     */
    public function __construct(
        public int $number,
        public EditPlace $place,
        public PassageKind $kind,
        public string $text,
        public array $toRead = [],
    ) {}

    /** Its words as the AI word book counts them. */
    public function words(): int
    {
        return EditText::words($this->text);
    }
}
