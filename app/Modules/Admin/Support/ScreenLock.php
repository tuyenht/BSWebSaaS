<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Throwable;

/**
 * «Khóa màn hình»: which signed-in sessions are locked until the member proves who they are.
 *
 * The mark is a key of its own in Valkey (`screen_lock:{user}:{key}`, the session named as SignedInDevices
 * names it), never a value in the session: a session is written whole at the end of each request, so one
 * in flight would undo a lock, or bring one back. It lasts TTL from the last look at it and goes when the
 * member unlocks or signs out. A store that cannot answer is an error, never «not locked».
 *
 * Holds no request state (Octane): every call names the member and the session it is about.
 */
final readonly class ScreenLock
{
    public const int TTL = 30 * 86400;

    private const string MARK = 'screen_lock:';

    public function lock(User $user, string $sessionId): void
    {
        if (! Redis::setex(self::markOf($user, $sessionId), self::TTL, '1')) {
            throw new RuntimeException('The lock of the screen was not kept.');
        }
    }

    public function unlock(User $user, string $sessionId): void
    {
        Redis::del(self::markOf($user, $sessionId));
    }

    /** Whether the member has a proof the box can ask for: a password, or the code of the app. */
    public static function canOpen(?User $user): bool
    {
        return $user !== null && (Cast::string($user->getAuthPassword()) !== '' || $user->hasAuthenticatorApp());
    }

    /** Whether the session is locked. One command: a mark that is there starts its TTL again. */
    public function locked(User $user, string $sessionId): bool
    {
        return (bool) Redis::expire(self::markOf($user, $sessionId), self::TTL);
    }

    /** The session changed its id during a request: a lock put on the old one meanwhile goes with it. */
    public function follow(User $user, string $from, string $to): void
    {
        if ($from !== $to && $this->locked($user, $from)) {
            $this->lock($user, $to);
        }
    }

    /** Signing out ends the lock with the session; trouble with the store never stops the sign-out. */
    public static function signedOut(Logout $event): void
    {
        $request = request();
        if (! $event->user instanceof User || ! $request->hasSession()) {
            return;
        }

        try {
            app(self::class)->unlock($event->user, $request->session()->getId());
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function markOf(User $user, string $sessionId): string
    {
        return self::MARK.Cast::int($user->getKey()).':'.SignedInDevices::keyOf($sessionId);
    }
}
