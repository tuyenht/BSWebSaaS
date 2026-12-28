<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;

/**
 * «Mở trang quản trị» on step 4b: the one-time link that signs a customer just made at sign-up into
 * their new website's admin, on the website's own host (the sign-up host cannot set its cookies).
 * Mirrors the support sign-in link (Admin\Support\SupportSignIn):
 *
 *  - 32 random bytes, kept only as a hash in the sign-up store for TOKEN_SECONDS, bound to the account,
 *    the website and the browser (a hash of its user agent, as the support sign-in does); the sign-up
 *    host issues it only for the account and website its session stands for (SignupMade), once the website
 *    is ready, and within ISSUE_MINUTES (SignupMade::fresh());
 *  - good only while the account is entered the way it was when the link was issued (SignupMade::stampOf()):
 *    a password, an email or a proof of the email newer than the link ends it;
 *  - redeemed once (an atomic add before the read, so two requests in the same millisecond have one
 *    winner), on the website it names only;
 *  - once per account, ever: the redeem claims a mark under the account's id (an atomic add, kept
 *    USED_DAYS), so a second link for the same account, even a fresh one, is refused. That stands in for
 *    "not signed in anywhere since": the account has no last-sign-in column;
 *  - never for an account with a second factor of its own (an authenticator app or a passkey): it signs
 *    in by its own means.
 *
 * Holds nothing between calls (Octane).
 */
final readonly class SignupHandoff
{
    public const int TOKEN_SECONDS = 120;

    public const int USED_DAYS = 30;

    /**
     * How long the sign-up host still issues a link: from the moment the account was made or, for a person
     * who came back to it, from the moment their email was proved again.
     */
    public const int ISSUE_MINUTES = 30;

    /** A new link for the account and website, for this browser only, or null when the account may not be handed off. */
    public function issue(User $user, int $siteId, string $userAgent): ?string
    {
        if (! $this->allows($user)) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        SignupStore::repository()->put($this->key($token), ['user' => $user->id, 'stamp' => SignupMade::stampOf($user), 'site' => $siteId, 'ua' => hash('sha256', $userAgent)], self::TOKEN_SECONDS);

        return $token;
    }

    /**
     * The account a link names — once — when it was made for website $siteId and the browser it was issued
     * to, is entered as it was then, and may still be handed off; null otherwise. The once-per-account mark
     * is claimed by claim(), after the caller's own checks.
     */
    public function redeem(string $token, int $siteId, string $userAgent): ?User
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
            return null;
        }
        $store = SignupStore::repository();
        $key = $this->key($token);
        // one winner even for two requests in the same millisecond: add() is an atomic set-if-absent
        if (! $store->add($key.':used', 1, self::TOKEN_SECONDS * 2)) {
            return null;
        }
        $data = $store->pull($key);
        if (! is_array($data) || Cast::int($data['site'] ?? null) !== $siteId
            || ! hash_equals(Cast::string($data['ua'] ?? null), hash('sha256', $userAgent))) {
            return null;
        }

        $user = User::query()->find(Cast::int($data['user'] ?? null));

        return $user instanceof User && hash_equals(SignupMade::stampOf($user), Cast::string($data['stamp'] ?? null)) && $this->allows($user)
            ? $user
            : null;
    }

    /** Claims the account's one hand-off; false when it was already used. */
    public function claim(User $user): bool
    {
        return SignupStore::repository()->add($this->usedKey($user), 1, now()->addDays(self::USED_DAYS));
    }

    /** No hand-off used yet, and no second factor of its own. */
    public function allows(User $user): bool
    {
        return $user->two_factor_confirmed_at === null
            && ! SignupStore::repository()->has($this->usedKey($user))
            && ! $user->passkeys()->exists();
    }

    private function key(string $token): string
    {
        return 'signup:handoff:'.hash('sha256', $token);
    }

    private function usedKey(User $user): string
    {
        return 'signup:handoff-used:'.$user->id;
    }
}
