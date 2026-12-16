<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Shared\Support\Cast;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * The account and customer made at step 3 in this browser's session (the session key MADE): the only
 * thing the progress page, «Thử lại» and «Mở trang quản trị» trust. Never a customer named in the
 * request; the ownership is read again on every use (customerOf()).
 *
 * Holds nothing between calls (Octane).
 */
final readonly class SignupMade
{
    /** The customer (ulid) and account (id) made in this session, and when: array{customer: string, user: int, at: int}. */
    public const string KEY = 'signup.made';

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
}
