<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ClientAddress;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * The two ceilings one sign-in try counts against, whichever way it signs in (a password, or a passkey
 * instead of one): MAX_ATTEMPTS per email and address (targeted) and MAX_IP_ATTEMPTS failed tries per
 * address across every email (spraying). Whichever trips first blocks the try. A try that names no email
 * counts against the address alone.
 *
 * Each try is counted before it is checked (an atomic increment), so tries sent side by side get no more
 * checks between them than the ceilings allow. One object is one try: it holds the window the try was
 * counted in, and is never kept between requests.
 */
final class SignInCeilings
{
    public const int MAX_ATTEMPTS = 5;         // per email+IP: targeted brute force

    public const int MAX_IP_ATTEMPTS = 30;     // failed attempts per IP across all emails: blunts spraying

    public const int DECAY_SECONDS = 60;

    private readonly ?string $key;

    private readonly string $ipKey;

    /** The end (to the second) of the address window this try was counted in. */
    private int $ipWindowEnd = 0;

    public function __construct(?string $email)
    {
        $address = ClientAddress::current();
        $this->key = $email === null ? null : 'admin-login:'.sha1(Str::lower($email).'|'.$address);
        $this->ipKey = 'admin-login-ip:'.sha1($address);
    }

    /** A look that counts nothing: how long to wait when a ceiling is already used up, else null. */
    public function usedUp(): ?int
    {
        $overEmail = $this->key !== null && RateLimiter::tooManyAttempts($this->key, self::MAX_ATTEMPTS);

        return $overEmail || RateLimiter::tooManyAttempts($this->ipKey, self::MAX_IP_ATTEMPTS) ? $this->wait() : null;
    }

    /**
     * Counts this try; how long to wait when it is over a ceiling (it must not be checked then), else
     * null. A try refused here was never checked, so the other ceiling gives it back.
     */
    public function take(): ?int
    {
        $overEmail = $this->key !== null && RateLimiter::hit($this->key, self::DECAY_SECONDS) > self::MAX_ATTEMPTS;
        $overIp = ! $overEmail && RateLimiter::hit($this->ipKey, self::DECAY_SECONDS) > self::MAX_IP_ATTEMPTS;
        $this->ipWindowEnd = now()->getTimestamp() + RateLimiter::availableIn($this->ipKey);
        if (! $overEmail && ! $overIp) {
            return null;
        }
        if ($overIp && $this->key !== null) {
            RateLimiter::decrement($this->key, self::DECAY_SECONDS);
        }

        return $this->wait();
    }

    /**
     * The try taken above was right. The per-email count is cleared. The per-address ceiling never is:
     * an attacker holding one valid account must not reset it between sprays; it decays on its own. It
     * counts failures only, so this try's own count is given back, and only into the window it was
     * counted in: one that ran out or started over meanwhile has nothing of this try's to give.
     */
    public function passed(): void
    {
        if ($this->key !== null) {
            RateLimiter::clear($this->key);
        }
        $sameWindow = now()->getTimestamp() + RateLimiter::availableIn($this->ipKey) === $this->ipWindowEnd;
        if ($sameWindow && Cast::int(RateLimiter::attempts($this->ipKey)) > 0) {
            RateLimiter::decrement($this->ipKey, self::DECAY_SECONDS);
        }
    }

    private function wait(): int
    {
        return max(1, $this->key === null ? 0 : RateLimiter::availableIn($this->key), RateLimiter::availableIn($this->ipKey));
    }
}
