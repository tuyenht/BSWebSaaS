<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Shared\Contracts\CounterReconciler;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\DB;

/**
 * Recounts the website's page and post totals (EntryCounts) for `counters:reconcile`: count() walks
 * the website's entries by id over the (site_id, id) index, $chunk at a time, with no lock;
 * recount() is the same totals as one statement, for the correction of a drifted website.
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
        $site = $this->current->id();
        $chunk = max(1, $chunk);
        $totals = array_fill_keys($this->metrics(), 0);
        $after = 0;

        do {
            $row = (array) DB::selectOne(
                'SELECT count(*) AS n, '.$this->columns().', max(id) AS last
                FROM (SELECT id, type, status, deleted_at FROM entries WHERE site_id = ? AND id > ? ORDER BY id LIMIT ?) AS c',
                [EntryStatus::Published->value, EntryStatus::Published->value, $site, $after, $chunk],
            );
            $read = Cast::int($row['n'] ?? 0);
            foreach ($this->metrics() as $i => $metric) {
                $totals[$metric] += Cast::int($row["m{$i}"] ?? 0);
            }
            $after = Cast::int($row['last'] ?? $after, $after);
        } while ($read === $chunk);

        return $totals;
    }

    public function recount(int $subject = 0): array
    {
        return [
            'SELECT '.$this->columns().' FROM entries WHERE site_id = ?',
            [EntryStatus::Published->value, EntryStatus::Published->value, $this->current->id()],
        ];
    }

    /** The four totals as columns m0…m3 in metrics() order (two bindings: the public status, twice). */
    private function columns(): string
    {
        return "count(*) FILTER (WHERE type = 'page' AND deleted_at IS NULL) AS m0,
            count(*) FILTER (WHERE type = 'page' AND deleted_at IS NULL AND status = ?) AS m1,
            count(*) FILTER (WHERE type = 'post' AND deleted_at IS NULL) AS m2,
            count(*) FILTER (WHERE type = 'post' AND deleted_at IS NULL AND status = ?) AS m3";
    }
}
