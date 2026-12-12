<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Notifications\SignupCodeNotification;
use App\Modules\Tenancy\Support\ContactPhone;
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
 * address); the cache key is a hash of the token. The six-digit code is kept only as an HMAC under
 * a key derived from the application key, bound to the sign-up, and lives 10 minutes.
 *
 * The limits are the signed rules of the sign-up board, counted per person (EmailAddress::identity,
 * so an+1@… and an+2@… share them) and never per sign-up, so starting over resets nothing:
 *  - a new code at most every 60 seconds, and at most 5 codes per email in 24 hours;
 *  - 5 wrong codes lock the email for 15 minutes: no code is checked or sent meanwhile, and the
 *    code that was out is dropped;
 *  - each network address may start config(signup.per_ip_per_hour) sign-ups an hour.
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
        if ($this->limiter()->hit('signup:ip:'.hash('sha256', $ip), 3600) > $this->perIpPerHour()) {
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
            'code_hmac' => null,
            'code_expires_at' => null,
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
        if ($record === null) {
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
        $record['code_hmac'] = $this->codeHmac($token, $code);
        $record['code_expires_at'] = now()->addMinutes(self::CODE_MINUTES)->getTimestamp();
        $this->put($token, $record);

        $mail = new SignupCodeNotification(Cast::string($record['name']), $code, self::CODE_MINUTES);
        $mail->locale(app()->getLocale());
        Notification::route('mail', Cast::string($record['email']))->notify($mail);

        return null;
    }

    /**
     * Checks a code. On success the code is used up and the sign-up is returned (the caller creates
     * the account, then forget()s it); otherwise why not. Every check counts toward the lock before
     * the code is compared, so parallel guesses cannot get past five.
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
        if (! is_string($record['code_hmac'] ?? null) || Cast::int($record['code_expires_at'] ?? null, 0) <= now()->getTimestamp()) {
            return SignupRefusal::Expired;
        }

        $attempts = $this->limiter()->hit('signup:attempts:'.$person, self::LOCK_MINUTES * 60);
        if ($attempts > self::WRONG_CODES) {
            $this->lock($token, $record, $person);

            return SignupRefusal::Locked;
        }

        // typed in groups or pasted with spaces ("482 913") is the same code
        $typed = (string) preg_replace('/\s+/u', '', $code);
        if (preg_match('/\A\d{6}\z/', $typed) === 1 && hash_equals($record['code_hmac'], $this->codeHmac($token, $typed))) {
            $this->limiter()->clear('signup:attempts:'.$person);
            $record['code_hmac'] = null;
            $record['code_expires_at'] = null;
            $this->put($token, $record);

            return $this->toSignup($token, $record);
        }

        if ($attempts >= self::WRONG_CODES) {
            $this->lock($token, $record, $person);

            return SignupRefusal::Locked;
        }

        return SignupRefusal::WrongCode;
    }

    public function forget(string $token): void
    {
        $this->store()->forget($this->key($token));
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

    /** @param  array<string, mixed>  $record */
    private function lock(string $token, array $record, string $person): void
    {
        $this->limiter()->hit('signup:lock:'.$person, self::LOCK_MINUTES * 60);
        $this->limiter()->clear('signup:attempts:'.$person);
        $record['code_hmac'] = null;
        $record['code_expires_at'] = null;
        $this->put($token, $record);
    }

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

    /** @param  array<string, mixed>  $record */
    private function put(string $token, array $record): void
    {
        $this->store()->put($this->key($token), $record, now()->addMinutes(self::PENDING_MINUTES));
    }

    private function key(string $token): string
    {
        return 'signup:pending:'.hash('sha256', $token);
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
