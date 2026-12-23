<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Notifications\PaymentReceived;
use App\Modules\Shared\Support\MailText;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;

/**
 * What the mails about an unpaid renewal say (PlanPastDue, PlanEnding): the website by its name and address,
 * the order code and the amount, the transfer that pays it, and the moment the customer is told the plan
 * ends unless it is paid, in the website's time zone. Text only, taken once in the transaction that wrote it, so the queued mail
 * says what was promised whatever changes before it is sent. No id and no reference of ours in it.
 */
final readonly class RenewalNotice
{
    public function __construct(
        public string $site,
        public ?string $host,
        public string $code,
        public int $amountVnd,
        public string $bankBin,
        public string $accountNumber,
        public string $accountName,
        public string $transferContent,
        /** 10:05 ngày 15/01/2027 (GMT+7) */
        public string $endsAt,
    ) {}

    /**
     * The moment $at (stored in UTC) on the clock of zone $zone, to the minute, never later than $at. The time
     * is said with the day: the customer has until that time, not until the day's end.
     */
    public static function moment(CarbonImmutable $at, string $zone): string
    {
        $local = $at->setTimezone($zone);

        return __('billing.mail.ends_at', [
            'time' => $local->format('H:i'), 'date' => $local->format('d/m/Y'), 'zone' => SiteTime::offsetName($local->getOffset()),
        ], 'vi');
    }

    /** @return array<string, string> the values of the mails' lines, the Markdown of those someone typed neutralised */
    public function facts(): array
    {
        return [
            'site' => MailText::plain($this->host === null ? $this->site : "{$this->site} ({$this->host})"),
            'code' => $this->code, 'amount' => PaymentReceived::vnd($this->amountVnd), 'bank' => $this->bankBin,
            'number' => $this->accountNumber, 'name' => MailText::plain($this->accountName), 'content' => $this->transferContent, 'ends' => $this->endsAt,
        ];
    }
}
