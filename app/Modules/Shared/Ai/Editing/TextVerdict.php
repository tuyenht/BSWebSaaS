<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

/**
 * What the model found in a text: codes and numbers only, so no word of the text or of the model reaches a
 * screen through it. No score: how much a finding weighs is for code to say.
 */
final readonly class TextVerdict
{
    /**
     * @param  list<int>  $unanswered  the questions the text leaves open, by their place in the request (from 1)
     * @param  list<int>  $strays  the passages that serve none of the questions
     * @param  int|null  $callPassage  the passage the call to action stands in; null for none
     */
    public function __construct(public array $unanswered, public array $strays, public CallVerdict $call, public ?int $callPassage = null) {}
}
