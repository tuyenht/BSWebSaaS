<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Shared\Support\Cast;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * The account and customer this browser's session stands for (the session key MADE), made at step 3, or
 * found again when its owner signed up a second time and proved the email (ReopenSignup): the only thing the
 * progress page, «Thử lại» and «Mở trang quản trị» trust. Never a customer named in the request; the
 * ownership is read again on every use (customerOf(), owner()).
 *
 * Holds nothing between calls (Octane).
 */
final readonly class SignupMade
{
    /**
     * The customer (ulid) and account (id), when the session got them (`at`), and, for a person who came back
     * (`returned`), when the email of their new sign-up was proved (`proved`, which may be up to
     * PendingSignups::PENDING_MINUTES earlier; left out when it was proved at that moment):
     * array{customer: string, user: int, at: int, returned?: true, proved?: int}.
     */
    public const string KEY = 'signup.made';

    /** The pair of an account and customer made just now, by this browser's sign-up. */
    public static function keep(Session $session, string $customer, int $user): void
    {
        $session->put(self::KEY, ['customer' => $customer, 'user' => $user, 'at' => now()->getTimestamp()]);
    }

    /**
     * The pair of a person who came back, as ReopenSignup gave it.
     *
     * @param  array{customer: string, user: int}  $account
     * @param  int|null  $proved  when the email was proved; null when that was just now
     */
    public static function keepReturned(Session $session, array $account, ?int $proved = null): void
    {
        $session->put(self::KEY, ['customer' => $account['customer'], 'user' => $account['user'], 'at' => now()->getTimestamp(), 'returned' => true]
            + ($proved === null ? [] : ['proved' => $proved]));
    }

    /**
     * Whether a hand-off may still be issued for the pair: SignupHandoff::ISSUE_MINUTES from the proof of the
     * email for a return, from the moment the account was made for a first sign-up. Never when the
     * session does not say.
     *
     * @param  array{customer: string, user: int, at: int|null, proved: int|null, returned: bool}  $made
     */
    public static function fresh(array $made): bool
    {
        $from = $made['proved'] ?? $made['at'];

        return $from !== null && $from > now()->subMinutes(SignupHandoff::ISSUE_MINUTES)->getTimestamp();
    }

    /** @return array{customer: string, user: int, at: int|null, proved: int|null, returned: bool}|null */
    public static function read(Session $session): ?array
    {
        $made = $session->get(self::KEY);

        return is_array($made) && is_string($made['customer'] ?? null) && is_int($made['user'] ?? null)
            ? ['customer' => $made['customer'], 'user' => $made['user'], 'at' => is_int($made['at'] ?? null) ? $made['at'] : null, 'proved' => is_int($made['proved'] ?? null) ? $made['proved'] : null, 'returned' => ($made['returned'] ?? null) === true]
            : null;
    }

    /**
     * The id of the customer the pair names, when the pair's account still owns it.
     *
     * @param  array{customer: string, user: int, at: int|null, proved: int|null, returned: bool}  $made
     */
    public static function customerOf(array $made): ?int
    {
        $id = DB::table('tenants')->where('ulid', $made['customer'])->where('owner_user_id', $made['user'])->whereNull('deleted_at')->value('id');

        return $id === null ? null : Cast::int($id);
    }

    /**
     * The customer the pair names (its id) and what step 4 shows of its account, when that account still
     * owns it, as it is now. `returned`: the person came back to an account made earlier (a pair that does not
     * say so is not a return).
     *
     * @param  array{customer: string, user: int, at: int|null, proved: int|null, returned: bool}  $made
     * @return array{customer: int, email: string, passwordless: bool, returned: bool}|null
     */
    public static function owner(array $made): ?array
    {
        $row = DB::table('tenants')->join('users', 'users.id', '=', 'tenants.owner_user_id')
            ->where('tenants.ulid', $made['customer'])->where('tenants.owner_user_id', $made['user'])->whereNull('tenants.deleted_at')
            ->first(['tenants.id', 'users.email', DB::raw("users.password = '' as passwordless")]);

        return $row === null ? null : [
            'customer' => Cast::int($row->id),
            'email' => Cast::string($row->email),
            'passwordless' => (bool) $row->passwordless,
            'returned' => $made['returned'],
        ];
    }
}
