<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/**
 * One thing a check found: which, in which passage (its number in the list checked, from 0; null for the text
 * as a whole), and the numbers of the sentence the screen makes of it.
 */
final readonly class CheckFinding
{
    /** @param  array<string, int|float>  $numbers */
    public function __construct(public CheckCode $code, public ?int $passage = null, public array $numbers = []) {}
}
