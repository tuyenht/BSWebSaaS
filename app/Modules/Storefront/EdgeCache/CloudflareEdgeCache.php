<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Shared\Contracts\EdgeCache;
use App\Modules\Shared\Support\EdgePurgeAnswer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cloudflare's purge API for one zone (POST /zones/{zone}/purge_cache). The token needs only
 * "Zone → Cache Purge". At most 100 host names or URLs go in one call on any plan;
 * the calls are limited by rate, per account and plan (EdgePurgePace).
 * A purge that did not go through leaves a warning in the log that says why: Cloudflare could not
 * take it now (network, rate limit, token, its own fault), or refused the call for what it names.
 * Nothing is thrown, so a failed purge never fails the write that caused it.
 */
final readonly class CloudflareEdgeCache implements EdgeCache
{
    private const string API = 'https://api.cloudflare.com/client/v4/zones/';

    private const int PER_CALL = 100;

    /** The statuses that refuse the call itself; any other failure may pass with time. */
    private const array REFUSES_THE_CALL = [400, 404, 422];

    public function __construct(private string $zoneId, private string $token) {}

    public function purgeHosts(array $hosts): EdgePurgeAnswer
    {
        return $this->purge('hosts', $hosts);
    }

    public function purgeUrls(array $urls): bool
    {
        return $this->purge('files', $urls) === EdgePurgeAnswer::Done;
    }

    /**
     * @param  'hosts'|'files'  $kind
     * @param  list<string>  $items
     */
    private function purge(string $kind, array $items): EdgePurgeAnswer
    {
        foreach (array_chunk(array_values(array_unique($items)), self::PER_CALL) as $chunk) {
            try {
                $response = Http::withToken($this->token)
                    ->acceptJson()
                    ->timeout(10)
                    ->post(self::API.rawurlencode($this->zoneId).'/purge_cache', [$kind => $chunk]);
            } catch (Throwable $e) {
                Log::warning('Edge cache purge could not reach Cloudflare.', ['kind' => $kind, 'error' => $e->getMessage()]);

                return EdgePurgeAnswer::NotNow;
            }

            if (! $response->successful() || $response->json('success') !== true) {
                $refused = in_array($response->status(), self::REFUSES_THE_CALL, true)
                    || ($response->successful() && $response->json('success') === false);
                Log::warning($refused ? 'Cloudflare refused an edge cache purge for what it names.' : 'Cloudflare could not take an edge cache purge now.', ['kind' => $kind, 'status' => $response->status(), 'errors' => $response->json('errors')]);

                return $refused ? EdgePurgeAnswer::Refused : EdgePurgeAnswer::NotNow;
            }
        }

        return EdgePurgeAnswer::Done;
    }
}
