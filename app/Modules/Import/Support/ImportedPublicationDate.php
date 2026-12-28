<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

use App\Modules\Import\Models\ImportItem;
use App\Modules\Shared\Contracts\OriginalPublicationDate;
use App\Modules\Tenancy\Context\CurrentSite;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The original date as import_items keeps it (source_published_at, one row per language): the earliest
 * of the entry's rows, read with one aggregate query. Holds no state.
 */
final readonly class ImportedPublicationDate implements OriginalPublicationDate
{
    public function __construct(private CurrentSite $site) {}

    #[\Override]
    public function of(int $entryId): ?DateTimeImmutable
    {
        $earliest = ImportItem::query()->where('site_id', $this->site->id())->where('entry_id', $entryId)->min('source_published_at');

        // in UTC: a model writes a date without its offset
        return is_string($earliest) ? (new DateTimeImmutable($earliest))->setTimezone(new DateTimeZone('UTC')) : null;
    }
}
