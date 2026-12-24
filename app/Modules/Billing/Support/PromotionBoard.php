<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Models\Promotion;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What staff who manage billing read of the platform's promotions: the list (tabs, search by name or code),
 * one promotion, and the uses of one. Refused to everyone else, support staff included. Reads only.
 *
 * `state` is what a promotion is at this moment, worked out from its status, its dates by the database's clock
 * and its counters, never stored: a draft, waiting or rejected one as it is; an approved one scheduled, running,
 * past its end (over), out of uses (used_up) or out of money (budget_spent), the first of these that holds;
 * a stopped one stopped. The tabs: running takes the scheduled ones in, ended is stopped, over, used_up,
 * budget_spent and rejected; a draft is only under «all».
 *
 * `held`: the uses, and their money, of orders not paid yet: open, or expired and still payable by a late
 * transfer. They are counted in `used` like the others, but come back when the order is cancelled.
 *
 * Both lists go newest first by keyset, the cursor being the ulid of the last row (`next`); a cursor that is
 * not one of the rows gives an empty page. A page is one query, whatever it holds. No bigint id leaves here.
 * Times are UTC.
 *
 * @phpstan-type PromotionRow array{ulid: string, name: string, code: string|null, state: string, audience: string, starts_at: CarbonImmutable|null, ends_at: CarbonImmutable|null, max_uses: int|null, per_account_limit: int, budget_vnd: int|null, used_count: int, used_vnd: int, held_count: int, held_vnd: int, benefits: list<array{item: string|null, percent_bp: int|null, amount_vnd: int|null}>, created_at: CarbonImmutable|null, updated_at: CarbonImmutable|null}
 * @phpstan-type PromotionRecord array{ulid: string, name: string, code: string|null, state: string, audience: string, starts_at: CarbonImmutable|null, ends_at: CarbonImmutable|null, max_uses: int|null, per_account_limit: int, budget_vnd: int|null, used_count: int, used_vnd: int, held_count: int, held_vnd: int, benefits: list<array{item: string|null, percent_bp: int|null, amount_vnd: int|null}>, created_at: CarbonImmutable|null, updated_at: CarbonImmutable|null, needs_approval: bool, over_ceiling: bool, legal_basis: string|null, decision_note: string|null, created_by: string|null, submitted_by: string|null, submitted_at: CarbonImmutable|null, decided_by: string|null, decided_at: CarbonImmutable|null, stopped_by: string|null, stopped_at: CarbonImmutable|null}
 * @phpstan-type PromotionUse array{ulid: string, customer: string, customer_name: string, order: string, order_code: string, state: string, discount_vnd: int, taken_back_vnd: int, created_at: CarbonImmutable|null}
 */
