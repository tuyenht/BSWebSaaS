<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * The staff queue of e-invoices still to issue (phase 1: by hand on Bkav, spec §13.3): requested first,
 * then failed, oldest first, read in the order of 2123's partial index (status DESC, created_at, id) with a
 * keyset cursor, never an offset. Each status is one range of that index, so a page is at most two index
 * range scans. Staff holding `platform.billing.view` (support staff read, billing staff act) or a super
 * admin. No bigint id leaves here: rows and the cursor name invoices by ulid.
 */
final readonly class InvoiceQueue
{
    public const int PAGE_MAX = 100;

    /** The queue's statuses, in the index's order (status DESC). */
    private const array STATUSES = ['requested', 'failed'];

    public function __construct(private BillingAccess $access) {}

    /**
     * One page of the queue after the cursor $after (the `next` of the page before; null: from the start).
     *
     * `replaces`: the invoice a replacement or an adjustment is for; `adjust_*`: an adjustment's signed amounts;
     * `waiting`: why a requested adjustment waits («đang chờ»: earlier_adjustment or below_zero, AdjustmentTurn),
     * null when it may be issued now and for every other row.
     *
     * @return array{rows: list<array{invoice: string, kind: string, status: string, code: string, amount_vnd: int, buyer_name: string, requested_at: string, paid_at: string, replaces: string|null, adjust_net_vnd: int|null, adjust_vat_vnd: int|null, waiting: string|null}>, next: string|null}
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function page(User $actor, ?string $after = null, int $limit = 50): array
    {
        $this->access->authorizeView($actor);
        $limit = max(1, min(self::PAGE_MAX, $limit));
        [$status, $from] = self::cursor($after);

        $rows = [];
        foreach (array_slice(self::STATUSES, (int) array_search($status, self::STATUSES, true)) as $part) {
            $range = $part === $status ? $from : ['1970-01-01 00:00:00+00', 0];
            foreach (DB::select(sprintf(<<<'SQL'
                select e.ulid, e.kind, e.status, e.created_at, e.buyer_snapshot ->> 'buyer_name' as buyer_name, c.code, c.amount_vnd, c.paid_at,
                    r.ulid as replaces, e.adjust_net_vnd, e.adjust_vat_vnd,
                    case when e.kind = 'adjustment' and e.status = 'requested' then %s end as waiting
                from einvoices e join billing_checkouts c on c.id = e.checkout_id left join einvoices r on r.id = e.replaces_id
                where e.status = ? and (e.created_at, e.id) > (?::timestamptz, ?)
                order by e.created_at, e.id
                limit ?
                SQL, AdjustmentTurn::WAITING), [$part, ...$range, $limit + 1 - count($rows)]) as $row) {
                if ($row instanceof stdClass) {
                    $rows[] = $row;
                }
            }
            if (count($rows) > $limit) {
                break;
            }
        }

        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return [
            'rows' => array_map(static fn (stdClass $r): array => [
                'invoice' => Cast::string($r->ulid), 'kind' => Cast::string($r->kind), 'status' => Cast::string($r->status),
                'code' => Cast::string($r->code), 'amount_vnd' => Cast::int($r->amount_vnd), 'buyer_name' => Cast::string($r->buyer_name),
                'requested_at' => Cast::string($r->created_at), 'paid_at' => Cast::string($r->paid_at),
                'replaces' => $r->replaces === null ? null : Cast::string($r->replaces),
                'adjust_net_vnd' => $r->adjust_net_vnd === null ? null : Cast::int($r->adjust_net_vnd),
                'adjust_vat_vnd' => $r->adjust_vat_vnd === null ? null : Cast::int($r->adjust_vat_vnd),
                'waiting' => AdjustmentTurn::reason($r->waiting),
            ], $rows),
            'next' => $more && $last !== null ? Cast::string($last->status).':'.Cast::string($last->ulid) : null,
        ];
    }

    /**
     * Where a cursor points: its status and that invoice's (created_at, id), which never change.
     *
     * @return array{string, array{string, int}}
     */
    private static function cursor(?string $after): array
    {
        if ($after === null) {
            return [self::STATUSES[0], ['1970-01-01 00:00:00+00', 0]];
        }
        [$status, $ulid] = array_pad(explode(':', $after, 2), 2, '');
        $row = in_array($status, self::STATUSES, true) ? DB::selectOne('select created_at, id from einvoices where ulid = ?', [$ulid]) : null;
        if (! $row instanceof stdClass) {
            throw new InvalidArgumentException('The queue cursor names no invoice.');
        }

        return [$status, [Cast::string($row->created_at), Cast::int($row->id)]];
    }
}
