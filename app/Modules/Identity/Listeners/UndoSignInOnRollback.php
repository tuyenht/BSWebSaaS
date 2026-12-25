<?php

declare(strict_types=1);

namespace App\Modules\Identity\Listeners;

use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A sign-in made inside a database transaction ends with it when it rolls back. The session is kept
 * outside the database and is saved even when the request fails, so without this the browser would stay
 * signed in by a request that left no trace: the recovery code it used valid again, no sign-in on record.
 *
 * Runs at the rollback, before the session is saved. The transaction is the newest one open at the
 * sign-in: a savepoint that rolls back alone ends only a sign-in made inside it, and one released into
 * the request's transaction hands its sign-in over to that transaction. Not logout(): it writes the
 * member's remember token, a change no rollback would take back any more.
 *
 * A return through the remember-me cookie is left alone. Laravel fires the same event for it, but the
 * cookie, not this request, is what signs that person in: their next request would do it again.
 *
 * Holds no state: the guard and the session of the sign-in are kept by the transaction's own callback, so
 * a rollback can only ever end the sign-in that asked for it, never one of a later request of the worker.
 */
final readonly class UndoSignInOnRollback
{
    private const string GUARD = 'web';

    public function handle(Login $event): void
    {
        if ($event->guard !== self::GUARD || DB::transactionLevel() === 0) {
            return;
        }

        $guard = Auth::guard(self::GUARD);
        // viaRemember() alone would also match a sign-in made later in the same request
        if ($event->remember && $guard->viaRemember()) {
            return;
        }

        DB::afterRollBack(static function () use ($guard): void {
            // each on its own: an unfinished sign-out must not keep the session, nor hide the answer
            try {
                $guard->logoutCurrentDevice();
            } catch (Throwable $e) {
                report($e);
            }
            try {
                $guard->getSession()->invalidate();
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
