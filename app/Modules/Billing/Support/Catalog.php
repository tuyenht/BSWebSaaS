<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Reads shared by the catalog's Actions (billing-pricing-spec §2.2 b): an item by its code, the price in
 * force (the newest row not cancelled with effective_from ≤ now) and the schedule (the one future row
 * not cancelled). Small, indexed lookups: UNIQUE code, (item_id, effective_from DESC, id DESC).
 */
final class Catalog
{
    /**
     * The item with $code, its row locked until the caller's transaction ends: every writer of an item
     * or of what hangs from it (prices, texts, components) locks it first, so two staff never interleave.
     *
     * @throws CatalogChangeRejected item_not_found
     */
    public static function lockItem(string $code): stdClass
    {
        $item = DB::table('billing_items')->where('code', $code)->lockForUpdate()->first();
        if (! $item instanceof stdClass) {
            throw new CatalogChangeRejected('item_not_found', ['code' => $code]);
        }

        return $item;
    }

    public static function priceInForce(int $itemId): ?stdClass
    {
        $row = DB::table('billing_item_prices')->where('item_id', $itemId)->whereNull('cancelled_at')
            ->whereRaw('effective_from <= now()')
            ->orderByDesc('effective_from')->orderByDesc('id')->first();

        return $row instanceof stdClass ? $row : null;
    }

    public static function pendingPrice(int $itemId): ?stdClass
    {
        $row = DB::table('billing_item_prices')->where('item_id', $itemId)->whereNull('cancelled_at')
            ->whereRaw('effective_from > now()')
            ->orderBy('effective_from')->first();

        return $row instanceof stdClass ? $row : null;
    }

    /** Customers on the item now («Khách đang dùng», billing_item_counters). */
    public static function activeCount(int $itemId): int
    {
        return Cast::int(DB::table('billing_item_counters')->where('item_id', $itemId)->value('active_count'));
    }

    /**
     * Whether anyone is on the item now, for the notice rule: its counter, and for a plan also a live
     * website of a live customer on it (one indexed EXISTS). The counter is corrected only nightly
     * (billing:reconcile-counters) until the plan changes write it, and a price rise must never skip
     * its notice because a customer joined since.
     */
    public static function hasCustomers(stdClass $item): bool
    {
        if (self::activeCount(Cast::int($item->id)) > 0) {
            return true;
        }

        return $item->kind === 'plan' && DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->where('t.plan_id', $item->plan_id)->whereNull('t.deleted_at')->whereNull('s.deleted_at')->exists();
    }

    /**
     * One line of the trail, in the caller's transaction: a catalog write without its line is rolled back.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function audit(User $actor, string $action, array $meta): void
    {
        Audit::recordOrFail($action, [
            'site_id' => null,
            'actor_id' => Cast::int($actor->getKey()),
            'actor_label' => $actor->email,
            'meta' => $meta,
        ]);
    }
}
