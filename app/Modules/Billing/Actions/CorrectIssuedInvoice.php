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
 * Staff correct what they typed for an issued invoice, once (2123's guard records the values it replaced
 * and when, and refuses a second correction): its series and number, and its lookup code or link when one
 * was given (a lookup value left out is simply filled in with it, which uses nothing). The correction names
 * who made it (corrected_by). It puts right a typing mistake on our row only: a wrong legal invoice is
 * corrected on Bkav by a replacement or an adjustment invoice, and two invoices typed with each other's
 * numbers cannot be swapped this way (docs/runbooks/billing-einvoices.md). Staff only
 * (platform.billing.manage), never in a support session. One Audit line names the person with the old and
 * new values; after the commit the customer is e-mailed the corrected invoice.
 */
final readonly class CorrectIssuedInvoice
{
    public function __construct(private BillingAccess $access, private SupportSession $support) {}

    /**
     * $lookupCode, $lookupUrl: null keeps what the invoice has. $seen: the details the person was shown
     * (InvoiceSeen::details); null: no check.
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws InvoiceRefused invoice_not_found · not_issued · already_corrected · changed · nothing_to_correct · number_taken · and what InvoiceDesk refuses
     */
    public function handle(User $actor, string $invoiceUlid, string $series, int|string $number, ?string $lookupCode = null, ?string $lookupUrl = null, ?string $seen = null): void
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $typed = ['series' => InvoiceDesk::series($series), 'number' => InvoiceDesk::number($number),
            'lookup_code' => InvoiceDesk::lookupCode($lookupCode), 'lookup_url' => InvoiceDesk::lookupUrl($lookupUrl)];

        InvoiceLocks::run(static function (InvoiceLocks $locks) use ($actor, $invoiceUlid, $typed, $seen): void {
            $invoice = $locks->invoice($invoiceUlid) ?? throw new InvoiceRefused(InvoiceRefused::INVOICE_NOT_FOUND);
            if ($invoice->status !== 'issued') {
                throw new InvoiceRefused(InvoiceRefused::NOT_ISSUED);
            }
            if ($invoice->corrected_at !== null) {
                throw new InvoiceRefused(InvoiceRefused::ALREADY_CORRECTED);
            }
            InvoiceSeen::unchanged($seen, InvoiceSeen::details(Cast::string($invoice->series), Cast::int($invoice->number),
                Cast::stringOrNull($invoice->lookup_code), Cast::stringOrNull($invoice->lookup_url), false));
            $before = ['series' => $invoice->series, 'number' => Cast::int($invoice->number), 'lookup_code' => $invoice->lookup_code, 'lookup_url' => $invoice->lookup_url];
            $after = array_merge($before, array_filter($typed, static fn (string|int|null $v): bool => $v !== null));
            // only a change of something given is a correction; a lookup value left out is filled in with it
            $corrects = $after['series'] !== $before['series'] || $after['number'] !== $before['number']
                || ($before['lookup_code'] !== null && $after['lookup_code'] !== $before['lookup_code'])
                || ($before['lookup_url'] !== null && $after['lookup_url'] !== $before['lookup_url']);
            if (! $corrects) {
                throw new InvoiceRefused(InvoiceRefused::NOTHING_TO_CORRECT);
            }
            $locks->write($invoice, [...$after, 'corrected_by' => Cast::int($actor->getKey())]);
            InvoiceDesk::audit($actor, 'billing.invoice.corrected', [
                'invoice' => $invoiceUlid, 'code' => InvoiceDesk::code(Cast::int($invoice->checkout_id)), 'from' => $before, 'to' => $after,
            ]);
        });

        InvoiceDesk::mail($invoiceUlid, corrected: true);
    }
}
