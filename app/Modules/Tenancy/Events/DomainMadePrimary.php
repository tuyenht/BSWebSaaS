<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * The platform made one of a website's own domains its primary on its own (design.md §28): the
 * domain's certificate came on while the website still went by its platform subdomain. Tenancy only
 * announces it — the trail entry, the same as for a primary chosen by hand, is the admin's business.
 *
 * Dispatched after the change commits, so a rolled-back change leaves no trail.
 */
final readonly class DomainMadePrimary implements ShouldDispatchAfterCommit
{
    public function __construct(
        public int $siteId,
        public string $hostname,
    ) {}
}
