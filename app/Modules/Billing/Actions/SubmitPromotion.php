<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Events\PromotionSubmitted;
use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\Promotions;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Submit a draft promotion. It is approved at once, with nobody named as having decided it, unless it needs
 * a super admin's decision: a benefit of more than `billing.promotions.approval_over_bp` (an amount counts as
 * `ceiling_bp`, the most it can take off), a budget above `approval_over_budget_vnd`, or no budget at all. A
 * percent above `ceiling_bp` (what the law allows a discount to reach) is marked, always waits, and is
 * approved only with its legal basis (DecidePromotion).
 * The answer is worked out here, under the promotion's lock, and kept on it. A limit missing from the config
 * reads as 0, so everything then waits.
 *
 * Complete means: a start, an end still ahead by the database's clock, one benefit at least, a code, a
 * customer at least when it is for a list, and no plan that is not on sale (the custom plan, never «on
 * sale» itself, may be named).
 *
 * $asRead is the promotion's updated_at as the person submitting it read it: terms someone replaced meanwhile,
 * or a list of customers someone changed, are refused, so nobody submits what they have not seen.
 *
 * Once it is committed, one that waits is announced (PromotionSubmitted); one approved at once is nobody's to decide.
 *
 * Locks: the promotion, then the items its benefits name (shared), so none is taken off sale meanwhile.
 */
final readonly class SubmitPromotion
{
    public function __construct(private BillingAccess $access, private SupportSession $support) {}

    /**
     * @return string the promotion's status now: approved or pending
     *
     * @throws AuthorizationException
     * @throws PromotionRefused not_found · not_a_draft · changed_since · start_required · end_passed · code_required · benefit_required ·
     *                          list_empty · plan_not_sold
     */
    public function handle(User $actor, string $ulid, DateTimeInterface $asRead): string
    {
        $this->support->forbid();
        $this->access->authorize($actor);

        return DB::transaction(function () use ($actor, $ulid, $asRead): string {
            $promotion = Promotions::lock($ulid);
            if ($promotion->status !== Promotion::DRAFT) {
                throw new PromotionRefused(PromotionRefused::NOT_A_DRAFT);
            }
            Promotions::unchanged($promotion, $asRead);
            $now = Catalog::now();
            $ceiling = $this->limit('ceiling_bp');
            $percent = $this->complete($promotion, Catalog::at($now), $ceiling);

            $over = $percent > $ceiling;
            $needs = $over || $ceiling < 1 || $percent > $this->limit('approval_over_bp')
                || $promotion->budget_vnd === null || $promotion->budget_vnd > $this->limit('approval_over_budget_vnd');
            $status = $needs ? Promotion::PENDING : Promotion::APPROVED;
            $at = Catalog::at($now);
            DB::table('billing_promotions')->where('id', $promotion->id)->update([
                'status' => $status, 'needs_approval' => $needs, 'over_ceiling' => $over,
                'submitted_by' => Promotions::id($actor), 'submitted_at' => $at, 'decided_at' => $needs ? null : $at, 'updated_at' => $at,
            ]);
            Catalog::audit($actor, 'billing.promotion.submitted', [
                'promotion' => $promotion->ulid, 'name' => $promotion->name, 'status' => $status, 'over_ceiling' => $over,
            ]);
            if ($needs) {
                $submitted = new PromotionSubmitted($promotion->ulid, $promotion->name, $promotion->starts_at?->toIso8601String(), $actor->name,
                    [$promotion->created_by, $promotion->terms_by, Promotions::id($actor)]);
                DB::afterCommit(static fn () => event($submitted));
            }

            return $status;
        });
    }

    /**
     * The largest percent among the benefits, in basis points, once the promotion is complete. An amount counts
     * as $ceiling: how much of a price it takes off is known only at the order, where it stops there. $now is written as Catalog::at() writes an instant, so the texts compare as the instants do.
     *
     * @throws PromotionRefused
     */
    private function complete(Promotion $promotion, string $now, int $ceiling): int
    {
        if ($promotion->starts_at === null) {
            throw new PromotionRefused(PromotionRefused::START_REQUIRED);
        }
        if ($promotion->ends_at !== null && Catalog::at($promotion->ends_at) <= $now) {
            throw new PromotionRefused(PromotionRefused::END_PASSED);
        }
        if (! DB::table('billing_promotion_codes')->where('promotion_id', $promotion->id)->exists()) {
            throw new PromotionRefused(PromotionRefused::CODE_REQUIRED);
        }
        $benefits = DB::table('billing_promotion_benefits')->where('promotion_id', $promotion->id)->get(['item_id', 'percent_bp']);
        if ($benefits->isEmpty()) {
            throw new PromotionRefused(PromotionRefused::BENEFIT_REQUIRED);
        }
        if ($promotion->audience === Promotion::ACCOUNTS && ! DB::table('billing_promotion_accounts')->where('promotion_id', $promotion->id)->exists()) {
            throw new PromotionRefused(PromotionRefused::LIST_EMPTY);
        }
        $items = DB::table('billing_items')->whereIn('id', $benefits->pluck('item_id')->filter()->all())->orderBy('id')->sharedLock()
            ->get(['code', 'kind', 'is_sold', 'is_composition']);
        foreach ($items as $item) {
            if ($item->kind === 'plan' && ! Cast::bool($item->is_sold) && ! Cast::bool($item->is_composition)) {
                throw new PromotionRefused(PromotionRefused::PLAN_NOT_SOLD, item: Cast::string($item->code));
            }
        }

        return Cast::int($benefits->max(static fn (stdClass $benefit): int => $benefit->percent_bp === null ? $ceiling : Cast::int($benefit->percent_bp)));
    }

    private function limit(string $key): int
    {
        return Cast::int(config('billing.promotions.'.$key));
    }
}
