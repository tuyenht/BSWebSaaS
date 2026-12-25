<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Events;

/**
 * A website moved from one domain name of its own to another (design.md §28): `$from` was its primary
 * domain, `$to` is now. Not told for the two spellings of one name (with or without `www.`), nor for a
 * change from or to the platform subdomain. Tenancy only announces it — what the website's owner still
 * has to do about the old address is the admin's business.
 *
 * Dispatched inside the transaction of the change, with the site's row locked: what a listener writes
 * is kept or lost together with the change, so a listener takes no lock that is taken before the site's.
 */
final readonly class PrimaryDomainMoved
{
    public function __construct(
        public int $siteId,
        public string $from,
        public string $to,
    ) {}
}
