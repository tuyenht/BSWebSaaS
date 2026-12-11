<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\InvoiceDesk;
use App\Modules\Billing\Support\InvoiceLocks;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\BuyerKind;
use App\Modules\Shared\Contracts\EInvoiceIssuer;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * A paid order whose customer's invoice details could not be read into an invoice when the payment was
 * applied has no original invoice and a `buyer_details` item waiting for staff. Once staff have put the
 * customer's details right (SaveBillingAccount), this requests the original, made out to the details as
 * they are now (BillingCustomer::toSnapshot()), and resolves the item as fixed, in one transaction (2125):
 * so every paid order has its one original once its account loads. Refused while the details still cannot
 * be read (account_unreadable), or when the order has no such item waiting (nothing_waiting: requested
 * already, by another click too). Staff only (platform.billing.manage), never in a support session. Locks:
 * the checkout, the item, then the invoice. Audit lines name the person; the issuer is asked after the
 * commit.
 */
final readonly class RequestOriginalAfterAccountFix
{
    public function __construct(private BillingAccess $access, private SupportSession $support, private EInvoiceIssuer $issuer) {}

    /**
     * @return string the original invoice's ulid
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws InvoiceRefused nothing_waiting · account_unreadable
     */
    public function handle(User $actor, string $checkoutUlid): string
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        $provider = $this->issuer->provider();

        $ulid = InvoiceLocks::run(static function (InvoiceLocks $locks) use ($actor, $checkoutUlid, $provider): string {
            $checkout = $locks->checkout($checkoutUlid) ?? throw new InvoiceRefused(InvoiceRefused::NOTHING_WAITING);
            $item = DB::selectOne(<<<'SQL'
                select id, ulid from billing_attention_items
                where checkout_id = ? and kind = 'buyer_details' and resolved_at is null
                for update
                SQL, [Cast::int($checkout->id)]);
            if (! $item instanceof stdClass) {
                throw new InvoiceRefused(InvoiceRefused::NOTHING_WAITING);
            }
            $buyer = self::buyer(Cast::int($checkout->tenant_id), Cast::string($checkout->gateway))
                ?? throw new InvoiceRefused(InvoiceRefused::ACCOUNT_UNREADABLE);

            $invoice = $locks->requestOriginal(Cast::int($checkout->id), $buyer, $provider);
            DB::update(
                "update billing_attention_items set resolution = 'fixed', resolved_by = ?, updated_at = now() where id = ?",
                [Cast::int($actor->getKey()), Cast::int($item->id)],
            );
            InvoiceDesk::audit($actor, 'billing.invoice.requested', ['invoice' => $invoice, 'code' => Cast::string($checkout->code), 'after' => 'account_fixed']);
            InvoiceDesk::audit($actor, 'billing.attention_item.resolved', [
                'item' => Cast::string($item->ulid), 'code' => Cast::string($checkout->code), 'resolution' => 'fixed', 'note' => null,
            ]);

            return $invoice;
        });

        InvoiceDesk::ask($ulid);

        return $ulid;
    }

    /**
     * The buyer the customer's account at $gateway holds now, loaded as a stored row is (the constructor puts
     * it in one spelling), or null when there is no account or its values make no invoice: the same reading
     * as when the payment was applied.
     */
    private static function buyer(int $tenantId, string $gateway): ?BillingCustomer
    {
        $account = DB::selectOne(<<<'SQL'
            select t.ulid as tenant_ulid, a.buyer_kind, a.buyer_name, a.tax_code, a.address, a.invoice_email
            from tenants t join billing_accounts a on a.tenant_id = t.id and a.gateway = ?
            where t.id = ?
            SQL, [$gateway, $tenantId]);
        $kind = $account instanceof stdClass && is_string($account->buyer_kind) ? BuyerKind::tryFrom($account->buyer_kind) : null;
        if (! $account instanceof stdClass || $kind === null) {
            return null;
        }
        try {
            return new BillingCustomer(trim(Cast::string($account->tenant_ulid)), $kind, Cast::string($account->buyer_name),
                is_string($account->tax_code) ? $account->tax_code : null, is_string($account->address) ? $account->address : null,
                Cast::string($account->invoice_email));
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
