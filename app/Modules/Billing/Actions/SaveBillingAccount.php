<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\BillingAccountRefused;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\BuyerKind;
use App\Modules\Shared\Billing\GatewayUnavailable;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;

/**
 * A customer's invoice details at the bound payment gateway (billing_accounts, billing-pricing-spec §2.2 e,
 * §13.3): who the e-invoices are made out to — a person, or a company with its tax code and address — and
 * the e-mail they go to. handle() is for platform staff holding `platform.billing.manage`; forCustomer() for
 * the account owner of the customer, from one of its websites. One account serves every website of the
 * customer, so what is saved here is on the later invoices of all of them. Both save the same way:
 *
 *  1. Each field is checked first and every refusal is said in the user's language, field by field: a
 *     name (or a company's address) of nothing but spaces, no-break spaces, zero-width or other invisible
 *     characters is no name; a tax code is 10 digits, 10-3 for a branch, or 12; the invoice e-mail has
 *     the shape name@domain.tld in plain ASCII, one a mail can be sent to (filter_var).
 *  2. The buyer is built with BillingCustomer::forEntry() and only its values are written (the text in
 *     one spelling), never what was typed: the one way typed buyer data reaches billing_accounts
 *     (tests/Arch/BillingAccountWriterTest.php).
 *  3. The gateway learns the customer (ensureCustomer) OUTSIDE any database transaction: an automatic
 *     gateway asks its API, and a connection must never hold a transaction open across that call. When it
 *     does not answer, nothing is written and the person is told to try again later.
 *  4. Then one transaction at READ COMMITTED: the account is added, or, when the insert conflicts on any
 *     of the table's unique keys (ON CONFLICT DO NOTHING with no target: (tenant_id, gateway) and
 *     (gateway, client reference) alike, so two saves of one customer at the same moment never raise a
 *     23505 on the second key outside the first's arbiter), whoever holds it is read again: the
 *     customer's own account at this gateway is loaded under a row lock and the buyer fields that differ
 *     are changed; a client reference another customer's account holds is a plain refusal
 *     (gateway_conflict): nothing is saved, and staff are told to have it checked (the customer's own
 *     form says to contact support: BillingAccountRefused::textForCustomer()). Who the account belongs to,
 *     the gateway and its client reference never change. One Audit line names who saved and which fields
 *     changed (never their values: the buyer's personal data stays out of the log). A value the database
 *     still refuses (23514) is a plain refusal, never a raw error.
 *
 * A customer moved to the trash (tenants.deleted_at) is not found: its details are not changed any more.
 */
