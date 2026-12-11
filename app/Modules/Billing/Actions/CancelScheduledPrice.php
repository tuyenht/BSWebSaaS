<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Cancel an item's scheduled price before it starts («Huỷ lịch», billing-pricing-spec §2.2 b, §2.3).
 * A price already in force is never cancelled: what customers were charged stays true. The row is kept,
 * marked cancelled (the database stamps the time and refuses a row already in force too); the catalog
 * version moves on and the trail gets one line, in the same transaction.
 *
 * A scheduled price a subscription or a checkout holds (a renewal paid early) is not cancelled: the
 * database's held-price guard refuses it, and that refusal is said in plain words. The item's lock comes
 * first, as an opening checkout takes it (BillingLocks), so the two run one after the other: a checkout
 * opening meanwhile makes this wait, then refuse; once staff cancel that checkout, this passes.
 */
final readonly class CancelScheduledPrice
{
    public function __construct(private BillingAccess $access) {}

    /**
     * @throws AuthorizationException
     * @throws CatalogChangeRejected item_not_found · no_schedule · price_held_by_subscription · price_held_by_checkout
     */
    public function handle(User $actor, string $code): void
    {
        $this->access->authorize($actor);

        DB::transaction(function () use ($actor, $code): void {
            $item = Catalog::lockItem($code);
            $pending = Catalog::pendingPrice(Cast::int($item->id));
            if ($pending === null) {
                throw new CatalogChangeRejected('no_schedule', ['code' => $item->code]);
            }

            try {
                DB::table('billing_item_prices')->where('id', $pending->id)
                    ->update(['cancelled_at' => now(), 'cancelled_by' => Cast::int($actor->getKey())]);
            } catch (QueryException $e) {
                throw new CatalogChangeRejected(BillingRefusal::heldPrice($e) ?? throw $e, ['code' => $item->code]);
            }
            $version = CatalogSettings::bumpVersion();

            Catalog::audit($actor, 'billing.price.cancelled', [
                'item' => $item->code, 'price_vnd' => Cast::int($pending->price_vnd),
                'effective_from' => Cast::string($pending->effective_from), 'catalog_version' => $version,
            ]);
        });
    }
}
