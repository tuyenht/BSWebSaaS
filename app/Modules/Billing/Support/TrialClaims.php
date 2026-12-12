<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Models\TrialClaim;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * One free trial per person (trial_claims, migration 2131_01_01_000000): the only reader and writer of
 * the table.
 *
 * A value is never stored: what is stored and compared is HMAC-SHA-256 over the kind and the value,
 * keyed by a key kept for this alone (`billing.trial_claim_keys`: TRIAL_CLAIM_KEY and its version, and
 * while a key is being replaced, the previous one). A key is refused when it is missing, shorter than
 * 32 bytes, or the same as APP_KEY or the password pepper, so a leak of either never opens this table,
 * and a rotation of either never empties it. Lookups run under every live key (the current and the
 * previous), so a claim made before a rotation still counts; new claims are written under the current
 * key.
 *
 * The caller normalises the value first (lower-case email with the provider's own rules, E.164 phone)
 * and passes the version of the rule it used; this class takes the string as it is.
 *
 * Only a verified claim refuses another trial: an email proven by its code or by Google, a phone once
 * phones are verified. An unverified claim is stored (one row per value and key) and refuses nothing;
 * the first verified claim of the same value takes that row over (verified, with its own website).
 */
final class TrialClaims
{
    private const int MIN_KEY_BYTES = 32;

    /** smallint */
    private const int MAX_VERSION = 32767;

    /**
     * Record that $normalised started the trial of website $siteId, inside the caller's transaction
     * (the one that creates the trial website), so the two commit or roll back together.
     *
     * True when the trial may go ahead: the claim is recorded, or it is unverified (it refuses nothing).
     * False when the value already has a verified claim, under any live key: nothing is written, and the
     * caller refuses the trial (and rolls back what it wrote). A claim made at the same moment by another
     * transaction waits for it on the unique key, then sees its result.
     */
    public function claim(TrialClaimKind $kind, string $normalised, int $normVersion, ?int $siteId, bool $verified): bool
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A trial claim is recorded inside the transaction that creates the trial website: call claim() inside it.');
        }
        self::assertValue($normalised);
        if ($normVersion < 1 || $normVersion > self::MAX_VERSION) {
            throw new InvalidArgumentException("A normalisation version is 1 to 32767, not {$normVersion}.");
        }

        $keys = $this->keys();
        $current = array_key_first($keys);
        $previous = array_diff_key($keys, [$current => true]);
        if ($verified && $previous !== [] && $this->verifiedUnder($kind, $normalised, $previous)) {
            return false;
        }

        $written = DB::selectOne(<<<'SQL'
            insert into trial_claims (kind, value_hmac, key_version, norm_version, site_id, verified, created_at)
            values (?, decode(?, 'hex'), ?, ?, ?, ?, now())
            on conflict on constraint trial_claims_value_unique do update
                set verified = true, site_id = excluded.site_id, created_at = excluded.created_at
                where not trial_claims.verified and excluded.verified
            returning id
            SQL, [$kind->value, self::digest($kind, $normalised, $keys[$current]), $current, $normVersion, $siteId, $verified]);

        return ! $verified || $written !== null;
    }

    /** Whether $normalised already has a verified claim, under any live key. */
    public function isClaimed(TrialClaimKind $kind, string $normalised): bool
    {
        self::assertValue($normalised);

        return $this->verifiedUnder($kind, $normalised, $this->keys());
    }

    /** @param  array<int, string>  $keys  key version => key */
    private function verifiedUnder(TrialClaimKind $kind, string $normalised, array $keys): bool
    {
        return TrialClaim::query()
            ->where('kind', $kind->value)
            ->where('verified', true)
            ->where(static function (Builder $any) use ($kind, $normalised, $keys): void {
                foreach ($keys as $version => $key) {
                    $any->orWhere(static fn (Builder $one): Builder => $one
                        ->where('key_version', $version)
                        ->whereRaw("value_hmac = decode(?, 'hex')", [self::digest($kind, $normalised, $key)]));
                }
            })
            ->exists();
    }

    /** HMAC-SHA-256 over the kind and the value, as hex (decoded to bytea in SQL). */
    private static function digest(TrialClaimKind $kind, string $normalised, string $key): string
    {
        return hash_hmac('sha256', $kind->value."\n".$normalised, $key);
    }

    private static function assertValue(string $normalised): void
    {
        if ($normalised === '' || trim($normalised) !== $normalised) {
            throw new InvalidArgumentException('A trial claim takes the normalised value: not empty, no surrounding spaces.');
        }
    }

    /**
     * The live keys, the current one first.
     *
     * @return non-empty-array<int, string> key version => key
     */
    private function keys(): array
    {
        $config = Cast::arr(config('billing.trial_claim_keys'));
        $current = Cast::arr($config['current'] ?? null);
        $keys = [self::version($current, 'TRIAL_CLAIM_KEY_VERSION') => self::key($current, 'TRIAL_CLAIM_KEY')];

        $previous = Cast::arr($config['previous'] ?? null);
        if (Cast::string($previous['key'] ?? null) !== '') {
            $version = self::version($previous, 'TRIAL_CLAIM_PREVIOUS_KEY_VERSION');
            if (array_key_exists($version, $keys)) {
                throw new RuntimeException("TRIAL_CLAIM_PREVIOUS_KEY_VERSION is {$version}, the current key's version: give the new key the next version.");
            }
            $keys[$version] = self::key($previous, 'TRIAL_CLAIM_PREVIOUS_KEY');
        }

        return $keys;
    }

    /** @param  array<string, mixed>  $entry */
    private static function version(array $entry, string $name): int
    {
        $version = Cast::int($entry['version'] ?? null);
        if ($version < 1 || $version > self::MAX_VERSION) {
            throw new RuntimeException("{$name} must be a whole number from 1 to 32767.");
        }

        return $version;
    }

    /** @param  array<string, mixed>  $entry */
    private static function key(array $entry, string $name): string
    {
        $raw = Cast::string($entry['key'] ?? null);
        if ($raw === '') {
            throw new RuntimeException("{$name} is not set: trial claims need a key of their own (php -r \"echo 'base64:'.base64_encode(random_bytes(32));\").");
        }
        $key = self::decode($raw);
        if ($key === null || strlen($key) < self::MIN_KEY_BYTES) {
            throw new RuntimeException("{$name} must be at least 32 bytes (or base64: and 32 bytes encoded).");
        }

        $appKey = self::decode(Cast::string(config('app.key')));
        $pepper = Cast::string(config('hashing.pepper'));
        if (($appKey !== null && $appKey !== '' && hash_equals($appKey, $key)) || ($pepper !== '' && (hash_equals($pepper, $key) || hash_equals($pepper, $raw)))) {
            throw new RuntimeException("{$name} must be a key of its own, not APP_KEY or the password pepper.");
        }

        return $key;
    }

    /** A configured key as bytes: `base64:` and the encoded bytes, or the string itself; null when the base64 is broken. */
    private static function decode(string $raw): ?string
    {
        if (! str_starts_with($raw, 'base64:')) {
            return $raw;
        }
        $bytes = base64_decode(substr($raw, 7), true);

        return $bytes === false ? null : $bytes;
    }
}
