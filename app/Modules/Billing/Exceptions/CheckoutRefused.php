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
 * for a plan already: changing it is a plan change) · not_cancellable (the checkout is paid already) ·
 * checkout_not_found · reference_taken (that transfer already paid another checkout) · underpaid (less
 * was received than is due) · custom_plan_missing (a custom plan is asked for while the catalog holds no
 * custom plan: `billing:fill-catalog-defaults`) · amount_invalid (the amount received is not a whole number
 * of đồng above zero) · reference_invalid (the bank reference is empty, too long, or not plain letters,
 * digits and signs) · reference_used (:code: that transfer pays order :code) · reference_waiting (:code:
 * that transfer waits for staff on order :code, and can pay only another order of the same customer for the
 * same amount) · reference_settled (:code: that transfer was refunded or moved on order :code) ·
 * reference_dismissed (that transfer was once recorded by mistake and dismissed: using it again needs a note)
 * · not_payable_here (a renewal, an upgrade or an add-on: its payment is applied by the step that opens such orders) ·
 * bought_foreign (the website holds languages bought on top written by hand: an operator moves them to the
 * gift first) · not_applied (the payment could not be applied and nothing was written: try again) ·
 * paid_through_gateway (a checkout of a gateway that records its payments itself: nothing to confirm).
 *
 * A reason may name an order code (:code); params() holds it for text().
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

    public const string NOT_CANCELLABLE = 'not_cancellable';

    public const string CHECKOUT_NOT_FOUND = 'checkout_not_found';

    public const string REFERENCE_TAKEN = 'reference_taken';

    public const string UNDERPAID = 'underpaid';

    public const string CUSTOM_PLAN_MISSING = 'custom_plan_missing';

    public const string AMOUNT_INVALID = 'amount_invalid';

    public const string REFERENCE_INVALID = 'reference_invalid';

    public const string REFERENCE_USED = 'reference_used';

    public const string REFERENCE_WAITING = 'reference_waiting';

    public const string REFERENCE_SETTLED = 'reference_settled';

    public const string REFERENCE_DISMISSED = 'reference_dismissed';

    public const string NOT_PAYABLE_HERE = 'not_payable_here';

    public const string BOUGHT_FOREIGN = 'bought_foreign';

    public const string NOT_APPLIED = 'not_applied';

    public const string PAID_THROUGH_GATEWAY = 'paid_through_gateway';

    /**
     * @param  array<string, string>  $params  what the reason's text names (:code, an order code)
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
