<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Policies\PromotionPolicy;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * What the staff screens of promotions read beside PromotionBoard: the items a promotion can be for, the
 * customers on its list, whether a code is taken, and how the person looking at it stands to its decision.
 * Refused to everyone who does not manage billing. Reads only; no bigint id leaves here.
 *
 * @phpstan-type PromotionItem array{code: string, kind: string, offered: bool, names: array<string, string>}
 * @phpstan-type PromotionCustomer array{ulid: string, name: string, email: string|null, used: int}
 */
final readonly class PromotionDesk
{
    /** The states of a promotion that is not decided yet, and who one is for: the screens' words for the model's. */
    public const string DRAFT = Promotion::DRAFT;

    public const string PENDING = Promotion::PENDING;

    public const string REJECTED = Promotion::REJECTED;

    public const string EVERYONE = Promotion::EVERYONE;

    public const string ACCOUNTS = Promotion::ACCOUNTS;

    public const int PAGE = 20;

    /** The catalog holds a few dozen items; the cap keeps a runaway table from loading whole. */
    private const int MAX_ITEMS = 500;

    public function __construct(private BillingAccess $access, private PromotionPolicy $policy) {}

    /**
     * Every plan and service by its code, plans first, in the catalog's order. `offered`: on sale, or the custom
     * plan, which is never «on sale» itself. `names`: by locale, the plan's own name standing in for Vietnamese.
     *
     * @return array<string, PromotionItem>
     *
     * @throws AuthorizationException without platform.billing.manage
     */
    public function items(User $actor): array
    {
        $this->access->authorize($actor);
        $rows = DB::select(<<<'SQL'
            select i.code::text as code, i.kind, (i.is_sold or i.is_composition) as offered, p.name as plan_name,
                (select json_object_agg(t.locale, t.name) from billing_item_translations t where t.item_id = i.id and t.name is not null) as names
            from billing_items i left join plans p on p.id = i.plan_id
            where i.kind in ('plan', 'service')
            order by i.kind, i.sort_order, i.id limit ?
            SQL, [self::MAX_ITEMS]);
        $items = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $code = Cast::string($row['code'] ?? null);
            $names = array_filter(array_map(Cast::string(...), Cast::arr(json_decode(Cast::string($row['names'] ?? null, '{}'), true, 4, JSON_THROW_ON_ERROR))), static fn (string $n): bool => $n !== '');
            $names['vi'] ??= Cast::string($row['plan_name'] ?? null, $code);
            $items[$code] = ['code' => $code, 'kind' => Cast::string($row['kind'] ?? null), 'offered' => Cast::bool($row['offered'] ?? false), 'names' => $names];
        }

        return $items;
    }

    /**
     * Whether a promotion other than $ulid has the code (one that ended included: a code is one promotion's for good).
     *
     * @throws AuthorizationException without platform.billing.manage
     */
    public function codeTaken(User $actor, string $code, ?string $ulid = null): bool
    {
        $this->access->authorize($actor);

        return DB::scalar(<<<'SQL'
            select exists (select 1 from billing_promotion_codes k join billing_promotions p on p.id = k.promotion_id
                where k.code = ? and p.ulid is distinct from ?)
            SQL, [$code, $ulid]) === true;
    }

    /**
     * The customers on the list of promotion $ulid, a page at a time by keyset (`next` is the ulid of the last row),
     * each with its owner's email and how many uses of theirs stand; `total` counts the whole list. A cursor that
     * is no customer gives an empty page.
     *
     * @return array{rows: list<PromotionCustomer>, next: string|null, total: int}
     *
     * @throws AuthorizationException without platform.billing.manage
     */
    public function customers(User $actor, string $ulid, ?string $after = null, int $limit = self::PAGE): array
    {
        $this->access->authorize($actor);
        $limit = max(1, min(PromotionBoard::MAX_PAGE, $limit));
        $total = Cast::int(DB::scalar('select count(*) from billing_promotion_accounts a where a.promotion_id = (select p.id from billing_promotions p where p.ulid = ?)', [$ulid]));
        $rows = DB::select(sprintf(<<<'SQL'
            select t.ulid, t.name, u.email,
                (select count(*) from billing_promotion_redemptions r where r.promotion_id = a.promotion_id and r.tenant_id = a.tenant_id
                    and not exists (select 1 from billing_promotion_reversals v where v.redemption_id = r.id and v.kind = 'released')) as used
            from billing_promotion_accounts a
            join tenants t on t.id = a.tenant_id
            left join users u on u.id = t.owner_user_id
            where a.promotion_id = (select p.id from billing_promotions p where p.ulid = ?) %s
            order by a.tenant_id limit ?
            SQL, $after === null ? '' : 'and a.tenant_id > (select c.id from tenants c where c.ulid = ?)'),
            [$ulid, ...($after === null ? [] : [$after]), $limit + 1]);
        $page = array_map(static function (mixed $row): array {
            $row = (array) $row;

            return [
                'ulid' => Cast::string($row['ulid'] ?? null), 'name' => Cast::string($row['name'] ?? null),
                'email' => Cast::stringOrNull($row['email'] ?? null), 'used' => Cast::int($row['used'] ?? null),
            ];
        }, array_slice(array_values($rows), 0, $limit));

        return ['rows' => $page, 'next' => count($rows) > $limit ? $page[$limit - 1]['ulid'] : null, 'total' => $total];
    }

    /**
     * Those of $customers (ulids) already on the list of promotion $ulid.
     *
     * @param  list<string>  $customers
     * @return list<string>
     *
     * @throws AuthorizationException without platform.billing.manage
     */
    public function listed(User $actor, string $ulid, array $customers): array
    {
        $this->access->authorize($actor);

        return $customers === [] ? [] : Cast::strings(DB::table('billing_promotion_accounts as a')
            ->join('billing_promotions as p', 'p.id', '=', 'a.promotion_id')->join('tenants as t', 't.id', '=', 'a.tenant_id')
            ->where('p.ulid', $ulid)->whereIn('t.ulid', $customers)->pluck('t.ulid')->all());
    }

    /**
     * How $actor stands to the decision on promotion $ulid: whether they may take it (PromotionPolicy, asked
     * directly: the gate lets every super admin through), what they did on it, and who created it. Null when
     * there is no such promotion.
     *
     * @return array{may: bool, created: bool, submitted: bool, terms: bool, creator: User|null}|null
     *
     * @throws AuthorizationException without platform.billing.manage
     */
    public function standing(User $actor, string $ulid): ?array
    {
        $this->access->authorize($actor);
        $promotion = Promotion::query()->where('ulid', $ulid)->first();
        if ($promotion === null) {
            return null;
        }
        $me = Promotions::id($actor);

        return [
            'may' => $this->policy->approve($actor, $promotion),
            'created' => $promotion->created_by === $me, 'submitted' => $promotion->submitted_by === $me, 'terms' => $promotion->terms_by === $me,
            'creator' => $promotion->created_by === null ? null : User::query()->find($promotion->created_by),
        ];
    }
}
