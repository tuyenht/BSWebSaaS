<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * When an adjustment invoice may be issued: the adjustments of one order go to the issuer one at a time, in
 * the order they were asked for (by id: the order's lock makes each wait for the one before it), so an
 * earlier adjustment still requested makes every later one wait (earlier_adjustment); and only while the
 * order's invoiced amount stays at zero or above, before tax and of tax, counting the adjustments already
 * issued and this one (below_zero). 2123's guard weighs the adjustments still requested when one is asked
 * for; this is the bound at issue, read just before the issuer is asked (under the order's lock) or staff
 * record it, so a −120 000 ₫ asked after a +50 000 ₫ on an order of 100 000 ₫ waits for the +50 000 ₫. A failed
 * adjustment counts for nothing and blocks nothing (2123: it may be left failed and another asked); staff
 * withdraw one that can never be issued (WithdrawInvoiceRequest), which moves it to failed.
 *
 * The staff queue shows a waiting adjustment as «đang chờ» with this reason (InvoiceQueue), from the same
 * expression.
 */
final class AdjustmentTurn
{
    /**
     * Why adjustment `e` (of checkout `c`) must wait, or NULL when it may be issued now: an SQL expression
     * over those two aliases.
     */
    public const string WAITING = <<<'SQL'
        case
            when exists (
                select 1 from einvoices p
                where p.checkout_id = e.checkout_id and p.kind = 'adjustment' and p.status = 'requested' and p.id < e.id
            ) then 'earlier_adjustment'
            when (
                select c.net_vnd + coalesce(sum(i.adjust_net_vnd), 0) + e.adjust_net_vnd < 0
                    or c.vat_vnd + coalesce(sum(i.adjust_vat_vnd), 0) + e.adjust_vat_vnd < 0
                from einvoices i
                where i.checkout_id = e.checkout_id and i.kind = 'adjustment' and i.status = 'issued' and i.id <> e.id
            ) then 'below_zero'
        end
        SQL;

    /**
     * Why adjustment $invoiceId must wait (InvoiceRefused::EARLIER_ADJUSTMENT or BELOW_ZERO), or null when it
     * may be issued now, or when it is no adjustment. The caller holds its checkout's lock.
     */
    public static function waiting(int $invoiceId): ?string
    {
        $row = DB::selectOne('select '.self::WAITING.' as waiting from einvoices e join billing_checkouts c on c.id = e.checkout_id'
            ." where e.id = ? and e.kind = 'adjustment'", [$invoiceId]);

        return $row instanceof stdClass ? self::reason($row->waiting) : null;
    }

    /** The InvoiceRefused reason a value of WAITING stands for (null: none). */
    public static function reason(mixed $waiting): ?string
    {
        return match ($waiting) {
            'earlier_adjustment' => InvoiceRefused::EARLIER_ADJUSTMENT,
            'below_zero' => InvoiceRefused::BELOW_ZERO,
            default => null,
        };
    }

    /** The adjustment of checkout $checkoutId to issue next (the first still requested), or null. */
    public static function next(int $checkoutId): ?string
    {
        $ulid = DB::table('einvoices')->where('checkout_id', $checkoutId)->where('kind', 'adjustment')->where('status', 'requested')
            ->orderBy('id')->value('ulid');

        return $ulid === null ? null : Cast::string($ulid);
    }
}
