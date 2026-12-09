<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Leads;

use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Theme\Theming\StorefrontSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one lead (LeadConversion) to each of its website's switched-on tools that may take it
 * (LeadDestinations::PROVIDERS), from a worker on the `tracking` queue.
 *
 *  - The website is the one the request ran in (the dispatch), never one named by anything else. The
 *    job enters it for one short read — the tracking setting, the tools with their ids and tokens,
 *    and the plan only when a tool needs it — and calls the platforms after that transaction, so no
 *    database connection waits on them.
 *  - A tool takes the lead when it is switched on, has an id TrackingProviders accepts and its token;
 *    a token only the server copy uses (TrackingProviders::SERVER_SIDE_SECRETS) also needs the
 *    website's `server_side` switch and its plan's `tracking.server_side`.
 *  - Once per tool and lead: a 48-hour key (`tracking:lead:{site}:{provider}:{event id}`) is taken
 *    with an atomic add (SET NX in Valkey) before the send and dropped when the send fails, so a
 *    retry sends what failed and nothing twice.
 *  - One tool's failure never stops the others. The job then fails, is retried with growing pauses,
 *    and after the last try lands in failed_jobs. Logs and the failure name the tool, the HTTP status
 *    and the platform's error code — never the token, the hashes or the platform's reply.
 */
final class SendLeadConversion implements ShouldQueue
{
    use Queueable;

    public const string QUEUE = 'tracking';

    public const int DEDUPE_HOURS = 48;

    public int $tries = 5;

    public int $timeout = 30;

    public function __construct(public readonly LeadConversion $lead)
    {
        $this->onQueue(self::QUEUE);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public static function dedupeKey(int $siteId, string $provider, string $eventId): string
    {
        return "tracking:lead:{$siteId}:{$provider}:{$eventId}";
    }

    public function handle(Tenancy $tenancy, SiteIntegrations $integrations, StorefrontSettings $settings, Entitlement $entitlement): void
    {
        /** @var array<string, array{public_id: string, token: string}> $targets */
        $targets = $tenancy->enter($this->lead->siteId, fn (): array => $this->targets($integrations, $settings, $entitlement));

        $failed = [];
        foreach ($targets as $provider => $tool) {
            $key = self::dedupeKey($this->lead->siteId, $provider, $this->lead->eventId);
            if (! Cache::add($key, 1, now()->addHours(self::DEDUPE_HOURS))) {
                continue;
            }
            if (! $this->send($provider, $tool['public_id'], $tool['token'])) {
                Cache::forget($key);
                $failed[] = $provider;
            }
        }

        if ($failed !== []) {
            throw LeadConversionNotSent::to($failed);
        }
    }

    /**
     * The tools this lead goes to, with their id and token, read inside the website.
     *
     * @return array<string, array{public_id: string, token: string}>
     */
    private function targets(SiteIntegrations $integrations, StorefrontSettings $settings, Entitlement $entitlement): array
    {
        // no setting = the «Tích hợp» screen was never saved = the website has no tool
        $config = $settings->get('tracking', 'config');
        if (! is_array($config)) {
            return [];
        }
        $analytics = $this->lead->analytics || ($config['consent_mode'] ?? null) === 'off';
        $candidates = array_values(array_filter(
            LeadDestinations::PROVIDERS,
            fn (string $provider): bool => LeadDestinations::allows($provider, $this->lead, $analytics),
        ));
        if ($candidates === []) {
            return [];
        }

        $serverSide = null;
        $targets = [];
        foreach ($integrations->serverCredentials($candidates) as $provider => $tool) {
            if ($tool['token'] === null || ! TrackingProviders::accepts($provider, $tool['public_id'])) {
                continue;
            }
            if (in_array($provider, TrackingProviders::SERVER_SIDE_SECRETS, true)) {
                $serverSide ??= ($config['server_side'] ?? false) === true && $entitlement->featureEnabled('tracking.server_side');
                if (! $serverSide) {
                    continue;
                }
            }
            $targets[$provider] = ['public_id' => $tool['public_id'], 'token' => $tool['token']];
        }

        return $targets;
    }

    /** Sends the lead to one tool; false when it did not take it (logged without the token or the hashes). */
    private function send(string $provider, string $publicId, #[\SensitiveParameter] string $token): bool
    {
        try {
            // built inside the try: a request that cannot be built is a failed send, so its key is released
            $request = LeadDestinations::request($provider, $this->lead, $publicId, $token);
            $response = Http::timeout(5)
                ->connectTimeout(3)
                ->withOptions(['allow_redirects' => false])
                ->acceptJson()
                ->withHeaders($request['headers'])
                ->withQueryParameters($request['query'])
                ->post($request['url'], $request['json']);
            if (LeadDestinations::accepted($provider, $response)) {
                return true;
            }
            $code = LeadDestinations::errorCode($provider, $response);
        } catch (Throwable $e) {
            // the exception's message may hold the address, and the address may hold the token
            Log::warning('A lead could not reach a tracking tool.', [
                'site_id' => $this->lead->siteId, 'provider' => $provider, 'error' => $e::class, 'attempt' => $this->attempts(),
            ]);

            return false;
        }

        // every way out but a taken lead returns false, so the caller always releases the once-only mark
        Log::warning('A tracking tool did not take a lead.', [
            'site_id' => $this->lead->siteId, 'provider' => $provider, 'status' => $response->status(),
            'code' => $code, 'attempt' => $this->attempts(),
        ]);

        return false;
    }
}
