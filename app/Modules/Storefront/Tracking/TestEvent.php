<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\WaitingPlaces;
use App\Modules\Storefront\Tracking\Leads\LeadConversion;
use App\Modules\Storefront\Tracking\Leads\LeadDestinations;
use App\Modules\Storefront\Tracking\Webhook\LeadWebhookPayload;
use App\Modules\Storefront\Tracking\Webhook\WebhookOutcome;
use App\Modules\Storefront\Tracking\Webhook\WebhookSender;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Theme\Theming\StorefrontSettings;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * «Gửi sự kiện thử» for one tool of the website in context: it never writes data into the customer's
 * analytics or ads account.
 *
 *  - The tool must be saved switched on with an id TrackingProviders accepts (read here, never taken
 *    from the page).
 *  - Tag check, every tool: what a visitor who never consented gets on a public page, decided by the
 *    printer the storefront itself uses (GoogleTag::visitorStatus(), AdPixels::visitorStatus()) — printed,
 *    held until the visitor allows ads, or absent. A tool the storefront does not print yet says so. One
 *    held on a website that switched asking for consent off runs for nobody, and Meta Pixel and TikTok
 *    Pixel run only on the website's own domain: each says what to change, also when the server check
 *    passes (a refused key is said first). The page is not rendered:
 *    a second request through the kernel inside this admin request would share its scoped state
 *    (current site, preview flag, the page's tag and policy collectors) under Octane, and a fetch of
 *    the website's own address would read the edge's cached copy.
 *  - Server check, only for a token usable from the server under the lead sender's rule
 *    (SiteIntegrations::usableCredentials(), which adds the website's `server_side` switch and its plan
 *    for a server-only token):
 *    - GA4: the sample `generate_lead` the lead sender would build, to the validation server
 *      (LeadDestinations::GA4_DEBUG_ENDPOINT), which records nothing; its validationMessages are the
 *      answer. Google does not check the api_secret there.
 *    - Meta: a Graph GET of the pixel with the token (LeadDestinations::metaPixel()), which must answer
 *      the pixel's id. A Conversions API call would count as a real lead unless it carried the
 *      member's own test_event_code, which the screen has no field for.
 *    - TikTok: no server check. Its only no-write channel is the Events API's test_event_code, a code
 *      shown in the pixel's Test Events tab that the screen has no field for, and no documented read
 *      accepts the Events API token; so only the tag check runs.
 *  - One call at most, through LeadDestinations::client() (5 s, no redirects, fixed HTTPS addresses).
 *    The token lives in this call only; logs name the tool, the HTTP status and the platform's error
 *    code — never the token, the address or the reply.
 *  - The webhook is the member's own address, so its test is a real send: one sample lead marked
 *    `"test": true` (LeadWebhookPayload::test()), signed and guarded like a lead (WebhookSender), only
 *    when the webhook is saved switched on and the website's server switch and plan allow sending it.
 *    Logs name its host only.
 */
final readonly class TestEvent
{
    /** The tools whose server check is confirmed not to write anything. */
    public const array SERVER_CHECKS = ['ga4', 'meta'];

    /** The validation codes GA4's validation server answers with (anything else is reported as OTHER). */
    public const array GA4_CODES = ['VALUE_INVALID', 'VALUE_REQUIRED', 'NAME_INVALID', 'NAME_RESERVED', 'VALUE_OUT_OF_BOUNDS', 'EXCEEDED_MAX_ENTITIES', 'NAME_DUPLICATED'];

    /** Meta Graph error codes: a token that is no longer (or never was) valid, an unknown id, no access. */
    private const array META_BAD_TOKEN = [102, 104, 190];

    /** Meta Graph throttling codes (app, user, page and API-method limits): try again later. */
    private const array META_THROTTLED = [4, 17, 32, 613];

    private const array META_BAD_ID = [100, 803];

    /** How many webhook tests may wait on a receiver at once, across the platform (each holds a server worker). */
    public const int WEBHOOK_SLOTS = 2;

    /** The lock key of each slot, followed by its number. */
    public const string WEBHOOK_SLOT_KEY = 'tracking-test:webhook:slot:';

    /** The lock a website holds while one of its webhook tests waits, followed by its site id: one at a time. */
    public const string WEBHOOK_SITE_KEY = 'tracking-test:webhook:site:';

    /**
     * How long a slot is held at most, also when the request is killed before it frees it: longer than a
     * test's worst case, the lookup's 20 s (SystemHostResolver) plus the POST's 5 s
     * (WebhookSender::TIMEOUT), 25 s < 30 s.
     */
    public const int WEBHOOK_SLOT_SECONDS = 30;

    public function __construct(
        private SiteIntegrations $integrations,
        private StorefrontSettings $settings,
        private Entitlement $entitlement,
        private WebhookSender $webhooks,
    ) {}

    /**
     * @return array{outcome: TestEventOutcome, codes: list<string>} $codes: GA4's validation codes, for
     *                                                               Invalid; the webhook's HTTP status, for Refused
     */
    public function run(string $tool): array
    {
        // the caller checks the plan too; this class must not depend on that
        if (! $this->entitlement->featureEnabled(SiteIntegrations::FEATURE_INTEGRATIONS)) {
            return self::result(TestEventOutcome::NotConnected);
        }
        if ($tool === TrackingProviders::WEBHOOK) {
            return $this->webhook();
        }
        $row = $this->integrations->all()[$tool] ?? null;
        if (! $row instanceof SiteIntegration || ! $row->enabled || ! TrackingProviders::accepts($tool, (string) $row->public_id)) {
            return self::result(TestEventOutcome::NotConnected);
        }

        // Every database read (the tag's setting, the token, the plan) happens before the platform call
        // and none after it: the admin request's tenant transaction, opened by its middleware, stays
        // open during the call, so its pooled connection waits idle in it for at most the client's 5 s
        // timeout, at most 5 tests a minute per member and website (IntegrationsSettings::sendTest()).
        $tag = GoogleTag::visitorStatus($tool, $this->settings) ?? AdPixels::visitorStatus($tool, $this->settings, AdPixels::runsOnMainAddress(...))
            ?? ChatWidget::visitorStatus($tool, $this->settings);
        $credentials = $this->credentials($tool);
        $server = $credentials === null ? null : $this->serverCheck($tool, $credentials);
        if ($server !== null && ! $server['outcome']->passed()) {
            return $server;
        }

        return match (true) {
            $tag === 'absent' => self::result(TestEventOutcome::TagMissing),
            // a key the platform takes does not make a tag run that no visitor gets: what to change comes first
            $tag === AdPixels::NEEDS_OWN_DOMAIN => self::result(TestEventOutcome::NeedsOwnDomain),
            $tag === 'held' && ! $this->asksConsent() => self::result(TestEventOutcome::ConsentOff),
            $server !== null => $server,
            $tag === 'printed' => self::result(TestEventOutcome::TagPrinted),
            $tag === 'held' => self::result(TestEventOutcome::WaitingConsent),
            default => self::result(TestEventOutcome::NotPrinted),
        };
    }

    /** Whether the website asks its visitors for consent: only then can a visitor allow a held tag. */
    private function asksConsent(): bool
    {
        $config = $this->settings->get(GoogleTag::SETTINGS_GROUP, GoogleTag::SETTINGS_KEY);

        return is_array($config) && ($config['consent_mode'] ?? null) !== 'off';
    }

    /**
     * Sends the sample lead to the saved webhook. Every database read comes first (see run()).
     * The send runs inside the admin's request, its lookup included: the system resolver's bound
     * (SystemHostResolver, about 10 s, 20 s for a host with no IPv4 answer) plus the 5 s POST, about
     * 25 s at worst for a receiver with a slow nameserver. IntegrationsSettings::TESTS_PER_MINUTE
     * (5 a minute per website) limits how often a website can make the server wait like that; a
     * website has one test waiting at a time, so it never holds more than one of the WEBHOOK_SLOTS
     * that may wait at once across the platform, and takes one of the places all long waits share
     * (WaitingPlaces) last. When its own test, every slot or every place is taken, nothing is sent
     * and the member is told so (Busy), not that the receiver gave no answer.
     *
     * @return array{outcome: TestEventOutcome, codes: list<string>}
     */
    private function webhook(): array
    {
        $hook = $this->integrations->webhook();
        if ($hook === null || ! $hook['enabled']) {
            return self::result(TestEventOutcome::NotConnected);
        }
        if (! $this->serverSideOn()) {
            return self::result(TestEventOutcome::ServerOff);
        }
        $siteId = app(CurrentSite::class)->id();
        $body = LeadWebhookPayload::test((string) Str::ulid(), now(), (string) app(SiteResolver::class)->primaryHostFor($siteId));

        $own = Cache::lock(self::WEBHOOK_SITE_KEY.$siteId, self::WEBHOOK_SLOT_SECONDS);
        if (! $own->get()) {
            Log::info('A webhook test waited: another test of this website was still waiting.', ['site_id' => $siteId]);

            return self::result(TestEventOutcome::Busy);
        }
        try {
            $slot = self::webhookSlot();
            if ($slot === null) {
                Log::info('A webhook test waited: every test slot was taken.', ['site_id' => $siteId]);

                return self::result(TestEventOutcome::Busy);
            }
            try {
                $place = WaitingPlaces::take($siteId, self::WEBHOOK_SLOT_SECONDS);
                if ($place === null) {
                    Log::info('A webhook test waited: no place for a long wait was free for this website.', ['site_id' => $siteId]);

                    return self::result(TestEventOutcome::Busy);
                }
                try {
                    $delivery = $this->webhooks->send($hook['url'], $hook['key'], $body, (string) Str::uuid());
                } finally {
                    WaitingPlaces::giveBack($place);
                }
            } finally {
                $slot->release();
            }
        } finally {
            $own->release();
        }
        if ($delivery->outcome !== WebhookOutcome::Delivered) {
            Log::info('A webhook test was not taken.', ['site_id' => $siteId] + $delivery->logContext());
        }

        return match ($delivery->outcome) {
            WebhookOutcome::Delivered => self::result(TestEventOutcome::Accepted),
            WebhookOutcome::Blocked => self::result(TestEventOutcome::Blocked),
            WebhookOutcome::Refused => self::result(TestEventOutcome::Refused, $delivery->status === null ? [] : [(string) $delivery->status]),
            WebhookOutcome::Failed => self::result(TestEventOutcome::Unreachable, $delivery->status === null ? [] : [(string) $delivery->status]),
        };
    }

    /** A free slot for one webhook test, held until released; null when all WEBHOOK_SLOTS are taken. */
    private static function webhookSlot(): ?Lock
    {
        for ($i = 0; $i < self::WEBHOOK_SLOTS; $i++) {
            $lock = Cache::lock(self::WEBHOOK_SLOT_KEY.$i, self::WEBHOOK_SLOT_SECONDS);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    /** The website's server switch and its plan's `tracking.server_side`, as the lead sender reads them. */
    private function serverSideOn(): bool
    {
        $config = $this->settings->get(GoogleTag::SETTINGS_GROUP, GoogleTag::SETTINGS_KEY);

        return is_array($config) && ($config['server_side'] ?? false) === true
            && $this->entitlement->featureEnabled(SiteIntegrations::FEATURE_SERVER_SIDE);
    }

    /** @return array{public_id: string, token: string}|null null = no server check for this tool now */
    private function credentials(string $tool): ?array
    {
        if (! in_array($tool, self::SERVER_CHECKS, true)) {
            return null;
        }

        return $this->integrations->usableCredentials([$tool], fn (): bool => $this->serverSideOn())[$tool] ?? null;
    }

    /**
     * The platform call and what its answer means; it reads nothing from the database.
     *
     * @param  array{public_id: string, token: string}  $credentials
     * @return array{outcome: TestEventOutcome, codes: list<string>}
     */
    private function serverCheck(string $tool, #[\SensitiveParameter] array $credentials): array
    {
        try {
            $response = $tool === 'ga4'
                ? $this->ga4($credentials['public_id'], $credentials['token'])
                : $this->meta($credentials['public_id'], $credentials['token']);
        } catch (Throwable $e) {
            // the exception's message may hold the address, and GA4's address holds its api_secret
            Log::warning('A tracking tool could not be reached for a test.', ['provider' => $tool, 'error' => $e::class]);

            return self::result(TestEventOutcome::Unreachable);
        }

        $result = $tool === 'ga4' ? self::ga4Result($response) : self::metaResult($response, $credentials['public_id']);
        if (! $result['outcome']->passed()) {
            Log::info('A tracking tool refused a test.', [
                'provider' => $tool, 'status' => $response->status(), 'outcome' => $result['outcome']->value,
                'code' => LeadDestinations::errorCode($tool, $response), 'validation' => $result['codes'],
            ]);
        }

        return $result;
    }

    private function ga4(string $measurementId, #[\SensitiveParameter] string $secret): Response
    {
        $sample = new LeadConversion(
            siteId: app(CurrentSite::class)->id(),
            eventId: (string) Str::ulid(),
            eventTime: now()->getTimestamp(),
            pageUrl: url('/'),
            userAgent: null,
            analytics: true,
            ads: false,
            gaClientId: random_int(1_000_000_000, 2_147_483_647).'.'.now()->getTimestamp(),
        );
        $request = LeadDestinations::ga4Debug($sample, $measurementId, $secret);

        return LeadDestinations::client()
            ->withQueryParameters($request['query'])
            ->post($request['url'], $request['json']);
    }

    private function meta(string $pixelId, #[\SensitiveParameter] string $token): Response
    {
        $request = LeadDestinations::metaPixel($pixelId, $token);

        return LeadDestinations::client()
            ->withHeaders($request['headers'])
            ->get($request['url'], $request['query']);
    }

    /** @return array{outcome: TestEventOutcome, codes: list<string>} */
    private static function ga4Result(Response $response): array
    {
        if (! $response->successful()) {
            return self::result($response->clientError() && $response->status() !== 429 ? TestEventOutcome::Refused : TestEventOutcome::Unreachable);
        }
        $messages = $response->json('validationMessages');
        if (! is_array($messages)) {
            return self::result(TestEventOutcome::Unreachable);
        }
        if ($messages === []) {
            return self::result(TestEventOutcome::Accepted);
        }

        $codes = [];
        foreach ($messages as $message) {
            if (str_contains(Cast::string(is_array($message) ? ($message['fieldPath'] ?? '') : ''), 'measurement_id')) {
                return self::result(TestEventOutcome::BadId);
            }
            $code = is_array($message) ? ($message['validationCode'] ?? null) : null;
            $codes[] = is_string($code) && in_array($code, self::GA4_CODES, true) ? $code : 'OTHER';
        }

        return self::result(TestEventOutcome::Invalid, array_values(array_unique($codes)));
    }

    /** @return array{outcome: TestEventOutcome, codes: list<string>} */
    private static function metaResult(Response $response, string $pixelId): array
    {
        if ($response->successful()) {
            return self::result(Cast::string($response->json('id')) === $pixelId ? TestEventOutcome::Accepted : TestEventOutcome::BadId);
        }
        $code = LeadDestinations::errorCode('meta', $response);
        if ($response->serverError() || $response->status() === 429 || in_array($code, self::META_THROTTLED, true)) {
            return self::result(TestEventOutcome::Unreachable);
        }

        return self::result(match (true) {
            in_array($code, self::META_BAD_TOKEN, true), $response->status() === 401 => TestEventOutcome::BadToken,
            in_array($code, self::META_BAD_ID, true), $response->status() === 404 => TestEventOutcome::BadId,
            $code === 10, $code !== null && $code >= 200 && $code <= 299 => TestEventOutcome::NoAccess,
            default => TestEventOutcome::Refused,
        });
    }

    /**
     * @param  list<string>  $codes
     * @return array{outcome: TestEventOutcome, codes: list<string>}
     */
    private static function result(TestEventOutcome $outcome, array $codes = []): array
    {
        return ['outcome' => $outcome, 'codes' => $codes];
    }
}
