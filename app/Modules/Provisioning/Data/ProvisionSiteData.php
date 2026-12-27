<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Data;

/**
 * Inputs to provision one site end-to-end. The same DTO drives An Vinh and every
 * future site (this is the SaaS control-plane primitive, not a one-off seeder).
 */
final readonly class ProvisionSiteData
{
    /**
     * @param  list<string>  $locales  enabled locales (the default must be included)
     * @param  list<string>  $modules  entitled module keys
     * @param  array<string, mixed>  $profile  optional site_profiles column values
     * @param  ?int  $tenantId  the existing customer a NEW website goes to (wins over $tenantName)
     * @param  ?string  $newTenantName  create a new customer with this name for a NEW website
     *                                  (wins over both; refused when the hostname already has a website)
     * @param  bool  $allowSameName  with $newTenantName: create it even if a customer already has that name
     * @param  ?int  $newTenantPlanId  with $newTenantName: the plan the new customer starts on (a plan on sale),
     *                                 written with the customer, so its first website and its history carry it
     * @param  ?string  $newTenantPhone  with $newTenantName: the new customer's contact phone, in any typed form
     * @param  ?int  $actorUserId  the staff member making the website: the customer's history and the trail
     *                             name them (null: the console or a seeder, "Hệ thống")
     * @param  ?string  $newTenantUlid  with $newTenantName: the code (a ulid) the new customer gets, chosen by
     *                                  the caller so a run that stops midway can tell whether it made it
     * @param  bool  $allowOverLimit  make a NEW website even when the customer has every website its plan
     *                                allows — staff only (the console's «Tạo website», which shows the limit
     *                                first), and only with $actorUserId; recorded with who, the limit and
     *                                the count. Every other caller keeps the limit.
     * @param  bool  $deferActivation  the caller opens the website itself, once it has judged it (the sign-up's
     *                                 website job, which judges its trial first): a NEW website is left at
     *                                 `provisioning`, and an existing one keeps whatever status it has, so a re-run
     *                                 never opens a website that was closed. Off for every other caller.
     * @param  bool  $awaitsPayment  a NEW website its customer buys, which waits for its first payment: it starts on
     *                               the free plan whatever plan the customer has, and may be the one website past
     *                               the customer's limit (SiteLimit::roomForAwaiting), refused while another waits
     *                               (SiteAwaitsPaymentException). Only with $deferActivation: the caller judges
     *                               whether it may be open before it is paid for.
     * @param  bool  $askedAsTrial  with $awaitsPayment: its customer asked for it as the free trial, which its history
     *                              keeps (TenantHistory::ASKED_AS_TRIAL)
     * @param  ?string  $newSiteUlid  the code (a ulid) a NEW website gets, chosen by the caller so a later run can
     *                                tell the website it made from any other
     *
     * $tenantName alone (find-or-create by name) is kept for seeders and tests: names are not unique,
     * so operator-facing callers pass $tenantId or $newTenantName (see site:provision).
     */
    public function __construct(
        public string $tenantName,
        public string $siteName,
        public string $hostname,
        public string $ownerEmail,
        public string $ownerName,
        public ?string $ownerPassword = null,
        public string $defaultLocale = 'vi',
        public array $locales = ['vi'],
        public array $modules = [],
        public ?int $tenantId = null,
        public array $profile = [],
        public ?string $newTenantName = null,
        public bool $allowSameName = false,
        public ?int $newTenantPlanId = null,
        public ?string $newTenantPhone = null,
        public ?int $actorUserId = null,
        public ?string $newTenantUlid = null,
        public bool $allowOverLimit = false,
        public bool $deferActivation = false,
        public bool $awaitsPayment = false,
        public ?string $newSiteUlid = null,
        public bool $askedAsTrial = false,
    ) {}
}
