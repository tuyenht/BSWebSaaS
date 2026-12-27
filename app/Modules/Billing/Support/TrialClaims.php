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
 * A value is never stored: what is stored and compared is HMAC-SHA-256 over the kind and the
 * normalised value, keyed by a key kept for this alone (`billing.trial_claim_keys`: TRIAL_CLAIM_KEY and
 * its version, and while a key is being replaced, the previous one). A key is refused when it is
 * missing, shorter than 32 bytes, the same as APP_KEY or the password pepper (so a leak of either never
 * opens this table, and a rotation of either never empties it), or, for the previous key, the same
 * version or the same key as the current one.
 *
 * Two versions travel with every claim, and lookups run under every live combination of them:
 *  - the key (current and previous): new claims are written under the current key. A row cannot be
 *    re-keyed (the value is not stored), so the previous key stays set as long as its claims must
 *    count; `billing:trial-claim-keys` lists the claims per key version and fails on a version that
 *    is no longer live.
 *  - the normalisation (NORMALISERS): this class normalises what the caller passes (the value as
 *    typed, or already normalised: normalising is idempotent) under every live version; new claims
 *    are written under the newest. A changed rule is a new version added to the list, so claims made
 *    under the old rule still count while it stays listed, but only for a value whose form under
 *    the old rule is the one the claim was made with. A claim holds an HMAC, never the value, so it
 *    can never be normalised again under a later rule: a later rule that folds less, or refuses what
 *    the old one took, can miss an old verified claim of the same person (a form the old rule kept
 *    apart, a value the newest rule refuses, or any claim once the old version is unlisted). That is
 *    inherent to storing only an HMAC; a new version is a change to weigh, not a free fix.
 *
 * A key version is held to the key it was first used with (trial_claim_keys): on its first use its
 * check value (HMAC-SHA-256 of a fixed label under the key) is stored, and every use compares it, for
 * the current and the previous key alike. A key changed under the same version would make every
 * claim made under that version silently unfindable (its HMACs no longer match), so it is refused
 * with a RuntimeException instead, and `billing:trial-claim-keys` fails on it too.
 *
 * Only a verified claim refuses another trial: an email proven by its code or by Google, a phone once
 * phones are verified. An unverified claim is stored (one row per value and key) and refuses nothing;
 * the first verified claim of the same value takes that row over (verified, verified_at, its own
 * website; created_at stays).
 */
final class TrialClaims
{
    /**
     * The live normalisation versions, each with its rule. The highest writes; every one is read.
     *
     * @var array<int, class-string<TrialClaimNormaliser>>
     */
    public const array NORMALISERS = [1 => TrialClaimNormaliserV1::class];

    private const int MIN_KEY_BYTES = 32;

    /** What a key's check value is the HMAC of (trial_claim_keys.check_value). */
    private const string KEY_CHECK_LABEL = "trial_claims key check\n1";

    /** smallint */
    private const int MAX_VERSION = 32767;

    /** @param  array<int, class-string<TrialClaimNormaliser>>  $normalisers  version => rule (NORMALISERS) */
    public function __construct(private readonly array $normalisers = self::NORMALISERS) {}

