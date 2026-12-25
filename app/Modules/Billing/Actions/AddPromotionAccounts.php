<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\Promotions;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Put customers on the list of a promotion that is for a list of customers, while it is a draft or once it
 * is approved. All or none: one customer unknown (or removed) and nobody is added. One already on the list
 * stays as it is. One approved with neither a number of uses nor a budget takes nobody more: its list is the
 * only limit it was approved with. A change of the list is a change of the promotion (Promotions::listChanged()).
 */
final readonly class AddPromotionAccounts
{
    /** At most this many customers in one call. */
    public const int MAX = 200;

    public function __construct(private BillingAccess $access, private SupportSession $support) {}

    /**
     * @param  list<string>  $customers  the customers' ulids
     * @return int how many were added
     *
     * @throws AuthorizationException
     * @throws PromotionRefused customers_invalid · not_found · for_everyone · list_fixed · list_is_the_limit · customer_not_found
     */
    public function handle(User $actor, string $ulid, array $customers): int
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $customers = array_values(array_unique($customers));
        if ($customers === [] || count($customers) > self::MAX) {
            throw new PromotionRefused(PromotionRefused::CUSTOMERS_INVALID);
        }

        return DB::transaction(function () use ($actor, $ulid, $customers): int {
            $promotion = Promotions::lock($ulid);
            if (! in_array($promotion->status, [Promotion::DRAFT, Promotion::APPROVED], true)) {
                throw new PromotionRefused(PromotionRefused::LIST_FIXED);
            }
            if ($promotion->audience !== Promotion::ACCOUNTS) {
                throw new PromotionRefused(PromotionRefused::FOR_EVERYONE);
            }
            if ($promotion->status === Promotion::APPROVED && $promotion->max_uses === null && $promotion->budget_vnd === null) {
                throw new PromotionRefused(PromotionRefused::LIST_IS_THE_LIMIT);
            }
            $found = DB::table('tenants')->whereIn('ulid', $customers)->whereNull('deleted_at')->orderBy('id')->pluck('ulid', 'id')->all();
            if (count($found) !== count($customers)) {
                throw new PromotionRefused(PromotionRefused::CUSTOMER_NOT_FOUND);
            }
            $listed = DB::table('billing_promotion_accounts')->where('promotion_id', $promotion->id)
                ->whereIn('tenant_id', array_keys($found))->pluck('tenant_id', 'tenant_id')->all();
            $new = array_diff_key($found, $listed);
            if ($new === []) {
                return 0;
            }
            DB::table('billing_promotion_accounts')->insert(array_map(static fn (int $tenantId): array => [
                'promotion_id' => $promotion->id, 'tenant_id' => $tenantId, 'added_by' => Promotions::id($actor),
            ], array_keys($new)));
            Promotions::listChanged($promotion->id);
            Catalog::audit($actor, 'billing.promotion.accounts_added', [
                'promotion' => $promotion->ulid, 'name' => $promotion->name, 'customers' => array_values($new),
            ]);

            return count($new);
        });
    }
}
