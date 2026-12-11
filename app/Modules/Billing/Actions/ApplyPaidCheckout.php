<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\SiteComposition;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\BuyerKind;
use App\Modules\Shared\Contracts\EInvoiceIssuer;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\SetSitePlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * What a checkout pays for, applied in the transaction that has just marked it paid (ConfirmPayment), by
 * its purpose:
 *  - new: the website's first plan. Its pending subscription becomes active, its first period starting now
 *    (a month, or a year for a yearly plan; a commitment runs from now too); the website is put on the plan
 *    it pays for (SetSitePlan: the plan of the subscription's item, the custom plan's own for a custom plan)
 *    and given what the plan's set in force gives it (SiteComposition, inside the website's tenancy that
 *    the transaction was opened as). Pending and active both count in the item counters, so nothing moves
 *    there;
 *  - service: an order of services changes no subscription;
 *  - renew, upgrade, addon: refused (not_payable_here), nothing written. No order of these kinds can be
 *    opened yet: the step that opens them decides how their payment is applied (a renewal paid early
 *    extends the running period; an upgrade or add-on moves its set in force), with their checkout's shape.
 *
 * Then the original invoice is requested in the same transaction (an `einvoices` row, `requested`), made out
 * to the customer's invoice details as they are at this moment (BillingCustomer::toSnapshot()). When those
 * details cannot be read into an invoice (no account at the checkout's gateway, or values no invoice takes)
 * the payment still stands: no invoice, a `buyer_details` attention item for staff and an Audit line; the
 * original is requested when staff have put the details right.
 *
 * The caller authorizes and holds, FOR UPDATE, the subscription (when the checkout has one) and the checkout.
 * Locks after that: the website's stage (the customer row, the website row, each feature's lock), then the
 * invoice.
 */
final readonly class ApplyPaidCheckout
{
    /** Why the website's plan changed, in the customer's history. */
    public const string PLAN_REASON = 'Khách thanh toán gói website';

    public function __construct(
        private SetSitePlan $plans,
        private SiteComposition $composition,
        private EInvoiceIssuer $issuer,
    ) {}

    /**
     * @param  stdClass  $checkout  id, ulid, code, tenant_id, site_id, purpose, gateway (paid by this transaction)
     * @param  stdClass|null  $subscription  id, site_id, item_id, kind, cycle, status (locked)
     * @return array{invoice: bool, email: string|null, kept: list<string>}
     *
     * @throws CheckoutRefused not_payable_here
     */
    public function handle(BillingLocks $locks, User $actor, stdClass $checkout, ?stdClass $subscription): array
    {
        $kept = [];
        switch ($checkout->purpose) {
            case 'new':
                $kept = $this->start($locks, $checkout, $subscription ?? throw new LogicException('A new plan is paid with its subscription.'));
                break;
            case 'service':
                break;
            default:
                throw new CheckoutRefused(CheckoutRefused::NOT_PAYABLE_HERE);
        }

        return [...$this->requestInvoice($locks, $actor, $checkout), 'kept' => $kept];
    }

    /**
     * The website's first plan: active from now, the website on it, what it gives written.
     *
     * @return list<string> the keys a value given by hand kept
     */
    private function start(BillingLocks $locks, stdClass $checkout, stdClass $subscription): array
    {
        if ($subscription->kind !== 'plan' || $subscription->status !== 'pending' || $subscription->site_id === null
            || Cast::int($subscription->site_id) !== Cast::int($checkout->site_id)) {
            throw new LogicException('A new plan starts a pending plan subscription of the checkout\'s website.');
        }
        $subscriptionId = Cast::int($subscription->id);
        $siteId = Cast::int($subscription->site_id);

        $started = DB::update(<<<'SQL'
            update subscriptions
            set status = 'active', current_period_start = now(),
                current_period_end = now() + case when cycle = 'yearly' then interval '1 year' else interval '1 month' end,
                commitment_ends_at = case when commitment_months is null then null else now() + make_interval(months => commitment_months) end,
                updated_at = now()
            where id = ? and status = 'pending'
            SQL, [$subscriptionId]);
        if ($started !== 1) {
            throw new LogicException('A pending plan held for update is started by this update.');
        }
        $planId = DB::table('billing_items')->where('id', Cast::int($subscription->item_id))->value('plan_id');
        if (! is_numeric($planId)) {
            throw new LogicException('A plan subscription\'s item names the plan it puts the website on.');
        }

        $locks->site($siteId);
        $this->plans->handle($siteId, (int) $planId, self::PLAN_REASON);
        $running = clone $subscription;
        $running->status = 'active';

        return $this->composition->applyInTenancy($locks, $running)['kept'];
    }

    /**
     * The original invoice requested for the buyer as the account holds them now, or, when the account cannot
     * be read into an invoice, a `buyer_details` item for staff. The address the customer's invoices (and the
     * «đã nhận tiền» mail) go to, when there is a usable one.
     *
     * @return array{invoice: bool, email: string|null}
     */
    private function requestInvoice(BillingLocks $locks, User $actor, stdClass $checkout): array
    {
        $locks->invoice();
        $account = DB::selectOne(<<<'SQL'
            select t.ulid as tenant_ulid, a.buyer_kind, a.buyer_name, a.tax_code, a.address, a.invoice_email
            from tenants t left join billing_accounts a on a.tenant_id = t.id and a.gateway = ?
            where t.id = ?
            SQL, [Cast::string($checkout->gateway), Cast::int($checkout->tenant_id)]);
        $buyer = $account instanceof stdClass ? self::buyer($account) : null;
        $checkoutId = Cast::int($checkout->id);

        if ($buyer === null) {
            DB::table('billing_attention_items')->insert([
                'ulid' => (string) Str::ulid(), 'checkout_id' => $checkoutId, 'kind' => 'buyer_details', 'created_by' => Cast::int($actor->getKey()),
            ]);
            Catalog::audit($actor, 'billing.invoice.buyer_unreadable', [
                'checkout' => Cast::string($checkout->ulid), 'code' => Cast::string($checkout->code), 'has_account' => $account instanceof stdClass && $account->buyer_kind !== null,
            ]);
            $email = $account instanceof stdClass && is_string($account->invoice_email) ? trim($account->invoice_email) : '';

            return ['invoice' => false, 'email' => filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email];
        }

        DB::table('einvoices')->insert([
            'ulid' => (string) Str::ulid(), 'checkout_id' => $checkoutId, 'kind' => 'original', 'provider' => $this->issuer->provider(),
            'status' => 'requested', 'buyer_snapshot' => json_encode($buyer->toSnapshot(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);

        return ['invoice' => true, 'email' => filter_var($buyer->invoiceEmail, FILTER_VALIDATE_EMAIL) === false ? null : $buyer->invoiceEmail];
    }

    /** The buyer the account holds, or null when there is no account or its values make no invoice. */
    private static function buyer(stdClass $account): ?BillingCustomer
    {
        $kind = is_string($account->buyer_kind) ? BuyerKind::tryFrom($account->buyer_kind) : null;
        if ($kind === null) {
            return null;
        }
        try {
            return new BillingCustomer(
                trim(Cast::string($account->tenant_ulid)),
                $kind,
                Cast::string($account->buyer_name),
                is_string($account->tax_code) ? $account->tax_code : null,
                is_string($account->address) ? $account->address : null,
                Cast::string($account->invoice_email),
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
