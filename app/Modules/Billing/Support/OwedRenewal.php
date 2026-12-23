<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\OpenRenewal;
use App\Modules\Billing\Exceptions\RenewalHeldBack;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What a plan whose period ended unpaid owes, and whether its customer can pay it now: the one answer the
 * period roll (RollPeriod) promises an end day, reminds and ends by. Either the renewal order to pay and the
 * bank account to pay it to, or $why it cannot be paid through no fault of the customer's:
 *
 *  - a RenewalHeldBack reason: staff must price the next period by hand (OpenRenewal::heldBack());
 *  - checkout_off, account_missing: customers cannot pay at all now (CheckoutSwitch, TransferAccount);
 *  - transfer_waiting: money received for one of the plan's orders waits for staff (a transfer item);
 *  - no_order: no renewal order for that period waits for its payment (billing:renew opens it).
 *
 * An order past its time to pay counts: a late transfer still pays it (ConfirmPayment). Reads only. Read
 * under the subscription's lock it stands until the commit for the order and the transfers: every writer of
 * them takes that lock first (OpenRenewal, ConfirmPayment, ExpireBilling, CancelSubscription, CancelCheckout).
 */
final readonly class OwedRenewal
{
    public const string CHECKOUT_OFF = 'checkout_off';

    public const string ACCOUNT_MISSING = 'account_missing';

    public const string TRANSFER_WAITING = 'transfer_waiting';

    public const string NO_ORDER = 'no_order';

    /** Not an answer of of(): a renewal paid for the period no longer fits the plan (RollPeriod's STUCK). */
    public const string PAID_UNFIT = 'paid_unfit';

    private function __construct(
        /** The renewal order (id, code, amount_vnd) to pay; null exactly when $why says why not. */
        public ?stdClass $order,
        public ?TransferAccount $account,
        public ?string $why,
        /** Whether $why is a RenewalHeldBack reason. */
        public bool $heldBack = false,
    ) {}

    public static function of(int $subscriptionId): self
    {
        $hold = OpenRenewal::heldBack($subscriptionId);
        if ($hold !== null) {
            return new self(null, null, $hold, true);
        }
        if (! CheckoutSwitch::enabled()) {
            return new self(null, null, self::CHECKOUT_OFF);
        }
        $account = TransferAccount::current();
        if ($account === null) {
            return new self(null, null, self::ACCOUNT_MISSING);
        }
        if (self::transferWaiting($subscriptionId)) {
            return new self(null, null, self::TRANSFER_WAITING);
        }
        $order = RenewalCheckouts::waitingFitting($subscriptionId);

        return $order === null ? new self(null, null, self::NO_ORDER) : new self($order, $account, null);
    }

    /** What staff read in the roll's output for $why. */
    public static function text(string $why): string
    {
        return match ($why) {
            self::CHECKOUT_OFF => 'checkout is switched off, so its customer cannot pay',
            self::ACCOUNT_MISSING => 'no bank account is set to receive transfers, so its customer cannot pay',
            self::TRANSFER_WAITING => 'money received for one of its orders waits for staff to settle it',
            self::NO_ORDER => 'no renewal order waits for its payment (billing:renew opens it)',
            self::PAID_UNFIT => 'a renewal paid for this period no longer fits the plan',
            default => (new RenewalHeldBack($why))->text(),
        };
    }

    private static function transferWaiting(int $subscriptionId): bool
    {
        return DB::table('billing_attention_items as i')->join('billing_checkouts as c', 'c.id', '=', 'i.checkout_id')
            ->where('c.subscription_id', $subscriptionId)->where('i.kind', 'transfer')->whereNull('i.resolved_at')->exists();
    }
}
