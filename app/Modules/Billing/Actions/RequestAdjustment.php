<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\InvoiceDesk;
use App\Modules\Billing\Support\InvoiceLocks;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Billing\TaxCode;
use App\Modules\Shared\Billing\VatMath;
use App\Modules\Shared\Contracts\EInvoiceIssuer;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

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
 * of tax, not the rate they belong to; information is adjusted on any order. The amounts move one way
 * (signs_differ: never a reduction before tax with an increase of tax, or the other way round); tax is
 * adjusted only on an order taxed at a rate above 0 (untaxed_vat: an exempt, untaxed or 0 % order has no tax
 * to adjust), and an amount before tax that its rate taxes carries its tax (vat_missing: 0 tax only where the
 * rate gives 0). Both amounts 0 is an adjustment of information only, which says what it puts right in a
 * note (note_required; a description, or the buyer put right, back to an earlier one too), of at most
 * ConfirmPayment::NOTE_MAX characters (note_too_long); any adjustment may carry one. The note goes to the
 * Audit line only: 2123 has no column for it. An adjustment equal to one of the order still requested, same
 * amounts and buyer, is a second click (duplicate_adjustment), whatever its note says (the note is not on the
 * row). Staff only (platform.billing.manage), never in a support session. Locks: the order, then the invoice.
 * One Audit line names the person, the amounts, which buyer fields changed (never their values) and the note;
 * the issuer is asked after the commit.
 */
final readonly class RequestAdjustment
{
    /** The largest amount one adjustment may carry, before tax or of tax (a typing slip, not a sale). */
    public const int MAX_VND = 1_000_000_000_000;

    public function __construct(private BillingAccess $access, private SupportSession $support, private EInvoiceIssuer $issuer) {}

    /**
     * @param  array<string, mixed>|null  $buyer  the buyer put right (buyer_kind, buyer_name, tax_code, address, invoice_email); null keeps that of the invoice adjusted
     * @param  string|null  $note  what the adjustment puts right («nội dung cần sửa»); required when both amounts are 0
     * @return string the adjustment's ulid
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws ValidationException a buyer field refused, with its reason
     * @throws InvoiceRefused invoice_not_found · amount_invalid · signs_differ · note_required · note_too_long · several_rates · untaxed_vat · vat_missing · duplicate_adjustment · not_issued · adjusts_adjustment · replaced · below_zero
     */
    public function handle(User $actor, string $invoiceUlid, int $netVnd, int $vatVnd, ?array $buyer = null, ?string $note = null): string
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        if (abs($netVnd) > self::MAX_VND || abs($vatVnd) > self::MAX_VND) {
            throw new InvoiceRefused(InvoiceRefused::AMOUNT_INVALID);
        }
        if (($netVnd < 0 && $vatVnd > 0) || ($netVnd > 0 && $vatVnd < 0)) {
            throw new InvoiceRefused(InvoiceRefused::SIGNS_DIFFER);
        }
        $note = InvoiceDesk::note($note);
        if ($netVnd === 0 && $vatVnd === 0 && $note === null) {
            throw new InvoiceRefused(InvoiceRefused::NOTE_REQUIRED);
        }
        $typed = $buyer === null ? null : InvoiceDesk::typedBuyer($invoiceUlid, $buyer);
        $provider = $this->issuer->provider();

        $ulid = InvoiceLocks::run(static function (InvoiceLocks $locks) use ($actor, $invoiceUlid, $netVnd, $vatVnd, $typed, $note, $provider): string {
            $of = $locks->invoice($invoiceUlid) ?? throw new InvoiceRefused(InvoiceRefused::INVOICE_NOT_FOUND);
            $checkoutId = Cast::int($of->checkout_id);
            if ($netVnd !== 0 || $vatVnd !== 0) {
                self::taxed($checkoutId, $netVnd, $vatVnd);
            }
            [$snapshot, $changed] = InvoiceDesk::buyerOf($of, $typed);
            if (DB::table('einvoices')->where('checkout_id', $checkoutId)->where('kind', 'adjustment')->where('status', 'requested')
                ->where('adjust_net_vnd', $netVnd)->where('adjust_vat_vnd', $vatVnd)->whereRaw('buyer_snapshot = ?::jsonb', [$snapshot])->exists()) {
                throw new InvoiceRefused(InvoiceRefused::DUPLICATE_ADJUSTMENT);
            }
            $adjustment = $locks->request($of, 'adjustment', $snapshot, $provider, $netVnd, $vatVnd);
            InvoiceDesk::audit($actor, 'billing.invoice.adjustment_requested', [
                'invoice' => $adjustment, 'adjusts' => $invoiceUlid, 'code' => InvoiceDesk::code($checkoutId),
                'net_vnd' => $netVnd, 'vat_vnd' => $vatVnd, 'buyer_fields' => $changed, 'note' => $note,
            ]);

            return $adjustment;
        });

        InvoiceDesk::ask($ulid);

        return $ulid;
    }

    /**
     * Refuses amounts the order's lines cannot carry (checkout $checkoutId, locked by the caller): an order of
     * more than one (tax code, rate) (several_rates), tax on an order not taxed at a rate above 0 (untaxed_vat:
     * exempt, untaxed, or VAT at 0 %), and no tax on an amount before tax that the order's rate taxes
     * (vat_missing).
     *
     * @throws InvoiceRefused several_rates · untaxed_vat · vat_missing
     */
    private static function taxed(int $checkoutId, int $netVnd, int $vatVnd): void
    {
        $rates = DB::select('select distinct tax_code, vat_rate_bp from billing_checkout_lines where checkout_id = ?', [$checkoutId]);
        if (count($rates) > 1) {
            throw new InvoiceRefused(InvoiceRefused::SEVERAL_RATES);
        }
        $rate = $rates[0] ?? null;
        if (! $rate instanceof stdClass) {
            return;
        }
        if ($vatVnd !== 0 && ($rate->tax_code !== TaxCode::Vat->value || Cast::int($rate->vat_rate_bp) === 0)) {
            throw new InvoiceRefused(InvoiceRefused::UNTAXED_VAT);
        }
        if ($vatVnd === 0 && $netVnd !== 0 && VatMath::vatFor(abs($netVnd), Cast::int($rate->vat_rate_bp)) !== 0) {
            throw new InvoiceRefused(InvoiceRefused::VAT_MISSING);
        }
    }
}
