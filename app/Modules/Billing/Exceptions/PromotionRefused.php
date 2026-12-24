<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A change to one of the platform's promotions that cannot be made, for a reason staff should read in plain
 * words. Nothing was written. The message IS the reason key; text() is the reason in the current language.
 * $item, when set, is the catalog code of the item the reason is about, for a screen to mark its row.
 */
final class PromotionRefused extends RuntimeException
{
    public const string NOT_FOUND = 'not_found';

    public const string NAME_REQUIRED = 'name_required';

    /** A name, a legal basis, a note or a reason longer than its column. */
    public const string TEXT_TOO_LONG = 'text_too_long';

    public const string AUDIENCE_INVALID = 'audience_invalid';

    /** The end is not after the start. */
    public const string DATES_INVALID = 'dates_invalid';

    /** The number of uses, in all or for one customer, is not a whole number from 1. */
    public const string LIMIT_INVALID = 'limit_invalid';

    public const string BUDGET_INVALID = 'budget_invalid';

    /** Not 4–20 letters A–Z and digits. */
    public const string CODE_INVALID = 'code_invalid';

    public const string CODE_REQUIRED = 'code_required';

    /** Another promotion has the code, or had it: a code is used by one promotion for good. */
    public const string CODE_TAKEN = 'code_taken';

    /** A benefit is not one percent from 0.01 to 100, nor one amount from 1 đồng. */
    public const string BENEFIT_INVALID = 'benefit_invalid';

    /** Two benefits for the same item. */
    public const string BENEFIT_TWICE = 'benefit_twice';

    public const string TOO_MANY_BENEFITS = 'too_many_benefits';

    public const string BENEFIT_REQUIRED = 'benefit_required';

    public const string ITEM_NOT_FOUND = 'item_not_found';

    /** An AI pack or a feature: promotions are for plans and services. */
    public const string ITEM_NOT_ALLOWED = 'item_not_allowed';

    public const string PLAN_NOT_SOLD = 'plan_not_sold';

    /** It is approved or stopped: its terms are fixed. */
    public const string TERMS_FIXED = 'terms_fixed';

    /** Someone saved it after the person saving or submitting it opened it. */
    public const string CHANGED_SINCE = 'changed_since';

    /** It is not a draft, so it was submitted already. */
    public const string NOT_A_DRAFT = 'not_a_draft';

    public const string START_REQUIRED = 'start_required';

    /** Its end has passed already. */
    public const string END_PASSED = 'end_passed';

    /** It is for a list of customers and the list is empty. */
    public const string LIST_EMPTY = 'list_empty';

    /** It is not waiting for a decision (any more). */
    public const string NOT_WAITING = 'not_waiting';

    /** It was taken back and submitted again after the approver opened it. */
    public const string SUBMITTED_AGAIN = 'submitted_again';

    /** The approver created it, submitted it or last set its terms. */
    public const string OWN_PROMOTION = 'own_promotion';

    public const string LEGAL_BASIS_REQUIRED = 'legal_basis_required';

    public const string REASON_REQUIRED = 'reason_required';

    /** Only an approved promotion can be stopped. */
    public const string NOT_APPROVED = 'not_approved';

    /** It is for everyone: it has no list of customers. */
    public const string FOR_EVERYONE = 'for_everyone';

    /** Its list of customers cannot change while it waits for a decision, once rejected or once stopped. */
    public const string LIST_FIXED = 'list_fixed';

    /** It is approved with neither a number of uses nor a budget: its list is its only limit. */
    public const string LIST_IS_THE_LIMIT = 'list_is_the_limit';

    /** No customer chosen, or more than 200 at once. */
    public const string CUSTOMERS_INVALID = 'customers_invalid';

    public const string CUSTOMER_NOT_FOUND = 'customer_not_found';

    /** A use of theirs stands: they stay on the list. */
    public const string CUSTOMER_HAS_USED = 'customer_has_used';

    /** What was refunded so far of a line is not a whole number from 0 to all the parts it paid for. */
    public const string SHARE_INVALID = 'share_invalid';

    public const string TAKE_BACK_REASON_REQUIRED = 'take_back_reason_required';

    public const string ORDER_NOT_FOUND = 'order_not_found';

    /** Only a paid order is refunded: one not paid yet gives its use back when it is cancelled. */
    public const string ORDER_NOT_PAID = 'order_not_paid';

    public const string ORDER_WITHOUT_PROMOTION = 'order_without_promotion';

    /** A line named as refunded is not one of the order's. */
    public const string LINE_NOT_FOUND = 'line_not_found';

    /** A line of the order is left out: each is named, with 0 when nothing of it was refunded. */
    public const string LINE_MISSING = 'line_missing';

    /** What was taken back so far is not what the person was shown: a refund was recorded since. */
    public const string TAKEN_BACK_SINCE = 'taken_back_since';

    /** What was refunded so far takes back no more than the refunds before did. */
    public const string NOTHING_TO_TAKE_BACK = 'nothing_to_take_back';

    /** The money counted on the promotion is less than what is taken back: it is corrected first (`billing:reconcile-promotions --fix`). */
    public const string COUNTER_TOO_LOW = 'counter_too_low';

    /** The database refused the write, or it was rolled back: nothing changed. */
    public const string NOT_RECORDED = 'not_recorded';

    public function __construct(public readonly string $reason, ?Throwable $previous = null, public readonly ?string $item = null)
    {
        parent::__construct($reason, 0, $previous);
    }

    public function text(): string
    {
        return __('billing.promotion.refusal.'.$this->reason);
    }
}
