<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Billing\Support\AdjustmentTurn;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\InvoiceDesk;
use App\Modules\Billing\Support\InvoiceLocks;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Staff withdraw («rút yêu cầu») a replacement or an adjustment still requested that will never be issued: a
 * mistaken or mistyped request, or one that can no longer be issued (a reduction waiting below zero after the
 * increase before it failed). It moves to failed, as an issuer's refusal would (2123: requested → failed),
 * so it counts for nothing and blocks nothing: the adjustments after it move on, the order's next one is
 * asked for after the commit (AdjustmentTurn), and a withdrawn replacement no longer stands in the way of
 * another or of an adjustment. Never an original (an order keeps its one original) and never an invoice
 * issued or failed already (not_withdrawable). Staff check on Bkav first that it was not issued there.
 *
 * Staff only (platform.billing.manage), never in a support session; a reason is required (reason_required), of at most
 * ConfirmPayment::NOTE_MAX characters (note_too_long).
 * Locks: the order, then the invoice (InvoiceLocks): of two staff withdrawing one request at once, one wins
 * and the other is refused (not_withdrawable). The invoice keeps who withdrew it and the reason, and 2144's guard
 * when (InvoiceRecords lists them); one Audit line names the person and the reason too.
 */
final readonly class WithdrawInvoiceRequest
{
    public function __construct(private BillingAccess $access, private SupportSession $support) {}

    /**
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws InvoiceRefused reason_required · note_too_long · invoice_not_found · not_withdrawable
     */
    public function handle(User $actor, string $invoiceUlid, string $reason): void
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $reason = InvoiceDesk::note($reason) ?? throw new InvoiceRefused(InvoiceRefused::REASON_REQUIRED);

        $next = InvoiceLocks::run(static function (InvoiceLocks $locks) use ($actor, $invoiceUlid, $reason): ?string {
            $invoice = $locks->invoice($invoiceUlid) ?? throw new InvoiceRefused(InvoiceRefused::INVOICE_NOT_FOUND);
            if ($invoice->kind === 'original' || $invoice->status !== 'requested') {
                throw new InvoiceRefused(InvoiceRefused::NOT_WITHDRAWABLE);
            }
            $checkoutId = Cast::int($invoice->checkout_id);
            $locks->write($invoice, ['status' => 'failed', 'withdrawn_by' => Cast::int($actor->getKey()), 'withdrawn_reason' => $reason]);
            InvoiceDesk::audit($actor, 'billing.invoice.withdrawn', [
                'invoice' => $invoiceUlid, 'kind' => $invoice->kind, 'code' => InvoiceDesk::code($checkoutId), 'reason' => $reason,
            ]);

            return AdjustmentTurn::next($checkoutId);
        });

        if ($next !== null) {
            InvoiceDesk::ask($next);
        }
    }
}
