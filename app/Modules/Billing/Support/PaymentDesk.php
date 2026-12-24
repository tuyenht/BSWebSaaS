<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Billing\Gateways\SelfGateway;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The staff read of the orders paid by bank transfer (gateway `self`), for «Xác nhận tiền đã về»: the orders
 * waiting for their money, those paid, those whose time is over, and the money staff must settle by hand.
 * Every method asks `platform.billing.view` (or a super admin) first; recording money and settling it are the
 * Actions' (ConfirmPayment, ResolveAttention, ResolveAttentionItem), which ask `platform.billing.manage`.
 *
 *  - WAITING: open, or past its time to pay by at most ExpireBilling::LATE_DAYS days (a late transfer is still
 *    taken); CLOSED: cancelled, or past it by longer; PAID;
 *  - each list goes newest order first by keyset on the id, the cursor being the last row's ulid: 20 at a time,
 *    never an offset; what an order buys, the customer and the website's address come with a fixed number of
 *    queries;
 *  - counts stop at COUNT_MAX;
 *  - no bigint id leaves here: orders and items are named by their ulid. Times are UTC (CarbonImmutable).
 */
final readonly class PaymentDesk
{
    public const string WAITING = 'waiting';

    public const string PAID = 'paid';

    public const string CLOSED = 'closed';

    public const int PAGE = 20;

    /** A tab's count is exact up to this many. */
    public const int COUNT_MAX = 99;

    /** How many orders a transfer can be moved to are offered. */
    public const int TARGETS_MAX = 20;

    private const string ULID = '/\A[0-9A-HJKMNP-TV-Z]{26}\z/';

    /** A time as PostgreSQL writes it in UTC: the first part of review()'s cursor. */
    private const string AT = '/\A20[0-9]{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01]) [0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?\+00\z/';

    private const array COLUMNS = [
        'c.id', 'c.ulid', 'c.code', 'c.purpose', 'c.status', 'c.amount_vnd', 'c.received_vnd', 'c.gateway_ref', 'c.expires_at', 'c.paid_at',
        's.created_at as plan_made', 't.name as customer',
    ];

    public function __construct(private BillingAccess $access) {}

    /**
     * One page of the orders in $list matching $search (an order code or its beginning, the content of a
     * transfer holding it, or an amount in đồng with or without separators), after the order $after.
     *
     * @return array{rows: list<array{ulid: string, code: string, subject: string, term: string|null, customer: string, website: string|null, status: string, amount_vnd: int, received_vnd: int|null, reference: string|null, pay_until: CarbonImmutable, late_until: CarbonImmutable, paid_at: CarbonImmutable|null}>, next: string|null}
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function orders(User $actor, string $list, string $search = '', ?string $after = null): array
    {
        $this->access->authorizeView($actor);

        $query = self::in($list);
        if (! self::matching($query, $search)) {
            return ['rows' => [], 'next' => null];
        }
        if ($after !== null) {
            $cursor = preg_match(self::ULID, $after) === 1 ? DB::table('billing_checkouts')->where('ulid', $after)->value('id') : null;
            if ($cursor === null) {
                return ['rows' => [], 'next' => null];
            }
            $query->where('c.id', '<', $cursor);
        }
        $rows = $query->orderByDesc('c.id')->limit(self::PAGE + 1)->get(self::columns())->all();
        $more = count($rows) > self::PAGE;
        $orders = self::orderRows(array_slice($rows, 0, self::PAGE));

        return ['rows' => $orders, 'next' => $more ? $orders[self::PAGE - 1]['ulid'] : null];
    }

    /**
     * The order $ulid as a row of orders(), with what its transfer's content must say (null while no receiving
     * account is set); null when there is no such order paid by transfer.
     *
     * @return array{ulid: string, code: string, subject: string, term: string|null, customer: string, website: string|null, status: string, amount_vnd: int, received_vnd: int|null, reference: string|null, pay_until: CarbonImmutable, late_until: CarbonImmutable, paid_at: CarbonImmutable|null, content: string|null}|null
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function order(User $actor, string $ulid): ?array
    {
        $this->access->authorizeView($actor);

        $rows = preg_match(self::ULID, $ulid) === 1 ? self::orderRows(self::checkouts()->where('c.ulid', $ulid)->get(self::columns())->all()) : [];

        return $rows === [] ? null : [...$rows[0], 'content' => TransferAccount::current()?->contentFor($rows[0]['code'])];
    }

    /**
     * How many orders wait for their money and how many things wait for staff, each counted up to one more
     * than COUNT_MAX.
     *
     * @return array{waiting: int, review: int}
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function counts(User $actor): array
    {
        $this->access->authorizeView($actor);
        $review = DB::selectOne('select count(*) as n from (('.self::ITEMS.') union all ('.self::OVERPAID.') limit ?) q', [self::COUNT_MAX + 1]);

        return [
            'waiting' => DB::query()->fromSub(self::in(self::WAITING)->select('c.id')->limit(self::COUNT_MAX + 1), 'q')->count(),
            'review' => $review instanceof stdClass ? Cast::int($review->n) : 0,
        ];
    }

    /**
     * What waits for staff, newest first, PAGE at a time after $after (the `next` of the page before):
     *  - overpaid: an order paid with more than was due (`amount_vnd` is the excess); settled by ResolveAttention
     *    with `order`;
     *  - transfer: money not applied to its order (`amount_vnd` is what came, `reference` its bank reference,
     *    `status` the order's); settled by ResolveAttentionItem with `item`;
     *  - buyer_details: a paid order whose customer's invoice details could not be read; settled by
     *    RequestOriginalAfterAccountFix with `order`, once SaveBillingAccount put the details of `tenant` right.
     *
     * @return array{rows: list<array{key: string, kind: string, item: string|null, order: string, code: string, status: string, customer: string, tenant: string, amount_vnd: int, reference: string|null, at: CarbonImmutable}>, next: string|null}
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function review(User $actor, ?string $after = null): array
    {
        $this->access->authorizeView($actor);

        $where = '';
        $from = [];
        if ($after !== null) {
            // the place itself, not a row to look up: the last row of a page may be settled before the next is asked
            [$at, $key] = array_pad(explode('|', $after, 2), 2, '');
            if (preg_match(self::AT, $at) !== 1) {
                return ['rows' => [], 'next' => null];
            }
            $where = 'where (q.at, q.key) < (?::timestamptz, ?)';
            $from = [$at, $key];
        }
        $rows = self::reviewRows($where, $from, self::PAGE + 1);
        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return [
            'rows' => array_map(self::reviewRow(...), $rows),
            'next' => $more && $last !== null ? Cast::string($last->at).'|'.Cast::string($last->key) : null,
        ];
    }

    /**
     * One thing waiting for staff by its `key`; null once it is settled (or never was).
     *
     * @return array{key: string, kind: string, item: string|null, order: string, code: string, status: string, customer: string, tenant: string, amount_vnd: int, reference: string|null, at: CarbonImmutable}|null
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function waitingFor(User $actor, string $key): ?array
    {
        $this->access->authorizeView($actor);
        $row = self::reviewRows('where q.key = ?', [$key], 1)[0] ?? null;

        return $row === null ? null : self::reviewRow($row);
    }

    /**
     * The other orders of the same customer the transfer $itemUlid can pay: not paid or cancelled, and due
     * exactly what came in; the newest TARGETS_MAX. Whether one still takes it is ConfirmPayment's to say.
     *
     * @return list<array{ulid: string, code: string, subject: string, term: string|null, customer: string, website: string|null, status: string, amount_vnd: int, received_vnd: int|null, reference: string|null, pay_until: CarbonImmutable, late_until: CarbonImmutable, paid_at: CarbonImmutable|null}>
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function targets(User $actor, string $itemUlid): array
    {
        $this->access->authorizeView($actor);
        $item = DB::selectOne(<<<'SQL'
            select i.checkout_id, i.received_vnd, c.tenant_id
            from billing_attention_items i join billing_checkouts c on c.id = i.checkout_id
            where i.ulid = ? and i.kind = 'transfer' and i.resolved_at is null
            SQL, [$itemUlid]);
        if (! $item instanceof stdClass) {
            return [];
        }

        return self::orderRows(self::checkouts()->where('c.tenant_id', $item->tenant_id)->where('c.id', '<>', $item->checkout_id)
            ->whereIn('c.status', ['open', 'expired'])->where('c.amount_vnd', $item->received_vnd)
            ->orderByDesc('c.created_at')->orderByDesc('c.id')->limit(self::TARGETS_MAX)->get(self::columns())->all());
    }

    /** An amount in đồng as staff type it, with or without separators and «₫»; null when it is not one. */
    public static function amount(string $typed): ?int
    {
        $digits = preg_replace('/[\s\p{Z}\p{Cf}.,]+|(?:₫|đ|vnd|vnđ)\s*\z/iu', '', $typed);

        return is_string($digits) && preg_match('/\A[0-9]{1,18}\z/', $digits) === 1 ? (int) $digits : null;
    }

    /** Things waiting for staff kept as items: money not applied, and invoice details that cannot be read. */
    private const string ITEMS = <<<'SQL'
        select 'item:' || i.ulid as key, i.kind, i.ulid as item, i.checkout_id, coalesce(i.received_vnd, 0) as amount, i.bank_ref as reference, i.created_at as at
        from billing_attention_items i where i.resolved_at is null
        SQL;

    /** Orders paid with more than was due, the excess not given back yet. */
    private const string OVERPAID = <<<'SQL'
        select 'order:' || o.ulid as key, 'overpaid' as kind, null as item, o.id as checkout_id, o.received_vnd - o.amount_vnd as amount, o.gateway_ref as reference, o.applied_at as at
        from billing_checkouts o where o.attention = 'overpaid' and o.attention_resolved_at is null
        SQL;

    /**
     * @param  list<mixed>  $bindings
     * @return list<stdClass>
     */
    private static function reviewRows(string $where, array $bindings, int $limit): array
    {
        return array_values(array_filter(DB::select(
            'select q.*, c.ulid as order_ulid, c.code, c.status, case when q.kind = \'buyer_details\' then c.amount_vnd else q.amount end as shown, t.name as customer, t.ulid as tenant'
            .' from (('.self::ITEMS.') union all ('.self::OVERPAID.')) q join billing_checkouts c on c.id = q.checkout_id join tenants t on t.id = c.tenant_id '
            .$where.' order by q.at desc, q.key desc limit ?',
            [...$bindings, $limit],
        ), static fn (mixed $row): bool => $row instanceof stdClass));
    }

    /** @return array{key: string, kind: string, item: string|null, order: string, code: string, status: string, customer: string, tenant: string, amount_vnd: int, reference: string|null, at: CarbonImmutable} */
    private static function reviewRow(stdClass $row): array
    {
        return [
            'key' => Cast::string($row->key), 'kind' => Cast::string($row->kind), 'item' => Cast::stringOrNull($row->item),
            'order' => Cast::string($row->order_ulid), 'code' => Cast::string($row->code), 'status' => Cast::string($row->status),
            'customer' => Cast::string($row->customer), 'tenant' => Cast::string($row->tenant), 'amount_vnd' => Cast::int($row->shown),
            'reference' => Cast::stringOrNull($row->reference), 'at' => CarbonImmutable::parse(Cast::string($row->at)),
        ];
    }

    /** The orders paid by transfer, each with its customer and the subscription it is for. */
    private static function checkouts(): Builder
    {
        return DB::table('billing_checkouts as c')->join('tenants as t', 't.id', '=', 'c.tenant_id')
            ->leftJoin('subscriptions as s', 's.id', '=', 'c.subscription_id')->where('c.gateway', SelfGateway::KEY);
    }

    private static function in(string $list): Builder
    {
        $taken = CarbonImmutable::now()->subDays(ExpireBilling::LATE_DAYS);

        return match ($list) {
            self::PAID => self::checkouts()->where('c.status', 'paid'),
            self::CLOSED => self::checkouts()->where(static fn (Builder $q): Builder => $q->where('c.status', 'cancelled')
                ->orWhere(static fn (Builder $q): Builder => $q->whereIn('c.status', ['open', 'expired'])->where('c.expires_at', '<=', $taken))),
            default => self::checkouts()->whereIn('c.status', ['open', 'expired'])->where('c.expires_at', '>', $taken),
        };
    }

    /** Narrows $query to $search; false when no order can match it. */
    private static function matching(Builder $query, string $search): bool
    {
        $search = strtoupper(trim(preg_replace('/[\s\p{Z}\p{Cf}]+/u', ' ', $search) ?? ''));
        if ($search === '') {
            return true;
        }
        $words = explode(' ', $search);
        // the order code ends a transfer's content (TransferAccount::contentFor)
        $code = $words[count($words) - 1];
        $code = preg_match('/\A[A-Z0-9]{1,16}\z/', $code) === 1 ? $code : null;
        $amount = self::amount($search);
        if ($code === null && $amount === null) {
            return false;
        }
        $query->where(static function (Builder $q) use ($code, $amount): void {
            if ($amount !== null) {
                $q->orWhere('c.amount_vnd', $amount)->orWhere('c.received_vnd', $amount);
            }
            if ($code !== null) {
                $q->orWhere('c.code', 'like', $code.'%');
            }
        });

        return true;
    }

    /** @return list<Expression|string> */
    private static function columns(): array
    {
        return [...self::COLUMNS, DB::raw('(select d.hostname from domains d where d.site_id = c.site_id order by d.is_primary desc, d.id limit 1) as website')];
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return list<array{ulid: string, code: string, subject: string, term: string|null, customer: string, website: string|null, status: string, amount_vnd: int, received_vnd: int|null, reference: string|null, pay_until: CarbonImmutable, late_until: CarbonImmutable, paid_at: CarbonImmutable|null}>
     */
    private static function orderRows(array $rows): array
    {
        $rows = array_values(array_filter($rows, static fn (mixed $row): bool => $row instanceof stdClass));
        $subjects = OrderSubject::of(array_map(static fn (stdClass $r): int => Cast::int($r->id), $rows));

        return array_map(static function (stdClass $r) use ($subjects): array {
            $subject = $subjects[Cast::int($r->id)] ?? ['title' => '', 'term' => null];
            $until = $r->purpose === 'new' && $r->plan_made !== null
                ? FirstPayment::deadline($r->expires_at, $r->plan_made)
                : CarbonImmutable::parse(Cast::string($r->expires_at));

            return [
                'ulid' => Cast::string($r->ulid), 'code' => Cast::string($r->code), 'subject' => $subject['title'], 'term' => $subject['term'],
                'customer' => Cast::string($r->customer), 'website' => Cast::stringOrNull($r->website), 'status' => Cast::string($r->status),
                'amount_vnd' => Cast::int($r->amount_vnd), 'received_vnd' => $r->received_vnd === null ? null : Cast::int($r->received_vnd),
                'reference' => Cast::stringOrNull($r->gateway_ref), 'pay_until' => $until, 'late_until' => $until->addDays(ExpireBilling::LATE_DAYS),
                'paid_at' => $r->paid_at === null ? null : CarbonImmutable::parse(Cast::string($r->paid_at)),
            ];
        }, $rows);
    }
}
