<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\Promotions;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Create one of the platform's promotions as a draft, or save the terms of one: its name, audience, dates,
 * limits, budget, code and benefits, replaced as a whole.
 *
 * One that waits for a decision or was rejected goes back to a draft, without the record of that submission
 * (the audit trail keeps it), so changed terms are always submitted again. An approved or stopped one keeps
 * its terms. Whoever saves is kept as the one who set the terms: they do not decide on them. A save made from
 * terms someone else has replaced meanwhile is refused. A code is one promotion's for good: once saved it can be changed in a draft, never left empty.
 *
 * Locks: the promotion, then the items its benefits name (shared), so an item is not deleted meanwhile.
 */
final readonly class SavePromotion
{
    public function __construct(private BillingAccess $access, private SupportSession $support) {}

    /**
     * @param  string|null  $ulid  null: a new promotion
     * @param  DateTimeInterface|null  $asRead  the promotion's updated_at as the person saving it read it; null for a new one
     * @return string the promotion's ulid
     *
     * @throws AuthorizationException
     * @throws PromotionRefused not_found · terms_fixed · changed_since · code_required · code_taken · item_not_found · item_not_allowed
     */
    public function handle(User $actor, ?string $ulid, PromotionTerms $terms, ?DateTimeInterface $asRead = null): string
    {
        $this->support->forbid();
        $this->access->authorize($actor);

        try {
            return DB::transaction(function () use ($actor, $ulid, $terms, $asRead): string {
                $promotion = $ulid === null ? null : Promotions::lock($ulid);
                if ($promotion !== null && in_array($promotion->status, [Promotion::APPROVED, Promotion::STOPPED], true)) {
                    throw new PromotionRefused(PromotionRefused::TERMS_FIXED);
                }
                if ($promotion !== null) {
                    Promotions::unchanged($promotion, $asRead);
                }
                $from = $promotion === null ? [] : $this->held($promotion);
                $items = $this->items($terms);
                [$id, $ulid] = $promotion === null ? $this->create($actor, $terms) : [$this->update($actor, $promotion, $terms), $promotion->ulid];
                $this->code($id, $terms->code);
                $this->benefits($id, $terms, $items);

                $to = $terms->all();
                if ($promotion === null) {
                    Catalog::audit($actor, 'billing.promotion.created', ['promotion' => $ulid, ...$to]);
                } else {
                    $changed = array_filter($to, static fn (mixed $value, string $term): bool => $value !== $from[$term], ARRAY_FILTER_USE_BOTH);
                    Catalog::audit($actor, 'billing.promotion.updated', [
                        'promotion' => $ulid, 'name' => $terms->name, 'was_status' => $promotion->status,
                        'from' => array_intersect_key($from, $changed), 'to' => $changed,
                    ]);
                }

                return $ulid;
            });
        } catch (QueryException $e) {
            throw BillingRefusal::constraint($e) === 'billing_promotion_codes_code_unique' ? new PromotionRefused(PromotionRefused::CODE_TAKEN, $e) : $e;
        }
    }

    /**
     * The terms the promotion holds now, as PromotionTerms::all() gives them.
     *
     * @return array<string, mixed>
     */
    private function held(Promotion $promotion): array
    {
        $benefits = DB::table('billing_promotion_benefits as b')->leftJoin('billing_items as i', 'i.id', '=', 'b.item_id')
            ->where('b.promotion_id', $promotion->id)->get(['i.code', 'b.percent_bp', 'b.amount_vnd'])
            ->map(static fn (stdClass $b): array => [
                'item' => Cast::stringOrNull($b->code), 'percent_bp' => $b->percent_bp === null ? null : Cast::int($b->percent_bp),
                'amount_vnd' => $b->amount_vnd === null ? null : Cast::int($b->amount_vnd),
            ])->all();

        return [
            'name' => $promotion->name, 'code' => DB::table('billing_promotion_codes')->where('promotion_id', $promotion->id)->value('code'),
            'audience' => $promotion->audience,
            'starts_at' => $promotion->starts_at === null ? null : Catalog::at($promotion->starts_at),
            'ends_at' => $promotion->ends_at === null ? null : Catalog::at($promotion->ends_at),
            'max_uses' => $promotion->max_uses, 'per_account_limit' => $promotion->per_account_limit, 'budget_vnd' => $promotion->budget_vnd,
            'benefits' => PromotionTerms::inOrder(array_values($benefits)),
        ];
    }

    /**
     * The id of each item the benefits name, by its code; the rows shared-locked in id order.
     *
     * @return array<string, int>
     *
     * @throws PromotionRefused item_not_found · item_not_allowed
     */
    private function items(PromotionTerms $terms): array
    {
        $codes = array_values(array_filter(array_column($terms->benefits, 'item'), is_string(...)));
        if ($codes === []) {
            return [];
        }
        $rows = DB::table('billing_items')->whereIn('code', $codes)->orderBy('id')->sharedLock()->get(['id', 'code', 'kind'])->keyBy('code');
        $ids = [];
        foreach ($codes as $code) {
            $row = $rows->get($code) ?? throw new PromotionRefused(PromotionRefused::ITEM_NOT_FOUND, item: $code);
            if (! in_array($row->kind, ['plan', 'service'], true)) {
                throw new PromotionRefused(PromotionRefused::ITEM_NOT_ALLOWED, item: $code);
            }
            $ids[$code] = Cast::int($row->id);
        }

        return $ids;
    }

    /** @return array{int, string} the new row's id and ulid */
    private function create(User $actor, PromotionTerms $terms): array
    {
        $ulid = (string) Str::ulid();
        $id = Cast::int(DB::table('billing_promotions')->insertGetId([
            'ulid' => $ulid, 'status' => Promotion::DRAFT, 'created_by' => Promotions::id($actor), ...$this->row($actor, $terms),
        ]));

        return [$id, $ulid];
    }

    private function update(User $actor, Promotion $promotion, PromotionTerms $terms): int
    {
        DB::table('billing_promotions')->where('id', $promotion->id)->update([
            ...$this->row($actor, $terms),
            'status' => Promotion::DRAFT, 'needs_approval' => false, 'over_ceiling' => false, 'legal_basis' => null, 'decision_note' => null,
            'submitted_by' => null, 'submitted_at' => null, 'decided_by' => null, 'decided_at' => null,
            'updated_at' => DB::raw('clock_timestamp()'),
        ]);

        return $promotion->id;
    }

    /** @return array<string, mixed> */
    private function row(User $actor, PromotionTerms $terms): array
    {
        return [
            'name' => $terms->name, 'audience' => $terms->audience, 'starts_at' => $terms->startsAt, 'ends_at' => $terms->endsAt,
            'max_uses' => $terms->maxUses, 'per_account_limit' => $terms->perAccountLimit, 'budget_vnd' => $terms->budgetVnd,
            'terms_by' => Promotions::id($actor),
        ];
    }

    /** @throws PromotionRefused code_required */
    private function code(int $promotionId, ?string $code): void
    {
        $held = DB::table('billing_promotion_codes')->where('promotion_id', $promotionId)->value('code');
        if ($code === null) {
            if ($held !== null) {
                throw new PromotionRefused(PromotionRefused::CODE_REQUIRED);
            }

            return;
        }
        if ($held === null) {
            DB::table('billing_promotion_codes')->insert(['promotion_id' => $promotionId, 'code' => $code]);
        } elseif ($held !== $code) {
            DB::table('billing_promotion_codes')->where('promotion_id', $promotionId)->update(['code' => $code, 'updated_at' => DB::raw('clock_timestamp()')]);
        }
    }

    /** @param array<string, int> $items */
    private function benefits(int $promotionId, PromotionTerms $terms, array $items): void
    {
        DB::table('billing_promotion_benefits')->where('promotion_id', $promotionId)->delete();
        DB::table('billing_promotion_benefits')->insert(array_map(static fn (array $benefit): array => [
            'promotion_id' => $promotionId, 'item_id' => $benefit['item'] === null ? null : $items[$benefit['item']],
            'kind' => $benefit['percent_bp'] === null ? 'amount' : 'percent',
            'percent_bp' => $benefit['percent_bp'], 'amount_vnd' => $benefit['amount_vnd'],
        ], $terms->benefits));
    }
}
