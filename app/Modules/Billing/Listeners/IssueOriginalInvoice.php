<?php

declare(strict_types=1);

namespace App\Modules\Billing\Listeners;

use App\Modules\Billing\Events\CheckoutPaid;
use App\Modules\Billing\Support\InvoiceDesk;
use Illuminate\Support\Facades\DB;

/**
 * Once a payment is applied and committed (CheckoutPaid), asks the issuer for its original invoice. Not the
 * only way in: the `billing:issue-invoices` sweep asks again for every original still requested, so an
 * event lost after the commit leaves the invoice waiting, never forgotten. Nothing to ask when the
 * customer's invoice details could not be read (a `buyer_details` item waits for staff instead).
 */
final class IssueOriginalInvoice
{
    public function handle(CheckoutPaid $event): void
    {
        if (! $event->invoiceRequested) {
            return;
        }
        $ulid = DB::table('einvoices as e')->join('billing_checkouts as c', 'c.id', '=', 'e.checkout_id')
            ->where('c.ulid', $event->checkoutUlid)->where('e.kind', 'original')->value('e.ulid');
        if (is_string($ulid)) {
            InvoiceDesk::ask($ulid);
        }
    }
}
