<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\ApplyPaidCheckout;
use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Billing\Gateways\SelfGateway;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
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
 *  - WAITING: not paid, and past its time to pay by at most ExpireBilling::LATE_DAYS days, and for an order that
 *    takes late money (a first plan's, one of services) ExpireBilling::CONFIRM_DAYS more, so staff still find there
 *    the order a transfer of its last evening is for; a renewal whatever its age, as it is paid as long as its plan waits for that period (whatever ends the wait cancels it: RollPeriod,
 *    OpenRenewal, CancelSubscription, a change of the plan). CLOSED: cancelled, or, but for a renewal, past its
 *    time by longer. PAID;
 *  - `late_until`: until when money received after the time to pay counts as late money (lateUntil()), the last an
 *    order of services or a first plan takes (ConfirmPayment). None for a change of a running plan (`late_until` = `pay_until`):
 *    only money the bank received in time pays it (ApplyPaidCheckout::changeStillFits), and it waits as long for
 *    staff to confirm such money. For a first plan never into its last days, kept for staff to confirm
 *    (FirstPayment::lateUntil). None either for a renewal: it is paid as long as its plan waits, with no date to
 *    promise;
 *  - each list goes newest first and grows by PAGE rows at a time, to PAGES_MAX pages, never by an offset; what
 *    an order buys, the customer and the website's address come with a fixed number of queries;
 *  - counts stop at COUNT_MAX;
 *  - no bigint id leaves here: orders and items are named by their ulid. Times are UTC (CarbonImmutable).
 */
final readonly class PaymentDesk
{
    public const string WAITING = 'waiting';

    public const string PAID = 'paid';

    public const string CLOSED = 'closed';

    public const int PAGE = 20;

    /** The most pages one list shows; an order further down is found by its code or amount. */
    public const int PAGES_MAX = 50;

    /** A tab's count is exact up to this many. */
    public const int COUNT_MAX = 99;

    /** How many orders a transfer can be moved to are offered. */
    public const int TARGETS_MAX = 20;

    /**
     * An amount in đồng as staff type it or copy it from a statement, for amount() and, printed as it is, for the
     * dialog in the browser (flags `iu` in both): digits, or groups of three after one kind of separator (dot,
     * comma, space, no-break space); then perhaps `.00` or `,00`, a sign the groups do not use; then perhaps the
     * currency. Groups 1 (with separators) or 3 (without) hold the đồng, at most 18 digits.
     */
    public const string AMOUNT = '^[\p{Z}\p{Cc}\p{Cf}]*(?:([0-9]{1,3}([., '."\u{A0}\u{202F}".'])[0-9]{3}(?:\2[0-9]{3}){0,4})(?:(?!\2)[.,]00)?|([0-9]{1,18})(?:[.,]00)?)'
        .'[\p{Z}\p{Cc}\p{Cf}]*(?:(?:₫|đ|vnd|vnđ)[\p{Z}\p{Cc}\p{Cf}]*)?$';

    private const string ULID = '/\A[0-9A-HJKMNP-TV-Z]{26}\z/';

    private const array COLUMNS = [
        'c.id', 'c.ulid', 'c.code', 'c.purpose', 'c.status', 'c.amount_vnd', 'c.received_vnd', 'c.gateway_ref', 'c.expires_at', 'c.paid_at',
        's.created_at as plan_made', 't.name as customer',
    ];

    public function __construct(private BillingAccess $access) {}

    /**
     * The first $pages pages of the orders in $list matching $search (an order code or its beginning, the
     * content of a transfer holding it, or an amount amount() reads), and whether more follow.
     *
     * @return array{rows: list<array{ulid: string, code: string, subject: string, term: string|null, customer: string, website: string|null, status: string, amount_vnd: int, received_vnd: int|null, reference: string|null, pay_until: CarbonImmutable, late_until: CarbonImmutable, paid_at: CarbonImmutable|null}>, more: bool}
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function orders(User $actor, string $list, string $search = '', int $pages = 1): array
    {
        $this->access->authorizeView($actor);

        $query = self::in($list);
        if (! self::matching($query, $search)) {
            return ['rows' => [], 'more' => false];
        }
        $size = self::size($pages);
        $rows = $query->orderByDesc('c.id')->limit($size + 1)->get(self::columns())->all();

        return ['rows' => self::orderRows(array_slice($rows, 0, $size)), 'more' => count($rows) > $size];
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
     * The first $pages pages of what waits for staff, newest first, and whether more follow:
     *  - overpaid: an order paid with more than was due (`amount_vnd` is the excess); settled by ResolveAttention
     *    with `order`;
     *  - transfer: money not applied to its order (`amount_vnd` is what came, `reference` its bank reference,
     *    `status` the order's); settled by ResolveAttentionItem with `item`;
     *  - buyer_details: a paid order whose customer's invoice details could not be read; settled by
     *    RequestOriginalAfterAccountFix with `order`, once SaveBillingAccount put the details of `tenant` right.
     *
     * @return array{rows: list<array{key: string, kind: string, item: string|null, order: string, code: string, status: string, customer: string, tenant: string, amount_vnd: int, reference: string|null, at: CarbonImmutable}>, more: bool}
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function review(User $actor, int $pages = 1): array
    {
        $this->access->authorizeView($actor);
        $size = self::size($pages);
        $rows = self::reviewRows('', [], $size + 1);

        return ['rows' => array_map(self::reviewRow(...), array_slice($rows, 0, $size)), 'more' => count($rows) > $size];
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

    /**
     * Until when, by the bank's time, money received after an order's time to pay ($expiresAt, as the database
     * writes it) is still money for that order: to the end, in Vietnam, of the ExpireBilling::LATE_DAYS-th day
     * after it. Staff and customers are told that day, so all of it counts. A first plan's: FirstPayment::lateUntil().
     */
    public static function lateUntil(mixed $expiresAt): CarbonImmutable
    {
        return CarbonImmutable::parse(Cast::string($expiresAt))->setTimezone(SiteTime::DEFAULT_ZONE)
            ->addDays(ExpireBilling::LATE_DAYS)->endOfDay()->utc();
    }

    private static function size(int $pages): int
    {
        return self::PAGE * min(max(1, $pages), self::PAGES_MAX);
    }

    /** The amount in đồng $typed says (AMOUNT); null when it is not one, a part of a đồng included. */
    public static function amount(string $typed): ?int
    {
        if (preg_match('/'.self::AMOUNT.'/Diu', $typed, $read) !== 1) {
            return null;
        }

        return (int) preg_replace('/[^0-9]+/', '', $read[1] !== '' ? $read[1] : $read[3]);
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
        // an order whose time to pay ended before $taken is past its late days (lateUntil()), before $confirmed past
        // the days staff have to confirm late money too; a renewal waits on all the same
        $taken = CarbonImmutable::now(SiteTime::DEFAULT_ZONE)->startOfDay()->subDays(ExpireBilling::LATE_DAYS)->utc();
        $confirmed = CarbonImmutable::now(SiteTime::DEFAULT_ZONE)->startOfDay()->subDays(ExpireBilling::LATE_DAYS + ExpireBilling::CONFIRM_DAYS)->utc();
        $over = static fn (Builder $q): Builder => $q->where('c.purpose', '<>', 'renew')->where(static fn (Builder $q): Builder => $q
            ->where('c.expires_at', '<', $confirmed)
            ->orWhere(static fn (Builder $q): Builder => $q->where('c.expires_at', '<', $taken)->whereIn('c.purpose', ApplyPaidCheckout::CHANGES)));

        return match ($list) {
            self::PAID => self::checkouts()->where('c.status', 'paid'),
            self::CLOSED => self::checkouts()->where(static fn (Builder $q): Builder => $q->where('c.status', 'cancelled')
                ->orWhere(static fn (Builder $q): Builder => $q->whereIn('c.status', ['open', 'expired'])->where($over))),
            default => self::checkouts()->whereIn('c.status', ['open', 'expired'])->whereNot($over),
        };
    }

    /** Narrows $query to $search; false when no order can match it. */
    private static function matching(Builder $query, string $search): bool
    {
        $amount = self::amount($search);
        $search = strtoupper(trim(preg_replace('/[\s\p{Z}\p{Cf}]+/u', ' ', $search) ?? ''));
        if ($search === '') {
            return true;
        }
        $words = explode(' ', $search);
        // the order code ends a transfer's content (TransferAccount::contentFor)
        $code = $words[count($words) - 1];
        $code = preg_match('/\A[A-Z0-9]{1,16}\z/', $code) === 1 ? $code : null;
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
            $own = CarbonImmutable::parse(Cast::string($r->expires_at));
            // a first plan's order takes no money in the last days of its plan, kept for staff to confirm, late days included
            $first = $r->purpose === 'new' && $r->plan_made !== null;
            $until = $first ? FirstPayment::deadline($r->expires_at, $r->plan_made) : $own;

            return [
                'ulid' => Cast::string($r->ulid), 'code' => Cast::string($r->code), 'subject' => $subject['title'], 'term' => $subject['term'],
                'customer' => Cast::string($r->customer), 'website' => Cast::stringOrNull($r->website), 'status' => Cast::string($r->status),
                'amount_vnd' => Cast::int($r->amount_vnd), 'received_vnd' => $r->received_vnd === null ? null : Cast::int($r->received_vnd),
                'reference' => Cast::stringOrNull($r->gateway_ref), 'pay_until' => $until,
                'late_until' => match (true) {
                    $r->purpose === 'renew', in_array($r->purpose, ApplyPaidCheckout::CHANGES, true) => $until,
                    $first => FirstPayment::lateUntil($r->expires_at, $r->plan_made),
                    default => self::lateUntil($r->expires_at),
                },
                'paid_at' => $r->paid_at === null ? null : CarbonImmutable::parse(Cast::string($r->paid_at)),
            ];
        }, $rows);
    }
}
