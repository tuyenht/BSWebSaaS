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
 * Take a customer off a promotion's list, while it is a draft or once it is approved. A customer who has
 * used it stays on the list, unless every use of theirs was released (its order was cancelled). A removed
 * customer can be taken off too. A change of the list is a change of the promotion (Promotions::listChanged()).
 */
final readonly class RemovePromotionAccount
{
    public function __construct(private BillingAccess $access, private SupportSession $support) {}

    /**
     * @param  string  $customer  the customer's ulid
     * @return bool false: they were not on the list, nothing changed
     *
     * @throws AuthorizationException
     * @throws PromotionRefused not_found · list_fixed · customer_has_used
     */
    public function handle(User $actor, string $ulid, string $customer): bool
    {
        $this->support->forbid();
        $this->access->authorize($actor);

        return DB::transaction(function () use ($actor, $ulid, $customer): bool {
            $promotion = Promotions::lock($ulid);
            if (! in_array($promotion->status, [Promotion::DRAFT, Promotion::APPROVED], true)) {
                throw new PromotionRefused(PromotionRefused::LIST_FIXED);
            }
            $tenantId = DB::table('tenants')->where('ulid', $customer)->value('id');
            $row = DB::table('billing_promotion_accounts')->where('promotion_id', $promotion->id)->where('tenant_id', $tenantId);
            if ($tenantId === null || ! $row->exists()) {
                return false;
            }
            $used = DB::scalar(<<<'SQL'
                select exists (
                    select 1 from billing_promotion_redemptions r
                    where r.promotion_id = ? and r.tenant_id = ?
                        and not exists (select 1 from billing_promotion_reversals v where v.redemption_id = r.id and v.kind = 'released')
                )
                SQL, [$promotion->id, $tenantId]);
            if ($used === true) {
                throw new PromotionRefused(PromotionRefused::CUSTOMER_HAS_USED);
            }
            $row->delete();
            Promotions::listChanged($promotion->id);
            Catalog::audit($actor, 'billing.promotion.account_removed', ['promotion' => $promotion->ulid, 'name' => $promotion->name, 'customer' => $customer]);

            return true;
        });
    }
}
