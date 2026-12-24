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
     * by a sign-up of their own, when that sign-up's email was proved (`proved`, which may be up to
     * PendingSignups::PENDING_MINUTES earlier): array{customer: string, user: int, at: int, proved?: int}.
     */
    public const string KEY = 'signup.made';

    /** A pair given this long after its account was made is a return: step 3 gives it as the account is made. */
    private const int RETURN_SECONDS = 60;

    /** @param  int|null  $proved  when the email was proved, for a return; null when the pair is given as the account is made, or at the proof itself */
    public static function keep(Session $session, string $customer, int $user, ?int $proved = null): void
    {
        $session->put(self::KEY, ['customer' => $customer, 'user' => $user, 'at' => now()->getTimestamp()] + ($proved === null ? [] : ['proved' => $proved]));
    }

    /**
     * Whether a hand-off may still be issued for the pair: SignupHandoff::ISSUE_MINUTES from the proof of the
     * email for a return, from the moment the account was made for a first sign-up. Never when the
     * session does not say.
     *
     * @param  array{customer: string, user: int, at: int|null, proved: int|null}  $made
     */
    public static function fresh(array $made): bool
    {
        $from = $made['proved'] ?? $made['at'];

        return $from !== null && $from > now()->subMinutes(SignupHandoff::ISSUE_MINUTES)->getTimestamp();
    }

    /** @return array{customer: string, user: int, at: int|null, proved: int|null}|null */
    public static function read(Session $session): ?array
    {
        $made = $session->get(self::KEY);

        return is_array($made) && is_string($made['customer'] ?? null) && is_int($made['user'] ?? null)
            ? ['customer' => $made['customer'], 'user' => $made['user'], 'at' => is_int($made['at'] ?? null) ? $made['at'] : null, 'proved' => is_int($made['proved'] ?? null) ? $made['proved'] : null]
            : null;
    }

    /**
     * The id of the customer the pair names, when the pair's account still owns it.
     *
     * @param  array{customer: string, user: int, at: int|null, proved: int|null}  $made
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
     * @param  array{customer: string, user: int, at: int|null, proved: int|null}  $made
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
