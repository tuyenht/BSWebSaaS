<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiProviderKey;
use App\Modules\Admin\Support\Ai\AiKeyUnreadable;
use App\Modules\Admin\Support\Ai\AiKeyVault;
use App\Modules\Admin\Support\Ai\StoredAiKeys;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\ConfiguredAiKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Changes an AI provider and its keys from the console (callers authorize). Each change locks the
 * provider's row and is refused when the provider is no longer what the person saw, so two people never undo
 * each other's work. Every change is audited, with a key's name and last four characters only.
 *
 * @phpstan-type Seen array{name: string, no_training: bool, dpa: bool, status: string, base_url: string|null, ceiling: int|null, keys: array<string, bool>}
 */
final readonly class AiProviderEditor
{
    public function __construct(private AiKeyVault $vault, private StoredAiKeys $source, private ConfiguredAiKeys $server) {}

    /** A provider the console may change; 404 for any other. */
    public function find(string $ulid, bool $lock = false): AiProvider
    {
        $provider = AiProvider::query()->where('ulid', strtoupper($ulid))->whereIn('driver', AiProviderProbe::drivers())
            ->where('status', '<>', 'retired')->when($lock, fn ($query) => $query->lockForUpdate())->first();

        return $provider ?? abort(404);
    }

    /**
     * The provider's keys that were put in use and not withdrawn since, oldest first.
     *
     * @return Collection<int, AiProviderKey>
     */
    public function keys(AiProvider $provider): Collection
    {
        return AiKeyVault::stored(AiProviderKey::query()->where('provider_id', $provider->id))->whereNull('revoked_at')->orderBy('id')->get();
    }

    /**
     * What a person sees of the provider: a change is refused once it is something else.
     *
     * @param  Collection<int, AiProviderKey>|null  $keys  keys() when already read
     * @return Seen
     */
    public function seen(AiProvider $provider, ?Collection $keys = null): array
    {
        $on = [];
        foreach ($keys ?? $this->keys($provider) as $key) {
            $on[$key->ulid] = $key->status === 'active';
        }

        return [
            'name' => $provider->name, 'no_training' => $provider->no_training, 'dpa' => $provider->dpa_signed_at !== null,
            'status' => $provider->status, 'base_url' => $provider->base_url,
            'ceiling' => $provider->daily_budget_micro_usd, 'keys' => $on,
        ];
    }

    /**
     * Whether the provider is no longer what a person saw. The order of the keys says nothing, so the whole is compared
     * loosely; the ceiling is not, as 0 (no call at all) and null (no ceiling) would be the same.
     *
     * @param  Seen  $now
     * @param  Seen  $seen
     */
    private static function differs(array $now, array $seen): bool
    {
        return $now != $seen || $now['ceiling'] !== $seen['ceiling'];
    }

    /**
     * The jobs whose AI calls go to this provider now, and stop when it is paused: each call names one provider
     * (config/bs-ai.php) and has no other to turn to, whatever routes are entered.
     *
     * @return list<string> keys of AiConsoleData::JOBS
     */
    public function jobsOf(AiProvider $provider): array
    {
        if ($provider->status !== 'active') {
            return [];
        }
        $jobs = [];
        foreach (AiConsoleData::JOBS as $job => $tasks) {
            // checking a post and learning the website's voice are part of writing posts
            foreach ($job === 'post' ? [...$tasks, 'check', 'learn_voice'] : $tasks as $task) {
                if (config("bs-ai.{$task}.provider") === $provider->driver) {
                    $jobs[$job] = true;
                }
            }
        }

        return array_keys($jobs);
    }

    /** Whether the provider runs, once active, on the key of the server configuration: no key was ever put in use. */
    public function onServerKey(AiProvider $provider): bool
    {
        return $this->server->mayCall($provider->driver)
            && ! AiKeyVault::stored(AiProviderKey::query()->where('provider_id', $provider->id))->exists();
    }

    /**
     * Whether a daily ceiling of the provider would miss calls: a job that goes to it is switched on, its calls are made
     * with the server configuration's key and name no channel, so their cost counts toward no ceiling (AiProviderSpend).
     * When that key is used, StoredAiKeys tells: every account at the vendor runs and none ever had a key in use. The
     * tables are read, not its kept answer, in which a provider stopped by its ceiling would look like a paused one.
     *
     * @param  bool  $running  the provider runs, or will once the dialog is saved
     */
    public function ceilingMissesCalls(AiProvider $provider, bool $running): bool
    {
        if (! $running || ! $this->server->mayCall($provider->driver)) {
            return false;
        }
        $accounts = AiProvider::query()->where('driver', $provider->driver)->get(['id', 'status']);
        if ($accounts->where('id', '<>', $provider->id)->where('status', '<>', 'active')->isNotEmpty()
            || AiKeyVault::stored(AiProviderKey::query()->whereIn('provider_id', $accounts->modelKeys()))->exists()) {
            return false;
        }

        // a job that is not wired has no provider in the configuration, and one that has no switch is always on
        return array_any(AiTask::cases(), static fn (AiTask $task): bool => config("bs-ai.{$task->value}.provider") === $provider->driver
            && config("bs-ai.{$task->value}.enabled", true) === true && ! AiGateway::channelKnownOnServerKey($task));
    }

    /**
     * Whether the provider, now running, makes calls that a daily ceiling set on an account at its vendor would miss.
     * A ceiling of 0 misses none: it stops every call.
     */
    public function runsPastCeiling(AiProvider $provider): bool
    {
        return AiProvider::query()->where('driver', $provider->driver)->where('daily_budget_micro_usd', '>', 0)->exists()
            && $this->ceilingMissesCalls($provider, running: true);
    }

    /** Stores a key that waits for save(); null when it is stored already. */
    public function addKey(User $actor, string $ulid, string $label, #[\SensitiveParameter] string $secret): ?AiProviderKey
    {
        $taken = static fn (string $print): bool => AiKeyVault::stored(AiProviderKey::query()->where('fingerprint', $print))->exists();
        $print = AiKeyVault::fingerprint(trim($secret));
        if ($taken($print)) {
            return null;
        }
        $provider = $this->find($ulid);
        try {
            $key = $this->vault->storePending($provider, $label, $secret);
        } catch (AiKeyUnreadable $e) {
            return $taken($print) ? null : throw $e;
        }
        $this->auditKey($actor, $provider->name, $key, 'stored');

        return $key;
    }

    /**
     * Deletes keys that still wait for save().
     *
     * @param  list<string>  $ulids
     */
    public function discard(User $actor, array $ulids): void
    {
        if ($ulids !== []) {
            $this->deleteWaiting($actor, AiProviderKey::query()->whereIn('ulid', $ulids));
        }
    }

    /** Deletes the provider's keys that have waited for save() for more than a day: their dialog was left open or lost. */
    public function discardForgotten(User $actor, AiProvider $provider): void
    {
        $this->deleteWaiting($actor, AiProviderKey::query()->where('provider_id', $provider->id)->where('created_at', '<', now()->subDay()));
    }

    /** @param  Builder<AiProviderKey>  $keys */
    private function deleteWaiting(User $actor, Builder $keys): void
    {
        foreach (AiKeyVault::pending($keys)->with('provider:id,name')->get() as $key) {
            if (AiKeyVault::pending(AiProviderKey::query()->whereKey($key->id))->delete() > 0) {
                $this->auditKey($actor, (string) $key->provider?->name, $key, 'deleted');
            }
        }
    }

    /**
     * Saves the dialog. A provider that runs keeps running, also without its commitments: only a person pauses
     * it, and the dialog, the answer and «Cần chú ý» say what is missing. It starts running only with $turnOn
     * and both commitments.
     *
     * Once a key was stored, a save always leaves one that a call can use. Calls rest on this: a provider with
     * no stored key takes the server configuration's, so deleting the last one would silently go back to it.
     *
     * @param  Seen  $seen  the provider as the dialog opened with it
     * @param  array<string, bool>  $keys  the keys to keep, ulid → in use; the others of $seen are deleted
     * @param  list<string>  $added  those of $keys that wait to be put in use
     * @param  int|null  $ceiling  the most a UTC day may cost, in micro-USD (AiMoney::micro()); null: no ceiling
     */
    public function save(User $actor, string $ulid, array $seen, string $name, bool $noTraining, bool $dpa, array $keys, array $added, bool $turnOn, ?int $ceiling): AiProviderResult
    {
        $audits = [];
        try {
            $result = DB::transaction(function () use ($actor, $ulid, $seen, $name, $noTraining, $dpa, $keys, $added, $turnOn, $ceiling, &$audits): AiProviderResult {
                $provider = $this->find($ulid, lock: true);
                $stored = $this->keys($provider);
                $new = AiKeyVault::pending(AiProviderKey::query()->where('provider_id', $provider->id)->whereIn('ulid', $added))->get();
                if (self::differs($this->seen($provider, $stored), $seen) || $new->count() !== count($added)) {
                    return AiProviderResult::Stale;
                }
                $kept = $stored->concat($new)->filter(fn (AiProviderKey $key): bool => array_key_exists($key->ulid, $keys));
                $works = $kept->contains(fn (AiProviderKey $key): bool => $keys[$key->ulid] && $key->expires_at?->isPast() !== true);
                if (! $works && ! ($stored->isEmpty() && $kept->isEmpty() && $this->onServerKey($provider))) {
                    return AiProviderResult::NoKey;
                }
                $status = $turnOn && $noTraining && $dpa ? 'active' : $provider->status;

                foreach ($stored->concat($new) as $key) {
                    $change = $this->put($key, $keys[$key->ulid] ?? null, in_array($key->ulid, $added, true));
                    if ($change !== null) {
                        $audits[] = fn () => $this->auditKey($actor, $name, $key, $change);
                    }
                }
                [$before, $signed, $capped] = [$provider->status, $provider->dpa_signed_at, $provider->daily_budget_micro_usd];
                $provider->forceFill([
                    'name' => $name, 'no_training' => $noTraining, 'status' => $status,
                    'dpa_signed_at' => $dpa ? ($provider->dpa_signed_at ?? now()) : null,
                    'daily_budget_micro_usd' => $ceiling,
                ]);
                $fields = array_values(array_diff(array_keys($provider->getDirty()), ['status']));
                // what was committed to, and since when, is told from the log also after it was taken back
                $data = array_intersect(['no_training', 'dpa_signed_at'], $fields) === [] ? []
                    : ['no_training' => $noTraining, 'dpa' => $dpa, 'dpa_before' => $signed?->toIso8601String()];
                if (in_array('daily_budget_micro_usd', $fields, true)) {
                    $data += ['ceiling_micro_usd' => $ceiling, 'ceiling_micro_usd_before' => $capped];
                }
                $provider->save();
                $this->source->changed();
                if ($fields !== []) {
                    $audits[] = fn () => $this->audit($actor, 'platform.ai_provider.updated', ['provider' => $name, 'fields' => $fields, ...$data]);
                }
                if ($before !== $status) {
                    $audits[] = fn () => $this->audit($actor, 'platform.ai_provider.status', ['provider' => $name, 'from' => $before, 'to' => $status]);
                }

                return match (true) {
                    $status === 'paused' && ! ($noTraining && $dpa) => AiProviderResult::Paused,
                    $before !== $status => AiProviderResult::Running,
                    default => AiProviderResult::Saved,
                };
            });
        } catch (UniqueConstraintViolationException) {
            return AiProviderResult::NameTaken;
        } catch (AiProviderChanged) {
            return AiProviderResult::Stale;
        }
        foreach ($audits as $audit) {
            $audit();
        }

        return $result;
    }

    /** Pauses the provider: no AI call uses it until it runs again. */
    public function pause(User $actor, string $ulid, bool $agreed): AiProviderResult
    {
        return $this->turn($actor, $ulid, 'paused', fn (AiProvider $provider): ?AiProviderResult => ! $agreed && $this->jobsOf($provider) !== []
            ? AiProviderResult::AsksFirst : null);
    }

    /** Lets the provider run again, once it has both commitments and a key a call could use. */
    public function resume(User $actor, string $ulid): AiProviderResult
    {
        return $this->turn($actor, $ulid, 'active', fn (AiProvider $provider): ?AiProviderResult => match (true) {
            ! $provider->no_training || $provider->dpa_signed_at === null => AiProviderResult::NoCommitment,
            ! $this->hasKey($provider) => AiProviderResult::NoKey,
            default => null,
        });
    }

    /**
     * Takes a pause back, also of a provider that ran without its commitments, as long as nothing changed since.
     *
     * @param  Seen  $seen  the provider as the pause left it
     */
    public function undoPause(User $actor, string $ulid, array $seen): AiProviderResult
    {
        return $this->turn($actor, $ulid, 'active', fn (AiProvider $provider): ?AiProviderResult => self::differs($this->seen($provider), $seen) ? AiProviderResult::Stale : null);
    }

    /** @param  \Closure(AiProvider): ?AiProviderResult  $refuses  asked under the lock */
    private function turn(User $actor, string $ulid, string $to, \Closure $refuses): AiProviderResult
    {
        $done = $to === 'active' ? AiProviderResult::Running : AiProviderResult::Paused;
        $changed = null;
        $result = DB::transaction(function () use ($ulid, $to, $refuses, $done, &$changed): AiProviderResult {
            $provider = $this->find($ulid, lock: true);
            if ($provider->status === $to) {
                return $to === 'active' ? $done : AiProviderResult::AlreadyPaused;
            }
            $refusal = $refuses($provider);
            if ($refusal !== null) {
                return $refusal;
            }
            $changed = ['provider' => $provider->name, 'from' => $provider->status, 'to' => $to];
            $provider->forceFill(['status' => $to])->save();
            $this->source->changed();

            return $done;
        });
        if ($changed !== null) {
            $this->audit($actor, 'platform.ai_provider.status', $changed);
        }

        return $result;
    }

    private function hasKey(AiProvider $provider): bool
    {
        return StoredAiKeys::usable(AiProviderKey::query()->where('provider_id', $provider->id))->exists() || $this->onServerKey($provider);
    }

    /** Brings $key to $on (null: deleted); what was done, or null when it was so already. AiProviderChanged when it is gone. */
    private function put(AiProviderKey $key, ?bool $on, bool $waiting): ?string
    {
        if ($on === null) {
            AiProviderKey::query()->whereKey($key->id)->delete();

            return 'deleted';
        }
        if (! $waiting && $on === ($key->status === 'active')) {
            return null;
        }
        if (($on || $waiting) && ! $this->vault->release($key)) {
            throw new AiProviderChanged("AI key {$key->ulid} is gone or was withdrawn.");
        }
        if (! $on) {
            AiProviderKey::query()->whereKey($key->id)->update(['status' => 'off']);
        }

        return $on ? 'on' : 'off';
    }

    /** With the key's number, which no screen shows: the AI ledger names a call's key by it, also after the key is deleted. */
    private function auditKey(User $actor, string $provider, AiProviderKey $key, string $change): void
    {
        $this->audit($actor, 'platform.ai_provider.key', ['provider' => $provider, 'key' => $key->label, 'key_id' => $key->id, 'last4' => $key->last4, 'change' => $change]);
    }

    /** @param  array<string, mixed>  $meta  `provider`, its name, is also what the log names as the thing changed */
    private function audit(User $actor, string $action, array $meta): void
    {
        Audit::record($action, ['site_id' => null, 'actor_id' => $actor->id, 'meta' => ['name' => $meta['provider'] ?? null, ...$meta]]);
    }
}
