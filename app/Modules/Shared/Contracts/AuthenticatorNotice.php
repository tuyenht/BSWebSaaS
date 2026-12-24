<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A console page's own way to say that the authenticator app must be turned on first. The refusal is the
 * console's (RequireConsoleAuthenticator); a route names its notice only so that what the person came with is
 * not lost on the way to the account page. Lives in Shared\Contracts so the module that draws it does not
 * depend on the admin.
 */
interface AuthenticatorNotice
{
    /** The page shown in place of the one that was refused; it may do nothing and tell nothing else. */
    public function answer(Request $request): Response;
}