    /**
     * Record that $value started the trial of website $siteId, inside the caller's transaction (the
     * one that creates the trial website), so the two commit or roll back together.
     *
     * True when the trial may go ahead: the claim is recorded, or it is unverified (it refuses nothing).
     * False when the value already has a verified claim, under any live key and normalisation: nothing
     * is written, and the caller refuses the trial (and rolls back what it wrote). A claim made at the
     * same moment by another transaction waits for it on the unique key, then sees its result.
     */
    public function claim(TrialClaimKind $kind, string $value, ?int $siteId, bool $verified): bool
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A trial claim is recorded inside the transaction that creates the trial website: call claim() inside it.');
        }

        $forms = $this->forms($kind, $value);
        $normVersion = array_key_first($forms);
        ['keys' => $keys] = $this->keys(record: true);
        $current = array_key_first($keys);
        $written = self::digest($kind, $forms[$normVersion], $keys[$current]);

        if ($verified) {
            $others = array_values(array_filter(
                self::digests($kind, $forms, $keys),
                static fn (array $pair): bool => $pair !== [$current, $written],
            ));
            if ($others !== [] && $this->verifiedUnder($kind, $others)) {
                return false;
            }
        }

        $row = DB::selectOne(<<<'SQL'
            insert into trial_claims (kind, value_hmac, key_version, norm_version, site_id, verified, verified_at, created_at)
            values (?, decode(?, 'hex'), ?, ?, ?, ?, case when ? then now() end, now())
            on conflict on constraint trial_claims_value_unique do update
                set verified = true, verified_at = excluded.verified_at, site_id = excluded.site_id
                where not trial_claims.verified and excluded.verified
            returning id
            SQL, [$kind->value, $written, $current, $normVersion, $siteId, $verified, $verified]);

        return ! $verified || $row !== null;
    }

    /**
     * Whether $value already has a verified claim, under any live key and normalisation. With $record false
     * nothing is written: the check value of a key used for the first time is left for the next claim to store.
     * $exceptSiteId: the claim made for that website is not counted.
     */
    public function isClaimed(TrialClaimKind $kind, string $value, bool $record = true, ?int $exceptSiteId = null): bool
    {
        $forms = $this->forms($kind, $value);

        return $this->verifiedUnder($kind, self::digests($kind, $forms, $this->keys(record: $record)['keys']), exceptSiteId: $exceptSiteId);
    }

    /**
     * Whether $value has a verified claim made for a website of customer $customerId (in the trash or not),
     * under any live key and normalisation: the trial that claim allowed is this customer's, whose websites
     * its own website limit (`sites.max`) holds, so another of them is not a second trial by the claim.
     *
     * The contract for whoever writes a claim (the sign-up): claim() is given the id of the trial website
     * the claim is made for, in the transaction that makes that website, never null. A claim with no
     * website (written without one, or its website row deleted: SET NULL) is nobody's here: it refuses a
     * trial to every customer, as another customer's claim does (TrialSiteGuard: claimed).
     */
    public function heldBy(TrialClaimKind $kind, string $value, int $customerId): bool
    {
        $forms = $this->forms($kind, $value);

        return $this->verifiedUnder($kind, self::digests($kind, $forms, $this->keys(record: true)['keys']), $customerId);
    }

    /**
     * Whether a current key is set at all (TRIAL_CLAIM_KEY). Unset, nothing can be claimed or looked up;
     * set, a key that would be refused still throws where it is used.
     */
    public function configured(): bool
    {
        return Cast::string(Cast::arr(Cast::arr(config('billing.trial_claim_keys'))['current'] ?? null)['key'] ?? null) !== '';
    }

    /** Whether any verified claim is stored, under whatever key: with no key set, those cannot be looked up. */
    public function anyVerified(): bool
    {
        return TrialClaim::query()->where('verified', true)->exists();
    }

    /**
     * The claims stored per key version, and which versions are live (checked as claim() checks
     * them: a key that would be refused, or that is not the key its version was first used with,
     * throws here too). Read-only: a live version not used yet is listed as unchecked, not recorded.
     *
     * @return array{live: list<int>, unchecked: list<int>, counts: array<int, int>} counts: key version => claims
     */
    public function keyVersionCounts(): array
    {
        ['keys' => $keys, 'unchecked' => $unchecked] = $this->keys(record: false);
        $live = array_keys($keys);
        $counts = [];
        /** @var list<object{key_version: int|string, claims: int|string}> $rows */
        $rows = DB::select('select key_version, count(*) as claims from trial_claims group by key_version order by key_version');
        foreach ($rows as $row) {
            $counts[Cast::int($row->key_version)] = Cast::int($row->claims);
        }

        return ['live' => $live, 'unchecked' => $unchecked, 'counts' => $counts];
    }

    /**
     * $value under every live normalisation version that takes it, the newest first.
     *
     * @return non-empty-array<int, string> version => normalised value
     */
    private function forms(TrialClaimKind $kind, string $value): array
    {
        $normalisers = $this->normalisers;
        krsort($normalisers);
        if ($normalisers === []) {
            throw new LogicException('TrialClaims needs at least one normalisation version.');
        }

        $forms = [];
        foreach ($normalisers as $version => $class) {
            if ($version < 1 || $version > self::MAX_VERSION) {
                throw new LogicException("A normalisation version is 1 to 32767, not {$version}.");
            }
            $normaliser = app($class);
            if (! $normaliser instanceof TrialClaimNormaliser) {
                throw new LogicException("Normalisation version {$version} is no TrialClaimNormaliser.");
            }
            $form = $normaliser->normalise($kind, $value);
            if ($form !== null && $form !== '') {
                $forms[$version] = $form;
            }
        }

        if ($forms === [] || array_key_first($forms) !== array_key_first($normalisers)) {
            throw new InvalidArgumentException("A trial claim takes a valid {$kind->value}: the newest normalisation refused the value.");
        }

        return $forms;
    }

    /**
     * Every (key version, HMAC) pair to look for: each normalised form under each live key, once.
     *
     * @param  array<int, string>  $forms  normalisation version => value
     * @param  array<int, string>  $keys  key version => key
     * @return list<array{0: int, 1: string}>
     */
    private static function digests(TrialClaimKind $kind, array $forms, array $keys): array
    {
        $pairs = [];
        foreach ($keys as $version => $key) {
            foreach (array_unique($forms) as $form) {
                $pairs[] = [$version, self::digest($kind, $form, $key)];
            }
        }

        return $pairs;
    }

    /**
     * @param  list<array{0: int, 1: string}>  $pairs  (key version, HMAC as hex)
     * @param  int|null  $customerId  only a claim made for a website of that customer
     * @param  int|null  $exceptSiteId  any claim but the one made for that website (one that names none counts)
     */
    private function verifiedUnder(TrialClaimKind $kind, array $pairs, ?int $customerId = null, ?int $exceptSiteId = null): bool
    {
        return TrialClaim::query()
            ->where('kind', $kind->value)
            ->where('verified', true)
            ->when($customerId !== null, static fn (Builder $q): Builder => $q->whereIn('site_id', DB::table('sites')->select('id')->where('tenant_id', $customerId)))
            ->when($exceptSiteId !== null, static fn (Builder $q): Builder => $q->whereRaw('site_id is distinct from ?', [$exceptSiteId]))
            ->where(static function (Builder $any) use ($pairs): void {
                foreach ($pairs as [$version, $digest]) {
                    $any->orWhere(static fn (Builder $one): Builder => $one
                        ->where('key_version', $version)
                        ->whereRaw("value_hmac = decode(?, 'hex')", [$digest]));
                }
            })
            ->exists();
    }

    /** HMAC-SHA-256 over the kind and the value, as hex (decoded to bytea in SQL). */
    private static function digest(TrialClaimKind $kind, string $normalised, string $key): string
    {
        return hash_hmac('sha256', $kind->value."\n".$normalised, $key);
    }

    /**
     * The live keys, the current one first, each held to the key its version was first used with
     * (checkKeys). With $record, a version used for the first time has its check value stored.
     *
     * @return array{keys: non-empty-array<int, string>, unchecked: list<int>} key version => key; the
     *                                                                         versions with no check value stored
     */
    private function keys(bool $record): array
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
            $key = self::key($previous, 'TRIAL_CLAIM_PREVIOUS_KEY');
            if (hash_equals($keys[array_key_first($keys)], $key)) {
                throw new RuntimeException('TRIAL_CLAIM_PREVIOUS_KEY is the same key as TRIAL_CLAIM_KEY: a rotation needs a new key under the next version.');
            }
            $keys[$version] = $key;
        }

        return ['keys' => $keys, 'unchecked' => self::checkKeys($keys, $record)];
    }

    /**
     * Compares each live key with the check value stored for its version, and throws when one differs:
     * a key replaced under the same version would leave every claim of that version unfindable. With
     * $record, the versions with no check value yet get one (a concurrent first use may win the insert;
     * the values are read again and compared either way).
     *
     * @param  non-empty-array<int, string>  $keys  key version => key
     * @return list<int> the versions that still have no check value
     */
    private static function checkKeys(array $keys, bool $record): array
    {
        $stored = self::storedKeyChecks(array_keys($keys));
        $missing = array_diff_key($keys, $stored);
        if ($missing !== [] && $record) {
            $rows = [];
            $bindings = [];
            foreach ($missing as $version => $key) {
                $rows[] = "(?, decode(?, 'hex'))";
                array_push($bindings, $version, self::keyCheck($key));
            }
            DB::insert('insert into trial_claim_keys (key_version, check_value) values '.implode(', ', $rows).' on conflict (key_version) do nothing', $bindings);
            $stored = self::storedKeyChecks(array_keys($keys));
        }

        $current = array_key_first($keys);
        foreach ($keys as $version => $key) {
            if (isset($stored[$version]) && ! hash_equals($stored[$version], self::keyCheck($key))) {
                $name = $version === $current ? 'TRIAL_CLAIM_KEY' : 'TRIAL_CLAIM_PREVIOUS_KEY';
                throw new RuntimeException("{$name} is not the key that key version {$version} was first used with, so no claim made under that version would be found. Put that version's key back; a new key takes the next version (and the old one stays as TRIAL_CLAIM_PREVIOUS_KEY while its claims must count).");
            }
        }

        return array_values(array_diff(array_keys($keys), array_keys($stored)));
    }

    /**
     * @param  list<int>  $versions
     * @return array<int, string> key version => check value as hex
     */
    private static function storedKeyChecks(array $versions): array
    {
        $checks = [];
        /** @var list<object{key_version: int|string, check_hex: string}> $rows */
        $rows = DB::select(
            "select key_version, encode(check_value, 'hex') as check_hex from trial_claim_keys where key_version in (".implode(', ', array_fill(0, count($versions), '?')).')',
            $versions,
        );
        foreach ($rows as $row) {
            $checks[Cast::int($row->key_version)] = Cast::string($row->check_hex);
        }

        return $checks;
    }

    /** A key's check value, as hex: HMAC-SHA-256 of a fixed label under the key. */
    private static function keyCheck(string $key): string
    {
        return hash_hmac('sha256', self::KEY_CHECK_LABEL, $key);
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
