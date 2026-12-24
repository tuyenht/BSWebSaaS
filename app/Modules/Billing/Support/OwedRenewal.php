<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\OpenRenewal;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\RenewalHeldBack;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What a plan whose period ended unpaid owes, and whether its customer can pay it now and be told so: the one
 * answer the period roll (RollPeriod) promises an end day, reminds and ends by. Either the renewal order to
 * pay, the bank account to pay it to and the address to write to, or $why not:
 *
 *  - a RenewalHeldBack reason: staff must price the next period by hand (OpenRenewal::nextPeriod());
 *  - zero_total: the next period costs nothing, so billing:renew opens no order for it;
 *  - checkout_off, transfer_account_missing: customers cannot pay at all now (CheckoutSwitch, TransferAccount);
 *  - transfer_waiting: money received for one of the plan's orders waits for staff (a transfer item);
 *  - no_address: the customer's invoice details give no address a mail can go to;
 *  - no_order: no renewal order for that period waits for its payment (billing:renew opens it).
 *
 * An order past its time to pay counts: a late transfer still pays it (ConfirmPayment). Reads only. Read
 * under the subscription's lock it stands until the commit for the order and the transfers: every writer of
 * them takes that lock first (OpenRenewal, ConfirmPayment, ExpireBilling, CancelSubscription, CancelCheckout).
 */
final readonly class OwedRenewal
{
    public const string CHECKOUT_OFF = 'checkout_off';

    public const string TRANSFER_ACCOUNT_MISSING = CheckoutRefused::TRANSFER_ACCOUNT_MISSING;

    public const string TRANSFER_WAITING = 'transfer_waiting';

    public const string NO_ADDRESS = 'no_address';

    public const string ZERO_TOTAL = 'zero_total';

    public const string NO_ORDER = 'no_order';

    /** Not an answer of of(): a renewal paid for the period no longer fits the plan (RollPeriod's STUCK). */
    public const string PAID_UNFIT = 'paid_unfit';

    /** Not an answer of of(): the order its customer was told to pay is gone and another one was opened (OpenRenewal). */
    public const string ORDER_REPLACED = 'order_replaced';

    private function __construct(
        /** The renewal order (id, code, amount_vnd) to pay; null exactly when $why says why not. */
        public ?stdClass $order,
        public ?TransferAccount $account,
        /** The address the customer's invoices go to. */
        public ?string $email,
        public ?string $why,
        /** Whether $why is a RenewalHeldBack reason. */
        public bool $heldBack = false,
    ) {}

    public static function of(int $subscriptionId): self
    {
        try {
            if (OpenRenewal::nextPeriod($subscriptionId)->totals['amount'] === 0) {
                return self::cannot(self::ZERO_TOTAL);
            }
        } catch (RenewalHeldBack $e) {
            return self::cannot($e->reason, true);
        }
        if (! CheckoutSwitch::enabled()) {
            return self::cannot(self::CHECKOUT_OFF);
        }
        $account = TransferAccount::current();
        if ($account === null) {
            return self::cannot(self::TRANSFER_ACCOUNT_MISSING);
        }
        if (self::transferWaiting($subscriptionId)) {
            return self::cannot(self::TRANSFER_WAITING);
        }
        $email = self::address($subscriptionId);
        if ($email === null) {
            return self::cannot(self::NO_ADDRESS);
        }
        $order = RenewalCheckouts::waitingFitting($subscriptionId);

        return $order === null ? self::cannot(self::NO_ORDER) : new self($order, $account, $email, null);
    }

    private static function cannot(string $why, bool $heldBack = false): self
    {
        return new self(null, null, null, $why, $heldBack);
    }

    /** What staff read in the roll's output for $why. */
    public static function text(string $why): string
    {
        return match ($why) {
            self::CHECKOUT_OFF => 'checkout is switched off, so its customer cannot pay',
            self::TRANSFER_ACCOUNT_MISSING => 'no bank account is set to receive transfers, so its customer cannot pay',
            self::TRANSFER_WAITING => 'money received for one of its orders waits for staff to settle it',
            self::NO_ADDRESS => 'its customer has no invoice address a mail can go to: staff put the invoice details right',
            self::ZERO_TOTAL => 'its next period costs nothing, so no renewal order is opened: staff settle it by hand',
            self::NO_ORDER => 'no renewal order waits for its payment (billing:renew opens it)',
            self::PAID_UNFIT => 'a renewal paid for this period no longer fits the plan',
            default => (new RenewalHeldBack($why))->text(),
        };
    }

    /** The address the customer's invoices go to, or null when there is none a mail can go to. */
    private static function address(int $subscriptionId): ?string
    {
        $stored = DB::scalar(<<<'SQL'
            select a.invoice_email from billing_accounts a join subscriptions s on s.tenant_id = a.tenant_id
            where s.id = ? and a.gateway = 'self'
            SQL, [$subscriptionId]);
        $email = is_string($stored) ? trim($stored) : '';

        return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
    }

    private static function transferWaiting(int $subscriptionId): bool
    {
        return DB::table('billing_attention_items as i')->join('billing_checkouts as c', 'c.id', '=', 'i.checkout_id')
            ->where('c.subscription_id', $subscriptionId)->where('i.kind', 'transfer')->whereNull('i.resolved_at')->exists();
    }
}
