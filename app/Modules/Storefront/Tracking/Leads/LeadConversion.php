<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Leads;

/**
 * One lead, as the queue carries it to the ad and analytics platforms: the website it came in on, an
 * event id derived from the lead, when it was sent, and only what the visitor's consent allows —
 * the platforms' own cookie ids and SHA-256 hashes of the email and phone (LeadHashes), never the
 * name, the message, the raw email or phone, nor the visitor's address. No token either: the job
 * reads each tool's token inside the website when it runs.
 *
 * Built only by LeadConversions, from the request that posted the form: `ads` false means no hash and
 * no ad cookie was taken at all.
 */
final readonly class LeadConversion
{
    /**
     * @param  string  $eventId  a UUID derived from the lead, the same on every retry
     * @param  int  $eventTime  when the lead was stored, Unix seconds (UTC)
     * @param  string  $pageUrl  the page the form was sent from, this website's own address without its query
     * @param  bool  $analytics  the visitor's consent cookie grants analytics (a website in consent mode «off» grants it too, read by the job)
     * @param  bool  $ads  the visitor's consent cookie grants ads
     * @param  string|null  $gaClientId  from the `_ga` cookie
     * @param  array<string, string>  $gaSessions  per Google Analytics stream (its measurement id without «G-», upper case), the session id from its `_ga_<stream>` cookie
     * @param  string|null  $phoneHash  SHA-256 of the E.164 digits without the plus
     * @param  string|null  $phoneHashPlus  SHA-256 of the E.164 form with the plus
     */
    public function __construct(
        public int $siteId,
        public string $eventId,
        public int $eventTime,
        public string $pageUrl,
        public ?string $userAgent,
        public bool $analytics,
        public bool $ads,
        public ?string $gaClientId = null,
        public array $gaSessions = [],
        public ?string $emailHash = null,
        public ?string $phoneHash = null,
        public ?string $phoneHashPlus = null,
        public ?string $fbp = null,
        public ?string $fbc = null,
        public ?string $ttp = null,
    ) {}
}
