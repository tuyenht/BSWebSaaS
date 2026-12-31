<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiProviderKey;
use App\Modules\Shared\Ai\AiKeySecret;
use App\Modules\Shared\Ai\AiStoredKey;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The one way an AI provider key is written, replaced or read (platform side; callers authorize).
 * The database never sees the key: it stores the row-bound ciphertext (AiKeyCipher), the last four
 * characters and a fingerprint, HMAC-SHA256 under the password pepper, which refuses the same key
 * twice without storing it. app_user cannot read the ciphertext column; secret() reads it through
 * ai_key_secret(ulid). The ciphertext is bound to the provider's endpoint at the time (AiKeyCipher):
 * a key is only ever read back for the endpoint it was stored for. A refused write is rethrown without
 * its query (whose bindings hold the ciphertext). Holds no state.
 *
 * A key added on the console waits until its dialog is saved: `off` and withdrawn from the moment it was
 * made (`revoked_at` = `created_at`), so the database gives its ciphertext to no call. release() puts it in
 * use; a key withdrawn later in its life is never put back.
 *
 * Whoever writes a key or a provider tells StoredAiKeys::changed() afterwards, in the same transaction.
 */
final readonly class AiKeyVault
{
    public function __construct(private AiKeyCipher $cipher) {}

    /** Stores a new key of $provider; the row as the app may read it. */
    public function store(
        AiProvider $provider,
        string $label,
        #[\SensitiveParameter] string $secret,
        string $purpose = 'any',
        string $scope = 'workspace',
    ): AiProviderKey {
        $ulid = (string) Str::ulid();
        // Built before the closure, so the closure (and any trace that prints it) never holds the key.
        $row = [
            'ulid' => $ulid,
            'provider_id' => $provider->id,
            'label' => $label,
            'scope' => $scope,
            'purpose' => $purpose,
            ...$this->material($ulid, $provider->ulid, $provider->base_url, $secret),
        ];

        $this->write(fn () => DB::table('ai_provider_keys')->insert($row));

        return AiProviderKey::query()->where('ulid', $ulid)->firstOrFail();
    }

    /**
     * Stores a key that waits to be put in use (release()). The same key left waiting by an earlier dialog
     * gives way to this one; a key in the provider's list is refused, as ever.
     */
    public function storePending(AiProvider $provider, string $label, #[\SensitiveParameter] string $secret): AiProviderKey
    {
        $fingerprint = self::fingerprint(trim($secret));

        return DB::transaction(function () use ($provider, $label, $secret, $fingerprint): AiProviderKey {
            self::pending(AiProviderKey::query()->where('fingerprint', $fingerprint))->delete();
            $key = $this->store($provider, $label, $secret);
            AiProviderKey::query()->whereKey($key->id)->update(['status' => 'off', 'revoked_at' => DB::raw('created_at')]);

            return $key->refresh();
        });
    }

    /** Puts a key in use: one that waited, or one that was turned off. False: it is gone, or was withdrawn. */
    public function release(AiProviderKey $key): bool
    {
        return AiProviderKey::query()->whereKey($key->id)
            ->where(static fn (Builder $q): Builder => $q->whereNull('revoked_at')
                ->orWhere(static fn (Builder $waits): Builder => self::pending($waits)))
            ->update(['status' => 'active', 'revoked_at' => null]) > 0;
    }

    /**
     * The keys of $query that wait to be put in use.
     *
     * @param  Builder<AiProviderKey>  $query
     * @return Builder<AiProviderKey>
     */
    public static function pending(Builder $query): Builder
    {
        return $query->where('status', 'off')->whereColumn('revoked_at', 'created_at');
    }

    /**
     * The keys of $query that were put in use once, whatever became of them.
     *
     * @param  Builder<AiProviderKey>  $query
     * @return Builder<AiProviderKey>
     */
    public static function stored(Builder $query): Builder
    {
        return $query->where(static fn (Builder $q): Builder => $q->where('status', '<>', 'off')
            ->orWhereNull('revoked_at')->orWhereColumn('revoked_at', '<>', 'created_at'));
    }

    /** Replaces the key of $key (rotation): the row keeps its ulid, label and purpose. */
    public function replace(AiProviderKey $key, #[\SensitiveParameter] string $secret): void
    {
        $provider = $this->provider($key);
        $material = $this->material($key->ulid, $provider['ulid'], $provider['base_url'], $secret);

        $this->write(fn () => DB::table('ai_provider_keys')->where('ulid', $key->ulid)->update([
            ...$material,
            'last_verified_at' => null,
            'updated_at' => now(),
        ]));
    }

    /** The decrypted key of $key; AiKeyUnreadable when revoked, undecryptable or bound to another row. */
    public function secret(AiProviderKey $key): AiKeySecret
    {
        return $this->forCall($key)->secret;
    }

    /** secret() with the address it was read for, so a key never goes to another one than it was stored for. */
    public function forCall(AiProviderKey $key): AiStoredKey
    {
        $row = DB::selectOne('select secret_encrypted, cipher_version from public.ai_key_secret(?)', [$key->ulid]);
        if ($row === null) {
            throw new AiKeyUnreadable("AI key {$key->ulid} is revoked or gone.");
        }
        $row = (array) $row;

        $provider = $this->provider($key);

        return new AiStoredKey(
            $this->cipher->decrypt($key->ulid, $provider['ulid'], $provider['base_url'], Cast::string($row['secret_encrypted'] ?? null), Cast::int($row['cipher_version'] ?? null)),
            $key->id,
            $key->provider_id,
            $provider['base_url'],
        );
    }

    /**
     * The decrypted key of $key also while it waits to be put in use, to try its connection before it is
     * saved. The wait is lifted and set again in one transaction, so no other reader ever finds it lifted.
     */
    public function secretToTest(AiProviderKey $key): AiKeySecret
    {
        return DB::transaction(function () use ($key): AiKeySecret {
            $waits = self::pending(AiProviderKey::query()->whereKey($key->id))->update(['revoked_at' => null]) > 0;
            $secret = $this->secret($key);
            if ($waits) {
                AiProviderKey::query()->whereKey($key->id)->update(['revoked_at' => DB::raw('created_at')]);
            }

            return $secret;
        });
    }

    /** HMAC-SHA256 of the key under the password pepper (never stored with the key). */
    public static function fingerprint(#[\SensitiveParameter] string $secret): string
    {
        $pepper = Cast::string(config('hashing.pepper'));
        if ($pepper === '') {
            throw new AiKeyUnreadable('AUTH_PASSWORD_PEPPER is not set: an AI key cannot be fingerprinted.');
        }

        return hash_hmac('sha256', $secret, $pepper);
    }

    /**
     * @return array{secret_encrypted: string, cipher_version: int, fingerprint: string, last4: string}
     */
    private function material(string $keyUlid, string $providerUlid, ?string $baseUrl, #[\SensitiveParameter] string $secret): array
    {
        $secret = trim($secret);
        if (mb_strlen($secret) < 8) {
            throw new AiKeyUnreadable('An AI key is at least 8 characters.');
        }

        return [
            'secret_encrypted' => $this->cipher->encrypt($keyUlid, $providerUlid, $baseUrl, $secret),
            'cipher_version' => AiKeyCipher::CURRENT_VERSION,
            'fingerprint' => self::fingerprint($secret),
            'last4' => mb_substr($secret, -4),
        ];
    }

    /**
     * The key's provider as the ciphertext binds it: its ulid and its endpoint now.
     *
     * @return array{ulid: string, base_url: string|null}
     */
    private function provider(AiProviderKey $key): array
    {
        $row = (array) AiProvider::query()->whereKey($key->provider_id)->toBase()->first(['ulid', 'base_url']);
        $url = $row['base_url'] ?? null;

        return ['ulid' => Cast::string($row['ulid'] ?? null), 'base_url' => is_string($url) ? $url : null];
    }

    private function write(callable $write): void
    {
        try {
            DB::transaction(function () use ($write): void {
                $write();
            });
        } catch (QueryException $e) {
            $state = Cast::string($e->errorInfo[0] ?? null, '?');
            $what = $state === '23505' ? 'this key is already stored' : "the database refused it ({$state})";

            throw new AiKeyUnreadable("The AI key was not saved: {$what}.");
        }
    }
}
