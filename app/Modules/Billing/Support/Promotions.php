<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * What the promotion Actions share, and the one question other modules ask about promotions
 * (namesItem): their tables are named in the Billing module only.
 */
final class Promotions
{
    /**
     * The promotion, its row locked until the caller's transaction ends: every Action that changes a
     * promotion, its benefits, its code or its customers holds it first, so two never interleave.
     *
     * @throws PromotionRefused not_found
     */
    public static function lock(string $ulid): Promotion
    {
        return Promotion::query()->where('ulid', $ulid)->lockForUpdate()->first()
            ?? throw new PromotionRefused(PromotionRefused::NOT_FOUND);
    }

    /**
     * Refuses to go on when the promotion (locked) was written after the caller read it: $asRead is the
     * updated_at they read, null when they do not say.
     *
     * @throws PromotionRefused changed_since
     */
    public static function unchanged(Promotion $promotion, ?DateTimeInterface $asRead): void
    {
        if ($asRead === null || Catalog::at($promotion->updated_at) !== Catalog::at($asRead)) {
            throw new PromotionRefused(PromotionRefused::CHANGED_SINCE);
        }
    }

    /**
     * Moves the updated_at of a promotion (locked) whose list of customers changed: the list belongs to what
     * unchanged() compares, so nobody submits a promotion for customers they have not seen.
     */
    public static function listChanged(int $promotionId): void
    {
        DB::table('billing_promotions')->where('id', $promotionId)->update(['updated_at' => Catalog::at(Catalog::now())]);
    }

    /**
     * Whether a promotion, of any state, names the item: such an item cannot be deleted. The caller holds
     * the item FOR UPDATE, so a benefit being saved for it is committed, or waits.
     */
    public static function namesItem(int $itemId): bool
    {
        return DB::table('billing_promotion_benefits')->where('item_id', $itemId)->exists();
    }

    /**
     * What staff typed on one line: control characters become a space, the ends are trimmed. Null when
     * nothing in it can be seen (invisible characters alone count as empty).
     *
     * @throws PromotionRefused text_too_long
     */
    public static function text(?string $typed, int $max): ?string
    {
        $text = (string) preg_replace(['/\p{Cc}+/u', '/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u'], [' ', ''], $typed ?? '');
        if (preg_match('/[^\s\p{Z}\p{Cc}\p{Cf}\p{M}]/u', $text) !== 1) {
            return null;
        }
        if (mb_strlen($text) > $max) {
            throw new PromotionRefused(PromotionRefused::TEXT_TOO_LONG);
        }

        return $text;
    }

    public static function id(User $user): int
    {
        return Cast::int($user->getKey());
    }
}
