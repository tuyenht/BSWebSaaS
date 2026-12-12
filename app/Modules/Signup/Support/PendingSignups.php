<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Notifications\SignupCodeNotification;
use App\Modules\Tenancy\Support\ContactPhone;
use App\Modules\Tenancy\Support\EmailAddress;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use SensitiveParameter;

/**
 * Sign-ups waiting for their email code, and the limits around them. Held only in a cache store
 * shared by every worker (config signup.store), never in the database: an address nobody has
 * proved leaves no row behind.
 *
 * Each sign-up is found by an opaque random token (never the email, which must not travel in an
 * address); the cache key is a hash of the token. The sign-up itself is written once, by start(),
 * and never again, so nothing done in parallel can bring back one that was forget()-ten. Its code
 * lives beside it under its own key: kept only as an HMAC under a key derived from the application
 * key, bound to the sign-up, for 10 minutes. A sign-up passes its code once: the first right check
 * claims it with one atomic add, and any other check, parallel or later, finds it used.
 *
 * The limits are the signed rules of the sign-up board, counted per person (EmailAddress::identity,
 * so an+1@… and an+2@… share them) and never per sign-up, so starting over resets nothing:
 *  - a new code at most every 60 seconds, and at most 5 codes per email in 24 hours;
 *  - 5 wrong codes lock the email for 15 minutes: no code is checked or sent meanwhile, and the
 *    code that was out is dropped;
 *  - each network address may start config(signup.per_ip_per_hour) sign-ups an hour: an IPv4
 *    address counts alone, an IPv6 address by its /64 (what one line or one machine is given).
 */
final class PendingSignups
{
    public const int PENDING_MINUTES = 60;

    public const int CODE_MINUTES = 10;

    public const int RESEND_SECONDS = 60;

    public const int MAILS_PER_DAY = 5;

    public const int WRONG_CODES = 5;

    public const int LOCK_MINUTES = 15;

    /**
     * Starts a sign-up and returns its token, without sending a code (sendCode()). The values are
     * expected to have passed the form's checks; the email and phone are normalised here again.
     */
    public function start(
        string $name,
        string $email,
        ?string $phone,
        #[SensitiveParameter] string $password,
        ?string $plan,
        ?string $cycle,
        string $termsVersion,
        bool $marketingOptIn,
        string $ip,
    ): string|SignupRefusal {
        $address = EmailAddress::normalize($email);
        $identity = EmailAddress::identity($email);
        if ($address === null || $identity === null) {
            return SignupRefusal::InvalidEmail;
        }

        $e164 = null;
        if ($phone !== null && trim($phone) !== '') {
            $e164 = ContactPhone::normalize($phone);
            if ($e164 === null) {
                return SignupRefusal::InvalidPhone;
            }
        }

        // counted before the check (one atomic increment), so parallel requests cannot slip past
        if ($this->limiter()->hit('signup:ip:'.$this->network($ip), 3600) > $this->perIpPerHour()) {
            return SignupRefusal::IpLimit;
        }

        $token = bin2hex(random_bytes(20));
        $this->put($token, [
            'name' => trim($name),
            'email' => $address,
            'identity' => $identity,
            'phone' => $e164,
            'password' => Crypt::encryptString($password),
            'plan' => $plan,
            'cycle' => $cycle,
            'terms_version' => $termsVersion,
            'marketing_opt_in' => $marketingOptIn,
        ]);

        return $token;
    }

    public function find(string $token): ?PendingSignup
    {
        $record = $this->record($token);

        return $record === null ? null : $this->toSignup($token, $record);
    }

