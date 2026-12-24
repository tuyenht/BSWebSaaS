<?php

declare(strict_types=1);

namespace App\Modules\Import\Data;

use App\Modules\Import\Enums\ImportChannel;
use App\Modules\Import\Enums\ImportSource;

/**
 * One import call: how the items were read, through which channel, the old website's host name, the
 * items in the order they are to be written, and whether it is a trial (everything is tried, nothing is
 * kept).
 *
 * @template-covariant TItem of ImportedEntry|ImportedRedirect
 */
final readonly class ImportBatch
{
    /** @param  list<TItem>  $items */
    public function __construct(
        public ImportSource $source,
        public ImportChannel $channel,
        public string $sourceHost,
        public array $items,
        public bool $trial = false,
    ) {}
}
