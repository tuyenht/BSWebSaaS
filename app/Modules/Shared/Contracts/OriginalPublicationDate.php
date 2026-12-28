<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use DateTimeImmutable;

/**
 * When an entry was first published on the website it came from — what it shows as its publication
 * date the first time it goes live here. Lives in Shared\Contracts so Cms stamps that date without
 * depending on Import, which keeps the old website's facts and implements it (acyclic boundary).
 */
interface OriginalPublicationDate
{
    /**
     * The earliest original date of the entry of the current site, over all its languages; null when it
     * was not imported or the old website gave no date. It may lie in the future: the caller judges it.
     */
    public function of(int $entryId): ?DateTimeImmutable;
}
