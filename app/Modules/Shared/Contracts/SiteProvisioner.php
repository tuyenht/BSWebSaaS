<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Sites\NewSite;
use App\Modules\Shared\Sites\SiteRefused;

/**
 * Makes a website the one way websites are made (Provisioning\Actions\ProvisionSite), for a screen that
 * may not name Provisioning: Provisioning builds on the admin's settings readers, so the admin asking it
 * directly would close a cycle between the two modules. Provisioning binds the implementation.
 */
interface SiteProvisioner
{
    /**
     * Create the website (and, for a new customer, the customer first). A re-run for the same address and
     * the same customer finishes what a stopped run left, as ProvisionSite does.
     *
     * @return array{ulid: string, name: string} the website
     *
     * @throws SiteRefused when the customer has all the websites its plan allows, or the address cannot be used
     */
    public function provision(NewSite $site): array;

    /** Customers already carrying $name in any letter case, as one line ('' when none). */
    public function namesakes(string $name): string;
}
