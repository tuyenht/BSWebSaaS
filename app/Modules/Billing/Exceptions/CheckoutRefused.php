<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A checkout that cannot be opened, cancelled or paid for a reason the customer or staff should read in
 * plain words: a condition of the running system, so a RuntimeException. Callers catch it by its own type,
 * before any wider catch (GatewayUnavailable is a RuntimeException too). Nothing was written. The message
 * IS the reason key; text() is the reason in the current language.
 *
 * Reasons: transfer_account_missing (no bank account to receive the money is set:
 * `billing:transfer-account`) · amount_too_large (the amount due has more digits than a VietQR transfer
 * carries) · gateway_not_supported (the bound gateway takes no checkout opened here) · zero_total (nothing
 * to pay: never a checkout) · checkout_off (customers cannot pay online yet: the platform switch
 * `billing.checkout_enabled` is off) · account_missing (the customer has no invoice details at the gateway
 * yet) · site_not_found · open_exists (a checkout for that subscription or website is waiting for payment
 * already, or was opened at the same moment: staff cancel it first) · already_subscribed (the website pays
 * for a plan already: changing it is a plan change) · pending_site_exists (another website of the customer
 * waits for its first plan to be paid: a customer has one such website at a time) · pending_site_ending (:date: that
 * other website's order is past its time to pay and staff check its money: a new one after that day at the
 * latest) · first_plan_ending (:date: the same of the website's own first plan, never paid) · total_changed (the
 * amount due is no longer the one the buyer was shown) · not_cancellable (the checkout is paid already) ·
 * checkout_not_found · reference_taken (that transfer already paid another checkout) · underpaid (less
 * was received than is due) · custom_plan_missing (a custom plan is asked for while the catalog holds no
 * custom plan: `billing:fill-catalog-defaults`) · amount_invalid (the amount received is not a whole number
 * of đồng above zero) · reference_invalid (the bank reference is empty, too long, or not plain letters,
 * digits and signs) · received_in_future (the received time staff typed is after now: the wrong day or
 * zone) · received_before_order (the received time is before the order was opened: the wrong day or zone) · reference_used (:code: that transfer pays order :code) · reference_waiting (:code:
 * that transfer waits for staff on order :code, and can pay only another order of the same customer for the
 * same amount) · reference_settled (:code: that transfer was refunded or moved on order :code) ·
 * reference_dismissed (that transfer was once recorded by mistake and dismissed: using it again needs a note)
 * · not_payable_here (an order of a kind sold from a later step, an AI top-up: nothing applies it yet) ·
 * bought_foreign (the website holds languages bought on top written by hand: an operator moves them to the
 * gift first) · not_applied (the payment could not be applied and nothing was written: try again) ·
 * paid_through_gateway (a checkout of a gateway that records its payments itself: nothing to confirm).
 *
 * A plan change paid now (ChangeSitePlan): plan_not_running (the website has no plan in its paid period to
 * change: buy one, or pay the renewal first) · not_an_upgrade (the plan asked for costs no more than the one
 * running, or an add-on takes away something the custom plan holds: that change waits for the next
 * period) · nothing_added (a custom plan asked for that adds nothing to the plan running) · two_tax_rates
 * (the two plans are taxed at different rates: staff change it by hand) · plan_changed (the running plan
 * changed while the order was being made: try again) · period_ending (the period's last day is under way:
 * change the plan in the next period).
 *
 * A change from the next period (SchedulePlanChange): not_a_downgrade (the next period chosen, at its
 * cycle, costs no less than the running plan's next period at its own: a bigger plan is paid now) ·
 * committed (the website's commitment runs past this period, a paid move up included: it changes, or a
 * customer stops it (CancelSubscription), from the last period of the commitment on) · reason_required (staff changing a plan by hand say
 * why), and plan_not_running, plan_changed as above.
 *
 * The next period paid already (a renewal paid early, RenewalCheckouts): renewal_paid (what the next period
 * is on cannot change any more, nor the plan stop at the period end: staff settle it by hand).
 *
 * A past due plan set to go on (CancelSubscription, staff): plan_past_due (its period is over and unpaid:
 * it goes on once the renewal order for the period it owes is paid, or staff stop it).
 *
 * Staff resolving what waits for them (ResolveAttention, ResolveAttentionItem): item_not_found ·
 * already_resolved (someone resolved it already: nothing changed) · note_required (dismissing a transfer
 * says why) · not_a_transfer (missing invoice details are put right by requesting the invoice, not here) ·
 * move_same_order (a transfer moves to another order, not the one it waits on) · nothing_to_resolve (the
 * order has nothing waiting for staff) · transfers_waiting (the money for a cancelled order is settled
 * transfer by transfer: some still wait).
 *
 * A promotion's code typed with a first plan or an order of services (PromotionCodes, PromotionBill,
 * PromotionUses): promotion_invalid (no such code, one not running yet, or one kept for customers this one is
 * not among: one answer for the three) · promotion_ended (its end has passed, or it was stopped) ·
 * promotion_used_up (its number of uses or its money is spent, or less is left than this order takes) ·
 * promotion_already_used (the customer used it as often as each may) · promotion_not_for_this (nothing in it
 * applies to what is bought, or nothing can be taken off its price) · promotion_throttled (:minutes, and
 * `seconds`: too many codes that do not work were tried).
 *
 * A reason may name an order code (:code), minutes or a day (:date); params() holds them for text().
 */
