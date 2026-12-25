<?php

declare(strict_types=1);

namespace App\Modules\Shared\Sites;

use SensitiveParameter;

/**
 * A further website a customer buys (PaidWebsiteStarter): what it is, the ready plan and how it is paid
 * (`monthly` or `yearly`), the total the person was shown (whole đồng, tax included: the order is made for
 * that amount or not at all), and who its invoices are made out to. Never the customer: that is the current
 * website's.
 */
final readonly class PaidWebsite
{
    /**
     * @param  string  $hostname  the platform subdomain it starts on
     * @param  string  $locale  its default language
     * @param  array<string, mixed>  $buyer  buyer_kind, buyer_name, tax_code, address, invoice_email as typed (personal data)
     */
    public function __construct(
        public string $name,
        public string $hostname,
        public string $locale,
        public string $planCode,
        public string $cycle,
        public int $shownVnd,
        #[SensitiveParameter]
        public array $buyer,
    ) {}
}
