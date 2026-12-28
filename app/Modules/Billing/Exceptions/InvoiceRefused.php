<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use RuntimeException;
use Throwable;

/**
 * An e-invoice write that staff asked for and that cannot be made, for a reason they read in plain words
 * (four languages, text()). Nothing was written. The message IS the reason key.
 *
 * Reasons: invoice_not_found · already_issued (an issued invoice's series and number are never typed again:
 * correct it once, or request a replacement or an adjustment) · not_issued (filling in or correcting needs
 * an issued invoice) · series_invalid · number_invalid · lookup_code_invalid · lookup_url_invalid ·
 * issued_in_future (the issue time is more than 5 minutes ahead: read in the wrong time zone?) ·
 * issued_before_order (the issue time is before the minute the money came in, or the order was opened when
 * later: the wrong zone or day?) ·
 * number_taken (that series and number are on another invoice already) · already_corrected (the one
 * correction was used) · nothing_to_correct · lookup_given (the lookup code or link is there already: a
 * change is the correction) · nothing_to_fill · not_failed (only a failed invoice is asked again) ·
 * buyer_frozen (the buyer of an issued invoice is put right by a replacement or an adjustment) ·
 * account_unreadable (the customer's invoice details still cannot be read into an invoice) ·
 * nothing_waiting (the order has no invoice waiting for its customer's details) · already_replaced (the
 * invoice has a replacement requested or issued) · adjusted (the invoice has an adjustment requested or
 * issued: adjust it again, never replace it) · replaced (the invoice has a replacement: adjust that one) ·
 * adjusts_adjustment (an adjustment is never replaced or adjusted itself) · below_zero (the order's
 * adjustments would take its invoiced amount, before tax or of tax, below zero) · earlier_adjustment (an
 * earlier adjustment of the order is not issued yet: they are issued one at a time, in the order asked) ·
 * several_rates (the order bills more than one tax code or rate: only information is adjusted) ·
 * amount_invalid · issued_before_invoice (the issue time is before that of the invoice it replaces or
 * adjusts) · signs_differ (an adjustment's amount before tax and its tax move opposite ways) · untaxed_vat
 * (tax adjusted on an order not taxed at a rate above 0) · vat_missing (an amount before tax adjusted without
 * the tax its rate gives) · note_required (an adjustment of information only says what it puts right) ·
 * note_too_long (a note or reason over 500 characters) · duplicate_adjustment (the same adjustment of the
 * order is still requested: a second click) · not_withdrawable (only a replacement or an adjustment still
 * requested is withdrawn) · withdrawn (recording one that was withdrawn, for a caller that asks to be told, or
 * putting its buyer right) · changed (someone else saved the invoice since the person was shown it: InvoiceSeen) ·
 * reason_required (a withdrawal says why) · not_written (the database refused the write: nothing changed, try again).
 */
final class InvoiceRefused extends RuntimeException
{
    public const string INVOICE_NOT_FOUND = 'invoice_not_found';

    public const string ALREADY_ISSUED = 'already_issued';

    public const string NOT_ISSUED = 'not_issued';

    public const string SERIES_INVALID = 'series_invalid';

    public const string NUMBER_INVALID = 'number_invalid';

    public const string LOOKUP_CODE_INVALID = 'lookup_code_invalid';

    public const string LOOKUP_URL_INVALID = 'lookup_url_invalid';

    public const string ISSUED_IN_FUTURE = 'issued_in_future';

    public const string ISSUED_BEFORE_ORDER = 'issued_before_order';

    public const string NUMBER_TAKEN = 'number_taken';

    public const string ALREADY_CORRECTED = 'already_corrected';

    public const string NOTHING_TO_CORRECT = 'nothing_to_correct';

    public const string LOOKUP_GIVEN = 'lookup_given';

    public const string NOTHING_TO_FILL = 'nothing_to_fill';

    public const string NOT_FAILED = 'not_failed';

    public const string BUYER_FROZEN = 'buyer_frozen';

    public const string ACCOUNT_UNREADABLE = 'account_unreadable';

    public const string NOTHING_WAITING = 'nothing_waiting';

    public const string ALREADY_REPLACED = 'already_replaced';

    public const string ADJUSTED = 'adjusted';

    public const string REPLACED = 'replaced';

    public const string ADJUSTS_ADJUSTMENT = 'adjusts_adjustment';

    public const string BELOW_ZERO = 'below_zero';

    public const string EARLIER_ADJUSTMENT = 'earlier_adjustment';

    public const string SEVERAL_RATES = 'several_rates';

    public const string AMOUNT_INVALID = 'amount_invalid';

    public const string ISSUED_BEFORE_INVOICE = 'issued_before_invoice';

    public const string SIGNS_DIFFER = 'signs_differ';

    public const string UNTAXED_VAT = 'untaxed_vat';

    public const string VAT_MISSING = 'vat_missing';

    public const string NOTE_REQUIRED = 'note_required';

    public const string NOTE_TOO_LONG = 'note_too_long';

    public const string DUPLICATE_ADJUSTMENT = 'duplicate_adjustment';

    public const string NOT_WITHDRAWABLE = 'not_withdrawable';

    /** The request was withdrawn: its buyer is not changed (CorrectInvoiceBuyer), nor its number recorded (RecordInvoiceIssued), by whoever did not say they know. */
    public const string WITHDRAWN = 'withdrawn';

    /** What the person was shown of the invoice is not what it holds now (InvoiceSeen). */
    public const string CHANGED = 'changed';

    public const string REASON_REQUIRED = 'reason_required';

    public const string NOT_WRITTEN = 'not_written';

    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct($reason, 0, $previous);
    }

    public function text(): string
    {
        return __('billing.invoice.refusal.'.$this->reason);
    }
}
