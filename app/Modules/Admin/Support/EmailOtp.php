<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ClientAddress;
use App\Modules\Shared\Support\LimiterGiveBack;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Email one-time-passcode — the DEFAULT second factor for accounts that have not enrolled
 * an authenticator app (TOTP). A 6-digit CSPRNG code is stored hashed (sha256) in the
 * cache with a short TTL and single use; the plaintext code only ever lives in the email.
 */
final class EmailOtp
{
    private const int TTL_SECONDS = 600;     // code valid for 10 minutes

    private const int RESEND_COOLDOWN = 60;  // seconds the user must wait before re-sending

    private const int MAX_SENDS_PER_HOUR = 6;         // per account — bounds per-address email-bombing

    private const int MAX_SENDS_PER_HOUR_PER_IP = 20; // per source IP — one IP hitting many accounts

    /**
     * Emails a fresh code. Returns false WITHOUT sending when an hourly abuse cap is hit (per account
     * or per source IP) — a legit login + a few resends stays well under; a flood is dropped. The
     * cooldown (canResend) is the caller's first gate; these caps are the absolute ceiling. A caller
     * told false says so and from when (opensAt), never that a code was sent.
     */
    public function send(User $user): bool
    {
        [$idKey, $ipKey] = self::capKeys($user);

        // both looked at before either is counted: a request the address refuses opens no hour of the account
        $full = array_keys(array_filter($this->caps($user), static fn (int $max, string $key): bool => RateLimiter::tooManyAttempts($key, $max), ARRAY_FILTER_USE_BOTH));
        if ($full === []) {
            // the count itself decides: of two requests at the same moment only the one within the number mails
            if (RateLimiter::hit($idKey, 3600) > self::MAX_SENDS_PER_HOUR) {
                $full = [$idKey];
            } else {
                $endsBy = LimiterGiveBack::endsBy(3600);
                if (RateLimiter::hit($ipKey, 3600) > self::MAX_SENDS_PER_HOUR_PER_IP) {
                    $full = [$ipKey];
                    LimiterGiveBack::apply($idKey, 1, $endsBy); // no code goes out, so the account keeps its place
                }
            }
        }
        if ($full !== []) {
            Audit::record('auth.otp.throttled', [
                'actor_id' => $user->getAuthIdentifier(),
                'actor_label' => $user->email,
                'meta' => ['cap' => $full[0] === $idKey ? 'account' : 'ip'],
            ]);

            return false;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        Cache::put($this->key($user), [
            'hash' => hash('sha256', $code),
            'sent_at' => time(),
        ], self::TTL_SECONDS);

        // Queued (ShouldQueue) so login never blocks on SMTP. A worker has no request state, so capture
        // it now: the site (isolation + mailer), the locale (else the code mails in app-default
        // language), and the actor (so a failed send is attributable in the security log).
        $note = (new EmailOtpNotification($code, (int) ceil(self::TTL_SECONDS / 60)))->forCurrentSite();
        $note->actorId = Cast::int($user->getAuthIdentifier());
        $note->locale(app()->getLocale());

        $user->notify($note);

        return true;
    }

    /**
     * From when a code can be mailed again while an hourly cap is full: unix time, on the full minute
     * after both caps lift (never too early, and never the exact second); 0 when none is full. It never
     * says which cap.
     */
    public function opensAt(User $user): int
    {
        $wait = 0;
        foreach ($this->caps($user) as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max($wait, RateLimiter::availableIn($key));
            }
        }

        return $wait > 0 ? (int) ceil((now()->getTimestamp() + $wait) / 60) * 60 : 0;
    }

    /** Whether a code mailed earlier can still be used. */
    public function outstanding(User $user): bool
    {
        return is_array(Cache::get($this->key($user)));
    }

    /** @return array{0: string, 1: string} the counters of the hourly caps: the account's, the network address's */
    private static function capKeys(User $user): array
    {
        return ['email-otp-send:'.Cast::int($user->getAuthIdentifier()), 'email-otp-send-ip:'.sha1(ClientAddress::current())];
    }

    /** @return array<string, int> each hourly cap's counter => its ceiling */
    private function caps(User $user): array
    {
        return array_combine(self::capKeys($user), [self::MAX_SENDS_PER_HOUR, self::MAX_SENDS_PER_HOUR_PER_IP]);
    }

    public function verify(User $user, string $code): bool
    {
        $record = Cache::get($this->key($user));

        if (! is_array($record) || ! isset($record['hash'])) {
            return false;
        }

        // A code copied from the email or typed in groups ("158 668") is the same code: spaces go,
        // as for the authenticator app's code. The code itself is digits only, so this widens nothing.
        if (! hash_equals(Cast::string($record['hash']), hash('sha256', (string) preg_replace('/\s+/', '', $code)))) {
            return false;
        }

        Cache::forget($this->key($user)); // single use

        return true;
    }

    /**
     * Burn the active code (e.g. after too many wrong attempts) so it can't be brute-forced;
     * the user must request a fresh one.
     */
    public function invalidate(User $user): void
    {
        Cache::forget($this->key($user));
    }

    public function canResend(User $user): bool
    {
        $record = Cache::get($this->key($user));

        return ! is_array($record) || (time() - Cast::int($record['sent_at'] ?? null, 0)) >= self::RESEND_COOLDOWN;
    }

    private function key(User $user): string
    {
        return 'email-otp:'.Cast::int($user->getAuthIdentifier());
    }
}
