<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Shared\Contracts\CounterReconciler;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Services\RowBytes;
use Illuminate\Support\Facades\DB;

/**
 * Recounts what the website's pages and posts take (EntryBytes) for `counters:reconcile`, with the
 * measure the writes are counted by. count() and recount() are the same one statement, for the reason
 * EntryCountsReconciler gives: none of the three tables has an index that walks one website's rows by
 * id. Each is read once, through an index that leads with site_id.
 */
final readonly class EntryBytesReconciler implements CounterReconciler
{
    public function __construct(private RowBytes $rows) {}

    public function metrics(): array
    {
        return [EntryBytes::METRIC];
    }

    public function count(int $chunk, int $subject = 0): array
    {
        [$sql, $bindings] = $this->recount($subject);

        return [EntryBytes::METRIC => Cast::int(DB::scalar($sql, $bindings))];
    }

    public function recount(int $subject = 0): array
    {
        [$sql, $bindings] = $this->rows->total(EntryBytes::PARTS);

        return ["SELECT {$sql} AS m0", $bindings];
    }
}
