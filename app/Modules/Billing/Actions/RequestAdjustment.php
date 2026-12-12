<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\InvoiceDesk;
use App\Modules\Billing\Support\InvoiceLocks;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Contracts\EInvoiceIssuer;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Staff request an adjustment («hóa đơn điều chỉnh») of an issued invoice: signed amounts before tax and of
 * tax (a reduction is negative), or both 0 for an adjustment of information only, made out to the buyer
 * staff put right (or the buyer of the invoice it adjusts). Only of an issued original or replacement of the
 * same order, never of one already replaced (replaced: adjust its replacement) nor of an adjustment
 * (adjusts_adjustment), and never taking the order's invoiced amount below zero counting every adjustment
 * still requested or issued (below_zero): 2123's guard holds these under the order's lock and its refusals
 * become these reasons. Several may be requested; they are issued one at a time in the order asked, each
 * only while the bound holds at that moment (AdjustmentTurn). An order billing more than one (tax code,
 * rate) has its amounts adjusted nowhere here (several_rates): the table keeps one amount before tax and one
 * of tax, not the rate they belong to; information is adjusted on any order. Staff only
 * (platform.billing.manage), never in a support session. Locks: the order, then the invoice. One Audit line
 * names the person, the amounts and which buyer fields changed (never their values); the issuer is asked
 * after the commit.
 */
final readonly class RequestAdjustment
{
    /** The largest amount one adjustment may carry, before tax or of tax (a typing slip, not a sale). */
    public const int MAX_VND = 1_000_000_000_000;

    public function __construct(private BillingAccess $access, private SupportSession $support, private EInvoiceIssuer $issuer) {}

    /**
     * @param  array<string, mixed>|null  $buyer  the buyer put right (buyer_kind, buyer_name, tax_code, address, invoice_email); null keeps that of the invoice adjusted
     * @return string the adjustment's ulid
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws ValidationException a buyer field refused, with its reason
     * @throws InvoiceRefused invoice_not_found · amount_invalid · several_rates · not_issued · adjusts_adjustment · replaced · below_zero
     */
    public function handle(User $actor, string $invoiceUlid, int $netVnd, int $vatVnd, ?array $buyer = null): string
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        if (abs($netVnd) > self::MAX_VND || abs($vatVnd) > self::MAX_VND) {
            throw new InvoiceRefused(InvoiceRefused::AMOUNT_INVALID);
        }
        $typed = $buyer === null ? null : InvoiceDesk::typedBuyer($invoiceUlid, $buyer);
        $provider = $this->issuer->provider();

        $ulid = InvoiceLocks::run(static function (InvoiceLocks $locks) use ($actor, $invoiceUlid, $netVnd, $vatVnd, $typed, $provider): string {
            $of = $locks->invoice($invoiceUlid) ?? throw new InvoiceRefused(InvoiceRefused::INVOICE_NOT_FOUND);
            $checkoutId = Cast::int($of->checkout_id);
            if (($netVnd !== 0 || $vatVnd !== 0) && Cast::int(DB::scalar(
                'select count(distinct (tax_code, vat_rate_bp)) from billing_checkout_lines where checkout_id = ?', [$checkoutId])) > 1) {
                throw new InvoiceRefused(InvoiceRefused::SEVERAL_RATES);
            }
            [$snapshot, $changed] = InvoiceDesk::buyerOf($of, $typed);
            $adjustment = $locks->request($of, 'adjustment', $snapshot, $provider, $netVnd, $vatVnd);
            InvoiceDesk::audit($actor, 'billing.invoice.adjustment_requested', [
                'invoice' => $adjustment, 'adjusts' => $invoiceUlid, 'code' => InvoiceDesk::code($checkoutId),
                'net_vnd' => $netVnd, 'vat_vnd' => $vatVnd, 'buyer_fields' => $changed,
            ]);

            return $adjustment;
        });

        InvoiceDesk::ask($ulid);

        return $ulid;
    }
}
