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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Staff put right the buyer on an invoice not issued yet (requested or failed): who it is made out to and
 * where it goes. The typed buyer is checked field by field and built with BillingCustomer::forEntry()
 * (SaveBillingAccount::buyer), and only its toSnapshot() is written: the shape billing_accounts keeps, so
 * the issuer never gets what the account form would refuse. An issued invoice's buyer is frozen
 * (buyer_frozen): the law corrects it by a replacement or an adjustment invoice. A replacement or an adjustment
 * withdrawn is never asked again, but Bkav may have issued it all the same: its buyer is put right to match before it
 * is recorded, only by a caller who says so ($evenWithdrawn; else withdrawn). The customer's own invoice details
 * (billing_accounts) are not changed here. Staff only (platform.billing.manage), never in a support session.
 * One Audit line names the person and which fields changed, never their values.
 */
final readonly class CorrectInvoiceBuyer
{
    public function __construct(private BillingAccess $access, private SupportSession $support) {}

    /**
     * @param  array<string, mixed>  $input  buyer_kind (person|company), buyer_name, tax_code, address, invoice_email
     * @param  string|null  $seen  the buyer the person was shown (InvoiceSeen::buyer); null: no check
     * @param  bool  $evenWithdrawn  the person knows the request was withdrawn
     * @return list<string> the fields that changed
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws ValidationException a field refused, with its reason
     * @throws InvoiceRefused invoice_not_found · buyer_frozen · withdrawn · changed
     */
    public function handle(User $actor, string $invoiceUlid, array $input, ?string $seen = null, bool $evenWithdrawn = false): array
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $tenantUlid = DB::table('einvoices as e')->join('billing_checkouts as c', 'c.id', '=', 'e.checkout_id')
            ->join('tenants as t', 't.id', '=', 'c.tenant_id')->where('e.ulid', $invoiceUlid)->value('t.ulid');
        if (! is_string($tenantUlid)) {
            throw new InvoiceRefused(InvoiceRefused::INVOICE_NOT_FOUND);
        }
        $buyer = SaveBillingAccount::buyer($tenantUlid, $input);

        return InvoiceLocks::run(static function (InvoiceLocks $locks) use ($actor, $invoiceUlid, $buyer, $seen, $evenWithdrawn): array {
            $invoice = $locks->invoice($invoiceUlid) ?? throw new InvoiceRefused(InvoiceRefused::INVOICE_NOT_FOUND);
            if ($invoice->status === 'issued') {
                throw new InvoiceRefused(InvoiceRefused::BUYER_FROZEN);
            }
            if (! $evenWithdrawn && $invoice->status === 'failed' && $invoice->kind !== 'original') {
                throw new InvoiceRefused(InvoiceRefused::WITHDRAWN);
            }
            $old = json_decode(Cast::string($invoice->buyer_snapshot), true, flags: JSON_THROW_ON_ERROR);
            InvoiceSeen::unchanged($seen, InvoiceSeen::buyer($old));
            $new = $buyer->toSnapshot();
            $changed = array_values(array_filter(SaveBillingAccount::FIELDS,
                static fn (string $f): bool => (is_array($old) ? $old[$f] ?? null : null) !== ($new[$f] ?? null)));
            if ($changed === []) {
                return [];
            }
            $locks->write($invoice, ['buyer_snapshot' => InvoiceLocks::snapshot($buyer)]);
            InvoiceDesk::audit($actor, 'billing.invoice.buyer_corrected', [
                'invoice' => $invoiceUlid, 'code' => InvoiceDesk::code(Cast::int($invoice->checkout_id)), 'fields' => $changed,
            ]);

            return $changed;
        });
    }
}
