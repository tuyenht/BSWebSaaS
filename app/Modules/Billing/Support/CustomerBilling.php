<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\ApplyPaidCheckout;
use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Billing\Gateways\SelfGateway;
use App\Modules\Billing\Gateways\VietQrPayload;
use App\Modules\Billing\Policies\CustomerBillingPolicy;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Billing\TransferInstructions;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The website side's read of what the customer pays (billing-pricing-spec §12.7 c, §8 item 11): the current
 * website's orders (billing_checkouts), their lines, their e-invoices and how to pay one, and who the
 * customer's invoices are made out to. Where the first plan's payment stands, which every member may be told,
 * is FirstPayment's. billing_checkouts carries a site_id with NO row-level security (the exception the owner
 * signed 08/12/2026), and einvoices and the lines have no site_id at all, so this class is what keeps one
 * customer from reading another's:
 *
 *  - the reader holds `billing.manage` on the current website (CustomerBillingPolicy); no website context,
 *    no read;
 *  - every query names the current website's customer AND the website itself: `tenant_id = ?` and
 *    `site_id = ?`, both read from the current site, never from the caller. One read crosses websites,
 *    waitingOrder(): the customer's account owner, and nobody else, reads the order of the customer's
 *    website that waits for its first payment from any of its websites (the admin of a waiting website may
 *    be closed); its website is found by the current website's customer, then read by the same two ids;
 *  - an order ulid or code, or an invoice ulid, is looked up only inside that filter: another customer's
 *    reference is simply not found (null), the same answer as a reference that does not exist;
 *  - lines and invoices are read only through their order, the filter repeated on it (no bigint id is
 *    taken from the caller or handed back);
 *  - the buyer (billing_accounts) is the customer's, one for all its websites: it is found by the current
 *    website's customer alone.
 *
 * Lists go newest first by keyset on (created_at, id), the order of billing_checkouts_site_index, with the
 * last row's ulid as the cursor; only the columns a customer reads are selected. Orders of the whole account
 * (no site_id: AI packs) are not shown here; they come with what first sells them. Times are UTC
 * (CarbonImmutable): the caller shows them in Vietnam's time, the clock an order's time to pay is counted on.
 *
 * @phpstan-type OrderRow array{ulid: string, code: string, purpose: string, cycle: string|null, net_vnd: int, vat_vnd: int, amount_vnd: int, status: string, expires_at: CarbonImmutable, paid_at: CarbonImmutable|null, created_at: CarbonImmutable, cancelled_at: CarbonImmutable|null, received_vnd: int|null, overpaid_vnd: int|null, title: string, term: string|null, standing: OrderStanding, late_until: CarbonImmutable|null, again_after: CarbonImmutable|null}
 * @phpstan-type OrderDetail array{order: OrderRow, lines: list<array{label: string, quantity: int, unit_price_vnd: int, discount_vnd: int, net_vnd: int, tax_code: string, vat_rate_bp: int, promotion_vnd: int}>, invoices: list<array{ulid: string, kind: string, replaces: string|null, status: string, series: string|null, number: int|null, issued_at: CarbonImmutable|null, lookup_code: string|null, lookup_url: string|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null}>}
 * @phpstan-type Payment array{ulid: string, code: string, amount_vnd: int, expires_at: CarbonImmutable, late: bool, late_until: CarbonImmutable|null, transfer: array{to: TransferInstructions, qr_text: string, qr_svg: string}|null}
 */
