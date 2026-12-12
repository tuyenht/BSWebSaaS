<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\InvoiceDesk;
use App\Modules\Billing\Support\InvoiceLocks;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Staff ask again («xuất lại») for failed original invoices, one or a batch: each goes back to requested on
 * the same row, never a new original (a checkout has one), and the issuer is asked after the commit. A
 * batch locks all its checkouts first in ascending id, then the invoices (InvoiceLocks), and is written
 * whole or not at all: an invoice that is not a failed original refuses the batch (not_failed;
 * invoice_not_found for one that does not exist). Staff only (platform.billing.manage), never in a support
 * session. One Audit line per invoice names the person.
 */
final readonly class RetryInvoice
{
    public function __construct(private BillingAccess $access, private SupportSession $support) {}

    /**
     * @param  list<string>  $invoiceUlids
     * @return int how many were asked again
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws InvoiceRefused invoice_not_found · not_failed
     */
    public function handle(User $actor, array $invoiceUlids): int
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $ulids = array_values(array_unique($invoiceUlids));
        if ($ulids === []) {
            return 0;
        }

        InvoiceLocks::run(static function (InvoiceLocks $locks) use ($actor, $ulids): void {
            $invoices = $locks->invoices($ulids);
            foreach ($ulids as $ulid) {
                $invoice = $invoices[$ulid] ?? throw new InvoiceRefused(InvoiceRefused::INVOICE_NOT_FOUND);
                if ($invoice->status !== 'failed' || $invoice->kind !== 'original') {
                    throw new InvoiceRefused(InvoiceRefused::NOT_FAILED);
                }
            }
            foreach ($invoices as $ulid => $invoice) {
                $locks->write($invoice, ['status' => 'requested']);
                InvoiceDesk::audit($actor, 'billing.invoice.retried', ['invoice' => $ulid, 'code' => InvoiceDesk::code(Cast::int($invoice->checkout_id))]);
            }
        });

        foreach ($ulids as $ulid) {
            InvoiceDesk::ask($ulid);
        }

        return count($ulids);
    }
}
