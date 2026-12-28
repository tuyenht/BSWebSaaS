<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Contracts\OriginalPublicationDate;
use DateTimeInterface;

/**
 * The publication date an entry carries when a person puts it live (a scheduled publish keeps its slot
 * and does not ask):
 *  - a date already in the past is kept: a post taken down and put back up keeps its date;
 *  - a date still to come becomes now: a post put up early must not show a date to come, stay out of
 *    search until then, or sit on top of the lists;
 *  - with no date, an entry brought from an old website takes the date it was first published there,
 *    when that is in the past; any other takes now.
 */
final readonly class PublicationDate
{
    public function __construct(private OriginalPublicationDate $original) {}

    /** The old website is asked only for an entry with no date, so one that has its own costs no query. */
    public function whenPutLive(Entry $entry): DateTimeInterface
    {
        $date = $entry->published_at ?? $this->original->of($entry->id);

        return $date !== null && $date <= now() ? $date : now();
    }
}
