<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\JoinClause;

/**
 * The account and customer this browser's session stands for (the session key MADE), made at step 3, or
 * found again when its owner signed up a second time and proved the email (ReopenSignup): the only thing the
 * progress page, «Thử lại» and «Mở trang quản trị» trust. Never a customer named in the request; the
 * ownership is read again on every use (held(), customerOf(), owner()).
 *
 * It stands for the account only while the account is entered the way it was when the pair was given: the
 * pair carries a keyed stamp of that (stampOf()), and one whose stamp is not the account's now, or that has
 * none, stands for nobody. So a later return, a new password or another email ends it, and that browser goes
 * back to step 1. Signing in or out changes none of what the stamp is made of.
 *
 * Holds nothing between calls (Octane).
 */
final readonly class SignupMade
{
    /**
     * The customer (ulid) and account (id), how the account was entered then (`stamp`), when the account was
     * made or, for a person who came back, when the session got the pair (`at`), and, for the latter
     * (`returned`), when the email of their new sign-up was proved (`proved`, which may be up to
     * PendingSignups::PENDING_MINUTES earlier; left out when it was proved at that moment):
     * array{customer: string, user: int, stamp: string, at: int, returned?: true, proved?: int}.
     */
    public const string KEY = 'signup.made';

    /**
     * The pair of an account and customer this browser's sign-up made: with the stamp and the time of their
     * making, however much later this answer to it comes.
     */
    public static function keep(Session $session, string $customer, int $user, string $stamp, int $at): void
    {
        $session->put(self::KEY, ['customer' => $customer, 'user' => $user, 'stamp' => $stamp, 'at' => $at]);
    }

    /**
     * The pair of a person who came back, as ReopenSignup gave it.
     *
     * @param  array{customer: string, user: int, stamp: string}  $account
     * @param  int|null  $proved  when the email was proved; null when that was just now
     */
    public static function keepReturned(Session $session, array $account, ?int $proved = null): void
    {
        $session->put(self::KEY, ['customer' => $account['customer'], 'user' => $account['user'], 'stamp' => $account['stamp'], 'at' => now()->getTimestamp(), 'returned' => true]
            + ($proved === null ? [] : ['proved' => $proved]));
    }

    /**
     * Whether a hand-off may still be issued for the pair: SignupHandoff::ISSUE_MINUTES from the proof of the
     * email for a return, from the moment the account was made for a first sign-up. Never when the
     * session does not say.
     *
     * @param  array{customer: string, user: int, stamp: string|null, at: int|null, proved: int|null, returned: bool}  $made
     */
    public static function fresh(array $made): bool
    {
        $from = $made['proved'] ?? $made['at'];

        return $from !== null && $from > now()->subMinutes(SignupHandoff::ISSUE_MINUTES)->getTimestamp();
    }

    /** @return array{customer: string, user: int, stamp: string|null, at: int|null, proved: int|null, returned: bool}|null */
    public static function read(Session $session): ?array
    {
        $made = $session->get(self::KEY);

        return is_array($made) && is_string($made['customer'] ?? null) && is_int($made['user'] ?? null)
            ? ['customer' => $made['customer'], 'user' => $made['user'], 'stamp' => is_string($made['stamp'] ?? null) ? $made['stamp'] : null, 'at' => is_int($made['at'] ?? null) ? $made['at'] : null, 'proved' => is_int($made['proved'] ?? null) ? $made['proved'] : null, 'returned' => ($made['returned'] ?? null) === true]
            : null;
    }

    /** When the email of $user was last proved (a timestamp, whole seconds as the column keeps them); 0 when it is not. */
    public static function newestProof(User $user): int
    {
        $at = $user->getAttribute('email_verified_at');

        return $at instanceof CarbonInterface ? $at->getTimestamp() : 0;
    }

    /**
     * A keyed hash of how $user is entered: what it signs in with (User::signInFingerprint()) and when its
     * email was last proved. The time tells two returns apart that leave the account without a password. The
     * remember token has no part in it: signing out renews that one.
     *
     * Taken from the row as the transaction that gives the pair wrote it, never from a later read.
     */
    public static function stampOf(User $user): string
    {
        return hash_hmac(
            'sha256',
            'signup-made|'.$user->signInFingerprint()."\n".self::newestProof($user),
            Cast::string(config('app.key')),
        );
    }

    /**
     * The pair's account and the id of its customer, as they are now; null when the account no longer owns
     * the customer, or is entered another way than when the pair was given.
     *
     * @param  array{customer: string, user: int, stamp: string|null, at: int|null, proved: int|null, returned: bool}  $made
     * @return array{account: User, customer: int}|null
     */
    public static function held(array $made): ?array
    {
        if ($made['stamp'] === null) {
            return null;
        }
        $account = User::query()
            ->join('tenants', fn (JoinClause $owned): JoinClause => $owned->on('tenants.owner_user_id', '=', 'users.id')
                ->where('tenants.ulid', $made['customer'])->whereNull('tenants.deleted_at'))
            ->where('users.id', $made['user'])
            ->first(['users.*', 'tenants.id as customer_id']);

        return $account instanceof User && hash_equals(self::stampOf($account), $made['stamp'])
            ? ['account' => $account, 'customer' => Cast::int($account->getAttribute('customer_id'))]
            : null;
    }

    /**
     * The id of the customer the pair names, while the pair holds (held()).
     *
     * @param  array{customer: string, user: int, stamp: string|null, at: int|null, proved: int|null, returned: bool}  $made
     */
    public static function customerOf(array $made): ?int
    {
        return self::held($made)['customer'] ?? null;
    }

    /**
     * The customer the pair names (its id) and what step 4 shows of its account, as it is now, while the pair
     * holds (held()). `returned`: the person came back to an account made earlier (a pair that does not
     * say so is not a return).
     *
     * @param  array{customer: string, user: int, stamp: string|null, at: int|null, proved: int|null, returned: bool}  $made
     * @return array{customer: int, email: string, passwordless: bool, returned: bool}|null
     */
    public static function owner(array $made): ?array
    {
        $held = self::held($made);

        return $held === null ? null : [
            'customer' => $held['customer'],
            'email' => $held['account']->email,
            'passwordless' => $held['account']->getAuthPassword() === '',
            'returned' => $made['returned'],
        ];
    }
}
