<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Actions\ApproveEntryForLater;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Why a scheduled publication did not happen, for the entries that are still where the scheduler left
 * them: read from the newest status line of each (EntryStatusAudit), so any later change of status ends
 * it. One query for all the entries asked about. The audit trail is best-effort and only its last
 * DAYS are read (the table is partitioned by month): an older hold says nothing.
 */
final class HeldSchedules
{
    private const int DAYS = 60;

    /** The reason of a post sent back to a draft at its flow's start, whatever held it there. */
    public const string WHY_DRAFT = 'draft';

    /**
     * @param  list<Entry>  $entries  of the current website
     * @return array<int, array{why: string, slot: CarbonImmutable, status: string, path: ?string, errors: int}> by entry id
     */
    public function for(array $entries): array
    {
        $statuses = [];
        foreach ($entries as $entry) {
            if (! $entry->trashed() && in_array($entry->status, [EntryStatus::Draft->value, EntryStatus::Pending->value], true)) {
                $statuses[$entry->id] = $entry->status;
            }
        }
        if ($statuses === []) {
            return [];
        }

        $newest = AuditLog::query()
            ->distinct('auditable_id')
            ->where('site_id', app(CurrentSite::class)->id())
            ->where('action', EntryStatusAudit::ACTION)
            ->where('auditable_type', Entry::class)
            ->whereIn('auditable_id', array_keys($statuses))
            ->where('created_at', '>=', now()->subDays(self::DAYS))
            ->orderBy('auditable_id')
            ->orderByDesc('id')
            ->get(['auditable_id', 'meta', 'created_at']);

        $held = [];
        foreach ($newest as $line) {
            $raw = $line->getAttribute('auditable_id');
            $id = is_numeric($raw) ? (int) $raw : 0;
            $meta = (array) $line->getAttribute('meta');
            $why = $meta['held'] ?? null;
            if (! is_string($why) || ($meta['to'] ?? null) !== ($statuses[$id] ?? null)) {
                continue;
            }
            // as its notice words it: at the flow's start these three all end as a draft to send again
            if ($statuses[$id] === EntryStatus::Draft->value
                && in_array($why, [ApproveEntryForLater::HELD_APPROVER, ApproveEntryForLater::HELD_RIGHT, ApproveEntryForLater::HELD_FLOW], true)) {
                $why = self::WHY_DRAFT;
            }
            $slot = $meta['slot'] ?? null;
            $written = $line->getAttribute('created_at');
            if (! is_string($slot) && ! $written instanceof DateTimeInterface) {
                continue;
            }
            $held[$id] = [
                'why' => $why,
                'slot' => CarbonImmutable::parse(is_string($slot) ? $slot : $written),
                'status' => $statuses[$id],
                'path' => $this->address($meta),
                'errors' => is_numeric($meta['errors'] ?? null) ? (int) $meta['errors'] : 0,
            ];
        }

        return $held;
    }

    /**
     * The taken address as visitors see it (a language other than the default carries its /{locale}).
     *
     * @param  array<array-key, mixed>  $meta
     */
    private function address(array $meta): ?string
    {
        if (! is_string($meta['path'] ?? null)) {
            return null;
        }
        $locale = is_string($meta['locale'] ?? null) ? $meta['locale'] : app(SiteLocale::class)->default();

        return app(PathBuilder::class)->publicUrl($meta['path'], $locale);
    }
}
