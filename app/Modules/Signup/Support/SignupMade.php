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
     * The customer (ulid) and account (id), and when the session got them, the email just proved:
     * array{customer: string, user: int, at: int}.
     */
    public const string KEY = 'signup.made';

    /** A pair given this long after its account was made is a return: step 3 gives it as the account is made. */
    private const int RETURN_SECONDS = 60;

    public static function keep(Session $session, string $customer, int $user): void
    {
        $session->put(self::KEY, ['customer' => $customer, 'user' => $user, 'at' => now()->getTimestamp()]);
    }

    /** @return array{customer: string, user: int, at: int|null}|null */
    public static function read(Session $session): ?array
    {
        $made = $session->get(self::KEY);

        return is_array($made) && is_string($made['customer'] ?? null) && is_int($made['user'] ?? null)
            ? ['customer' => $made['customer'], 'user' => $made['user'], 'at' => is_int($made['at'] ?? null) ? $made['at'] : null]
            : null;
    }

    /**
     * The id of the customer the pair names, when the pair's account still owns it.
     *
     * @param  array{customer: string, user: int, at: int|null}  $made
     */
    public static function customerOf(array $made): ?int
    {
        $id = DB::table('tenants')->where('ulid', $made['customer'])->where('owner_user_id', $made['user'])->whereNull('deleted_at')->value('id');

        return $id === null ? null : Cast::int($id);
    }

    /**
     * The customer the pair names (its id) and what step 4 shows of its account, when that account still
     * owns it. `returned`: the person came back to an account made earlier.
     *
     * @param  array{customer: string, user: int, at: int|null}  $made
     * @return array{customer: int, email: string, passwordless: bool, returned: bool}|null
     */
    public static function owner(array $made): ?array
    {
        $row = DB::table('tenants')->join('users', 'users.id', '=', 'tenants.owner_user_id')
            ->where('tenants.ulid', $made['customer'])->where('tenants.owner_user_id', $made['user'])->whereNull('tenants.deleted_at')
            ->first(['tenants.id', 'users.email', DB::raw("users.password = '' as passwordless"), DB::raw('extract(epoch from users.created_at)::bigint as created')]);

        return $row === null ? null : [
            'customer' => Cast::int($row->id),
            'email' => Cast::string($row->email),
            'passwordless' => (bool) $row->passwordless,
            'returned' => $made['at'] !== null && $row->created !== null && $made['at'] - Cast::int($row->created) > self::RETURN_SECONDS,
        ];
    }
}
