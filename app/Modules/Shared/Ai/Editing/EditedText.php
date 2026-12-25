<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

/**
 * What came of an edit: the texts to use, the passages found good as they are, and those left alone because no
 * text the model gave for them could be taken. Only the texts that are used cost anything.
 */
final readonly class EditedText
{
    /**
     * @param  list<EditedPassage>  $edits  in the order of the passages
     * @param  list<int>  $unchanged
     * @param  list<int>  $left
     */
    public function __construct(public array $edits, public array $unchanged = [], public array $left = []) {}
}
