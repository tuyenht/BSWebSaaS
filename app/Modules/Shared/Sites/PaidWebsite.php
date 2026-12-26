<?php

declare(strict_types=1);

namespace App\Modules\Shared\Sites;

use SensitiveParameter;

/**
 * A further website a customer buys (PaidWebsiteStarter): what it is, what it is sold with (a ready plan, paid
 * `monthly` or `yearly`, or a plan the customer put together, paid monthly: one of the two), the total the person was shown (whole đồng, tax included: the order is made for
 * that amount or not at all), and who its invoices are made out to. Never the customer: that is the current
 * website's.
 *
 * Or, with `trial`, a website that starts as the free trial instead: nothing is bought, so nothing of an order
 * goes with it (no plan, features, term or invoice details, and a total of 0).
 */
final readonly class PaidWebsite
{
    /** `lookFrom` of a choice that was offered and left at «none»; '' says it was not offered. */
    public const string NO_LOOK = 'none';

    /** @var array<array-key, mixed> feature item code → quantity as asked, sorted by code: the order it was put together in says nothing */
    public array $composition;

    /**
     * @param  string  $hostname  the platform subdomain it starts on
     * @param  string  $locale  its default language
     * @param  string  $planCode  the ready plan, or '' with a composition
     * @param  array<string, mixed>  $buyer  buyer_kind, buyer_name, tax_code, address, invoice_email as typed (personal data)
     * @param  array<array-key, mixed>  $composition  feature item code → quantity (checked against the catalog by the starter), or [] with a ready plan
     * @param  string  $lookFrom  the website of the same customer it gets its look and menus from (a ulid), NO_LOOK, or '': what an earlier run of the same website was asked for stands
     * @param  bool  $trial  it starts as the free trial: every argument of an order is empty then
     *
     * @throws PaidWebsiteRefused plan_not_on_sale (nothing chosen, or a trial with something of an order) · composition (both, or not paid monthly)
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
        array $composition = [],
        public string $lookFrom = '',
        public bool $trial = false,
    ) {
        if ($trial) {
            if ($planCode !== '' || $composition !== [] || $cycle !== '' || $shownVnd !== 0 || $buyer !== []) {
                throw new PaidWebsiteRefused(PaidWebsiteRefused::PLAN_NOT_ON_SALE);
            }
            $this->composition = [];

            return;
        }
        if ($planCode === '' && $composition === []) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::PLAN_NOT_ON_SALE);
        }
        if ($composition !== [] && ($planCode !== '' || $cycle !== 'monthly')) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::COMPOSITION);
        }
        ksort($composition, SORT_STRING);
        $this->composition = $composition;
    }
}
