<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Support\ScreenLock;
use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Actions\ConfirmIdentity;
use App\Modules\Identity\Actions\IdentityCheck;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

/**
 * «Khóa màn hình» and «Mở khóa» of the member's own session (ScreenLock). Unlocking always checks the proof,
 * also when no lock is there: the page may be covered while its lock request never arrived. Never in a
 * support session: the member's password is not the staff member's to be asked for. An unlock names the member
 * the box was drawn for (`member`): once someone else has signed in on this browser it is refused as an ended
 * session (419), before any proof is looked at, so a covered page opens for its own member alone. A lock is taken
 * for whoever is signed in: pressed on a page left from an earlier sign-in, it covers their tabs as well.
 */
final readonly class ScreenLockController
{
    public function __construct(private ScreenLock $lock, private SupportSession $support) {}

    public function lock(Request $request): Response
    {
        $this->lock->lock($this->member($request), $request->session()->getId());

        return response()->noContent();
    }

    /**
     * {member, way: password|code, value} → {result: an IdentityCheck}, with `seconds` when throttled; «invalid» for a
     * body of another shape, never counted as a try. What was typed is never sent back.
     */
    public function unlock(Request $request, ConfirmIdentity $confirm): JsonResponse
    {
        $user = $this->member($request);
        $drawnFor = $request->input('member');
        abort_unless(is_string($drawnFor) && hash_equals(SignedInDevices::memberTag($user), $drawnFor), 419);
        // the body as sent: the framework trims the request's own input, and a password may end in a space
        $sent = json_decode($request->getContent(), true);
        $sent = is_array($sent) ? $sent : [];
        $way = $sent['way'] ?? null;
        $value = $sent['value'] ?? null;
        if (Validator::make($sent, ['way' => ['required', 'string', 'in:password,code'], 'value' => ['present', 'string', 'max:1000']])->fails() || ! is_string($value)) {
            return self::answer(['result' => 'invalid'], 422);
        }

        $check = $way === 'code' ? $confirm->code($user, $value) : $confirm->password($user, $value);
        if ($check === IdentityCheck::Throttled) {
            $seconds = $confirm->retryIn($user);
            // one row until the wait is over, never one per refused press
            if (Cache::add('screen-lock-throttled:'.Cast::int($user->getKey()), true, $seconds)) {
                Audit::record('auth.screen_lock.throttled', ['actor_id' => $user->getKey(), 'actor_label' => $user->email]);
            }

            return self::answer(['result' => $check->value, 'seconds' => $seconds], 422);
        }
        if ($check !== IdentityCheck::Confirmed) {
            return self::answer(['result' => $check->value], 422);
        }
        $this->lock->unlock($user, $request->session()->getId());

        return self::answer(['result' => $check->value], 200);
    }

    private function member(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && ! $this->support->active(), 403);

        return $user;
    }

    /** @param array<string, string|int> $body */
    private static function answer(array $body, int $status): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store, private']);
    }
}
