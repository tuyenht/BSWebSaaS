<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiProviderKey;
use App\Modules\Shared\Ai\AiKeyUnavailable;
use App\Modules\Shared\Ai\AiStoredKey;
use App\Modules\Shared\Ai\ConfiguredAiKeys;
use App\Modules\Shared\Contracts\AiKeySource;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The key of an AI call, from the console's providers and keys:
 *
 *  1. the provider is not entered → the server configuration;
 *  2. entered but not active → no call, whatever the server configuration holds;
 *  3. active, no key ever put in use → the server configuration;
 *  4. active with stored keys → one that is on, not withdrawn, not expired: the OLDEST made for people's
 *     requests or for anything, and one made for batches only when there is no other. The oldest, so a key
 *     added beside it changes nothing until the old one is turned off;
 *  5. stored keys but none of them usable → no call, never the server configuration;
 *  6. the chosen key cannot be read → reported (without it) and no call.
 *
 * A provider is matched by its laravel/ai driver, the name `ai.providers` goes by. Of several, the first
 * entered that is active counts. A key added on the console and not saved yet (AiKeyVault::pending()) is
 * not a stored key.
 *
 * mayCall() reads the provider's state, never a key, kept for one request and in the shared cache for
 * CACHE_SECONDS; every change drops it after its commit (changed()), and the lifetime heals a lost drop.
 * keyFor() always reads the tables, so a pause or a new key holds from the next call. Scoped: one per
 * request or queued job.
 */
final class StoredAiKeys implements AiKeySource
{
    private const string CACHE_KEY = 'ai-provider-states:v1';

    private const int CACHE_SECONDS = 60;

    private const string SERVER = 'server';

    private const string STORED = 'stored';

    private const string OFF = 'off';

    /** @var array<string, string>|null driver → SERVER, STORED or OFF; a driver that is not entered is left out */
    private ?array $states = null;

    /** This request changed the providers: what it reads may still be rolled back, so it is not shared. */
    private bool $changing = false;

    public function __construct(private readonly AiKeyVault $vault, private readonly ConfiguredAiKeys $configured) {}

    public function mayCall(string $provider): bool
    {
        return match ($this->states()[$provider] ?? self::SERVER) {
            self::SERVER => $this->configured->mayCall($provider),
            self::STORED => true,
            default => false,
        };
    }

    public function keyFor(string $provider): ?AiStoredKey
    {
        $rows = AiProvider::query()->where('driver', $provider)->orderBy('id')->get(['id', 'ulid', 'base_url', 'status']);
        if ($rows->isEmpty()) {
            return $this->configured->keyFor($provider);
        }
        $active = $rows->firstWhere('status', 'active') ?? throw new AiKeyUnavailable("The AI provider {$provider} is paused.");
        $key = self::usable(AiProviderKey::query()->where('provider_id', $active->id))
            ->orderByRaw("(purpose = 'batch')")->orderBy('id')->first();
        if ($key === null) {
            return AiKeyVault::stored(AiProviderKey::query()->where('provider_id', $active->id))->exists()
                ? throw new AiKeyUnavailable("No stored key of the AI provider {$provider} can be used.")
                : $this->configured->keyFor($provider);
        }
        try {
            return new AiStoredKey($this->vault->secret($key), $active->base_url);
        } catch (AiKeyUnreadable $e) {
            report($e);

            throw new AiKeyUnavailable("The stored key of the AI provider {$provider} cannot be read.");
        }
    }

    /** A provider or a key was written: the kept state goes now for this request, and for everyone after the commit. */
    public function changed(): void
    {
        $this->states = null;
        $this->changing = true;
        DB::afterCommit(static fn (): bool => Cache::forget(self::CACHE_KEY));
    }

    /**
     * The keys of $query a call may use.
     *
     * @param  Builder<AiProviderKey>  $query
     * @return Builder<AiProviderKey>
     */
    public static function usable(Builder $query): Builder
    {
        return $query->where('status', 'active')->whereNull('revoked_at')
            ->where(static fn (Builder $q): Builder => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** @return array<string, string> */
    private function states(): array
    {
        if ($this->states !== null) {
            return $this->states;
        }
        $kept = $this->changing ? null : Cache::get(self::CACHE_KEY);
        if (! is_array($kept)) {
            $kept = $this->read();
            if (! $this->changing) {
                Cache::put(self::CACHE_KEY, $kept, self::CACHE_SECONDS);
            }
        }

        $states = [];
        foreach ($kept as $driver => $state) {
            $states[(string) $driver] = Cast::string($state, self::OFF);
        }

        return $this->states = $states;
    }

    /** @return array<string, string> one query, every provider */
    private function read(): array
    {
        $states = $active = [];
        // the subqueries name their column: the database refuses the app a `select *` of the keys
        $keys = static fn (): Builder => AiProviderKey::query()->select('ai_provider_keys.id')
            ->whereColumn('ai_provider_keys.provider_id', 'ai_providers.id')->limit(1);
        $rows = AiProvider::query()->orderBy('id')->select(['id', 'driver', 'status'])
            ->selectSub(AiKeyVault::stored($keys()), 'stored_key')
            ->selectSub(self::usable($keys()), 'usable_key')
            ->toBase()->get();
        foreach ($rows as $row) {
            $driver = Cast::string($row->driver);
            if ($row->status !== 'active') {
                $states[$driver] ??= self::OFF;
            } elseif (! isset($active[$driver])) {
                $active[$driver] = true;
                $states[$driver] = match (true) {
                    $row->usable_key !== null => self::STORED,
                    $row->stored_key !== null => self::OFF,
                    default => self::SERVER,
                };
            }
        }

        return $states;
    }
}
