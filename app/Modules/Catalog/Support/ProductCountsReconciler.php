<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Modules\Shared\Contracts\CounterReconciler;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\DB;

/**
 * Recounts the website's product totals (ProductCounts) for `counters:reconcile`, with the predicate
 * the storefront shows a product by (published, not in the Trash, with a language). count() and
 * recount() are the same one statement: products has no index that leads with (site_id, id), so a
 * keyset walk by id would either scan the primary key across every website or sort this website's
 * rows once per chunk (EXPLAIN on 17/12: a walk of products_pkey filtered by site_id). One statement
 * reads the website's rows once, through products_site_id_status_index (site_id leads), and asks
 * product_translations only for the published ones.
 */
final readonly class ProductCountsReconciler implements CounterReconciler
{
    public function __construct(private CurrentSite $current) {}

    public function metrics(): array
    {
        return [ProductCounts::TOTAL, ProductCounts::PUBLIC];
    }

    public function count(int $chunk, int $subject = 0): array
    {
        [$sql, $bindings] = $this->recount($subject);
        $row = (array) DB::selectOne($sql, $bindings);

        return [ProductCounts::TOTAL => Cast::int($row['m0'] ?? 0), ProductCounts::PUBLIC => Cast::int($row['m1'] ?? 0)];
    }

    public function recount(int $subject = 0): array
    {
        return [
            'SELECT count(*) FILTER (WHERE kept) AS m0, count(*) FILTER (WHERE shown) AS m1
            FROM (SELECT p.deleted_at IS NULL AS kept,
                    CASE WHEN p.status = ? AND p.deleted_at IS NULL
                        THEN EXISTS (SELECT 1 FROM product_translations t WHERE t.site_id = p.site_id AND t.product_id = p.id)
                        ELSE false END AS shown
                FROM products p WHERE p.site_id = ?) AS c',
            [ProductCounts::PUBLISHED, $this->current->id()],
        ];
    }
}
