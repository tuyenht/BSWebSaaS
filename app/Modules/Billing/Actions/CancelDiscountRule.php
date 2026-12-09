<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Cancel a discount step's schedule before it starts (billing_discount_rules, billing-pricing-spec
 * §13.4 item 4). A step already in force is never cancelled (schedule a new one instead); the row is
 * kept, marked cancelled. The catalog version moves on and the trail gets one line.
 */
final readonly class CancelDiscountRule
{
    public function __construct(private BillingAccess $access) {}

    /**
     * @throws AuthorizationException
     * @throws CatalogChangeRejected unknown_group · no_schedule
     */
    public function handle(User $actor, string $group, string $basis, int $minValue): void
    {
        $this->access->authorize($actor);

        DB::transaction(function () use ($actor, $group, $basis, $minValue): void {
            $groupKey = DB::table('billing_discount_groups')->where('key', $group)->lockForUpdate()->value('key');
            if ($groupKey === null) {
                throw new CatalogChangeRejected('unknown_group', ['group' => $group]);
            }
            $pending = DB::table('billing_discount_rules')->where('group_key', $groupKey)->where('basis', $basis)
                ->where('min_value', $minValue)->whereNull('cancelled_at')->whereRaw('effective_from > clock_timestamp()')->first();
            if ($pending === null) {
                throw new CatalogChangeRejected('no_schedule', ['group' => $groupKey]);
            }

            DB::table('billing_discount_rules')->where('id', $pending->id)
                ->update(['cancelled_at' => now(), 'cancelled_by' => Cast::int($actor->getKey())]);
            $version = CatalogSettings::bumpVersion();

            Catalog::audit($actor, 'billing.discount.cancelled', [
                'group' => $groupKey, 'basis' => $basis, 'min_value' => $minValue, 'discount_bp' => Cast::int($pending->discount_bp),
                'effective_from' => Cast::string($pending->effective_from), 'catalog_version' => $version,
            ]);
        });
    }
}