final readonly class CustomerBilling
{
    public const int PAGE = 20;

    /** The most rows one read of a list gives: a page that grows reads all it shows again in one query. */
    public const int MAX_PAGE = 500;

    /** A ulid as the app writes it, and an order code (billing_checkouts_code_check). */
    private const string ULID = '/\A[0-9A-HJKMNP-TV-Z]{26}\z/';

    private const string ORDER_CODE = '/\A[A-Z0-9]{6,16}\z/';

    private const array ORDER_COLUMNS = [
        'c.id', 'c.ulid', 'c.code', 'c.purpose', 'c.cycle', 'c.net_vnd', 'c.vat_vnd', 'c.amount_vnd', 'c.status', 'c.expires_at', 'c.paid_at', 'c.created_at', 's.created_at as plan_made',
        'c.received_vnd', 'c.attention', 'c.attention_resolved_at', 'c.updated_at',
        'c.gateway', 'c.subscription_id', 's.status as plan_status',
    ];

    public function __construct(private BillingAccounts $accounts, private SupportSession $support) {}

    /**
     * The current website's orders, newest first, $limit at a time (1–500); $after is the ulid of the last
     * order of the page before (the `next` of that page). A cursor that is not one of these orders gives an
     * empty page.
     *
     * In each order (order() too): `title` is what it buys and `term` the period it pays for (OrderSubject); `received_vnd` what came in for a paid one, and
     * `overpaid_vnd` how much of that is over what was due, until staff have settled it; `cancelled_at` is null
     * for a cancelled order touched since (money that came in after), whose own time is not kept. `standing` is
     * where it stands now, and `late_until` until when it takes money (as payment()). `again_after`, of a first plan's
     * order that waits: the moment after whose day a new one is taken (FirstPayment::orderAgainAfter); null while one
     * is taken now, and for any other order.
     *
     * @return array{rows: list<OrderRow>, next: string|null}
     *
     * @throws AuthorizationException without billing.manage on the current website, or with no website context
     */
    public function orders(User $actor, ?string $after = null, int $limit = self::PAGE): array
    {
        [$tenantId, $siteId] = $this->scope($actor);
        $limit = max(1, min(self::MAX_PAGE, $limit));

        $query = self::withPlan(self::checkouts($tenantId, $siteId))->select(self::ORDER_COLUMNS)
            ->orderByDesc('c.created_at')->orderByDesc('c.id')->limit($limit + 1);
        if ($after !== null) {
            $cursor = preg_match(self::ULID, $after) === 1
                ? self::checkouts($tenantId, $siteId)->where('c.ulid', $after)->first(['c.created_at', 'c.id'])
                : null;
            if ($cursor === null) {
                return ['rows' => [], 'next' => null];
            }
            $query->whereRaw('(c.created_at, c.id) < (?::timestamptz, ?::bigint)', [Cast::string($cursor->created_at), Cast::int($cursor->id)]);
        }

        $found = $query->get();
        $subjects = OrderSubject::of(array_values($found->map(static fn (object $o): int => Cast::int($o->id ?? null))->all()));
        $payable = self::payable(array_values($found->all()));
        $rows = array_values(array_map(static fn (object $o): array => self::orderRow($o, $subjects, $payable), $found->all()));
        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $next = $rows[$limit - 1]['ulid'];
        }

        return ['rows' => $rows, 'next' => $next];
    }

    /**
     * One order of the current website by its ulid or its order code (as the customer types it, any case),
     * with its lines and its e-invoices; null when the website has no such order.
     *
     * @return OrderDetail|null
     *
     * @throws AuthorizationException without billing.manage on the current website, or with no website context
     */
    public function order(User $actor, string $reference): ?array
    {
        [$tenantId, $siteId] = $this->scope($actor);

        return self::detail($tenantId, $siteId, $reference);
    }

    /**
     * The order of the website of the current website's customer that waits for its first payment, whichever of
     * the customer's websites is the current one: that website (its reference, name, address and status), the order
     * with its lines, and how to pay it (as payment() gives it). $reference (the order's ulid or code) null:
     * the one waiting, whatever its reference (a customer has one such website at a time). Only for the
     * customer's account owner, signed in himself. `ending`: no new order is taken for that website until its plan is
     * given up (the order's `again_after`); the one that waits may still be to be paid, as its own dates tell.
     *
     * Null when no website of this customer has such an order: another customer's, one paid or cancelled, one
     * of a website in the trash and one that does not exist are answered the same.
     *
     * @return array{site: array{ulid: string, name: string, address: string|null, status: string}, order: OrderRow, lines: list<array{label: string, quantity: int, unit_price_vnd: int, discount_vnd: int, net_vnd: int, tax_code: string, vat_rate_bp: int, promotion_vnd: int}>, payment: Payment|null, ending: bool}|null
     *
     * @throws AuthorizationException without billing.manage on the current website, with no website context, for anyone but the account owner, or in a support session
     */
    public function waitingOrder(User $actor, ?string $reference = null): ?array
    {
        $tenantId = $this->ownedBy($actor);
        $waiting = self::firstPlans($tenantId)
            ->leftJoin('domains as d', static fn (JoinClause $join): JoinClause => $join->on('d.site_id', '=', 'w.id')->where('d.is_primary', true));
        if ($reference !== null) {
            $named = self::reference($reference);
            if ($named === null) {
                return null;
            }
            $waiting->where($named[0], $named[1]);
        }
        $row = $waiting->orderByDesc('c.created_at')->orderByDesc('c.id')
            ->first(['c.ulid as checkout', 'w.id', 'w.ulid', 'w.name', 'w.status', 'd.hostname']);
        if ($row === null) {
            return null;
        }

        [$siteId, $checkout] = [Cast::int($row->id), Cast::string($row->checkout)];
        $detail = self::detail($tenantId, $siteId, $checkout);
        if ($detail === null) {
            return null;
        }

        return [
            'site' => ['ulid' => Cast::string($row->ulid), 'name' => Cast::string($row->name), 'address' => self::text($row->hostname), 'status' => Cast::string($row->status)],
            'order' => $detail['order'], 'lines' => $detail['lines'], 'payment' => self::howToPay($tenantId, $siteId, $checkout),
            'ending' => $detail['order']['again_after'] !== null,
        ];
    }

    /**
     * The moment after whose day the customer can order again, when the order that waits for its website's first
     * payment is past its time to pay and no new one is taken (waitingOrder()'s `ending`): in one read of the orders.
     * Null when none waits, when that order is still to be paid, and when a new one is taken for its website now.
     *
     * @throws AuthorizationException as waitingOrder()
     */
    public function waitingEnds(User $actor): ?CarbonImmutable
    {
        $row = self::firstPlans($this->ownedBy($actor))->orderByDesc('c.created_at')->orderByDesc('c.id')
            ->first(['c.status', 'c.expires_at', 's.created_at as plan_made']);

        return $row === null || FirstPayment::stillToPay(Cast::string($row->status), $row->expires_at, $row->plan_made)
            ? null : FirstPayment::orderAgainAfter($row->plan_made);
    }

    /** The orders of customer $tenantId that wait for the first payment of a website's plan: `s` the plan, `c` the order, `w` the website. */
    private static function firstPlans(int $tenantId): Builder
    {
        return DB::table('subscriptions as s')
            ->join('billing_checkouts as c', 'c.subscription_id', '=', 's.id')
            ->join('sites as w', 'w.id', '=', 's.site_id')
            ->where('s.tenant_id', $tenantId)->where('s.kind', 'plan')->where('s.status', 'pending')
            ->where('c.tenant_id', $tenantId)->whereColumn('c.site_id', 's.site_id')
            ->where('c.purpose', 'new')->whereIn('c.status', ['open', 'expired'])
            ->where('w.tenant_id', $tenantId)->whereNull('w.deleted_at');
    }

    /**
     * The order $reference of a website of the current website's customer, for that website's first plan, once it
     * is paid or cancelled: which of the two, and the website. Null and refused as waitingOrder() is.
     *
     * @return array{paid: bool, name: string, address: string|null, status: string}|null
     *
     * @throws AuthorizationException as waitingOrder()
     */
    public function endedOrder(User $actor, string $reference): ?array
    {
        $tenantId = $this->ownedBy($actor);
        $named = self::reference($reference);
        $row = $named === null ? null : DB::table('billing_checkouts as c')->join('sites as w', 'w.id', '=', 'c.site_id')
            ->leftJoin('domains as d', static fn (JoinClause $join): JoinClause => $join->on('d.site_id', '=', 'w.id')->where('d.is_primary', true))
            ->where('c.tenant_id', $tenantId)->where('c.purpose', 'new')->whereIn('c.status', ['paid', 'cancelled'])->where($named[0], $named[1])
            ->where('w.tenant_id', $tenantId)->whereNull('w.deleted_at')->first(['c.status as ended', 'w.name', 'w.status', 'd.hostname']);

        return $row === null ? null : ['paid' => $row->ended === 'paid', 'name' => Cast::string($row->name), 'address' => self::text($row->hostname), 'status' => Cast::string($row->status)];
    }

    /**
     * The current website's customer (its id), for its account owner, signed in himself.
     *
     * @throws AuthorizationException
     */
    private function ownedBy(User $actor): int
    {
        [$tenantId] = $this->scope($actor);
        $this->support->forbid();
        $owner = DB::table('tenants')->where('id', $tenantId)->whereNull('deleted_at')->value('owner_user_id');
        if (! is_numeric($owner) || (int) $owner !== Cast::int($actor->getKey())) {
            throw new AuthorizationException;
        }

        return $tenantId;
    }

    /** @return OrderDetail|null order $reference of this customer's website, with its lines and e-invoices */
    private static function detail(int $tenantId, int $siteId, string $reference): ?array
    {
        $named = self::named($tenantId, $siteId, $reference);
        $row = $named === null ? null : self::withPlan($named)->first(self::ORDER_COLUMNS);
        if ($row === null) {
            return null;
        }
        $checkoutId = Cast::int($row->id);

        $lines = array_values(self::checkouts($tenantId, $siteId)->where('c.id', $checkoutId)
            ->join('billing_checkout_lines as l', 'l.checkout_id', '=', 'c.id')
            ->orderBy('l.id')
            ->get(['l.label', 'l.quantity', 'l.unit_price_vnd', 'l.discount_vnd', 'l.net_vnd', 'l.tax_code', 'l.vat_rate_bp', 'l.promotion_discount_vnd'])
            ->map(static fn (object $l): array => [
                'label' => Cast::string($l->label),
                'quantity' => Cast::int($l->quantity),
                'unit_price_vnd' => Cast::int($l->unit_price_vnd),
                'discount_vnd' => Cast::int($l->discount_vnd),
                'net_vnd' => Cast::int($l->net_vnd),
                'tax_code' => Cast::string($l->tax_code),
                'vat_rate_bp' => Cast::int($l->vat_rate_bp),
                'promotion_vnd' => Cast::int($l->promotion_discount_vnd),    // the part of discount_vnd a promotion gave
            ])->all());

        $invoices = array_values(array_map(self::invoiceRow(...), self::invoices($tenantId, $siteId)->where('c.id', $checkoutId)->orderBy('e.id')->get(self::invoiceColumns())->all()));

        return ['order' => self::orderRow($row, OrderSubject::of([$checkoutId]), self::payable([$row])), 'lines' => $lines, 'invoices' => $invoices];
    }

    /**
     * One e-invoice of the current website's orders by its ulid, with the order it belongs to; null when no
     * order of the website has it.
     *
     * @return array{invoice: array{ulid: string, kind: string, replaces: string|null, status: string, series: string|null, number: int|null, issued_at: CarbonImmutable|null, lookup_code: string|null, lookup_url: string|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null}, order_ulid: string, order_code: string}|null
     *
     * @throws AuthorizationException without billing.manage on the current website, or with no website context
     */
    public function invoice(User $actor, string $invoiceUlid): ?array
    {
        [$tenantId, $siteId] = $this->scope($actor);

        $invoiceUlid = strtoupper(trim($invoiceUlid));
        if (preg_match(self::ULID, $invoiceUlid) !== 1) {
            return null;
        }

        $row = self::invoices($tenantId, $siteId)->where('e.ulid', $invoiceUlid)
            ->first([...self::invoiceColumns(), 'c.ulid as order_ulid', 'c.code as order_code']);
        if ($row === null) {
            return null;
        }

        return ['invoice' => self::invoiceRow($row), 'order_ulid' => Cast::string($row->order_ulid), 'order_code' => Cast::string($row->order_code)];
    }

    /**
     * The e-invoices of the current website's orders, those of the newest order first and the newest invoice of
     * an order before the ones it replaces, without a replacement or an adjustment that failed or was withdrawn: it
     * is never tried again (RetryInvoice), so it will not exist; $limit at a time (1–500); $after is the ulid of
     * the last invoice of the page before (its `next`). `replaces_number` is the number of the invoice one replaces or adjusts.
     *
     * @return array{rows: list<array{invoice: array{ulid: string, kind: string, replaces: string|null, status: string, series: string|null, number: int|null, issued_at: CarbonImmutable|null, lookup_code: string|null, lookup_url: string|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null}, replaces_number: int|null, order_code: string}>, next: string|null}
     *
     * @throws AuthorizationException without billing.manage on the current website, or with no website context
     */
    public function invoiceList(User $actor, ?string $after = null, int $limit = self::PAGE): array
    {
        [$tenantId, $siteId] = $this->scope($actor);
        $limit = max(1, min(self::MAX_PAGE, $limit));

        $query = self::invoices($tenantId, $siteId)
            ->where(static fn (Builder $e): Builder => $e->where('e.status', '<>', 'failed')->orWhere('e.kind', 'original'))
            ->orderByDesc('c.created_at')->orderByDesc('c.id')->orderByDesc('e.id')->limit($limit + 1);
        if ($after !== null) {
            $cursor = preg_match(self::ULID, $after) === 1
                ? self::invoices($tenantId, $siteId)->where('e.ulid', $after)->first(['c.created_at', 'c.id', 'e.id as invoice_id'])
                : null;
            if ($cursor === null) {
                return ['rows' => [], 'next' => null];
            }
            // the first bound is the one billing_checkouts_site_index serves; the second settles within an order
            $at = [Cast::string($cursor->created_at), Cast::int($cursor->id)];
            $query->whereRaw('(c.created_at, c.id) <= (?::timestamptz, ?::bigint)', $at)
                ->whereRaw('(c.created_at, c.id, e.id) < (?::timestamptz, ?::bigint, ?::bigint)', [...$at, Cast::int($cursor->invoice_id)]);
        }

        $rows = array_values(array_map(static fn (object $row): array => [
            'invoice' => self::invoiceRow($row),
            'replaces_number' => is_numeric($row->replaces_number ?? null) ? (int) $row->replaces_number : null,
            'order_code' => Cast::string($row->order_code ?? null),
        ], $query->get([...self::invoiceColumns(), 'r.number as replaces_number', 'c.code as order_code'])->all()));
        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $next = $rows[$limit - 1]['invoice']['ulid'];
        }

        return ['rows' => $rows, 'next' => $next];
    }

    /**
     * How to pay an order of the current website that waits for its transfer, by its ulid or its order code:
     * the amount, until when (late once that has passed; the same moment orders() and order() give), and the
     * transfer: the receiving account set now, the content staff know the order by, the VietQR text and its
     * image. `transfer` is null while no receiving account is set.
     *
     * Null when the website has no such order and when a transfer sent now would not pay it: it is paid or
     * cancelled, is paid through a gateway of its own, or is one ConfirmPayment would leave to staff (a plan
     * change past its time to pay, a renewal of a period gone by). So nobody is shown where to send money that
     * would buy nothing.
     *
     * `late_until`: as lateUntil(), null for a renewal.
     *
     * @return Payment|null
     *
     * @throws AuthorizationException without billing.manage on the current website, or with no website context
     */
    public function payment(User $actor, string $reference): ?array
    {
        [$tenantId, $siteId] = $this->scope($actor);

        return self::howToPay($tenantId, $siteId, $reference);
    }

    /** @return Payment|null how to pay order $reference of this customer's website (payment()) */
    private static function howToPay(int $tenantId, int $siteId, string $reference): ?array
    {
        $named = self::named($tenantId, $siteId, $reference);
        $row = $named === null ? null : self::withPlan($named)
            ->first(['c.id', 'c.ulid', 'c.code', 'c.purpose', 'c.amount_vnd', 'c.status', 'c.gateway', 'c.expires_at', 'c.subscription_id', 's.status as plan_status', 's.created_at as plan_made']);
        if ($row === null || self::payable([$row]) === []) {
            return null;
        }

        $code = Cast::string($row->code);
        $amount = Cast::int($row->amount_vnd);
        $expiresAt = self::payUntil($row);
        $account = TransferAccount::current();
        $transfer = null;
        if ($account !== null) {
            $to = new TransferInstructions($account->bankBin, $account->accountNumber, $account->accountName, $amount, $account->contentFor($code));
            $text = VietQrPayload::forTransfer($to);
            $transfer = ['to' => $to, 'qr_text' => $text, 'qr_svg' => TransferQr::svg($text)];
        }

        return [
            'ulid' => Cast::string($row->ulid), 'code' => $code, 'amount_vnd' => $amount, 'expires_at' => $expiresAt,
            'late' => $expiresAt->lessThanOrEqualTo(CarbonImmutable::now()), 'late_until' => self::lateUntil($row), 'transfer' => $transfer,
        ];
    }

    /**
     * Whether the menu of the current website leads $actor to its payments: who may read them, once there is
     * something to pay (customers may open an order, or the website has one). The menu is drawn on every
     * settings page, so this asks at most two queries: the permission, then the switch and the orders in one.
     */
    public function onMenu(User $actor): bool
    {
        $current = app(CurrentSite::class);
        if (! $current->hasId() || ! Gate::forUser($actor)->allows('view', self::class)) {
            return false;
        }

        // the orders of this website, under the customer it belongs to: checkouts() with both ids read in place
        $orders = DB::table('billing_checkouts as c')->join('sites as w', 'w.id', '=', 'c.site_id')
            ->where('w.id', $current->id())->where('c.site_id', $current->id())->whereColumn('c.tenant_id', 'w.tenant_id');

        return CheckoutSwitch::on()->selectRaw('1')->unionAll($orders->selectRaw('1'))->exists();
    }

    /**
     * Who the current website's customer has its invoices made out to; null when it has not said yet. One
     * buyer for all the customer's websites (SaveBillingAccount::forCustomer() changes it).
     *
     * @return array{buyer_kind: string, buyer_name: string, tax_code: string|null, address: string|null, invoice_email: string, updated_at: CarbonImmutable}|null
     *
     * @throws AuthorizationException without billing.manage on the current website, or with no website context
     */
    public function buyer(User $actor): ?array
    {
        [$tenantId] = $this->scope($actor);

        return $this->accounts->ofCustomer($tenantId);
    }

    /**
     * Those of $orders (read with their plan) a transfer sent now would be applied to: they wait for their money
     * at our own account, and it fits by the rules ConfirmPayment applies it with. Of the orders on no
     * subscription only one of services is applied (ApplyPaidCheckout). A first plan and an order of services take
     * money to the end of their late days. At most three queries, however many orders.
     *
     * @param  list<object>  $orders
     * @return array<int, true> by checkout id
     */
    private static function payable(array $orders): array
    {
        $now = CarbonImmutable::now();
        $payable = [];
        $renewals = [];
        $changes = [];
        foreach ($orders as $row) {
            if (! in_array($row->status ?? null, ['open', 'expired'], true) || ($row->gateway ?? null) !== SelfGateway::KEY) {
                continue;
            }
            $id = Cast::int($row->id ?? null);
            $purpose = $row->purpose ?? null;
            if (($row->subscription_id ?? null) === null) {
                $payable += $purpose === 'service' && $now->lessThanOrEqualTo(PaymentDesk::lateUntil($row->expires_at ?? null)) ? [$id => true] : [];
            } elseif ($purpose === 'new') {
                $payable += ($row->plan_status ?? null) === 'pending'
                    && $now->lessThanOrEqualTo(FirstPayment::lateUntil($row->expires_at ?? null, $row->plan_made ?? null)) ? [$id => true] : [];
            } elseif ($purpose === 'renew') {
                $renewals[] = $id;
            } else {
                $changes[$id] = Cast::int($row->subscription_id);
            }
        }

        $changes = array_intersect_key($changes, array_flip(ApplyPaidCheckout::changesStillFitting(array_keys($changes), $now)));
        $changes = array_diff($changes, RenewalCheckouts::nextPaidAmong(array_values(array_unique($changes))));

        return $payable + array_fill_keys([...RenewalCheckouts::stillFitting($renewals), ...array_keys($changes)], true);
    }

    /**
     * The current website and its customer, once the actor may read them.
     *
     * @return array{int, int} [tenant id, site id]
     *
     * @throws AuthorizationException
     */
    private function scope(User $actor): array
    {
        $current = app(CurrentSite::class);
        if (! $current->hasId()) {
            throw new AuthorizationException;
        }
        Gate::forUser($actor)->authorize('view', self::class);

        $siteId = $current->id();
        $tenantId = DB::table('sites')->where('id', $siteId)->value('tenant_id');
        if (! is_numeric($tenantId)) {
            throw new AuthorizationException;
        }

        return [(int) $tenantId, $siteId];
    }

    /** The orders of this customer's website: every read starts here. */
    private static function checkouts(int $tenantId, int $siteId): Builder
    {
        return DB::table('billing_checkouts as c')->where('c.tenant_id', $tenantId)->where('c.site_id', $siteId);
    }

    /** The orders of $orders, each with the subscription it is for (an order of services has none). */
    private static function withPlan(Builder $orders): Builder
    {
        return $orders->leftJoin('subscriptions as s', 's.id', '=', 'c.subscription_id');
    }

    /** Until when an order read with its plan is to be paid: its own expires_at, a first plan's by FirstPayment::deadline(). */
    private static function payUntil(object $row): CarbonImmutable
    {
        return ($row->purpose ?? null) === 'new' && ($row->plan_made ?? null) !== null
            ? FirstPayment::deadline($row->expires_at ?? null, $row->plan_made)
            : CarbonImmutable::parse(Cast::string($row->expires_at ?? null));
    }

    /**
     * Until when, by the bank's time, an order read with its plan still takes money, by the desk's rules: a first
     * plan and an order of services to the end of their late days, a change of a running plan within its time to
     * pay. Null for a renewal: it is paid as long as its plan waits.
     */
    private static function lateUntil(object $row): ?CarbonImmutable
    {
        return match ($row->purpose ?? null) {
            'new' => FirstPayment::lateUntil($row->expires_at ?? null, $row->plan_made ?? null),
            'renew' => null,
            'service' => PaymentDesk::lateUntil($row->expires_at ?? null),
            default => self::payUntil($row),
        };
    }

    /**
     * Whether staff still confirm a transfer that came in the late days of an order read with its plan, these being
     * over: a first plan's or one of services, for ExpireBilling::CONFIRM_DAYS days more, as the desk lists it
     * (PaymentDesk), or until its plan is given up, which cancels the order.
     */
    private static function checking(object $row, ?CarbonImmutable $lateUntil): bool
    {
        $waits = in_array($row->status ?? null, ['open', 'expired'], true) && ($row->gateway ?? null) === SelfGateway::KEY && match ($row->purpose ?? null) {
            'new' => ($row->plan_status ?? null) === 'pending',
            'service' => true,
            default => false,
        };

        $now = CarbonImmutable::now();

        return $waits && $lateUntil !== null && $now->greaterThan($lateUntil) && $now->lessThanOrEqualTo($lateUntil->addDays(ExpireBilling::CONFIRM_DAYS));
    }

    /** The order of this customer's website the caller names by its ulid or its order code, in any case; null when the text is neither. */
    private static function named(int $tenantId, int $siteId, string $reference): ?Builder
    {
        $named = self::reference($reference);

        return $named === null ? null : self::checkouts($tenantId, $siteId)->where($named[0], $named[1]);
    }

    /** @return array{string, string}|null the column a typed reference names, and its value: a ulid or an order code */
    private static function reference(string $typed): ?array
    {
        $typed = strtoupper(trim($typed));

        return match (true) {
            preg_match(self::ULID, $typed) === 1 => ['c.ulid', $typed],
            preg_match(self::ORDER_CODE, $typed) === 1 => ['c.code', $typed],
            default => null,
        };
    }

    /** The e-invoices of this customer's website, reached only through their order. */
    private static function invoices(int $tenantId, int $siteId): Builder
    {
        return self::checkouts($tenantId, $siteId)
            ->join('einvoices as e', 'e.checkout_id', '=', 'c.id')
            ->leftJoin('einvoices as r', 'r.id', '=', 'e.replaces_id');
    }

    /** @return list<string> */
    private static function invoiceColumns(): array
    {
        return [
            'e.ulid', 'e.kind', 'r.ulid as replaces', 'e.status', 'e.series', 'e.number', 'e.issued_at',
            'e.lookup_code', 'e.lookup_url', 'e.adjust_net_vnd', 'e.adjust_vat_vnd',
        ];
    }

    /**
     * @param  array<int, array{title: string, term: string|null}>  $subjects  by checkout id
     * @param  array<int, true>  $payable  as payable()
     * @return OrderRow
     */
    private static function orderRow(object $row, array $subjects, array $payable): array
    {
        $id = Cast::int($row->id ?? null);
        $subject = $subjects[$id] ?? ['title' => '', 'term' => null];
        $status = Cast::string($row->status ?? null);
        $until = self::payUntil($row);
        $lateUntil = self::lateUntil($row);
        $overpaid = ($row->attention ?? null) === 'overpaid' && ($row->attention_resolved_at ?? null) === null
            ? Cast::int($row->received_vnd ?? null) - Cast::int($row->amount_vnd ?? null) : null;

        return [
            'ulid' => Cast::string($row->ulid ?? null),
            'code' => Cast::string($row->code ?? null),
            'purpose' => Cast::string($row->purpose ?? null),
            'cycle' => self::text($row->cycle ?? null),
            'net_vnd' => Cast::int($row->net_vnd ?? null),
            'vat_vnd' => Cast::int($row->vat_vnd ?? null),
            'amount_vnd' => Cast::int($row->amount_vnd ?? null),
            'status' => $status,
            'expires_at' => $until,
            'paid_at' => self::time($row->paid_at ?? null),
            'created_at' => CarbonImmutable::parse(Cast::string($row->created_at ?? null)),
            'cancelled_at' => ($row->status ?? null) === 'cancelled' && ($row->attention ?? null) === null ? self::time($row->updated_at ?? null) : null,
            'received_vnd' => is_numeric($row->received_vnd ?? null) ? (int) $row->received_vnd : null,
            'overpaid_vnd' => $overpaid,
            'title' => $subject['title'],
            'term' => $subject['term'],
            'standing' => OrderStanding::of($status, ($overpaid ?? 0) > 0, isset($payable[$id]), $until, $lateUntil, self::checking($row, $lateUntil)),
            'late_until' => $lateUntil,
            'again_after' => ($row->purpose ?? null) === 'new' && ($row->plan_status ?? null) === 'pending' && in_array($status, ['open', 'expired'], true)
                ? FirstPayment::orderAgainAfter($row->plan_made ?? null) : null,
        ];
    }

    /** @return array{ulid: string, kind: string, replaces: string|null, status: string, series: string|null, number: int|null, issued_at: CarbonImmutable|null, lookup_code: string|null, lookup_url: string|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null} */
    private static function invoiceRow(object $row): array
    {
        return [
            'ulid' => Cast::string($row->ulid ?? null),
            'kind' => Cast::string($row->kind ?? null),
            'replaces' => self::text($row->replaces ?? null),
            'status' => Cast::string($row->status ?? null),
            'series' => self::text($row->series ?? null),
            'number' => is_numeric($row->number ?? null) ? (int) $row->number : null,
            'issued_at' => self::time($row->issued_at ?? null),
            'lookup_code' => self::text($row->lookup_code ?? null),
            'lookup_url' => self::text($row->lookup_url ?? null),
            'adjust_net_vnd' => is_numeric($row->adjust_net_vnd ?? null) ? (int) $row->adjust_net_vnd : null,
            'adjust_vat_vnd' => is_numeric($row->adjust_vat_vnd ?? null) ? (int) $row->adjust_vat_vnd : null,
        ];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        return is_string($value) ? CarbonImmutable::parse($value) : null;
    }
}
