<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Admin\Support\EditedWhen;
use App\Modules\Admin\Support\SectionWords;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\HeldSchedules;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Support\Facades\Lang;

/**
 * The sentence a list row shows, where its date stands, for a scheduled publication that did not
 * happen: when it was due, why, and what to do. A draft of a list with no approval flow is to be
 * scheduled again; every other one is to be approved again.
 */
final class HeldLine
{
    /**
     * @param  list<Entry>  $entries  the rows of the page
     * @return array<string, string> by entry ulid
     */
    public static function forRows(array $entries, ?string $section, bool $governed): array
    {
        $held = app(HeldSchedules::class)->for($entries);
        $time = app(SiteTime::class);
        $lines = [];
        foreach ($entries as $entry) {
            $hold = $held[$entry->id] ?? null;
            if ($hold === null || ! Lang::has('entries.list.held_why_'.$hold['why'])) {
                continue; // nothing held it, or for a reason this list has no words for
            }
            $slot = $time->forDisplay($hold['slot']);
            $key = ! $governed && $hold['status'] === EntryStatus::Draft->value ? 'entries.list.held_line_draft' : 'entries.list.held_line';
            $lines[$entry->ulid] = SectionWords::text($section, $key, [
                'time' => $slot === null ? '' : EditedWhen::full($slot),
                'why' => SectionWords::text($section, 'entries.list.held_why_'.$hold['why'], ['path' => (string) $hold['path'], 'n' => $hold['errors']]),
            ]);
        }

        return $lines;
    }
}
