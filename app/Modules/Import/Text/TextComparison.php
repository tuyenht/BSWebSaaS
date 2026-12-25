<?php

declare(strict_types=1);

namespace App\Modules\Import\Text;

use App\Modules\Import\Support\OldHtmlLimit;

/**
 * What TextComparer found. `notRead`: one of the texts passes a limit of OldHtml, so nothing is known: the
 * texts are neither the same nor different, and every other value is empty. `tooLong`: a text has more
 * blocks than are compared, so words were not looked at (the facts still were). `more`: there are
 * differences beyond those listed. `factsMissing` stand only in the old text, `factsAdded` only in the new
 * one; `moreFacts`: one of the two lists is cut.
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
        public bool $moreFacts,
        public ?OldHtmlLimit $notRead = null,
    ) {}

    public static function notRead(OldHtmlLimit $limit): self
    {
        return new self(false, false, 0, 0, [], false, [], [], false, $limit);
    }
}