final class CheckoutRefused extends RuntimeException
{
    public const string TRANSFER_ACCOUNT_MISSING = 'transfer_account_missing';

    public const string AMOUNT_TOO_LARGE = 'amount_too_large';

    public const string GATEWAY_NOT_SUPPORTED = 'gateway_not_supported';

    public const string ZERO_TOTAL = 'zero_total';

    public const string CHECKOUT_OFF = 'checkout_off';

    public const string ACCOUNT_MISSING = 'account_missing';

    public const string SITE_NOT_FOUND = 'site_not_found';

    public const string OPEN_EXISTS = 'open_exists';

    public const string ALREADY_SUBSCRIBED = 'already_subscribed';

    /** Another website of the customer waits for its first plan to be paid: one such website at a time. */
    public const string PENDING_SITE_EXISTS = 'pending_site_exists';

    /** The amount due is not the one the buyer was shown: nothing is ordered at another price. */
    public const string TOTAL_CHANGED = 'total_changed';

    /** The same, and that website can neither pay its order nor get a new one: its money is being checked until its plan is given up (:date). */
    public const string PENDING_SITE_ENDING = 'pending_site_ending';

    /** The website's first plan, never paid, leaves too little time to pay a new order: none until it is given up (:date). */
    public const string FIRST_PLAN_ENDING = 'first_plan_ending';

    public const string NOT_CANCELLABLE = 'not_cancellable';

    public const string CHECKOUT_NOT_FOUND = 'checkout_not_found';

    public const string REFERENCE_TAKEN = 'reference_taken';

    public const string UNDERPAID = 'underpaid';

    public const string CUSTOM_PLAN_MISSING = 'custom_plan_missing';

    public const string AMOUNT_INVALID = 'amount_invalid';

    public const string REFERENCE_INVALID = 'reference_invalid';

    /** The bank's received time staff typed is after now. */
    public const string RECEIVED_IN_FUTURE = 'received_in_future';

    /** The bank's received time staff typed is before the minute the order (or the one the transfer moves from) was opened. */
    public const string RECEIVED_BEFORE_ORDER = 'received_before_order';

    public const string REFERENCE_USED = 'reference_used';

    public const string REFERENCE_WAITING = 'reference_waiting';

    public const string REFERENCE_SETTLED = 'reference_settled';

    public const string REFERENCE_DISMISSED = 'reference_dismissed';

    public const string NOT_PAYABLE_HERE = 'not_payable_here';

    public const string BOUGHT_FOREIGN = 'bought_foreign';

    public const string NOT_APPLIED = 'not_applied';

    public const string PAID_THROUGH_GATEWAY = 'paid_through_gateway';

    public const string ITEM_NOT_FOUND = 'item_not_found';

    public const string ALREADY_RESOLVED = 'already_resolved';

    public const string NOTE_REQUIRED = 'note_required';

    public const string NOT_A_TRANSFER = 'not_a_transfer';

    public const string MOVE_SAME_ORDER = 'move_same_order';

    public const string NOTHING_TO_RESOLVE = 'nothing_to_resolve';

    public const string TRANSFERS_WAITING = 'transfers_waiting';

    public const string PLAN_NOT_RUNNING = 'plan_not_running';

    public const string NOT_AN_UPGRADE = 'not_an_upgrade';

    public const string TWO_TAX_RATES = 'two_tax_rates';

    public const string PLAN_CHANGED = 'plan_changed';

    public const string NOTHING_ADDED = 'nothing_added';

    public const string PERIOD_ENDING = 'period_ending';

    public const string NOT_A_DOWNGRADE = 'not_a_downgrade';

    public const string COMMITTED = 'committed';

    public const string REASON_REQUIRED = 'reason_required';

    /** The next period is paid already (a renewal paid early): what it is on stays as paid. */
    public const string RENEWAL_PAID = 'renewal_paid';

    /** A past due plan set to go on: it goes on only once the renewal for the period it owes is paid. */
    public const string PLAN_PAST_DUE = 'plan_past_due';

    /** A staff change applied now that changes nothing: the plan running, or the custom plan's features as held. */
    public const string NO_CHANGE = 'no_change';

    /** No such code, one not running yet, or one kept for other customers: never told apart. */
    public const string PROMOTION_INVALID = 'promotion_invalid';

    public const string PROMOTION_ENDED = 'promotion_ended';

    public const string PROMOTION_USED_UP = 'promotion_used_up';

    public const string PROMOTION_ALREADY_USED = 'promotion_already_used';

    public const string PROMOTION_NOT_FOR_THIS = 'promotion_not_for_this';

    /** Too many codes that do not work: params `minutes` and `seconds` say how long to wait. */
    public const string PROMOTION_THROTTLED = 'promotion_throttled';

    /**
     * @param  array<string, string>  $params  what the reason's text names (:code, an order code; :minutes; :date, a day in Vietnam)
     */
    public function __construct(public readonly string $reason, ?Throwable $previous = null, public readonly array $params = [])
    {
        parent::__construct($reason, 0, $previous);
    }

    public function text(): string
    {
        return __('billing.refusal.'.$this->reason, $this->params);
    }
}
