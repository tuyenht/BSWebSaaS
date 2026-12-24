<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/**
 * Whether the owner of the website whose context is open lets the platform's support staff in («Cho nhân viên
 * hỗ trợ đăng nhập»). Work the staff do in a website by another road than its admin pages (an outside
 * application's calls) asks here, so the owner's switch holds there too. Lives in Shared\Contracts so that road
 * does not depend on the admin, which implements it (acyclic boundary).
 */
interface SupportStaffRule
{
    /** Read afresh each time. On unless the owner switched it off, so ask only inside a website's context. */
    public function allowed(): bool;
}
