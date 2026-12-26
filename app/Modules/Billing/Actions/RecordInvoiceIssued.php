<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Billing\Support\AdjustmentTurn;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\InvoiceDesk;
use App\Modules\Billing\Support\InvoiceLocks;
use App\Modules\Billing\Support\InvoiceSeen;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Billing\EInvoiceResult;
use App\Modules\Shared\Billing\EInvoiceStatus;
use App\Modules\Shared\Support\Cast;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Staff record an invoice they issued by hand on Bkav (phase 1, spec §13.3): its series, number and issue
 * time as Bkav shows them, and its lookup code and link when Bkav gave them (either may be filled in later,
 * once: FillInvoiceLookup). Staff check them against Bkav before saving: once issued they can be corrected
 * only once (CorrectIssuedInvoice). Staff only (platform.billing.manage), never in a support session.
 *
 * What staff type is put in one spelling (InvoiceDesk) and refused with a plain reason otherwise; an issue
 * time more than 5 minutes ahead is refused (a time read in the wrong zone). Under the checkout's and the
 * invoice's locks (InvoiceLocks) the invoice must be requested or failed: an issued one is refused
 * (already_issued), its number is never typed again; a withdrawn replacement or adjustment is recorded, for Bkav
 * may really have issued it, but refused (withdrawn) to a caller that asks to be told first ($evenWithdrawn false); and an issue time before the minute the money came in
 * (the bank's received time on the order, or its opening when later) is refused (issued_before_order: the
 * wrong zone or day, which the frozen issue time would keep; not the confirm clock, since staff may confirm
 * after issuing on Bkav). A series and number already on
 * another invoice is number_taken. A replacement or an adjustment is not issued before the invoice it is for
 * (issued_before_invoice); an adjustment only in its turn and within the bound (AdjustmentTurn: an earlier
 * adjustment of the order still requested, earlier_adjustment; the order's invoiced amount below zero,
 * below_zero, which 2123's guard refuses too), and the order's next adjustment is then asked for. One Audit
 * line names the person with what they typed, the lookup code and link included; after the commit the
 * customer is e-mailed the invoice.
 */
final readonly class RecordInvoiceIssued
{
    public function __construct(private BillingAccess $access, private SupportSession $support) {}

    /**
     * $seen: the buyer the person was shown (InvoiceSeen::buyer), refused (changed) when the invoice is made out to
     * another by now, for Bkav may hold the one they saw; null: no check.
     *
     * @return bool whether the customer's e-mail with the invoice was handed over (InvoiceDesk::mail)
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws InvoiceRefused
     */
    public function handle(User $actor, string $invoiceUlid, string $series, int|string $number, DateTimeInterface $issuedAt,
        ?string $lookupCode = null, ?string $lookupUrl = null, bool $evenWithdrawn = true, ?string $seen = null): bool
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $at = InvoiceDesk::issuedAt($issuedAt);
        $result = new EInvoiceResult(EInvoiceStatus::Issued, null, InvoiceDesk::series($series), InvoiceDesk::number($number),
            InvoiceDesk::lookupCode($lookupCode), InvoiceDesk::lookupUrl($lookupUrl), $at);

        $next = InvoiceLocks::run(static function (InvoiceLocks $locks) use ($actor, $invoiceUlid, $result, $at, $evenWithdrawn, $seen): ?string {
            $invoice = $locks->invoice($invoiceUlid) ?? throw new InvoiceRefused(InvoiceRefused::INVOICE_NOT_FOUND);
            if ($invoice->status === 'issued') {
                throw new InvoiceRefused(InvoiceRefused::ALREADY_ISSUED);
            }
            if (! $evenWithdrawn && $invoice->status === 'failed' && $invoice->kind !== 'original') {
                throw new InvoiceRefused(InvoiceRefused::WITHDRAWN);
            }
            InvoiceSeen::unchanged($seen, InvoiceSeen::buyer(json_decode(Cast::string($invoice->buyer_snapshot), true, flags: JSON_THROW_ON_ERROR)));
            $checkoutId = Cast::int($invoice->checkout_id);
            InvoiceDesk::notBeforeOrder($checkoutId, $at);
            if ($invoice->replaces_id !== null) {
                InvoiceDesk::notBeforeInvoice(Cast::int($invoice->replaces_id), $at);
            }
            $adjustment = $invoice->kind === 'adjustment';
            if ($adjustment && ($waiting = AdjustmentTurn::waiting(Cast::int($invoice->id))) !== null) {
                throw new InvoiceRefused($waiting);
            }
            $locks->issue($invoice, $result, $actor);
            InvoiceDesk::audit($actor, 'billing.invoice.issued', [
                'invoice' => $invoiceUlid, 'kind' => $invoice->kind, 'code' => InvoiceDesk::code($checkoutId), 'series' => $result->series,
                'number' => $result->number, 'issued_at' => $result->issuedAt?->toIso8601String(), 'lookup_code' => $result->lookupCode,
                'lookup_url' => $result->lookupUrl, 'by' => 'staff',
            ]);

            return $adjustment ? AdjustmentTurn::next($checkoutId) : null;
        });

        $mailed = InvoiceDesk::mail($invoiceUlid);
        if ($next !== null) {
            InvoiceDesk::ask($next);
        }

        return $mailed;
    }
}
