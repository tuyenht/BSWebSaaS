<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Modules\Shared\Contracts\CounterReconciler;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\DB;

/**
 * Recounts the website's product totals (ProductCounts) for `counters:reconcile`: count() walks the
 * website's products by id over the (site_id, id) index, $chunk at a time, with no lock; recount()
 * is the same totals as one statement, for the correction of a drifted website.
 */
final readonly class ProductCountsReconciler implements CounterReconciler
{
    private const string COLUMNS = 'count(*) FILTER (WHERE deleted_at IS NULL) AS m0, count(*) FILTER (WHERE deleted_at IS NULL AND status = ?) AS m1';

    public function __construct(private CurrentSite $current) {}

    public function metrics(): array
    {
        return [ProductCounts::TOTAL, ProductCounts::PUBLIC];
    }

    public function count(int $chunk, int $subject = 0): array
    {
        $site = $this->current->id();
        $chunk = max(1, $chunk);
        $total = 0;
        $public = 0;
        $after = 0;

        do {
            $row = (array) DB::selectOne(
                'SELECT count(*) AS n, '.self::COLUMNS.', max(id) AS last
                FROM (SELECT id, status, deleted_at FROM products WHERE site_id = ? AND id > ? ORDER BY id LIMIT ?) AS c',
                [ProductCounts::PUBLISHED, $site, $after, $chunk],
            );
            $read = Cast::int($row['n'] ?? 0);
            $total += Cast::int($row['m0'] ?? 0);
            $public += Cast::int($row['m1'] ?? 0);
            $after = Cast::int($row['last'] ?? $after, $after);
        } while ($read === $chunk);

        return [ProductCounts::TOTAL => $total, ProductCounts::PUBLIC => $public];
    }

    public function recount(int $subject = 0): array
    {
        return ['SELECT '.self::COLUMNS.' FROM products WHERE site_id = ?', [ProductCounts::PUBLISHED, $this->current->id()]];
    }
}
