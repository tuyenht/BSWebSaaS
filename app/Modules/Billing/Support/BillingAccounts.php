<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Staff's read of a customer's invoice details at the bound payment gateway (billing_accounts), for the
 * staff who check or correct them (SaveBillingAccount writes them): `platform.billing.view` (the billing and
 * support roles) or a super admin. The customer is named by its ulid, never by an id. The gateway's client
 * reference is not shown: staff have nothing to do with it.
 */
final readonly class BillingAccounts
{
    public function __construct(private BillingAccess $access, private BillingGateway $gateway) {}

    /**
     * The customer's account at this gateway; null when it has none (or no customer has that ulid, or the
     * customer is in the trash).
     *
     * @return array{buyer_kind: string, buyer_name: string, tax_code: string|null, address: string|null, invoice_email: string, updated_at: CarbonImmutable}|null
     *
     * @throws AuthorizationException without platform.billing.view
     */
    public function find(User $actor, string $tenantUlid): ?array
    {
        $this->access->authorizeView($actor);

        return $this->account('t.ulid', $tenantUlid);
    }

    /**
     * The same account for a reader that has authorized its caller already and read the customer from the
     * website the caller is on (CustomerBilling::buyer()).
     *
     * @return array{buyer_kind: string, buyer_name: string, tax_code: string|null, address: string|null, invoice_email: string, updated_at: CarbonImmutable}|null
     */
    public function ofCustomer(int $tenantId): ?array
    {
        return $this->account('t.id', $tenantId);
    }

    /** @return array{buyer_kind: string, buyer_name: string, tax_code: string|null, address: string|null, invoice_email: string, updated_at: CarbonImmutable}|null */
    private function account(string $column, int|string $customer): ?array
    {
        $row = DB::table('billing_accounts as a')
            ->join('tenants as t', 't.id', '=', 'a.tenant_id')
            ->where($column, $customer)
            ->whereNull('t.deleted_at')
            ->where('a.gateway', $this->gateway->key())
            ->first(['a.buyer_kind', 'a.buyer_name', 'a.tax_code', 'a.address', DB::raw('a.invoice_email::text as invoice_email'), 'a.updated_at']);
        if ($row === null) {
            return null;
        }

        return [
            'buyer_kind' => Cast::string($row->buyer_kind),
            'buyer_name' => Cast::string($row->buyer_name),
            'tax_code' => is_string($row->tax_code) ? $row->tax_code : null,
            'address' => is_string($row->address) ? $row->address : null,
            'invoice_email' => Cast::string($row->invoice_email),
            'updated_at' => CarbonImmutable::parse(Cast::string($row->updated_at)),
        ];
    }

    /**
     * The customer's client reference at this gateway, for a writer that has authorized its caller already
     * (OpenCheckout sends it with a checkout); null when the customer has no account here or is in the
     * trash. Never shown to anyone.
     */
    public function clientRef(int $tenantId): ?string
    {
        $ref = DB::table('billing_accounts as a')
            ->join('tenants as t', 't.id', '=', 'a.tenant_id')
            ->where('a.tenant_id', $tenantId)
            ->whereNull('t.deleted_at')
            ->where('a.gateway', $this->gateway->key())
            ->value('a.gateway_client_ref');

        return is_string($ref) ? $ref : null;
    }
}
