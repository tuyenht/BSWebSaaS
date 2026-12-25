<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/**
 * What a call made of a text: the text with every change that could be made, and the changes that could not,
 * each by its number in the call (from 0), its place and why.
 *
 * @template-covariant TContent of string|array<array-key, mixed>
 */
final readonly class PassageResult
{
    /**
     * @param  TContent  $content
     * @param  list<array{change: int, place: string|null, why: PassageRefusal}>  $refused
     * @param  array<array-key, string>  $places  where each passage read before now stands: old place => new place
     * @param  list<string>  $added  the places of the passages put in by an insertion
     */
    public function __construct(
        public string|array $content,
        public array $refused = [],
        public array $places = [],
        public array $added = [],
    ) {}
}
