<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * The staff queue of e-invoices still to issue (phase 1: by hand on Bkav, spec §13.3): every requested invoice
 * and every failed original, the longest waiting first whatever its status. A failed (or withdrawn) replacement or
 * adjustment is never asked again (RetryInvoice), so it is not listed. Each status is one range of 2123's partial
 * index (status DESC, created_at, id), read no further than the page needs, and the two are put in one order by
 * (created_at, id); a keyset cursor, never an offset. The index does not hold the kind: the range of the failed
 * passes over the withdrawn ones. Staff holding `platform.billing.view` (support staff read, billing staff act) or
 * a super admin. No bigint id leaves here: rows and the cursor name invoices by ulid, and the invoice a
 * replacement or an adjustment is for by its series and number.
 */
final readonly class InvoiceQueue
{
    /** As many as the staff screen shows at most (PaymentDesk::PAGE × PAGES_MAX). */
    public const int PAGE_MAX = PaymentDesk::PAGE * PaymentDesk::PAGES_MAX;

    private const string ULID = '/\A[0-9A-HJKMNP-TV-Z]{26}\z/';

    /** The two parts of the queue, each one range of the index. */
    private const array PARTS = ["status = 'requested'", "status = 'failed' and kind = 'original'"];

    /** What row() reads of invoice `e`. */
    private const string SELECT = <<<'SQL'
        select e.ulid, e.kind, e.status, e.created_at, e.buyer_snapshot ->> 'buyer_name' as buyer_name, c.code, c.amount_vnd, c.paid_at,
            r.series as of_series, r.number as of_number, e.adjust_net_vnd, e.adjust_vat_vnd,
            case when e.kind = 'adjustment' and e.status = 'requested' then
        SQL.' '.AdjustmentTurn::WAITING.<<<'SQL'
             end as waiting
        from einvoices e join billing_checkouts c on c.id = e.checkout_id left join einvoices r on r.id = e.replaces_id
        SQL;

    public function __construct(private BillingAccess $access) {}

    /**
     * One page of the queue after the cursor $after (the `next` of the page before; null: from the start).
     *
     * `of`: the invoice a replacement or an adjustment is for; `adjust_*`: an adjustment's signed amounts;
     * `waiting`: why a requested adjustment waits («đang chờ»: earlier_adjustment or below_zero, AdjustmentTurn),
     * null when it may be issued now and for every other row.
     *
     * @return array{rows: list<array{invoice: string, kind: string, status: string, code: string, amount_vnd: int, buyer_name: string, requested_at: string, paid_at: string, of: array{series: string, number: int}|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null, waiting: string|null}>, next: string|null}
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function page(User $actor, ?string $after = null, int $limit = 50): array
    {
        $this->access->authorizeView($actor);
        $limit = max(1, min(self::PAGE_MAX, $limit));
        $from = self::cursor($after);

        $ranges = [];
        $bindings = [];
        foreach (self::PARTS as $part) {
            $ranges[] = "(select id, created_at from einvoices where {$part} and (created_at, id) > (?::timestamptz, ?) order by created_at, id limit ?)";
            $bindings = [...$bindings, ...$from, $limit + 1];
        }
        $rows = DB::select('with due as (select id from ('.implode(' union all ', $ranges).') u order by created_at, id limit ?) '
            .self::SELECT.' join due on due.id = e.id order by e.created_at, e.id', [...$bindings, $limit + 1]);

        $page = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            if ($row instanceof stdClass) {
                $page[] = self::row($row);
            }
        }

        return ['rows' => $page, 'next' => count($rows) > $limit && $page !== [] ? $page[count($page) - 1]['invoice'] : null];
    }

    /**
     * The invoice $ulid as a row of page(), whatever its status (someone else may have recorded it since the list
     * was read); null when there is none.
     *
     * @return array{invoice: string, kind: string, status: string, code: string, amount_vnd: int, buyer_name: string, requested_at: string, paid_at: string, of: array{series: string, number: int}|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null, waiting: string|null}|null
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function invoice(User $actor, string $ulid): ?array
    {
        $this->access->authorizeView($actor);
        $row = preg_match(self::ULID, $ulid) === 1 ? DB::selectOne(self::SELECT.' where e.ulid = ?', [$ulid]) : null;

        return $row instanceof stdClass ? self::row($row) : null;
    }

    /**
     * The buyer invoice $ulid is made out to, as SaveBillingAccount::FIELDS; null when there is no such invoice.
     *
     * @return array<string, string|null>|null
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function buyer(User $actor, string $ulid): ?array
    {
        $this->access->authorizeView($actor);
        $snapshot = preg_match(self::ULID, $ulid) === 1 ? DB::table('einvoices')->where('ulid', $ulid)->value('buyer_snapshot') : null;
        if ($snapshot === null) {
            return null;
        }
        $kept = json_decode(Cast::string($snapshot), true, flags: JSON_THROW_ON_ERROR);
        $buyer = [];
        foreach (SaveBillingAccount::FIELDS as $field) {
            $buyer[$field] = Cast::stringOrNull(is_array($kept) ? $kept[$field] ?? null : null);
        }

        return $buyer;
    }

    /**
     * How many invoices the queue holds, counted up to one more than PaymentDesk::COUNT_MAX.
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function count(User $actor): int
    {
        $this->access->authorizeView($actor);
        $most = PaymentDesk::COUNT_MAX + 1;
        $ranges = array_map(static fn (string $part): string => "(select 1 from einvoices where {$part} limit {$most})", self::PARTS);

        return min($most, Cast::int(DB::scalar('select count(*) from ('.implode(' union all ', $ranges).') q')));
    }

    /**
     * @return array{invoice: string, kind: string, status: string, code: string, amount_vnd: int, buyer_name: string, requested_at: string, paid_at: string, of: array{series: string, number: int}|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null, waiting: string|null}
     */
    private static function row(stdClass $r): array
    {
        return [
            'invoice' => Cast::string($r->ulid), 'kind' => Cast::string($r->kind), 'status' => Cast::string($r->status),
            'code' => Cast::string($r->code), 'amount_vnd' => Cast::int($r->amount_vnd), 'buyer_name' => Cast::string($r->buyer_name),
            'requested_at' => Cast::string($r->created_at), 'paid_at' => Cast::string($r->paid_at),
            'of' => $r->of_number === null ? null : ['series' => Cast::string($r->of_series), 'number' => Cast::int($r->of_number)],
            'adjust_net_vnd' => $r->adjust_net_vnd === null ? null : Cast::int($r->adjust_net_vnd),
            'adjust_vat_vnd' => $r->adjust_vat_vnd === null ? null : Cast::int($r->adjust_vat_vnd),
            'waiting' => AdjustmentTurn::reason($r->waiting),
        ];
    }

    /**
     * Where a cursor points: the (created_at, id) of the invoice it names, which never change.
     *
     * @return array{string, int}
     */
    private static function cursor(?string $after): array
    {
        if ($after === null) {
            return ['1970-01-01 00:00:00+00', 0];
        }
        $row = preg_match(self::ULID, $after) === 1 ? DB::selectOne('select created_at, id from einvoices where ulid = ?', [$after]) : null;
        if (! $row instanceof stdClass) {
            throw new InvalidArgumentException('The queue cursor names no invoice.');
        }

        return [Cast::string($row->created_at), Cast::int($row->id)];
    }
}
