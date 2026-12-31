<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiProviderKey;
use App\Modules\Shared\Ai\AiKeyUnavailable;
use App\Modules\Shared\Ai\AiProviderCall;
use App\Modules\Shared\Ai\AiStoredKey;
use App\Modules\Shared\Ai\ConfiguredAiKeys;
use App\Modules\Shared\Contracts\AiKeySource;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * The key of an AI call, from the console's providers and keys:
 *
 *  1. the provider is not entered → the server configuration;
 *  2. entered and paused or retired → no call, whatever the server configuration holds;
 *  3. active, no key ever put in use → the server configuration;
 *  4. active with stored keys → one that is on, not withdrawn, not expired: the OLDEST made for people's
 *     requests or for anything, and one made for batches only when there is no other. The oldest, so a key
 *     added beside it changes nothing until the old one is turned off;
 *  5. stored keys but none of them usable → no call, never the server configuration;
 *  6. the chosen key cannot be read → reported (without it) and no call.
 *
 * An active provider whose cost of the UTC day has reached its daily ceiling (AiProviderSpend) is left out like a
 * paused one until the day ends; which costs count is told there. A part that has begun goes on: once keyFor() has
 * let a call of a provider through, the ceiling is not asked again in that request or job, so no second call is cut
 * off after the first was paid for. What runs when the last cost is written can therefore pass the ceiling; no
 * request or job that asks later does. A cost that cannot be read stops no call; it is reported once.
 *
 * A provider is matched by its laravel/ai driver, the name `ai.providers` goes by. Of several, the active
 * ones share their keys, and the server configuration is used only while all are active and none has a stored
 * key. A key added on the console and not saved yet (AiKeyVault::pending()) is
 * not a stored key.
 *
 * mayCall() reads the provider's state (and the day's cost only while a ceiling is entered), never a key, kept for
 * one request and in the shared cache for CACHE_SECONDS; every change drops it after its commit (changed()), and the lifetime heals a lost drop. A
 * cache that is down is reported and passed by.
 * keyFor() always reads the tables, so a pause, a new key or a raised ceiling holds from the next call. Scoped: one per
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

    /** @var array<string, bool> provider → whether keyFor() was asked and has let no call through yet */
    private array $refused = [];

    /** @var array<string, list<int>> provider → its rows at their ceiling, as the last keyFor() that asked found them */
    private array $stopped = [];

    /** A provider read for a call has a daily ceiling. */
    private bool $capped = false;

    /** A cost that could not be read was reported. */
    private bool $told = false;

    /** This request changed the providers: what it reads may still be rolled back, so it is not shared. */
    private bool $changing = false;

    public function __construct(private readonly AiKeyVault $vault, private readonly ConfiguredAiKeys $configured, private readonly AiProviderSpend $spend) {}

    public function mayCall(string $provider): bool
    {
        return match ($this->states()[$provider] ?? self::SERVER) {
            self::SERVER => $this->configured->mayCall($provider),
            self::STORED => true,
            default => false,
        };
    }

    /** Whether a call to the provider would be made with the server configuration's key. */
    public function onServerKey(string $provider): bool
    {
        return ($this->states()[$provider] ?? self::SERVER) === self::SERVER && $this->configured->mayCall($provider);
    }

    public function keyFor(string $provider): ?AiStoredKey
    {
        $this->refused[$provider] ??= true;
        $key = $this->find($provider);
        $this->refused[$provider] = false;

        return $key;
    }

    public function refused(string $provider): bool
    {
        return $this->refused[$provider] ?? false;
    }

    /** Whether a provider this request or job asked a key of has a daily ceiling: only then may a cost come near one. */
    public function capped(): bool
    {
        return $this->capped;
    }

    /** @throws AiKeyUnavailable */
    private function find(string $provider): ?AiStoredKey
    {
        $rows = AiProvider::query()->where('driver', $provider)->get(['id', 'name', 'status', 'daily_budget_micro_usd']);
        $active = $rows->where('status', 'active');
        $this->capped = $this->capped || $active->whereNotNull('daily_budget_micro_usd')->isNotEmpty();
        if ($this->refused[$provider] ?? true) {
            $this->stopped[$provider] = $this->atCeiling($active->toBase());
        }
        $stopped = array_intersect($this->stopped[$provider] ?? [], $active->modelKeys());
        $active = $active->whereNotIn('id', $stopped);
        $key = $active->isEmpty() || ! AiProviderCall::takesStoredKey($provider) ? null
            : self::usable(AiProviderKey::query()->whereIn('provider_id', $active->modelKeys()))
                ->orderByRaw("(purpose = 'batch')")->orderBy('id')->first();
        if ($key === null) {
            return $active->count() === $rows->count() && AiKeyVault::stored(AiProviderKey::query()->whereIn('provider_id', $rows->modelKeys()))->doesntExist()
                ? $this->configured->keyFor($provider)
                : throw new AiKeyUnavailable($stopped === []
                    ? "The AI provider {$provider} is paused, or none of its stored keys can be used."
                    : "The AI provider {$provider} has reached its spending ceiling of the day.");
        }
        try {
            return $this->vault->forCall($key);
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
        DB::afterCommit(static fn (): mixed => rescue(static fn (): bool => Cache::forget(self::CACHE_KEY)));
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

    /**
     * Those of $providers whose cost of the day has reached their ceiling; the operator is told of them, once. Only a
     * ceiling above 0 needs the cost.
     *
     * @param  Collection<int, covariant AiProvider|stdClass>  $providers
     * @return list<int>
     */
    private function atCeiling(Collection $providers): array
    {
        $entered = $names = [];
        foreach ($providers as $provider) {
            if ($provider->daily_budget_micro_usd !== null) {
                $id = Cast::int($provider->id);
                $entered[$id] = Cast::int($provider->daily_budget_micro_usd);
                $names[$id] = Cast::string($provider->name);
            }
        }
        $spent = [];
        $day = AiProviderSpend::day();
        try {
            $spent = $this->spend->on($day, array_keys(array_filter($entered)));
        } catch (Throwable $e) {
            if (! $this->told) {
                $this->told = true;
                report($e);
            }
        }

        $stopped = [];
        foreach ($entered as $id => $ceiling) {
            if (AiProviderSpend::reached($spent[$id] ?? 0, $ceiling)) {
                $stopped[] = ['id' => $id, 'name' => $names[$id], 'spent' => $spent[$id] ?? 0, 'ceiling' => $ceiling];
            }
        }
        $this->spend->stopped($day, $stopped);

        return array_column($stopped, 'id');
    }

    /** @return array<string, string> */
    private function states(): array
    {
        if ($this->states !== null) {
            return $this->states;
        }
        $kept = $this->changing ? null : rescue(static fn (): mixed => Cache::get(self::CACHE_KEY));
        if (! is_array($kept)) {
            $kept = $this->read();
            if (! $this->changing) {
                rescue(static fn (): bool => Cache::put(self::CACHE_KEY, $kept, self::CACHE_SECONDS));
            }
        }

        $states = [];
        foreach ($kept as $driver => $state) {
            $states[(string) $driver] = Cast::string($state, self::OFF);
        }

        return $this->states = $states;
    }

    /** @return array<string, string> one query, every provider; a second one, for the day's cost, only while a ceiling is entered */
    private function read(): array
    {
        $states = [];
        // the subqueries name their column: the database refuses the app a `select *` of the keys
        $keys = static fn (): Builder => AiProviderKey::query()->select('ai_provider_keys.id')
            ->whereColumn('ai_provider_keys.provider_id', 'ai_providers.id')->limit(1);
        $rows = AiProvider::query()->orderBy('id')->select(['id', 'name', 'driver', 'status', 'daily_budget_micro_usd'])
            ->selectSub(AiKeyVault::stored($keys()), 'stored_key')
            ->selectSub(self::usable($keys()), 'usable_key')
            ->toBase()->get();
        $stopped = $this->atCeiling($rows->where('status', 'active'));
        $runs = static fn (stdClass $row): bool => $row->status === 'active' && ! in_array($row->id, $stopped, true);
        foreach ($rows->groupBy('driver') as $driver => $entered) {
            $states[(string) $driver] = match (true) {
                $entered->contains(static fn (stdClass $row): bool => $runs($row) && $row->usable_key !== null)
                    && AiProviderCall::takesStoredKey((string) $driver) => self::STORED,
                $entered->contains(static fn (stdClass $row): bool => ! $runs($row) || $row->stored_key !== null) => self::OFF,
                default => self::SERVER,
            };
        }

        return $states;
    }
}
