<?php

declare(strict_types=1);

namespace App\Modules\Import\Data;

use App\Modules\Import\Enums\ImportChannel;
use App\Modules\Import\Enums\ImportSource;
use DateTimeInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * One import call: how the items were read, through which channel, the old website's host name, the
 * items in the order they are to be written, and whether it is a trial (everything is tried, nothing is
 * kept). From `stopAt` on no further item is begun: the rest are answered as not reached, and the same
 * call sent again goes on, with pictures only while the report says so (`goesOn`). `connection` is the
 * ulid of the connection that sent the call, for the audit.
 *
 * @template-covariant TItem of ImportedEntry|ImportedRedirect|ImportedPicture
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
        public ?DateTimeInterface $stopAt = null,
        public ?string $connection = null,
    ) {
        if ($connection !== null && ! Str::isUlid($connection)) {
            throw new InvalidArgumentException('A connection is named by its ulid.');
        }
    }

    /** Whether the time for beginning an item is over. Asked between items, never inside a transaction. */
    public function timeIsUp(): bool
    {
        return $this->stopAt !== null && now() >= $this->stopAt;
    }
}
