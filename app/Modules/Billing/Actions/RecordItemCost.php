<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Record what an item costs the platform from a date on (billing_item_costs, append-only; billing-pricing-
 * spec §2.2 b, §4, §12.2): integer VND, before tax, per month for a monthly item, per purchase for a
 * one-off. It is the price floor's input (PriceFloor). A cost is never edited or cancelled: a new row
 * from a later date replaces it. A date in the past would change the floor of prices already saved, so
 * it is refused (a minute of slack for the time the form took). "Now" is the database's clock read after
 * the item's lock (clock_timestamp(), Catalog::now) and stored to the microsecond, like a price's. A cost
 * moves a custom plan's floor and margin, so it raises the catalog version (the last row it locks).
 */
final readonly class RecordItemCost
{
    public const int MAX_COST = 1_000_000_000_000;

    private const int SLACK_SECONDS = 60;

    public function __construct(private BillingAccess $access) {}

    /**
     * @throws AuthorizationException
     * @throws CatalogChangeRejected item_not_found · composition_plan · invalid · past · cost_exists
     */
    public function handle(User $actor, string $code, int $costVnd, ?DateTimeInterface $from = null): void
    {
        $this->access->authorize($actor);

        if ($costVnd < 0 || $costVnd > self::MAX_COST) {
            throw new CatalogChangeRejected('invalid', ['field' => 'cost_vnd']);
        }
        DB::transaction(function () use ($actor, $code, $costVnd, $from): void {
            $item = Catalog::lockItem($code);
            // the custom plan costs what its features cost: it has no cost of its own
            if ((bool) $item->is_composition) {
                throw new CatalogChangeRejected('composition_plan', ['code' => $item->code]);
            }
            $itemId = Cast::int($item->id);
            $now = Catalog::now();
            $at = $from === null ? $now : CarbonImmutable::instance($from)->utc();
            if ($at->lt($now->subSeconds(self::SLACK_SECONDS))) {
                throw new CatalogChangeRejected('past');
            }
            $at = $at->max($now);
            if (DB::table('billing_item_costs')->where('item_id', $itemId)->where('effective_from', Catalog::at($at))->exists()) {
                throw new CatalogChangeRejected('cost_exists');
            }

            DB::table('billing_item_costs')->insert([
                'item_id' => $itemId, 'effective_from' => Catalog::at($at), 'cost_vnd' => $costVnd, 'created_by' => Cast::int($actor->getKey()),
            ]);

            Catalog::audit($actor, 'billing.cost.recorded', [
                'item' => $item->code, 'cost_vnd' => $costVnd, 'effective_from' => Catalog::at($at),
            ]);
            CatalogSettings::bumpVersion();
        });
    }
}
