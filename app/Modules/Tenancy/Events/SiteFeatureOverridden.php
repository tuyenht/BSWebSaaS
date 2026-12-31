<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Events;

/**
 * A website's own value of a feature was set, changed or (null) cleared through OverrideSiteFeature's
 * handle() or platformWrite(). Writing the value already held changes nothing and announces nothing.
 * Dispatched inside the website's tenant context BEFORE the change commits: a listener that acts on
 * the new value waits for the commit itself.
 */
final readonly class SiteFeatureOverridden
{
    public function __construct(
        public int $siteId,
        public string $feature,
        public bool|int|null $value,
    ) {}
}
