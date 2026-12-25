<?php

declare(strict_types=1);

namespace App\Modules\Import\Data;

use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Enums\ImportProblem;

/**
 * What an import did with one item: its place in the batch (from 1), its address on the old website as
 * the caller gave it, the outcome, and why it was not written: `problem` the sentence the person reads,
 * `code` the same for a program (both null for an item written, both given for every other). `itemUlid`
 * names the kept record of the item, `entryUlid` the page or post it is here, `mediaUlid` the library file
 * a picture is here; null when there is none (a trial keeps nothing it made) or the member may not see it.
 */
final readonly class ImportItemResult
{
    public function __construct(
        public int $position,
        public string $source,
        public ImportOutcome $outcome,
        public ?string $problem = null,
        public ?string $itemUlid = null,
        public ?string $entryUlid = null,
        public ?ImportProblem $code = null,
        public ?string $mediaUlid = null,
    ) {}

    /** The same result once the trial that gave it was undone: a page, post or record it made is gone. */
    public function undone(): self
    {
        return $this->outcome === ImportOutcome::Skipped
            ? $this
            : new self($this->position, $this->source, $this->outcome, $this->problem, code: $this->code);
    }
}