final readonly class PromotionBoard
{
    public const string ALL = 'all';

    public const string RUNNING = 'running';

    public const string PENDING = 'pending';

    public const string ENDED = 'ended';

    public const int PAGE = 20;

    public const int MAX_PAGE = 50;

    /** The states under each tab but «all». */
    private const array TABS = [
        self::RUNNING => ['running', 'scheduled'],
        self::PENDING => [Promotion::PENDING],
        self::ENDED => [Promotion::STOPPED, 'over', 'used_up', 'budget_spent', Promotion::REJECTED],
    ];

    /** Every promotion, once, with its code (the first, as nothing but a submission asks for a single one) and its state; the clock is read once for the whole statement. */
    private const string PROMOTIONS = <<<'SQL'
        select p.*, (select k.code::text from billing_promotion_codes k where k.promotion_id = p.id order by k.id limit 1) as code,
            case
                when p.status <> 'approved' then p.status
                when p.ends_at <= clock.at then 'over'
                when p.starts_at > clock.at then 'scheduled'
                when p.used_count >= p.max_uses then 'used_up'
                when p.used_vnd >= p.budget_vnd then 'budget_spent'
                else 'running'
            end as state
        from billing_promotions p
        cross join (select clock_timestamp() as at) clock
        SQL;

    /** The columns of a row, read from `page` (rows of PROMOTIONS) and its uses held. */
    private const string COLUMNS = <<<'SQL'
        page.ulid, page.name, page.code, page.state, page.audience, page.starts_at, page.ends_at, page.max_uses, page.per_account_limit, page.budget_vnd,
        page.used_count, page.used_vnd, coalesce(held.n, 0) as held_count, coalesce(held.vnd, 0)::bigint as held_vnd, page.created_at, page.updated_at,
        (select json_agg(json_build_object('item', i.code::text, 'percent_bp', b.percent_bp, 'amount_vnd', b.amount_vnd) order by b.id)
         from billing_promotion_benefits b left join billing_items i on i.id = b.item_id where b.promotion_id = page.id) as benefits
        SQL;

    private const string HELD = <<<'SQL'
        select r.promotion_id, count(*) as n, sum(r.discount_vnd) as vnd
        from billing_promotion_redemptions r join billing_checkouts c on c.id = r.checkout_id
        where r.promotion_id in (select id from page) and c.status in ('open', 'expired')
        group by r.promotion_id
        SQL;

    public function __construct(private BillingAccess $access) {}

    /**
     * @param  string  $tab  all, running, pending or ended; anything else reads as all
     * @param  string|null  $search  in the name (accents and case ignored) or the code, anywhere
     * @param  string|null  $after  the `next` of the page before
     * @return array{rows: list<PromotionRow>, next: string|null}
     *
     * @throws AuthorizationException without platform.billing.manage
     */
    public function page(User $actor, string $tab = self::ALL, ?string $search = null, ?string $after = null, int $limit = self::PAGE): array
    {
        $this->access->authorize($actor);
        $limit = max(1, min(self::MAX_PAGE, $limit));

        $where = ['true'];
        $bindings = [];
        if (isset(self::TABS[$tab])) {
            $where[] = 's.state in ('.implode(',', array_fill(0, count(self::TABS[$tab]), '?')).')';
            array_push($bindings, ...self::TABS[$tab]);
        }
        $needle = VietnameseFold::text(trim(mb_substr(trim($search ?? ''), 0, 100)));
        if ($needle !== '') {
            $like = VietnameseFold::like($needle);
            $where[] = '('.VietnameseFold::sql('s.name').' like ? or lower(s.code) like ?)';
            array_push($bindings, $like, $like);
        }
        if ($after !== null) {
            // no such promotion: NULL, so no row
            $where[] = '(s.created_at, s.id) < ((select a.created_at from billing_promotions a where a.ulid = ?), (select a.id from billing_promotions a where a.ulid = ?))';
            array_push($bindings, $after, $after);
        }

        $rows = DB::select(sprintf(
            'with page as (select s.* from (%s) s where %s order by s.created_at desc, s.id desc limit ?), held as (%s)
            select %s from page left join held on held.promotion_id = page.id order by page.created_at desc, page.id desc',
            self::PROMOTIONS, implode(' and ', $where), self::HELD, self::COLUMNS,
        ), [...$bindings, $limit + 1]);

        return self::cut(array_map(self::row(...), $rows), $limit);
    }

    /**
     * How many promotions are under each tab, whatever is searched. One query.
     *
     * @return array{all: int, running: int, pending: int, ended: int}
     *
     * @throws AuthorizationException without platform.billing.manage
     */
    public function counts(User $actor): array
    {
        $this->access->authorize($actor);
        $columns = ['count(*) as "all"'];
        $bindings = [];
        foreach (self::TABS as $tab => $states) {
            $columns[] = sprintf('count(*) filter (where s.state in (%s)) as %s', implode(',', array_fill(0, count($states), '?')), $tab);
            array_push($bindings, ...$states);
        }
        $row = (array) DB::selectOne(sprintf('select %s from (%s) s', implode(', ', $columns), self::PROMOTIONS), $bindings);

        return [
            self::ALL => Cast::int($row[self::ALL] ?? null), self::RUNNING => Cast::int($row[self::RUNNING] ?? null),
            self::PENDING => Cast::int($row[self::PENDING] ?? null), self::ENDED => Cast::int($row[self::ENDED] ?? null),
        ];
    }

    /**
     * One promotion: its row of the list, and the record of who did what. Null when there is none.
     *
     * @return PromotionRecord|null
     *
     * @throws AuthorizationException without platform.billing.manage
     */
    public function one(User $actor, string $ulid): ?array
    {
        $this->access->authorize($actor);
        $row = DB::selectOne(sprintf(
            'with page as (select s.* from (%s) s where s.ulid = ?), held as (%s)
            select %s, page.needs_approval, page.over_ceiling, page.legal_basis, page.decision_note, page.submitted_at, page.decided_at, page.stopped_at,
                (select u.name from users u where u.id = page.created_by) as created_by, (select u.name from users u where u.id = page.submitted_by) as submitted_by,
                (select u.name from users u where u.id = page.decided_by) as decided_by, (select u.name from users u where u.id = page.stopped_by) as stopped_by
            from page left join held on held.promotion_id = page.id',
            self::PROMOTIONS, self::HELD, self::COLUMNS,
        ), [$ulid]);
        if (! $row instanceof stdClass) {
            return null;
        }

        return [
            ...self::row($row),
            'needs_approval' => Cast::bool($row->needs_approval), 'over_ceiling' => Cast::bool($row->over_ceiling),
            'legal_basis' => self::text($row->legal_basis), 'decision_note' => self::text($row->decision_note), 'created_by' => self::text($row->created_by),
            'submitted_by' => self::text($row->submitted_by), 'submitted_at' => self::time($row->submitted_at),
            'decided_by' => self::text($row->decided_by), 'decided_at' => self::time($row->decided_at),
            'stopped_by' => self::text($row->stopped_by), 'stopped_at' => self::time($row->stopped_at),
        ];
    }

    /**
     * The uses of promotion $ulid, newest first: whose, on which order, how much, how much of it was taken back,
     * and its `state`: held (the order is not paid yet), used (paid) or released (cancelled, given back whole).
     * With $standing, without the released ones: the uses `used_count` counts.
     *
     * @return array{rows: list<PromotionUse>, next: string|null}
     *
     * @throws AuthorizationException without platform.billing.manage
     */
    public function uses(User $actor, string $ulid, ?string $after = null, int $limit = self::PAGE, bool $standing = false): array
    {
        $this->access->authorize($actor);
        $limit = max(1, min(self::MAX_PAGE, $limit));

        $rows = DB::select(sprintf(<<<'SQL'
            select r.ulid, t.ulid as customer, t.name as customer_name, c.ulid as "order", c.code as order_code, r.discount_vnd, r.created_at,
                case c.status when 'paid' then 'used' when 'cancelled' then 'released' else 'held' end as state,
                (select coalesce(sum(v.discount_vnd), 0)::bigint from billing_promotion_reversals v where v.redemption_id = r.id and v.kind = 'taken_back') as taken_back_vnd
            from billing_promotion_redemptions r
            join billing_checkouts c on c.id = r.checkout_id
            join tenants t on t.id = r.tenant_id
            where r.promotion_id = (select p.id from billing_promotions p where p.ulid = ?) %s %s
            order by r.id desc limit ?
            SQL, $standing ? "and not exists (select 1 from billing_promotion_reversals b where b.redemption_id = r.id and b.kind = 'released')" : '', $after === null ? '' : 'and r.id < (select a.id from billing_promotion_redemptions a where a.ulid = ? and a.promotion_id = (select q.id from billing_promotions q where q.ulid = ?))'),
            [$ulid, ...($after === null ? [] : [$after, $ulid]), $limit + 1]);

        return self::cut(array_map(static function (mixed $row): array {
            $row = (array) $row;

            return [
                'ulid' => Cast::string($row['ulid'] ?? null), 'customer' => Cast::string($row['customer'] ?? null), 'customer_name' => Cast::string($row['customer_name'] ?? null),
                'order' => Cast::string($row['order'] ?? null), 'order_code' => Cast::string($row['order_code'] ?? null), 'state' => Cast::string($row['state'] ?? null),
                'discount_vnd' => Cast::int($row['discount_vnd'] ?? null), 'taken_back_vnd' => Cast::int($row['taken_back_vnd'] ?? null),
                'created_at' => self::time($row['created_at'] ?? null),
            ];
        }, $rows), $limit);
    }

    /**
     * The first $limit rows, and the cursor after them when there are more.
     *
     * @template T of array{ulid: string}
     *
     * @param  array<T>  $rows
     * @return array{rows: list<T>, next: string|null}
     */
    private static function cut(array $rows, int $limit): array
    {
        $page = array_slice(array_values($rows), 0, $limit);

        return ['rows' => $page, 'next' => count($rows) > $limit ? $page[$limit - 1]['ulid'] : null];
    }

    /** @return PromotionRow */
    private static function row(mixed $row): array
    {
        $row = (array) $row;
        $benefits = [];
        foreach (Cast::arr(json_decode(Cast::string($row['benefits'] ?? '[]'), true, 4, JSON_THROW_ON_ERROR)) as $benefit) {
            $benefit = Cast::arr($benefit);
            $benefits[] = ['item' => self::text($benefit['item'] ?? null), 'percent_bp' => self::whole($benefit['percent_bp'] ?? null), 'amount_vnd' => self::whole($benefit['amount_vnd'] ?? null)];
        }

        return [
            'ulid' => Cast::string($row['ulid'] ?? null), 'name' => Cast::string($row['name'] ?? null), 'code' => self::text($row['code'] ?? null),
            'state' => Cast::string($row['state'] ?? null), 'audience' => Cast::string($row['audience'] ?? null),
            'starts_at' => self::time($row['starts_at'] ?? null), 'ends_at' => self::time($row['ends_at'] ?? null),
            'max_uses' => self::whole($row['max_uses'] ?? null), 'per_account_limit' => Cast::int($row['per_account_limit'] ?? null),
            'budget_vnd' => self::whole($row['budget_vnd'] ?? null), 'used_count' => Cast::int($row['used_count'] ?? null), 'used_vnd' => Cast::int($row['used_vnd'] ?? null),
            'held_count' => Cast::int($row['held_count'] ?? null), 'held_vnd' => Cast::int($row['held_vnd'] ?? null), 'benefits' => $benefits,
            'created_at' => self::time($row['created_at'] ?? null), 'updated_at' => self::time($row['updated_at'] ?? null),
        ];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function whole(mixed $value): ?int
    {
        return $value === null ? null : Cast::int($value);
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        return is_string($value) ? CarbonImmutable::parse($value)->utc() : null;
    }
}