    /**
     * Mails a new code (the one sent before stops working). Null when sent; otherwise why not, with
     * resendIn() / lockedFor() telling how long to wait.
     */
    public function sendCode(string $token): ?SignupRefusal
    {
        $record = $this->record($token);
        if ($record === null || $this->used($token)) {
            return SignupRefusal::Unknown;
        }

        $person = $this->person(Cast::string($record['identity']));
        if ($this->locked($person)) {
            return SignupRefusal::Locked;
        }
        // each limit is counted before it is checked (one atomic increment), so two clicks at once
        // cannot both send
        if ($this->limiter()->hit('signup:resend:'.$person, self::RESEND_SECONDS) > 1) {
            return SignupRefusal::ResendTooSoon;
        }
        if ($this->limiter()->hit('signup:mail-day:'.$person, 86400) > self::MAILS_PER_DAY) {
            return SignupRefusal::DailyMailCap;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->store()->put($this->codeKey($token), [
            'code_hmac' => $this->codeHmac($token, $code),
            'expires_at' => now()->addMinutes(self::CODE_MINUTES)->getTimestamp(),
        ], now()->addMinutes(self::CODE_MINUTES));

        $mail = new SignupCodeNotification(Cast::string($record['name']), $code, self::CODE_MINUTES);
        $mail->locale(app()->getLocale());
        Notification::route('mail', Cast::string($record['email']))->notify($mail);

        return null;
    }

    /**
     * Checks a code. On success the sign-up is used up and returned (the caller creates the account
     * from it, then forget()s it; a used sign-up passes no code again, so a failed account creation
     * means starting over); otherwise why not.
     *
     * Each check is counted (one atomic increment) before the code is compared, and a check whose
     * count is past five is refused uncompared, so however many run in parallel, at most five
     * guesses per person reach a code in the window. The count is never reset (neither by the lock
     * nor by a right code); it lapses on its own. The lock is looked at again after the compare, so a right code that raced
     * the fifth wrong one still loses to the lock.
     */
    public function verify(string $token, string $code): PendingSignup|SignupRefusal
    {
        $record = $this->record($token);
        if ($record === null) {
            return SignupRefusal::Unknown;
        }

        $person = $this->person(Cast::string($record['identity']));
        if ($this->locked($person)) {
            return SignupRefusal::Locked;
        }
        $sent = $this->store()->get($this->codeKey($token));
        if (! is_array($sent) || ! is_string($sent['code_hmac'] ?? null) || Cast::int($sent['expires_at'] ?? null, 0) <= now()->getTimestamp()) {
            return SignupRefusal::Expired;
        }

        $attempts = $this->limiter()->hit('signup:attempts:'.$person, self::LOCK_MINUTES * 60);
        if ($attempts > self::WRONG_CODES) {
            $this->lock($token, $person);

            return SignupRefusal::Locked;
        }

        // typed in groups or pasted with spaces ("482 913") is the same code
        $typed = (string) preg_replace('/\s+/u', '', $code);
        $right = preg_match('/\A\d{6}\z/', $typed) === 1 && hash_equals($sent['code_hmac'], $this->codeHmac($token, $typed));

        if ($this->locked($person)) {
            return SignupRefusal::Locked;
        }

        if ($right) {
            // one atomic claim: of two checks with the right code at once, only the first passes
            if (! $this->store()->add($this->usedKey($token), 1, now()->addMinutes(self::PENDING_MINUTES))) {
                return SignupRefusal::Expired;
            }
            $this->store()->forget($this->codeKey($token));

            return $this->toSignup($token, $record);
        }

        if ($attempts >= self::WRONG_CODES) {
            $this->lock($token, $person);

            return SignupRefusal::Locked;
        }

        return SignupRefusal::WrongCode;
    }

    public function forget(string $token): void
    {
        $this->store()->forget($this->key($token));
        $this->store()->forget($this->codeKey($token));
    }

    /** Seconds until a new code may be sent for this sign-up (0 = now). */
    public function resendIn(string $token): int
    {
        $record = $this->record($token);

        return $record === null ? 0 : $this->limiter()->availableIn('signup:resend:'.$this->person(Cast::string($record['identity'])));
    }

    /** Seconds the lock after five wrong codes still lasts for this sign-up (0 = not locked). */
    public function lockedFor(string $token): int
    {
        $record = $this->record($token);
        if ($record === null) {
            return 0;
        }
        $person = $this->person(Cast::string($record['identity']));

        return $this->locked($person) ? $this->limiter()->availableIn('signup:lock:'.$person) : 0;
    }

    /** Locks the person and drops the code that was out; the wrong-code count is left to lapse. */
    private function lock(string $token, string $person): void
    {
        $this->limiter()->hit('signup:lock:'.$person, self::LOCK_MINUTES * 60);
        $this->store()->forget($this->codeKey($token));
    }

    /**
     * Reads the shared store, which other workers change at any moment: asked twice, it may answer
     * differently.
     *
     * @phpstan-impure
     */
    private function locked(string $person): bool
    {
        return $this->limiter()->tooManyAttempts('signup:lock:'.$person, 1);
    }

    /** @param  array<string, mixed>  $record */
    private function toSignup(string $token, array $record): PendingSignup
    {
        return new PendingSignup(
            token: $token,
            name: Cast::string($record['name']),
            email: Cast::string($record['email']),
            emailIdentity: Cast::string($record['identity']),
            phone: is_string($record['phone'] ?? null) ? $record['phone'] : null,
            encryptedPassword: Cast::string($record['password']),
            plan: is_string($record['plan'] ?? null) ? $record['plan'] : null,
            cycle: is_string($record['cycle'] ?? null) ? $record['cycle'] : null,
            termsVersion: Cast::string($record['terms_version']),
            marketingOptIn: ($record['marketing_opt_in'] ?? false) === true,
        );
    }

    /** @return array<string, mixed>|null */
    private function record(string $token): ?array
    {
        if (preg_match('/\A[0-9a-f]{40}\z/', $token) !== 1) {
            return null;
        }
        $record = $this->store()->get($this->key($token));

        /** @var array<string, mixed>|null */
        return is_array($record) && is_string($record['identity'] ?? null) ? $record : null;
    }

    /**
     * Written once, by start(): nothing else puts a sign-up, so a forgotten one stays gone.
     *
     * @param  array<string, mixed>  $record
     */
    private function put(string $token, array $record): void
    {
        $this->store()->put($this->key($token), $record, now()->addMinutes(self::PENDING_MINUTES));
    }

    private function used(string $token): bool
    {
        return $this->store()->has($this->usedKey($token));
    }

    private function key(string $token): string
    {
        return 'signup:pending:'.hash('sha256', $token);
    }

    private function codeKey(string $token): string
    {
        return 'signup:code:'.hash('sha256', $token);
    }

    private function usedKey(string $token): string
    {
        return 'signup:used:'.hash('sha256', $token);
    }

    /**
     * The network a sign-up comes from, hashed: an IPv4 address by itself, an IPv6 address by its
     * first 64 bits (one line or one machine is handed a whole /64, so counting each address alone
     * would give it billions of tries). An IPv4 address written as IPv6 (::ffff:a.b.c.d) counts as
     * that IPv4 address.
     */
    private function network(string $ip): string
    {
        $binary = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);
        if ($binary === false) {
            return hash('sha256', 'raw|'.$ip);
        }
        if (strlen($binary) === 16 && str_starts_with($binary, str_repeat("\0", 10)."\xff\xff")) {
            $binary = substr($binary, 12);
        }

        return hash('sha256', strlen($binary) === 16 ? 'v6|'.substr($binary, 0, 8) : 'v4|'.$binary);
    }

    /** The limits' key for a person: keyed, so the cache never holds the email in the clear. */
    private function person(string $identity): string
    {
        return hash_hmac('sha256', $identity, $this->secret('signup-person'));
    }

    private function codeHmac(string $token, string $code): string
    {
        return hash_hmac('sha256', hash('sha256', $token).'|'.$code, $this->secret('signup-code'));
    }

    /** A key for one purpose, derived from the application key. */
    private function secret(string $purpose): string
    {
        return hash_hmac('sha256', $purpose, Crypt::getKey(), true);
    }

    private function perIpPerHour(): int
    {
        return max(1, Cast::int(config('signup.per_ip_per_hour'), 10));
    }

    private function store(): Repository
    {
        $store = config('signup.store');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }

    private function limiter(): RateLimiter
    {
        return new RateLimiter($this->store());
    }
}
