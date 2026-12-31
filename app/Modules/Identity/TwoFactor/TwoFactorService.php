<?php

namespace App\Modules\Identity\TwoFactor;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Shared\Support\Cast;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * TOTP two-factor (design.md §29 / C1). Secret + recovery codes are encrypted at
 * rest (model casts). Mandatory for platform operators; optional for a website's
 * members, unless that website asks for it.
 *
 * A code from the app is accepted once (RFC 6238 §5.2): wherever a member types it (sign-in, a
 * re-check before a sensitive step, turning the app on), the 30-second step it matched is taken
 * for that member, and that step or an earlier one never passes again. What is taken lives in the
 * cache (shared by every worker), never in this object.
 */
final readonly class TwoFactorService
{
    /** moveTo(): the new secret is in place. */
    public const string MOVED = 'moved';

    /** moveTo(): the code from the new app was wrong (or already taken); nothing was written. */
    public const string MOVE_WRONG_CODE = 'wrong_code';

    /** moveTo(): the recovery code the member proved themselves with is gone (used meanwhile); nothing was written. */
    public const string MOVE_RECOVERY_GONE = 'recovery_gone';

    /** moveTo(): two-step sign-in was switched off or set up again meanwhile; nothing was written. */
    public const string MOVE_CHANGED = 'changed';

    private const int RECOVERY_CODES = 8;

    /**
     * The characters of a recovery code: capitals and digits without 0/O and 1/I, which read alike
     * on paper. 32 of them over 8 places: 2^40 codes, each one tried at most a few times a window.
     */
    private const string RECOVERY_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const int VERIFY_WINDOW = 2; // tolerate ±2 periods of clock skew

    /** How long a taken step is remembered: longer than the 2 × VERIFY_WINDOW + 1 periods of 30 s a code can pass in. */
    private const int TAKEN_TTL = 300;

    public function __construct(private Google2FA $engine) {}

    public function generateSecret(): string
    {
        return $this->engine->generateSecretKey();
    }

    /**
     * The member's app code, accepted once: false for a wrong code and for a code whose step was
     * already taken (the same code again, an older one, or the same code sent twice side by side).
     * A wrong code is never remembered. A stored secret that can no longer be read refuses every code.
     */
    public function verifyOnce(User $user, string $code): bool
    {
        $secret = $user->authenticatorSecret() ?? '';

        return $secret !== '' && $this->take($user, $secret, $code);
    }

    public function otpauthUri(User $user, string $secret): string
    {
        $issuer = is_string(config('app.name')) ? config('app.name') : 'BSWebSaaS';

        return $this->engine->getQRCodeUrl($issuer, $user->email, $secret);
    }

    public function qrSvg(User $user, string $secret): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(192), new SvgImageBackEnd));

        return $writer->writeString($this->otpauthUri($user, $secret));
    }

    /**
     * Enable 2FA once the user proves possession of the secret. Returns false on a
     * bad code (nothing is persisted). Written with the member's row locked, and only while the
     * account still has the password $user was loaded with.
     *
     * @throws PasswordReplaced
     */
    public function enable(User $user, string $secret, string $code): bool
    {
        if (! $this->take($user, $secret, $code)) {
            return false;
        }

        $now = now();
        $user->getConnection()->transaction(function () use ($user, $secret, $now): void {
            $user->lockUnderSamePassword();
            $user->forceFill([
                'two_factor_secret' => $secret,
                'two_factor_recovery_codes' => $this->generateRecoveryCodes(),
                'two_factor_confirmed_at' => $now,
                'two_factor_secret_set_at' => $now,
            ])->save();
        });

        return true;
    }

    /**
     * A short fingerprint of the account's secret: lets a step started on one secret check, later,
     * that the account still uses that same secret, without keeping the secret itself. A secret that
     * no longer decrypts is known by its stored text, so its owner can still replace it.
     */
    public function fingerprint(User $user): string
    {
        $secret = $user->authenticatorSecret() ?? Cast::string($user->getRawOriginal('two_factor_secret'));

        return substr(hash('sha256', $secret), 0, 16);
    }

    /**
     * Whether $code is one of the member's unused recovery codes, taking nothing (moveTo() takes
     * it later). In small letters, with spaces, or without its dash it is the same code.
     */
    public function hasRecoveryCode(User $user, string $code): bool
    {
        return self::matchRecovery($user->recoveryCodes(), $code) !== null;
    }

    /**
     * A recovery code in the one form codes are compared in: capitals, no spaces, the dash in its
     * place. Codes are issued as 8 characters (ABCD-2345); codes issued earlier as 10 small letters
     * and digits (abcde-12345) are kept until the member makes new ones, and compare the same way.
     */
    public static function recoveryForm(string $code): string
    {
        $code = Str::upper((string) preg_replace('/\s+/', '', $code));

        if (preg_match('/^[A-Z0-9]{8}$/', $code) === 1) {
            return substr($code, 0, 4).'-'.substr($code, 4);
        }

        return preg_match('/^[A-Z0-9]{10}$/', $code) === 1 ? substr($code, 0, 5).'-'.substr($code, 5) : $code;
    }

    /** Whether $code has the shape of a recovery code, new (ABCD-2345) or earlier (abcde-12345). */
    public static function looksLikeRecoveryCode(string $code): bool
    {
        return preg_match('/^(?:[A-Z0-9]{4}-[A-Z0-9]{4}|[A-Z0-9]{5}-[A-Z0-9]{5})$/', self::recoveryForm($code)) === 1;
    }

    /**
     * The stored code $typed matches (as stored), or null: an empty entry never matches.
     *
     * @param  list<string>  $stored
     */
    private static function matchRecovery(array $stored, string $typed): ?string
    {
        $form = self::recoveryForm($typed);
        if ($form === '') {
            return null;
        }
        foreach ($stored as $code) {
            if (hash_equals(self::recoveryForm($code), $form)) {
                return $code;
            }
        }

        return null;
    }

    /**
     * What a pending move keeps in the session for the recovery code it will take: a keyed hash
     * (the app key), so a session store that leaks cannot be searched offline for the code.
     */
    public static function recoveryDigest(string $code): string
    {
        return hash_hmac('sha256', 'two-factor-recovery|'.self::recoveryForm($code), Cast::string(config('app.key')));
    }

    /**
     * Whether $recoveryHash names the stored code $stored: its recoveryDigest(), or the hash of the
     * code in small letters, which is what a move started before codes were compared in capitals
     * keeps in its session (both are keyed hashes of the very code the member typed).
     */
    private static function digestNames(string $recoveryHash, string $stored): bool
    {
        return hash_equals($recoveryHash, self::recoveryDigest($stored))
            || hash_equals($recoveryHash, hash_hmac('sha256', 'two-factor-recovery|'.Str::lower(self::recoveryForm($stored)), Cast::string(config('app.key'))));
    }

    /**
     * Move two-step sign-in to a new authenticator app while it stays on: once $code proves the
     * new app holds $secret, the account's secret is replaced and, when the member proved
     * themselves with a recovery code ($recoveryHash, its recoveryDigest()), that code is taken, both in one
     * transaction on the member's row read again under a row lock. Refused, writing nothing, when
     * the account no longer uses the secret the move started from ($from, fingerprint()) or is no
     * longer on, or when that recovery code is gone. The recovery codes are otherwise kept and
     * two_factor_confirmed_at is never touched: two_factor_secret_set_at says when the new app was put
     * in place. $user is brought up to date with what was stored.
     *
     * Returns MOVED, MOVE_WRONG_CODE, MOVE_RECOVERY_GONE or MOVE_CHANGED.
     *
     * @throws PasswordReplaced the account no longer has the password $user was loaded with
     */
    public function moveTo(User $user, string $from, string $secret, string $code, ?string $recoveryHash): string
    {
        if (! $this->take($user, $secret, $code)) {
            return self::MOVE_WRONG_CODE;
        }

        $outcome = $user->getConnection()->transaction(function () use ($user, $from, $secret, $recoveryHash): User|string {
            $locked = $user->lockUnderSamePassword();
            if ($locked->two_factor_confirmed_at === null || ! hash_equals($from, $this->fingerprint($locked))) {
                return self::MOVE_CHANGED;
            }

            $changes = ['two_factor_secret' => $secret, 'two_factor_secret_set_at' => now()];
            if ($recoveryHash !== null) {
                $codes = $locked->recoveryCodes();
                $left = array_values(array_filter($codes, static fn (string $c): bool => ! self::digestNames($recoveryHash, $c)));
                if (count($left) === count($codes)) {
                    return self::MOVE_RECOVERY_GONE;
                }
                $changes['two_factor_recovery_codes'] = $left;
            }

            $locked->forceFill($changes)->save();

            return $locked;
        });

        if (is_string($outcome)) {
            return $outcome;
        }

        $written = array_intersect_key(
            $outcome->getAttributes(),
            array_flip(array_filter(['two_factor_secret', 'two_factor_secret_set_at', 'two_factor_recovery_codes', $user->getUpdatedAtColumn()])),
        );
        $user->setRawAttributes([...$user->getAttributes(), ...$written])->syncOriginalAttributes(array_keys($written));

        return self::MOVED;
    }

    /**
     * Take one of the member's recovery codes: true once per code, false for a wrong code (nothing
     * is written then). The list is encrypted, so the database cannot match a code itself: the
     * member's row is read again under a row lock, checked and written back in one transaction (a
     * savepoint when the request already holds one, the lock then lasting until the request
     * commits). Two requests at once therefore run one after the other on what the other wrote,
     * never on the copy loaded at the start of the request: the same code passes once, and two
     * different codes are both gone afterwards. $user is brought up to date with what was stored.
     */
    public function consumeRecoveryCode(User $user, string $code): bool
    {
        // in small letters, with spaces or without its dash it is the same code, wherever it is
        // entered (recoveryForm)
        if (self::recoveryForm($code) === '') {
            return false;
        }

        $stored = $user->getConnection()->transaction(static function () use ($user, $code): ?User {
            $locked = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();
            $codes = $locked instanceof User ? $locked->recoveryCodes() : [];
            $match = $locked instanceof User ? self::matchRecovery($codes, $code) : null;

            if (! $locked instanceof User || $match === null) {
                return null;
            }

            $locked->forceFill([
                'two_factor_recovery_codes' => array_values(array_filter($codes, static fn (string $c): bool => $c !== $match)),
            ])->save();

            return $locked;
        });

        if ($stored === null) {
            return false;
        }

        $written = array_intersect_key(
            $stored->getAttributes(),
            array_flip(array_filter(['two_factor_recovery_codes', $user->getUpdatedAtColumn()])),
        );
        $user->setRawAttributes([...$user->getAttributes(), ...$written])->syncOriginalAttributes(array_keys($written));

        return true;
    }

    /**
     * @return list<string>
     */
    public function generateRecoveryCodes(int $count = self::RECOVERY_CODES): array
    {
        $last = strlen(self::RECOVERY_ALPHABET) - 1;
        $pick = static fn (): string => self::RECOVERY_ALPHABET[random_int(0, $last)];

        return array_map(
            static fn (): string => implode('', array_map($pick, range(1, 4))).'-'.implode('', array_map($pick, range(1, 4))),
            range(1, $count),
        );
    }

    /**
     * Check the code first (a wrong one leaves nothing behind), then take the step it matched. Only
     * a step after the last one taken can match; the atomic add settles two requests carrying the
     * same code (one gets it), and every taken step keeps its own key for TAKEN_TTL, so no write
     * order can let a taken step pass again. The last-step mark is a plain read and write: two
     * different codes sent side by side can leave it lower, so an older step nobody took may still
     * pass then. Keys carry a short hash of the secret: setting the app up again with a new secret
     * starts clean.
     */
    private function take(User $user, string $secret, string $code): bool
    {
        $id = Cast::int($user->getKey()).':'.substr(hash('sha256', $secret), 0, 16);
        $lastKey = 'two-factor:last-step:'.$id;
        $last = Cast::int(Cache::get($lastKey, 0));

        $step = $this->engine->verifyKeyNewer($secret, $code, $last, self::VERIFY_WINDOW);
        if (! is_int($step) || ! Cache::add('two-factor:taken:'.$id.':'.$step, true, self::TAKEN_TTL)) {
            return false;
        }
        Cache::put($lastKey, max($step, Cast::int(Cache::get($lastKey, 0))), self::TAKEN_TTL);

        return true;
    }
}
