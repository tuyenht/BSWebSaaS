<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Registry\FeatureRegistry;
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
    public function __construct(private TrialRules $trial, private PageCap $pages) {}

    /**
     * Why one more entry of $type (a page: of kind $kind) may not be written (the cap reached, or for a page the
     * plan's number of pages, PageCap), or null when it fits. Takes the cap's lock on a capped website
     * (TrialRules::hasRoom()), and for a page on one whose plan has a number of pages. $planned counts entries
     * that would be written before this one but are not in the database (an import tried out item by item),
     * $plannedPages the pages of no kind among them.
     */
    public function refusal(string $type, ?PageKind $kind = null, int $planned = 0, int $plannedPages = 0): ?string
    {
        $room = $this->trial->hasRoom(TrialRules::ENTRIES, fn (int $cap): int => $planned + $this->held($cap));

        if (! $room) {
            return Cast::string(__('entries.err_cap_full', ['max' => $this->trial->entriesMax()]));
        }

        return $type === 'page' ? $this->pages->refusal($kind, planned: $plannedPages) : null;
    }

    /** How many more pages and posts fit under the cap; null when there is none. Takes no lock, so no write goes by it. */
    public function left(): ?int
    {
        $cap = $this->trial->entriesMax();

        return $cap >= FeatureRegistry::LIMIT_MAX ? null : max(0, $cap - $this->held($cap));
    }

    /** The rows that count against the cap, the Trash included, never counted past $cap. No lock: refusal() takes it first. */
    public function held(int $cap): int
    {
        return DB::query()->fromSub(Entry::withTrashed()->select('id')->limit($cap), 'held')->count();
    }
}
