<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Leads;

use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Theme\Theming\StorefrontSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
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
 *  - A tool takes the lead when the website's plan has `tracking.integrations`, and the tool is switched
 *    on, has an id TrackingProviders accepts and its token;
 *    a token only the server copy uses (TrackingProviders::SERVER_SIDE_SECRETS) also needs the
 *    website's `server_side` switch and its plan's `tracking.server_side`.
 *  - Once per tool and lead, at least once: a short lock (the job's timeout) is held on the tool and
 *    lead while sending, so two workers never send it together; the 48-hour key
 *    (`tracking:lead:{site}:{provider}:{event id}`) is written only after the tool took the lead. A
 *    retry sends what failed, and a worker killed mid-send leaves no key, so the retry sends again;
 *    the platforms drop the repeat by its event id.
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
            $lock = Cache::lock(SendLeadWebhook::lockKey($key), $this->timeout);
            if (! $lock->get()) {
                // another worker is sending this lead to this tool right now: not done yet, so the job
                // fails for this tool and its retry finds the mark, or sends if that worker never wrote it
                $failed[] = $provider;

                continue;
            }
            try {
                if (Cache::has($key)) {
                    continue;    // already taken
                }
                if ($this->send($provider, $tool['public_id'], $tool['token'])) {
                    Cache::put($key, 1, now()->addHours(self::DEDUPE_HOURS));
                } else {
                    $failed[] = $provider;
                }
            } finally {
                $lock->release();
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
        // nor is any sent to while its plan lacks the tools (SiteIntegrations::FEATURE_INTEGRATIONS)
        if (! is_array($config) || ! $entitlement->featureEnabled(SiteIntegrations::FEATURE_INTEGRATIONS)) {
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

        return $integrations->usableCredentials(
            $candidates,
            fn (): bool => ($config['server_side'] ?? false) === true && $entitlement->featureEnabled(SiteIntegrations::FEATURE_SERVER_SIDE),
        );
    }

    /** Sends the lead to one tool; false when it did not take it (logged without the token or the hashes). */
    private function send(string $provider, string $publicId, #[\SensitiveParameter] string $token): bool
    {
        try {
            // built inside the try: a request that cannot be built is a failed send, so its key is released
            $request = LeadDestinations::request($provider, $this->lead, $publicId, $token);
            $response = LeadDestinations::client()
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

        // every way out but a taken lead returns false, so the caller writes the once-only key only for a taken lead
        Log::warning('A tracking tool did not take a lead.', [
            'site_id' => $this->lead->siteId, 'provider' => $provider, 'status' => $response->status(),
            'code' => $code, 'attempt' => $this->attempts(),
        ]);

        return false;
    }
}
