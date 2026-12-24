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
 * Stop an approved promotion, for good: its code takes no new order from now on. Orders that already hold
 * the discount keep it, and its code stays its own.
 */
final readonly class StopPromotion
{
    public function __construct(private BillingAccess $access, private SupportSession $support) {}

    /**
     * @throws AuthorizationException
     * @throws PromotionRefused not_found · not_approved
     */
    public function handle(User $actor, string $ulid): void
    {
        $this->support->forbid();
        $this->access->authorize($actor);

        DB::transaction(function () use ($actor, $ulid): void {
            $promotion = Promotions::lock($ulid);
            if ($promotion->status !== Promotion::APPROVED) {
                throw new PromotionRefused(PromotionRefused::NOT_APPROVED);
            }
            $at = Catalog::at(Catalog::now());
            DB::table('billing_promotions')->where('id', $promotion->id)
                ->update(['status' => Promotion::STOPPED, 'stopped_by' => Promotions::id($actor), 'stopped_at' => $at, 'updated_at' => $at]);
            Catalog::audit($actor, 'billing.promotion.stopped', [
                'promotion' => $promotion->ulid, 'name' => $promotion->name, 'used_count' => $promotion->used_count, 'used_vnd' => $promotion->used_vnd,
            ]);
        });
    }
}
