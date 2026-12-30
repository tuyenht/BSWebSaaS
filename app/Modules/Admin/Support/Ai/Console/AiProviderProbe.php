<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiProviderKey;
use App\Modules\Admin\Support\Ai\AiKeyUnreadable;
use App\Modules\Admin\Support\Ai\AiKeyVault;
use App\Modules\Shared\Ai\AiKeySecret;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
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
     * Tries every key of $keys, all at the same time.
     *
     * @param  iterable<AiProviderKey>  $keys
     * @return int|null how long the slowest answer took, in milliseconds; null when a key does not work
     */
    public function answers(AiProvider $provider, iterable $keys): ?int
    {
        $url = self::MODELS[$provider->driver] ?? null;
        if ($url === null || ! self::ownAddress($provider->base_url, $url)) {
            return null;
        }
        $headers = [];
        foreach ($keys as $key) {
            try {
                $headers[$key->id] = self::headers($provider->driver, $this->vault->secretToTest($key));
            } catch (AiKeyUnreadable $e) {
                report($e);

                return null;
            }
        }
        $from = microtime(true);
        $answers = Http::pool(static function (Pool $pool) use ($headers, $url): void {
            foreach ($headers as $id => $header) {
                $pool->as((string) $id)->withHeaders($header)->withoutRedirecting()->connectTimeout(self::SECONDS)->timeout(self::SECONDS)->get($url);
            }
        });
        $took = (int) ceil((microtime(true) - $from) * 1000);
        $work = array_keys(array_filter($answers, static fn (mixed $answer): bool => $answer instanceof Response && $answer->successful()));
        AiProviderKey::query()->whereKey($work)->update(['last_verified_at' => now()]);
        // a key the vendor turns away no longer counts as checked, so its row tells it from the others
        $refused = array_keys(array_filter($answers, static fn (mixed $answer): bool => $answer instanceof Response && self::turnedAway($answer)));
        AiProviderKey::query()->whereKey($refused)->update(['last_verified_at' => null]);

        return $work !== [] && count($work) === count($headers) ? $took : null;
    }

    /** Whether the vendor refused the key itself. Google answers a wrong key with 400 and names the reason. */
    private static function turnedAway(Response $answer): bool
    {
        return in_array($answer->status(), [401, 403], true)
            || ($answer->status() === 400 && in_array('API_KEY_INVALID', (array) $answer->json('error.details.*.reason'), true));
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
