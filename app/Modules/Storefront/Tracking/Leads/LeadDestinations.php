<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Leads;

use App\Modules\Shared\Support\Cast;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Where a lead goes and what it carries, per tool that takes one from the server. Endpoints are fixed
 * here, HTTPS only; the tool's id (checked against TrackingProviders before it gets here) is the only
 * part of an address that varies, and the token only ever travels in the request, never in the queue.
 *
 *  - Google Analytics 4, Measurement Protocol: `generate_lead`, with the `_ga` client id and, when
 *    known, the session id; consent for ads signals «DENIED» unless the visitor granted ads. No email
 *    or phone: they are an ads matter, and Analytics has analytics consent only.
 *    developers.google.com/analytics/devguides/collection/protocol/ga4 (sending-events, reference).
 *  - Meta Conversions API (Graph API, version in config services.meta.graph_version): `Lead` from a
 *    `website`, with event_source_url and client_user_agent (both required for website events), the
 *    hashed email and phone and the `_fbp`/`_fbc` cookies; the token in the body, not the address.
 *    developers.facebook.com/docs/marketing-api/conversions-api/parameters.
 *  - TikTok Events API 2.0 (open_api v1.3, event/track): `SubmitForm` from the `web` source (the
 *    pixel code), with the hashed email and phone, `_ttp` and the user agent; the token in the
 *    Access-Token header. A refusal comes back as HTTP 200 with a non-zero `code`.
 *
 * Who may receive a lead (allows()) depends on consent and on an id to match the visitor by: without
 * one the platform could not attribute it, so nothing goes.
 *
 * «Gửi sự kiện thử» (Tracking\TestEvent) checks a tool through the same addresses and client without
 * writing anything into the customer's account: the sample lead goes to GA4's validation server
 * (GA4_DEBUG_ENDPOINT, which records nothing), and a Meta token is checked by reading its pixel
 * (metaPixel(), a Graph GET). developers.google.com/analytics/devguides/collection/protocol/ga4/
 * validating-events; developers.facebook.com/docs/marketing-api/reference/ads-pixel.
 */
final class LeadDestinations
{
    /** The tools a lead is sent to, in sending order. */
    public const array PROVIDERS = ['ga4', 'meta', 'tiktok'];

    public const string GA4_ENDPOINT = 'https://www.google-analytics.com/mp/collect';

    /** GA4's validation server: it checks an event and records nothing. */
    public const string GA4_DEBUG_ENDPOINT = 'https://www.google-analytics.com/debug/mp/collect';

    public const string META_ENDPOINT = 'https://graph.facebook.com/%s/%s/events';

    /** A Meta pixel as its token reads it (Graph GET, writes nothing). */
    public const string META_PIXEL_ENDPOINT = 'https://graph.facebook.com/%s/%s';

    public const string TIKTOK_ENDPOINT = 'https://business-api.tiktok.com/open_api/v1.3/event/track/';

    public const string GA4_EVENT = 'generate_lead';

    public const string META_EVENT = 'Lead';

    public const string TIKTOK_EVENT = 'SubmitForm';

    /** A Graph API version as Meta names them (v25.0). */
    private const string GRAPH_VERSION = '/\Av\d{2,3}\.\d\z/';

    /**
     * The HTTP client every call to a tool goes through: short timeouts (a slow platform never holds a
     * worker or an admin request for long), no redirects (the address stays the fixed one), JSON back.
     */
    public static function client(): PendingRequest
    {
        return Http::timeout(5)
            ->connectTimeout(3)
            ->withOptions(['allow_redirects' => false])
            ->acceptJson();
    }

    /**
     * Whether this lead may go to $provider: the consent it needs, and an id to match the visitor by.
     * $analytics is the visitor's analytics consent as the website reads it (their cookie, or the
     * website's consent mode «off»).
     */
    public static function allows(string $provider, LeadConversion $lead, bool $analytics): bool
    {
        return match ($provider) {
            'ga4' => $analytics && $lead->gaClientId !== null,
            'meta' => $lead->ads && $lead->userAgent !== null
                && ($lead->emailHash !== null || $lead->phoneHash !== null || $lead->fbp !== null || $lead->fbc !== null),
            'tiktok' => $lead->ads && ($lead->emailHash !== null || $lead->phoneHashPlus !== null || $lead->ttp !== null),
            default => false,
        };
    }

