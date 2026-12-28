<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\InvoiceDesk;
use App\Modules\Billing\Support\InvoiceLocks;
use App\Modules\Billing\Support\InvoiceSeen;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Staff fill in the lookup code or the lookup link of an issued invoice, left out when it was recorded
 * (Bkav gave them later). Each is filled in once and is no correction (2123's guard): one already there is
 * refused (lookup_given; changing it is the one correction, CorrectIssuedInvoice). Staff only
 * (platform.billing.manage), never in a support session. One Audit line names the person and what was
 * filled in; after the commit the customer is e-mailed the invoice with it.
 */
final readonly class FillInvoiceLookup
{
    public function __construct(private BillingAccess $access, private SupportSession $support) {}

    /**
     * $seen: the details the person was shown (InvoiceSeen::details); null: no check.
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws InvoiceRefused invoice_not_found · not_issued · changed · lookup_given · nothing_to_fill · lookup_code_invalid · lookup_url_invalid
     */
    public function handle(User $actor, string $invoiceUlid, ?string $lookupCode, ?string $lookupUrl, ?string $seen = null): void
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $code = InvoiceDesk::lookupCode($lookupCode);
        $url = InvoiceDesk::lookupUrl($lookupUrl);
        if ($code === null && $url === null) {
            throw new InvoiceRefused(InvoiceRefused::NOTHING_TO_FILL);
        }

        InvoiceLocks::run(static function (InvoiceLocks $locks) use ($actor, $invoiceUlid, $code, $url, $seen): void {
            $invoice = $locks->invoice($invoiceUlid) ?? throw new InvoiceRefused(InvoiceRefused::INVOICE_NOT_FOUND);
            if ($invoice->status !== 'issued') {
                throw new InvoiceRefused(InvoiceRefused::NOT_ISSUED);
            }
            InvoiceSeen::unchanged($seen, InvoiceSeen::details(Cast::string($invoice->series), Cast::int($invoice->number),
                Cast::stringOrNull($invoice->lookup_code), Cast::stringOrNull($invoice->lookup_url), $invoice->corrected_at !== null));
            if (($code !== null && $invoice->lookup_code !== null) || ($url !== null && $invoice->lookup_url !== null)) {
                throw new InvoiceRefused(InvoiceRefused::LOOKUP_GIVEN);
            }
            $set = array_filter(['lookup_code' => $code, 'lookup_url' => $url], static fn (?string $v): bool => $v !== null);
            $locks->write($invoice, $set);
            InvoiceDesk::audit($actor, 'billing.invoice.lookup_filled', [
                'invoice' => $invoiceUlid, 'code' => InvoiceDesk::code(Cast::int($invoice->checkout_id)), 'lookup_code' => $code, 'lookup_url' => $url,
            ]);
        });

        InvoiceDesk::mail($invoiceUlid);
    }
}
