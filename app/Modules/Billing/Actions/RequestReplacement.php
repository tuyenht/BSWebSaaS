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
use Illuminate\Validation\ValidationException;

/**
 * Staff request a replacement («hóa đơn thay thế») of an issued invoice that is wrong in law: it bills the
 * order's totals again, made out to the buyer staff put right, or to the buyer of the invoice it replaces.
 * Only of an issued original or replacement of the same order, and never once that invoice has an
 * adjustment requested or issued (adjusted: an adjusted invoice is put right by another adjustment, one of
 * zero amounts for information only); one replacement per invoice (already_replaced; a failed one gives way).
 * 2123's guard holds each of these under the order's lock; its refusals become these reasons
 * (InvoiceLocks::refusal). Staff only (platform.billing.manage), never in a support session. Locks: the
 * order, then the invoice (InvoiceLocks). One Audit line names the person and which buyer fields changed,
 * never their values, and the note staff may give (why it is replaced), kept there only: 2123 has no column for
 * it. The issuer is asked after the commit.
 */
final readonly class RequestReplacement
{
    public function __construct(private BillingAccess $access, private SupportSession $support, private EInvoiceIssuer $issuer) {}

    /**
     * @param  array<string, mixed>|null  $buyer  the buyer put right (buyer_kind, buyer_name, tax_code, address, invoice_email); null keeps that of the invoice replaced
     * @param  string|null  $note  why the invoice is replaced (at most ConfirmPayment::NOTE_MAX characters)
     * @return string the replacement's ulid
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws ValidationException a buyer field refused, with its reason
     * @throws InvoiceRefused invoice_not_found · note_too_long · not_issued · adjusts_adjustment · adjusted · already_replaced
     */
    public function handle(User $actor, string $invoiceUlid, ?array $buyer = null, ?string $note = null): string
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $note = InvoiceDesk::note($note);
        $typed = $buyer === null ? null : InvoiceDesk::typedBuyer($invoiceUlid, $buyer);
        $provider = $this->issuer->provider();

        $ulid = InvoiceLocks::run(static function (InvoiceLocks $locks) use ($actor, $invoiceUlid, $typed, $note, $provider): string {
            $of = $locks->invoice($invoiceUlid) ?? throw new InvoiceRefused(InvoiceRefused::INVOICE_NOT_FOUND);
            [$snapshot, $changed] = InvoiceDesk::buyerOf($of, $typed);
            $replacement = $locks->request($of, 'replacement', $snapshot, $provider);
            InvoiceDesk::audit($actor, 'billing.invoice.replacement_requested', [
                'invoice' => $replacement, 'replaces' => $invoiceUlid, 'code' => InvoiceDesk::code(Cast::int($of->checkout_id)), 'buyer_fields' => $changed, 'note' => $note,
            ]);

            return $replacement;
        });

        InvoiceDesk::ask($ulid);

        return $ulid;
    }
}
