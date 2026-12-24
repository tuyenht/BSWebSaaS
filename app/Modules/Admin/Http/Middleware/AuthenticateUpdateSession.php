<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Support\AccountRecoveryPages;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;

/**
 * `auth.session` on /livewire/update: signs out a session whose password was changed elsewhere, as on the
 * admin pages. Only the updates of the account recovery pages pass unasked (AccountRecoveryPages): a
 * member whose password somebody else changed gets the account back there, in a browser that still holds
 * the old sign-in.
 */
final class AuthenticateUpdateSession extends AuthenticateSession
{
    /**
     * @param  Request  $request
     */
    public function handle($request, Closure $next): mixed
    {
        return AccountRecoveryPages::updatedBy($request) ? $next($request) : parent::handle($request, $next);
    }
}
