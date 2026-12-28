<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Context;

use RuntimeException;

/**
 * The database sees another website than the one resolved: isolation itself is broken, so nothing may
 * go on, and a sweep of the websites stops at once (Tenancy::eachSite).
 */
final class TenantContextMismatch extends RuntimeException
{
    public function __construct(string $shown, int $siteId)
    {
        parent::__construct("Tenant isolation assertion failed: DB site_id '{$shown}' != resolved '{$siteId}'.");
    }
}
