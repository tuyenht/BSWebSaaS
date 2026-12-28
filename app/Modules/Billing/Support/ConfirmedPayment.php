<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

/**
 * What confirming a transfer did (ConfirmPayment): applied (the checkout is paid and what it pays for
 * applied), already_applied (the same transfer confirmed again: nothing new), recorded (money that cannot
 * pay this checkout waits for staff as a transfer item: the checkout was paid by another transfer, was
 * cancelled, its subscription has ended or moved on, or the money came too late for it) or already_recorded
 * (that transfer waits on this checkout already).
 */
final readonly class ConfirmedPayment
{
    public const string APPLIED = 'applied';

    public const string ALREADY_APPLIED = 'already_applied';

    public const string RECORDED = 'recorded';

    public const string ALREADY_RECORDED = 'already_recorded';

    /**
     * @param  bool  $invoiceRequested  applied: the original invoice was requested (false: the customer's
     *                                  invoice details could not be read, and staff are told)
     * @param  list<string>  $kept  applied: the website's feature keys a value given by hand kept from what the plan gives
     * @param  string|null  $why  recorded: why it pays nothing here: the order is `paid` or `cancelled`, its plan `ended` (or its time to be paid at all) or `changed`, or the money came `late`
     * @param  bool  $mailed  applied: the «đã nhận tiền» mail to the customer was handed over (false: no usable address, or sending it failed)
     * @param  bool  $overdue  recorded, `changed`: the order changes a running plan and the bank received the money after its time to pay
     */
    public function __construct(
        public string $result,
        public string $checkoutUlid,
        public string $code,
        public bool $invoiceRequested = false,
        public array $kept = [],
        public bool $mailed = false,
        public ?string $why = null,
        public bool $overdue = false,
    ) {}
}
