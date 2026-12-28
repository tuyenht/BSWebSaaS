<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Events\PromotionDecided;
use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Policies\PromotionPolicy;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\Promotions;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\PlatformAccess;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Approve or reject a promotion that waits for a decision. Only a super admin who neither created nor
 * submitted it, nor last set its terms, decides, asked of PromotionPolicy directly (the gate would let any super admin through) and
 * again by the database. One above the legal ceiling is approved only with its legal basis, and a rejection
 * says why.
 *
 * $submittedAt is the submission the approver was reading: one taken back, changed and submitted again
 * meanwhile is refused, so nobody approves terms they have not seen.
 *
 * A committed decision is announced (PromotionDecided).
 */
final readonly class DecidePromotion
{
    public function __construct(
        private BillingAccess $access,
        private SupportSession $support,
        private PlatformAccess $platform,
        private PromotionPolicy $policy,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws PromotionRefused not_found · not_waiting · own_promotion · submitted_again · legal_basis_required · text_too_long
     */
    public function approve(User $actor, string $ulid, DateTimeInterface $submittedAt, ?string $legalBasis = null, ?string $note = null): void
    {
        $this->authorize($actor);
        $basis = Promotions::text($legalBasis, 1000);
        $note = Promotions::text($note, 500);

        DB::transaction(function () use ($actor, $ulid, $submittedAt, $basis, $note): void {
            $promotion = $this->waiting($actor, $ulid, $submittedAt);
            if ($promotion->over_ceiling && $basis === null) {
                throw new PromotionRefused(PromotionRefused::LEGAL_BASIS_REQUIRED);
            }
            $this->write($actor, $promotion, ['status' => Promotion::APPROVED, 'legal_basis' => $basis, 'decision_note' => $note]);
            Catalog::audit($actor, 'billing.promotion.approved', [
                'promotion' => $promotion->ulid, 'name' => $promotion->name, 'over_ceiling' => $promotion->over_ceiling, 'legal_basis' => $basis, 'note' => $note,
            ]);
            $this->announce($actor, $promotion, null);
        });
    }

    /**
     * @throws AuthorizationException
     * @throws PromotionRefused not_found · not_waiting · own_promotion · submitted_again · reason_required · text_too_long
     */
    public function reject(User $actor, string $ulid, DateTimeInterface $submittedAt, string $reason): void
    {
        $this->authorize($actor);
        $reason = Promotions::text($reason, 500) ?? throw new PromotionRefused(PromotionRefused::REASON_REQUIRED);

        DB::transaction(function () use ($actor, $ulid, $submittedAt, $reason): void {
            $promotion = $this->waiting($actor, $ulid, $submittedAt);
            $this->write($actor, $promotion, ['status' => Promotion::REJECTED, 'decision_note' => $reason]);
            Catalog::audit($actor, 'billing.promotion.rejected', ['promotion' => $promotion->ulid, 'name' => $promotion->name, 'note' => $reason]);
            $this->announce($actor, $promotion, $reason);
        });
    }

    /** @throws AuthorizationException */
    private function authorize(User $actor): void
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        if (! $this->platform->isSuperAdmin($actor)) {
            throw new AuthorizationException;
        }
    }

    /** @throws PromotionRefused */
    private function waiting(User $actor, string $ulid, DateTimeInterface $submittedAt): Promotion
    {
        $promotion = Promotions::lock($ulid);
        if ($promotion->status !== Promotion::PENDING || $promotion->submitted_at === null) {
            throw new PromotionRefused(PromotionRefused::NOT_WAITING);
        }
        if (! $this->policy->approve($actor, $promotion)) {
            throw new PromotionRefused(PromotionRefused::OWN_PROMOTION);
        }
        if (Catalog::at($promotion->submitted_at) !== Catalog::at($submittedAt)) {
            throw new PromotionRefused(PromotionRefused::SUBMITTED_AGAIN);
        }

        return $promotion;
    }

    /** @param string|null $reason why it was rejected; null when it was approved */
    private function announce(User $actor, Promotion $promotion, ?string $reason): void
    {
        $decided = new PromotionDecided($promotion->ulid, $promotion->name, $promotion->starts_at?->toIso8601String(), $actor->name,
            $reason === null, $reason, $promotion->created_by, $promotion->submitted_by);
        DB::afterCommit(static fn () => event($decided));
    }

    /** @param array<string, string|null> $decision */
    private function write(User $actor, Promotion $promotion, array $decision): void
    {
        $at = Catalog::at(Catalog::now());
        DB::table('billing_promotions')->where('id', $promotion->id)
            ->update([...$decision, 'decided_by' => Promotions::id($actor), 'decided_at' => $at, 'updated_at' => $at]);
    }
}
