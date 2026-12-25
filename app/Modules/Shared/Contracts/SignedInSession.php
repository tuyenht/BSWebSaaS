<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use Illuminate\Http\Request;

/**
 * Whether the sign-in a request's session carries is one the admin still lets through: signed in
 * on this host, not signed out from another device, not signed in under a password the member no
 * longer has, not a support session whose time or right has run out, and from an address the website's admin lets
 * in. The admin's own pages sign such a session out or refuse the address (its middleware); a public page that runs none of it (the storefront) asks here and treats the
 * session as a visitor's. Lives in Shared\Contracts so the storefront asks without depending on the
 * admin, which implements it (acyclic boundary).
 */
interface SignedInSession
{
    /** False when the request's signed-in session has ended or comes from an address the admin refuses; true when it holds, or when no one is signed in. Ends nothing and writes no audit row. */
    public function stillValid(Request $request): bool;
}
