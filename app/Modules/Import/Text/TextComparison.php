<?php

declare(strict_types=1);

namespace App\Modules\Import\Text;

/**
 * What TextComparer found. `tooLong`: a text has more blocks than are compared, so words were not looked
 * at (the facts still were). `more`: there are differences beyond those listed. `factsMissing` stand only
 * in the old text, `factsAdded` only in the new one.
 */
final readonly class TextComparison
{
    /**
     * @param  list<TextDifference>  $differences
     * @param  list<string>  $factsMissing
     * @param  list<string>  $factsAdded
     */
    public function __construct(
        public bool $same,
        public bool $tooLong,
        public int $oldWords,
        public int $newWords,
        public array $differences,
        public bool $more,
        public array $factsMissing,
        public array $factsAdded,
    ) {}
}
