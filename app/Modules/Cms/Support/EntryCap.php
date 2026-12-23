<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\TrialRules;
use Illuminate\Support\Facades\DB;

/**
 * How many pages and posts the current website may hold (`trial.entries_max`, TrialRules): the free
 * trial's 30, no cap on any other plan. Every row counts, its Trash included, as the media library
 * counts a file in the Trash until it is deleted for good: restoring one never passes the cap, and
 * deleting one for good frees its place. Asked by every writer of a new entry (the editor's first
 * save, DuplicateEntry), in the transaction that writes it; what a website already holds beyond the
 * cap (a paid plan that went back to the trial) is kept, it only takes no new one.
 */
final readonly class EntryCap
{
    public function __construct(private TrialRules $trial) {}

    /**
     * Why one more entry may not be written (the cap reached), or null when it fits. Takes the cap's lock
     * on a capped website (TrialRules::hasRoom()). $planned counts entries that would be written before
     * this one but are not in the database (an import tried out item by item).
     */
    public function refusal(int $planned = 0): ?string
    {
        $room = $this->trial->hasRoom(TrialRules::ENTRIES, fn (int $cap): int => $planned + $this->held($cap));

        return $room ? null : Cast::string(__('entries.err_cap_full', ['max' => $this->trial->entriesMax()]));
    }

    /** The rows that count against the cap, the Trash included, never counted past $cap. No lock: refusal() takes it first. */
    public function held(int $cap): int
    {
        return DB::query()->fromSub(Entry::withTrashed()->select('id')->limit($cap), 'held')->count();
    }
}