final readonly class SaveBillingAccount
{
    public const int NAME_MAX = 255;

    public const int ADDRESS_MAX = 400;

    public const int EMAIL_MAX = 254;

    /** The buyer fields of billing_accounts, as the input names them. */
    public const array FIELDS = ['buyer_kind', 'buyer_name', 'tax_code', 'address', 'invoice_email'];

    /** billing_accounts_tax_code_check (2121): 10 digits, 10-3 for a branch, or 12. */
    private const string TAX_CODE = '/\A(?:[0-9]{10}(?:-[0-9]{3})?|[0-9]{12})\z/';

    /** An address mail is delivered to: a local part, @, and a domain with a top-level label, ASCII only. */
    private const string EMAIL = '/\A[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}\z/';

    /** A character a reader sees: not a space of any kind, not a control, format (zero-width) or combining mark. */
    private const string VISIBLE = '/[^\s\p{Z}\p{Cc}\p{Cf}\p{M}]/u';

    public function __construct(private BillingAccess $access, private BillingGateway $gateway, private OpenCheckout $checkout, private SupportSession $support) {}

    /**
     * @param  array<string, mixed>  $input  buyer_kind (person|company), buyer_name, tax_code, address, invoice_email
     * @return array{created: bool, changed: list<string>} whether the account was added, and the fields written
     *
     * @throws AuthorizationException without platform.billing.manage, or in a support session
     * @throws ValidationException a field refused, with its reason
     * @throws BillingAccountRefused customer_not_found · gateway_unavailable · gateway_conflict · invalid
     */
    public function handle(User $actor, string $tenantUlid, array $input): array
    {
        $this->support->forbid();
        $this->access->authorize($actor);
        self::outsideTransaction();

        $tenantId = DB::table('tenants')->where('ulid', $tenantUlid)->whereNull('deleted_at')->value('id');
        if (! is_numeric($tenantId)) {
            throw new BillingAccountRefused(BillingAccountRefused::CUSTOMER_NOT_FOUND);
        }

        return $this->save($actor, (int) $tenantId, $tenantUlid, $input);
    }

    /**
     * The same details saved by the customer itself, from its website $siteUlid: whoever may pay for that
     * website (OpenCheckout::authorizedSite: never in a support session; `billing.manage` on the website and
     * the platform switch on, neither asked of platform billing staff) AND is the account owner of the customer
     * (tenants.owner_user_id), asked of everyone. A member the owner gave `billing.manage` pays and reads but
     * does not change who the invoices are made out to, and staff who are not the account owner use handle().
     * The customer is the website's, never named by the caller.
     *
     * The owner is read again, under a lock, in the transaction that writes: someone who stops being the
     * account owner while the gateway is asked saves nothing.
     *
     * The support session is read from the request, which a queued job does not have: a caller that queues this
     * refuses the support session itself, before queueing.
     *
     * @param  array<string, mixed>  $input  as handle()
     * @return array{created: bool, changed: list<string>} as handle()
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused checkout_off · site_not_found (staff)
     * @throws ValidationException a field refused, with its reason
     * @throws BillingAccountRefused gateway_unavailable · gateway_conflict · invalid (textForCustomer())
     */
    public function forCustomer(User $actor, string $siteUlid, array $input): array
    {
        // first: the authorization enters the website's tenancy, which would clear a caller's own
        self::outsideTransaction();
        $site = $this->checkout->authorizedSite($actor, $siteUlid);

        $customer = DB::table('tenants')->where('id', $site['tenant'])->where('owner_user_id', $actor->getKey())->whereNull('deleted_at')->value('ulid');
        if (! is_string($customer)) {
            throw new AuthorizationException;
        }

        return $this->save($actor, $site['tenant'], $customer, $input, asOwner: true);
    }

    /**
     * Steps 1 to 4 of the class, once $actor may save the details of customer $tenantId; $asOwner when that is
     * for being its account owner, which must still hold when the details are written.
     *
     * @param  array<string, mixed>  $input
     * @return array{created: bool, changed: list<string>}
     *
     * @throws AuthorizationException $asOwner, and the actor is the account owner no more
     */
    private function save(User $actor, int $tenantId, string $tenantUlid, array $input, bool $asOwner = false): array
    {
        $customer = self::buyer($tenantUlid, $input);

        try {
            $clientRef = $this->gateway->ensureCustomer($customer);
        } catch (GatewayUnavailable $e) {
            throw new BillingAccountRefused(BillingAccountRefused::GATEWAY_UNAVAILABLE, $e);
        }

        try {
            return DB::transaction(fn (): array => $this->write($actor, $tenantId, $tenantUlid, $clientRef, $customer, $asOwner));
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23514') {
                throw new BillingAccountRefused(BillingAccountRefused::INVALID, $e);
            }
            if (($e->errorInfo[0] ?? null) === '23505' && self::violated($e) === 'billing_accounts_client_ref_unique') {
                throw new BillingAccountRefused(BillingAccountRefused::GATEWAY_CONFLICT, $e);
            }

            throw $e;
        }
    }

    /**
     * The buyer as typed, checked field by field and then built by forEntry(): also how staff put the buyer
     * of a requested or failed invoice right (CorrectInvoiceBuyer).
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public static function buyer(string $tenantUlid, array $input): BillingCustomer
    {
        $errors = [];

        $kind = BuyerKind::tryFrom(Cast::string($input['buyer_kind'] ?? null));
        if ($kind === null) {
            $errors['buyer_kind'] = __('billing.account.kind_required');
        }
        $company = $kind === BuyerKind::Company;

        $name = self::tidy($input['buyer_name'] ?? null);
        if ($name === null || ! self::visible($name)) {
            $errors['buyer_name'] = __('billing.account.name_required');
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['buyer_name'] = __('billing.account.name_too_long', ['max' => self::NAME_MAX]);
        }

        $taxCode = self::tidy($input['tax_code'] ?? null);
        if ($taxCode === null) {
            if ($company) {
                $errors['tax_code'] = __('billing.account.tax_code_required');
            }
        } elseif (preg_match(self::TAX_CODE, $taxCode) !== 1) {
            $errors['tax_code'] = __('billing.account.tax_code_shape');
        }

        $address = self::tidy($input['address'] ?? null);
        if ($address === null || ! self::visible($address)) {
            if ($company) {
                $errors['address'] = __('billing.account.address_required');
            } elseif ($address !== null) {
                $errors['address'] = __('billing.account.address_invisible');
            }
        } elseif (mb_strlen($address) > self::ADDRESS_MAX) {
            $errors['address'] = __('billing.account.address_too_long', ['max' => self::ADDRESS_MAX]);
        }

        $email = self::tidy($input['invoice_email'] ?? null);
        if ($email === null) {
            $errors['invoice_email'] = __('billing.account.email_required');
        } elseif (strlen($email) > self::EMAIL_MAX) {
            $errors['invoice_email'] = __('billing.account.email_too_long', ['max' => self::EMAIL_MAX]);
        } elseif (preg_match(self::EMAIL, $email) !== 1 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['invoice_email'] = __('billing.account.email_shape');
        }

        if ($errors !== [] || $name === null || $email === null) {
            throw ValidationException::withMessages($errors);
        }

        try {
            return BillingCustomer::forEntry($tenantUlid, $kind, $name, $taxCode, $address, $email);
        } catch (InvalidArgumentException) {
            // the checks above hold everything forEntry() refuses; a refusal here is one they missed
            throw ValidationException::withMessages(['buyer_name' => __('billing.account.refusal.invalid')]);
        }
    }

    /**
     * Adds the account, or changes the existing one's buyer fields, inside the caller's transaction.
     *
     * @return array{created: bool, changed: list<string>}
     *
     * @throws AuthorizationException $asOwner, and the actor is the account owner no more
     */
    private function write(User $actor, int $tenantId, string $tenantUlid, string $clientRef, BillingCustomer $customer, bool $asOwner): array
    {
        // ON CONFLICT and the lock below rely on each statement seeing what others committed before it
        $isolation = Cast::string(DB::scalar("select current_setting('transaction_isolation')"));
        if ($isolation !== 'read committed') {
            throw new LogicException("Billing writes run at READ COMMITTED, not {$isolation}.");
        }

        // FOR SHARE: the owner stays who it is until the details are written
        if ($asOwner && DB::selectOne('select 1 as owner from tenants where id = ? and owner_user_id = ? and deleted_at is null for share', [$tenantId, Cast::int($actor->getKey())]) === null) {
            throw new AuthorizationException;
        }

        $gateway = $this->gateway->key();
        $buyer = [
            'buyer_kind' => $customer->buyerKind->value,
            'buyer_name' => $customer->buyerName,
            'tax_code' => $customer->taxCode,
            'address' => $customer->address,
            'invoice_email' => $customer->invoiceEmail,
        ];

        $added = DB::selectOne(<<<'SQL'
            INSERT INTO billing_accounts (tenant_id, gateway, gateway_client_ref, buyer_kind, buyer_name, tax_code, address, invoice_email)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT DO NOTHING
            RETURNING id
            SQL, [$tenantId, $gateway, $clientRef, ...array_values($buyer)]);

        if ($added !== null) {
            $changed = array_keys(array_filter($buyer, static fn (?string $value): bool => $value !== null));
            Catalog::audit($actor, 'billing.account.created', ['customer' => $tenantUlid, 'gateway' => $gateway, 'fields' => $changed]);

            return ['created' => true, 'changed' => $changed];
        }

        // a unique key is held: by the customer's own account at this gateway (saved before, or by a save
        // that ran at the same moment and committed first: ON CONFLICT waited for it), or by another
        // customer's account holding the client reference the gateway answered
        $stored = DB::selectOne(<<<'SQL'
            SELECT id, buyer_kind, buyer_name, tax_code, address, invoice_email::text AS invoice_email
            FROM billing_accounts WHERE tenant_id = ? AND gateway = ?
            FOR UPDATE
            SQL, [$tenantId, $gateway]);
        if (! is_object($stored)) {
            $holder = DB::table('billing_accounts')->where('gateway', $gateway)->where('gateway_client_ref', $clientRef)->value('tenant_id');
            if (is_numeric($holder) && (int) $holder !== $tenantId) {
                throw new BillingAccountRefused(BillingAccountRefused::GATEWAY_CONFLICT);
            }

            throw new LogicException('The billing account the insert conflicted with cannot be found.');
        }

        $set = [];
        foreach ($buyer as $column => $value) {
            $was = $stored->{$column} ?? null;
            if ($value !== (is_string($was) ? $was : null)) {
                $set[$column] = $value;
            }
        }
        if ($set === []) {
            return ['created' => false, 'changed' => []];
        }

        $assignments = implode(', ', array_map(static fn (string $column): string => "{$column} = ?", array_keys($set)));
        DB::update("UPDATE billing_accounts SET {$assignments}, updated_at = now() WHERE id = ?", [...array_values($set), Cast::int($stored->id ?? null)]);

        $changed = array_keys($set);
        Catalog::audit($actor, 'billing.account.updated', ['customer' => $tenantUlid, 'gateway' => $gateway, 'fields' => $changed]);

        return ['created' => false, 'changed' => $changed];
    }

    private static function outsideTransaction(): void
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('Saving a billing account asks the payment gateway: call it outside any database transaction.');
        }
    }

    /** $value in the spelling BillingCustomer keeps (each run of control characters one space, no space at either end); blank or not text is null. */
    private static function tidy(mixed $value): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $value = preg_replace(['/\p{Cc}+/u', '/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u'], [' ', ''], $value);

        return $value === null || $value === '' ? null : $value;
    }

    /**
     * The unique constraint a 23505 names. Only the name in PostgreSQL's first line is read, never the key
     * values or the SQL after it, which carry the buyer's details.
     */
    private static function violated(QueryException $e): ?string
    {
        return preg_match('/unique constraint "([^"]+)"/', $e->getPrevious()?->getMessage() ?? $e->getMessage(), $m) === 1 ? $m[1] : null;
    }

    private static function visible(string $value): bool
    {
        return preg_match(self::VISIBLE, $value) === 1;
    }
}
