<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiProviderKey;
use App\Modules\Admin\Support\Ai\AiKeyUnreadable;
use App\Modules\Admin\Support\Ai\AiKeyVault;
use App\Modules\Shared\Ai\AiKeySecret;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * «Kiểm tra»: asks the vendor for its list of models, a request that costs nothing, with each key given. The
 * key goes in a header, to the vendor's own address only, and no redirect is followed. What the vendor
 * answered is not passed on: a key works or it does not.
 */
final readonly class AiProviderProbe
{
    /** Seconds for all the keys together: somebody waits for the answer. */
    private const int SECONDS = 10;

    /** laravel/ai driver → the vendor's list of models. The console edits the providers of these drivers. */
    private const array MODELS = [
        'anthropic' => 'https://api.anthropic.com/v1/models',
        'openai' => 'https://api.openai.com/v1/models',
        'gemini' => 'https://generativelanguage.googleapis.com/v1beta/models',
    ];

    public function __construct(private AiKeyVault $vault) {}

    /** @return list<string> */
    public static function drivers(): array
    {
        return array_keys(self::MODELS);
    }

    /**
     * Tries every key of $keys.
     *
     * @param  iterable<AiProviderKey>  $keys
     * @return int|null how long the slowest answer took, in milliseconds; null as soon as one key does not work
     */
    public function answers(AiProvider $provider, iterable $keys): ?int
    {
        $url = self::MODELS[$provider->driver] ?? null;
        if ($url === null || ! self::ownAddress($provider->base_url, $url)) {
            return null;
        }
        $slowest = null;
        $until = microtime(true) + self::SECONDS;
        foreach ($keys as $key) {
            $left = $until - microtime(true);
            $took = $left < 1 ? null : $this->ask($provider->driver, $url, $key, (int) $left);
            if ($took === null) {
                return null;
            }
            $slowest = max($slowest ?? 0, $took);
            AiProviderKey::query()->whereKey($key->id)->update(['last_verified_at' => now()]);
        }

        return $slowest;
    }

    private function ask(string $driver, string $url, AiProviderKey $key, int $seconds): ?int
    {
        try {
            $headers = self::headers($driver, $this->vault->secretToTest($key));
        } catch (AiKeyUnreadable $e) {
            report($e);

            return null;
        }
        $from = microtime(true);
        try {
            $works = Http::withHeaders($headers)->withoutRedirecting()->connectTimeout($seconds)->timeout($seconds)->get($url)->successful();
        } catch (ConnectionException) {
            return null;
        }

        return $works ? (int) ceil((microtime(true) - $from) * 1000) : null;
    }

    /** @return array<string, string> */
    private static function headers(string $driver, AiKeySecret $secret): array
    {
        return match ($driver) {
            'anthropic' => ['x-api-key' => $secret->reveal(), 'anthropic-version' => '2023-06-01'],
            'gemini' => ['x-goog-api-key' => $secret->reveal()],
            default => ['Authorization' => 'Bearer '.$secret->reveal()],
        };
    }

    /** Whether calls of a provider entered with address $entered go to the vendor of $vendor. */
    private static function ownAddress(?string $entered, string $vendor): bool
    {
        if ($entered === null) {
            return true;
        }
        $parts = parse_url($entered);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ! isset($parts['port']) && ! isset($parts['user'])
            && strtolower($parts['host'] ?? '') === parse_url($vendor, PHP_URL_HOST);
    }
}