    /**
     * The request that sends the lead to $provider with $publicId and $token.
     *
     * @return array{url: string, query: array<string, string>, headers: array<string, string>, json: array<string, mixed>}
     */
    public static function request(string $provider, LeadConversion $lead, string $publicId, #[\SensitiveParameter] string $token): array
    {
        return match ($provider) {
            'ga4' => self::ga4($lead, $publicId, $token),
            'meta' => self::meta($lead, $publicId, $token),
            'tiktok' => self::tiktok($lead, $publicId, $token),
            default => throw new \InvalidArgumentException("No lead is sent to [{$provider}]."),
        };
    }

    /**
     * The GA4 request for $lead sent to the validation server instead (records nothing).
     *
     * @return array{url: string, query: array<string, string>, headers: array<string, string>, json: array<string, mixed>}
     */
    public static function ga4Debug(LeadConversion $lead, string $measurementId, #[\SensitiveParameter] string $secret): array
    {
        return ['url' => self::GA4_DEBUG_ENDPOINT] + self::ga4($lead, $measurementId, $secret);
    }

    /**
     * The read of $pixelId with $token: only its id is asked for; the token travels in the
     * Authorization header, never in the address.
     *
     * @return array{url: string, query: array<string, string>, headers: array<string, string>}
     */
    public static function metaPixel(string $pixelId, #[\SensitiveParameter] string $token): array
    {
        return [
            'url' => sprintf(self::META_PIXEL_ENDPOINT, self::graphVersion(), $pixelId),
            'query' => ['fields' => 'id'],
            'headers' => ['Authorization' => 'Bearer '.$token],
        ];
    }

    /** Whether $provider took the lead. */
    public static function accepted(string $provider, Response $response): bool
    {
        if (! $response->successful()) {
            return false;
        }

        return $provider !== 'tiktok' || Cast::int($response->json('code', -1)) === 0;
    }

    /** What may be logged about a refusal: the status and the platform's error code, never its body. */
    public static function errorCode(string $provider, Response $response): ?int
    {
        $code = match ($provider) {
            'meta' => $response->json('error.code'),
            'tiktok' => $response->json('code'),
            default => null,
        };

        return is_int($code) ? $code : null;
    }

    /** @return array{url: string, query: array<string, string>, headers: array<string, string>, json: array<string, mixed>} */
    private static function ga4(LeadConversion $lead, string $measurementId, #[\SensitiveParameter] string $secret): array
    {
        $params = ['page_location' => $lead->pageUrl, 'engagement_time_msec' => 1];
        $session = $lead->gaSessions[strtoupper(substr($measurementId, 2))] ?? null;
        if ($session !== null) {
            $params['session_id'] = $session;
        }
        $ads = $lead->ads ? 'GRANTED' : 'DENIED';

        return [
            'url' => self::GA4_ENDPOINT,
            'query' => ['measurement_id' => $measurementId, 'api_secret' => $secret],
            'headers' => [],
            'json' => [
                'client_id' => (string) $lead->gaClientId,
                'timestamp_micros' => $lead->eventTime * 1_000_000,
                'consent' => ['ad_user_data' => $ads, 'ad_personalization' => $ads],
                'events' => [['name' => self::GA4_EVENT, 'params' => $params]],
            ],
        ];
    }

    /** @return array{url: string, query: array<string, string>, headers: array<string, string>, json: array<string, mixed>} */
    private static function meta(LeadConversion $lead, string $pixelId, #[\SensitiveParameter] string $token): array
    {
        $user = array_filter([
            'em' => $lead->emailHash === null ? null : [$lead->emailHash],
            'ph' => $lead->phoneHash === null ? null : [$lead->phoneHash],
            'fbp' => $lead->fbp,
            'fbc' => $lead->fbc,
            'client_user_agent' => $lead->userAgent,
        ], static fn (mixed $value): bool => $value !== null);

        return [
            'url' => sprintf(self::META_ENDPOINT, self::graphVersion(), $pixelId),
            'query' => [],
            'headers' => [],
            'json' => [
                'data' => [[
                    'event_name' => self::META_EVENT,
                    'event_time' => $lead->eventTime,
                    'event_id' => $lead->eventId,
                    'action_source' => 'website',
                    'event_source_url' => $lead->pageUrl,
                    'user_data' => $user,
                ]],
                'access_token' => $token,
            ],
        ];
    }

    /** @return array{url: string, query: array<string, string>, headers: array<string, string>, json: array<string, mixed>} */
    private static function tiktok(LeadConversion $lead, string $pixelCode, #[\SensitiveParameter] string $token): array
    {
        $user = array_filter([
            'email' => $lead->emailHash,
            'phone' => $lead->phoneHashPlus,
            'ttp' => $lead->ttp,
            'user_agent' => $lead->userAgent,
        ], static fn (?string $value): bool => $value !== null);

        return [
            'url' => self::TIKTOK_ENDPOINT,
            'query' => [],
            'headers' => ['Access-Token' => $token],
            'json' => [
                'event_source' => 'web',
                'event_source_id' => $pixelCode,
                'data' => [[
                    'event' => self::TIKTOK_EVENT,
                    'event_time' => $lead->eventTime,
                    'event_id' => $lead->eventId,
                    'user' => $user,
                    'page' => ['url' => $lead->pageUrl],
                ]],
            ],
        ];
    }

    /** The Graph API version from config, refused unless it is one (so the address stays the fixed one). */
    private static function graphVersion(): string
    {
        $version = Cast::string(config('services.meta.graph_version'));
        if (preg_match(self::GRAPH_VERSION, $version) !== 1) {
            throw new \UnexpectedValueException('services.meta.graph_version is not a Graph API version.');
        }

        return $version;
    }
}
