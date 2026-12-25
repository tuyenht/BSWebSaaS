<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use Illuminate\Http\Request;

/**
 * Whether the website whose context is open lets a request's network address into its admin, by the
 * admin's own rule and with its one exemption. Work done in a website by another road than its admin pages
 * (an outside application's calls) asks here, so the limit holds there too. Lives in Shared\Contracts so
 * that road does not depend on the admin, which implements it (acyclic boundary).
 */
interface AdminAddressRule
{
    /** True when the website sets no limit, and when no website's context is open. Reads only. */
    public function admits(Request $request): bool;
}
