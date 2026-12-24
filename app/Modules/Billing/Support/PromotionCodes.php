<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use stdClass;

/**
 * The code a customer types at checkout: read, limited, and turned into what it offers.
 *
 * What a refusal tells: a code that does not exist, one not running yet (not approved, or before its start) and
 * one kept for customers this one is not among are answered alike, in the same words and by the same one query,
 * so nobody learns of an offer that is not theirs. A code they could have used says that it has ended.
 *
 * Codes that do not work are limited per person and per customer (`billing.promotions.code_attempts` within
 * `code_window_seconds`): an attempt is counted before the code is looked up, and given back when the code
 * works. A number missing in the config reads as 0: no code is taken.
 */
final class PromotionCodes
{
    /** What standing() judges, of a programme `p` for the customer of the first binding, by the database's clock. */
    public const string STANDING = <<<'SQL'
        p.status, p.starts_at <= clock_timestamp() as started, coalesce(p.ends_at <= clock_timestamp(), false) as over,
        p.audience = 'everyone' or exists (
            select 1 from billing_promotion_accounts a where a.promotion_id = p.id and a.tenant_id = ?
        ) as theirs
        SQL;

    /**
     * What the code $typed offers customer $tenantId; null when nothing was typed.
     *
     * @throws CheckoutRefused promotion_invalid · promotion_ended · promotion_throttled
     */
    public static function find(User $actor, int $tenantId, ?string $typed): ?PromotionOffer
    {
        $code = strtoupper(trim($typed ?? ''));
        if ($code === '') {
            return null;
        }
        $keys = self::count($actor, $tenantId);

        $row = preg_match('/\A[A-Z0-9]{4,20}\z/', $code) !== 1 ? null : DB::selectOne(sprintf(<<<'SQL'
            select p.id, p.name, p.starts_at, p.ends_at, p.needs_approval, p.legal_basis is not null as has_basis, c.id as code_id, c.code::text as code, %s,
                (select json_agg(json_build_object('item', b.item_id, 'percent_bp', b.percent_bp, 'amount_vnd', b.amount_vnd) order by b.item_id)
                 from billing_promotion_benefits b where b.promotion_id = p.id) as benefits
            from billing_promotion_codes c join billing_promotions p on p.id = c.promotion_id
            where c.code = ?
            SQL, self::STANDING), [$tenantId, $code]);
        if (! $row instanceof stdClass) {
            throw new CheckoutRefused(CheckoutRefused::PROMOTION_INVALID);
        }
        $refused = self::standing($row);
        if ($refused !== null) {
            throw new CheckoutRefused($refused);
        }
        foreach ($keys as $key) {
            RateLimiter::decrement($key, self::window());
        }

        $benefits = [];
        foreach (Cast::arr(json_decode(Cast::string($row->benefits ?? '[]'), true, 4, JSON_THROW_ON_ERROR)) as $benefit) {
            $benefit = Cast::arr($benefit);
            $benefits[] = [
                'item' => self::whole($benefit['item'] ?? null), 'percent_bp' => self::whole($benefit['percent_bp'] ?? null),
                'amount_vnd' => self::whole($benefit['amount_vnd'] ?? null),
            ];
        }

        return new PromotionOffer(
            Cast::int($row->id), Cast::int($row->code_id), Cast::string($row->name), Cast::string($row->code),
            self::instant($row->starts_at), self::instant($row->ends_at), Cast::bool($row->needs_approval), Cast::bool($row->has_basis), $benefits,
        );
    }

    /**
     * Why a programme read with STANDING is not for this customer now, or null when it is.
     *
     * @return CheckoutRefused::PROMOTION_INVALID|CheckoutRefused::PROMOTION_ENDED|null
     */
    public static function standing(stdClass $row): ?string
    {
        // what this customer was never offered comes first: it is not told apart from no code at all
        if (! in_array($row->status, [Promotion::APPROVED, Promotion::STOPPED], true) || $row->started !== true || $row->theirs !== true) {
            return CheckoutRefused::PROMOTION_INVALID;
        }

        return $row->status === Promotion::STOPPED || $row->over !== false ? CheckoutRefused::PROMOTION_ENDED : null;
    }

    /**
     * Counts one attempt for the person and for the customer.
     *
     * @return list<string> the counters, to give the attempt back
     *
     * @throws CheckoutRefused promotion_throttled (seconds, minutes)
     */
    private static function count(User $actor, int $tenantId): array
    {
        $keys = ['billing-promotion-code:user:'.Promotions::id($actor), 'billing-promotion-code:customer:'.$tenantId];
        $most = Cast::int(config('billing.promotions.code_attempts'));
        $wait = 0;
        foreach ($keys as $key) {
            if (RateLimiter::hit($key, self::window()) > $most) {
                $wait = max($wait, 1, RateLimiter::availableIn($key));
            }
        }
        if ($wait > 0) {
            throw new CheckoutRefused(CheckoutRefused::PROMOTION_THROTTLED, params: [
                'seconds' => (string) $wait, 'minutes' => (string) intdiv($wait + 59, 60),
            ]);
        }

        return $keys;
    }

    private static function window(): int
    {
        return max(1, Cast::int(config('billing.promotions.code_window_seconds')));
    }

    private static function whole(mixed $value): ?int
    {
        return $value === null ? null : Cast::int($value);
    }

    /** An instant of the database as the record of a use keeps it: UTC, to the microsecond. */
    private static function instant(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse(Cast::string($value))->utc()->format('Y-m-d\TH:i:s.uP');
    }
}
