<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Shared\Contracts\CounterReconciler;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\DB;

/**
 * Recounts the website's page and post totals (EntryCounts) for `counters:reconcile`, with the
 * predicate the storefront shows an entry by (published, not in the Trash, a language published).
 * count() and recount() are the same one statement: entries has no index that leads with
 * (site_id, id), so a keyset walk by id would either scan the primary key across every website or
 * sort this website's rows once per chunk (EXPLAIN on 17/12: a walk of entries_pkey filtered by
 * site_id). One statement reads the website's rows once, through an index that leads with site_id
 * (entries_site_id_type_status_index, entries_site_id_parent_id_index), and asks entry_translations
 * (entry_translations_entry_id_locale_unique) only for the published ones.
 */
final readonly class EntryCountsReconciler implements CounterReconciler
{
    public function __construct(private CurrentSite $current) {}

    public function metrics(): array
    {
        return [EntryCounts::PAGES, EntryCounts::PAGES_PUBLIC, EntryCounts::POSTS, EntryCounts::POSTS_PUBLIC];
    }

    public function count(int $chunk, int $subject = 0): array
    {
        [$sql, $bindings] = $this->recount($subject);
        $row = (array) DB::selectOne($sql, $bindings);
        $totals = [];
        foreach ($this->metrics() as $i => $metric) {
            $totals[$metric] = Cast::int($row["m{$i}"] ?? 0);
        }

        return $totals;
    }

    public function recount(int $subject = 0): array
    {
        return [
            "SELECT count(*) FILTER (WHERE type = 'page' AND kept) AS m0, count(*) FILTER (WHERE type = 'page' AND shown) AS m1,
                count(*) FILTER (WHERE type = 'post' AND kept) AS m2, count(*) FILTER (WHERE type = 'post' AND shown) AS m3
            FROM (SELECT e.type, e.deleted_at IS NULL AS kept,
                    CASE WHEN e.status = ? AND e.deleted_at IS NULL
                        THEN EXISTS (SELECT 1 FROM entry_translations t WHERE t.site_id = e.site_id AND t.entry_id = e.id AND t.status = ?)
                        ELSE false END AS shown
                FROM entries e WHERE e.site_id = ?) AS c",
            [EntryStatus::Published->value, EntryStatus::Published->value, $this->current->id()],
        ];
    }
}
